<?php

$localConfigPath = __DIR__ . '/local.php';
$localConfig = is_file($localConfigPath) ? require $localConfigPath : [];

return [
    'driver' => getenv('DB_DRIVER') ?: ($localConfig['driver'] ?? 'sqlite'),
    'path' => getenv('DB_PATH') ?: ($localConfig['database_path'] ?? dirname(__DIR__) . '/var/expense_tracker.sqlite'),
    'dsn' => getenv('DB_DSN') ?: ($localConfig['dsn'] ?? null),
    'username' => getenv('DB_USER') ?: ($localConfig['username'] ?? null),
    'password' => getenv('DB_PASSWORD') ?: ($localConfig['password'] ?? null),
];
