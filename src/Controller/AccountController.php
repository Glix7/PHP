<?php

declare(strict_types=1);

namespace App\Controller;

use PDO;

final class AccountController extends BaseController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(int $userId): void
    {
        $this->verifyCsrfToken();
        $name = $this->input('name');
        $method = $this->input('payment_method');
        if ($name === '' || mb_strlen($name) > 80 || !in_array($method, ['cash', 'upi', 'bank', 'card'], true)) {
            $this->flash('error', 'Enter an account name (up to 80 characters) and choose cash, UPI, bank, or card.');
            $this->redirect('/');
        }

        $statement = $this->pdo->prepare(
            'SELECT id FROM accounts WHERE user_id = :user_id AND name = :name'
        );
        $statement->execute(['user_id' => $userId, 'name' => $name]);
        if ($statement->fetchColumn() !== false) {
            $this->flash('error', 'An account with that name already exists.');
            $this->redirect('/');
        }

        $insert = $this->pdo->prepare(
            'INSERT INTO accounts (user_id, name, payment_method) VALUES (:user_id, :name, :method)'
        );
        $insert->execute(['user_id' => $userId, 'name' => $name, 'method' => $method]);

        $this->flash('success', 'Payment account added.');
        $this->redirect('/');
    }

    private function input(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
