<?php
// Update these values to match your local MySQL setup.
return [
    'app_origin' => getenv('APP_ORIGIN') ?: (($domain = getenv('RAILWAY_PUBLIC_DOMAIN')) ? 'https://' . $domain : ''),
    'db_host' => getenv('DB_HOST') ?: '127.0.0.1',
    'db_name' => getenv('DB_NAME') ?: 'recent_content_tracker',
    'db_user' => getenv('DB_USER') ?: 'root',
    'db_pass' => getenv('DB_PASS') ?: '',
    'python_bin' => getenv('PYTHON_BIN') ?: (PHP_OS_FAMILY === 'Windows'
        ? (is_file($localPython = (getenv('LOCALAPPDATA') ?: '') . '\\Python\\bin\\python.exe') ? $localPython : 'python')
        : 'python3'),
    'php_cli_bin' => getenv('PHP_CLI_BIN') ?: (PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server'
        ? PHP_BINARY
        : (PHP_OS_FAMILY === 'Windows' ? dirname((string)php_ini_loaded_file()) . '\\php.exe' : PHP_BINDIR . '/php')),
    'blog_codex_cli' => getenv('BLOG_CODEX_CLI') ?: '',
];
