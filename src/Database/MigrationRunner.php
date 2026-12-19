<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;

final class MigrationRunner
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function migrate(): void
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if (!in_array($driver, ['sqlite', 'mysql'], true)) {
            throw new RuntimeException(sprintf('Unsupported migration driver: %s', $driver));
        }

        $this->createBaseTables($driver);
        $this->createMigrationTable($driver);
        $this->createFeatureTables($driver);
        $this->upgradeEntriesTable($driver);
        $this->backfillLegacyData();
        $this->createIndexes($driver);

        $statement = $this->pdo->prepare(
            'INSERT INTO schema_migrations (version) VALUES (:version)'
            . ($driver === 'sqlite' ? ' ON CONFLICT(version) DO NOTHING' : ' ON DUPLICATE KEY UPDATE version = VALUES(version)')
        );
        $statement->execute(['version' => 1]);
    }

    private function createBaseTables(string $driver): void
    {
        if ($driver === 'sqlite') {
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    email TEXT NOT NULL COLLATE NOCASE UNIQUE,
                    password_hash TEXT NOT NULL,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )"
            );
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS entries (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    type TEXT NOT NULL CHECK (type IN ('income', 'expense')),
                    category TEXT NOT NULL,
                    amount_cents INTEGER NOT NULL CHECK (amount_cents > 0),
                    entry_date TEXT NOT NULL,
                    note TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )"
            );
            return;
        }

        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS users (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(80) NOT NULL,
                email VARCHAR(254) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS entries (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                type VARCHAR(16) NOT NULL,
                category VARCHAR(80) NOT NULL,
                amount_cents BIGINT NOT NULL,
                entry_date DATE NOT NULL,
                note TEXT NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_entries_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    private function createMigrationTable(string $driver): void
    {
        if ($driver === 'sqlite') {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS schema_migrations (
                    version INTEGER PRIMARY KEY,
                    applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )'
            );
            return;
        }

        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version INT NOT NULL PRIMARY KEY,
                applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB'
        );
    }

    private function createFeatureTables(string $driver): void
    {
        if ($driver === 'sqlite') {
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS categories (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    name TEXT NOT NULL,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE (user_id, name)
                )"
            );
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS accounts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    name TEXT NOT NULL,
                    payment_method TEXT NOT NULL CHECK (payment_method IN ('cash', 'upi', 'bank', 'card')),
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE (user_id, name)
                )"
            );
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS monthly_budgets (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
                    month TEXT NOT NULL,
                    amount_cents INTEGER NOT NULL CHECK (amount_cents > 0),
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE (user_id, category_id, month)
                )"
            );
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS tags (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    name TEXT NOT NULL,
                    UNIQUE (user_id, name)
                )"
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS entry_tags (
                    entry_id INTEGER NOT NULL REFERENCES entries(id) ON DELETE CASCADE,
                    tag_id INTEGER NOT NULL REFERENCES tags(id) ON DELETE CASCADE,
                    PRIMARY KEY (entry_id, tag_id)
                )'
            );
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS receipt_attachments (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    entry_id INTEGER NOT NULL REFERENCES entries(id) ON DELETE CASCADE,
                    storage_name TEXT NOT NULL UNIQUE,
                    original_name TEXT NOT NULL,
                    mime_type TEXT NOT NULL,
                    size_bytes INTEGER NOT NULL,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )"
            );
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS recurring_templates (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    type TEXT NOT NULL CHECK (type IN ('income', 'expense')),
                    category TEXT NOT NULL,
                    category_id INTEGER REFERENCES categories(id) ON DELETE SET NULL,
                    amount_cents INTEGER NOT NULL CHECK (amount_cents > 0),
                    note TEXT NOT NULL DEFAULT '',
                    account_id INTEGER REFERENCES accounts(id) ON DELETE SET NULL,
                    frequency TEXT NOT NULL CHECK (frequency IN ('daily', 'weekly', 'monthly', 'yearly')),
                    next_run_date TEXT NOT NULL,
                    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )"
            );
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS auto_category_rules (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    match_text TEXT NOT NULL,
                    category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE (user_id, match_text)
                )"
            );
            return;
        }

        $id = 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $owner = 'BIGINT UNSIGNED NOT NULL';
        $fk = 'BIGINT UNSIGNED NULL';
        $engine = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS categories (id $id, user_id $owner, name VARCHAR(80) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_categories_user_name (user_id, name), CONSTRAINT fk_categories_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE)$engine");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS accounts (id $id, user_id $owner, name VARCHAR(80) NOT NULL, payment_method VARCHAR(16) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_accounts_user_name (user_id, name), CONSTRAINT fk_accounts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE)$engine");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS monthly_budgets (id $id, user_id $owner, category_id BIGINT UNSIGNED NOT NULL, month CHAR(7) NOT NULL, amount_cents BIGINT NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_budget_period (user_id, category_id, month), CONSTRAINT fk_budget_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, CONSTRAINT fk_budget_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE)$engine");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS tags (id $id, user_id $owner, name VARCHAR(40) NOT NULL, UNIQUE KEY uq_tags_user_name (user_id, name), CONSTRAINT fk_tags_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE)$engine");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS entry_tags (entry_id BIGINT UNSIGNED NOT NULL, tag_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY (entry_id, tag_id), CONSTRAINT fk_entry_tags_entry FOREIGN KEY (entry_id) REFERENCES entries(id) ON DELETE CASCADE, CONSTRAINT fk_entry_tags_tag FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE)$engine");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS receipt_attachments (id $id, user_id $owner, entry_id BIGINT UNSIGNED NOT NULL, storage_name VARCHAR(80) NOT NULL UNIQUE, original_name VARCHAR(255) NOT NULL, mime_type VARCHAR(100) NOT NULL, size_bytes BIGINT NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, CONSTRAINT fk_receipt_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, CONSTRAINT fk_receipt_entry FOREIGN KEY (entry_id) REFERENCES entries(id) ON DELETE CASCADE)$engine");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS recurring_templates (id $id, user_id $owner, type VARCHAR(16) NOT NULL, category VARCHAR(80) NOT NULL, category_id BIGINT UNSIGNED NULL, amount_cents BIGINT NOT NULL, note TEXT NOT NULL, account_id BIGINT UNSIGNED NULL, frequency VARCHAR(16) NOT NULL, next_run_date DATE NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, CONSTRAINT fk_recurring_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, CONSTRAINT fk_recurring_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL, CONSTRAINT fk_recurring_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE SET NULL)$engine");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS auto_category_rules (id $id, user_id $owner, match_text VARCHAR(160) NOT NULL, category_id BIGINT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_rules_match (user_id, match_text), CONSTRAINT fk_rules_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, CONSTRAINT fk_rules_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE)$engine");
    }

    private function upgradeEntriesTable(string $driver): void
    {
        $definitions = $driver === 'sqlite'
            ? [
                'category_id' => 'INTEGER REFERENCES categories(id) ON DELETE SET NULL',
                'account_id' => 'INTEGER REFERENCES accounts(id) ON DELETE SET NULL',
                'tx_date' => 'TEXT',
                'import_hash' => 'TEXT',
                'recurring_template_id' => 'INTEGER REFERENCES recurring_templates(id) ON DELETE SET NULL',
                'recurrence_period' => 'TEXT',
            ]
            : [
                'category_id' => 'BIGINT UNSIGNED NULL',
                'account_id' => 'BIGINT UNSIGNED NULL',
                'tx_date' => 'DATE NULL',
                'import_hash' => 'CHAR(64) NULL',
                'recurring_template_id' => 'BIGINT UNSIGNED NULL',
                'recurrence_period' => 'DATE NULL',
            ];

        foreach ($definitions as $column => $definition) {
            if (!$this->columnExists('entries', $column, $driver)) {
                $this->pdo->exec(sprintf('ALTER TABLE entries ADD COLUMN %s %s', $column, $definition));
            }
        }

        if ($driver === 'mysql') {
            $this->addForeignKeyIfMissing('entries', 'fk_entries_category', 'FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL');
            $this->addForeignKeyIfMissing('entries', 'fk_entries_account', 'FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE SET NULL');
            $this->addForeignKeyIfMissing('entries', 'fk_entries_recurring', 'FOREIGN KEY (recurring_template_id) REFERENCES recurring_templates(id) ON DELETE SET NULL');
        }

        foreach ([
            'idx_entries_user_import_hash' => 'entries (user_id, import_hash)',
            'idx_entries_recurring_period' => 'entries (recurring_template_id, recurrence_period)',
        ] as $name => $definition) {
            if (!$this->indexExists($name, $driver)) {
                $this->pdo->exec(sprintf('CREATE UNIQUE INDEX %s ON %s', $name, $definition));
            }
        }
    }

    private function backfillLegacyData(): void
    {
        $this->pdo->exec('UPDATE entries SET tx_date = entry_date WHERE tx_date IS NULL');
        $users = $this->pdo->query('SELECT id FROM users')->fetchAll(PDO::FETCH_COLUMN);

        foreach ($users as $userId) {
            $userId = (int) $userId;
            $categoryRows = $this->pdo->prepare(
                'SELECT DISTINCT TRIM(category) AS name FROM entries WHERE user_id = :user_id AND TRIM(category) <> \'\''
            );
            $categoryRows->execute(['user_id' => $userId]);

            foreach ($categoryRows->fetchAll(PDO::FETCH_COLUMN) as $name) {
                $this->insertCategoryIfMissing($userId, $name);
            }

            $this->insertAccountIfMissing($userId, 'Cash', 'cash');

            $entries = $this->pdo->prepare(
                'SELECT id, category FROM entries WHERE user_id = :user_id AND category_id IS NULL'
            );
            $entries->execute(['user_id' => $userId]);

            foreach ($entries->fetchAll() as $entry) {
                $categoryId = $this->categoryId($userId, (string) $entry['category']);
                $accountId = $this->accountId($userId, 'Cash');
                $update = $this->pdo->prepare(
                    'UPDATE entries SET category_id = :category_id, account_id = COALESCE(account_id, :account_id), tx_date = COALESCE(tx_date, entry_date) WHERE id = :id'
                );
                $update->execute([
                    'category_id' => $categoryId,
                    'account_id' => $accountId,
                    'id' => $entry['id'],
                ]);
            }
        }
    }

    private function createIndexes(string $driver): void
    {
        $indexes = [
            'idx_entries_user_tx_date' => 'entries (user_id, tx_date)',
            'idx_entries_user_category_id' => 'entries (user_id, category_id)',
            'idx_entries_user_type' => 'entries (user_id, type)',
            'idx_entries_user_account' => 'entries (user_id, account_id)',
            'idx_budgets_user_month' => 'monthly_budgets (user_id, month)',
            'idx_recurring_due' => 'recurring_templates (active, next_run_date)',
            'idx_receipts_entry' => 'receipt_attachments (user_id, entry_id)',
        ];

        foreach ($indexes as $name => $definition) {
            if (!$this->indexExists($name, $driver)) {
                $this->pdo->exec(sprintf('CREATE INDEX %s ON %s', $name, $definition));
            }
        }
    }

    private function insertCategoryIfMissing(int $userId, string $name): void
    {
        $lookup = $this->pdo->prepare('SELECT id FROM categories WHERE user_id = :user_id AND name = :name');
        $lookup->execute(['user_id' => $userId, 'name' => $name]);

        if ($lookup->fetchColumn() === false) {
            $insert = $this->pdo->prepare('INSERT INTO categories (user_id, name) VALUES (:user_id, :name)');
            $insert->execute(['user_id' => $userId, 'name' => $name]);
        }
    }

    private function insertAccountIfMissing(int $userId, string $name, string $method): void
    {
        $lookup = $this->pdo->prepare('SELECT id FROM accounts WHERE user_id = :user_id AND name = :name');
        $lookup->execute(['user_id' => $userId, 'name' => $name]);

        if ($lookup->fetchColumn() === false) {
            $insert = $this->pdo->prepare(
                'INSERT INTO accounts (user_id, name, payment_method) VALUES (:user_id, :name, :method)'
            );
            $insert->execute(['user_id' => $userId, 'name' => $name, 'method' => $method]);
        }
    }

    private function categoryId(int $userId, string $name): ?int
    {
        $lookup = $this->pdo->prepare('SELECT id FROM categories WHERE user_id = :user_id AND name = :name');
        $lookup->execute(['user_id' => $userId, 'name' => trim($name)]);
        $id = $lookup->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function accountId(int $userId, string $name): ?int
    {
        $lookup = $this->pdo->prepare('SELECT id FROM accounts WHERE user_id = :user_id AND name = :name');
        $lookup->execute(['user_id' => $userId, 'name' => $name]);
        $id = $lookup->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function columnExists(string $table, string $column, string $driver): bool
    {
        if ($driver === 'sqlite') {
            $columns = $this->pdo->query(sprintf('PRAGMA table_info(%s)', $table))->fetchAll();

            foreach ($columns as $row) {
                if ($row['name'] === $column) {
                    return true;
                }
            }
            return false;
        }

        $statement = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :table AND column_name = :column'
        );
        $statement->execute(['table' => $table, 'column' => $column]);

        return $statement->fetchColumn() !== false;
    }

    private function indexExists(string $index, string $driver): bool
    {
        if ($driver === 'sqlite') {
            $statement = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = :name");
            $statement->execute(['name' => $index]);
            return $statement->fetchColumn() !== false;
        }

        $statement = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name = :name'
        );
        $statement->execute(['name' => $index]);

        return $statement->fetchColumn() !== false;
    }

    private function addForeignKeyIfMissing(string $table, string $name, string $definition): void
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = :table AND constraint_name = :name'
        );
        $statement->execute(['table' => $table, 'name' => $name]);

        if ($statement->fetchColumn() === false) {
            $this->pdo->exec(sprintf('ALTER TABLE %s ADD CONSTRAINT %s %s', $table, $name, $definition));
        }
    }
}
