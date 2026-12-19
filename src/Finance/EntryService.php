<?php

declare(strict_types=1);

namespace App\Finance;

use PDO;
use RuntimeException;

final class EntryService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function ensureCategory(int $userId, string $name): int
    {
        $lookup = $this->pdo->prepare(
            'SELECT id FROM categories WHERE user_id = :user_id AND name = :name'
        );
        $lookup->execute(['user_id' => $userId, 'name' => $name]);
        $id = $lookup->fetchColumn();

        if ($id !== false) {
            return (int) $id;
        }

        $insert = $this->pdo->prepare(
            'INSERT INTO categories (user_id, name) VALUES (:user_id, :name)'
        );
        $insert->execute(['user_id' => $userId, 'name' => $name]);

        return (int) $this->pdo->lastInsertId();
    }

    public function ensureAccount(int $userId, string $name, string $paymentMethod): int
    {
        if (!in_array($paymentMethod, ['cash', 'upi', 'bank', 'card'], true)) {
            throw new RuntimeException('Choose cash, UPI, bank, or card as the payment method.');
        }

        $lookup = $this->pdo->prepare(
            'SELECT id, payment_method FROM accounts WHERE user_id = :user_id AND name = :name'
        );
        $lookup->execute(['user_id' => $userId, 'name' => $name]);
        $account = $lookup->fetch();

        if ($account !== false) {
            if ($account['payment_method'] !== $paymentMethod) {
                throw new RuntimeException('That account already exists with a different payment method.');
            }
            return (int) $account['id'];
        }

        $insert = $this->pdo->prepare(
            'INSERT INTO accounts (user_id, name, payment_method) VALUES (:user_id, :name, :method)'
        );
        $insert->execute(['user_id' => $userId, 'name' => $name, 'method' => $paymentMethod]);

        return (int) $this->pdo->lastInsertId();
    }

    public function accountBelongsToUser(int $accountId, int $userId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM accounts WHERE id = :id AND user_id = :user_id'
        );
        $statement->execute(['id' => $accountId, 'user_id' => $userId]);

        return $statement->fetchColumn() !== false;
    }

    public function applyCategoryRule(int $userId, string $description): ?int
    {
        $statement = $this->pdo->prepare(
            'SELECT category_id, match_text FROM auto_category_rules WHERE user_id = :user_id ORDER BY LENGTH(match_text) DESC, id'
        );
        $statement->execute(['user_id' => $userId]);

        foreach ($statement->fetchAll() as $rule) {
            if (stripos($description, $rule['match_text']) !== false) {
                return (int) $rule['category_id'];
            }
        }

        return null;
    }

    public function syncTags(int $userId, int $entryId, string $tagInput): void
    {
        $tags = preg_split('/[,;\n]+/', $tagInput) ?: [];
        $normalized = [];
        foreach ($tags as $tag) {
            $tag = trim($tag);
            if ($tag !== '' && mb_strlen($tag) <= 40) {
                $normalized[mb_strtolower($tag)] = $tag;
            }
        }

        if (count($normalized) > 10) {
            throw new RuntimeException('Use no more than 10 tags for an entry.');
        }

        $delete = $this->pdo->prepare('DELETE FROM entry_tags WHERE entry_id = :entry_id');
        $delete->execute(['entry_id' => $entryId]);

        foreach ($normalized as $tag) {
            $find = $this->pdo->prepare('SELECT id FROM tags WHERE user_id = :user_id AND name = :name');
            $find->execute(['user_id' => $userId, 'name' => $tag]);
            $tagId = $find->fetchColumn();

            if ($tagId === false) {
                $insert = $this->pdo->prepare('INSERT INTO tags (user_id, name) VALUES (:user_id, :name)');
                $insert->execute(['user_id' => $userId, 'name' => $tag]);
                $tagId = $this->pdo->lastInsertId();
            }

            $link = $this->pdo->prepare('INSERT INTO entry_tags (entry_id, tag_id) VALUES (:entry_id, :tag_id)');
            $link->execute(['entry_id' => $entryId, 'tag_id' => $tagId]);
        }
    }

    public function tagsForEntry(int $entryId): string
    {
        $statement = $this->pdo->prepare(
            'SELECT t.name FROM tags t JOIN entry_tags et ON et.tag_id = t.id
             WHERE et.entry_id = :entry_id ORDER BY t.name'
        );
        $statement->execute(['entry_id' => $entryId]);

        return implode(', ', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function amountToCents(string $amount): ?int
    {
        if (!preg_match('/^\d{1,9}(?:\.\d{1,2})?$/', $amount)) {
            return null;
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $cents = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');

        return $cents > 0 ? $cents : null;
    }
}
