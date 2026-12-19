<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
$values = $viewData['formValues'];
$editingEntry = $viewData['editingEntry'];
$isEditing = is_array($editingEntry);
if ($isEditing) {
    $values = [
        'id' => (string) $editingEntry['id'],
        'type' => $editingEntry['type'],
        'category' => $editingEntry['category'],
        'amount' => number_format($editingEntry['amount_cents'] / 100, 2, '.', ''),
        'entry_date' => $editingEntry['entry_date'],
        'note' => $editingEntry['note'],
        'tags' => $editingEntry['tags'],
        'account_id' => (string) ($editingEntry['account_id'] ?? ''),
    ];
}
$filters = $viewData['filters'];
$returnParams = http_build_query(array_filter($filters, static fn (string $value): bool => $value !== ''));
$returnUrl = '/' . ($returnParams === '' ? '' : '?' . $returnParams);
$formAction = $isEditing ? '/entries/update' : '/entries/create';
$metrics = $viewData['metrics'];
$deltaLabel = static function (?float $delta) use ($escape): string {
    if ($delta === null) {
        return 'New';
    }

    return ($delta > 0 ? '+' : '') . $escape(number_format($delta, 1)) . '% vs prior month';
};
$percentUsed = static function (array $budget): int {
    if ((int) $budget['budget_cents'] < 1) {
        return 0;
    }

    return min(999, (int) round(((int) $budget['spent_cents'] / (int) $budget['budget_cents']) * 100));
};
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Household cash flow</title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body>
<main class="container">
    <header class="page-header">
        <div>
            <p class="eyebrow">PERSONAL FINANCE</p>
            <h1>Household cash flow</h1>
            <p class="muted">Track spending, plan category budgets, and see what is safe to spend.</p>
        </div>
        <div class="account-actions">
            <span class="muted">Signed in as <?= $escape($_SESSION['user_name'] ?? '') ?></span>
            <form method="post" action="/logout">
                <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
                <button type="submit" class="secondary">Log out</button>
            </form>
        </div>
    </header>

    <?php foreach ($viewData['flashMessages'] as $message): ?>
        <div class="<?= $message['type'] === 'error' ? 'error-box' : 'success-box' ?>" role="status">
            <?= $escape($message['message']) ?>
        </div>
    <?php endforeach; ?>
    <?php if ($viewData['monthInvalid']): ?>
        <div class="error-box" role="status">That month is invalid. Showing the current month instead.</div>
    <?php endif; ?>

    <section class="summary" aria-label="Cash flow for <?= $escape($filters['month']) ?>">
        <article class="summary-card">
            <span>Income</span>
            <strong class="income"><?= $escape(number_format($metrics['income_cents'] / 100, 2)) ?></strong>
            <small><?= $deltaLabel($metrics['income_delta_percent']) ?></small>
        </article>
        <article class="summary-card">
            <span>Expenses</span>
            <strong class="expense"><?= $escape(number_format($metrics['expense_cents'] / 100, 2)) ?></strong>
            <small><?= $deltaLabel($metrics['expense_delta_percent']) ?></small>
        </article>
        <article class="summary-card">
            <span>Balance</span>
            <strong><?= $escape(number_format($metrics['balance_cents'] / 100, 2)) ?></strong>
            <small><?= $deltaLabel($metrics['balance_delta_percent']) ?></small>
        </article>
        <article class="summary-card">
            <span>Average daily spend</span>
            <strong><?= $escape(number_format($metrics['burn_rate_cents'] / 100, 2)) ?></strong>
            <small>Selected month to date</small>
        </article>
        <article class="summary-card">
            <span>Safe to spend</span>
            <strong><?= $escape(number_format($metrics['safe_to_spend_cents'] / 100, 2)) ?></strong>
            <small>After reserving remaining category budgets</small>
        </article>
    </section>

    <section class="panel">
        <div class="section-heading">
            <div>
                <h2><?= $isEditing ? 'Edit entry' : 'Add an entry' ?></h2>
                <p class="muted">Amounts use your chosen currency. Keep one currency per account.</p>
            </div>
        </div>
        <form method="post" action="<?= $escape($formAction) ?>" enctype="multipart/form-data" class="entry-form">
            <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
            <input type="hidden" name="return_month" value="<?= $escape($filters['month']) ?>">
            <input type="hidden" name="return_category" value="<?= $escape($filters['category']) ?>">
            <input type="hidden" name="return_q" value="<?= $escape($filters['q']) ?>">
            <?php if ($isEditing): ?>
                <input type="hidden" name="id" value="<?= $escape($values['id']) ?>">
            <?php endif; ?>
            <label>
                Type
                <select name="type" required>
                    <option value="expense" <?= $values['type'] === 'expense' ? 'selected' : '' ?>>Expense</option>
                    <option value="income" <?= $values['type'] === 'income' ? 'selected' : '' ?>>Income</option>
                </select>
            </label>
            <label>
                Category
                <input name="category" maxlength="50" list="category-options" value="<?= $escape($values['category']) ?>" placeholder="e.g. Groceries" required>
                <datalist id="category-options">
                    <?php foreach ($viewData['categories'] as $category): ?>
                        <option value="<?= $escape($category) ?>">
                    <?php endforeach; ?>
                </datalist>
            </label>
            <label>
                Amount
                <input name="amount" type="number" min="0.01" step="0.01" value="<?= $escape($values['amount']) ?>" placeholder="0.00" required>
            </label>
            <label>
                Date
                <input name="entry_date" type="date" value="<?= $escape($values['entry_date']) ?>" required>
            </label>
            <label>
                Account / payment method
                <select name="account_id">
                    <option value="">Cash / default</option>
                    <?php foreach ($viewData['accounts'] as $account): ?>
                        <option value="<?= $escape($account['id']) ?>" <?= (string) $account['id'] === $values['account_id'] ? 'selected' : '' ?>>
                            <?= $escape($account['name']) ?> (<?= $escape(strtoupper($account['payment_method'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                Tags <span class="muted">(comma separated)</span>
                <input name="tags" maxlength="400" value="<?= $escape($values['tags']) ?>" placeholder="e.g. family, reimbursable">
            </label>
            <label class="wide">
                Note / merchant
                <input name="note" maxlength="1000" value="<?= $escape($values['note']) ?>" placeholder="What was this for?">
            </label>
            <label>
                Receipt <span class="muted">(PDF, JPG, PNG, WebP; up to 5 MB)</span>
                <input type="file" name="receipt" accept="application/pdf,image/jpeg,image/png,image/webp">
            </label>
            <div class="form-actions">
                <button type="submit"><?= $isEditing ? 'Save changes' : 'Add entry' ?></button>
                <?php if ($isEditing): ?>
                    <a class="button secondary" href="<?= $escape($returnUrl) ?>">Cancel</a>
                <?php endif; ?>
            </div>
            <?php if ($isEditing && !empty($editingEntry['receipts'])): ?>
                <div class="wide receipt-list">
                    <strong>Attached receipts</strong>
                    <?php foreach ($editingEntry['receipts'] as $receipt): ?>
                        <span>
                            <a href="/receipt?id=<?= $escape($receipt['id']) ?>"><?= $escape($receipt['original_name']) ?></a>
                            <form method="post" action="/receipt/delete" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
                                <input type="hidden" name="id" value="<?= $escape($receipt['id']) ?>">
                                <button class="link-button danger-link" type="submit">Remove</button>
                            </form>
                        </span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </form>
    </section>

    <section class="panel">
        <div class="section-heading">
            <div>
                <h2>Monthly category budgets</h2>
                <p class="muted">Warning at 80%; exceeded at 100% or above.</p>
            </div>
            <form method="post" action="/budgets/save" class="compact-form">
                <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
                <input type="hidden" name="month" value="<?= $escape($filters['month']) ?>">
                <label>
                    Category
                    <select name="category" required>
                        <option value="">Choose category</option>
                        <?php foreach ($viewData['categories'] as $category): ?>
                            <option value="<?= $escape($category) ?>"><?= $escape($category) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>
                    Monthly limit
                    <input type="number" name="amount" min="0.01" step="0.01" placeholder="0.00" required>
                </label>
                <button type="submit">Save budget</button>
            </form>
        </div>
        <?php if ($viewData['budgets'] === []): ?>
            <p class="empty-state">Add an entry category first, then set a monthly budget for it.</p>
        <?php else: ?>
            <div class="budget-list">
                <?php foreach ($viewData['budgets'] as $budget): ?>
                    <?php $used = $percentUsed($budget); ?>
                    <article class="budget-item">
                        <div class="budget-heading">
                            <strong><?= $escape($budget['name']) ?></strong>
                            <span class="budget-state state-<?= $escape($budget['status']) ?>">
                                <?= $budget['budget_cents'] ? $escape(ucfirst($budget['status'])) : 'No budget' ?>
                            </span>
                        </div>
                        <div class="budget-values">
                            <span>Spent <?= $escape(number_format($budget['spent_cents'] / 100, 2)) ?></span>
                            <span>Limit <?= $budget['budget_cents'] ? $escape(number_format($budget['budget_cents'] / 100, 2)) : 'not set' ?></span>
                            <?php if ($budget['budget_id'] !== null): ?>
                                <form method="post" action="/budgets/delete" class="inline-form">
                                    <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
                                    <input type="hidden" name="id" value="<?= $escape($budget['budget_id']) ?>">
                                    <button type="submit" class="link-button danger-link">Remove limit</button>
                                </form>
                            <?php endif; ?>
                        </div>
                        <?php if ((int) $budget['budget_cents'] > 0): ?>
                            <progress class="progress-<?= $escape($budget['status']) ?>" max="100" value="<?= $escape(min(100, $used)) ?>">
                                <?= $escape($used) ?>%
                            </progress>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>Household setup</h2>
        <div class="setup-grid">
            <form method="post" action="/accounts/create" class="compact-form">
                <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
                <label>Account name<input name="name" maxlength="80" placeholder="e.g. Main UPI" required></label>
                <label>Payment method
                    <select name="payment_method">
                        <option value="cash">Cash</option><option value="upi">UPI</option>
                        <option value="bank">Bank</option><option value="card">Card</option>
                    </select>
                </label>
                <button type="submit">Add account</button>
            </form>
            <form method="post" action="/rules/create" class="compact-form">
                <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
                <label>Description contains<input name="match_text" maxlength="160" placeholder="e.g. supermarket" required></label>
                <label>Use category<input name="category" maxlength="50" list="category-options" placeholder="e.g. Groceries" required></label>
                <button type="submit">Add auto-categorization rule</button>
            </form>
        </div>
        <?php if ($viewData['rules'] !== []): ?>
            <div class="rule-list">
                <strong>Rules</strong>
                <?php foreach ($viewData['rules'] as $rule): ?>
                    <span><?= $escape($rule['match_text']) ?> → <?= $escape($rule['category']) ?>
                        <form method="post" action="/rules/delete" class="inline-form">
                            <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
                            <input type="hidden" name="id" value="<?= $escape($rule['id']) ?>">
                            <button type="submit" class="link-button danger-link">Remove</button>
                        </form>
                    </span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>Import bank statement</h2>
        <p class="muted">CSV needs date, description and amount columns, or date, description, debit and credit. OFX bank statement files are also supported. Re-imports are deduplicated.</p>
        <form method="post" action="/import" enctype="multipart/form-data" class="import-form">
            <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
            <label>Statement file<input type="file" name="statement" accept=".csv,.ofx" required></label>
            <label>Assign account
                <select name="account_id">
                    <option value="">Cash / default</option>
                    <?php foreach ($viewData['accounts'] as $account): ?>
                        <option value="<?= $escape($account['id']) ?>"><?= $escape($account['name']) ?> (<?= $escape(strtoupper($account['payment_method'])) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit">Import statement</button>
        </form>
    </section>

    <section class="panel">
        <div class="section-heading">
            <div>
                <h2>Recurring transactions</h2>
                <p class="muted">Due items are added by the CLI processor; schedule it daily.</p>
            </div>
        </div>
        <form method="post" action="/recurring/create" class="compact-form recurring-form">
            <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
            <label>Type<select name="type"><option value="expense">Expense</option><option value="income">Income</option></select></label>
            <label>Category<input name="category" maxlength="50" list="category-options" required></label>
            <label>Amount<input name="amount" type="number" min="0.01" step="0.01" required></label>
            <label>Frequency<select name="frequency"><option value="monthly">Monthly</option><option value="weekly">Weekly</option><option value="daily">Daily</option><option value="yearly">Yearly</option></select></label>
            <label>Next run<input name="next_run_date" type="date" value="<?= $escape(date('Y-m-d')) ?>" required></label>
            <label>Payment account<select name="account_id"><option value="">Cash / default</option><?php foreach ($viewData['accounts'] as $account): ?><option value="<?= $escape($account['id']) ?>"><?= $escape($account['name']) ?></option><?php endforeach; ?></select></label>
            <label class="wide">Note<input name="note" maxlength="1000" placeholder="e.g. rent or salary"></label>
            <button type="submit">Schedule recurring</button>
        </form>
        <?php if ($viewData['recurring'] === []): ?>
            <p class="empty-state">No recurring transactions scheduled yet.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Transaction</th><th>Amount</th><th>Frequency</th><th>Next run</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($viewData['recurring'] as $item): ?>
                        <tr>
                            <td><?= $escape(ucfirst($item['type'])) ?> · <?= $escape($item['category']) ?></td>
                            <td><?= $escape(number_format($item['amount_cents'] / 100, 2)) ?></td>
                            <td><?= $escape(ucfirst($item['frequency'])) ?></td>
                            <td><?= $escape($item['next_run_date']) ?></td>
                            <td><?= $item['active'] ? 'Active' : 'Paused' ?></td>
                            <td>
                                <form method="post" action="/recurring/toggle">
                                    <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
                                    <input type="hidden" name="id" value="<?= $escape($item['id']) ?>">
                                    <button class="secondary" type="submit"><?= $item['active'] ? 'Pause' : 'Resume' ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="panel">
        <div class="section-heading">
            <div>
                <h2>Transactions</h2>
                <p class="muted"><?= $escape($viewData['totalEntries']) ?> result(s) in <?= $escape($filters['month']) ?>. Summary cards show the full selected month.</p>
            </div>
            <div class="export-links">
                <a class="button secondary" href="/export.csv?<?= $escape(http_build_query($filters)) ?>">Download CSV</a>
                <a class="button secondary" href="/export/print?<?= $escape(http_build_query($filters)) ?>" target="_blank" rel="noopener">Print summary</a>
            </div>
        </div>
        <form method="get" action="/" class="filters">
            <label>Month<input type="month" name="month" value="<?= $escape($filters['month']) ?>"></label>
            <label>Category
                <select name="category">
                    <option value="">All categories</option>
                    <?php foreach ($viewData['categories'] as $category): ?>
                        <option value="<?= $escape($category) ?>" <?= $category === $filters['category'] ? 'selected' : '' ?>><?= $escape($category) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Search<input type="search" name="q" maxlength="100" value="<?= $escape($filters['q']) ?>" placeholder="Merchant or note"></label>
            <button type="submit">Apply filters</button>
            <a class="button secondary" href="/">Clear</a>
        </form>

        <?php if ($viewData['entries'] === []): ?>
            <p class="empty-state">No transactions match these filters. Add an entry or import a statement.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Type</th><th>Category</th><th>Date</th><th>Account</th><th>Note / tags</th><th class="amount-column">Amount</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($viewData['entries'] as $entry): ?>
                        <tr>
                            <td><span class="tag <?= $entry['type'] === 'income' ? 'tag-income' : 'tag-expense' ?>"><?= $escape(ucfirst($entry['type'])) ?></span></td>
                            <td><?= $escape($entry['category']) ?></td>
                            <td><?= $escape($entry['entry_date']) ?></td>
                            <td><?= $escape($entry['account_name'] ?? 'Cash / default') ?><?php if (!empty($entry['payment_method'])): ?><small class="block-muted"><?= $escape(strtoupper($entry['payment_method'])) ?></small><?php endif; ?></td>
                            <td class="note-cell"><?= $escape($entry['note']) ?><?php if ($entry['tags'] !== []): ?><small class="block-muted"><?= $escape(implode(', ', $entry['tags'])) ?></small><?php endif; ?>
                                <?php foreach ($entry['receipts'] as $receipt): ?><a class="block-link" href="/receipt?id=<?= $escape($receipt['id']) ?>">Receipt: <?= $escape($receipt['original_name']) ?></a><?php endforeach; ?>
                            </td>
                            <td class="amount-column <?= $entry['type'] === 'income' ? 'income' : 'expense' ?>"><?= $entry['type'] === 'income' ? '+' : '-' ?><?= $escape(number_format($entry['amount_cents'] / 100, 2)) ?></td>
                            <td class="actions">
                                <a href="/?<?= $escape(http_build_query($filters + ['edit' => $entry['id']])) ?>">Edit</a>
                                <form method="post" action="/entries/delete">
                                    <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
                                    <input type="hidden" name="id" value="<?= $escape($entry['id']) ?>">
                                    <input type="hidden" name="return_month" value="<?= $escape($filters['month']) ?>">
                                    <input type="hidden" name="return_category" value="<?= $escape($filters['category']) ?>">
                                    <input type="hidden" name="return_q" value="<?= $escape($filters['q']) ?>">
                                    <button type="submit" class="link-button danger-link">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($viewData['pageCount'] > 1): ?>
                <nav class="pagination" aria-label="Transaction pages">
                    <?php if ($viewData['page'] > 1): ?><a class="button secondary" href="/?<?= $escape(http_build_query($filters + ['page' => $viewData['page'] - 1])) ?>">Previous</a><?php endif; ?>
                    <span>Page <?= $escape($viewData['page']) ?> of <?= $escape($viewData['pageCount']) ?></span>
                    <?php if ($viewData['page'] < $viewData['pageCount']): ?><a class="button secondary" href="/?<?= $escape(http_build_query($filters + ['page' => $viewData['page'] + 1])) ?>">Next</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
    <footer>Private local SQLite database · Receipt files are stored outside the public web folder.</footer>
</main>
</body>
</html>
