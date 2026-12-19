<?php

declare(strict_types=1);

use App\Controller\AuthController;
use App\Controller\AccountController;
use App\Controller\BudgetController;
use App\Controller\DashboardController;
use App\Controller\EntryController;
use App\Controller\ExportController;
use App\Controller\ImportController;
use App\Controller\ReceiptController;
use App\Controller\RecurringController;
use App\Controller\RuleController;
use App\Database;
use App\Router;

require dirname(__DIR__) . '/vendor/autoload.php';

$appConfig = require dirname(__DIR__) . '/config/app.php';
try {
    $timezone = new \DateTimeZone($appConfig['timezone']);
} catch (\Throwable $exception) {
    throw new \RuntimeException('Invalid application timezone configured.', previous: $exception);
}
date_default_timezone_set($timezone->getName());

ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
$_SESSION['_csrf'] ??= bin2hex(random_bytes(32));

$databaseConfig = require dirname(__DIR__) . '/config/database.php';
$pdo = Database::connect($databaseConfig);
$receiptDirectory = getenv('RECEIPT_STORAGE_PATH') ?: dirname(__DIR__) . '/var/receipts';
$dashboardController = new DashboardController($pdo);
$entryController = new EntryController($pdo, $receiptDirectory);
$authController = new AuthController($pdo);
$budgetController = new BudgetController($pdo);
$accountController = new AccountController($pdo);
$ruleController = new RuleController($pdo);
$recurringController = new RecurringController($pdo);
$importController = new ImportController($pdo);
$exportController = new ExportController($pdo);
$receiptController = new ReceiptController($pdo, $receiptDirectory);
$router = new Router();

$authenticated = static function (callable $action): callable {
    return static function () use ($action): void {
        $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);

        if ($userId === false || $userId < 1) {
            header('Location: /login', response_code: 302);
            return;
        }

        $action($userId);
    };
};

$router->add('GET', '/', $authenticated([$dashboardController, 'index']));
$router->add('POST', '/entries/create', $authenticated([$entryController, 'store']));
$router->add('POST', '/entries/update', $authenticated([$entryController, 'update']));
$router->add('POST', '/entries/delete', $authenticated([$entryController, 'delete']));
$router->add('POST', '/budgets/save', $authenticated([$budgetController, 'save']));
$router->add('POST', '/budgets/delete', $authenticated([$budgetController, 'delete']));
$router->add('POST', '/accounts/create', $authenticated([$accountController, 'create']));
$router->add('POST', '/rules/create', $authenticated([$ruleController, 'create']));
$router->add('POST', '/rules/delete', $authenticated([$ruleController, 'delete']));
$router->add('POST', '/recurring/create', $authenticated([$recurringController, 'create']));
$router->add('POST', '/recurring/toggle', $authenticated([$recurringController, 'toggle']));
$router->add('POST', '/import', $authenticated([$importController, 'import']));
$router->add('GET', '/export.csv', $authenticated([$exportController, 'csv']));
$router->add('GET', '/export/print', $authenticated([$exportController, 'printable']));
$router->add('GET', '/receipt', $authenticated([$receiptController, 'download']));
$router->add('POST', '/receipt/delete', $authenticated([$receiptController, 'delete']));
$router->add('GET', '/login', [$authController, 'showLogin']);
$router->add('POST', '/login', [$authController, 'login']);
$router->add('GET', '/register', [$authController, 'showRegistration']);
$router->add('POST', '/register', [$authController, 'register']);
$router->add('POST', '/logout', [$authController, 'logout']);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $path);
