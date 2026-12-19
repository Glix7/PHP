# Personal and Household Expense Tracker

Vanilla PHP 8.2+ app for private income and expense tracking, monthly category budgets, payment accounts, statement imports, recurring transactions, receipts, and accounting exports.

## Requirements

- PHP 8.2 or newer
- Composer 2
- SQLite extensions: `pdo_sqlite`, `mbstring`, and `fileinfo`
- For MySQL: MySQL 8+ and PHP's `pdo_mysql` extension

## Start with SQLite

Run these commands in PowerShell from the project directory:

```powershell
Set-Location 'C:\Users\Harishama Chaurasia\Desktop\Php'
Copy-Item config\local.example.php config\local.php
composer install
composer migrate
php -S localhost:8000 -t public
```

Open `http://localhost:8000`. Register a new account, or sign in with an existing account. The migration is additive and does not change PHP sessions, user IDs, or transaction IDs.

The default SQLite database is `var/expense_tracker.sqlite`. Never delete or replace this file to upgrade the app. `config/local.php`, `var/`, receipt files, and `vendor/` are excluded from Git.
The app and recurring processor use the `Asia/Kolkata` timezone by default; change `timezone` in the ignored local config or set `APP_TIMEZONE` to your own IANA timezone.

For manual migration or tests:

```powershell
php bin\migrate.php
composer test
```

Both `bin\migrate.php` and `MigrationRunner` can be run repeatedly. They create missing tables/columns, backfill existing `entry_date` values into `tx_date`, create user-owned categories and a default Cash account, and preserve existing entries.

## MySQL configuration

Create an empty database with `utf8mb4`, enable PHP's `pdo_mysql` extension in the active `php.ini`, then edit the ignored `config/local.php`:

```php
<?php

return [
    'driver' => 'mysql',
    'database_path' => null,
    'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=expense_tracker;charset=utf8mb4',
    'username' => 'your-local-database-user',
    'password' => 'your-local-database-password',
];
```

Then run the same `composer migrate`, `composer test`, and PHP server commands. The migration runner creates the MySQL tables using portable MySQL DDL; `schema.sql` is the equivalent complete SQLite schema. Keep database passwords in the ignored local config or environment variables, never in committed files.

Environment variables take precedence over `config/local.php`:

```powershell
$env:DB_DRIVER = 'mysql'
$env:DB_DSN = 'mysql:host=127.0.0.1;port=3306;dbname=expense_tracker;charset=utf8mb4'
$env:DB_USER = 'your-local-database-user'
$env:DB_PASSWORD = 'your-local-database-password'
php bin\migrate.php
```

## Cash-flow features

- Month selector defaults to the current month; entries can also be filtered by category and searched by merchant/note/tag. The same filters apply to CSV and printable accounting summaries.
- Summary cards retain Income, Expenses, and Balance and add the prior-month percentage delta, average daily spend, and Safe to spend.
- Percentage change is `(this month - previous month) / abs(previous month)`. If the previous amount is zero and this month is not, the UI shows “New”.
- Average daily spend is month-to-date expenses divided by elapsed days for the current month; full-month average for past months; zero for future months.
- Safe to spend is `max(0, monthly income - monthly expenses - unspent budget allocations)`. Budget allocations are reserved across categories for the selected month.
- Category budgets show on track, warning (80% through 99%), or exceeded (100% or above).
- Accounts support Cash, UPI, Bank, and Card payment methods. Notes and up to 10 comma-separated tags are supported.
- CSV/OFX bank imports recognize signed amounts or debit/credit columns. Re-imports are deduplicated using a SHA-256 hash of transaction date, amount, and normalized description. Rules match description keywords to a category.
- Receipt uploads accept PDF, JPEG, PNG, and WebP files up to 5 MB. Files are stored in `var/receipts/`, outside `public/`; authenticated downloads check ownership. Set `RECEIPT_STORAGE_PATH` to use another private directory.
- Transaction lists are paginated 25 entries at a time.

For uploads above PHP's default limits, update `upload_max_filesize` and `post_max_size` in the active `php.ini` (for example `10M` and `12M`), then restart the PHP server.

## Recurring transaction processor

Schedule recurring bills or income from the dashboard. The processor writes due periods to the ledger and advances each template in a transaction; unique template/period keys prevent duplicate rows when run more than once.

Run once manually:

```powershell
composer recurring:process
```

For Windows Task Scheduler, create a daily task that runs `php` with argument `C:\Users\Harishama Chaurasia\Desktop\Php\bin\process-recurring.php` and sets the working directory to the project folder. Logs contain only the run timestamp and processed count in ignored `var/recurring.log`.

## Project layout

```text
bin/                    Migration and recurring CLI commands
config/                 Database configuration and ignored local example
public/                 Front controller and static CSS
src/Controller/          Authenticated routes and request handling
src/Database/            Idempotent database migration runner
src/Finance/             Money, filters, imports, tags, accounts, receipt storage
src/Recurring/           Recurring processor
tests/                   Lightweight PHP assertion suite
var/                     Private ignored SQLite DB, logs, and receipt files
views/                   Escaped HTML views
schema.sql               Full SQLite schema for a fresh database
```

This is a local learning app, not a production deployment template. Before exposing it publicly, add HTTPS, login rate limiting, backups, and a deployment-grade error handler.
