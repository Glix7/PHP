<?php

declare(strict_types=1);

namespace App\Controller;

use App\Finance\EntryService;
use App\Finance\MonthFilter;
use PDO;
use RuntimeException;

final class BudgetController extends BaseController
{
    private EntryService $entries;

    public function __construct(private readonly PDO $pdo)
    {
        $this->entries = new EntryService($pdo);
    }

    public function save(int $userId): void
    {
        $this->verifyCsrfToken();
        $category = $this->input('category');
        $amount = EntryService::amountToCents($this->input('amount'));
        $month = MonthFilter::parse($this->input('month'));

        if ($category === '' || mb_strlen($category) > 50 || $amount === null || !$month['valid']) {
            $this->flash('error', 'Choose a category, valid month, and positive monthly budget.');
            $this->redirect('/');
        }

        $categoryId = $this->entries->ensureCategory($userId, $category);
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? 'INSERT INTO monthly_budgets (user_id, category_id, month, amount_cents)
               VALUES (:user_id, :category_id, :month, :amount_cents)
               ON CONFLICT(user_id, category_id, month) DO UPDATE SET amount_cents = excluded.amount_cents, updated_at = CURRENT_TIMESTAMP'
            : 'INSERT INTO monthly_budgets (user_id, category_id, month, amount_cents)
               VALUES (:user_id, :category_id, :month, :amount_cents)
               ON DUPLICATE KEY UPDATE amount_cents = VALUES(amount_cents), updated_at = CURRENT_TIMESTAMP';
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'user_id' => $userId,
            'category_id' => $categoryId,
            'month' => $month['month'],
            'amount_cents' => $amount,
        ]);

        $this->flash('success', 'Monthly category budget saved.');
        $this->redirect('/?' . http_build_query(['month' => $month['month']]));
    }

    public function delete(int $userId): void
    {
        $this->verifyCsrfToken();
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) {
            http_response_code(400);
            echo 'A valid budget ID is required.';
            return;
        }

        $statement = $this->pdo->prepare('DELETE FROM monthly_budgets WHERE id = :id AND user_id = :user_id');
        $statement->execute(['id' => $id, 'user_id' => $userId]);
        $this->flash('success', 'Budget removed.');
        $this->redirect('/');
    }

    private function input(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
