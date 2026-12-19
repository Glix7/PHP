<?php

declare(strict_types=1);

namespace App\Finance;

use DateTimeImmutable;

final class MonthFilter
{
    public static function parse(mixed $value, ?DateTimeImmutable $today = null): array
    {
        $today ??= new DateTimeImmutable('today');
        $month = is_string($value) && $value !== '' ? $value : $today->format('Y-m');

        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            return ['month' => $today->format('Y-m'), 'valid' => false];
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m', $month);
        $errors = DateTimeImmutable::getLastErrors();
        $valid = $parsed !== false
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $parsed->format('Y-m') === $month;

        return [
            'month' => $valid ? $month : $today->format('Y-m'),
            'valid' => $valid,
        ];
    }

    public static function previous(string $month): string
    {
        return DateTimeImmutable::createFromFormat('!Y-m', $month)
            ->modify('-1 month')
            ->format('Y-m');
    }

    public static function daysElapsed(string $month, ?DateTimeImmutable $today = null): int
    {
        $today ??= new DateTimeImmutable('today');
        $start = DateTimeImmutable::createFromFormat('!Y-m', $month);
        $daysInMonth = (int) $start->format('t');

        if ($month < $today->format('Y-m')) {
            return $daysInMonth;
        }

        if ($month > $today->format('Y-m')) {
            return 0;
        }

        return (int) $today->format('j');
    }
}
