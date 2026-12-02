<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$config = require __DIR__ . '/config.php';
require_once __DIR__ . '/blog_drafts.php';
require_once __DIR__ . '/blog_jobs.php';

function worker_db(array $config): PDO {
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $config['db_host'], $config['db_name']);
    return new PDO($dsn, $config['db_user'], $config['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function run_blog_job(PDO $pdo, array $config, array $job): ?int {
    $payload = json_decode($job['payload_json'], true, 512, JSON_THROW_ON_ERROR);
    return match ($job['job_type']) {
        'generate' => (function () use ($pdo, $config, $payload): int {
            $result = generate_blog_draft($pdo, $config, (int)$payload['page_id'], $payload['options'] ?? blog_generation_options(null));
            return (int)$result['id'];
        })(),
        'regenerate' => (function () use ($pdo, $config, $payload): int {
            regenerate_blog_draft($pdo, $config, (int)$payload['id'], $payload['options'] ?? null);
            return (int)$payload['id'];
        })(),
        'create' => generate_direct_blog(
            $pdo,
            $config,
            $payload['brief'],
            $payload['options'],
        ),
        default => throw new RuntimeException('Unknown blog queue task.'),
    };
}

$pdo = null;
$lockAcquired = false;
try {
    $pdo = worker_db($config);
    if (($argv[1] ?? '') === '--ready-file' && (!isset($argv[2]) || !@unlink($argv[2]))) {
        throw new RuntimeException('The blog worker startup marker could not be removed.');
    }
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $lockAcquired = (int)$pdo->query("SELECT GET_LOCK('pagewatch_blog_queue', 0)")->fetchColumn() === 1;
        if ($lockAcquired) break;
        usleep(100_000);
    }
    if (!$lockAcquired) exit(0);

    ensure_blog_drafts_table($pdo);
    ensure_blog_jobs_table($pdo);
    // If a previous worker exited unexpectedly, its in-flight task can safely be retried.
    $pdo->exec("UPDATE blog_jobs SET status = 'queued', error_message = NULL WHERE status = 'running'");

    while (true) {
        $pdo->beginTransaction();
        $job = $pdo->query("SELECT id, job_type, payload_json FROM blog_jobs
            WHERE status = 'queued' ORDER BY id ASC LIMIT 1 FOR UPDATE")->fetch();
        if (!$job) {
            $pdo->commit();
            break;
        }
        $pdo->prepare("UPDATE blog_jobs SET status = 'running', error_message = NULL WHERE id = ?")
            ->execute([(int)$job['id']]);
        $pdo->commit();

        try {
            $blogId = run_blog_job($pdo, $config, $job);
            $pdo->prepare("UPDATE blog_jobs SET status = 'completed', blog_id = ?, error_message = NULL WHERE id = ?")
                ->execute([$blogId, (int)$job['id']]);
        } catch (Throwable $error) {
            $pdo->prepare("UPDATE blog_jobs SET status = 'failed', error_message = ? WHERE id = ?")
                ->execute([mb_substr($error->getMessage(), 0, 2000), (int)$job['id']]);
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Blog worker failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
} finally {
    if ($lockAcquired && $pdo instanceof PDO) {
        try { $pdo->query("SELECT RELEASE_LOCK('pagewatch_blog_queue')"); } catch (Throwable) {}
    }
}
