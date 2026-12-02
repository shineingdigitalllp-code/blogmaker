import ipaddress
import re
import socket
import ssl
from contextlib import contextmanager
from urllib.parse import urljoin, urlsplit, urlunsplit

from urllib3 import PoolManager, Timeout
from urllib3.exceptions import HTTPError


class CrawlError(ValueError):
    pass


PUBLIC_IPV6 = ipaddress.ip_network('2000::/3')
SPECIAL_IPV6 = tuple(ipaddress.ip_network(prefix) for prefix in ('2001::/23', '2002::/16', '3fff::/20'))
SPECIAL_IPV4 = tuple(ipaddress.ip_network(prefix) for prefix in ('192.0.0.0/24', '192.88.99.0/24'))
POOLS = PoolManager(num_pools=32, maxsize=16, ssl_context=ssl.create_default_context())


def http_url(url):
    try:
        parts = urlsplit(url)
        port = parts.port
        host = parts.hostname.encode('idna').decode('ascii') if parts.hostname else ''
    except ValueError as error:
        raise CrawlError('Invalid crawl URL.') from error
    if (parts.scheme not in ('http', 'https') or not host or parts.username is not None
            or re.search(r'[\\\x00-\x20\x7f]', url) or '%' in host or port == 0):
        raise CrawlError('The crawler requires a public HTTP or HTTPS URL.')
    return parts, host, port or (443 if parts.scheme == 'https' else 80)


def public_address(value):
    address = ipaddress.ip_address(value)
    if not address.is_global or address.is_multicast or address.is_reserved:
        return False
    if address.version == 4:
        return not any(address in network for network in SPECIAL_IPV4)
    return address in PUBLIC_IPV6 and not any(address in network for network in SPECIAL_IPV6)


def public_endpoints(host, port):
    endpoints = socket.getaddrinfo(host, port, type=socket.SOCK_STREAM)
    addresses = dict.fromkeys(endpoint[4][0] for endpoint in endpoints)
    public = [address for address in addresses if public_address(address)]
    if not public:
        raise CrawlError('The website has no public network address.')
    return public


@contextmanager
def fetch(url, headers, timeout):
    for _ in range(6):
        parts, host, port = http_url(url)
        addresses = public_endpoints(host, port)
        default_port = 443 if parts.scheme == 'https' else 80
        authority = f'[{host}]' if ':' in host else host
        if port != default_port:
            authority = f'{authority}:{port}'
        request_headers = {**headers, 'Host': authority}
        target = urlunsplit(('', '', parts.path or '/', parts.query, ''))
        tls = {'server_hostname': host, 'assert_hostname': host} if parts.scheme == 'https' else {}
        for address in addresses:
            # The socket connects to the validated address. TLS and Host use the original hostname.
            pool = POOLS.connection_from_host(address, port, scheme=parts.scheme, pool_kwargs=tls)
            try:
                response = pool.urlopen('GET', target, headers=request_headers, timeout=Timeout(total=timeout),
                                        retries=False, redirect=False, preload_content=False)
                break
            except (HTTPError, OSError) as error:
                last_error = error
        else:
            raise CrawlError('Could not connect to the public website.') from last_error

        try:
            location = response.get_redirect_location()
            if not location:
                yield response
                return
            url = urljoin(url, location)
        finally:
            response.close()
            response.release_conn()
    raise CrawlError('The website redirected too many times.')
