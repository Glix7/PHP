<?php

declare(strict_types=1);

namespace App\Controller;

use App\Finance\EntryService;
use PDO;

final class RuleController extends BaseController
{
    private EntryService $entries;

    public function __construct(private readonly PDO $pdo)
    {
        $this->entries = new EntryService($pdo);
    }

    public function create(int $userId): void
    {
        $this->verifyCsrfToken();
        $matchText = $this->input('match_text');
        $category = $this->input('category');
        if ($matchText === '' || mb_strlen($matchText) > 160 || $category === '' || mb_strlen($category) > 50) {
            $this->flash('error', 'Enter a description keyword and category (up to 160 and 50 characters).');
            $this->redirect('/');
        }

        $categoryId = $this->entries->ensureCategory($userId, $category);
        $statement = $this->pdo->prepare(
            'SELECT id FROM auto_category_rules WHERE user_id = :user_id AND match_text = :match_text'
        );
        $statement->execute(['user_id' => $userId, 'match_text' => mb_strtolower($matchText)]);
        if ($statement->fetchColumn() !== false) {
            $this->flash('error', 'That auto-categorization keyword already has a rule.');
            $this->redirect('/');
        }

        $insert = $this->pdo->prepare(
            'INSERT INTO auto_category_rules (user_id, match_text, category_id)
             VALUES (:user_id, :match_text, :category_id)'
        );
        $insert->execute([
            'user_id' => $userId,
            'match_text' => mb_strtolower($matchText),
            'category_id' => $categoryId,
        ]);
        $this->flash('success', 'Auto-categorization rule added.');
        $this->redirect('/');
    }

    public function delete(int $userId): void
    {
        $this->verifyCsrfToken();
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) {
            http_response_code(400);
            echo 'A valid rule ID is required.';
            return;
        }

        $statement = $this->pdo->prepare('DELETE FROM auto_category_rules WHERE id = :id AND user_id = :user_id');
        $statement->execute(['id' => $id, 'user_id' => $userId]);
        $this->flash('success', 'Auto-categorization rule removed.');
        $this->redirect('/');
    }

    private function input(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
