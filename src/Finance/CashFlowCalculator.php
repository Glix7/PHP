<?php

declare(strict_types=1);

namespace App\Finance;

final class CashFlowCalculator
{
    public static function balance(int $incomeCents, int $expenseCents): int
    {
        return $incomeCents - $expenseCents;
    }

    public static function percentChange(int $currentCents, int $previousCents): ?float
    {
        if ($previousCents === 0) {
            return $currentCents === 0 ? 0.0 : null;
        }

        return (($currentCents - $previousCents) / abs($previousCents)) * 100;
    }

    public static function budgetStatus(int $spentCents, int $budgetCents): string
    {
        if ($budgetCents < 1 || $spentCents === 0) {
            return 'on-track';
        }

        if ($spentCents >= $budgetCents) {
            return 'exceeded';
        }

        return $spentCents * 100 >= $budgetCents * 80 ? 'warning' : 'on-track';
    }

    public static function metrics(
        int $incomeCents,
        int $expenseCents,
        int $previousIncomeCents,
        int $previousExpenseCents,
        int $budgetTotalCents,
        int $daysElapsed
    ): array {
        $balanceCents = self::balance($incomeCents, $expenseCents);

        return [
            'income_cents' => $incomeCents,
            'expense_cents' => $expenseCents,
            'balance_cents' => $balanceCents,
            'income_delta_percent' => self::percentChange($incomeCents, $previousIncomeCents),
            'expense_delta_percent' => self::percentChange($expenseCents, $previousExpenseCents),
            'balance_delta_percent' => self::percentChange(
                $balanceCents,
                self::balance($previousIncomeCents, $previousExpenseCents)
            ),
            'burn_rate_cents' => $daysElapsed > 0 ? (int) round($expenseCents / $daysElapsed) : 0,
            'safe_to_spend_cents' => max(0, $balanceCents - max(0, $budgetTotalCents - $expenseCents)),
        ];
    }
}
