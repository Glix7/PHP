<?php

declare(strict_types=1);

namespace App\Controller;

use App\Finance\ReceiptStorage;
use PDO;
use RuntimeException;

final class ReceiptController extends BaseController
{
    private ReceiptStorage $receipts;

    public function __construct(private readonly PDO $pdo, string $receiptDirectory)
    {
        $this->receipts = new ReceiptStorage($pdo, $receiptDirectory);
    }

    public function download(int $userId): void
    {
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) {
            http_response_code(400);
            echo 'A valid receipt ID is required.';
            return;
        }

        $attachment = $this->receipts->attachmentForUser($id, $userId);
        if ($attachment === null) {
            http_response_code(404);
            echo 'Receipt not found.';
            return;
        }

        $path = $this->receipts->pathFor($attachment);
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('The receipt metadata exists, but its private file is unavailable.');
        }

        header('Content-Type: ' . $attachment['mime_type']);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="receipt"; filename*=UTF-8\'\'' . rawurlencode($attachment['original_name']));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');

        if (readfile($path) === false) {
            throw new RuntimeException('Could not stream the private receipt file.');
        }
    }

    public function delete(int $userId): void
    {
        $this->verifyCsrfToken();
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) {
            http_response_code(400);
            echo 'A valid receipt ID is required.';
            return;
        }

        $statement = $this->pdo->prepare(
            'SELECT entry_id FROM receipt_attachments WHERE id = :id AND user_id = :user_id'
        );
        $statement->execute(['id' => $id, 'user_id' => $userId]);
        $entryId = $statement->fetchColumn();
        if ($entryId === false) {
            http_response_code(404);
            echo 'Receipt not found.';
            return;
        }

        $attachments = $this->receipts->attachmentForUser($id, $userId);
        if ($attachments !== null) {
            $path = $this->receipts->pathFor($attachments);
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('Could not remove the receipt file.');
            }
        }
        $delete = $this->pdo->prepare('DELETE FROM receipt_attachments WHERE id = :id AND user_id = :user_id');
        $delete->execute(['id' => $id, 'user_id' => $userId]);
        $this->flash('success', 'Receipt removed.');
        $this->redirect('/?edit=' . (int) $entryId);
    }
}
