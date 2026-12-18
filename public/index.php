<?php

declare(strict_types=1);

use App\Controller\EntryController;
use App\Controller\AuthController;
use App\Database;
use App\Router;

require dirname(__DIR__) . '/vendor/autoload.php';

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
$entryController = new EntryController($pdo);
$authController = new AuthController($pdo);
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

$router->add('GET', '/', $authenticated([$entryController, 'index']));
$router->add('POST', '/entries/create', $authenticated([$entryController, 'store']));
$router->add('POST', '/entries/update', $authenticated([$entryController, 'update']));
$router->add('POST', '/entries/delete', $authenticated([$entryController, 'delete']));
$router->add('GET', '/login', [$authController, 'showLogin']);
$router->add('POST', '/login', [$authController, 'login']);
$router->add('GET', '/register', [$authController, 'showRegistration']);
$router->add('POST', '/register', [$authController, 'register']);
$router->add('POST', '/logout', [$authController, 'logout']);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $path);
