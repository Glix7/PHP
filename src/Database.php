<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

final class Database
{
    public static function connect(array $config): PDO
    {
        $driver = $config['driver'] ?? 'sqlite';

        if ($driver === 'sqlite') {
            $databasePath = $config['path'] ?? null;
            if (!is_string($databasePath) || $databasePath === '') {
                throw new RuntimeException('A SQLite database path must be configured.');
            }

            $directory = dirname($databasePath);
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new RuntimeException(sprintf('Could not create database directory: %s', $directory));
            }

            $dsn = 'sqlite:' . $databasePath;
            $username = null;
            $password = null;
        } elseif ($driver === 'mysql') {
            $dsn = $config['dsn'] ?? null;
            if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
                throw new RuntimeException('Set DB_DSN to a valid MySQL PDO DSN in config/local.php.');
            }

            $username = $config['username'] ?? null;
            $password = $config['password'] ?? null;
        } else {
            throw new RuntimeException(sprintf('Unsupported database driver: %s', (string) $driver));
        }

        $pdo = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        if ($driver === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
        }

        return $pdo;
    }
}
