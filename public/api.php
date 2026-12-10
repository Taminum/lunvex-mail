<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Address\AddressRepository;
use LunvexMail\Address\CollectionRepository;
use LunvexMail\Admin\AuditLogService;
use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Admin\SystemCollectorService;
use LunvexMail\Auth\OwnerAuthService;
use LunvexMail\Auth\UserService;
use LunvexMail\Backup\BackupCoordinator;
use LunvexMail\Backup\BackupService;
use LunvexMail\Bootstrap;
use LunvexMail\Domain\DnsDiagnosticService;
use LunvexMail\Domain\DomainService;
use LunvexMail\Http\ApiRouter;
use LunvexMail\Http\JsonResponse;
use LunvexMail\Integration\ApiTokenService;
use LunvexMail\Integration\IntegrationApiRouter;
use LunvexMail\Mail\MessageRepository;
use LunvexMail\Mail\RetentionService;
use LunvexMail\Mail\RspamdAdapter;
use LunvexMail\Mail\SpamFilterService;
use LunvexMail\Storage\StorageMetricsService;

try {
    $config = Bootstrap::loadConfig();
    $pdo = Bootstrap::createAppPdo($config);
    $storage = Bootstrap::createStorage($config);
    $auth = new OwnerAuthService($pdo, $config);
    $audit = new AuditLogService($pdo);
    $events = new EventLogger($pdo);
    $policyService = new PolicyService($pdo, $config, $audit, $events);
    $metricsService = new StorageMetricsService($config);
    $backupService = new BackupService($pdo, $storage);
    $backupCoordinator = new BackupCoordinator($pdo, $config, $storage, $policyService, $backupService, null, $events, $audit);
    $rspamd = new RspamdAdapter($config);
    $spamFilter = new SpamFilterService($pdo, $rspamd);
    $retentionService = new RetentionService($pdo, $storage, $policyService, $events);
    $collector = new SystemCollectorService($pdo, $config, Bootstrap::projectRoot(), $rspamd);
    $dnsDiagnostics = new DnsDiagnosticService($pdo, $config);
    $domainService = new DomainService($pdo, $config, $audit, $events, $dnsDiagnostics);
    $userService = new UserService($pdo, $config, $auth, $policyService, $audit, $events);
    $addressRepo = new AddressRepository($pdo);
    $messageRepo = new MessageRepository($pdo);
    $collectionRepo = new CollectionRepository($pdo);

    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $requestUriPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/api'), PHP_URL_PATH);
    if (isset($_GET['route']) && is_string($_GET['route'])) {
        $requestUriPath = '/api/' . ltrim($_GET['route'], '/');
    }

    $normalizedPath = '/' . trim($requestUriPath, '/');
    if ($normalizedPath === '/api/v1' || str_starts_with($normalizedPath, '/api/v1/')) {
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

        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null);
        if (!is_string($authHeader) && function_exists('getallheaders')) {
            foreach (getallheaders() as $hName => $hVal) {
                if (strcasecmp((string) $hName, 'Authorization') === 0 && is_string($hVal)) {
                    $authHeader = $hVal;
                    break;
                }
            }
        }
        $idempotencyKey = isset($_SERVER['HTTP_IDEMPOTENCY_KEY']) ? (string) $_SERVER['HTTP_IDEMPOTENCY_KEY'] : null;
        $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

        $v1Router = new IntegrationApiRouter(
            $config,
            $pdo,
            $auth,
            new ApiTokenService($pdo, $auth, $audit, $events),
            $addressRepo,
            $messageRepo,
            $collectionRepo,
            $domainService,
            $userService,
            $policyService,
        );
        $v1Router->handle($method, $normalizedPath, $_GET, $body, is_string($authHeader) ? $authHeader : null, $clientIp, $idempotencyKey)->emit();
        exit;
    }

    $router = new ApiRouter(
        $config,
        $auth,
        $addressRepo,
        $messageRepo,
        $storage,
        $policyService,
        $metricsService,
        $audit,
        $events,
        $pdo,
        $backupCoordinator,
        $backupService,
        $spamFilter,
        $rspamd,
        $retentionService,
        $collector,
        $collectionRepo,
        $domainService,
        $userService,
    );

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
