<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$config = require dirname(__DIR__) . '/config.php';
$dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $config['db_host'], $config['db_name']);
for ($attempt = 0; ; $attempt++) {
    try {
        $pdo = new PDO($dsn, $config['db_user'], $config['db_pass'], [PDO::ATTR_TIMEOUT => 3]);
        break;
    } catch (PDOException $error) {
        if ($attempt >= 14) {
            fwrite(STDERR, "Could not connect to the Blog Maker database. Check the DB settings.\n");
            exit(1);
        }
        sleep(2);
    }
}
$sql = file_get_contents(__DIR__ . '/schema.sql');
if ($sql === false) {
    fwrite(STDERR, "Database schema file is missing.\n");
    exit(1);
}
foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
    $pdo->exec($statement);
}
