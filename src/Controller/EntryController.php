<?php

declare(strict_types=1);

namespace App\Controller;

use App\Finance\EntryService;
use App\Finance\ReceiptStorage;
use DateTimeImmutable;
use PDO;

final class EntryController extends BaseController
{
    private EntryService $entries;
    private ReceiptStorage $receipts;

    public function __construct(private readonly PDO $pdo, string $receiptDirectory)
    {
        $this->entries = new EntryService($pdo);
        $this->receipts = new ReceiptStorage($pdo, $receiptDirectory);
    }

    public function store(int $userId): void
    {
        $this->verifyCsrfToken();
        $values = $this->readFormValues();
        $errors = $this->validate($values);

        if ($errors !== []) {
            $this->flash('error', implode(' ', $errors));
            $this->redirect('/');
        }

        try {
            $accountId = $this->resolveAccount($userId, $values);
        } catch (\InvalidArgumentException $exception) {
            $this->flash('error', $exception->getMessage());
            $this->redirect('/');
        }

        try {
            $categoryId = $this->entries->ensureCategory($userId, $values['category']);
            $this->pdo->beginTransaction();
            $statement = $this->pdo->prepare(
                'INSERT INTO entries
                    (user_id, type, category, category_id, amount_cents, entry_date, tx_date, note, account_id)
                 VALUES
                    (:user_id, :type, :category, :category_id, :amount_cents, :entry_date, :tx_date, :note, :account_id)'
            );
            $statement->execute([
                'user_id' => $userId,
                'type' => $values['type'],
                'category' => $values['category'],
                'category_id' => $categoryId,
                'amount_cents' => $values['amount_cents'],
                'entry_date' => $values['date'],
                'tx_date' => $values['date'],
                'note' => $values['note'],
                'account_id' => $accountId,
            ]);
            $entryId = (int) $this->pdo->lastInsertId();
            $this->entries->syncTags($userId, $entryId, $values['tags']);
            $this->receipts->attachUploadedFile($userId, $entryId, $_FILES['receipt'] ?? []);
            $this->pdo->commit();
            $this->flash('success', 'Entry added.');
        } catch (\InvalidArgumentException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->flash('error', $exception->getMessage());
            $this->redirect('/');
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $this->redirect($this->returnPath());
    }

    public function update(int $userId): void
    {
        $this->verifyCsrfToken();
        $values = $this->readFormValues();
        $id = filter_var($values['id'], FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            http_response_code(400);
            echo 'A valid entry ID is required.';
            return;
        }

        $existing = $this->findEntry($id, $userId);
        if ($existing === null) {
            http_response_code(404);
            echo 'Entry not found.';
            return;
        }

        $errors = $this->validate($values);
        if ($errors !== []) {
            $this->flash('error', implode(' ', $errors));
            $this->redirect('/?edit=' . $id);
        }

        try {
            $accountId = $this->resolveAccount($userId, $values);
        } catch (\InvalidArgumentException $exception) {
            $this->flash('error', $exception->getMessage());
            $this->redirect('/?edit=' . $id);
        }
        $this->pdo->beginTransaction();
        try {
            $categoryId = $this->entries->ensureCategory($userId, $values['category']);
            $statement = $this->pdo->prepare(
                'UPDATE entries
                 SET type = :type, category = :category, category_id = :category_id,
                     amount_cents = :amount_cents, entry_date = :entry_date, tx_date = :tx_date,
                     note = :note, account_id = :account_id
                 WHERE id = :id AND user_id = :user_id'
            );
            $statement->execute([
                'type' => $values['type'],
                'category' => $values['category'],
                'category_id' => $categoryId,
                'amount_cents' => $values['amount_cents'],
                'entry_date' => $values['date'],
                'tx_date' => $values['date'],
                'note' => $values['note'],
                'account_id' => $accountId,
                'id' => $id,
                'user_id' => $userId,
            ]);
            $this->entries->syncTags($userId, $id, $values['tags']);
            $this->receipts->attachUploadedFile($userId, $id, $_FILES['receipt'] ?? []);
            $this->pdo->commit();
        } catch (\InvalidArgumentException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->flash('error', $exception->getMessage());
            $this->redirect('/?edit=' . $id);
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $this->flash('success', 'Entry updated.');
        $this->redirect($this->returnPath());
    }

    public function delete(int $userId): void
    {
        $this->verifyCsrfToken();
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) {
            http_response_code(400);
            echo 'A valid entry ID is required.';
            return;
        }

        if ($this->findEntry($id, $userId) === null) {
            http_response_code(404);
            echo 'Entry not found.';
            return;
        }

        $this->receipts->removeForEntry($userId, $id);
        $statement = $this->pdo->prepare('DELETE FROM entries WHERE id = :id AND user_id = :user_id');
        $statement->execute(['id' => $id, 'user_id' => $userId]);

        $this->flash('success', 'Entry deleted.');
        $this->redirect($this->returnPath());
    }

    private function readFormValues(): array
    {
        $amount = $this->postedString('amount');

        return [
            'id' => $this->postedString('id'),
            'type' => $this->postedString('type', 'expense'),
            'category' => $this->postedString('category'),
            'amount_cents' => EntryService::amountToCents($amount),
            'date' => $this->postedString('entry_date'),
            'note' => $this->postedString('note'),
            'tags' => $this->postedString('tags'),
            'account_id' => $this->postedString('account_id'),
        ];
    }

    private function validate(array $values): array
    {
        $errors = [];
        if (!in_array($values['type'], ['income', 'expense'], true)) {
            $errors[] = 'Choose income or expense.';
        }
        if ($values['category'] === '' || mb_strlen($values['category']) > 50) {
            $errors[] = 'Category is required and must be 50 characters or fewer.';
        }
        if ($values['amount_cents'] === null) {
            $errors[] = 'Enter an amount greater than zero with up to two decimal places.';
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $values['date']);
        $dateErrors = DateTimeImmutable::getLastErrors();
        if ($date === false
            || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
            || $date->format('Y-m-d') !== $values['date']) {
            $errors[] = 'Enter a valid transaction date.';
        }
        if (mb_strlen($values['note']) > 1000) {
            $errors[] = 'Note must be 1,000 characters or fewer.';
        }
        if (mb_strlen($values['tags']) > 400) {
            $errors[] = 'Tags must fit within 400 characters.';
        }
        $tags = preg_split('/[,;\n]+/', $values['tags']) ?: [];
        $tagNames = [];
        foreach ($tags as $tag) {
            $tag = trim($tag);
            if ($tag !== '' && mb_strlen($tag) > 40) {
                $errors[] = 'Each tag must be 40 characters or fewer.';
                break;
            }
            if ($tag !== '') {
                $tagNames[mb_strtolower($tag)] = true;
            }
        }
        if (count($tagNames) > 10) {
            $errors[] = 'Use no more than 10 tags for an entry.';
        }

        return $errors;
    }

    private function resolveAccount(int $userId, array $values): ?int
    {
        if ($values['account_id'] === '') {
            $statement = $this->pdo->prepare(
                'SELECT id FROM accounts WHERE user_id = :user_id AND payment_method = :method ORDER BY id LIMIT 1'
            );
            $statement->execute(['user_id' => $userId, 'method' => 'cash']);
            $id = $statement->fetchColumn();

            return $id === false ? null : (int) $id;
        }

        $accountId = filter_var($values['account_id'], FILTER_VALIDATE_INT);
        if ($accountId === false || $accountId < 1 || !$this->entries->accountBelongsToUser($accountId, $userId)) {
            throw new \InvalidArgumentException('Choose one of your own payment accounts.');
        }

        return $accountId;
    }

    private function findEntry(int $id, int $userId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM entries WHERE id = :id AND user_id = :user_id'
        );
        $statement->execute(['id' => $id, 'user_id' => $userId]);
        $entry = $statement->fetch();

        return $entry === false ? null : $entry;
    }

    private function postedString(string $key, string $default = ''): string
    {
        $value = $_POST[$key] ?? $default;

        return is_string($value) ? trim($value) : '';
    }

    private function returnPath(): string
    {
        $month = $_POST['return_month'] ?? '';
        $category = $_POST['return_category'] ?? '';
        $query = $_POST['return_q'] ?? '';
        $params = [];
        foreach (['month' => $month, 'category' => $category, 'q' => $query] as $key => $value) {
            if (is_string($value) && $value !== '') {
                $params[$key] = $value;
            }
        }

        return '/' . ($params === [] ? '' : '?' . http_build_query($params));
    }
}
