<?php

declare(strict_types=1);

namespace App\Controller;

use App\Finance\CashFlowCalculator;
use App\Finance\MonthFilter;
use DateTimeImmutable;
use PDO;

final class DashboardController extends BaseController
{
    private const PAGE_SIZE = 25;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function index(int $userId): void
    {
        $monthResult = MonthFilter::parse($_GET['month'] ?? null);
        $month = $monthResult['month'];
        $category = $this->queryString('category', 80);
        $search = $this->queryString('q', 100);
        $page = max(1, (int) filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT));
        $start = $month . '-01';
        $nextMonth = DateTimeImmutable::createFromFormat('!Y-m', $month)
            ->modify('first day of next month')
            ->format('Y-m-d');
        $previousMonth = MonthFilter::previous($month);
        $previousStart = $previousMonth . '-01';
        $previousEnd = $start;

        $totals = $this->periodTotals($userId, $start, $nextMonth);
        $previousTotals = $this->periodTotals($userId, $previousStart, $previousEnd);
        $budgetTotal = $this->budgetTotal($userId, $month);
        $metrics = CashFlowCalculator::metrics(
            (int) $totals['income_cents'],
            (int) $totals['expense_cents'],
            (int) $previousTotals['income_cents'],
            (int) $previousTotals['expense_cents'],
            $budgetTotal,
            MonthFilter::daysElapsed($month)
        );

        $budgetStatement = $this->pdo->prepare(
            "SELECT c.id, c.name, b.id AS budget_id,
                    COALESCE(b.amount_cents, 0) AS budget_cents,
                    COALESCE(SUM(e.amount_cents), 0) AS spent_cents
             FROM categories c
             LEFT JOIN monthly_budgets b
                ON b.category_id = c.id AND b.user_id = c.user_id AND b.month = :budget_month
             LEFT JOIN entries e
                ON e.category_id = c.id AND e.user_id = c.user_id AND e.type = 'expense'
                AND e.tx_date >= :range_start AND e.tx_date < :range_end
             WHERE c.user_id = :user_id
             GROUP BY c.id, c.name, b.id, b.amount_cents
             ORDER BY c.name"
        );
        $budgetStatement->execute([
            'budget_month' => $month,
            'range_start' => $start,
            'range_end' => $nextMonth,
            'user_id' => $userId,
        ]);
        $budgets = $budgetStatement->fetchAll();
        foreach ($budgets as &$budget) {
            $budget['status'] = CashFlowCalculator::budgetStatus(
                (int) $budget['spent_cents'],
                (int) $budget['budget_cents']
            );
        }
        unset($budget);

        $where = ['e.user_id = :user_id', 'e.tx_date >= :range_start', 'e.tx_date < :range_end'];
        $parameters = [
            'user_id' => $userId,
            'range_start' => $start,
            'range_end' => $nextMonth,
        ];
        if ($category !== '') {
            $where[] = 'e.category = :category';
            $parameters['category'] = $category;
        }
        if ($search !== '') {
            $where[] = '(LOWER(e.category) LIKE :search_category OR LOWER(e.note) LIKE :search_note
                OR EXISTS (SELECT 1 FROM entry_tags et JOIN tags t ON t.id = et.tag_id
                           WHERE et.entry_id = e.id AND LOWER(t.name) LIKE :search_tags))';
            $needle = '%' . mb_strtolower($search) . '%';
            $parameters['search_category'] = $needle;
            $parameters['search_note'] = $needle;
            $parameters['search_tags'] = $needle;
        }
        $whereSql = implode(' AND ', $where);

        $countStatement = $this->pdo->prepare('SELECT COUNT(*) FROM entries e WHERE ' . $whereSql);
        $countStatement->execute($parameters);
        $totalEntries = (int) $countStatement->fetchColumn();
        $pageCount = max(1, (int) ceil($totalEntries / self::PAGE_SIZE));
        $page = min($page, $pageCount);

        $entriesStatement = $this->pdo->prepare(
            'SELECT e.id, e.type, e.category, e.amount_cents, e.entry_date, e.note, e.account_id,
                    a.name AS account_name, a.payment_method,
                    (SELECT COUNT(*) FROM receipt_attachments r WHERE r.entry_id = e.id AND r.user_id = e.user_id) AS receipt_count
             FROM entries e
             LEFT JOIN accounts a ON a.id = e.account_id AND a.user_id = e.user_id
             WHERE ' . $whereSql . '
             ORDER BY e.tx_date DESC, e.id DESC
             LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) {
            $entriesStatement->bindValue(':' . $key, $value);
        }
        $entriesStatement->bindValue(':limit', self::PAGE_SIZE, PDO::PARAM_INT);
        $entriesStatement->bindValue(':offset', ($page - 1) * self::PAGE_SIZE, PDO::PARAM_INT);
        $entriesStatement->execute();
        $entries = $entriesStatement->fetchAll();
        $tagStatement = $this->pdo->prepare(
            'SELECT t.name FROM tags t JOIN entry_tags et ON et.tag_id = t.id
             WHERE et.entry_id = :entry_id ORDER BY t.name'
        );
        $receiptStatement = $this->pdo->prepare(
            'SELECT id, original_name FROM receipt_attachments
             WHERE entry_id = :entry_id AND user_id = :user_id ORDER BY id'
        );
        foreach ($entries as &$entry) {
            $tagStatement->execute(['entry_id' => $entry['id']]);
            $entry['tags'] = $tagStatement->fetchAll(PDO::FETCH_COLUMN);
            $receiptStatement->execute(['entry_id' => $entry['id'], 'user_id' => $userId]);
            $entry['receipts'] = $receiptStatement->fetchAll();
        }
        unset($entry);

        $categoryStatement = $this->pdo->prepare('SELECT name FROM categories WHERE user_id = :user_id ORDER BY name');
        $categoryStatement->execute(['user_id' => $userId]);
        $categories = $categoryStatement->fetchAll(PDO::FETCH_COLUMN);

        $accountStatement = $this->pdo->prepare(
            'SELECT id, name, payment_method FROM accounts WHERE user_id = :user_id ORDER BY name'
        );
        $accountStatement->execute(['user_id' => $userId]);
        $accounts = $accountStatement->fetchAll();

        $recurringStatement = $this->pdo->prepare(
            'SELECT id, type, category, amount_cents, frequency, next_run_date, active
             FROM recurring_templates WHERE user_id = :user_id ORDER BY active DESC, next_run_date'
        );
        $recurringStatement->execute(['user_id' => $userId]);

        $rulesStatement = $this->pdo->prepare(
            'SELECT r.id, r.match_text, c.name AS category
             FROM auto_category_rules r JOIN categories c ON c.id = r.category_id
             WHERE r.user_id = :user_id ORDER BY r.match_text'
        );
        $rulesStatement->execute(['user_id' => $userId]);

        $this->render('entries/index.php', [
            'entries' => $entries,
            'metrics' => $metrics,
            'budgets' => $budgets,
            'categories' => $categories,
            'accounts' => $accounts,
            'recurring' => $recurringStatement->fetchAll(),
            'rules' => $rulesStatement->fetchAll(),
            'filters' => ['month' => $month, 'category' => $category, 'q' => $search],
            'page' => $page,
            'pageCount' => $pageCount,
            'totalEntries' => $totalEntries,
            'monthInvalid' => !$monthResult['valid'],
            'editingEntry' => $this->editingEntry($userId),
            'errors' => [],
            'formValues' => $this->emptyFormValues(),
        ]);
    }

    private function periodTotals(int $userId, string $start, string $end): array
    {
        $statement = $this->pdo->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN type = 'income' THEN amount_cents ELSE 0 END), 0) AS income_cents,
                COALESCE(SUM(CASE WHEN type = 'expense' THEN amount_cents ELSE 0 END), 0) AS expense_cents
             FROM entries WHERE user_id = :user_id AND tx_date >= :start_date AND tx_date < :end_date"
        );
        $statement->execute(['user_id' => $userId, 'start_date' => $start, 'end_date' => $end]);

        return $statement->fetch();
    }

    private function budgetTotal(int $userId, string $month): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COALESCE(SUM(amount_cents), 0) FROM monthly_budgets WHERE user_id = :user_id AND month = :month'
        );
        $statement->execute(['user_id' => $userId, 'month' => $month]);

        return (int) $statement->fetchColumn();
    }

    private function editingEntry(int $userId): ?array
    {
        $id = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) {
            return null;
        }

        $statement = $this->pdo->prepare(
            'SELECT e.*, a.name AS account_name,
                    (SELECT id FROM receipt_attachments r WHERE r.entry_id = e.id AND r.user_id = e.user_id LIMIT 1) AS receipt_id,
                    (SELECT original_name FROM receipt_attachments r WHERE r.entry_id = e.id AND r.user_id = e.user_id LIMIT 1) AS receipt_name
             FROM entries e LEFT JOIN accounts a ON a.id = e.account_id AND a.user_id = e.user_id
             WHERE e.id = :id AND e.user_id = :user_id'
        );
        $statement->execute(['id' => $id, 'user_id' => $userId]);
        $entry = $statement->fetch();
        if ($entry === false) {
            return null;
        }

        $tagStatement = $this->pdo->prepare(
            'SELECT t.name FROM tags t JOIN entry_tags et ON et.tag_id = t.id WHERE et.entry_id = :entry_id ORDER BY t.name'
        );
        $tagStatement->execute(['entry_id' => $id]);
        $entry['tags'] = implode(', ', $tagStatement->fetchAll(PDO::FETCH_COLUMN));
        $receiptStatement = $this->pdo->prepare(
            'SELECT id, original_name FROM receipt_attachments WHERE entry_id = :entry_id AND user_id = :user_id ORDER BY id'
        );
        $receiptStatement->execute(['entry_id' => $id, 'user_id' => $userId]);
        $entry['receipts'] = $receiptStatement->fetchAll();

        return $entry;
    }

    private function emptyFormValues(): array
    {
        return [
            'id' => '',
            'type' => 'expense',
            'category' => '',
            'amount' => '',
            'entry_date' => date('Y-m-d'),
            'note' => '',
            'tags' => '',
            'account_id' => '',
        ];
    }

    private function queryString(string $key, int $maxLength): string
    {
        $value = $_GET[$key] ?? '';

        return is_string($value) ? mb_substr(trim($value), 0, $maxLength) : '';
    }
}
