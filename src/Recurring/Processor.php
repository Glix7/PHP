<?php

declare(strict_types=1);

namespace App\Recurring;

use DateTimeImmutable;
use PDO;
use RuntimeException;

final class Processor
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function processDue(?DateTimeImmutable $throughDate = null): int
    {
        $throughDate ??= new DateTimeImmutable('today');
        $date = $throughDate->format('Y-m-d');
        $statement = $this->pdo->prepare(
            'SELECT * FROM recurring_templates WHERE active = 1 AND next_run_date <= :today ORDER BY id'
        );
        $statement->execute(['today' => $date]);
        $processed = 0;

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $templateId) {
            $caughtUp = 0;
            while (true) {
                $this->pdo->beginTransaction();
                try {
                    $lock = $this->pdo->prepare(
                        'SELECT * FROM recurring_templates
                         WHERE id = :id AND active = 1 AND next_run_date <= :today'
                        . ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '')
                    );
                    $lock->execute(['id' => $templateId, 'today' => $date]);
                    $template = $lock->fetch();
                    if ($template === false) {
                        $this->pdo->commit();
                        break;
                    }

                    if (++$caughtUp > 10000) {
                        throw new RuntimeException('Recurring schedule is over 10,000 periods behind; stopping safely.');
                    }
                    $period = (string) $template['next_run_date'];
                    $insert = $this->pdo->prepare(
                        'INSERT INTO entries
                            (user_id, type, category, category_id, amount_cents, entry_date, tx_date,
                             note, account_id, recurring_template_id, recurrence_period)
                         VALUES
                            (:user_id, :type, :category, :category_id, :amount_cents, :entry_date, :tx_date,
                             :note, :account_id, :template_id, :period)'
                    );
                    $insert->execute([
                        'user_id' => $template['user_id'],
                        'type' => $template['type'],
                        'category' => $template['category'],
                        'category_id' => $template['category_id'],
                        'amount_cents' => $template['amount_cents'],
                        'entry_date' => $period,
                        'tx_date' => $period,
                        'note' => $template['note'],
                        'account_id' => $template['account_id'],
                        'template_id' => $template['id'],
                        'period' => $period,
                    ]);
                    $nextDate = self::advance($period, $template['frequency']);
                    $update = $this->pdo->prepare(
                        'UPDATE recurring_templates SET next_run_date = :next_date
                         WHERE id = :id AND active = 1 AND next_run_date = :period'
                    );
                    $update->execute([
                        'next_date' => $nextDate,
                        'id' => $template['id'],
                        'period' => $period,
                    ]);
                    $this->pdo->commit();
                    $processed++;
                } catch (\Throwable $exception) {
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }

                    if ($this->isDuplicate($exception)) {
                        break;
                    }

                    throw $exception;
                }
            }
        }

        return $processed;
    }

    public static function advance(string $date, string $frequency): string
    {
        $current = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($current === false) {
            throw new RuntimeException('Recurring transaction has an invalid next run date.');
        }

        return match ($frequency) {
            'daily' => $current->modify('+1 day')->format('Y-m-d'),
            'weekly' => $current->modify('+1 week')->format('Y-m-d'),
            'monthly' => self::advanceMonth($current),
            'yearly' => self::advanceYear($current),
            default => throw new RuntimeException(sprintf('Unsupported recurring frequency: %s', $frequency)),
        };
    }

    private static function advanceMonth(DateTimeImmutable $current): string
    {
        $day = (int) $current->format('j');
        $nextMonth = $current->modify('first day of next month');
        $day = min($day, (int) $nextMonth->format('t'));

        return $nextMonth->setDate(
            (int) $nextMonth->format('Y'),
            (int) $nextMonth->format('n'),
            $day
        )->format('Y-m-d');
    }

    private static function advanceYear(DateTimeImmutable $current): string
    {
        $year = (int) $current->format('Y') + 1;
        $month = (int) $current->format('n');
        $day = min((int) $current->format('j'), (int) $current->setDate($year, $month, 1)->format('t'));

        return $current->setDate($year, $month, $day)->format('Y-m-d');
    }

    private function isDuplicate(\Throwable $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'unique constraint')
            || str_contains($message, 'duplicate entry');
    }
}
