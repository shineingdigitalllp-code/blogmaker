<?php
declare(strict_types=1);

function blog_maker_temp_dir(): string {
    return getenv('BLOG_MAKER_TEMP_DIR') ?: getenv('PAGEWATCH_TEMP_DIR') ?: sys_get_temp_dir();
}

function blog_maker_windowless_python(string $python): string {
    if (PHP_OS_FAMILY !== 'Windows' || !in_array(strtolower(basename($python)), ['python', 'python.exe'], true)) {
        return $python;
    }
    $directory = dirname($python);
    $directories = $directory === '.' ? explode(PATH_SEPARATOR, getenv('PATH') ?: '') : [$directory];
    foreach ($directories as $candidate) {
        if ($candidate === '') continue;
        $directory = rtrim($candidate, "\\/");
        if (!is_file($directory . DIRECTORY_SEPARATOR . 'python.exe')) continue;
        $windowless = $directory . DIRECTORY_SEPARATOR . 'pythonw.exe';
        return is_file($windowless) ? $windowless : $python;
    }
    return $python;
}

function start_background_process(array $arguments, string $log, string $python): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $process = proc_open(
            [blog_maker_windowless_python($python), '-B', __DIR__ . DIRECTORY_SEPARATOR . 'background_worker.py', $log, ...$arguments],
            [['file', 'NUL', 'r'], ['file', 'NUL', 'a'], ['file', $log, 'a']],
            $pipes,
        );
        $exitCode = is_resource($process) ? proc_close($process) : -1;
    } else {
        $command = implode(' ', array_map('escapeshellarg', $arguments));
        $destination = escapeshellarg($log);
        exec("{$command} < /dev/null >> {$destination} 2>&1 &", $output, $exitCode);
    }
    if ($exitCode !== 0) {
        throw new RuntimeException('Could not launch the background worker.');
    }
}

function wait_for_worker_start(string $marker, string $errorMessage): void {
    for ($attempt = 0; $attempt < 30; $attempt++) {
        clearstatcache(true, $marker);
        if (!is_file($marker)) return;
        usleep(200_000);
    }
    clearstatcache(true, $marker);
    if (@unlink($marker) || is_file($marker)) throw new RuntimeException($errorMessage);
}
