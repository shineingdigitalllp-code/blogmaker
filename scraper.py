import gzip
import json
import os
import sys
import threading
import time
import xml.etree.ElementTree as ET
from collections import deque
from contextlib import closing, nullcontext
from concurrent.futures import FIRST_COMPLETED, ThreadPoolExecutor, as_completed, wait
from datetime import datetime, timedelta, timezone
from urllib.parse import urldefrag, urljoin, urlparse

import pymysql
from bs4 import BeautifulSoup
from dateutil import parser as date_parser
from urllib3.exceptions import HTTPError

from crawl_http import CrawlError, fetch, http_url, public_endpoints

USER_AGENT = (
    "Mozilla/5.0 (Windows NT 10.0; Win64; x64) "
    "AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36"
)
HEADERS = {
    "User-Agent": USER_AGENT,
    "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
    "Accept-Language": "en-US,en;q=0.9",
    "Accept-Encoding": "gzip, deflate",
}
COMMON_SITEMAPS = [
    "sitemap.xml",
    "sitemap_index.xml",
    "sitemap-index.xml",
    "wp-sitemap.xml",
    "sitemap.xml.gz",
    "sitemap1.xml",
    "sitemap-news.xml",
]
ASSET_EXTENSIONS = (
    ".jpg", ".jpeg", ".png", ".gif", ".webp", ".svg", ".ico", ".css", ".js",
    ".pdf", ".zip", ".mp3", ".mp4", ".woff", ".woff2",
)
TIMELINES = (0, 24, 72, 168, 720)  # 0 = all time
REQUEST_TIMEOUT = 15
TITLE_TIMEOUT = 8
HEAD_BYTES = 65536
MAX_HEAD_BYTES = 524288
MAX_SITEMAPS = 1000
MAX_PAGES = 100000
MAX_CRAWL_FETCHES = 150000
SITEMAP_WORKERS = 8
CRAWL_WORKERS = 16  # shared by every site scanned in this process
TITLE_WORKERS = 48  # shared by every site scanned in this process
MAX_PARALLEL_SITES = 3  # across all running scans; override with SCRAPER_MAX_PARALLEL
SLOT_POLL_SECONDS = 1
QUEUE_HEARTBEAT_SECONDS = 60
LIVE_SCAN_MINUTES = 15
TITLE_BATCH = 200
INSERT_BATCH = 500
STOP_CHECK_SECONDS = 1

_pools = {}
_pools_lock = threading.Lock()


def shared_pool(name, workers):
    """One bounded pool per kind of work, shared by every site, so total threads stay fixed however many sites scan."""
    with _pools_lock:
        if name not in _pools:
            _pools[name] = ThreadPoolExecutor(max_workers=workers)
        return _pools[name]


def clean_site(value):
    value = value.strip()
    if value.lower().startswith("site:"):
        value = value[5:].strip()
    if not value.startswith(("http://", "https://")):
        value = "https://" + value
    parsed = urlparse(value)
    if parsed.scheme not in ("http", "https") or not parsed.hostname:
        raise ValueError("Enter a valid website domain or URL.")
    return f"{parsed.scheme}://{parsed.netloc}", parsed.hostname.lower()


def section_scope(segment):
    """govt-jobs.php -> govt-jobs; empty means the whole site."""
    return segment.rsplit(".", 1)[0].lower() if segment else ""


def in_scope(url, scope):
    if not scope:
        return True
    first = urlparse(url).path.lstrip("/").split("/", 1)[0].lower()
    return first.rsplit(".", 1)[0] == scope


def local_name(tag):
    return tag.rsplit("}", 1)[-1]


def parse_date(value):
    if not value:
        return None
    try:
        parsed = date_parser.isoparse(value)
        if parsed.tzinfo is None:
            parsed = parsed.replace(tzinfo=timezone.utc)
        return parsed.astimezone(timezone.utc)
    except (ValueError, TypeError, OverflowError):
        return None


def connect_db():
    return pymysql.connect(
        host=os.environ.get("DB_HOST", "127.0.0.1"),
        user=os.environ.get("DB_USER", "root"),
        password=os.environ.get("DB_PASS", ""),
        database=os.environ.get("DB_NAME", "recent_content_tracker"),
        charset="utf8mb4",
        autocommit=True,
    )


class Store:
    def __init__(self, scan_id):
        self.scan_id = scan_id
        self.conn = connect_db()
        self._stop = False
        self._stop_checked_at = 0.0

    def should_stop(self, force=False):
        """True once Stop was pressed in the UI, or the scan row was deleted."""
        now = time.monotonic()
        if force or now - self._stop_checked_at >= STOP_CHECK_SECONDS:
            self._stop_checked_at = now
            with self.conn.cursor() as cursor:
                cursor.execute("SELECT stop_requested FROM scans WHERE id = %s", (self.scan_id,))
                row = cursor.fetchone()
            self._stop = row is None or bool(row[0])
        return self._stop

    def update(self, **fields):
        assignments = ", ".join(f"{name} = %s" for name in fields)
        with self.conn.cursor() as cursor:
            cursor.execute(f"UPDATE scans SET {assignments} WHERE id = %s", (*fields.values(), self.scan_id))

    def add_pages(self, rows):
        with self.conn.cursor() as cursor:
            for start in range(0, len(rows), INSERT_BATCH):
                cursor.executemany(
                    "INSERT INTO pages (scan_id, domain, url, title, lastmod) VALUES (%s, %s, %s, %s, %s)",
                    rows[start:start + INSERT_BATCH],
                )


class PageCollector:
    """Saves discovered URLs immediately so the UI can list them while the scan runs."""

    def __init__(self, store, domain, cutoff, scope, end_date=None, end_time=None):
        self.store = store
        self.domain = domain
        self.cutoff = cutoff
        self.end_date = end_date
        self.end_time = end_time
        self.scope = scope
        self.pool = shared_pool("title", TITLE_WORKERS)
        self.seen = set()
        self.found = 0
        self.saved = 0
        self.sitemaps_checked = 0

    @property
    def full(self):
        return self.saved >= MAX_PAGES or self.store.should_stop()

    def add(self, entries):
        """Save pages that match the window, fetching metadata when needed."""
        pending = []
        for url, lastmod, title in entries:
            try:
                http_url(url)
            except CrawlError:
                continue
            if url in self.seen or not in_scope(url, self.scope):
                continue
            self.seen.add(url)
            self.found += 1
            modified = parse_date(lastmod) if self.cutoff else None
            if modified and not self.in_window(modified):
                continue
            pending.append((url, lastmod, title, modified))

        for start in range(0, len(pending), TITLE_BATCH):
            if self.full:
                break
            chunk = pending[start:start + TITLE_BATCH]
            missing = [(url, self.cutoff is not None and modified is None)
                       for url, _, title, modified in chunk if title is None]
            fetched = {}
            if missing:
                urls, date_needed = zip(*missing)
                fetched = dict(zip(urls, self.pool.map(extract_page_metadata, urls, date_needed)))
            rows = []
            for url, lastmod, title, modified in chunk:
                if title is None:
                    title, page_date = fetched[url]
                    if self.cutoff and modified is None:
                        lastmod = page_date
                        modified = parse_date(lastmod)
                if self.cutoff and (not modified or not self.in_window(modified)):
                    continue
                rows.append((
                    self.store.scan_id,
                    self.domain,
                    url,
                    title[:500],
                    lastmod[:100] if lastmod else None,
                ))
            rows = rows[:MAX_PAGES - self.saved]
            self.store.add_pages(rows)
            self.saved += len(rows)
            self.publish_stats()
        self.publish_stats()

    def in_window(self, modified):
        return (
            modified >= self.cutoff
            and (self.end_date is None or modified.date() <= self.end_date)
            and (self.end_time is None or modified <= self.end_time)
        )

    def publish_stats(self):
        self.store.update(
            result_count=self.saved,
            urls_found=self.found,
            sitemaps_checked=self.sitemaps_checked,
        )


def robots_sitemaps(site):
    try:
        with fetch(urljoin(site + "/", "robots.txt"), HEADERS, REQUEST_TIMEOUT) as response:
            if not 200 <= response.status < 300:
                return []
            urls = (
                line.split(":", 1)[1].strip()
                for line in response.read(decode_content=True).decode('utf-8', errors='replace').splitlines()
                if line.lower().startswith("sitemap:")
            )
            return list(dict.fromkeys(url for url in urls if url))
    except (HTTPError, OSError, ValueError):
        pass
    return []


def fetch_sitemap(url):
    try:
        with fetch(url, HEADERS, REQUEST_TIMEOUT) as response:
            if not 200 <= response.status < 300:
                return [], []
            content = response.read(decode_content=True)
        if content[:2] == b"\x1f\x8b":
            content = gzip.decompress(content)
        root = ET.fromstring(content)
    except (HTTPError, ET.ParseError, OSError, ValueError) as exc:
        print(f"Skipping sitemap {url}: {exc}", file=sys.stderr)
        return [], []

    children, entries = [], []
    for item in root:
        kind = local_name(item.tag)
        loc = lastmod = published = None
        for node in item:
            name = local_name(node.tag)
            if name == "loc" and node.text:
                loc = node.text.strip()
            elif name == "lastmod" and node.text:
                lastmod = node.text.strip()
            elif name == "news":
                for field in node:
                    if local_name(field.tag) == "publication_date" and field.text:
                        published = field.text.strip()
                        break
        if not loc:
            continue
        if kind == "sitemap":
            children.append(loc)
        elif kind == "url":
            entries.append((loc, lastmod or published, None))
    return children, entries


def collect_sitemap_urls(collector, start_urls):
    pending = list(dict.fromkeys(start_urls))
    queued = set(pending)
    with ThreadPoolExecutor(max_workers=SITEMAP_WORKERS) as pool:
        while pending and not collector.full:
            futures = [pool.submit(fetch_sitemap, url) for url in pending]
            collector.sitemaps_checked += len(pending)
            pending = []
            for future in as_completed(futures):
                if collector.full:
                    for queued_future in futures:
                        queued_future.cancel()
                    break
                children, entries = future.result()
                collector.add(entries)
                for child in children:
                    if child not in queued and len(queued) < MAX_SITEMAPS:
                        queued.add(child)
                        pending.append(child)
            collector.publish_stats()


def title_from(soup):
    if soup.title:
        title = soup.title.get_text(" ", strip=True)
        if title:
            return title
    for selector in ("h1", 'meta[property="og:title"]', 'meta[name="twitter:title"]'):
        node = soup.select_one(selector)
        if node:
            value = node.get("content", "").strip() if node.name == "meta" else node.get_text(" ", strip=True)
            if value:
                return value
    return ""


def is_html(response):
    return "html" in response.headers.get("Content-Type", "").lower()


def page_date_from(soup):
    for property_name, schema_name in (("modified_time", "dateModified"), ("published_time", "datePublished")):
        for element in soup.select(
            f'meta[property="article:{property_name}"], meta[name="article:{property_name}"], [itemprop="{schema_name}"]'
        ):
            value = element.get("content") or element.get("datetime") or element.get_text(strip=True)
            if parse_date(value):
                return value

        for script in soup.select('script[type="application/ld+json"]'):
            try:
                data = json.loads(script.string or "")
            except (ValueError, RecursionError):
                continue
            nodes = data if isinstance(data, list) else [data]
            for node in nodes:
                if not isinstance(node, dict):
                    continue
                graph = node.get("@graph")
                candidates = graph if isinstance(graph, list) else [node]
                for candidate in candidates:
                    value = candidate.get(schema_name) if isinstance(candidate, dict) else None
                    if isinstance(value, str) and parse_date(value):
                        return value
    return None


def extract_page_metadata(url, include_date):
    try:
        with fetch(url, HEADERS, TITLE_TIMEOUT) as response:
            if not 200 <= response.status < 300 or not is_html(response):
                return "", None
            head = b""
            # Some sites put large inline CSS/JS in <head>, pushing <title> past the first chunk.
            for chunk in response.stream(HEAD_BYTES, decode_content=True):
                head += chunk
                lower = head.lower()
                if b"</head>" in lower or len(head) >= MAX_HEAD_BYTES or (not include_date and b"</title>" in lower):
                    break
        soup = BeautifulSoup(head, "html.parser")
        return title_from(soup), page_date_from(soup) if include_date else None
    except (HTTPError, OSError, ValueError):
        return "", None


def fetch_page(url, include_date):
    try:
        with fetch(url, HEADERS, TITLE_TIMEOUT) as response:
            if not 200 <= response.status < 300 or not is_html(response):
                return None
            body = response.read(decode_content=True)
        soup = BeautifulSoup(body, "html.parser")
        date = page_date_from(soup) if include_date else None
        return url, date, title_from(soup), [a["href"] for a in soup.find_all("a", href=True)]
    except (HTTPError, OSError, ValueError):
        return None


def same_site_link(base, href, host, scope):
    try:
        url, _ = urldefrag(urljoin(base, href))
        parts, link_host, _ = http_url(url)
    except ValueError:
        return None
    if link_host.removeprefix("www.") != host.removeprefix("www."):
        return None
    if parts.path.lower().endswith(ASSET_EXTENSIONS) or not in_scope(url, scope):
        return None
    return url


def crawl_site(collector, host, seeds):
    """Follow internal links so pages missing from (or without) XML sitemaps are still found."""
    queue = deque(seeds)
    queued = set(seeds)
    in_flight = set()
    fetched = 0
    with nullcontext(shared_pool("crawl", CRAWL_WORKERS)) as pool:
        while (queue or in_flight) and not collector.full and fetched < MAX_CRAWL_FETCHES:
            while queue and len(in_flight) < CRAWL_WORKERS * 2:
                in_flight.add(pool.submit(fetch_page, queue.popleft(), collector.cutoff is not None))
            done, in_flight = wait(in_flight, return_when=FIRST_COMPLETED)
            new_entries = []
            for future in done:
                fetched += 1
                page = future.result()
                if page is None:
                    continue
                url, date, title, links = page
                new_entries.append((url, date, title))
                for href in links:
                    link = same_site_link(url, href, host, collector.scope)
                    if link and link not in queued:
                        queued.add(link)
                        queue.append(link)
            collector.add(new_entries)
        for future in in_flight:
            future.cancel()


def probe_site(site):
    try:
        with fetch(site + '/', HEADERS, REQUEST_TIMEOUT) as response:
            return f"HTTP {response.status}"
    except (HTTPError, OSError, ValueError) as exc:
        return type(exc).__name__


def run(scan_id, site_input, hours, segment):
    store = Store(scan_id)
    try:
        site, domain = clean_site(site_input)
        _, host, port = http_url(site)
        public_endpoints(host, port)
        scope = section_scope(segment)
        store.update(phase="discovering")
        end_time = datetime.now(timezone.utc) if hours else None
        cutoff = end_time - timedelta(hours=hours) if end_time else None
        date_from = date_to = None
        if not hours:
            with store.conn.cursor(pymysql.cursors.DictCursor) as cursor:
                cursor.execute("SELECT * FROM scans WHERE id = %s", (scan_id,))
                scan = cursor.fetchone() or {}
            date_from, date_to = scan.get("date_from"), scan.get("date_to")
            if date_from:
                cutoff = datetime.combine(date_from, datetime.min.time(), tzinfo=timezone.utc)
        collector = PageCollector(store, domain, cutoff, scope, date_to, end_time)

        collect_sitemap_urls(collector, robots_sitemaps(site))
        if not collector.found:
            collect_sitemap_urls(collector, [urljoin(site + "/", path) for path in COMMON_SITEMAPS])
        if cutoff is None or not collector.found:
            seeds = ([f"{site}/{segment}"] if segment else []) + [site + "/"]
            crawl_site(collector, domain, seeds)
        if not collector.found and not store.should_stop(force=True):
            raise RuntimeError(
                f"No pages found (site responded: {probe_site(site)}). The site may block automated requests."
            )

        stopped = store.should_stop(force=True)
        store.update(status="stopped" if stopped else "completed", phase="done")
    except Exception as exc:
        store.update(status="failed", error_message=str(exc)[:500])
        raise
    finally:
        store.conn.close()


# A scan holds a slot while its status is running and its phase is set; running with no phase means queued.
CLAIM_SLOT_SQL = """
    UPDATE scans SET phase = 'discovering', updated_at = NOW()
    WHERE id = %s AND status = 'running' AND stop_requested = 0 AND (phase IS NULL OR phase = '')
      AND (
        SELECT live FROM (
            SELECT COUNT(*) AS live FROM scans
            WHERE status = 'running' AND phase = 'discovering'
              AND updated_at > (NOW() - INTERVAL %s MINUTE)
        ) active
      ) < %s
"""


def claim_slot(conn, scan_id, limit):
    """'claimed' when a slot was free, 'wait' when all are busy, 'skip' when the scan was stopped or deleted while queued."""
    with conn.cursor() as cursor:
        cursor.execute("SELECT status, stop_requested, phase FROM scans WHERE id = %s", (scan_id,))
        row = cursor.fetchone()
        if row is None or row[0] != "running" or row[2]:
            return "skip"
        if row[1]:
            cursor.execute("UPDATE scans SET status = 'stopped', phase = 'done' WHERE id = %s AND status = 'running' AND phase IS NULL", (scan_id,))
            return "skip"
        # Serialise the count-then-claim so two batches can never both take the last slot.
        cursor.execute("SELECT GET_LOCK('scraper_slots', 5)")
        if cursor.fetchone()[0] != 1:
            return "wait"
        try:
            cursor.execute(CLAIM_SLOT_SQL, (scan_id, LIVE_SCAN_MINUTES, limit))
            return "claimed" if cursor.rowcount else "wait"
        finally:
            cursor.execute("SELECT RELEASE_LOCK('scraper_slots')")


def keep_scans_alive(conn, scan_ids):
    marks = ", ".join(["%s"] * len(scan_ids))
    with conn.cursor() as cursor:
        cursor.execute(
            f"UPDATE scans SET updated_at = NOW() WHERE status = 'running' AND id IN ({marks})",
            scan_ids,
        )


def run_job(job):
    try:
        run(job["scan_id"], job["site"], job["hours"], job["segment"])
    except Exception as exc:
        print(f"Scan {job['scan_id']} failed: {exc}", file=sys.stderr)


def dispatch_jobs(conn, jobs):
    setting = os.environ.get('SCRAPER_MAX_PARALLEL', '')
    limit = int(setting) if setting.isascii() and setting.isdecimal() and int(setting) > 0 else MAX_PARALLEL_SITES
    pending = deque(jobs)
    active = {}
    last_beat = time.monotonic()
    while pending or active:
        active = {scan_id: thread for scan_id, thread in active.items() if thread.is_alive()}
        if (pending or active) and time.monotonic() - last_beat >= QUEUE_HEARTBEAT_SECONDS:
            keep_scans_alive(conn, [*active, *(job['scan_id'] for job in pending)])
            last_beat = time.monotonic()
        if pending:
            outcome = claim_slot(conn, pending[0]['scan_id'], limit)
            if outcome != 'wait':
                job = pending.popleft()
                if outcome == 'claimed':
                    thread = threading.Thread(target=run_job, args=(job,))
                    thread.start()
                    active[job['scan_id']] = thread
                continue
        if pending or active:
            time.sleep(SLOT_POLL_SECONDS)


def dispatch(jobs_file):
    with open(jobs_file, encoding='utf-8') as handle:
        jobs = json.load(handle)
    with closing(connect_db()) as conn:
        # Acknowledge the request only once the worker can reach the database.
        os.remove(jobs_file)
        dispatch_jobs(conn, jobs)


if __name__ == "__main__":
    try:
        if sys.argv[1] == "--batch":
            dispatch(sys.argv[2])
            sys.exit(0)
        scan_id, site_input, hours = int(sys.argv[1]), sys.argv[2], int(sys.argv[3])
        segment = sys.argv[4] if len(sys.argv) > 4 else ""
        if hours not in TIMELINES:
            raise ValueError("Unsupported timeline.")
        with closing(connect_db()) as conn:
            dispatch_jobs(conn, [{'scan_id': scan_id, 'site': site_input, 'hours': hours, 'segment': segment}])
    except Exception as exc:
        print(f"Scan failed: {exc}", file=sys.stderr)
        sys.exit(1)
