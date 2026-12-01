<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Address\AddressRepository;
use LunvexMail\Auth\OwnerAuthService;
use LunvexMail\Bootstrap;
use LunvexMail\Http\ApiRouter;
use LunvexMail\Http\JsonResponse;
use LunvexMail\Mail\MessageRepository;

try {
    $config = Bootstrap::loadConfig();
    $pdo = Bootstrap::createAppPdo($config);
    $storage = Bootstrap::createStorage($config);
    $auth = new OwnerAuthService($pdo, $config);
    $router = new ApiRouter(
        $config,
        $auth,
        new AddressRepository($pdo),
        new MessageRepository($pdo),
        $storage,
    );

    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $requestUriPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/api'), PHP_URL_PATH);
    if (isset($_GET['route']) && is_string($_GET['route'])) {
        $requestUriPath = '/api/' . ltrim($_GET['route'], '/');
    }

    if ($router->streamBinaryIfMatched($method, $requestUriPath, $_GET)) {
        exit;
    }

    $body = [];
    if (in_array(strtoupper($method), ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
        $rawBody = file_get_contents('php://input');
        if (is_string($rawBody) && trim($rawBody) !== '') {
            $decoded = json_decode($rawBody, true);
            if (!is_array($decoded)) {
                JsonResponse::error('INVALID_JSON', 'Malformed JSON request body.', 400)->emit();
                exit;
            }
            $body = $decoded;
        }
    }

    $csrfHeader = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string) $_SERVER['HTTP_X_CSRF_TOKEN'] : null;
    $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

    $router->handle($method, $requestUriPath, $_GET, $body, $csrfHeader, $clientIp)->emit();
} catch (Throwable $e) {
    error_log('[lunvex-api] ' . $e->getMessage());
    JsonResponse::error('SERVER_ERROR', 'Internal server error.', 500)->emit();
}
