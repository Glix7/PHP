<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
$isRegister = $viewData['mode'] === 'register';
$title = $isRegister ? 'Create your account' : 'Welcome back';
$submitLabel = $isRegister ? 'Create account' : 'Log in';
$action = $isRegister ? '/register' : '/login';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $escape($title) ?> · Expense Tracker</title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body>
<main class="auth-container">
    <a class="brand-link" href="/">Expense tracker</a>
    <section class="panel auth-panel">
        <p class="eyebrow">PERSONAL FINANCE</p>
        <h1><?= $escape($title) ?></h1>
        <p class="muted">
            <?= $isRegister ? 'Create an account to keep your entries private.' : 'Log in to view your income and expenses.' ?>
        </p>

        <?php if ($viewData['errors'] !== []): ?>
            <div class="error-box" role="alert">
                <ul>
                    <?php foreach ($viewData['errors'] as $error): ?>
                        <li><?= $escape($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= $escape($action) ?>" class="auth-form">
            <input type="hidden" name="_csrf" value="<?= $escape($_SESSION['_csrf']) ?>">
            <?php if ($isRegister): ?>
                <label>
                    Name
                    <input name="name" maxlength="80" autocomplete="name" value="<?= $escape($viewData['values']['name'] ?? '') ?>" required>
                </label>
            <?php endif; ?>
            <label>
                Email
                <input type="email" name="email" maxlength="254" autocomplete="email" value="<?= $escape($viewData['values']['email'] ?? '') ?>" required>
            </label>
            <label>
                Password
                <input type="password" name="password" autocomplete="<?= $isRegister ? 'new-password' : 'current-password' ?>" <?= $isRegister ? 'minlength="12" maxlength="72"' : '' ?> required>
                <?php if ($isRegister): ?>
                    <span class="muted field-hint">Use at least 12 characters.</span>
                <?php endif; ?>
            </label>
            <?php if ($isRegister): ?>
                <label>
                    Confirm password
                    <input type="password" name="password_confirmation" autocomplete="new-password" minlength="12" maxlength="72" required>
                </label>
            <?php endif; ?>
            <button type="submit"><?= $escape($submitLabel) ?></button>
        </form>

        <p class="auth-switch">
            <?= $isRegister ? 'Already have an account?' : 'New here?' ?>
            <a href="<?= $isRegister ? '/login' : '/register' ?>">
                <?= $isRegister ? 'Log in' : 'Create an account' ?>
            </a>
        </p>
    </section>
    <p class="auth-footnote">Your account is stored locally in the app’s SQLite database.</p>
</main>
</body>
</html>
