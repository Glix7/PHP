<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Accounting summary · <?= $escape($viewData['filters']['month']) ?></title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body>
<main class="container print-container">
    <header class="page-header">
        <div>
            <p class="eyebrow">PERSONAL FINANCE</p>
            <h1>Accounting summary</h1>
            <p class="muted">
                Month <?= $escape($viewData['filters']['month']) ?>
                <?php if ($viewData['filters']['category'] !== ''): ?> · Category <?= $escape($viewData['filters']['category']) ?><?php endif; ?>
                <?php if ($viewData['filters']['q'] !== ''): ?> · Search <?= $escape($viewData['filters']['q']) ?><?php endif; ?>
            </p>
        </div>
        <button type="button" class="no-print" onclick="window.print()">Print</button>
    </header>
    <section class="summary">
        <article class="summary-card"><span>Income</span><strong class="income"><?= $escape(number_format($viewData['totals']['income_cents'] / 100, 2)) ?></strong></article>
        <article class="summary-card"><span>Expenses</span><strong class="expense"><?= $escape(number_format($viewData['totals']['expense_cents'] / 100, 2)) ?></strong></article>
        <article class="summary-card"><span>Net balance</span><strong><?= $escape(number_format($viewData['totals']['balance_cents'] / 100, 2)) ?></strong></article>
    </section>
    <section class="panel">
        <?php if ($viewData['entries'] === []): ?>
            <p class="empty-state">No transactions match these filters.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Date</th><th>Type</th><th>Category</th><th>Account</th><th>Description</th><th class="amount-column">Amount</th></tr></thead>
                    <tbody>
                    <?php foreach ($viewData['entries'] as $entry): ?>
                        <tr>
                            <td><?= $escape($entry['tx_date']) ?></td>
                            <td><?= $escape(ucfirst($entry['type'])) ?></td>
                            <td><?= $escape($entry['category']) ?></td>
                            <td><?= $escape($entry['account_name'] ?? 'Cash / default') ?></td>
                            <td><?= $escape($entry['note']) ?></td>
                            <td class="amount-column"><?= $escape(number_format($entry['amount_cents'] / 100, 2)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <p class="muted print-meta">Generated <?= $escape(date('Y-m-d H:i')) ?> · <?= $escape(count($viewData['entries'])) ?> transaction(s)</p>
    </section>
</main>
</body>
</html>
