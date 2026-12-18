<?php

declare(strict_types=1);

namespace App\Controller;

abstract class BaseController
{
    protected function verifyCsrfToken(): void
    {
        $submittedToken = $_POST['_csrf'] ?? '';
        $sessionToken = $_SESSION['_csrf'] ?? '';

        if (!is_string($submittedToken) || !is_string($sessionToken) || !hash_equals($sessionToken, $submittedToken)) {
            http_response_code(403);
            echo 'Invalid or missing form token. Please reload the page and try again.';
            exit;
        }
    }

    protected function render(string $template, array $viewData): void
    {
        $templatePath = dirname(__DIR__, 2) . '/views/' . $template;

        if (!is_file($templatePath)) {
            throw new \RuntimeException(sprintf('View template not found: %s', $templatePath));
        }

        require $templatePath;
    }

    protected function redirect(string $path): void
    {
        header('Location: ' . $path, response_code: 303);
        exit;
    }
}
