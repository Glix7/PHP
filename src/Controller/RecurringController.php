<?php

declare(strict_types=1);

namespace App\Controller;

use App\Finance\EntryService;
use DateTimeImmutable;
use PDO;

final class RecurringController extends BaseController
{
    private EntryService $entries;

    public function __construct(private readonly PDO $pdo)
    {
        $this->entries = new EntryService($pdo);
    }

    public function create(int $userId): void
    {
        $this->verifyCsrfToken();
        $type = $this->input('type');
        $category = $this->input('category');
        $amount = EntryService::amountToCents($this->input('amount'));
        $frequency = $this->input('frequency');
        $date = $this->input('next_run_date');
        $dateValue = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $dateErrors = DateTimeImmutable::getLastErrors();
        $validDate = $dateValue !== false
            && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
            && $dateValue->format('Y-m-d') === $date;

        if (!in_array($type, ['income', 'expense'], true)
            || $category === ''
            || mb_strlen($category) > 50
            || $amount === null
            || !in_array($frequency, ['daily', 'weekly', 'monthly', 'yearly'], true)
            || !$validDate) {
            $this->flash('error', 'Provide a type, category, positive amount, supported frequency, and valid next run date.');
            $this->redirect('/');
        }

        $categoryId = $this->entries->ensureCategory($userId, $category);
        $accountId = $this->optionalAccountId($userId);
        $insert = $this->pdo->prepare(
            'INSERT INTO recurring_templates
                (user_id, type, category, category_id, amount_cents, note, account_id, frequency, next_run_date, active)
             VALUES
                (:user_id, :type, :category, :category_id, :amount_cents, :note, :account_id, :frequency, :next_run_date, 1)'
        );
        $insert->execute([
            'user_id' => $userId,
            'type' => $type,
            'category' => $category,
            'category_id' => $categoryId,
            'amount_cents' => $amount,
            'note' => $this->input('note'),
            'account_id' => $accountId,
            'frequency' => $frequency,
            'next_run_date' => $date,
        ]);
        $this->flash('success', 'Recurring transaction scheduled.');
        $this->redirect('/');
    }

    public function toggle(int $userId): void
    {
        $this->verifyCsrfToken();
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) {
            http_response_code(400);
            echo 'A valid recurring transaction ID is required.';
            return;
        }

        $statement = $this->pdo->prepare(
            'UPDATE recurring_templates SET active = CASE WHEN active = 1 THEN 0 ELSE 1 END
             WHERE id = :id AND user_id = :user_id'
        );
        $statement->execute(['id' => $id, 'user_id' => $userId]);
        $this->flash('success', 'Recurring transaction status updated.');
        $this->redirect('/');
    }

    private function optionalAccountId(int $userId): ?int
    {
        $id = filter_var($_POST['account_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) {
            return null;
        }

        $statement = $this->pdo->prepare('SELECT id FROM accounts WHERE id = :id AND user_id = :user_id');
        $statement->execute(['id' => $id, 'user_id' => $userId]);
        $accountId = $statement->fetchColumn();

        return $accountId === false ? null : (int) $accountId;
    }

    private function input(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
