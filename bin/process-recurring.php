<?php

declare(strict_types=1);

use App\Database;
use App\Database\MigrationRunner;
use App\Recurring\Processor;

require dirname(__DIR__) . '/vendor/autoload.php';

$appConfig = require dirname(__DIR__) . '/config/app.php';
date_default_timezone_set($appConfig['timezone']);

$config = require dirname(__DIR__) . '/config/database.php';
$pdo = Database::connect($config);
(new MigrationRunner($pdo))->migrate();
$processed = (new Processor($pdo))->processDue();
$logPath = dirname(__DIR__) . '/var/recurring.log';
$logDirectory = dirname($logPath);

if (!is_dir($logDirectory) && !mkdir($logDirectory, 0775, true) && !is_dir($logDirectory)) {
    throw new RuntimeException('Could not create recurring processor log directory.');
}

$line = sprintf("[%s] Processed %d due recurring transaction(s).\n", date(DATE_ATOM), $processed);
if (file_put_contents($logPath, $line, FILE_APPEND | LOCK_EX) === false) {
    throw new RuntimeException('Could not write recurring processor log.');
}

fwrite(STDOUT, $line);
