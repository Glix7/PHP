<?php

declare(strict_types=1);

use App\Database\MigrationRunner;
use App\Finance\CashFlowCalculator;
use App\Finance\ImportParser;
use App\Finance\MonthFilter;
use App\Finance\StatementImporter;
use App\Recurring\Processor;

require dirname(__DIR__) . '/vendor/autoload.php';

$assertions = 0;
$assertSame = static function (mixed $expected, mixed $actual, string $message) use (&$assertions): void {
    $assertions++;
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf('%s Expected %s; got %s.', $message, var_export($expected, true), var_export($actual, true)));
    }
};

$assertSame(2500, CashFlowCalculator::balance(10000, 7500), 'Balance uses integer cents.');
$assertSame(25.0, CashFlowCalculator::percentChange(12500, 10000), 'Positive month-over-month delta.');
$assertSame(-20.0, CashFlowCalculator::percentChange(8000, 10000), 'Negative month-over-month delta.');
$assertSame(null, CashFlowCalculator::percentChange(100, 0), 'A nonzero value after zero has no finite percentage.');
$assertSame('on-track', CashFlowCalculator::budgetStatus(7999, 10000), 'Below warning threshold.');
$assertSame('warning', CashFlowCalculator::budgetStatus(8000, 10000), '80 percent enters warning state.');
$assertSame('exceeded', CashFlowCalculator::budgetStatus(10000, 10000), '100 percent is exceeded.');
$assertSame('exceeded', CashFlowCalculator::budgetStatus(12000, 10000), 'Above 100 percent is exceeded.');

$today = new DateTimeImmutable('2024-02-29');
$assertSame(['month' => '2024-02', 'valid' => true], MonthFilter::parse('2024-02', $today), 'Valid month is retained.');
$assertSame(['month' => '2024-02', 'valid' => false], MonthFilter::parse('2024-13', $today), 'Invalid month falls back to the supplied current month.');
$assertSame('2023-12', MonthFilter::previous('2024-01'), 'Previous month handles year boundaries.');
$assertSame(29, MonthFilter::daysElapsed('2024-02', $today), 'Current month elapsed days support leap years.');

$parser = new ImportParser();
$csv = "Date,Description,Amount\n2024-02-01,Local Grocery,-12.50\n2024-02-02,Paycheck,2500.00\n";
$records = $parser->parse($csv, 'csv');
$assertSame(2, count($records), 'CSV parser reads each transaction.');
$assertSame('expense', $records[0]['type'], 'Negative CSV amount maps to an expense.');
$assertSame(1250, $records[0]['amount_cents'], 'CSV amount is stored as integer cents.');
$assertSame('income', $records[1]['type'], 'Positive CSV amount maps to income.');
$assertSame(
    ImportParser::duplicateHash('2024-02-01', 1250, ' Local   GROCERY '),
    $records[0]['hash'],
    'Duplicate hash normalizes description case and whitespace.'
);
$ofx = '<OFX><BANKMSGSRSV1><STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20240203<TRNAMT>-9.99<NAME>Electric Bill</STMTTRN></BANKMSGSRSV1></OFX>';
$ofxRecords = $parser->parse($ofx, 'ofx');
$assertSame('2024-02-03', $ofxRecords[0]['date'], 'OFX dates parse into ISO format.');
$assertSame('expense', $ofxRecords[0]['type'], 'OFX debit maps to expense.');
$assertSame(999, $ofxRecords[0]['amount_cents'], 'OFX amount parses to cents.');

$legacy = new \PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$legacy->exec('PRAGMA foreign_keys = ON');
$legacy->exec("CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
)");
$legacy->exec("INSERT INTO users (name, email, password_hash) VALUES ('Test', 'test@example.test', 'hash')");
$legacy->exec("CREATE TABLE entries (
    id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, type TEXT NOT NULL,
    category TEXT NOT NULL, amount_cents INTEGER NOT NULL, entry_date TEXT NOT NULL,
    note TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
)");
$legacy->exec("INSERT INTO entries (user_id, type, category, amount_cents, entry_date, note)
    VALUES (1, 'expense', 'Food', 1234, '2024-02-01', 'Preserve me')");
$migrator = new MigrationRunner($legacy);
$migrator->migrate();
$migrator->migrate();
$preserved = $legacy->query('SELECT id, category, amount_cents, entry_date, tx_date, note, category_id, account_id FROM entries')->fetch();
$assertSame(1, (int) $preserved['id'], 'Migration preserves existing entry ID.');
$assertSame('Food', $preserved['category'], 'Migration preserves existing category label.');
$assertSame(1234, (int) $preserved['amount_cents'], 'Migration preserves existing cents.');
$assertSame('2024-02-01', $preserved['tx_date'], 'Migration backfills transaction date.');
$assertSame('Preserve me', $preserved['note'], 'Migration preserves existing note.');
$assertSame(true, $preserved['category_id'] !== null, 'Migration maps legacy category to category table.');
$assertSame(true, $preserved['account_id'] !== null, 'Migration creates a default cash account.');
$indexes = array_column($legacy->query('PRAGMA index_list(entries)')->fetchAll(), 'name');
$assertSame(true, in_array('idx_entries_user_tx_date', $indexes, true), 'Date index exists.');
$assertSame(true, in_array('idx_entries_user_category_id', $indexes, true), 'Category index exists.');
$assertSame(true, in_array('idx_entries_user_type', $indexes, true), 'Type index exists.');
$statementImporter = new StatementImporter($legacy);
$firstImport = $statementImporter->import(1, [$records[0]]);
$secondImport = $statementImporter->import(1, [$records[0]]);
$assertSame(['created' => 1, 'duplicates' => 0], $firstImport, 'First import persists a new transaction.');
$assertSame(['created' => 0, 'duplicates' => 1], $secondImport, 'Repeat import is skipped using the canonical hash.');

$recurring = new \PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$recurring->exec('PRAGMA foreign_keys = ON');
(new MigrationRunner($recurring))->migrate();
$recurring->exec("INSERT INTO users (name, email, password_hash) VALUES ('Recurring', 'recurring@example.test', 'hash')");
$categoryInsert = $recurring->prepare('INSERT INTO categories (user_id, name) VALUES (1, :name)');
$categoryInsert->execute(['name' => 'Rent']);
$categoryId = $recurring->lastInsertId();
$accountInsert = $recurring->prepare('INSERT INTO accounts (user_id, name, payment_method) VALUES (1, :name, :method)');
$accountInsert->execute(['name' => 'Bank', 'method' => 'bank']);
$accountId = $recurring->lastInsertId();
$insertTemplate = $recurring->prepare(
    "INSERT INTO recurring_templates
        (user_id, type, category, category_id, amount_cents, note, account_id, frequency, next_run_date)
     VALUES (1, 'expense', 'Rent', :category_id, 150000, 'Monthly rent', :account_id, 'monthly', '2024-01-31')"
);
$insertTemplate->execute(['category_id' => $categoryId, 'account_id' => $accountId]);
$processor = new Processor($recurring);
$assertSame('2024-02-29', Processor::advance('2024-01-31', 'monthly'), 'Monthly recurrence clamps to leap-month end.');
$assertSame('2025-02-28', Processor::advance('2024-02-29', 'yearly'), 'Yearly recurrence clamps leap day.');
$assertSame(3, $processor->processDue(new \DateTimeImmutable('2024-03-31')), 'Processor catches up each due period.');
$assertSame(0, $processor->processDue(new \DateTimeImmutable('2024-03-31')), 'Repeated processing is idempotent.');
$assertSame(3, (int) $recurring->query('SELECT COUNT(*) FROM entries')->fetchColumn(), 'One ledger entry exists per scheduled period.');

fwrite(STDOUT, sprintf("OK: %d assertions passed.\n", $assertions));
