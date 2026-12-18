<?php

declare(strict_types=1);

namespace App\Controller;

use DateTimeImmutable;
use PDO;

final class EntryController extends BaseController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function index(int $userId): void
    {
        $categoryFilter = $_GET['category'] ?? '';
        $filters = [
            'month' => $this->validMonth($_GET['month'] ?? ''),
            'category' => is_string($categoryFilter) ? trim($categoryFilter) : '',
        ];
        $where = ['user_id = :user_id'];
        $parameters = ['user_id' => $userId];

        if ($filters['month'] !== '') {
            $where[] = 'entry_date >= :month_start AND entry_date < :next_month';
            $monthStart = DateTimeImmutable::createFromFormat('!Y-m', $filters['month']);
            $parameters['month_start'] = $monthStart->format('Y-m-01');
            $parameters['next_month'] = $monthStart->modify('first day of next month')->format('Y-m-d');
        }

        if ($filters['category'] !== '') {
            $where[] = 'category = :category';
            $parameters['category'] = $filters['category'];
        }

        $whereSql = ' WHERE ' . implode(' AND ', $where);
        $entriesStatement = $this->pdo->prepare(
            'SELECT id, type, category, amount_cents, entry_date, note
             FROM entries' . $whereSql . ' ORDER BY entry_date DESC, id DESC'
        );
        $entriesStatement->execute($parameters);

        $totalsStatement = $this->pdo->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN type = 'income' THEN amount_cents ELSE 0 END), 0) AS income_cents,
                COALESCE(SUM(CASE WHEN type = 'expense' THEN amount_cents ELSE 0 END), 0) AS expense_cents
             FROM entries" . $whereSql
        );
        $totalsStatement->execute($parameters);

        $categoryStatement = $this->pdo->prepare(
            'SELECT DISTINCT category FROM entries WHERE user_id = :user_id ORDER BY category'
        );
        $categoryStatement->execute(['user_id' => $userId]);
        $categories = $categoryStatement->fetchAll(PDO::FETCH_COLUMN);
        $editingEntry = null;
        $editId = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);

        if ($editId !== null && $editId !== false) {
            $editStatement = $this->pdo->prepare('SELECT * FROM entries WHERE id = :id AND user_id = :user_id');
            $editStatement->execute(['id' => $editId, 'user_id' => $userId]);
            $editingEntry = $editStatement->fetch();

            if ($editingEntry === false) {
                http_response_code(404);
                $editingEntry = null;
            }
        }

        $this->render('entries/index.php', [
            'entries' => $entriesStatement->fetchAll(),
            'totals' => $totalsStatement->fetch(),
            'categories' => $categories,
            'filters' => $filters,
            'editingEntry' => $editingEntry,
            'errors' => [],
            'formValues' => $this->emptyFormValues(),
        ]);
    }

    public function store(int $userId): void
    {
        $this->verifyCsrfToken();
        $values = $this->readFormValues();
        $validated = $this->validate($values);

        if ($validated['errors'] !== []) {
            $this->renderWithErrors($values, $validated['errors'], $userId);
            return;
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO entries (user_id, type, category, amount_cents, entry_date, note)
             VALUES (:user_id, :type, :category, :amount_cents, :entry_date, :note)'
        );
        $statement->execute($validated['data'] + ['user_id' => $userId]);

        $this->redirect('/');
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

        $validated = $this->validate($values);
        if ($validated['errors'] !== []) {
            $this->renderWithErrors($values, $validated['errors'], $userId, $id);
            return;
        }

        $statement = $this->pdo->prepare(
            'UPDATE entries
             SET type = :type, category = :category, amount_cents = :amount_cents,
                 entry_date = :entry_date, note = :note
             WHERE id = :id AND user_id = :user_id'
        );
        $statement->execute($validated['data'] + ['id' => $id, 'user_id' => $userId]);

        $this->redirect('/');
    }

    public function delete(int $userId): void
    {
        $this->verifyCsrfToken();
        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

        if ($id === null || $id === false || $id < 1) {
            http_response_code(400);
            echo 'A valid entry ID is required.';
            return;
        }

        $statement = $this->pdo->prepare('DELETE FROM entries WHERE id = :id AND user_id = :user_id');
        $statement->execute(['id' => $id, 'user_id' => $userId]);

        $this->redirect('/');
    }

    private function renderWithErrors(array $values, array $errors, int $userId, ?int $editingId = null): void
    {
        $entriesStatement = $this->pdo->prepare(
            'SELECT id, type, category, amount_cents, entry_date, note
             FROM entries WHERE user_id = :user_id ORDER BY entry_date DESC, id DESC'
        );
        $entriesStatement->execute(['user_id' => $userId]);
        $totalsStatement = $this->pdo->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN type = 'income' THEN amount_cents ELSE 0 END), 0) AS income_cents,
                COALESCE(SUM(CASE WHEN type = 'expense' THEN amount_cents ELSE 0 END), 0) AS expense_cents
             FROM entries WHERE user_id = :user_id"
        );
        $totalsStatement->execute(['user_id' => $userId]);

        $editingEntry = null;
        if ($editingId !== null) {
            $statement = $this->pdo->prepare('SELECT * FROM entries WHERE id = :id AND user_id = :user_id');
            $statement->execute(['id' => $editingId, 'user_id' => $userId]);
            $editingEntry = $statement->fetch() ?: null;
        }

        $categoryStatement = $this->pdo->prepare(
            'SELECT DISTINCT category FROM entries WHERE user_id = :user_id ORDER BY category'
        );
        $categoryStatement->execute(['user_id' => $userId]);

        $this->render('entries/index.php', [
            'entries' => $entriesStatement->fetchAll(),
            'totals' => $totalsStatement->fetch(),
            'categories' => $categoryStatement->fetchAll(PDO::FETCH_COLUMN),
            'filters' => ['month' => '', 'category' => ''],
            'editingEntry' => $editingEntry,
            'errors' => $errors,
            'formValues' => $values,
        ]);
    }

    private function readFormValues(): array
    {
        return [
            'id' => $this->postedString('id'),
            'type' => $this->postedString('type', 'expense'),
            'category' => $this->postedString('category'),
            'amount' => $this->postedString('amount'),
            'entry_date' => $this->postedString('entry_date'),
            'note' => $this->postedString('note'),
        ];
    }

    private function postedString(string $key, string $default = ''): string
    {
        $value = $_POST[$key] ?? $default;

        return is_string($value) ? trim($value) : '';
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
        ];
    }

    private function validate(array $values): array
    {
        $errors = [];
        $amountPattern = '/^\d{1,9}(?:\.\d{1,2})?$/';

        if (!in_array($values['type'], ['income', 'expense'], true)) {
            $errors[] = 'Choose income or expense.';
        }

        if ($values['category'] === '' || mb_strlen($values['category']) > 50) {
            $errors[] = 'Category is required and must be 50 characters or fewer.';
        }

        if (!preg_match($amountPattern, $values['amount'])) {
            $errors[] = 'Enter an amount greater than zero with up to two decimal places.';
        }

        if (!$this->isValidDate($values['entry_date'])) {
            $errors[] = 'Enter a valid date.';
        }

        if (mb_strlen($values['note']) > 1000) {
            $errors[] = 'Note must be 1,000 characters or fewer.';
        }

        if ($errors !== []) {
            return ['data' => [], 'errors' => $errors];
        }

        [$whole, $fraction] = array_pad(explode('.', $values['amount'], 2), 2, '');
        $amountCents = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');

        if ($amountCents < 1) {
            return ['data' => [], 'errors' => ['Amount must be greater than zero.']];
        }

        return [
            'data' => [
                'type' => $values['type'],
                'category' => $values['category'],
                'amount_cents' => $amountCents,
                'entry_date' => $values['entry_date'],
                'note' => $values['note'],
            ],
            'errors' => [],
        ];
    }

    private function isValidDate(string $date): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $dateErrors = DateTimeImmutable::getLastErrors();

        return $parsed !== false
            && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
            && $parsed->format('Y-m-d') === $date;
    }

    private function validMonth(mixed $month): string
    {
        if (!is_string($month) || !preg_match('/^\d{4}-\d{2}$/', $month)) {
            return '';
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m', $month);
        $dateErrors = DateTimeImmutable::getLastErrors();

        return $parsed !== false
            && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
            && $parsed->format('Y-m') === $month
                ? $month
                : '';
    }
}
