<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
$formValues = $viewData['formValues'];
$editingEntry = $viewData['editingEntry'];
$isEditing = is_array($editingEntry);

if ($isEditing && $formValues['id'] === '') {
    $formValues = [
        'id' => (string) $editingEntry['id'],
        'type' => $editingEntry['type'],
        'category' => $editingEntry['category'],
        'amount' => number_format($editingEntry['amount_cents'] / 100, 2, '.', ''),
        'entry_date' => $editingEntry['entry_date'],
        'note' => $editingEntry['note'],
    ];
}

$formAction = $isEditing ? '/entries/update' : '/entries/create';
$incomeCents = (int) $viewData['totals']['income_cents'];
$expenseCents = (int) $viewData['totals']['expense_cents'];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Expense Tracker</title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body>
<main class="container">
    <header class="page-header">
        <div>
            <p class="eyebrow">PERSONAL FINANCE</p>
            <h1>Expense tracker</h1>
            <p class="muted">Keep your income and spending in one simple place.</p>
        </div>
        <div class="account-actions">
            <span class="muted">Signed in as <?= $escape($_SESSION['user_name'] ?? '') ?></span>
            <form method="post" action="/logout">
                <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
                <button type="submit" class="secondary">Log out</button>
            </form>
        </div>
    </header>

    <section class="summary" aria-label="Summary">
        <article class="summary-card">
            <span>Income</span>
            <strong class="income"><?= $escape(number_format($incomeCents / 100, 2)) ?></strong>
        </article>
        <article class="summary-card">
            <span>Expenses</span>
            <strong class="expense"><?= $escape(number_format($expenseCents / 100, 2)) ?></strong>
        </article>
        <article class="summary-card">
            <span>Balance</span>
            <strong><?= $escape(number_format(($incomeCents - $expenseCents) / 100, 2)) ?></strong>
        </article>
    </section>

    <section class="panel">
        <h2><?= $isEditing ? 'Edit entry' : 'Add an entry' ?></h2>
        <?php if ($viewData['errors'] !== []): ?>
            <div class="error-box" role="alert">
                <ul>
                    <?php foreach ($viewData['errors'] as $error): ?>
                        <li><?= $escape($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        <form method="post" action="<?= $escape($formAction) ?>" class="entry-form">
            <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
            <?php if ($isEditing): ?>
                <input type="hidden" name="id" value="<?= $escape($formValues['id']) ?>">
            <?php endif; ?>
            <label>
                Type
                <select name="type" required>
                    <option value="expense" <?= $formValues['type'] === 'expense' ? 'selected' : '' ?>>Expense</option>
                    <option value="income" <?= $formValues['type'] === 'income' ? 'selected' : '' ?>>Income</option>
                </select>
            </label>
            <label>
                Category
                <input name="category" maxlength="50" value="<?= $escape($formValues['category']) ?>" placeholder="e.g. Groceries" required>
            </label>
            <label>
                Amount
                <input name="amount" type="number" min="0.01" step="0.01" value="<?= $escape($formValues['amount']) ?>" placeholder="0.00" required>
            </label>
            <label>
                Date
                <input name="entry_date" type="date" value="<?= $escape($formValues['entry_date']) ?>" required>
            </label>
            <label class="wide">
                Note <span class="muted">(optional)</span>
                <input name="note" maxlength="1000" value="<?= $escape($formValues['note']) ?>" placeholder="Add a short note">
            </label>
            <div class="form-actions wide">
                <button type="submit"><?= $isEditing ? 'Save changes' : 'Add entry' ?></button>
                <?php if ($isEditing): ?>
                    <a class="button secondary" href="/">Cancel</a>
                <?php endif; ?>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="section-heading">
            <div>
                <h2>Entries</h2>
                <p class="muted">Filter entries by month or category.</p>
            </div>
            <form method="get" action="/" class="filters">
                <label>
                    <span class="visually-hidden">Month</span>
                    <input type="month" name="month" value="<?= $escape($viewData['filters']['month']) ?>">
                </label>
                <label>
                    <span class="visually-hidden">Category</span>
                    <select name="category">
                        <option value="">All categories</option>
                        <?php foreach ($viewData['categories'] as $category): ?>
                            <option value="<?= $escape($category) ?>" <?= $category === $viewData['filters']['category'] ? 'selected' : '' ?>>
                                <?= $escape($category) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit">Filter</button>
                <a class="button secondary" href="/">Clear</a>
            </form>
        </div>

        <?php if ($viewData['entries'] === []): ?>
            <p class="empty-state">No entries found. Add your first income or expense above.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>Type</th>
                        <th>Category</th>
                        <th>Date</th>
                        <th>Note</th>
                        <th class="amount-column">Amount</th>
                        <th><span class="visually-hidden">Actions</span></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($viewData['entries'] as $entry): ?>
                        <tr>
                            <td><span class="tag <?= $entry['type'] === 'income' ? 'tag-income' : 'tag-expense' ?>"><?= $escape(ucfirst($entry['type'])) ?></span></td>
                            <td><?= $escape($entry['category']) ?></td>
                            <td><?= $escape($entry['entry_date']) ?></td>
                            <td class="note-cell"><?= $escape($entry['note']) ?></td>
                            <td class="amount-column <?= $entry['type'] === 'income' ? 'income' : 'expense' ?>">
                                <?= $entry['type'] === 'income' ? '+' : '-' ?><?= $escape(number_format($entry['amount_cents'] / 100, 2)) ?>
                            </td>
                            <td class="actions">
                                <a href="/?edit=<?= $escape($entry['id']) ?>">Edit</a>
                                <form method="post" action="/entries/delete" onsubmit="return confirm('Delete this entry?');">
                                    <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
                                    <input type="hidden" name="id" value="<?= $escape($entry['id']) ?>">
                                    <button type="submit" class="link-button danger-link">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
    <footer>Local starter app · SQLite database stays on this computer.</footer>
</main>
</body>
</html>
