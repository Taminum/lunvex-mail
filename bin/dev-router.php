<?php

declare(strict_types=1);

/**
 * Local development router for PHP's built-in server (`php -S 127.0.0.1:8080 -t public bin/dev-router.php`).
 * Not exposed in public/ webroot and not used under Nginx in production.
 */
$uriPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$publicDir = dirname(__DIR__) . '/public';
$targetFile = realpath($publicDir . $uriPath);

if ($uriPath !== '/' && $targetFile !== false && str_starts_with($targetFile, realpath($publicDir) . DIRECTORY_SEPARATOR) && is_file($targetFile)) {
    return false;
}

if ($uriPath === '/api' || str_starts_with($uriPath, '/api/')) {
    require $publicDir . '/api.php';
    return true;
}

require $publicDir . '/index.php';
return true;
