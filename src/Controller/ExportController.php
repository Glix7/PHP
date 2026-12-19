<?php

declare(strict_types=1);

namespace App\Controller;

use App\Finance\MonthFilter;
use PDO;

final class ExportController extends BaseController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function csv(int $userId): void
    {
        $filters = $this->filters();
        $entries = $this->entries($userId, $filters);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="expense-summary-' . $filters['month'] . '.csv"');
        header('Cache-Control: no-store');

        $output = fopen('php://output', 'w');
        if ($output === false) {
            throw new \RuntimeException('Could not prepare the CSV export.');
        }

        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, ['Date', 'Type', 'Category', 'Account', 'Payment method', 'Amount', 'Note']);
        foreach ($entries as $entry) {
            fputcsv($output, [
                $entry['tx_date'],
                ucfirst($entry['type']),
                $this->safeCell($entry['category']),
                $this->safeCell($entry['account_name'] ?? ''),
                $this->safeCell($entry['payment_method'] ?? ''),
                number_format((int) $entry['amount_cents'] / 100, 2, '.', ''),
                $this->safeCell($entry['note']),
            ]);
        }
        fclose($output);
    }

    public function printable(int $userId): void
    {
        $filters = $this->filters();
        $entries = $this->entries($userId, $filters);
        $income = 0;
        $expense = 0;
        foreach ($entries as $entry) {
            if ($entry['type'] === 'income') {
                $income += (int) $entry['amount_cents'];
            } else {
                $expense += (int) $entry['amount_cents'];
            }
        }

        $this->render('entries/print.php', [
            'filters' => $filters,
            'entries' => $entries,
            'totals' => [
                'income_cents' => $income,
                'expense_cents' => $expense,
                'balance_cents' => $income - $expense,
            ],
        ]);
    }

    private function entries(int $userId, array $filters): array
    {
        $start = $filters['month'] . '-01';
        $end = MonthFilter::parse($filters['month'])['month'];
        $end = \DateTimeImmutable::createFromFormat('!Y-m', $end)
            ->modify('first day of next month')
            ->format('Y-m-d');
        $where = ['e.user_id = :user_id', 'e.tx_date >= :start_date', 'e.tx_date < :end_date'];
        $parameters = ['user_id' => $userId, 'start_date' => $start, 'end_date' => $end];

        if ($filters['category'] !== '') {
            $where[] = 'e.category = :category';
            $parameters['category'] = $filters['category'];
        }
        if ($filters['q'] !== '') {
            $where[] = '(LOWER(e.category) LIKE :category_query OR LOWER(e.note) LIKE :note_query
                OR EXISTS (SELECT 1 FROM entry_tags et JOIN tags t ON t.id = et.tag_id
                           WHERE et.entry_id = e.id AND LOWER(t.name) LIKE :tag_query))';
            $needle = '%' . mb_strtolower($filters['q']) . '%';
            $parameters['category_query'] = $needle;
            $parameters['note_query'] = $needle;
            $parameters['tag_query'] = $needle;
        }

        $statement = $this->pdo->prepare(
            'SELECT e.tx_date, e.type, e.category, e.amount_cents, e.note,
                    a.name AS account_name, a.payment_method
             FROM entries e LEFT JOIN accounts a ON a.id = e.account_id AND a.user_id = e.user_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY e.tx_date, e.id'
        );
        $statement->execute($parameters);

        return $statement->fetchAll();
    }

    private function filters(): array
    {
        $month = MonthFilter::parse($_GET['month'] ?? null)['month'];
        $category = $_GET['category'] ?? '';
        $query = $_GET['q'] ?? '';

        return [
            'month' => $month,
            'category' => is_string($category) ? mb_substr(trim($category), 0, 80) : '',
            'q' => is_string($query) ? mb_substr(trim($query), 0, 100) : '',
        ];
    }

    private function safeCell(string $value): string
    {
        return preg_match('/^[\s]*[=+\-@]/u', $value) ? "'" . $value : $value;
    }
}
