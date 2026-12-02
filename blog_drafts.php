<?php
declare(strict_types=1);
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/page_ideas.php';

require_once __DIR__ . '/blog_ai.php';

function ensure_blog_drafts_table(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS blog_drafts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        source_hash BINARY(32) NOT NULL UNIQUE,
        source_url TEXT NOT NULL,
        title VARCHAR(500) NOT NULL,
        content_json MEDIUMTEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function fetch_blog_source(string $url): string {
    if (!function_exists('curl_init')) {
        // XAMPP can load cURL in CLI PHP even when its Apache module cannot.
        $php = dirname((string)php_ini_loaded_file()) . DIRECTORY_SEPARATOR . 'php.exe';
        if (PHP_OS_FAMILY !== 'Windows' || PHP_SAPI === 'cli' || !is_file($php)) {
            throw new RuntimeException('Source fetching requires the PHP cURL extension.');
        }
        $process = proc_open([$php, __FILE__, '--fetch-source'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        if (!is_resource($process)) throw new RuntimeException('The source fetcher could not start.');
        fwrite($pipes[0], $url);
        fclose($pipes[0]);
        $body = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new InvalidArgumentException(trim($error) ?: 'The source page could not be reached.');
        }
        return $body;
    }

    $deadline = microtime(true) + 18;
    for ($hop = 0; $hop <= 4; $hop++) {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $port = $scheme === 'https' ? 443 : 80;
        $isIp = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        if (!in_array($scheme, ['https', 'http'], true)
            || (!$isIp && !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*$/D', $host))
            || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)
            || isset($parts['user']) || isset($parts['pass']) || ($parts['port'] ?? $port) !== $port) {
            throw new InvalidArgumentException('The source must be a public HTTP or HTTPS page.');
        }

        // Pin the checked address and repeat the check for each redirect.
        $ips = $isIp ? [$host] : (gethostbynamel($host) ?: []);
        $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        $publicIps = array_filter($ips, static fn(string $ip): bool =>
            filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | $flags) !== false
            && !preg_match('/^(?:100\.(?:6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|192\.(?:0\.0|88\.99)\.|198\.(?:18|19)\.)/', $ip)
            && (int)$ip < 224
        );
        if (!$publicIps) throw new InvalidArgumentException('The source does not have a reachable public address.');
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) break;

        $body = '';
        $tooLarge = false;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_RESOLVE => ["{$host}:{$port}:" . reset($publicIps)],
            CURLOPT_CONNECTTIMEOUT_MS => min(5000, (int)ceil($remaining * 1000)),
            CURLOPT_TIMEOUT_MS => (int)ceil($remaining * 1000),
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36',
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge): int {
                if (strlen($body) + strlen($chunk) > 4 * 1024 * 1024) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $redirect = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
        $type = (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
        curl_close($curl);
        if ($ok && $status >= 300 && $status < 400 && $redirect) {
            $url = $redirect;
            continue;
        }
        if ($tooLarge) throw new InvalidArgumentException('The source page is too large to generate a draft.');
        if (!$ok || $status < 200 || $status >= 300) {
            throw new InvalidArgumentException($status >= 400 ? "The source page returned HTTP {$status}." : 'The source page could not be reached.');
        }
        if (!preg_match('~^(?:text/html|application/xhtml\+xml)(?:;|$)~i', $type) || trim($body) === '') {
            throw new InvalidArgumentException('The source did not return a readable HTML page.');
        }
        return $body;
    }
    throw new InvalidArgumentException('The source took too long or redirected too many times.');
}

function blog_text(string $text, int $limit): string {
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    return mb_strimwidth($text, 0, $limit, '…', 'UTF-8');
}

function source_xpath(string $html): DOMXPath {
    $doc = new DOMDocument();
    $html = mb_scrub($html, 'UTF-8');
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($doc);
}

function source_content_node(DOMXPath $xpath): ?DOMNode {
    foreach (iterator_to_array($xpath->query('//script|//style|//nav|//aside|//footer|//form|//noscript|//template|//*[@hidden]')) as $node) {
        $node->parentNode?->removeChild($node);
    }

    foreach ([
        '//*[@itemprop="articleBody"]',
        '//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ") or contains(concat(" ", normalize-space(@class), " "), " post-content ")]',
        '//article', '//main', '//body',
    ] as $selector) {
        $content = $xpath->query($selector)->item(0);
        if ($content) return $content;
    }
    return null;
}

function extract_blog_source(string $html, string $fallbackTitle, bool $includeLinks = false): array {
    $xpath = source_xpath($html);
    $content = source_content_node($xpath);
    if (!$content) throw new InvalidArgumentException('No readable article content was found at the source.');

    $titleNode = $xpath->query('.//h1', $content)->item(0) ?? $xpath->query('//h1')->item(0);
    $title = blog_text($titleNode?->textContent ?? '', 500)
        ?: blog_text($fallbackTitle, 500)
        ?: blog_text($xpath->evaluate('string(//title)'), 500);
    $blocks = [];
    $headings = [];
    $seenText = [];
    $textBudget = 18000;
    $tables = [];
    $heading = '';
    foreach ($xpath->query('.//h2|.//h3|.//h4|.//table[not(ancestor::table)]|.//p[not(ancestor::table)]|.//li[not(ancestor::table)]', $content) as $node) {
        if (in_array($node->nodeName, ['h2', 'h3', 'h4'], true)) {
            if ($xpath->evaluate('boolean(ancestor::table)', $node)) continue;
            $heading = blog_text($node->textContent, 180);
            if ($heading !== '') $headings[] = ['level' => $node->nodeName, 'text' => $heading];
        } elseif ($node->nodeName === 'table') {
            if (count($tables) >= 10) continue;
            $rows = [];
            foreach ($xpath->query('./tr|./thead/tr|./tbody/tr|./tfoot/tr', $node) as $tr) {
                $cells = [];
                foreach ($xpath->query('./td|./th', $tr) as $cell) {
                    $cells[] = [
                        'text' => blog_text($cell->textContent, 180),
                        'header' => $cell->nodeName === 'th',
                        'colspan' => max(1, min(12, (int)$cell->getAttribute('colspan'))),
                        'rowspan' => max(1, min(30, (int)$cell->getAttribute('rowspan'))),
                    ];
                    if (count($cells) >= 12) break;
                }
                if ($cells && array_filter(array_column($cells, 'text'), 'strlen')) $rows[] = $cells;
                if (count($rows) >= 30) break;
            }
            if ($rows) {
                $caption = blog_text($xpath->evaluate('string(./caption)', $node), 180);
                $tables[] = ['title' => $caption ?: $heading, 'rows' => $rows];
            }
        } elseif ($textBudget > 80) {
            $text = blog_text($node->textContent, min(1600, $textBudget));
            if (mb_strlen($text) < 12 || isset($seenText[$text])) continue;
            $seenText[$text] = true;
            $blocks[] = ['heading' => $heading, 'type' => $node->nodeName, 'text' => $text];
            $textBudget -= mb_strwidth($text) + mb_strwidth($heading);
        }
    }
    if ($title === '' || (!$tables && $textBudget > 17880)) {
        throw new InvalidArgumentException('The source did not contain enough readable article text or table data.');
    }

    $source = [
        'title' => $title,
        'meta_description' => blog_text($xpath->evaluate('string(//meta[@name="description"]/@content)'), 500),
        'headings' => $headings,
        'blocks' => $blocks,
        'tables' => $tables,
    ];
    if ($includeLinks) {
        foreach ($xpath->query('.//a[@href]', $content) as $link) {
            $href = trim($link->getAttribute('href'));
            if (is_allowed_section_blog_url($href, true)) {
                $source['links'][$href] = blog_text($link->textContent, 120);
            }
            if (count($source['links'] ?? []) >= 25) break;
        }
    }
    return $source;
}

function blog_colon_section(string $heading, array $rows): ?array {
    $lines = [];
    foreach ($rows as $row) {
        if (!is_array($row) || !array_is_list($row)) continue;
        $fields = array_map(static fn($value): string => is_string($value) ? blog_text($value, 180) : '', $row);
        if (count(array_filter($fields, 'strlen')) >= 2) $lines[] = implode(':', $fields);
    }
    $heading = blog_text($heading, 180);
    return $lines && $heading !== '' ? [
        'heading' => $heading,
        'paragraphs' => array_values(array_unique($lines)),
        'table_indexes' => [],
    ] : null;
}

function blog_source_table_sections(array $tables, bool $includeColumns = false): array {
    $sections = [];
    foreach ($tables as $table) {
        $rows = [];
        $columns = [];
        foreach ($table['rows'] as $row) {
            if (in_array(false, array_column($row, 'header'), true)) {
                $rows[] = array_column($row, 'text');
            } elseif ($includeColumns && !$rows && count($row) > 1) {
                $columns = array_column($row, 'text');
            }
        }
        $section = blog_colon_section($table['title'] ?: 'Reference table', $rows);
        if ($section !== null) {
            if ($includeColumns) $section['columns'] = $columns;
            $sections[] = $section;
        }
    }
    return $sections;
}

function generate_blog_content(array $config, string $url, string $title, array $options, string $idea = ''): array {
    $recruitment = is_recruitment_blog($title, null, $options);
    $source = [
        'topic_title' => $title,
        'description' => $idea,
        'source_url' => $url,
    ];
    try {
        $page = extract_blog_source(fetch_blog_source($url), $title, $recruitment);
    } catch (InvalidArgumentException | RuntimeException $error) {
        throw new RuntimeException('Reference page unavailable: ' . $error->getMessage(), 0, $error);
    }
    $blocks = $page['blocks'];
    $samples = [];
    $count = min(24, count($blocks));
    for ($i = 0; $i < $count; $i++) {
        $index = (int)floor($i * (count($blocks) - 1) / max(1, $count - 1));
        $block = $blocks[$index];
        $block['heading'] = blog_text($block['heading'], 100);
        $block['text'] = blog_text($block['text'], 225);
        $samples[] = $block;
    }
    $tableSections = blog_source_table_sections($page['tables'], $recruitment);
    $referenceTables = [];
    $tableBudget = 4500;
    if ($recruitment) {
        foreach ($tableSections as $index => $section) {
            $referenceTables[] = ['number' => $index + 1, 'title' => $section['heading'], 'columns' => $section['columns'],
                'sample_rows' => array_slice($section['paragraphs'], 0, 3)];
        }
    } else foreach (array_slice($page['tables'], 0, 5) as $table) {
        $rows = [];
        foreach ($table['rows'] as $row) {
            $fields = array_map(static fn($cell) => blog_text($cell['text'], 70), $row);
            $bytes = strlen(json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            if ($bytes > $tableBudget) break;
            $rows[] = $fields;
            $tableBudget -= $bytes;
        }
        if ($rows) $referenceTables[] = ['title' => $table['title'], 'rows' => $rows];
    }
    $source['reference_structure'] = [
        'title' => $page['title'],
        'meta_description' => $page['meta_description'],
        'headings' => array_slice($page['headings'], 0, 30),
        'content_samples' => $samples,
        'tables' => $referenceTables,
    ];
    if (isset($page['links'])) $source['reference_structure']['links'] = $page['links'];
    $article = write_blog_with_ai($config, $source, $options, null, $tableSections);
    $article['topic_based'] = true;
    return encode_blog_draft($article, [], $options, '');
}

function encode_blog_draft(array $article, array $tables, array $options, string $url, ?array $brief = null): array {
    $seo = $article['seo'];
    $brand = blog_brand($brief['brand'] ?? 'toppersexam');
    if (in_array('schema', $options['seo'], true)) {
        $seo['schema'] = [
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            'headline' => $article['title'],
            'description' => $seo['meta_description'] ?? blog_text($article['intro'][0], 160),
            'publisher' => ['@type' => 'Organization', 'name' => $brand['name'] . '.com', 'url' => $brand['url']],
        ];
        if ($url !== '') $seo['schema']['citation'] = $url;
        if ($options['language'] !== 'source') $seo['schema']['inLanguage'] = match ($options['language']) {
            'hinglish' => ['hi', 'en'], 'hindi' => 'hi', 'english' => 'en',
        };
    }
    return [
        'title' => $article['title'],
        'content' => json_encode([
            'intro' => $article['intro'],
            'sections' => $article['sections'],
            'tables' => $tables,
            'options' => $options,
            'seo' => $seo,
            'editorial_version' => $article['editorial_version'] ?? BLOG_EDITORIAL_VERSION,
        ] + (isset($article['topic_based']) ? ['topic_based' => true] : [])
            + (isset($article['landing_page']) ? ['landing_page' => true] : [])
            + (isset($article['language_mix']) ? ['language_mix' => $article['language_mix']] : [])
            + ($brief === null ? [] : ['direct' => $brief]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
    ];
}

function blog_options_match($saved, array $requested): bool {
    if (!is_array($saved)) return false;
    $savedSeo = array_values(array_unique(array_map('strval', is_array($saved['seo'] ?? null) ? $saved['seo'] : [])));
    $requestedSeo = array_values(array_unique(array_map('strval', $requested['seo'] ?? [])));
    sort($savedSeo);
    sort($requestedSeo);
    return ($saved['language'] ?? null) === $requested['language']
        && ($saved['words'] ?? null) === $requested['words']
        && $savedSeo === $requestedSeo
        && ($saved['editorial'] ?? null) === ($requested['editorial'] ?? null);
}

function insert_blog_draft(PDO $pdo, string $hash, string $url, array $draft): array {
    ensure_activity_table($pdo);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('INSERT INTO blog_drafts (source_hash, source_url, title, content_json)
            VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
        $stmt->execute([$hash, $url, $draft['title'], $draft['content']]);
        $id = (int)$pdo->lastInsertId();
        $created = $stmt->rowCount() === 1;
        if ($created) record_activity($pdo, 'blog', $id);
        $pdo->commit();
        return ['id' => $id, 'created' => $created];
    } catch (Throwable $error) {
        $pdo->rollBack();
        throw $error;
    }
}

function generate_blog_draft(PDO $pdo, array $config, int $pageId, array $options): array {
    ensure_page_ideas_table($pdo);
    $stmt = $pdo->prepare('SELECT p.url, p.title, i.idea FROM pages p LEFT JOIN page_ideas i ON i.page_id = p.id WHERE p.id = ?');
    $stmt->execute([$pageId]);
    $page = $stmt->fetch();
    if (!$page) throw new InvalidArgumentException('This scan result could not be found.');
    $url = $page['url'];
    $hash = hash('sha256', $url, true);

    $stmt = $pdo->prepare('SELECT id, title, content_json FROM blog_drafts WHERE source_hash = ?');
    $stmt->execute([$hash]);
    if ($existing = $stmt->fetch()) {
        $saved = json_decode($existing['content_json'], true, 512, JSON_THROW_ON_ERROR);
        $version = is_recruitment_blog((string)$page['title'], null, $options) ? BLOG_RECRUITMENT_EDITORIAL_VERSION : BLOG_EDITORIAL_VERSION;
        if (!empty($saved['topic_based']) && ($saved['editorial_version'] ?? null) === $version
            && blog_options_match($saved['options'] ?? null, $options)) {
            return ['id' => (int)$existing['id'], 'created' => false];
        }
        $draft = generate_blog_content($config, $url, (string)$page['title'], $options, (string)$page['idea']);
        $stmt = $pdo->prepare('UPDATE blog_drafts SET title = ?, content_json = ?
            WHERE id = ? AND BINARY content_json = BINARY ?');
        $stmt->execute([$draft['title'], $draft['content'], (int)$existing['id'], $existing['content_json']]);
        if ($stmt->rowCount() === 0) throw new InvalidArgumentException('This draft changed while the AI was writing. Open it again to see its current state.');
        return ['id' => (int)$existing['id'], 'created' => false];
    }

    $draft = generate_blog_content($config, $url, (string)$page['title'], $options, (string)$page['idea']);
    return insert_blog_draft($pdo, $hash, $url, $draft);
}

function generate_direct_blog(PDO $pdo, array $config, array $brief, array $options): int {
    $article = write_blog_with_ai($config, ['tables' => []], $options, $brief);
    $draft = encode_blog_draft($article, [], $options, '', $brief);
    return insert_blog_draft($pdo, random_bytes(32), '', $draft)['id'];
}

function regenerate_blog_draft(PDO $pdo, array $config, int $id, $input): void {
    $stmt = $pdo->prepare('SELECT source_url, title, content_json FROM blog_drafts WHERE id = ?');
    $stmt->execute([$id]);
    $saved = $stmt->fetch();
    if (!$saved) throw new InvalidArgumentException('This blog draft could not be found.');

    $content = json_decode($saved['content_json'], true, 512, JSON_THROW_ON_ERROR);
    $savedOptions = $content['options'] ?? null;
    $options = blog_generation_options($input ?? (($savedOptions['language'] ?? 'source') !== 'source' ? $savedOptions : null));
    if (isset($content['direct'])) {
        $brief = direct_blog_brief($content['direct']);
        $article = write_blog_with_ai($config, ['tables' => []], $options, $brief);
        $draft = encode_blog_draft($article, [], $options, '', $brief);
    } else {
        ensure_page_ideas_table($pdo);
        $stmt = $pdo->prepare('SELECT p.title, i.idea FROM pages p LEFT JOIN page_ideas i ON i.page_id = p.id WHERE p.url = ? ORDER BY p.id DESC LIMIT 1');
        $stmt->execute([$saved['source_url']]);
        $page = $stmt->fetch();
        $draft = generate_blog_content($config, $saved['source_url'], $page['title'] ?? $saved['title'], $options, (string)($page['idea'] ?? ''));
    }
    if ($draft['title'] === $saved['title'] && $draft['content'] === $saved['content_json']) return;
    $stmt = $pdo->prepare('UPDATE blog_drafts SET title = ?, content_json = ?
        WHERE id = ? AND BINARY content_json = BINARY ?');
    $stmt->execute([$draft['title'], $draft['content'], $id, $saved['content_json']]);
    if ($stmt->rowCount() === 0) throw new InvalidArgumentException('This draft changed while the AI was writing. Open it again to see its current state.');
}

if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--fetch-source' && realpath($argv[0]) === __FILE__) {
    try {
        fwrite(STDOUT, fetch_blog_source(stream_get_contents(STDIN)));
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage());
        exit(1);
    }
}
