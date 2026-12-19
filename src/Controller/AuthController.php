<?php

declare(strict_types=1);

namespace App\Controller;

use PDO;
use PDOException;

final class AuthController extends BaseController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function showLogin(): void
    {
        if ($this->isAuthenticated()) {
            $this->redirect('/');
        }

        $this->renderForm('login');
    }

    public function login(): void
    {
        $this->verifyCsrfToken();

        $email = strtolower(trim($this->inputString('email')));
        $password = $this->inputString('password', trim: false);
        $errors = [];

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid email address.';
        }

        if ($password === '') {
            $errors[] = 'Enter your password.';
        }

        if ($errors === []) {
            $statement = $this->pdo->prepare(
                'SELECT id, name, email, password_hash FROM users WHERE email = :email'
            );
            $statement->execute(['email' => $email]);
            $user = $statement->fetch();

            if ($user === false || !password_verify($password, $user['password_hash'])) {
                $errors[] = 'Email or password is incorrect.';
            } else {
                if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                    $updateStatement = $this->pdo->prepare(
                        'UPDATE users SET password_hash = :password_hash WHERE id = :id'
                    );
                    $updateStatement->execute([
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        'id' => $user['id'],
                    ]);
                }

                $this->startAuthenticatedSession($user);
                $this->redirect('/');
            }
        }

        $this->renderForm('login', $errors, ['email' => $email]);
    }

    public function showRegistration(): void
    {
        if ($this->isAuthenticated()) {
            $this->redirect('/');
        }

        $this->renderForm('register');
    }

    public function register(): void
    {
        $this->verifyCsrfToken();

        $name = trim($this->inputString('name'));
        $email = strtolower(trim($this->inputString('email')));
        $password = $this->inputString('password', trim: false);
        $passwordConfirmation = $this->inputString('password_confirmation', trim: false);
        $errors = [];

        if ($name === '' || mb_strlen($name) > 80) {
            $errors[] = 'Name is required and must be 80 characters or fewer.';
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254) {
            $errors[] = 'Enter a valid email address (maximum 254 characters).';
        }

        if (mb_strlen($password) < 12 || strlen($password) > 72) {
            $errors[] = 'Choose a password with at least 12 characters and no more than 72 bytes.';
        }

        if ($password !== $passwordConfirmation) {
            $errors[] = 'The password confirmation does not match.';
        }

        if ($errors !== []) {
            $this->renderForm('register', $errors, ['name' => $name, 'email' => $email]);
            return;
        }

        $this->pdo->beginTransaction();

        try {
            $statement = $this->pdo->prepare(
                'INSERT INTO users (name, email, password_hash)
                 VALUES (:name, :email, :password_hash)'
            );
            $statement->execute([
                'name' => $name,
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
            $userId = (int) $this->pdo->lastInsertId();

            $cashAccount = $this->pdo->prepare(
                'INSERT INTO accounts (user_id, name, payment_method) VALUES (:user_id, :name, :method)'
            );
            $cashAccount->execute([
                'user_id' => $userId,
                'name' => 'Cash',
                'method' => 'cash',
            ]);

            $userCount = (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            if ($userCount === 1) {
                $adoptEntries = $this->pdo->prepare('UPDATE entries SET user_id = :user_id WHERE user_id IS NULL');
                $adoptEntries->execute(['user_id' => $userId]);
            }

            $this->pdo->commit();
        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            $isDuplicateEmail = str_contains(
                strtolower($exception->getMessage()),
                'unique constraint failed: users.email'
            );
            if (!$isDuplicateEmail) {
                throw $exception;
            }

            $this->renderForm('register', ['An account with that email address already exists.'], [
                'name' => $name,
                'email' => $email,
            ]);
            return;
        }

        $this->startAuthenticatedSession([
            'id' => $userId,
            'name' => $name,
            'email' => $email,
        ]);
        $this->redirect('/');
    }

    public function logout(): void
    {
        $this->verifyCsrfToken();

        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $cookie['path'],
                'domain' => $cookie['domain'],
                'secure' => $cookie['secure'],
                'httponly' => $cookie['httponly'],
                'samesite' => $cookie['samesite'] ?? 'Lax',
            ]);
        }

        session_destroy();
        $this->redirect('/login');
    }

    private function renderForm(string $mode, array $errors = [], array $values = []): void
    {
        $this->render('auth/form.php', [
            'mode' => $mode,
            'errors' => $errors,
            'values' => $values,
        ]);
    }

    private function startAuthenticatedSession(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['user_name'] = $user['name'];
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }

    private function isAuthenticated(): bool
    {
        $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);

        return $userId !== false && $userId > 0;
    }

    private function inputString(string $key, bool $trim = true): string
    {
        $value = $_POST[$key] ?? '';

        if (!is_string($value)) {
            return '';
        }

        return $trim ? trim($value) : $value;
    }
}
