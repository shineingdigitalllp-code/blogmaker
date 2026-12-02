<?php
declare(strict_types=1);

function ensure_page_ideas_table(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS page_ideas (
        page_id BIGINT UNSIGNED PRIMARY KEY,
        idea VARCHAR(200) NOT NULL,
        FOREIGN KEY (page_id) REFERENCES pages (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function short_page_idea(string $text): string {
    $clean = blog_text($text, 160);
    if (!str_ends_with($clean, '…')) return $clean;
    // Truncate at a word boundary when the closing word does not fit.
    return preg_replace('/\s+[^\s]+…$/u', '…', $clean) ?? $clean;
}

function extract_page_idea(string $html, string $title): string {
    $xpath = source_xpath($html);
    $title = mb_strtolower(blog_text($title, 160));
    foreach ([
        '//head/meta[translate(@name, "DESCRIPTION", "description") = "description"]',
        '//head/meta[@property="og:description" or @name="twitter:description"]',
    ] as $selector) {
        foreach ($xpath->query($selector) as $meta) {
            $idea = short_page_idea($meta->getAttribute('content'));
            if (mb_strlen($idea) >= 20 && mb_strtolower($idea) !== $title) return $idea;
        }
    }

    $content = source_content_node($xpath);
    if (!$content) return '';
    foreach ($xpath->query('.//p[not(ancestor::table)]', $content) as $paragraph) {
        $idea = short_page_idea($paragraph->textContent);
        if (mb_strlen($idea) >= 40 && mb_strtolower($idea) !== $title) return $idea;
    }
    return '';
}

function find_page_idea(PDO $pdo, int $pageId): ?string {
    ensure_page_ideas_table($pdo);
    $stmt = $pdo->prepare('SELECT p.url, p.title, i.idea FROM pages p LEFT JOIN page_ideas i ON i.page_id = p.id WHERE p.id = ?');
    $stmt->execute([$pageId]);
    $page = $stmt->fetch();
    if (!$page) return null;
    if ($page['idea'] !== null) return $page['idea'];

    try {
        $idea = extract_page_idea(fetch_blog_source($page['url']), (string)$page['title']);
    } catch (InvalidArgumentException) {
        return null;
    }
    $stmt = $pdo->prepare('INSERT IGNORE INTO page_ideas (page_id, idea) SELECT id, ? FROM pages WHERE id = ?');
    $stmt->execute([$idea, $pageId]);
    return $idea;
}
