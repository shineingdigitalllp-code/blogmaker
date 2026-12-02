<?php
declare(strict_types=1);

function blog_export_table(array $table, string $section = ''): array {
    $rows = [];
    $occupiedUntil = [];
    foreach ($table['rows'] as $index => $cells) {
        $row = [];
        $column = 0;
        foreach ($cells as $cell) {
            while (($occupiedUntil[$column] ?? 0) > $index) {
                $row[$column++] = '';
            }
            $row[$column] = $cell['text'];
            $end = $column + ($cell['colspan'] ?? 1);
            for (; $column < $end; $column++) {
                $occupiedUntil[$column] = $index + ($cell['rowspan'] ?? 1);
                $row[$column] ??= '';
            }
        }
        $rows[] = $row;
    }
    return ['table', $table['title'] ?: $section, $rows];
}

function blog_export_blocks(array $blog): Generator {
    $draft = $blog['content'];
    yield ['title', '', [[$blog['title']]]];
    $brand = blog_brand($draft['direct']['brand'] ?? 'toppersexam');
    yield ['brand', '', [[$brand['name'] . '.com']]];
    if (isset($draft['sections'])) {
        yield ['paragraph', 'Introduction', array_map(static fn($text) => [$text], $draft['intro'])];
        foreach ($draft['sections'] as $section) {
            yield ['paragraph', $section['heading'], array_map(static fn($text) => [$text], $section['paragraphs'])];
            if (!empty($section['list']['items'])) {
                yield ['list', '', array_map(static fn($text) => [$text], $section['list']['items'])];
            }
            if (!empty($section['links'])) {
                yield ['link', '', array_map(static fn($link) => [$link['label'], $link['url']], $section['links'])];
            }
            foreach ($section['table_indexes'] as $index) {
                if (isset($draft['tables'][$index])) yield blog_export_table($draft['tables'][$index], $section['heading']);
            }
        }
    } else {
        if (!empty($draft['facts'])) {
            $facts = $draft['facts'];
            yield ['table', 'Key details', array_map(null, array_keys($facts), array_values($facts))];
        }
        foreach ($draft['tables'] ?? [] as $table) yield blog_export_table($table);
        if (!empty($draft['topics'])) {
            yield ['table', 'Topics covered in the source', array_map(static fn($text) => [$text], $draft['topics'])];
        }
    }
    $seo = $draft['seo'] ?? [];
    $labels = ['meta_title' => 'Meta Title', 'meta_description' => 'Meta Description', 'keywords' => 'Keywords', 'slug' => 'SEO Slug'];
    $details = [];
    foreach ($labels as $key => $label) {
        if (isset($seo[$key])) $details[] = [$label, is_array($seo[$key]) ? implode(', ', $seo[$key]) : $seo[$key]];
    }
    if ($details) yield ['SEO', 'SEO details', $details];
    if (!empty($seo['faq'])) {
        yield ['FAQ', 'Frequently asked questions', array_map(static fn($pair) => [$pair['question'], $pair['answer']], $seo['faq'])];
    }
    if (!empty($seo['schema'])) {
        yield ['schema', 'Schema (JSON-LD)', [[json_encode($seo['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)]]];
    }
}

function blog_article_html(array $blog): Generator {
    $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $element = static fn(string $tag, string $text): string => "<{$tag}>" . $escape($text) . "</{$tag}>\n";
    $draft = $blog['content'];
    $landing = !empty($draft['landing_page']);
    if ($landing) {
        $seo = $draft['seo'];
        $lang = ($draft['options']['language'] ?? '') === 'hindi' ? 'hi' : 'en';
        yield "<!doctype html>\n<html lang=\"{$lang}\">\n<head>\n<meta charset=\"utf-8\">\n";
        yield $element('title', $seo['meta_title'] ?? $blog['title']);
        foreach (['meta_description' => 'description', 'keywords' => 'keywords', 'slug' => 'slug'] as $key => $name) {
            if (!isset($seo[$key])) continue;
            $value = is_array($seo[$key]) ? implode(', ', $seo[$key]) : $seo[$key];
            yield "<meta name=\"{$name}\" content=\"" . $escape($value) . "\">\n";
        }
        yield "</head>\n<body>\n<article>\n";
    }
    yield $element('h1', $blog['title']);
    foreach ($draft['intro'] ?? [] as $text) yield $element('p', $text);
    foreach ($draft['sections'] ?? [] as $section) {
        yield $element(($section['level'] ?? 2) === 3 ? 'h3' : 'h2', $section['heading']);
        foreach ($section['paragraphs'] as $text) yield $element('p', $text);
        if (!empty($section['list']['items'])) {
            $tag = $section['list']['ordered'] ? 'ol' : 'ul';
            yield "<{$tag}>\n";
            foreach ($section['list']['items'] as $text) yield $element('li', $text);
            yield "</{$tag}>\n";
        }
        foreach ($section['links'] ?? [] as $link) {
            yield '<p><a href="' . $escape($link['url']) . '">' . $escape($link['label']) . "</a></p>\n";
        }
    }
    if (!isset($draft['sections'])) {
        foreach (blog_export_blocks($blog) as [$type, $heading, $rows]) {
            if ($type !== 'table') continue;
            if ($heading !== '') yield $element('h2', $heading);
            yield "<ul>\n";
            foreach ($rows as $row) yield $element('li', implode(' — ', array_filter($row, 'strlen')));
            yield "</ul>\n";
        }
    }
    if (!empty($draft['seo']['faq'])) {
        $heading = ($draft['options']['language'] ?? '') === 'hindi' ? 'अक्सर पूछे जाने वाले प्रश्न' : 'Frequently asked questions';
        yield $element('h2', $heading);
        foreach ($draft['seo']['faq'] as $pair) {
            yield $element('h3', $pair['question']);
            yield $element('p', $pair['answer']);
        }
    }
    if ($landing) yield "</article>\n</body>\n</html>\n";
}

function download_blog(array $blog, string $format): never {
    $stem = strtolower((string)($blog['content']['seo']['slug'] ?? $blog['title']));
    $stem = trim(substr(preg_replace('/[^a-z0-9]+/', '-', $stem) ?? '', 0, 100), '-');
    if ($stem === '') $stem = 'blog-' . $blog['id'];
    $mime = ['csv' => 'text/csv', 'html' => 'text/html', 'txt' => 'text/plain'];
    header('Content-Type: ' . $mime[$format] . '; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $stem . '.' . $format . '"');
    header('Cache-Control: private, no-store');
    if ($format === 'html') {
        foreach (blog_article_html($blog) as $line) echo $line;
        exit;
    }
    $blocks = iterator_to_array(blog_export_blocks($blog));

    if ($format === 'csv') {
        $output = fopen('php://output', 'wb');
        fwrite($output, "\xEF\xBB\xBF"); // Preserve Hindi text when opening directly in Excel.
        $width = 1;
        foreach ($blocks as [, , $rows]) {
            foreach ($rows as $row) $width = max($width, count($row));
        }
        fputcsv($output, ['Type', 'Section', ...array_map(static fn($n) => "Value {$n}", range(1, $width))], escape: '');
        foreach ($blocks as [$type, $section, $rows]) {
            foreach ($rows as $row) {
                $fields = [$type, $section, ...array_pad($row, $width, '')];
                // Treat source and AI-provided values as text when opened in a spreadsheet.
                $fields = array_map(static fn($value) => preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u', $value) ? "'" . $value : $value, $fields);
                fputcsv($output, $fields, escape: '');
            }
        }
        fclose($output);
    } else {
        foreach ($blocks as [$type, $section, $rows]) {
            if ($section !== '') echo $section . "\n\n";
            foreach ($rows as $row) {
                echo implode($type === 'FAQ' ? "\n" : ' | ', $row) . "\n";
                if (in_array($type, ['paragraph', 'FAQ'], true)) echo "\n";
            }
            echo "\n";
        }
    }
    exit;
}
