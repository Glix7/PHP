<?php

declare(strict_types=1);

namespace App\Controller;

use App\Finance\EntryService;
use App\Finance\ImportParser;
use App\Finance\StatementImporter;
use PDO;
use RuntimeException;

final class ImportController extends BaseController
{
    private EntryService $entries;
    private ImportParser $parser;
    private StatementImporter $importer;

    public function __construct(private readonly PDO $pdo)
    {
        $this->entries = new EntryService($pdo);
        $this->parser = new ImportParser();
        $this->importer = new StatementImporter($pdo);
    }

    public function import(int $userId): void
    {
        $this->verifyCsrfToken();
        $file = $_FILES['statement'] ?? [];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !isset($file['tmp_name'], $file['name'], $file['size'])
            || !is_uploaded_file($file['tmp_name'])) {
            $this->flash('error', 'Choose a CSV or OFX statement file to import.');
            $this->redirect('/');
        }
        if ((int) $file['size'] < 1 || (int) $file['size'] > 10485760) {
            $this->flash('error', 'Statement files must be between 1 byte and 10 MB.');
            $this->redirect('/');
        }

        $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!in_array($extension, ['csv', 'ofx'], true)) {
            $this->flash('error', 'Only CSV and OFX statement files are supported.');
            $this->redirect('/');
        }
        $content = file_get_contents($file['tmp_name']);
        if ($content === false) {
            throw new RuntimeException('Could not read the uploaded bank statement.');
        }

        try {
            $records = $this->parser->parse($content, $extension);
        } catch (RuntimeException $exception) {
            $this->flash('error', $exception->getMessage());
            $this->redirect('/');
        }

        if (count($records) > 5000) {
            $this->flash('error', 'A statement may contain no more than 5,000 transactions per import.');
            $this->redirect('/');
        }

        try {
            $result = $this->importer->import($userId, $records, $this->accountId($userId));
        } catch (\InvalidArgumentException $exception) {
            $this->flash('error', $exception->getMessage());
            $this->redirect('/');
        }

        $this->flash('success', sprintf(
            'Imported %d transaction(s); skipped %d duplicate(s).',
            $result['created'],
            $result['duplicates']
        ));
        $this->redirect('/');
    }

    private function accountId(int $userId): ?int
    {
        $rawId = $_POST['account_id'] ?? '';
        if (!is_string($rawId) || trim($rawId) === '') {
            return null;
        }
        $id = filter_var($rawId, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            return -1;
        }

        $statement = $this->pdo->prepare('SELECT id FROM accounts WHERE id = :id AND user_id = :user_id');
        $statement->execute(['id' => $id, 'user_id' => $userId]);
        $accountId = $statement->fetchColumn();

        if ($accountId === false) {
            return -1;
        }

        return (int) $accountId;
    }
}
