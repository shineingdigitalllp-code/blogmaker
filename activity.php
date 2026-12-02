<?php
declare(strict_types=1);

const ACTIVITY_RANGES = [7, 14, 30];

function ensure_activity_table(PDO $pdo): void {
    static $initialized;
    $initialized ??= new WeakMap();
    if (isset($initialized[$pdo])) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS blog_maker_activity (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        kind ENUM('scan','blog','download','tracking') NOT NULL,
        event_key BIGINT UNSIGNED NULL,
        scope ENUM('scan','blog','youtube') NULL,
        format VARCHAR(8) NULL,
        occurred_at DATETIME NOT NULL,
        UNIQUE KEY activity_event (kind, event_key),
        KEY activity_time (occurred_at)
    ) ENGINE=InnoDB");
    if (!$pdo->query("SELECT 1 FROM blog_maker_activity WHERE kind = 'tracking' AND event_key = 0")->fetchColumn()) {
        $pdo->beginTransaction();
        try {
            $marker = $pdo->exec("INSERT IGNORE INTO blog_maker_activity (kind, event_key, occurred_at)
                VALUES ('tracking', 0, UTC_TIMESTAMP())");
            if ($marker === 1) {
                foreach (['scan' => 'scans', 'blog' => 'blog_drafts'] as $kind => $table) {
                    $exists = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
                    $exists->execute([$table]);
                    if ($exists->fetchColumn()) {
                        $pdo->exec("INSERT IGNORE INTO blog_maker_activity (kind, event_key, occurred_at)
                            SELECT '{$kind}', id, TIMESTAMPADD(SECOND, UNIX_TIMESTAMP(created_at), '1970-01-01 00:00:00')
                            FROM {$table}");
                    }
                }
            }
            $pdo->commit();
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }
    $initialized[$pdo] = true;
}

function record_activity(PDO $pdo, string $kind, ?int $key = null, ?string $scope = null, ?string $format = null): void {
    $stmt = $pdo->prepare('INSERT INTO blog_maker_activity (kind, event_key, scope, format, occurred_at)
        VALUES (?, ?, ?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id = id');
    $stmt->execute([$kind, $key, $scope, $format]);
}

function activity_report(PDO $pdo, int $range): array {
    ensure_activity_table($pdo);
    $india = new DateTimeZone('Asia/Kolkata');
    $utc = new DateTimeZone('UTC');
    $today = new DateTimeImmutable('today', $india);
    $start = $today->modify('-' . ($range - 1) . ' days');
    $end = $today->modify('+1 day');
    $trackedAt = (string)$pdo->query("SELECT occurred_at FROM blog_maker_activity WHERE kind = 'tracking' AND event_key = 0")->fetchColumn();
    $trackingSince = (new DateTimeImmutable($trackedAt, $utc))->setTimezone($india)->format('Y-m-d');
    $scopes = ['blog' => 0, 'scan' => 0, 'youtube' => 0];
    $days = [];
    for ($day = $start; $day < $end; $day = $day->modify('+1 day')) {
        $date = $day->format('Y-m-d');
        $days[$date] = ['date' => $date, 'scans' => 0, 'blogs' => 0, 'downloads' => $date < $trackingSince ? null : 0];
    }
    $stmt = $pdo->prepare("SELECT DATE(occurred_at + INTERVAL 330 MINUTE) AS day, kind, scope, COUNT(*) AS total
        FROM blog_maker_activity WHERE occurred_at >= ? AND occurred_at < ? AND kind <> 'tracking'
        GROUP BY day, kind, scope");
    $stmt->execute([$start->setTimezone($utc)->format('Y-m-d H:i:s'), $end->setTimezone($utc)->format('Y-m-d H:i:s')]);
    foreach ($stmt as $row) {
        $metric = match ($row['kind']) {'scan' => 'scans', 'blog' => 'blogs', 'download' => 'downloads'};
        $days[$row['day']][$metric] += (int)$row['total'];
        if ($metric === 'downloads') $scopes[$row['scope']] += (int)$row['total'];
    }
    $totals = [];
    foreach (['scans', 'blogs', 'downloads'] as $metric) $totals[$metric] = array_sum(array_column($days, $metric));
    return ['days' => array_values($days), 'totals' => $totals, 'download_sources' => $scopes, 'downloads_since' => $trackingSince];
}

function download_activity_report(array $report): never {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="blog-maker-production.csv"');
    header('Cache-Control: no-store');
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, ['Date (IST)', 'Scans submitted', 'Blogs created', 'Downloads served'], escape: '');
    foreach ($report['days'] as $day) fputcsv($output, array_values($day), escape: '');
    fclose($output);
    exit;
}
