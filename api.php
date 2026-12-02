<?php
declare(strict_types=1);

set_time_limit(0);
header('X-Content-Type-Options: nosniff');

$config = require __DIR__ . '/config.php';
require_once __DIR__ . '/blog_drafts.php';
require_once __DIR__ . '/blog_export.php';
require_once __DIR__ . '/page_ideas.php';
require_once __DIR__ . '/blog_jobs.php';

const PAGE_SIZE = 100;
const TIMELINES = [0, 24, 72, 168, 720]; // 0 = all time
const STALE_SCAN_MINUTES = 15;
const STALE_STOP_MINUTES = 3;
const MAX_KEYWORDS = 20;
const MAX_KEYWORD_LENGTH = 50;
const MAX_CONCURRENT_SCANS = 3;

function json_response(array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function db(): PDO {
    static $pdo = null;
    global $config;
    if ($pdo instanceof PDO) return $pdo;
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $config['db_host'], $config['db_name']);
    $pdo = new PDO($dsn, $config['db_user'], $config['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function input_data(): array {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw ?: '', true);
    return is_array($json) ? $json : $_POST;
}

function normalize_site(string $input): array {
    $input = trim($input);
    if (stripos($input, 'site:') === 0) $input = trim(substr($input, 5));
    if ($input === '') throw new InvalidArgumentException('Enter a website domain or URL.');
    if (!preg_match('~^https?://~i', $input)) $input = 'https://' . $input;
    $parts = parse_url($input);
    if (!$parts || empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
        throw new InvalidArgumentException('Enter a valid domain, for example adda247.com.');
    }
    $host = strtolower($parts['host']);
    if (!preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i', $host)) {
        throw new InvalidArgumentException('Enter a valid public domain name.');
    }
    $site = strtolower($parts['scheme']) . '://' . $host;
    if (!empty($parts['port'])) $site .= ':' . (int)$parts['port'];
    $segment = strtolower(explode('/', ltrim($parts['path'] ?? '', '/'))[0]);
    if (!preg_match('/^[a-z0-9._-]+$/', $segment)) $segment = '';
    return [$site, $host, $segment];
}

function list_sites(PDO $pdo): array {
    $sql = "SELECT s.domain, s.site_url, s.id AS scan_id, s.timeline_hours, s.date_from, s.date_to, s.result_count, s.sitemaps_checked, s.urls_found, s.status, s.phase, s.created_at
            FROM scans s
            INNER JOIN (SELECT domain, MAX(id) AS latest_id FROM scans GROUP BY domain) latest ON latest.latest_id = s.id
            ORDER BY s.created_at DESC";
    return $pdo->query($sql)->fetchAll();
}

function expire_stale_scans(PDO $pdo): void {
    $pdo->exec(sprintf(
        "UPDATE scans SET status = 'stopped'
         WHERE status = 'running' AND stop_requested = 1 AND updated_at < (NOW() - INTERVAL %d MINUTE)",
        STALE_STOP_MINUTES
    ));
    $pdo->exec(sprintf(
        "UPDATE scans SET status = 'failed', error_message = 'Scan stopped unexpectedly.'
         WHERE status = 'running' AND updated_at < (NOW() - INTERVAL %d MINUTE)",
        STALE_SCAN_MINUTES
    ));
}

function normalize_keywords(string $raw): string {
    $terms = [];
    foreach (explode(',', $raw) as $term) {
        $term = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $term)));
        if ($term !== '') $terms[] = mb_substr($term, 0, MAX_KEYWORD_LENGTH);
    }
    return implode(',', array_slice(array_values(array_unique($terms)), 0, MAX_KEYWORDS));
}

function ensure_keyword_column(PDO $pdo): void {
    if (!$pdo->query("SHOW COLUMNS FROM scans LIKE 'keyword'")->fetch()) {
        $pdo->exec("ALTER TABLE scans ADD COLUMN keyword VARCHAR(255) NOT NULL DEFAULT '' AFTER timeline_hours");
    }
}

function keyword_filter(PDO $pdo, int $scanId, string $keyword): array {
    $parts = [];
    $params = [];
    foreach (array_filter(explode(',', $keyword), 'strlen') as $term) {
        $escape = static fn(string $value): string => '%' . addcslashes($value, '%_\\') . '%';
        $parts[] = '(title LIKE ? OR url LIKE ? OR url LIKE ?)';
        array_push($params, $escape($term), $escape($term), $escape(str_replace(' ', '-', $term)));
    }
    if (!$parts) return ['', [], 0];
    $clause = '(' . implode(' OR ', $parts) . ')';
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM pages WHERE scan_id = ? AND {$clause}");
    $stmt->execute([$scanId, ...$params]);
    // Always apply the filter: no matches means no results, never a silent fallback to every page.
    return [$clause, $params, (int)$stmt->fetchColumn()];
}

function ensure_quick_links_table(PDO $pdo): void {
    if ($pdo->query("SHOW TABLES LIKE 'quick_links'")->fetch()) return;
    $pdo->exec("CREATE TABLE quick_links (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        site VARCHAR(255) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_quick_links_site (site)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT INTO quick_links (site) VALUES ('techcrunch.com'), ('theverge.com'), ('bbc.com'), ('wired.com')");
}

function quick_links_payload(PDO $pdo): array {
    return ['quick_links' => $pdo->query('SELECT id, site FROM quick_links ORDER BY id')->fetchAll()];
}

function ensure_quick_keywords_table(PDO $pdo): void {
    if ($pdo->query("SHOW TABLES LIKE 'quick_keywords'")->fetch()) return;
    $pdo->exec("CREATE TABLE quick_keywords (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        keyword VARCHAR(100) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_quick_keywords_keyword (keyword)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT INTO quick_keywords (keyword) VALUES ('recruitment'), ('vacancy'), ('notification'), ('admit card'), ('result')");
}

function quick_keywords_payload(PDO $pdo): array {
    return ['quick_keywords' => $pdo->query('SELECT id, keyword FROM quick_keywords ORDER BY id')->fetchAll()];
}

function scan_dates(array $input, int $hours): array {
    $from = $input['date_from'] ?? null;
    $to = $input['date_to'] ?? null;
    if ($from === null && $to === null) return [null, null];

    foreach ([$from, $to] as $date) {
        if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            || (int)$parts[1] < 1000 || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            throw new InvalidArgumentException('Choose a valid start and end date.');
        }
    }
    if ($hours !== 0 || $from > $to) {
        throw new InvalidArgumentException('Choose an end date on or after the start date.');
    }
    return [$from, $to];
}

function launch_scan_jobs(array $config, array $jobs): void {
    $script = __DIR__ . DIRECTORY_SEPARATOR . 'scraper.py';
    if (!is_file($script)) throw new RuntimeException('scraper.py was not found in the project folder.');

    foreach (['DB_HOST' => 'db_host', 'DB_NAME' => 'db_name', 'DB_USER' => 'db_user', 'DB_PASS' => 'db_pass'] as $env => $key) {
        putenv($env . '=' . $config[$key]);
    }
    putenv('SCRAPER_MAX_PARALLEL=' . max_concurrent_scans());
    $jobsFile = tempnam(blog_maker_temp_dir(), 'blog_maker_jobs_');
    if ($jobsFile === false) throw new RuntimeException('Could not create the crawler job file.');
    try {
        $payload = json_encode($jobs, JSON_THROW_ON_ERROR);
        if (file_put_contents($jobsFile, $payload) !== strlen($payload)) {
            throw new RuntimeException('Could not write the crawler job file.');
        }
        $log = blog_maker_temp_dir() . DIRECTORY_SEPARATOR . 'blog-maker-scraper.log';
        start_background_process([$config['python_bin'], '-B', $script, '--batch', $jobsFile], $log, $config['python_bin']);
        wait_for_worker_start($jobsFile, 'Crawler failed to start. Check the Python dependencies and the blog-maker-scraper.log file.');
    } catch (Throwable $error) {
        @unlink($jobsFile);
        throw $error;
    }
}

function queue_scan(PDO $pdo, string $site, string $domain, string $segment, int $hours, string $keyword, ?string $dateFrom, ?string $dateTo): array {
    ensure_activity_table($pdo);
    $lock = hash('sha256', 'pagewatch:scan:' . $domain);
    $acquire = $pdo->prepare('SELECT GET_LOCK(?, 5)');
    $acquire->execute([$lock]);
    if ((int)$acquire->fetchColumn() !== 1) throw new RuntimeException('Could not queue the scan. Try again.');
    try {
        $stmt = $pdo->prepare("SELECT id FROM scans WHERE domain = ? AND status = 'running' LIMIT 1");
        $stmt->execute([$domain]);
        $existingId = $stmt->fetchColumn();
        if ($existingId !== false) return [(int)$existingId, false];

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO scans (site_url, domain, timeline_hours, keyword, date_from, date_to, status) VALUES (?, ?, ?, ?, ?, ?, 'running')");
        $stmt->execute([$segment === '' ? $site : "{$site}/{$segment}", $domain, $hours, $keyword, $dateFrom, $dateTo]);
        $id = (int)$pdo->lastInsertId();
        record_activity($pdo, 'scan', $id);
        $pdo->commit();
        return [$id, true];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}

function running_scan_count(PDO $pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM scans WHERE status = 'running' AND phase = 'discovering'")->fetchColumn();
}

function max_concurrent_scans(): int {
    return filter_var(getenv('SCRAPER_MAX_PARALLEL'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: MAX_CONCURRENT_SCANS;
}

function track_download(string $scope, string $format): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') return;
    try {
        $pdo = db();
        ensure_activity_table($pdo);
        record_activity($pdo, 'download', null, $scope, $format);
    } catch (Throwable $error) {
        error_log('Blog Maker could not record a download. ' . $error->getMessage());
    }
}

function export_text(string $body, string $filename, string $scope): never {
    $body = "\xEF\xBB\xBF" . $body;
    track_download($scope, 'txt');
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.txt"');
    header('Content-Length: ' . strlen($body));
    header('Cache-Control: no-store');
    echo $body;
    exit;
}

function export_excel(array $config, array $rows, string $filename, string $scope): never {
    $exportScript = __DIR__ . DIRECTORY_SEPARATOR . 'export_xlsx.py';
    if (!is_file($exportScript)) throw new RuntimeException('Excel export script was not found.');
    $tempBase = tempnam(blog_maker_temp_dir(), 'blog_maker_');
    if ($tempBase === false) throw new RuntimeException('Could not create a temporary export file.');
    @unlink($tempBase);
    $tempFile = $tempBase . '.xlsx';
    $command = [$config['python_bin'], $exportScript, $tempFile];
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = @proc_open($command, $descriptors, $pipes, __DIR__);
    if (!is_resource($process)) throw new RuntimeException('PHP could not start Python for Excel export.');
    $payload = json_encode(['results' => $rows, 'include_published' => $scope === 'youtube'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    fwrite($pipes[0], $payload === false ? '{"scan":{},"results":[]}' : $payload);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exportError = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || !is_file($tempFile)) {
        @unlink($tempFile);
        throw new RuntimeException('Excel export failed. Ensure openpyxl is installed.' . ($exportError ? ' ' . $exportError : ''));
    }
    track_download($scope, 'xlsx');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '.xlsx"');
    header('Content-Length: ' . filesize($tempFile));
    header('Cache-Control: no-store');
    readfile($tempFile);
    @unlink($tempFile);
    exit;
}

function youtube_publish_dates(array $videos): array {
    $dates = [];
    foreach (array_chunk($videos, 5, true) as $batch) {
        $multi = curl_multi_init();
        $requests = [];
        foreach ($batch as $id => $video) {
            $request = curl_init($video['url']);
            curl_setopt_array($request, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 7, CURLOPT_ENCODING => '',
            ]);
            $requests[$id] = $request;
            curl_multi_add_handle($multi, $request);
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($status === CURLM_OK && $running) curl_multi_select($multi, 0.5);
        } while ($status === CURLM_OK && $running);
        foreach ($requests as $id => $request) {
            $html = curl_multi_getcontent($request);
            if (curl_getinfo($request, CURLINFO_HTTP_CODE) === 200 && is_string($html)
                && preg_match('~"publishDate"\s*:\s*"(\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2}))?)"~', $html, $match)) {
                $dates[$id] = $match[1];
            }
            curl_multi_remove_handle($multi, $request);
        }
        curl_multi_close($multi);
    }
    return $dates;
}

function youtube_search(array $input): array {
    $keyword = trim((string)($input['keyword'] ?? ''));
    if ($keyword === '' || mb_strlen($keyword) > 200) {
        throw new InvalidArgumentException('Enter a keyword of up to 200 characters.');
    }
    $hours = (int)($input['hours'] ?? 0);
    if (!in_array($hours, TIMELINES, true)) {
        throw new InvalidArgumentException('Choose a supported timeline.');
    }
    [$from, $to] = scan_dates($input, $hours);
    $utc = new DateTimeZone('UTC');
    $cutoff = $hours ? new DateTimeImmutable("-{$hours} hours", $utc) : null;
    $url = 'https://www.youtube.com/results?' . http_build_query(['search_query' => $keyword, 'hl' => 'en']);
    $request = curl_init($url);
    curl_setopt_array($request, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_ENCODING => '']);
    $body = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_HTTP_CODE);
    if ($status !== 200 || !is_string($body)
        || !preg_match('~\bytInitialData\s*=\s*(\{.*?\})\s*;\s*</script>~s', $body, $matches)) {
        json_response(['error' => 'The public YouTube search page is currently unavailable. Try again later.'], 502);
    }

    $data = json_decode($matches[1], true);
    $sections = $data['contents']['twoColumnSearchResultsRenderer']['primaryContents']['sectionListRenderer']['contents'] ?? null;
    if (!is_array($sections)) {
        json_response(['error' => 'YouTube returned a search page format Blog Maker could not read.'], 502);
    }
    $videos = [];
    foreach ($sections as $section) {
        foreach ($section['itemSectionRenderer']['contents'] ?? [] as $entry) {
            $video = $entry['videoRenderer'] ?? [];
            $id = $video['videoId'] ?? '';
            if (!preg_match('/^[A-Za-z0-9_-]{11}$/D', $id)) continue;
            $videos[$id] = [
                'title' => implode('', array_column($video['title']['runs'] ?? [], 'text')),
                'url' => 'https://www.youtube.com/watch?v=' . $id,
                'published_text' => $video['publishedTimeText']['simpleText'] ?? '',
            ];
        }
    }
    $dates = youtube_publish_dates($videos);
    $excludedUnknown = 0;
    foreach ($videos as $id => &$video) {
        $date = $dates[$id] ?? '';
        $video['published_at'] = $date;
        if ($from === null && !$cutoff) continue;
        if ($date === '') {
            $excludedUnknown++;
            unset($videos[$id]);
            continue;
        }
        $published = new DateTimeImmutable($date, $utc);
        $day = $published->setTimezone($utc)->format('Y-m-d');
        if ($cutoff && strlen($date) === 10 && $day === $cutoff->format('Y-m-d')) {
            $excludedUnknown++;
            unset($videos[$id]);
            continue;
        }
        if (($cutoff && $published < $cutoff) || ($from !== null && ($day < $from || $day > $to))) {
            unset($videos[$id]);
        }
    }
    unset($video);
    return ['videos' => array_values($videos), 'excluded_unknown' => $excludedUnknown];
}

try {
    $client = $_SERVER['REMOTE_ADDR'] ?? '';
    $hostHeader = $_SERVER['HTTP_HOST'] ?? '';
    $appOrigin = $config['app_origin'];
    if ($appOrigin !== '') {
        if (empty($_SERVER['REMOTE_USER']) || strtolower($hostHeader) !== substr(strtolower($appOrigin), 8)) {
            json_response(['error' => 'Open Blog Maker at its configured HTTPS address.'], 403);
        }
    } elseif (!in_array($client, ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)
        || !preg_match('/\A(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?\z/i', $hostHeader)) {
        json_response(['error' => 'Open Blog Maker on localhost.'], 403);
    }
    $action = $_GET['action'] ?? input_data()['action'] ?? '';
    $writeActions = ['scan', 'batch_scan', 'stop', 'batch_stop', 'delete', 'clear_history',
        'quick_link_add', 'quick_link_delete', 'quick_keyword_add', 'quick_keyword_delete',
        'blog_generate', 'blog_regenerate', 'blog_create', 'blog_delete', 'blog_enqueue', 'blog_queue_remove'];
    if (in_array($action, $writeActions, true)) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Allow: POST');
            json_response(['error' => 'Use POST for this action.'], 405);
        }
        $scheme = !empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off' ? 'https' : 'http';
        if (strtolower($_SERVER['HTTP_ORIGIN'] ?? '') !== strtolower($appOrigin ?: $scheme . '://' . $hostHeader)) {
            json_response(['error' => 'Open Blog Maker in the same browser origin before making changes.'], 403);
        }
    }
    if ($action === 'youtube_search') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Use POST for YouTube Search.'], 405);
        json_response(youtube_search(input_data()));
    }
    if ($action === 'youtube_export' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = input_data();
        $format = $input['format'] ?? 'xlsx';
        if (!in_array($format, ['txt', 'xlsx'], true)) throw new InvalidArgumentException('Choose TXT or XLSX.');
        $videos = $input['videos'] ?? [];
        if (!is_array($videos) || !$videos || count($videos) > 100) {
            throw new InvalidArgumentException('Choose videos to export.');
        }
        $rows = [];
        foreach ($videos as $video) {
            if (!is_array($video) || !preg_match('~^https://www\.youtube\.com/watch\?v=[A-Za-z0-9_-]{11}$~D', (string)($video['url'] ?? ''))) {
                throw new InvalidArgumentException('Invalid YouTube video link.');
            }
            $rows[] = [
                'title' => mb_substr((string)($video['title'] ?? ''), 0, 500),
                'url' => $video['url'],
                'published' => mb_substr((string)($video['published'] ?? ''), 0, 100),
            ];
        }
        if ($format === 'txt') {
            export_text(implode("\r\n", array_map(static fn(array $row): string => implode("\t", $row), $rows)), 'youtube-videos', 'youtube');
        }
        export_excel($config, $rows, 'youtube-videos', 'youtube');
    }
    if ($action === 'blog_cli_status') {
        try {
            $codex = call_codex_blog($config, 'status');
        } catch (RuntimeException $error) {
            $codex = ['installed' => false, 'ready' => false, 'error' => $error->getMessage()];
        }
        json_response($codex);
    }

    $pdo = db();

    if ($action === 'activity_report') {
        $days = filter_var($_GET['days'] ?? 7, FILTER_VALIDATE_INT);
        if (!in_array($days, ACTIVITY_RANGES, true)) throw new InvalidArgumentException('Choose a 7, 14 or 30 day report.');
        $report = activity_report($pdo, $days);
        if (($_GET['format'] ?? '') === 'csv') download_activity_report($report);
        header('Cache-Control: no-store');
        json_response($report);
    }

    if ($action === 'page_idea') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id < 1) throw new InvalidArgumentException('Choose a scan result.');
        json_response(['idea' => find_page_idea($pdo, $id)]);
    }

    if (in_array($action, ['blogs', 'blog', 'blog_generate', 'blog_regenerate', 'blog_create', 'blog_delete', 'blog_download', 'blog_enqueue', 'blog_queue', 'blog_queue_remove'], true)) {
        $write = in_array($action, ['blog_generate', 'blog_regenerate', 'blog_create', 'blog_delete'], true);
        $write = $write || in_array($action, ['blog_enqueue', 'blog_queue_remove'], true);
        if ($write && ($_SERVER['REQUEST_METHOD'] !== 'POST'
            || !str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json'))) {
            json_response(['error' => 'Send a JSON POST for this action.'], 405);
        }
        ensure_blog_drafts_table($pdo);
        if ($action === 'blog_queue') json_response(blog_queue_payload($pdo));
        if ($action === 'blog_queue_remove') {
            ensure_blog_jobs_table($pdo);
            $id = filter_var(input_data()['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) throw new InvalidArgumentException('Choose a valid queue entry.');
            $stmt = $pdo->prepare("DELETE FROM blog_jobs WHERE id = ? AND status IN ('queued', 'completed', 'failed')");
            $stmt->execute([$id]);
            if (!$stmt->rowCount()) json_response(['error' => 'This task is running or has already been removed.'], 409);
            json_response(['success' => true]);
        }
        if ($action === 'blog_enqueue') {
            $input = input_data();
            $type = (string)($input['type'] ?? '');
            $payload = $input['payload'] ?? null;
            if (!is_array($payload)) throw new InvalidArgumentException('Send a valid blog task.');
            json_response(enqueue_blog_job($pdo, $config, $type, $payload), 202);
        }
        if ($action === 'blogs') {
            $blogs = $pdo->query("SELECT id, title, source_url, created_at, JSON_UNQUOTE(JSON_EXTRACT(content_json, '$.direct.brand')) AS brand_key
                FROM blog_drafts ORDER BY id DESC")->fetchAll();
            foreach ($blogs as &$blog) {
                unset($blog['source_url']);
                $blog['brand'] = blog_brand((string)$blog['brand_key']);
                unset($blog['brand_key']);
            }
            unset($blog);
            json_response(['blogs' => $blogs]);
        }
        if ($action === 'blog_create') {
            $input = input_data();
            json_response(enqueue_blog_job($pdo, $config, 'create', $input), 202);
        }
        if ($action === 'blog_generate') {
            $input = input_data();
            json_response(enqueue_blog_job($pdo, $config, 'generate', $input), 202);
        }
        if ($action === 'blog_regenerate') {
            $input = input_data();
            json_response(enqueue_blog_job($pdo, $config, 'regenerate', $input), 202);
        }
        if ($action === 'blog_delete') {
            $stmt = $pdo->prepare('DELETE FROM blog_drafts WHERE id = ?');
            $stmt->execute([(int)(input_data()['id'] ?? 0)]);
            json_response(['success' => true]);
        }
        $stmt = $pdo->prepare('SELECT id, title, source_url, content_json, created_at FROM blog_drafts WHERE id = ?');
        $stmt->execute([(int)($_GET['id'] ?? 0)]);
        $draft = $stmt->fetch();
        if (!$draft) json_response(['error' => 'This blog draft could not be found.'], 404);
        $draft['content'] = json_decode($draft['content_json'], true, 512, JSON_THROW_ON_ERROR);
        $draft['brand'] = blog_brand($draft['content']['direct']['brand'] ?? 'toppersexam');
        unset($draft['content_json']);
        unset($draft['source_url'], $draft['content']['seo']['schema']['citation']);
        if ($action === 'blog_download') {
            $format = $_GET['format'] ?? '';
            if (!in_array($format, ['html', 'txt', 'csv'], true)) throw new InvalidArgumentException('Choose HTML, TXT or CSV.');
            track_download('blog', $format);
            download_blog($draft, $format);
        }
        json_response(['blog' => $draft]);
    }

    if (in_array($action, ['sites', 'scan', 'batch_scan'], true)) {
        $pdo->exec('ALTER TABLE scans ADD COLUMN IF NOT EXISTS date_from DATE NULL, ADD COLUMN IF NOT EXISTS date_to DATE NULL');
    }

    if ($action === 'sites') {
        expire_stale_scans($pdo);
        json_response(['sites' => list_sites($pdo)]);
    }

    if ($action === 'results') {
        expire_stale_scans($pdo);
        $domain = strtolower(trim((string)($_GET['domain'] ?? '')));
        $empty = ['scan' => null, 'results' => [], 'pagination' => ['page' => 1, 'per_page' => PAGE_SIZE, 'total' => 0, 'total_pages' => 1]];
        if ($domain === '') json_response($empty);
        $stmt = $pdo->prepare('SELECT * FROM scans WHERE domain = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$domain]);
        $scan = $stmt->fetch();
        if (!$scan) json_response($empty);

        $where = 'scan_id = ?';
        $params = [$scan['id']];
        [$keywordSql, $keywordParams, $keywordMatches] = keyword_filter($pdo, (int)$scan['id'], (string)($scan['keyword'] ?? ''));
        if ($keywordSql !== '') {
            $where .= " AND {$keywordSql}";
            array_push($params, ...$keywordParams);
            $scan['result_count'] = $keywordMatches;
        }
        $search = trim((string)($_GET['q'] ?? ''));
        if ($search !== '') {
            $where .= ' AND (title LIKE ? OR url LIKE ?)';
            $like = '%' . addcslashes($search, '%_\\') . '%';
            array_push($params, $like, $like);
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM pages WHERE {$where}");
        $stmt->execute($params);
        $total = (int)$stmt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / PAGE_SIZE));
        $page = min(max(1, (int)($_GET['page'] ?? 1)), $totalPages);

        ensure_blog_drafts_table($pdo);
        ensure_page_ideas_table($pdo);
        $stmt = $pdo->prepare(sprintf(
            'SELECT id, url, title, lastmod, (SELECT id FROM blog_drafts WHERE source_hash = UNHEX(SHA2(pages.url, 256))) AS blog_id,
             (SELECT idea FROM page_ideas WHERE page_id = pages.id) AS idea
             FROM pages WHERE %s ORDER BY id ASC LIMIT %d OFFSET %d',
            $where, PAGE_SIZE, ($page - 1) * PAGE_SIZE
        ));
        $stmt->execute($params);
        json_response([
            'scan' => $scan,
            'results' => $stmt->fetchAll(),
            'pagination' => ['page' => $page, 'per_page' => PAGE_SIZE, 'total' => $total, 'total_pages' => $totalPages],
        ]);
    }

    if ($action === 'scan') {
        $input = input_data();
        [$site, $domain, $segment] = normalize_site((string)($input['site'] ?? ''));
        $hours = (int)($input['hours'] ?? 0);
        $keyword = normalize_keywords((string)($input['keyword'] ?? ''));
        [$dateFrom, $dateTo] = scan_dates($input, $hours);
        if (!in_array($hours, TIMELINES, true)) {
            throw new InvalidArgumentException('Choose a supported timeline.');
        }

        expire_stale_scans($pdo);
        ensure_keyword_column($pdo);
        [$scanId, $created] = queue_scan($pdo, $site, $domain, $segment, $hours, $keyword, $dateFrom, $dateTo);
        if (!$created) {
            json_response(['success' => true, 'message' => 'A scan for this site is already running.', 'domain' => $domain, 'scan_id' => $scanId], 202);
        }

        try {
            launch_scan_jobs($config, [['scan_id' => $scanId, 'site' => $site, 'hours' => $hours, 'segment' => $segment]]);
        } catch (Throwable $e) {
            $pdo->prepare("UPDATE scans SET status = 'failed', error_message = ? WHERE id = ? AND status = 'running' AND phase IS NULL")
                ->execute([mb_substr($e->getMessage(), 0, 500), $scanId]);
            throw $e;
        }

        json_response(['success' => true, 'message' => 'Scan submitted.', 'domain' => $domain, 'scan_id' => $scanId], 202);
    }

    // Batch scan: launch multiple sites concurrently with throttling
    if ($action === 'batch_scan') {
        $input = input_data();
        $sites = (array)($input['sites'] ?? []);
        $hours = (int)($input['hours'] ?? 0);
        $keyword = normalize_keywords((string)($input['keyword'] ?? ''));
        [$dateFrom, $dateTo] = scan_dates($input, $hours);
        if (!in_array($hours, TIMELINES, true)) {
            throw new InvalidArgumentException('Choose a supported timeline.');
        }
        if (empty($sites)) {
            throw new InvalidArgumentException('Select at least one site to scan.');
        }
        if (count($sites) > 20) {
            throw new InvalidArgumentException('You can scan up to 20 sites at once.');
        }

        expire_stale_scans($pdo);
        ensure_keyword_column($pdo);

        $launched = [];
        $skipped = [];
        $failed = [];
        $jobs = [];

        foreach ($sites as $rawSite) {
            try {
                [$site, $domain, $segment] = normalize_site((string)$rawSite);
            } catch (Throwable $e) {
                $failed[] = ['site' => (string)$rawSite, 'error' => $e->getMessage()];
                continue;
            }

            try {
                [$scanId, $created] = queue_scan($pdo, $site, $domain, $segment, $hours, $keyword, $dateFrom, $dateTo);
            } catch (Throwable $e) {
                $failed[] = ['site' => $domain, 'error' => $e->getMessage()];
                continue;
            }
            if (!$created) {
                $skipped[] = ['site' => $domain, 'reason' => 'Already scanning'];
                continue;
            }
            $jobs[] = ['scan_id' => $scanId, 'site' => $site, 'hours' => $hours, 'segment' => $segment];
            $launched[] = ['site' => $domain, 'scan_id' => $scanId];
        }
        if ($jobs) {
            try {
                launch_scan_jobs($config, $jobs);
            } catch (Throwable $e) {
                $stmt = $pdo->prepare("UPDATE scans SET status = 'failed', error_message = ? WHERE id = ? AND status = 'running' AND phase IS NULL");
                foreach ($launched as $scan) {
                    $stmt->execute([mb_substr($e->getMessage(), 0, 500), $scan['scan_id']]);
                    $failed[] = ['site' => $scan['site'], 'error' => $e->getMessage()];
                }
                $launched = [];
            }
        }

        // Generate a batch ID from the launched scan IDs
        $allIds = array_map(fn($s) => $s['scan_id'], $launched);
        $batchId = !empty($allIds) ? implode(',', $allIds) : '';

        json_response([
            'success' => true,
            'batch_id' => $batchId,
            'launched' => $launched,
            'skipped' => $skipped,
            'failed' => $failed,
            'max_concurrent' => max_concurrent_scans(),
        ], 202);
    }

    if ($action === 'batch_status') {
        $scanIds = array_values(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? '')))));
        if (empty($scanIds)) json_response(['scans' => []]);

        expire_stale_scans($pdo);

        $placeholders = implode(',', array_fill(0, count($scanIds), '?'));
        $stmt = $pdo->prepare("SELECT id, site_url, domain, timeline_hours, status, phase, result_count, sitemaps_checked, urls_found, error_message, stop_requested, keyword, created_at FROM scans WHERE id IN ({$placeholders})");
        $stmt->execute($scanIds);
        $scans = $stmt->fetchAll();

        $allDone = true;
        foreach ($scans as $s) {
            if ($s['status'] === 'running') {
                $allDone = false;
                break;
            }
        }

        json_response([
            'scans' => $scans,
            'all_done' => $allDone,
            'running_count' => running_scan_count($pdo),
            'max_concurrent' => max_concurrent_scans(),
        ]);
    }

    if ($action === 'stop') {
        $input = input_data();
        $domain = strtolower(trim((string)($input['domain'] ?? '')));
        if ($domain === '' || !preg_match('/^[a-z0-9.-]+$/i', $domain)) {
            throw new InvalidArgumentException('Select a valid site to stop.');
        }
        $stmt = $pdo->prepare("UPDATE scans SET stop_requested = 1 WHERE domain = ? AND status = 'running'");
        $stmt->execute([$domain]);
        json_response(['success' => true, 'stopping' => $stmt->rowCount() > 0, 'domain' => $domain]);
    }

    // Stop all scans in a batch
    if ($action === 'batch_stop') {
        $scanIds = array_values(array_filter(array_map('intval', explode(',', (string)(input_data()['ids'] ?? '')))));
        if (empty($scanIds)) json_response(['success' => true, 'stopped' => 0]);
        $placeholders = implode(',', array_fill(0, count($scanIds), '?'));
        $stmt = $pdo->prepare("UPDATE scans SET stop_requested = 1 WHERE id IN ({$placeholders}) AND status = 'running'");
        $stmt->execute($scanIds);
        json_response(['success' => true, 'stopped' => $stmt->rowCount()]);
    }

    if ($action === 'delete') {
        $input = input_data();
        $domain = strtolower(trim((string)($input['domain'] ?? '')));
        if ($domain === '' || !preg_match('/^[a-z0-9.-]+$/i', $domain)) {
            throw new InvalidArgumentException('Select a valid saved site to delete.');
        }
        $stmt = $pdo->prepare('DELETE FROM scans WHERE domain = ?');
        $stmt->execute([$domain]);
        json_response(['success' => true, 'deleted_scans' => $stmt->rowCount(), 'domain' => $domain]);
    }

    if ($action === 'clear_history') {
        $deleted = $pdo->exec("DELETE FROM scans WHERE status <> 'running'");
        json_response(['success' => true, 'deleted_scans' => (int)$deleted]);
    }

    if ($action === 'export') {
        $domain = strtolower(trim((string)($_GET['domain'] ?? '')));
        if ($domain === '') throw new InvalidArgumentException('Select a site before exporting.');
        $stmt = $pdo->prepare('SELECT * FROM scans WHERE domain = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$domain]);
        $scan = $stmt->fetch();
        if (!$scan) throw new RuntimeException('No saved scan exists for this site.');
        if ($scan['status'] === 'running') throw new InvalidArgumentException('Wait for the scan to finish before exporting.');
        [$keywordSql, $keywordParams] = keyword_filter($pdo, (int)$scan['id'], (string)($scan['keyword'] ?? ''));
        $stmt = $pdo->prepare('SELECT url, title, lastmod FROM pages WHERE scan_id = ?' . ($keywordSql !== '' ? " AND {$keywordSql}" : '') . ' ORDER BY id ASC');
        $stmt->execute([$scan['id'], ...$keywordParams]);
        $rows = $stmt->fetchAll();
        $filename = preg_replace('/[^a-z0-9.-]+/i', '-', $domain) . '-pages';
        if (($_GET['format'] ?? '') === 'txt') {
            // One page per line: title, a gap of spaces, then the link.
            $lines = array_map(static function (array $row): string {
                $title = trim((string)preg_replace('/\s+/u', ' ', (string)$row['title']));
                return $title === '' ? $row['url'] : "{$title}     {$row['url']}";
            }, $rows);
            export_text(implode("\r\n", $lines) . "\r\n", $filename, 'scan');
        }
        export_excel($config, $rows, $filename, 'scan');
    }

    if (in_array($action, ['quick_links', 'quick_link_add', 'quick_link_delete'], true)) {
        ensure_quick_links_table($pdo);
        if ($action === 'quick_link_add') {
            [$site, , $segment] = normalize_site((string)(input_data()['site'] ?? ''));
            $value = preg_replace('~^https?://~', '', $site) . ($segment !== '' ? "/{$segment}" : '');
            $stmt = $pdo->prepare('SELECT 1 FROM quick_links WHERE site = ?');
            $stmt->execute([$value]);
            if ($stmt->fetch()) throw new InvalidArgumentException("{$value} is already in your quick links.");
            $pdo->prepare('INSERT INTO quick_links (site) VALUES (?)')->execute([$value]);
        }
        if ($action === 'quick_link_delete') {
            $pdo->prepare('DELETE FROM quick_links WHERE id = ?')->execute([(int)(input_data()['id'] ?? 0)]);
        }
        json_response(quick_links_payload($pdo));
    }

    if (in_array($action, ['quick_keywords', 'quick_keyword_add', 'quick_keyword_delete'], true)) {
        ensure_quick_keywords_table($pdo);
        if ($action === 'quick_keyword_add') {
            // Accepts one keyword or a comma-separated list; existing ones are skipped.
            $terms = array_values(array_filter(explode(',', normalize_keywords((string)(input_data()['keyword'] ?? ''))), 'strlen'));
            if (!$terms) throw new InvalidArgumentException('Enter a keyword.');
            $insert = $pdo->prepare('INSERT IGNORE INTO quick_keywords (keyword) VALUES (?)');
            $added = 0;
            foreach ($terms as $term) {
                $insert->execute([$term]);
                $added += $insert->rowCount();
            }
            if ($added === 0) {
                throw new InvalidArgumentException(count($terms) === 1 ? "\"{$terms[0]}\" is already in your quick keywords." : 'All of those keywords are already saved.');
            }
            json_response(quick_keywords_payload($pdo) + ['added' => $added, 'skipped' => count($terms) - $added]);
        }
        if ($action === 'quick_keyword_delete') {
            $pdo->prepare('DELETE FROM quick_keywords WHERE id = ?')->execute([(int)(input_data()['id'] ?? 0)]);
        }
        json_response(quick_keywords_payload($pdo));
    }

    json_response(['error' => 'Unknown action.'], 404);
} catch (InvalidArgumentException $e) {
    json_response(['error' => $e->getMessage()], 422);
} catch (PDOException $e) {
    json_response(['error' => 'Database connection failed. Check config.php and import schema.sql. Details: ' . $e->getMessage()], 500);
} catch (Throwable $e) {
    json_response(['error' => $e->getMessage()], 500);
}
