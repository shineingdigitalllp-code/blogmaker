<?php
declare(strict_types=1);

require_once __DIR__ . '/background.php';

function call_codex_blog(array $config, string $action, string $prompt = ''): array {
    $request = json_encode(['action' => $action, 'prompt' => $prompt, 'codex' => $config['blog_codex_cli']], JSON_THROW_ON_ERROR);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = @proc_open(
        [blog_maker_windowless_python($config['python_bin']), '-B', __DIR__ . DIRECTORY_SEPARATOR . 'blog_agent.py'],
        [['pipe', 'r'], ['pipe', 'w'], ['file', $null, 'a']],
        $pipes,
        __DIR__,
    );
    if (!is_resource($process)) throw new RuntimeException('Could not start the ChatGPT CLI runner. Check the server’s Python installation.');
    try {
        for ($offset = 0; $offset < strlen($request); $offset += $written) {
            $written = @fwrite($pipes[0], substr($request, $offset));
            if (!$written) break;
        }
    } finally {
        fclose($pipes[0]);
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exitCode = proc_close($process);
    $response = json_decode((string)$output, true);
    if ($exitCode !== 0 || !is_array($response)) throw new RuntimeException('The ChatGPT CLI runner did not respond.');
    if (isset($response['error'])) throw new RuntimeException($response['error']);
    return $response;
}
