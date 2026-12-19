<?php

declare(strict_types=1);

namespace App\Finance;

use DateTimeImmutable;
use RuntimeException;

final class ImportParser
{
    public function parse(string $content, string $format): array
    {
        $format = strtolower($format);

        return match ($format) {
            'csv' => $this->parseCsv($content),
            'ofx' => $this->parseOfx($content),
            default => throw new RuntimeException('Upload a CSV or OFX bank statement.'),
        };
    }

    public static function duplicateHash(string $date, int $amountCents, string $description): string
    {
        $merchant = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $description) ?? ''));
        $canonical = implode('|', [$date, (string) $amountCents, $merchant]);

        return hash('sha256', $canonical);
    }

    private function parseCsv(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $firstLine = strtok($content, "\r\n") ?: '';
        $delimiter = $this->detectDelimiter($firstLine);
        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            throw new RuntimeException('Could not read the uploaded CSV.');
        }

        fwrite($stream, $content);
        rewind($stream);
        $headers = fgetcsv($stream, 0, $delimiter, '"', '');

        if (!is_array($headers) || $headers === []) {
            fclose($stream);
            throw new RuntimeException('The CSV file is empty or has no header row.');
        }

        $columns = [];
        foreach ($headers as $index => $header) {
            $columns[$this->normalizeHeader((string) $header)] = $index;
        }

        $dateIndex = $this->firstColumn($columns, ['date', 'posteddate', 'transactiondate', 'txdate']);
        $descriptionIndex = $this->firstColumn($columns, ['description', 'merchant', 'payee', 'name', 'memo']);
        $amountIndex = $this->firstColumn($columns, ['amount', 'transactionamount']);
        $debitIndex = $this->firstColumn($columns, ['debit', 'withdrawal', 'withdrawals']);
        $creditIndex = $this->firstColumn($columns, ['credit', 'deposit', 'deposits']);

        if ($dateIndex === null || $descriptionIndex === null || ($amountIndex === null && $debitIndex === null && $creditIndex === null)) {
            fclose($stream);
            throw new RuntimeException('CSV headers must include a date, description, and amount or debit/credit columns.');
        }

        $records = [];
        $line = 1;
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if ($row === [null] || $row === []) {
                continue;
            }

            try {
                $date = $this->parseDate((string) ($row[$dateIndex] ?? ''));
                $description = trim((string) ($row[$descriptionIndex] ?? ''));
                if ($description === '') {
                    throw new RuntimeException('Description is blank.');
                }

                if ($amountIndex !== null) {
                    [$type, $amountCents] = $this->parseSignedAmount((string) ($row[$amountIndex] ?? ''));
                } else {
                    $debit = $debitIndex === null ? 0 : $this->parseUnsignedCents((string) ($row[$debitIndex] ?? ''));
                    $credit = $creditIndex === null ? 0 : $this->parseUnsignedCents((string) ($row[$creditIndex] ?? ''));
                    if ($debit > 0 && $credit > 0) {
                        throw new RuntimeException('A row cannot contain both debit and credit amounts.');
                    }
                    $type = $credit > 0 ? 'income' : 'expense';
                    $amountCents = $credit > 0 ? $credit : $debit;
                }

                if (isset($columns['type'])) {
                    $typeValue = mb_strtolower(trim((string) ($row[$columns['type']] ?? '')));
                    if (in_array($typeValue, ['income', 'credit', 'deposit'], true)) {
                        $type = 'income';
                    } elseif (in_array($typeValue, ['expense', 'debit', 'withdrawal'], true)) {
                        $type = 'expense';
                    }
                }

                $records[] = $this->record($date, $type, $amountCents, $description);
            } catch (RuntimeException $exception) {
                fclose($stream);
                throw new RuntimeException(sprintf('CSV row %d: %s', $line, $exception->getMessage()), previous: $exception);
            }
        }

        fclose($stream);

        return $records;
    }

    private function parseOfx(string $content): array
    {
        if (!preg_match_all('/<STMTTRN>(.*?)<\/STMTTRN>/si', $content, $transactions)) {
            throw new RuntimeException('No bank transactions were found in the OFX file.');
        }

        $records = [];
        foreach ($transactions[1] as $index => $transaction) {
            $dateRaw = $this->ofxField($transaction, 'DTPOSTED');
            $amountRaw = $this->ofxField($transaction, 'TRNAMT');
            $description = trim($this->ofxField($transaction, 'NAME') . ' ' . $this->ofxField($transaction, 'MEMO'));
            if ($description === '') {
                $description = $this->ofxField($transaction, 'FITID');
            }

            try {
                $date = $this->parseDate($dateRaw);
                [$type, $amountCents] = $this->parseSignedAmount($amountRaw);
                $records[] = $this->record($date, $type, $amountCents, $description);
            } catch (RuntimeException $exception) {
                throw new RuntimeException(sprintf('OFX transaction %d: %s', $index + 1, $exception->getMessage()), previous: $exception);
            }
        }

        return $records;
    }

    private function record(string $date, string $type, int $amountCents, string $description): array
    {
        if ($amountCents < 1) {
            throw new RuntimeException('Amount must be greater than zero.');
        }

        return [
            'date' => $date,
            'type' => $type,
            'amount_cents' => $amountCents,
            'description' => mb_substr($description, 0, 1000),
            'hash' => self::duplicateHash($date, $amountCents, $description),
        ];
    }

    private function parseDate(string $value): string
    {
        $value = trim($value);
        $formats = ['!Y-m-d', '!Ymd', '!m/d/Y', '!d/m/Y', '!Y-m-d H:i:s'];

        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->format('Y-m-d');
            }
        }

        throw new RuntimeException('Date must be YYYY-MM-DD, YYYYMMDD, or a valid slash-separated date.');
    }

    private function parseSignedAmount(string $value): array
    {
        $value = str_replace([',', '$', '£', '€', '₹', ' '], '', trim($value));
        $negative = str_starts_with($value, '(') && str_ends_with($value, ')');
        if ($negative) {
            $value = substr($value, 1, -1);
        }
        if (!preg_match('/^[+-]?\d+(?:\.\d{1,2})?$/', $value)) {
            throw new RuntimeException('Amount is not a valid decimal value.');
        }

        $sign = str_starts_with($value, '-') || $negative ? -1 : 1;
        $cents = $this->parseUnsignedCents(ltrim($value, '+-'));

        return [$sign < 0 ? 'expense' : 'income', $cents];
    }

    private function parseUnsignedCents(string $value): int
    {
        $value = str_replace([',', '$', '£', '€', '₹', ' '], '', trim($value));
        if ($value === '') {
            return 0;
        }
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $value)) {
            throw new RuntimeException('Amount is not a valid decimal value.');
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function normalizeHeader(string $header): string
    {
        return strtolower((string) preg_replace('/[^a-z]/i', '', $header));
    }

    private function firstColumn(array $columns, array $aliases): ?int
    {
        foreach ($aliases as $alias) {
            if (isset($columns[$alias])) {
                return $columns[$alias];
            }
        }

        return null;
    }

    private function detectDelimiter(string $line): string
    {
        $counts = [
            ',' => substr_count($line, ','),
            ';' => substr_count($line, ';'),
            "\t" => substr_count($line, "\t"),
        ];
        arsort($counts);

        return (string) array_key_first($counts);
    }

    private function ofxField(string $transaction, string $field): string
    {
        if (preg_match('/<' . preg_quote($field, '/') . '>\s*([^<\r\n]+)/i', $transaction, $match)) {
            return trim(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return '';
    }
}
