<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

final class Database
{
    public static function connect(array $config): PDO
    {
        $databasePath = $config['path'] ?? null;

        if (!is_string($databasePath) || $databasePath === '') {
            throw new RuntimeException('A SQLite database path must be configured.');
        }

        $directory = dirname($databasePath);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Could not create database directory: %s', $directory));
        }

        $pdo = new PDO('sqlite:' . $databasePath, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');

        $schemaPath = dirname(__DIR__) . '/schema.sql';
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            throw new RuntimeException(sprintf('Could not read database schema: %s', $schemaPath));
        }

        $pdo->exec($schema);

        $columns = $pdo->query('PRAGMA table_info(entries)')->fetchAll();
        $hasUserId = array_reduce(
            $columns,
            static fn (bool $found, array $column): bool => $found || $column['name'] === 'user_id',
            false
        );

        if (!$hasUserId) {
            $pdo->exec('ALTER TABLE entries ADD COLUMN user_id INTEGER REFERENCES users(id) ON DELETE CASCADE');
        }

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_entries_user_id ON entries (user_id)');

        return $pdo;
    }
}
