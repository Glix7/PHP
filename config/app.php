<?php

declare(strict_types=1);

$localConfigPath = __DIR__ . '/local.php';
$localConfig = is_file($localConfigPath) ? require $localConfigPath : [];
$timezone = getenv('APP_TIMEZONE') ?: ($localConfig['timezone'] ?? 'Asia/Kolkata');

return [
    'timezone' => $timezone,
];
