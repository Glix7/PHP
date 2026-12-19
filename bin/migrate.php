<?php

declare(strict_types=1);

use App\Database;
use App\Database\MigrationRunner;

require dirname(__DIR__) . '/vendor/autoload.php';

$config = require dirname(__DIR__) . '/config/database.php';
$pdo = Database::connect($config);
(new MigrationRunner($pdo))->migrate();

fwrite(STDOUT, "Database migrations completed successfully.\n");
