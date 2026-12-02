<?php
declare(strict_types=1);
require_once __DIR__ . '/background.php';

function ensure_blog_jobs_table(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS blog_jobs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        job_type ENUM('generate','regenerate','create') NOT NULL,
        task_label VARCHAR(500) NOT NULL,
        payload_json MEDIUMTEXT NOT NULL,
        status ENUM('queued','running','completed','failed') NOT NULL DEFAULT 'queued',
        blog_id BIGINT UNSIGNED DEFAULT NULL,
        error_message VARCHAR(2000) DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_blog_jobs_status_id (status, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function launch_blog_worker(array $config): void {
    $worker = __DIR__ . DIRECTORY_SEPARATOR . 'blog_worker.php';
    if (!is_file($worker)) throw new RuntimeException('Blog queue worker was not found.');
    $php = $config['php_cli_bin'];
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = @proc_open([$php, '-r', 'echo PHP_SAPI;'], [
        0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $null, 'a'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start CLI PHP. Set PHP_CLI_BIN to the PHP CLI executable.');
    }
    $sapi = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $sapi !== 'cli') {
        throw new RuntimeException('Could not start CLI PHP. Set PHP_CLI_BIN to the PHP CLI executable.');
    }
    $readyFile = tempnam(blog_maker_temp_dir(), 'blog_maker_blog_');
    if ($readyFile === false) throw new RuntimeException('Could not create the blog worker startup marker.');
    try {
        $log = blog_maker_temp_dir() . DIRECTORY_SEPARATOR . 'blog-maker-blog-worker.log';
        start_background_process([$php, $worker, '--ready-file', $readyFile], $log, $config['python_bin']);
        wait_for_worker_start($readyFile, 'Blog worker failed to start. Check the blog-maker-blog-worker.log file.');
    } catch (Throwable $error) {
        @unlink($readyFile);
        throw $error;
    }
}

function enqueue_blog_job(PDO $pdo, array $config, string $type, array $input): array {
    ensure_blog_jobs_table($pdo);
    $options = $input['options'] ?? null;
    if ($type === 'generate') {
        $pageId = (int)($input['page_id'] ?? 0);
        if ($pageId < 1) throw new InvalidArgumentException('Choose a scan result.');
        $stmt = $pdo->prepare('SELECT title FROM pages WHERE id = ?');
        $stmt->execute([$pageId]);
        $title = $stmt->fetchColumn();
        if ($title === false) throw new InvalidArgumentException('This scan result could not be found.');
        $payload = ['page_id' => $pageId, 'options' => blog_generation_options($options)];
        $label = (string)$title;
    } elseif ($type === 'regenerate') {
        $blogId = (int)($input['id'] ?? 0);
        if ($blogId < 1) throw new InvalidArgumentException('Choose a saved blog draft.');
        $stmt = $pdo->prepare('SELECT title FROM blog_drafts WHERE id = ?');
        $stmt->execute([$blogId]);
        $title = $stmt->fetchColumn();
        if ($title === false) throw new InvalidArgumentException('This blog draft could not be found.');
        if ($options !== null) $options = blog_generation_options($options);
        $payload = ['id' => $blogId, 'options' => $options];
        $label = (string)$title;
    } elseif ($type === 'create') {
        $brief = direct_blog_brief($input);
        $payload = [
            'brief' => $brief,
            'options' => blog_generation_options($options ?? []),
        ];
        $label = $brief['topic'];
    } else {
        throw new InvalidArgumentException('Choose a valid blog task.');
    }

    $stmt = $pdo->prepare('INSERT INTO blog_jobs (job_type, task_label, payload_json) VALUES (?, ?, ?)');
    $stmt->execute([
        $type,
        mb_substr($label, 0, 500),
        json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
    ]);
    $jobId = (int)$pdo->lastInsertId();
    try {
        launch_blog_worker($config);
    } catch (Throwable $error) {
        $pdo->prepare("UPDATE blog_jobs SET status = 'failed', error_message = ? WHERE id = ? AND status = 'queued'")
            ->execute([mb_substr($error->getMessage(), 0, 2000), $jobId]);
        throw $error;
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM blog_jobs WHERE status = 'queued' AND id <= ?");
    $stmt->execute([$jobId]);
    return ['job_id' => $jobId, 'queue_position' => (int)$stmt->fetchColumn()];
}

function blog_queue_payload(PDO $pdo): array {
    ensure_blog_jobs_table($pdo);
    $jobs = $pdo->query("SELECT queue.*, draft.title AS blog_title FROM (
        SELECT id, job_type, task_label, status, blog_id, error_message, created_at, updated_at
        FROM blog_jobs WHERE status IN ('queued', 'running')
        UNION ALL
        SELECT id, job_type, task_label, status, blog_id, error_message, created_at, updated_at
        FROM (
            SELECT id, job_type, task_label, status, blog_id, error_message, created_at, updated_at
            FROM blog_jobs WHERE status IN ('completed', 'failed') ORDER BY id DESC LIMIT 25
        ) AS recent_history
        ) AS queue
        LEFT JOIN blog_drafts AS draft ON draft.id = queue.blog_id AND queue.status = 'completed'
        ORDER BY queue.id DESC")->fetchAll();
    $active = count(array_filter($jobs, static fn(array $job): bool => in_array($job['status'], ['queued', 'running'], true)));
    return ['jobs' => $jobs, 'active_count' => $active];
}
