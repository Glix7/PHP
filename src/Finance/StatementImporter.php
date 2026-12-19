<?php

declare(strict_types=1);

namespace App\Finance;

use PDO;
use PDOException;
use RuntimeException;

final class StatementImporter
{
    private EntryService $entries;

    public function __construct(private readonly PDO $pdo)
    {
        $this->entries = new EntryService($pdo);
    }

    public function import(int $userId, array $records, ?int $accountId = null): array
    {
        if ($accountId !== null && !$this->entries->accountBelongsToUser($accountId, $userId)) {
            throw new \InvalidArgumentException('Choose one of your own payment accounts for this import.');
        }

        $created = 0;
        $duplicates = 0;
        $this->pdo->beginTransaction();
        try {
            foreach ($records as $record) {
                $duplicate = $this->pdo->prepare(
                    'SELECT id FROM entries WHERE user_id = :user_id AND import_hash = :hash'
                );
                $duplicate->execute(['user_id' => $userId, 'hash' => $record['hash']]);
                if ($duplicate->fetchColumn() !== false) {
                    $duplicates++;
                    continue;
                }

                $categoryId = $this->entries->applyCategoryRule($userId, $record['description']);
                if ($categoryId === null) {
                    $categoryId = $this->entries->ensureCategory($userId, 'Uncategorized');
                }
                $categoryStatement = $this->pdo->prepare(
                    'SELECT name FROM categories WHERE id = :id AND user_id = :user_id'
                );
                $categoryStatement->execute(['id' => $categoryId, 'user_id' => $userId]);
                $category = $categoryStatement->fetchColumn();
                if ($category === false) {
                    throw new RuntimeException('An import rule points to a category that no longer exists.');
                }

                $insert = $this->pdo->prepare(
                    'INSERT INTO entries
                        (user_id, type, category, category_id, amount_cents, entry_date, tx_date, note, account_id, import_hash)
                     VALUES
                        (:user_id, :type, :category, :category_id, :amount_cents, :entry_date, :tx_date, :note, :account_id, :import_hash)'
                );
                try {
                    $insert->execute([
                        'user_id' => $userId,
                        'type' => $record['type'],
                        'category' => $category,
                        'category_id' => $categoryId,
                        'amount_cents' => $record['amount_cents'],
                        'entry_date' => $record['date'],
                        'tx_date' => $record['date'],
                        'note' => $record['description'],
                        'account_id' => $accountId,
                        'import_hash' => $record['hash'],
                    ]);
                } catch (PDOException $exception) {
                    if (!$this->isDuplicateKey($exception)) {
                        throw $exception;
                    }
                    $duplicates++;
                    continue;
                }
                $created++;
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return ['created' => $created, 'duplicates' => $duplicates];
    }

    private function isDuplicateKey(PDOException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'unique constraint')
            || str_contains($message, 'duplicate entry');
    }
}
