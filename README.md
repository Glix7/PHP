# Personal Expense Tracker

A small PHP 8.2+ app for tracking income and expenses. It uses SQLite, PDO, Composer PSR-4 autoloading, and plain responsive CSS.

## Requirements

- PHP 8.2 or newer with `pdo`, `pdo_sqlite`, and `mbstring` enabled
- Composer

## Run locally

From the project directory:

```powershell
Copy-Item config\local.example.php config\local.php
composer install
php -S localhost:8000 -t public
```

Visit `http://localhost:8000/register` to create the first account. The SQLite database and tables are created automatically on the first request. The default database location is `var/expense_tracker.sqlite`; `config/local.php` is ignored by Git and can be edited to change it.

## Features

- Register, log in, and log out
- Passwords stored using PHP's `password_hash()` and checked with `password_verify()`
- Per-user create, read, update, and delete for income and expense entries
- Month/category filters and income, expense, and balance totals
- PDO prepared statements, CSRF protection, input validation, and escaped HTML output

Entries created by the earlier unauthenticated starter are assigned to the first account created after upgrading the app. New entries belong to their signed-in user.

This is a local learning project, not a production deployment template. Before exposing it publicly, add protections such as login rate limiting, HTTPS deployment configuration, and automated tests.
