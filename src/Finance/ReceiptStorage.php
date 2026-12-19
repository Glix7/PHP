<?php

declare(strict_types=1);

namespace App\Finance;

use PDO;
use RuntimeException;

final class ReceiptStorage
{
    private const MAX_BYTES = 5242880;

    private const ALLOWED_MIME_TYPES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $storageDirectory
    ) {
    }

    public function attachUploadedFile(int $userId, int $entryId, array $file): void
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return;
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \InvalidArgumentException('Receipt upload failed. Choose the file again and retry.');
        }
        if (!isset($file['tmp_name'], $file['size']) || !is_uploaded_file($file['tmp_name'])) {
            throw new \InvalidArgumentException('The uploaded receipt could not be verified.');
        }
        if ((int) $file['size'] < 1 || (int) $file['size'] > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Receipts must be between 1 byte and 5 MB.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!is_string($mime) || !isset(self::ALLOWED_MIME_TYPES[$mime])) {
            throw new \InvalidArgumentException('Receipts must be PDF, JPEG, PNG, or WebP files.');
        }

        if (!is_dir($this->storageDirectory)
            && !mkdir($this->storageDirectory, 0700, true)
            && !is_dir($this->storageDirectory)) {
            throw new RuntimeException('Could not create the private receipt storage folder.');
        }

        $storageName = bin2hex(random_bytes(20)) . '.' . self::ALLOWED_MIME_TYPES[$mime];
        $destination = $this->storageDirectory . DIRECTORY_SEPARATOR . $storageName;
        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new RuntimeException('Could not save the receipt file.');
        }
        chmod($destination, 0600);

        try {
            $statement = $this->pdo->prepare(
                'INSERT INTO receipt_attachments
                    (user_id, entry_id, storage_name, original_name, mime_type, size_bytes)
                 VALUES (:user_id, :entry_id, :storage_name, :original_name, :mime_type, :size_bytes)'
            );
            $statement->execute([
                'user_id' => $userId,
                'entry_id' => $entryId,
                'storage_name' => $storageName,
                'original_name' => mb_substr(basename((string) $file['name']), 0, 255),
                'mime_type' => $mime,
                'size_bytes' => (int) $file['size'],
            ]);
        } catch (\Throwable $exception) {
            if (is_file($destination) && !unlink($destination)) {
                throw new RuntimeException('Receipt metadata failed and its uploaded file could not be removed.', previous: $exception);
            }
            throw $exception;
        }
    }

    public function attachmentForUser(int $attachmentId, int $userId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, storage_name, original_name, mime_type, size_bytes
             FROM receipt_attachments WHERE id = :id AND user_id = :user_id'
        );
        $statement->execute(['id' => $attachmentId, 'user_id' => $userId]);
        $attachment = $statement->fetch();

        return $attachment === false ? null : $attachment;
    }

    public function pathFor(array $attachment): string
    {
        if (!preg_match('/^[a-f0-9]{40}\.(pdf|jpg|png|webp)$/', $attachment['storage_name'])) {
            throw new RuntimeException('Receipt metadata contains an invalid storage name.');
        }

        return $this->storageDirectory . DIRECTORY_SEPARATOR . $attachment['storage_name'];
    }

    public function removeForEntry(int $userId, int $entryId): void
    {
        $statement = $this->pdo->prepare(
            'SELECT id, storage_name FROM receipt_attachments WHERE user_id = :user_id AND entry_id = :entry_id'
        );
        $statement->execute(['user_id' => $userId, 'entry_id' => $entryId]);

        foreach ($statement->fetchAll() as $attachment) {
            $path = $this->pathFor($attachment);
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('Could not remove the receipt file.');
            }
            $delete = $this->pdo->prepare('DELETE FROM receipt_attachments WHERE id = :id AND user_id = :user_id');
            $delete->execute(['id' => $attachment['id'], 'user_id' => $userId]);
        }
    }
}
