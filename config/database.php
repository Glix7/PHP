<?php

$localConfigPath = __DIR__ . '/local.php';
$localConfig = is_file($localConfigPath) ? require $localConfigPath : [];

return [
    'path' => getenv('DB_PATH') ?: ($localConfig['database_path'] ?? dirname(__DIR__) . '/var/expense_tracker.sqlite'),
];
