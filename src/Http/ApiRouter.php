<?php

declare(strict_types=1);

namespace LunvexMail\Http;

use InvalidArgumentException;
use LunvexMail\Address\AddressRepository;
use LunvexMail\Address\AddressValidator;
use LunvexMail\Address\CollectionRepository;
use LunvexMail\Address\TtlPreset;
use LunvexMail\Admin\AuditLogService;
use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Admin\SystemCollectorService;
use LunvexMail\Auth\OwnerAuthService;
use LunvexMail\Auth\UserService;
use LunvexMail\Backup\BackupCoordinator;
use LunvexMail\Backup\BackupService;
use LunvexMail\Config\AppConfig;
use LunvexMail\Config\AppVersion;
use LunvexMail\Domain\DnsDiagnosticService;
use LunvexMail\Domain\DomainService;
use LunvexMail\Integration\ApiScopes;
use LunvexMail\Integration\ApiTokenService;
use LunvexMail\Mail\MessageRepository;
use LunvexMail\Mail\RetentionService;
use LunvexMail\Mail\RspamdAdapter;
use LunvexMail\Mail\RspamdAdapterInterface;
use LunvexMail\Mail\SpamFilterService;
use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\StorageMetricsService;
use LunvexMail\Storage\StorageQuotaService;
use PDO;
use RuntimeException;

/**
 * Single-owner authenticated HTTP API router (receive-only, no public registration or outbound mail).
 */
final class ApiRouter
{
    public function __construct(
        private readonly AppConfig $config,
        private readonly OwnerAuthService $auth,
        private readonly AddressRepository $addresses,
        private readonly MessageRepository $messages,
        private readonly FileStorage $storage,
        private readonly ?PolicyService $policyService = null,
        private readonly ?StorageMetricsService $metricsService = null,
        private readonly ?AuditLogService $auditService = null,
        private readonly ?EventLogger $eventLogger = null,
        private readonly ?PDO $pdo = null,
        private readonly ?BackupCoordinator $backupCoordinator = null,
        private readonly ?BackupService $backupService = null,
        private readonly ?SpamFilterService $spamFilter = null,
        private readonly ?RspamdAdapterInterface $rspamd = null,
        private readonly ?RetentionService $retentionService = null,
        private readonly ?SystemCollectorService $collector = null,
        private readonly ?CollectionRepository $collections = null,
        private readonly ?DomainService $domainService = null,
        private readonly ?UserService $userService = null,
    ) {
    }

    private function collectionsRepo(): CollectionRepository
    {
        return $this->collections ?? new CollectionRepository($this->addresses->getPdo());
    }

    private function domainsRepo(): DomainService
    {
        return $this->domainService ?? new DomainService(
            $this->pdo ?? $this->addresses->getPdo(),
            $this->config,
            $this->auditService,
            $this->eventLogger,
            new DnsDiagnosticService($this->pdo ?? $this->addresses->getPdo(), $this->config),
        );
    }

    private function usersRepo(): UserService
    {
        return $this->userService ?? new UserService(
            $this->pdo ?? $this->addresses->getPdo(),
            $this->config,
            $this->auth,
            $this->policyService,
            $this->auditService,
            $this->eventLogger,
        );
    }

    private function tokensRepo(): ApiTokenService
    {
        return new ApiTokenService(
            $this->pdo ?? $this->addresses->getPdo(),
            $this->auth,
            $this->auditService,
            $this->eventLogger,
        );
    }

    /**
     * Dispatches JSON API requests or returns null when route streams binary content directly.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     */
    public function handle(
        string $method,
        string $path,
        array $query,
        array $body,
        ?string $csrfHeader,
        string $clientIp,
    ): JsonResponse {
        $method = strtoupper($method);
        $path = '/' . trim($path, '/');

        if ($method === 'GET' && $path === '/api/session') {
            return $this->handleGetSession();
        }

        if ($method === 'POST' && $path === '/api/login') {
            return $this->handleLogin($body, $csrfHeader, $clientIp);
        }

        // Every endpoint below requires an authenticated owner session
        $session = $this->auth->getAuthenticatedSession();
        if ($session === null) {
            return JsonResponse::error('AUTH_REQUIRED', 'Authentication is required.', 401);
        }

        if (in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
            if (!$this->auth->verifyCsrfToken($csrfHeader)) {
                return JsonResponse::error('CSRF_INVALID', 'Invalid or missing CSRF token.', 403);
            }
        }

        $ownerId = $session['ownerId'];
        $role = (string) ($session['role'] ?? OwnerAuthService::ROLE_OWNER);

        if ($method === 'POST' && $path === '/api/logout') {
            $this->auth->logoutSession();
            return JsonResponse::ok(['ok' => true]);
        }

        if ($method === 'PATCH' && $path === '/api/settings') {
            try {
                if (array_key_exists('defaultDomain', $body) && is_string($body['defaultDomain']) && trim($body['defaultDomain']) !== '') {
                    // Only remember a domain the user can actually use
                    $this->domainsRepo()->assertCanUseDomainForCreate($ownerId, $role, (string) $body['defaultDomain']);
                }
                $settings = $this->auth->updateSettings($ownerId, $body);
                return JsonResponse::ok(['settings' => $settings]);
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                return JsonResponse::error($e->getMessage(), 'Selected domain is not active or not permitted.', 403);
            }
        }

        if ($method === 'POST' && $path === '/api/password') {
            $current = (string) ($body['currentPassword'] ?? '');
            $next = (string) ($body['newPassword'] ?? '');
            try {
                $this->auth->changePassword($ownerId, $current, $next);
                $newCsrf = $this->auth->loginSession($ownerId, $session['username'], $role);
                $this->tokensRepo()->revokeAllForOwner($ownerId, $ownerId, 'password_changed', $clientIp);
                $this->eventLogger?->log(EventLogger::CHANNEL_AUTH, EventLogger::SEVERITY_INFO, 'AUTH_PASSWORD_CHANGED', 'User updated account password.', ['ownerId' => $ownerId, 'clientIp' => $clientIp]);
                $this->auditService?->record($ownerId, 'auth.change_password', 'owner', (string) $ownerId, null, ['status' => 'updated'], $clientIp);
                return JsonResponse::ok(['ok' => true, 'csrfToken' => $newCsrf]);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'CURRENT_PASSWORD_INVALID') {
                    return JsonResponse::error('CURRENT_PASSWORD_INVALID', 'Current password is incorrect.', 422);
                }
                if ($e->getMessage() === 'PASSWORD_TOO_SHORT') {
                    return JsonResponse::error('PASSWORD_TOO_SHORT', 'Password must be at least 10 characters.', 422);
                }
                throw $e;
            }
        }

        if (str_starts_with($path, '/api/integrations')) {
            return $this->handleIntegrationsRoute($method, $path, $session, $body, $clientIp);
        }

        if ($method === 'GET' && $path === '/api/system/status') {
            $limits = $this->usersRepo()->resolveEffectiveLimits(
                $ownerId,
                $role,
                $session['quotaBytes'] ?? null,
                $session['maxActiveAddresses'] ?? null
            );
            return JsonResponse::ok([
                'status' => $this->messages->getSystemStatus(
                    $ownerId,
                    $this->storage,
                    $this->policyService,
                    $this->metricsService,
                    $limits['quotaBytes'],
                    $limits['maxActiveAddresses']
                ),
            ]);
        }

        if (str_starts_with($path, '/api/admin/')) {
            return $this->handleAdminRoute($method, $path, $session, $query, $body, $clientIp);
        }

        if ($method === 'GET' && $path === '/api/collections') {
            return JsonResponse::ok([
                'collections' => $this->collectionsRepo()->listForOwner($ownerId),
            ]);
        }

        if ($method === 'POST' && $path === '/api/collections') {
            $name = isset($body['name']) ? (string) $body['name'] : '';
            try {
                $col = $this->collectionsRepo()->create($ownerId, $name);
                return JsonResponse::ok([
                    'collection' => $col,
                    'collections' => $this->collectionsRepo()->listForOwner($ownerId),
                ], 201);
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_COLLECTION_NAME', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'COLLECTION_CONFLICT') {
                    return JsonResponse::error('COLLECTION_CONFLICT', 'A collection with this name already exists.', 409);
                }
                throw $e;
            }
        }

        if ($method === 'PATCH' && preg_match('#^/api/collections/(\d+)$#', $path, $m) === 1) {
            $collectionId = (int) $m[1];
            $name = isset($body['name']) ? (string) $body['name'] : '';
            try {
                $col = $this->collectionsRepo()->rename($ownerId, $collectionId, $name);
                return JsonResponse::ok([
                    'collection' => $col,
                    'collections' => $this->collectionsRepo()->listForOwner($ownerId),
                ]);
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_COLLECTION_NAME', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'COLLECTION_NOT_FOUND') {
                    return JsonResponse::error('NOT_FOUND', 'Collection not found.', 404);
                }
                if ($e->getMessage() === 'COLLECTION_CONFLICT') {
                    return JsonResponse::error('COLLECTION_CONFLICT', 'A collection with this name already exists.', 409);
                }
                throw $e;
            }
        }

        if ($method === 'DELETE' && preg_match('#^/api/collections/(\d+)$#', $path, $m) === 1) {
            $collectionId = (int) $m[1];
            try {
                $res = $this->collectionsRepo()->delete($ownerId, $collectionId);
                return JsonResponse::ok([
                    'deletedCollectionId' => $res['deletedCollectionId'],
                    'movedAddressesCount' => $res['movedAddressesCount'],
                    'collections' => $this->collectionsRepo()->listForOwner($ownerId),
                ]);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'COLLECTION_NOT_FOUND') {
                    return JsonResponse::error('NOT_FOUND', 'Collection not found.', 404);
                }
                throw $e;
            }
        }

        if ($method === 'GET' && $path === '/api/addresses') {
            $collections = $this->collectionsRepo()->listForOwner($ownerId);
            $domainScopes = $this->domainsRepo()->listAccountDomainScopes($ownerId, $role);
            $limits = $this->usersRepo()->resolveEffectiveLimits(
                $ownerId,
                $role,
                $session['quotaBytes'] ?? null,
                $session['maxActiveAddresses'] ?? null
            );
            $defaultDom = $domainScopes['selectable'][0]['domain'] ?? null;
            return JsonResponse::ok([
                'addresses' => $this->addresses->listForOwner($ownerId),
                'collections' => $collections,
                'domains' => $domainScopes['selectable'],
                'filterDomains' => $domainScopes['filterable'],
                'primaryDomain' => $defaultDom ?? $this->config->primaryDomain,
                'limits' => $limits,
            ]);
        }

        if ($method === 'POST' && $path === '/api/addresses') {
            $effectivePolicy = $this->policyService?->getEffectivePolicy();
            $retentionPolicy = is_array($effectivePolicy['retention'] ?? null) ? $effectivePolicy['retention'] : [];
            $defaultTtl = (string) ($retentionPolicy['defaultTtlPreset'] ?? $this->config->defaultTtlPreset->value);
            $allowRandom = array_key_exists('allowRandomAddresses', $retentionPolicy)
                ? (bool) $retentionPolicy['allowRandomAddresses']
                : $this->config->allowRandomAddressGeneration;

            $random = (bool) ($body['random'] ?? true);
            $localPart = isset($body['localPart']) ? (string) $body['localPart'] : null;
            $siteDomain = isset($body['siteDomain']) ? (string) $body['siteDomain'] : null;
            $ttlRaw = (string) ($body['ttlPreset'] ?? $defaultTtl);
            $requestedDomain = isset($body['domain']) && is_string($body['domain']) && trim($body['domain']) !== ''
                ? trim($body['domain'])
                : null;

            if ($random && !$allowRandom) {
                return JsonResponse::error('RANDOM_DISABLED', 'Random address generation is disabled.', 403);
            }

            try {
                if ($requestedDomain === null) {
                    $resolvedDefault = $this->domainsRepo()->resolveDefaultSelectableDomain($ownerId, $role);
                    if ($resolvedDefault === null) {
                        return JsonResponse::error('NO_ALLOWED_DOMAINS', 'No active mail domains are assigned to this account.', 403);
                    }
                    $requestedDomain = $resolvedDefault;
                }
                $domainInfo = $this->domainsRepo()->assertCanUseDomainForCreate($ownerId, $role, $requestedDomain);

                $preset = TtlPreset::fromInput($ttlRaw);
                $enabledTtlPresets = is_array($retentionPolicy['enabledTtlPresets'] ?? null)
                    ? $retentionPolicy['enabledTtlPresets']
                    : ['10m', '1h', '24h', '7d', 'never'];
                if (!in_array($preset->value, $enabledTtlPresets, true)) {
                    return JsonResponse::error('TTL_PRESET_DISABLED', sprintf('TTL preset "%s" is disabled by retention policy.', $preset->value), 422);
                }

                $randomLen = (int) ($retentionPolicy['randomLocalPartLength'] ?? 10);
                $extraReserved = is_array($retentionPolicy['extraReservedLocalParts'] ?? null) ? $retentionPolicy['extraReservedLocalParts'] : [];
                $limits = $this->usersRepo()->resolveEffectiveLimits(
                    $ownerId,
                    $role,
                    $session['quotaBytes'] ?? null,
                    $session['maxActiveAddresses'] ?? null
                );
                $maxActive = $limits['maxActiveAddresses'];

                $collectionSelection = 'auto';
                if (array_key_exists('collectionId', $body)) {
                    $rawCol = $body['collectionId'];
                    if ($rawCol === null || $rawCol === '' || $rawCol === 'none' || $rawCol === 'uncategorized') {
                        $collectionSelection = null;
                    } elseif ($rawCol === 'auto') {
                        $collectionSelection = 'auto';
                    } elseif (is_int($rawCol) || (is_string($rawCol) && ctype_digit($rawCol))) {
                        $collectionSelection = (int) $rawCol;
                    } else {
                        return JsonResponse::error('INVALID_ADDRESS_INPUT', 'Invalid collection identifier.', 422);
                    }
                }

                $created = $this->addresses->create(
                    $ownerId,
                    $domainInfo['domain'],
                    $random,
                    $localPart,
                    $preset,
                    $siteDomain,
                    $randomLen,
                    $extraReserved,
                    $maxActive,
                    $collectionSelection,
                    true
                );
                // Remember last used domain per account
                $this->auth->updateSettings($ownerId, ['defaultDomain' => $domainInfo['domain']]);

                return JsonResponse::ok([
                    'address' => $created,
                    'collections' => $this->collectionsRepo()->listForOwner($ownerId),
                ], 201);
            } catch (\InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_ADDRESS_INPUT', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'DOMAIN_FORBIDDEN') {
                    return JsonResponse::error('DOMAIN_FORBIDDEN', 'You do not have permission to create addresses on this domain.', 403);
                }
                if ($e->getMessage() === 'DOMAIN_NOT_ACTIVE') {
                    return JsonResponse::error('DOMAIN_NOT_ACTIVE', 'Selected domain is paused, archived, or pending activation.', 422);
                }
                if ($e->getMessage() === 'ACCOUNT_PAUSED') {
                    return JsonResponse::error('AUTH_ACCOUNT_PAUSED', 'This account is suspended.', 403);
                }
                if ($e->getMessage() === 'COLLECTION_NOT_FOUND') {
                    return JsonResponse::error('COLLECTION_NOT_FOUND', 'Selected collection not found.', 404);
                }
                if ($e->getMessage() === 'ADDRESS_CONFLICT') {
                    return JsonResponse::error('ADDRESS_CONFLICT', 'This address already exists or is reserved by tombstone history.', 409);
                }
                if ($e->getMessage() === 'MAX_ACTIVE_ADDRESSES_REACHED') {
                    return JsonResponse::error('MAX_ACTIVE_ADDRESSES_REACHED', 'Maximum active mailbox limit reached for this account.', 422);
                }
                throw $e;
            }
        }

        if ($method === 'PATCH' && preg_match('#^/api/addresses/(\d+)/ttl$#', $path, $m) === 1) {
            $addressId = (int) $m[1];
            try {
                $preset = TtlPreset::fromInput((string) ($body['ttlPreset'] ?? ''));
                $updated = $this->addresses->updateTtl($ownerId, $addressId, $preset);
                return JsonResponse::ok(['address' => $updated]);
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_TTL_PRESET', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'ADDRESS_NOT_FOUND') {
                    return JsonResponse::error('NOT_FOUND', 'Address not found.', 404);
                }
                throw $e;
            }
        }

        if ($method === 'PATCH' && preg_match('#^/api/addresses/(\d+)/collection$#', $path, $m) === 1) {
            $addressId = (int) $m[1];
            $rawCol = $body['collectionId'] ?? null;
            $collectionId = null;
            if ($rawCol !== null && $rawCol !== '' && $rawCol !== 'none' && $rawCol !== 'uncategorized') {
                if (is_int($rawCol) || (is_string($rawCol) && ctype_digit($rawCol))) {
                    $collectionId = (int) $rawCol;
                } else {
                    return JsonResponse::error('INVALID_INPUT', 'Invalid collection identifier.', 422);
                }
            }
            try {
                $updated = $this->addresses->updateCollection($ownerId, $addressId, $collectionId);
                return JsonResponse::ok([
                    'address' => $updated,
                    'collections' => $this->collectionsRepo()->listForOwner($ownerId),
                ]);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'ADDRESS_NOT_FOUND') {
                    return JsonResponse::error('NOT_FOUND', 'Address not found.', 404);
                }
                if ($e->getMessage() === 'COLLECTION_NOT_FOUND') {
                    return JsonResponse::error('COLLECTION_NOT_FOUND', 'Collection not found.', 404);
                }
                throw $e;
            }
        }

        if ($method === 'PATCH' && preg_match('#^/api/addresses/(\d+)/pause$#', $path, $m) === 1) {
            $addressId = (int) $m[1];
            $paused = (bool) ($body['paused'] ?? true);
            try {
                $updated = $this->addresses->setPaused($ownerId, $addressId, $paused);
                return JsonResponse::ok(['address' => $updated]);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'ADDRESS_NOT_FOUND') {
                    return JsonResponse::error('NOT_FOUND', 'Address not found.', 404);
                }
                throw $e;
            }
        }

        if ($method === 'DELETE' && preg_match('#^/api/addresses/(\d+)$#', $path, $m) === 1) {
            $addressId = (int) $m[1];
            try {
                $res = $this->addresses->deleteAddress($ownerId, $addressId);
                foreach ($res['storageKeysToDelete'] as $key) {
                    $this->storage->deleteByKey($key);
                }
                return JsonResponse::ok([
                    'deletedUnpinnedMessages' => $res['deletedUnpinnedMessages'],
                    'preservedPinnedMessages' => $res['preservedPinnedMessages'],
                ]);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'ADDRESS_NOT_FOUND') {
                    return JsonResponse::error('NOT_FOUND', 'Address not found.', 404);
                }
                throw $e;
            }
        }

        if ($method === 'GET' && $path === '/api/messages') {
            $addressId = isset($query['address_id']) && ctype_digit((string) $query['address_id'])
                ? (int) $query['address_id']
                : null;
            $rawColParam = isset($query['collection_id']) ? trim((string) $query['collection_id']) : '';
            $collectionId = null;
            $uncategorizedOnly = false;
            if ($rawColParam === 'uncategorized') {
                $uncategorizedOnly = true;
            } elseif ($rawColParam !== '' && ctype_digit($rawColParam)) {
                $collectionId = (int) $rawColParam;
            }
            $sortDir = strtolower((string) ($query['sort'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
            $filters = [
                'addressId' => $addressId,
                'collectionId' => $collectionId,
                'uncategorizedOnly' => $uncategorizedOnly,
                'sort' => $sortDir,
                'domain' => isset($query['domain']) && (string) $query['domain'] !== '' && (string) $query['domain'] !== 'all' ? (string) $query['domain'] : null,
                'category' => isset($query['category']) ? (string) $query['category'] : null,
                'codesOnly' => (($query['codes'] ?? '') === '1' || ($query['codes'] ?? '') === 'true'),
                'unreadOnly' => (($query['unread'] ?? '') === '1' || ($query['unread'] ?? '') === 'true'),
                'pinnedOnly' => (($query['pinned'] ?? '') === '1' || ($query['pinned'] ?? '') === 'true'),
                'attachmentsOnly' => (($query['attachments'] ?? '') === '1' || ($query['attachments'] ?? '') === 'true'),
                'spamOnly' => (($query['spam'] ?? '') === '1' || ($query['spam'] ?? '') === 'true'),
                'search' => isset($query['q']) ? (string) $query['q'] : null,
                'page' => isset($query['page']) && ctype_digit((string) $query['page']) ? (int) $query['page'] : 1,
                'perPage' => isset($query['per_page']) && ctype_digit((string) $query['per_page']) ? (int) $query['per_page'] : 30,
            ];

            return JsonResponse::ok($this->messages->listMessages($ownerId, $filters));
        }

        if ($method === 'GET' && preg_match('#^/api/messages/(\d+)$#', $path, $m) === 1) {
            $msg = $this->messages->getMessage($ownerId, (int) $m[1]);
            if ($msg === null) {
                return JsonResponse::error('NOT_FOUND', 'Message not found.', 404);
            }
            return JsonResponse::ok(['message' => $msg]);
        }

        if ($method === 'POST' && preg_match('#^/api/messages/(\d+)/read$#', $path, $m) === 1) {
            $isRead = array_key_exists('isRead', $body) ? (bool) $body['isRead'] : true;
            $ok = $this->messages->setRead($ownerId, (int) $m[1], $isRead);
            if (!$ok) {
                return JsonResponse::error('NOT_FOUND', 'Message not found.', 404);
            }
            return JsonResponse::ok(['ok' => true, 'isRead' => $isRead]);
        }

        if ($method === 'POST' && preg_match('#^/api/messages/(\d+)/pin$#', $path, $m) === 1) {
            $isPinned = array_key_exists('isPinned', $body) ? (bool) $body['isPinned'] : true;
            $res = $this->messages->setPinned($ownerId, (int) $m[1], $isPinned);
            if ($res === null) {
                return JsonResponse::error('NOT_FOUND', 'Message not found.', 404);
            }
            return JsonResponse::ok($res);
        }

        if ($method === 'POST' && preg_match('#^/api/messages/(\d+)/spam$#', $path, $m) === 1) {
            $isSpam = array_key_exists('isSpam', $body) ? (bool) $body['isSpam'] : true;
            $updated = $this->messages->setSpam($ownerId, (int) $m[1], $isSpam);
            if ($updated === null) {
                return JsonResponse::error('NOT_FOUND', 'Message not found.', 404);
            }
            $this->eventLogger?->log(
                EventLogger::CHANNEL_SPAM,
                EventLogger::SEVERITY_INFO,
                $isSpam ? 'MESSAGE_MARKED_SPAM' : 'MESSAGE_RESCUED_NOT_SPAM',
                sprintf('Owner marked message #%d as %s.', (int) $m[1], $isSpam ? 'Spam' : 'Not spam'),
                ['messageId' => (int) $m[1], 'isSpam' => $isSpam]
            );
            return JsonResponse::ok(['message' => $updated]);
        }

        if ($method === 'DELETE' && preg_match('#^/api/messages/(\d+)$#', $path, $m) === 1) {
            $keys = $this->messages->deleteMessage($ownerId, (int) $m[1]);
            if ($keys === null) {
                return JsonResponse::error('NOT_FOUND', 'Message not found.', 404);
            }
            foreach ($keys as $k) {
                $this->storage->deleteByKey($k);
            }
            return JsonResponse::ok(['ok' => true]);
        }

        return JsonResponse::error('ROUTE_NOT_FOUND', 'Endpoint not found.', 404);
    }

    /**
     * Streams a binary attachment or raw EML file after strict owner authorization.
     *
     * @param array<string, mixed> $query
     */
    public function streamBinaryIfMatched(string $method, string $path, array $query): bool
    {
        if (strtoupper($method) !== 'GET') {
            return false;
        }

        $path = '/' . trim($path, '/');
        $isAttachment = preg_match('#^/api/attachments/(\d+)$#', $path, $attMatch) === 1;
        $isEml = !$isAttachment && preg_match('#^/api/messages/(\d+)/eml$#', $path, $emlMatch) === 1;
        $isBackupDownload = !$isAttachment && !$isEml && preg_match('#^/api/admin/backups/(\d+)/download$#', $path, $bkMatch) === 1;

        if (!$isAttachment && !$isEml && !$isBackupDownload) {
            return false;
        }

        $session = $this->auth->getAuthenticatedSession();
        if ($session === null) {
            JsonResponse::error('AUTH_REQUIRED', 'Authentication is required.', 401)->emit();
            return true;
        }

        $ownerId = $session['ownerId'];
        $role = (string) ($session['role'] ?? OwnerAuthService::ROLE_OWNER);

        if ($isBackupDownload) {
            if ($role !== OwnerAuthService::ROLE_OWNER) {
                $this->eventLogger?->log(EventLogger::CHANNEL_AUTH, EventLogger::SEVERITY_WARNING, 'ADMIN_ACCESS_DENIED', 'Non-owner attempted to download system backup.', ['ownerId' => $ownerId]);
                JsonResponse::error('ADMIN_REQUIRED', 'Owner administrator privileges are required.', 403)->emit();
                return true;
            }
            if ($this->backupCoordinator === null) {
                JsonResponse::error('ADMIN_UNAVAILABLE', 'Backup service is unavailable.', 503)->emit();
                return true;
            }
            $run = $this->backupCoordinator->findRunById((int) $bkMatch[1]);
            $localPath = $run !== null && $run['local_rel_path'] !== null
                ? $this->backupCoordinator->resolveSafeLocalArchive((string) $run['local_rel_path'])
                : null;
            if ($localPath === null || !is_file($localPath) || !is_readable($localPath)) {
                JsonResponse::error('NOT_FOUND', 'Backup archive file not found on disk.', 404)->emit();
                return true;
            }
            $safeName = preg_replace('/[^a-zA-Z0-9._-]+/', '-', basename($localPath)) ?: 'lunvex-backup.tar.gz';
            $size = filesize($localPath);
            http_response_code(200);
            header('Content-Type: application/gzip');
            if ($size !== false) {
                header('Content-Length: ' . $size);
            }
            header(sprintf('Content-Disposition: attachment; filename="%s"', $safeName));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store, no-cache, must-revalidate, private');
            header('Referrer-Policy: no-referrer');
            readfile($localPath);
            return true;
        }

        if ($isAttachment) {
            $att = $this->messages->getOwnedAttachment($ownerId, (int) $attMatch[1]);
            if ($att === null) {
                JsonResponse::error('NOT_FOUND', 'Attachment not found.', 404)->emit();
                return true;
            }

            $bytes = $this->storage->readByKey((string) $att['storage_key']);
            $inlineRequested = (($query['inline'] ?? '') === '1');
            $allowInline = $inlineRequested && (int) $att['is_safe_inline_image'] === 1;

            $filename = str_replace(['"', "\r", "\n"], '', (string) $att['original_filename']);
            $contentType = $allowInline ? (string) $att['mime_type'] : 'application/octet-stream';
            $disposition = $allowInline ? 'inline' : 'attachment';

            http_response_code(200);
            header('Content-Type: ' . $contentType);
            header('Content-Length: ' . strlen($bytes));
            header(sprintf('Content-Disposition: %s; filename="%s"', $disposition, $filename));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store, no-cache, must-revalidate, private');
            header('Content-Security-Policy: sandbox; default-src \'none\'');
            header('Referrer-Policy: no-referrer');
            echo $bytes;
            return true;
        }

        $emlMeta = $this->messages->getOwnedRawEmlMeta($ownerId, (int) $emlMatch[1]);
        if ($emlMeta === null) {
            JsonResponse::error('NOT_FOUND', 'Original EML message not found.', 404)->emit();
            return true;
        }

        $bytes = $this->storage->readByKey($emlMeta['raw_eml_key']);
        $safeSubject = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $emlMeta['subject']) ?: 'message';
        $safeName = sprintf('lunvex-%d-%s.eml', $emlMeta['id'], trim(substr($safeSubject, 0, 48), '-'));

        http_response_code(200);
        header('Content-Type: message/rfc822; charset=utf-8');
        header('Content-Length: ' . strlen($bytes));
        header(sprintf('Content-Disposition: attachment; filename="%s"', $safeName));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate, private');
        header('Referrer-Policy: no-referrer');
        echo $bytes;
        return true;
    }

    private function handleGetSession(): JsonResponse
    {
        $session = $this->auth->getAuthenticatedSession();
        if (!isset($_SESSION['login_csrf'])) {
            $_SESSION['login_csrf'] = bin2hex(random_bytes(32));
        }

        if ($session === null) {
            return JsonResponse::ok([
                'authenticated' => false,
                'loginCsrf' => (string) $_SESSION['login_csrf'],
                'primaryDomain' => $this->config->primaryDomain,
                'defaultTheme' => OwnerAuthService::DEFAULT_THEME,
                'defaultLocale' => OwnerAuthService::DEFAULT_LOCALE,
            ]);
        }

        $effRet = $this->policyService?->getEffectivePolicy()['retention'] ?? [];
        $role = (string) ($session['role'] ?? OwnerAuthService::ROLE_OWNER);
        $settings = $this->auth->getSettings($session['ownerId']);
        $domainScopes = $this->domainsRepo()->listAccountDomainScopes($session['ownerId'], $role);
        $limits = $this->usersRepo()->resolveEffectiveLimits(
            $session['ownerId'],
            $role,
            $session['quotaBytes'] ?? null,
            $session['maxActiveAddresses'] ?? null
        );
        $selectableDomains = $domainScopes['selectable'];
        $remembered = $settings['defaultDomain'] ?? null;
        $validDomNames = array_column($selectableDomains, 'domain');
        if (!is_string($remembered) || !in_array($remembered, $validDomNames, true)) {
            $remembered = $selectableDomains[0]['domain'] ?? null;
        }
        return JsonResponse::ok([
            'authenticated' => true,
            'ownerId' => $session['ownerId'],
            'username' => $session['username'],
            'role' => $role,
            'csrfToken' => $session['csrfToken'],
            'primaryDomain' => $remembered ?? $this->config->primaryDomain,
            'defaultDomain' => $remembered,
            'domains' => $selectableDomains,
            'filterDomains' => $domainScopes['filterable'],
            'limits' => $limits,
            'allowRandomAddressGeneration' => (bool) ($effRet['allowRandomAddresses'] ?? $this->config->allowRandomAddressGeneration),
            'defaultTtlPreset' => (string) ($effRet['defaultTtlPreset'] ?? $this->config->defaultTtlPreset->value),
            'enabledTtlPresets' => $effRet['enabledTtlPresets'] ?? ['10m', '1h', '24h', '7d', 'never'],
            'appVersion' => AppVersion::VERSION,
            'settings' => $settings,
            'collections' => $this->collectionsRepo()->listForOwner($session['ownerId']),
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function handleLogin(array $body, ?string $csrfHeader, string $clientIp): JsonResponse
    {
        $this->auth->startHttpSession();
        $expectedLoginCsrf = (string) ($_SESSION['login_csrf'] ?? '');
        if ($expectedLoginCsrf === '' || $csrfHeader === null || !hash_equals($expectedLoginCsrf, $csrfHeader)) {
            return JsonResponse::error('CSRF_INVALID', 'Invalid login security token. Reload and try again.', 403);
        }

        $username = (string) ($body['username'] ?? '');
        $password = (string) ($body['password'] ?? '');
        if ($username === '' || $password === '') {
            return JsonResponse::error('AUTH_INVALID_CREDENTIALS', 'Username and password are required.', 422);
        }

        $res = $this->auth->authenticate($username, $password, $clientIp);
        if (!$res['ok']) {
            if ($res['errorCode'] === 'AUTH_RATE_LIMITED') {
                $this->eventLogger?->log(EventLogger::CHANNEL_AUTH, EventLogger::SEVERITY_WARNING, 'AUTH_RATE_LIMITED', 'Login rate limit triggered.', ['clientIp' => $clientIp, 'retryAfterSeconds' => $res['retryAfterSeconds']]);
                return JsonResponse::error(
                    'AUTH_RATE_LIMITED',
                    'Too many failed login attempts. Please wait before trying again.',
                    429,
                    ['retryAfterSeconds' => $res['retryAfterSeconds']]
                );
            }
            if ($res['errorCode'] === 'AUTH_ACCOUNT_PAUSED') {
                $this->eventLogger?->log(EventLogger::CHANNEL_AUTH, EventLogger::SEVERITY_WARNING, 'AUTH_PAUSED_LOGIN_BLOCKED', 'Suspended user login rejected.', ['clientIp' => $clientIp, 'ownerId' => $res['ownerId']]);
                return JsonResponse::error('AUTH_ACCOUNT_PAUSED', 'This account has been suspended by the administrator.', 403);
            }
            $this->eventLogger?->log(EventLogger::CHANNEL_AUTH, EventLogger::SEVERITY_WARNING, 'AUTH_LOGIN_FAILED', 'Invalid login attempt.', ['clientIp' => $clientIp]);
            return JsonResponse::error('AUTH_INVALID_CREDENTIALS', 'Invalid username or password.', 401);
        }

        $loginOwnerId = (int) $res['ownerId'];
        $loginRole = (string) ($res['role'] ?? OwnerAuthService::ROLE_OWNER);
        $csrfToken = $this->auth->loginSession($loginOwnerId, (string) $res['username'], $loginRole);
        unset($_SESSION['login_csrf']);
        $this->eventLogger?->log(EventLogger::CHANNEL_AUTH, EventLogger::SEVERITY_INFO, 'AUTH_LOGIN_SUCCESS', 'User signed in cleanly.', ['ownerId' => $loginOwnerId, 'role' => $loginRole, 'clientIp' => $clientIp]);

        $effRet = $this->policyService?->getEffectivePolicy()['retention'] ?? [];
        $settings = $this->auth->getSettings($loginOwnerId);
        $domainScopes = $this->domainsRepo()->listAccountDomainScopes($loginOwnerId, $loginRole);
        $limits = $this->usersRepo()->resolveEffectiveLimits($loginOwnerId, $loginRole, null, null);
        // Re-fetch accurate owner limits cleanly
        $sess = $this->auth->getAuthenticatedSession();
        if ($sess !== null) {
            $limits = $this->usersRepo()->resolveEffectiveLimits($loginOwnerId, $loginRole, $sess['quotaBytes'], $sess['maxActiveAddresses']);
        }
        $selectableDomains = $domainScopes['selectable'];
        $remembered = $settings['defaultDomain'] ?? null;
        $validDomNames = array_column($selectableDomains, 'domain');
        if (!is_string($remembered) || !in_array($remembered, $validDomNames, true)) {
            $remembered = $selectableDomains[0]['domain'] ?? null;
        }
        return JsonResponse::ok([
            'authenticated' => true,
            'ownerId' => $loginOwnerId,
            'username' => $res['username'],
            'role' => $loginRole,
            'csrfToken' => $csrfToken,
            'primaryDomain' => $remembered ?? $this->config->primaryDomain,
            'defaultDomain' => $remembered,
            'domains' => $selectableDomains,
            'filterDomains' => $domainScopes['filterable'],
            'limits' => $limits,
            'allowRandomAddressGeneration' => (bool) ($effRet['allowRandomAddresses'] ?? $this->config->allowRandomAddressGeneration),
            'defaultTtlPreset' => (string) ($effRet['defaultTtlPreset'] ?? $this->config->defaultTtlPreset->value),
            'enabledTtlPresets' => $effRet['enabledTtlPresets'] ?? ['10m', '1h', '24h', '7d', 'never'],
            'appVersion' => AppVersion::VERSION,
            'settings' => $settings,
            'collections' => $this->collectionsRepo()->listForOwner($loginOwnerId),
        ]);
    }

    /**
     * @param array{ownerId: int, username: string, role: string, quotaBytes: int|null, maxActiveAddresses: int|null, csrfToken: string} $session
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     */
    private function handleAdminRoute(
        string $method,
        string $path,
        array $session,
        array $query,
        array $body,
        string $clientIp,
    ): JsonResponse {
        $ownerId = (int) $session['ownerId'];
        if (($session['role'] ?? OwnerAuthService::ROLE_OWNER) !== OwnerAuthService::ROLE_OWNER) {
            $this->eventLogger?->log(
                EventLogger::CHANNEL_AUTH,
                EventLogger::SEVERITY_WARNING,
                'ADMIN_ACCESS_DENIED',
                'Non-owner account attempted to access admin API route.',
                ['ownerId' => $ownerId, 'path' => $path, 'clientIp' => $clientIp]
            );
            return JsonResponse::error('ADMIN_REQUIRED', 'Owner administrator privileges are required.', 403);
        }

        if ($this->pdo === null || $this->policyService === null || $this->metricsService === null) {
            return JsonResponse::error('ADMIN_UNAVAILABLE', 'Administration services are not initialized.', 503);
        }

        if ($method === 'POST' && $path === '/api/admin/reauth') {
            $pw = (string) ($body['password'] ?? '');
            if (!$this->auth->verifyPasswordForOwner($ownerId, $pw)) {
                $this->eventLogger?->log(EventLogger::CHANNEL_AUTH, EventLogger::SEVERITY_WARNING, 'ADMIN_REAUTH_FAILED', 'Owner reauthentication failed.', ['clientIp' => $clientIp]);
                return JsonResponse::error('REAUTH_FAILED', 'Password confirmation is incorrect.', 403);
            }
            $_SESSION['admin_reauth_at'] = time();
            return JsonResponse::ok(['ok' => true, 'reauthExpiresInSeconds' => 300]);
        }

        if (str_starts_with($path, '/api/admin/domains')) {
            return $this->handleAdminDomainRoute($method, $path, $ownerId, $body, $clientIp);
        }

        if (str_starts_with($path, '/api/admin/users')) {
            return $this->handleAdminUserRoute($method, $path, $ownerId, $body, $clientIp);
        }

        if ($method === 'GET' && $path === '/api/admin/overview') {
            $policy = $this->policyService->getEffectivePolicy();
            $stPol = $policy['storage'];
            $storageMetrics = $this->metricsService->measure(
                $this->pdo,
                $this->storage,
                (int) $stPol['quotaBytes'],
                (int) $stPol['warningThresholdPercent'],
                (int) $stPol['criticalThresholdPercent'],
                (int) $stPol['diskReserveBytes'],
                false
            );

            $addrRow = $this->pdo->query(
                'SELECT
                    COUNT(*) AS total_addresses,
                    SUM(CASE WHEN status = \'active\' AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()) THEN 1 ELSE 0 END) AS active_addresses,
                    SUM(CASE WHEN status = \'active\' AND expires_at IS NULL THEN 1 ELSE 0 END) AS permanent_addresses,
                    SUM(CASE WHEN status = \'paused\' THEN 1 ELSE 0 END) AS paused_addresses,
                    SUM(CASE WHEN status = \'active\' AND expires_at IS NOT NULL AND expires_at <= UTC_TIMESTAMP() THEN 1 ELSE 0 END) AS expired_addresses
                 FROM mail_addresses WHERE status <> \'deleted\''
            );
            $a = ($addrRow !== false ? $addrRow->fetch() : null) ?: [];

            $msgRow = $this->pdo->query(
                'SELECT
                    COUNT(*) AS total_messages,
                    SUM(CASE WHEN is_read = 0 AND is_spam = 0 THEN 1 ELSE 0 END) AS unread_messages,
                    SUM(CASE WHEN is_pinned = 1 THEN 1 ELSE 0 END) AS pinned_messages,
                    SUM(CASE WHEN is_spam = 1 THEN 1 ELSE 0 END) AS spam_messages,
                    MAX(received_at) AS last_received_at
                 FROM messages'
            );
            $m = ($msgRow !== false ? $msgRow->fetch() : null) ?: [];

            $userRow = $this->pdo->query(
                'SELECT
                    COUNT(*) AS total_users,
                    SUM(CASE WHEN status = \'active\' THEN 1 ELSE 0 END) AS active_users,
                    SUM(CASE WHEN status = \'paused\' THEN 1 ELSE 0 END) AS paused_users,
                    SUM(CASE WHEN role = \'owner\' THEN 1 ELSE 0 END) AS owner_accounts,
                    SUM(CASE WHEN role = \'user\' THEN 1 ELSE 0 END) AS user_accounts
                 FROM owners'
            );
            $u = ($userRow !== false ? $userRow->fetch() : null) ?: [];

            $domRow = $this->pdo->query(
                'SELECT
                    COUNT(*) AS total_domains,
                    SUM(CASE WHEN status = \'active\' THEN 1 ELSE 0 END) AS active_domains,
                    SUM(CASE WHEN status = \'pending_dns\' THEN 1 ELSE 0 END) AS pending_domains,
                    SUM(CASE WHEN status = \'paused\' THEN 1 ELSE 0 END) AS paused_domains,
                    SUM(CASE WHEN status = \'archived\' THEN 1 ELSE 0 END) AS archived_domains
                 FROM mail_domains'
            );
            $d = ($domRow !== false ? $domRow->fetch() : null) ?: [];

            $lastBackup = null;
            if ($this->backupCoordinator !== null) {
                $summary = $this->backupCoordinator->getUiSummary(1);
                $lastBackup = $summary['runs'][0] ?? null;
            }
            $lastCleanup = $this->readSnapshot('last_cleanup');
            $collector = $this->getCollectorService();
            $sysSummary = $collector->getSystemSummary();
            $health = $collector->buildHealthAssessment($sysSummary, $policy, $storageMetrics, $lastBackup);

            return JsonResponse::ok([
                'version' => AppVersion::VERSION,
                'counts' => [
                    'totalAddresses' => (int) ($a['total_addresses'] ?? 0),
                    'activeAddresses' => (int) ($a['active_addresses'] ?? 0),
                    'permanentAddresses' => (int) ($a['permanent_addresses'] ?? 0),
                    'pausedAddresses' => (int) ($a['paused_addresses'] ?? 0),
                    'expiredAddresses' => (int) ($a['expired_addresses'] ?? 0),
                    'totalMessages' => (int) ($m['total_messages'] ?? 0),
                    'unreadMessages' => (int) ($m['unread_messages'] ?? 0),
                    'pinnedMessages' => (int) ($m['pinned_messages'] ?? 0),
                    'spamMessages' => (int) ($m['spam_messages'] ?? 0),
                    'totalUsers' => (int) ($u['total_users'] ?? 0),
                    'activeUsers' => (int) ($u['active_users'] ?? 0),
                    'pausedUsers' => (int) ($u['paused_users'] ?? 0),
                    'ownerAccounts' => (int) ($u['owner_accounts'] ?? 0),
                    'userAccounts' => (int) ($u['user_accounts'] ?? 0),
                    'totalDomains' => (int) ($d['total_domains'] ?? 0),
                    'activeDomains' => (int) ($d['active_domains'] ?? 0),
                    'pendingDnsDomains' => (int) ($d['pending_domains'] ?? 0),
                    'pausedDomains' => (int) ($d['paused_domains'] ?? 0),
                    'archivedDomains' => (int) ($d['archived_domains'] ?? 0),
                ],
                'storage' => $storageMetrics,
                'policy' => $policy,
                'healthStatus' => $health['healthStatus'],
                'healthDetail' => $health['healthDetail'],
                'warnings' => $health['warnings'],
                'warningItems' => $health['warningItems'],
                'system' => [
                    'phpVersion' => PHP_VERSION,
                    'runtimeMode' => $sysSummary['runtimeMode'] ?? 'native',
                    'phpFpmUnit' => $sysSummary['phpFpmUnit'],
                    'systemdAvailable' => $sysSummary['systemdAvailable'],
                    'postfixUnit' => $sysSummary['postfixUnit'],
                    'postfixSubState' => $sysSummary['postfixSubState'],
                    'smtpPort25Listening' => $sysSummary['smtpPort25Listening'],
                    'dbVersion' => $sysSummary['dbVersion'],
                    'collectorAvailable' => $sysSummary['collectorAvailable'],
                    'collectorStale' => $sysSummary['collectorStale'],
                    'telemetryStatus' => $sysSummary['telemetryStatus'],
                    'collectedAtUtc' => $sysSummary['collectedAtUtc'],
                    'postfixQueue' => $sysSummary['postfixQueue'],
                    'services' => $sysSummary['services'],
                    'tls' => $sysSummary['tls'] ?? null,
                    'lastReceivedAtUtc' => $m['last_received_at'] !== null ? str_replace(' ', 'T', explode('.', (string) $m['last_received_at'])[0]) . 'Z' : null,
                    'lastBackup' => $lastBackup,
                    'lastCleanup' => $lastCleanup,
                ],
            ]);
        }

        if ($method === 'GET' && $path === '/api/admin/policy') {
            $policy = $this->policyService->getEffectivePolicy();
            $stPol = $policy['storage'];
            $storageMetrics = $this->metricsService->measure(
                $this->pdo,
                $this->storage,
                (int) $stPol['quotaBytes'],
                (int) $stPol['warningThresholdPercent'],
                (int) $stPol['criticalThresholdPercent'],
                (int) $stPol['diskReserveBytes'],
                false
            );
            return JsonResponse::ok([
                'policy' => $policy,
                'storage' => $storageMetrics,
            ]);
        }

        if ($method === 'POST' && $path === '/api/admin/storage/recalculate') {
            $diskUsed = $this->storage->getUsedBytes();
            $quotaSvc = new StorageQuotaService($this->pdo, $this->config->storagePath);
            $reconcileReport = $quotaSvc->reconcileQuotaState($diskUsed, false);

            $policy = $this->policyService->getEffectivePolicy();
            $stPol = $policy['storage'];
            $storageMetrics = $this->metricsService->measure(
                $this->pdo,
                $this->storage,
                (int) $stPol['quotaBytes'],
                (int) $stPol['warningThresholdPercent'],
                (int) $stPol['criticalThresholdPercent'],
                (int) $stPol['diskReserveBytes'],
                true
            );
            $this->auditService?->record($ownerId, 'storage.recalculate', 'storage', 'disk_scan', null, [
                'usedBytes' => $storageMetrics['usedBytes'],
                'diskUsedBytes' => $storageMetrics['diskUsedBytes'],
                'localBackupsBytes' => $storageMetrics['localBackupsBytes'],
                'clearedReservations' => $reconcileReport['clearedReservations'],
            ], $clientIp);
            return JsonResponse::ok([
                'storage' => $storageMetrics,
                'policy' => $policy,
                'reconciled' => $reconcileReport,
            ]);
        }

        if ($method === 'PATCH' && preg_match('#^/api/admin/policy/(storage|mail|backups|spam|retention)$#', $path, $m) === 1) {
            $section = $m[1];
            try {
                $updatedPolicy = $this->policyService->updateSection(
                    $ownerId,
                    $section,
                    $body,
                    $clientIp,
                    $this->metricsService,
                    $this->storage
                );
                $stPol = $updatedPolicy['storage'];
                $storageMetrics = $this->metricsService->measure(
                    $this->pdo,
                    $this->storage,
                    (int) $stPol['quotaBytes'],
                    (int) $stPol['warningThresholdPercent'],
                    (int) $stPol['criticalThresholdPercent'],
                    (int) $stPol['diskReserveBytes'],
                    false
                );
                return JsonResponse::ok([
                    'policy' => $updatedPolicy,
                    'storage' => $storageMetrics,
                ]);
            } catch (\InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                if (in_array($e->getMessage(), ['QUOTA_BELOW_USED', 'QUOTA_ABOVE_CEILING', 'QUOTA_EXCEEDS_DISK'], true)) {
                    $human = match ($e->getMessage()) {
                        'QUOTA_BELOW_USED' => 'Storage quota cannot be set below currently used mail storage.',
                        'QUOTA_ABOVE_CEILING' => 'Storage quota exceeds the immutable host ceiling configured in .env.',
                        'QUOTA_EXCEEDS_DISK' => 'Storage quota exceeds available filesystem free space after preserving the OS reserve.',
                    };
                    return JsonResponse::error($e->getMessage(), $human, 422);
                }
                throw $e;
            }
        }

        if (str_starts_with($path, '/api/admin/backups')) {
            return $this->handleAdminBackupRoute($method, $path, $ownerId, $body, $clientIp);
        }

        if (str_starts_with($path, '/api/admin/antispam')) {
            return $this->handleAdminAntispamRoute($method, $path, $ownerId, $body, $clientIp);
        }

        if (str_starts_with($path, '/api/admin/retention')) {
            return $this->handleAdminRetentionRoute($method, $path, $ownerId, $body, $clientIp);
        }

        if ($method === 'GET' && $path === '/api/admin/system') {
            $collector = $this->getCollectorService();
            $sysSummary = $collector->getSystemSummary();
            $policy = $this->policyService?->getEffectivePolicy() ?? [];
            $lastBackup = null;
            if ($this->backupCoordinator !== null) {
                $lastBackup = $this->backupCoordinator->getUiSummary(1)['runs'][0] ?? null;
            }
            $health = $collector->buildHealthAssessment($sysSummary, $policy, null, $lastBackup);
            $sysSummary['healthStatus'] = $health['healthStatus'];
            $sysSummary['healthDetail'] = $health['healthDetail'];
            $sysSummary['warnings'] = $health['warnings'];
            $sysSummary['warningItems'] = $health['warningItems'];
            return JsonResponse::ok([
                'system' => $sysSummary,
                'healthStatus' => $health['healthStatus'],
                'healthDetail' => $health['healthDetail'],
                'warnings' => $health['warnings'],
            ]);
        }

        if ($method === 'GET' && $path === '/api/admin/logs') {
            $page = isset($query['page']) && ctype_digit((string) $query['page']) ? (int) $query['page'] : 1;
            $auditPage = isset($query['audit_page']) && ctype_digit((string) $query['audit_page']) ? (int) $query['audit_page'] : 1;
            $channel = isset($query['channel']) ? (string) $query['channel'] : null;
            $severity = isset($query['severity']) ? (string) $query['severity'] : null;
            $search = isset($query['q']) ? (string) $query['q'] : null;

            $eventsLogger = $this->eventLogger ?? new EventLogger($this->pdo);
            $auditLogger = $this->auditService ?? new AuditLogService($this->pdo);
            return JsonResponse::ok([
                'events' => $eventsLogger->listEvents($page, 25, $channel, $severity, $search),
                'auditLogs' => $auditLogger->listLogs($auditPage, 20, $search),
                'security' => [
                    'authEpoch' => $this->auth->getOwnerAuthEpoch($ownerId),
                    'sessionTtlSeconds' => $this->config->sessionTtlSeconds,
                    'loginMaxAttempts' => $this->config->loginMaxAttempts,
                    'loginLockoutSeconds' => $this->config->loginLockoutSeconds,
                ],
            ]);
        }

        if ($method === 'POST' && $path === '/api/admin/security/revoke-sessions') {
            if (!$this->hasRecentReauthOrPassword($ownerId, $body)) {
                return JsonResponse::error('REAUTH_REQUIRED', 'Owner password confirmation is required to revoke other sessions.', 403);
            }
            $newEpoch = $this->auth->revokeOtherSessions($ownerId);
            $this->tokensRepo()->revokeAllForOwner($ownerId, $ownerId, 'sessions_revoked', $clientIp);
            $this->auditService?->record($ownerId, 'security.revoke_sessions', 'owner', (string) $ownerId, null, ['newEpoch' => $newEpoch], $clientIp);
            $this->eventLogger?->log(EventLogger::CHANNEL_AUTH, EventLogger::SEVERITY_WARNING, 'SESSIONS_REVOKED', 'Owner invalidated all other active sessions.', ['clientIp' => $clientIp, 'newEpoch' => $newEpoch]);
            return JsonResponse::ok([
                'ok' => true,
                'authEpoch' => $newEpoch,
                'csrfToken' => isset($_SESSION['csrf_token']) ? (string) $_SESSION['csrf_token'] : null,
            ]);
        }

        return JsonResponse::error('ROUTE_NOT_FOUND', 'Endpoint not found.', 404);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function handleAdminDomainRoute(
        string $method,
        string $path,
        int $ownerId,
        array $body,
        string $clientIp,
    ): JsonResponse {
        $domains = $this->domainsRepo();

        if ($method === 'GET' && $path === '/api/admin/domains') {
            $users = array_map(
                static fn (array $u): array => [
                    'id' => $u['id'],
                    'username' => $u['username'],
                    'role' => $u['role'],
                    'status' => $u['status'],
                ],
                $this->usersRepo()->listUsers()
            );
            return JsonResponse::ok([
                'domains' => $domains->listAllDomains(),
                'mailHost' => $this->config->mailHost,
                'ipv6Enabled' => $this->config->mailHostIpv6Enabled,
                'users' => $users,
            ]);
        }

        if ($method === 'POST' && $path === '/api/admin/domains') {
            try {
                $created = $domains->createDomain($ownerId, $body, $clientIp);
                return JsonResponse::ok(['domain' => $created, 'domains' => $domains->listAllDomains()], 201);
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'DOMAIN_CONFLICT') {
                    return JsonResponse::error('DOMAIN_CONFLICT', 'A domain with this canonical name already exists.', 409);
                }
                if ($e->getMessage() === 'USER_NOT_FOUND') {
                    return JsonResponse::error('USER_NOT_FOUND', 'One or more assigned users were not found.', 404);
                }
                throw $e;
            }
        }

        if ($method === 'PATCH' && preg_match('#^/api/admin/domains/(\d+)$#', $path, $m) === 1) {
            try {
                $updated = $domains->updateDomain($ownerId, (int) $m[1], $body, $clientIp);
                return JsonResponse::ok(['domain' => $updated, 'domains' => $domains->listAllDomains()]);
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                return match ($e->getMessage()) {
                    'DOMAIN_NOT_FOUND' => JsonResponse::error('NOT_FOUND', 'Domain not found.', 404),
                    'USER_NOT_FOUND' => JsonResponse::error('USER_NOT_FOUND', 'One or more assigned users were not found.', 404),
                    'DEFAULT_REQUIRES_ACTIVE_DOMAIN' => JsonResponse::error('DEFAULT_REQUIRES_ACTIVE_DOMAIN', 'Only an Active domain can be assigned as the default domain.', 422),
                    default => throw $e,
                };
            }
        }

        if ($method === 'POST' && preg_match('#^/api/admin/domains/(\d+)/check-dns$#', $path, $m) === 1) {
            try {
                $report = $domains->checkDns($ownerId, (int) $m[1], false, $clientIp);
                return JsonResponse::ok([
                    'report' => $report,
                    'domain' => $domains->findById((int) $m[1]),
                    'domains' => $domains->listAllDomains(),
                ]);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'DOMAIN_NOT_FOUND') {
                    return JsonResponse::error('NOT_FOUND', 'Domain not found.', 404);
                }
                throw $e;
            }
        }

        if ($method === 'GET' && preg_match('#^/api/admin/domains/(\d+)/dependencies$#', $path, $m) === 1) {
            try {
                return JsonResponse::ok(['dependencies' => $domains->inspectDependencies((int) $m[1])]);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'DOMAIN_NOT_FOUND') {
                    return JsonResponse::error('NOT_FOUND', 'Domain not found.', 404);
                }
                throw $e;
            }
        }

        if ($method === 'POST' && preg_match('#^/api/admin/domains/(\d+)/archive$#', $path, $m) === 1) {
            if (!$this->hasRecentReauthOrPassword($ownerId, $body)) {
                return JsonResponse::error('REAUTH_REQUIRED', 'Owner password confirmation is required before archiving a domain.', 403);
            }
            try {
                $updated = $domains->updateDomain($ownerId, (int) $m[1], ['action' => 'archive'], $clientIp);
                return JsonResponse::ok(['domain' => $updated, 'domains' => $domains->listAllDomains()]);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'DOMAIN_NOT_FOUND') {
                    return JsonResponse::error('NOT_FOUND', 'Domain not found.', 404);
                }
                throw $e;
            }
        }

        if ($method === 'DELETE' && preg_match('#^/api/admin/domains/(\d+)$#', $path, $m) === 1) {
            if (!$this->hasRecentReauthOrPassword($ownerId, $body)) {
                return JsonResponse::error('REAUTH_REQUIRED', 'Owner password confirmation is required before removing or archiving a domain.', 403);
            }
            $archiveFallback = !empty($body['archiveFallback']);
            try {
                $res = $domains->deleteOrArchive($ownerId, (int) $m[1], $archiveFallback, $clientIp);
                return JsonResponse::ok($res + ['domains' => $domains->listAllDomains()]);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'DOMAIN_NOT_FOUND') {
                    return JsonResponse::error('NOT_FOUND', 'Domain not found.', 404);
                }
                if ($e->getMessage() === 'DOMAIN_HAS_DEPENDENCIES') {
                    return JsonResponse::error(
                        'DOMAIN_HAS_DEPENDENCIES',
                        'Cannot permanently delete a domain with existing addresses, messages, or tombstones; archive it non-destructively instead.',
                        409,
                        ['dependencies' => $domains->inspectDependencies((int) $m[1])]
                    );
                }
                throw $e;
            }
        }

        return JsonResponse::error('ROUTE_NOT_FOUND', 'Endpoint not found.', 404);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function handleAdminUserRoute(
        string $method,
        string $path,
        int $ownerId,
        array $body,
        string $clientIp,
    ): JsonResponse {
        $users = $this->usersRepo();

        if ($method === 'GET' && $path === '/api/admin/users') {
            $policy = $this->policyService?->getEffectivePolicy() ?? [];
            $doms = array_map(
                static fn (array $d): array => [
                    'id' => $d['id'],
                    'domain' => $d['domain'],
                    'unicodeDomain' => $d['unicodeDomain'],
                    'status' => $d['status'],
                ],
                $this->domainsRepo()->listAllDomains()
            );
            return JsonResponse::ok([
                'users' => $users->listUsers(),
                'domains' => $doms,
                'storagePolicy' => $policy['storage'] ?? [],
                'retentionPolicy' => $policy['retention'] ?? [],
            ]);
        }

        if ($method === 'POST' && $path === '/api/admin/users') {
            try {
                $created = $users->createUser($ownerId, $body, $clientIp);
                return JsonResponse::ok(['user' => $created, 'users' => $users->listUsers()], 201);
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'USERNAME_CONFLICT') {
                    return JsonResponse::error('USERNAME_CONFLICT', 'An account with this username already exists.', 409);
                }
                if ($e->getMessage() === 'DOMAIN_NOT_FOUND') {
                    return JsonResponse::error('DOMAIN_NOT_FOUND', 'One or more assigned domains were not found.', 404);
                }
                throw $e;
            }
        }

        if ($method === 'PATCH' && preg_match('#^/api/admin/users/(\d+)$#', $path, $m) === 1) {
            try {
                $updated = $users->updateUser($ownerId, (int) $m[1], $body, $clientIp);
                return JsonResponse::ok(['user' => $updated, 'users' => $users->listUsers()]);
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                return match ($e->getMessage()) {
                    'USER_NOT_FOUND' => JsonResponse::error('NOT_FOUND', 'User account not found.', 404),
                    'DOMAIN_NOT_FOUND' => JsonResponse::error('DOMAIN_NOT_FOUND', 'One or more assigned domains were not found.', 404),
                    'SELF_PAUSE_FORBIDDEN' => JsonResponse::error('SELF_PAUSE_FORBIDDEN', 'You cannot suspend your own currently signed-in owner account.', 422),
                    'LAST_OWNER_PROTECTED' => JsonResponse::error('LAST_OWNER_PROTECTED', 'The last active Owner administrator account cannot be disabled or demoted.', 422),
                    default => throw $e,
                };
            }
        }

        if ($method === 'POST' && preg_match('#^/api/admin/users/(\d+)/reset-password$#', $path, $m) === 1) {
            if (!$this->hasRecentReauthOrPassword($ownerId, $body)) {
                return JsonResponse::error('REAUTH_REQUIRED', 'Owner password confirmation is required before resetting user credentials.', 403);
            }
            $newPassword = (string) ($body['newPassword'] ?? '');
            try {
                $epoch = $users->resetUserPassword($ownerId, (int) $m[1], $newPassword, $clientIp);
                return JsonResponse::ok(['ok' => true, 'authEpoch' => $epoch, 'users' => $users->listUsers()]);
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'USER_NOT_FOUND') {
                    return JsonResponse::error('NOT_FOUND', 'User account not found.', 404);
                }
                throw $e;
            }
        }

        if ($method === 'POST' && preg_match('#^/api/admin/users/(\d+)/revoke-sessions$#', $path, $m) === 1) {
            if (!$this->hasRecentReauthOrPassword($ownerId, $body)) {
                return JsonResponse::error('REAUTH_REQUIRED', 'Owner password confirmation is required to revoke user sessions.', 403);
            }
            try {
                $targetId = (int) $m[1];
                $epoch = $users->revokeSessions($ownerId, $targetId, $clientIp);
                $this->tokensRepo()->revokeAllForOwner($targetId, $ownerId, 'admin_sessions_revoked', $clientIp);
                return JsonResponse::ok(['ok' => true, 'authEpoch' => $epoch, 'users' => $users->listUsers()]);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'USER_NOT_FOUND') {
                    return JsonResponse::error('NOT_FOUND', 'User account not found.', 404);
                }
                throw $e;
            }
        }

        if ($method === 'GET' && preg_match('#^/api/admin/users/(\d+)/integrations$#', $path, $m) === 1) {
            $targetId = (int) $m[1];
            $target = $users->findById($targetId);
            if ($target === null) {
                return JsonResponse::error('NOT_FOUND', 'User account not found.', 404);
            }
            $tokens = $this->tokensRepo();
            $devices = $tokens->listDevicesForOwner($targetId);
            $pats = $tokens->listPatsForOwner($targetId);
            return JsonResponse::ok([
                'userId' => $targetId,
                'devices' => $devices,
                'tokens' => $pats,
                'activeDevicesCount' => count(array_filter($devices, static fn (array $d): bool => ($d['status'] ?? '') === 'active')),
                'activeTokensCount' => count(array_filter($pats, static fn (array $t): bool => ($t['status'] ?? '') === 'active')),
            ]);
        }

        if ($method === 'POST' && preg_match('#^/api/admin/users/(\d+)/revoke-integrations$#', $path, $m) === 1) {
            if (!$this->hasRecentReauthOrPassword($ownerId, $body)) {
                return JsonResponse::error('REAUTH_REQUIRED', 'Owner password confirmation is required to revoke user integrations.', 403);
            }
            $targetId = (int) $m[1];
            $target = $users->findById($targetId);
            if ($target === null) {
                return JsonResponse::error('NOT_FOUND', 'User account not found.', 404);
            }
            $res = $this->tokensRepo()->revokeAllForOwner($targetId, $ownerId, 'admin_revoked', $clientIp);
            return JsonResponse::ok(['ok' => true, 'revoked' => $res, 'users' => $users->listUsers()]);
        }

        return JsonResponse::error('ROUTE_NOT_FOUND', 'Endpoint not found.', 404);
    }

    private function getCollectorService(): SystemCollectorService
    {
        if ($this->collector !== null) {
            return $this->collector;
        }
        return new SystemCollectorService(
            $this->pdo ?? throw new RuntimeException('PDO missing'),
            $this->config,
            dirname(__DIR__, 2),
            $this->rspamd ?? new RspamdAdapter($this->config)
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function handleAdminAntispamRoute(
        string $method,
        string $path,
        int $ownerId,
        array $body,
        string $clientIp,
    ): JsonResponse {
        if ($this->pdo === null || $this->policyService === null) {
            return JsonResponse::error('ADMIN_UNAVAILABLE', 'Anti-spam service is not initialized.', 503);
        }

        $spamFilter = $this->spamFilter ?? new SpamFilterService($this->pdo);
        $rspamd = $this->rspamd ?? new RspamdAdapter($this->config);

        if ($method === 'GET' && $path === '/api/admin/antispam') {
            $data = $spamFilter->getListsAndRules();
            return JsonResponse::ok([
                'policy' => $this->policyService->getEffectivePolicy(),
                'lists' => $data['lists'],
                'rules' => $data['rules'],
                'rspamd' => $rspamd->probeHealth(),
            ]);
        }

        if ($method === 'POST' && $path === '/api/admin/antispam/lists') {
            try {
                $entry = $spamFilter->addListEntry(
                    (string) ($body['listType'] ?? ''),
                    (string) ($body['entryType'] ?? ''),
                    (string) ($body['pattern'] ?? ''),
                    array_key_exists('includeSubdomains', $body) ? (bool) $body['includeSubdomains'] : true,
                    (string) ($body['scopeField'] ?? 'both'),
                    isset($body['note']) ? (string) $body['note'] : null
                );
                $this->auditService?->record($ownerId, 'antispam.list_add', 'spam_list', $entry['pattern'], null, $entry, $clientIp);
                return JsonResponse::ok(['entry' => $entry, 'antispam' => $spamFilter->getListsAndRules()], 201);
            } catch (\InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            }
        }

        if ($method === 'DELETE' && preg_match('#^/api/admin/antispam/lists/(\d+)$#', $path, $m) === 1) {
            $deleted = $spamFilter->deleteListEntry((int) $m[1]);
            if (!$deleted) {
                return JsonResponse::error('NOT_FOUND', 'List entry not found.', 404);
            }
            $this->auditService?->record($ownerId, 'antispam.list_delete', 'spam_list', $m[1], null, null, $clientIp);
            return JsonResponse::ok(['ok' => true]);
        }

        if ($method === 'POST' && $path === '/api/admin/antispam/rules') {
            try {
                $rule = $spamFilter->createRule($body);
                $this->auditService?->record($ownerId, 'antispam.rule_add', 'spam_rule', (string) $rule['id'], null, $rule, $clientIp);
                return JsonResponse::ok(['rule' => $rule, 'antispam' => $spamFilter->getListsAndRules()], 201);
            } catch (\InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            }
        }

        if ($method === 'PATCH' && preg_match('#^/api/admin/antispam/rules/(\d+)$#', $path, $m) === 1) {
            $enabled = array_key_exists('isEnabled', $body) ? (bool) $body['isEnabled'] : true;
            if (!$spamFilter->setRuleEnabled((int) $m[1], $enabled)) {
                return JsonResponse::error('NOT_FOUND', 'Spam rule not found.', 404);
            }
            $this->auditService?->record($ownerId, 'antispam.rule_toggle', 'spam_rule', $m[1], null, ['isEnabled' => $enabled], $clientIp);
            return JsonResponse::ok(['ok' => true]);
        }

        if ($method === 'DELETE' && preg_match('#^/api/admin/antispam/rules/(\d+)$#', $path, $m) === 1) {
            if (!$spamFilter->deleteRule((int) $m[1])) {
                return JsonResponse::error('NOT_FOUND', 'Spam rule not found.', 404);
            }
            $this->auditService?->record($ownerId, 'antispam.rule_delete', 'spam_rule', $m[1], null, null, $clientIp);
            return JsonResponse::ok(['ok' => true]);
        }

        if ($method === 'POST' && $path === '/api/admin/antispam/test') {
            $spamPolicy = $this->policyService->getEffectivePolicy()['spam'];
            $result = $spamFilter->evaluate(
                (string) ($body['envelopeSender'] ?? ''),
                (string) ($body['fromAddress'] ?? ''),
                (string) ($body['subject'] ?? ''),
                (string) ($body['bodyText'] ?? ''),
                (string) ($body['rawHeaders'] ?? ''),
                $spamPolicy,
                null,
                null,
                false
            );
            return JsonResponse::ok(['result' => $result]);
        }

        if ($method === 'POST' && $path === '/api/admin/antispam/rescan') {
            $spamPolicy = $this->policyService->getEffectivePolicy()['spam'];
            $summary = $spamFilter->rescanExistingMessages($ownerId, $spamPolicy);
            $this->auditService?->record($ownerId, 'antispam.rescan', 'messages', 'owner_' . $ownerId, null, $summary, $clientIp);
            $this->eventLogger?->log(EventLogger::CHANNEL_SPAM, EventLogger::SEVERITY_INFO, 'SPAM_RESCAN_COMPLETED', 'Completed confirmed spam rescan on existing mailbox.', $summary);
            return JsonResponse::ok(['rescan' => $summary]);
        }

        return JsonResponse::error('ROUTE_NOT_FOUND', 'Endpoint not found.', 404);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function handleAdminRetentionRoute(
        string $method,
        string $path,
        int $ownerId,
        array $body,
        string $clientIp,
    ): JsonResponse {
        if ($this->pdo === null || $this->policyService === null) {
            return JsonResponse::error('ADMIN_UNAVAILABLE', 'Retention service is not initialized.', 503);
        }

        $retention = $this->retentionService ?? new RetentionService($this->pdo, $this->storage, $this->policyService, $this->eventLogger);

        if ($method === 'GET' && $path === '/api/admin/retention') {
            return JsonResponse::ok([
                'policy' => $this->policyService->getEffectivePolicy(),
                'preview' => $retention->previewCleanup(),
                'lastCleanup' => $this->readSnapshot('last_cleanup'),
            ]);
        }

        if ($method === 'POST' && $path === '/api/admin/retention/cleanup') {
            if (!$this->hasRecentReauthOrPassword($ownerId, $body)) {
                return JsonResponse::error('REAUTH_REQUIRED', 'Owner password confirmation is required before running retention cleanup.', 403);
            }
            $report = $retention->runCleanup();
            $this->auditService?->record($ownerId, 'retention.cleanup_now', 'messages', 'cleanup', null, $report, $clientIp);
            return JsonResponse::ok([
                'report' => $report,
                'preview' => $retention->previewCleanup(),
            ]);
        }

        return JsonResponse::error('ROUTE_NOT_FOUND', 'Endpoint not found.', 404);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readSnapshot(string $key): ?array
    {
        if ($this->pdo === null) {
            return null;
        }
        try {
            $stmt = $this->pdo->prepare('SELECT payload_json FROM collector_snapshots WHERE snapshot_key = :k LIMIT 1');
            $stmt->execute(['k' => $key]);
            $raw = $stmt->fetchColumn();
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            return is_array($decoded) ? $decoded : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function handleAdminBackupRoute(
        string $method,
        string $path,
        int $ownerId,
        array $body,
        string $clientIp,
    ): JsonResponse {
        if ($this->backupCoordinator === null || $this->policyService === null) {
            return JsonResponse::error('ADMIN_UNAVAILABLE', 'Backup services are not initialized.', 503);
        }

        if ($method === 'GET' && $path === '/api/admin/backups') {
            return JsonResponse::ok([
                'policy' => $this->policyService->getEffectivePolicy(),
                'backups' => $this->backupCoordinator->getUiSummary(30),
            ]);
        }

        if ($method === 'GET' && $path === '/api/admin/backups/retention-dry-run') {
            $pol = $this->policyService->getEffectivePolicy()['backups'];
            return JsonResponse::ok([
                'retentionDryRun' => $this->backupCoordinator->dryRunRetention($pol, false),
            ]);
        }

        if ($method === 'POST' && $path === '/api/admin/backups/test-remote') {
            $jobId = $this->backupCoordinator->enqueueJob(BackupCoordinator::JOB_TEST_DESTINATION, [], $ownerId, 1);
            $this->auditService?->record($ownerId, 'backup.test_remote', 'backup_destination', 'gdrive_crypt', null, ['jobId' => $jobId], $clientIp);
            return JsonResponse::ok(['queued' => true, 'jobId' => $jobId]);
        }

        if ($method === 'POST' && $path === '/api/admin/backups/run') {
            $mode = isset($body['mode']) ? (string) $body['mode'] : BackupService::MODE_ESSENTIAL;
            $uploadRemote = array_key_exists('uploadRemote', $body) ? (bool) $body['uploadRemote'] : null;
            try {
                $res = $this->backupCoordinator->enqueueBackup($ownerId, $mode, 'manual', 'manual', $uploadRemote, $clientIp);
                return JsonResponse::ok(['queued' => true] + $res, 202);
            } catch (RuntimeException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            }
        }

        if ($method === 'POST' && preg_match('#^/api/admin/backups/(\d+)/retry-upload$#', $path, $m) === 1) {
            $backupId = (int) $m[1];
            $run = $this->backupCoordinator->findRunById($backupId);
            if ($run === null) {
                return JsonResponse::error('NOT_FOUND', 'Backup run not found.', 404);
            }
            $jobId = $this->backupCoordinator->enqueueJob(BackupCoordinator::JOB_RETRY_UPLOAD, ['backupId' => $backupId], $ownerId, 3);
            $this->auditService?->record($ownerId, 'backup.retry_upload', 'backup_run', (string) $run['backup_uid'], null, ['jobId' => $jobId], $clientIp);
            return JsonResponse::ok(['queued' => true, 'jobId' => $jobId]);
        }

        if ($method === 'POST' && preg_match('#^/api/admin/backups/(\d+)/verify$#', $path, $m) === 1) {
            $backupId = (int) $m[1];
            $run = $this->backupCoordinator->findRunById($backupId);
            if ($run === null) {
                return JsonResponse::error('NOT_FOUND', 'Backup run not found.', 404);
            }
            $jobId = $this->backupCoordinator->enqueueJob(BackupCoordinator::JOB_VERIFY_BACKUP, ['backupId' => $backupId], $ownerId, 1);
            $this->auditService?->record($ownerId, 'backup.verify', 'backup_run', (string) $run['backup_uid'], null, ['jobId' => $jobId], $clientIp);
            return JsonResponse::ok(['queued' => true, 'jobId' => $jobId]);
        }

        if ($method === 'GET' && preg_match('#^/api/admin/backups/(\d+)/preview$#', $path, $m) === 1) {
            $backupId = (int) $m[1];
            $run = $this->backupCoordinator->findRunById($backupId);
            if ($run === null) {
                return JsonResponse::error('NOT_FOUND', 'Backup run not found.', 404);
            }
            $localPath = $run['local_rel_path'] !== null
                ? $this->backupCoordinator->resolveSafeLocalArchive((string) $run['local_rel_path'])
                : null;
            $counts = is_string($run['counts_json']) ? json_decode($run['counts_json'], true) : null;
            $inspected = null;
            $inspectError = null;
            if ($localPath !== null && is_file($localPath) && $this->backupService !== null) {
                try {
                    $inspected = $this->backupService->inspectArchive($localPath, false);
                } catch (\Throwable $e) {
                    $inspectError = $e->getMessage();
                }
            }
            $integrityCheck = $this->backupCoordinator->getLatestIntegrityCheckForRun($run);
            if ($inspectError !== null) {
                $integrityCheck = [
                    'status' => 'failed',
                    'checkedAtUtc' => $integrityCheck['checkedAtUtc'] ?? null,
                    'error' => $inspectError,
                ];
            }
            $integrityStatus = (string) ($integrityCheck['status'] ?? 'pending');

            return JsonResponse::ok([
                'backupUid' => (string) $run['backup_uid'],
                'mode' => (string) $run['mode'],
                'category' => $this->backupCoordinator->classifyRunCategory($run),
                'verifyStatus' => (string) $run['verify_status'],
                'archiveBytes' => (int) $run['archive_bytes'],
                'archiveSha256' => $run['archive_sha256'],
                'localAvailable' => $localPath !== null && is_file($localPath),
                'remoteAvailable' => in_array((string) $run['remote_status'], ['uploaded', 'verified'], true),
                'requiresMaintenanceForLiveWipe' => true,
                'integrityCheckStatus' => $integrityStatus,
                'integrityCheckedAtUtc' => $integrityCheck['checkedAtUtc'] ?? null,
                'integrityError' => $integrityCheck['error'] ?? null,
                'bytesIntegrityVerified' => $integrityStatus === 'passed',
                'completenessVerified' => $inspected !== null ? (bool) ($inspected['completenessVerified'] ?? false) : ($inspectError === null && (string) $run['verify_status'] === 'passed'),
                'legacyFormat' => $inspected !== null ? (bool) ($inspected['legacyFormat'] ?? false) : false,
                'missingTables' => $inspected['missingTables'] ?? [],
                'legacyUnverifiedTables' => $inspected['legacyUnverifiedTables'] ?? [],
                'warnings' => $inspected['warnings'] ?? ($inspectError !== null ? [$inspectError] : []),
                'restoreDrillTested' => false,
                'excludedTablesPolicy' => BackupService::EXCLUDED_TABLES_POLICY,
                'counts' => $inspected['counts'] ?? (is_array($counts) ? $counts : null),
                'inspected' => $inspected,
                'cliCommand' => sprintf('php bin/restore.php --from=%s/local/%s.tar.gz --wipe', $this->config->backupsPath, $run['backup_uid']),
            ]);
        }

        if ($method === 'POST' && preg_match('#^/api/admin/backups/(\d+)/restore$#', $path, $m) === 1) {
            $backupId = (int) $m[1];
            $run = $this->backupCoordinator->findRunById($backupId);
            if ($run === null) {
                return JsonResponse::error('NOT_FOUND', 'Backup run not found.', 404);
            }
            if (!$this->hasRecentReauthOrPassword($ownerId, $body)) {
                return JsonResponse::error('REAUTH_REQUIRED', 'Owner password confirmation is required before restore actions.', 403);
            }

            $dryRun = array_key_exists('dryRun', $body) ? (bool) $body['dryRun'] : true;
            if ($dryRun) {
                $jobId = $this->backupCoordinator->enqueueJob(BackupCoordinator::JOB_RESTORE_DRY_RUN, ['backupId' => $backupId], $ownerId, 1);
                $this->auditService?->record($ownerId, 'backup.restore_dry_run', 'backup_run', (string) $run['backup_uid'], null, ['jobId' => $jobId], $clientIp);
                return JsonResponse::ok(['queued' => true, 'dryRun' => true, 'jobId' => $jobId]);
            }

            if (strtoupper(trim((string) ($body['confirmText'] ?? ''))) !== 'RESTORE') {
                return JsonResponse::error('CONFIRMATION_REQUIRED', 'Type RESTORE to confirm full database & storage restoration.', 422);
            }

            $allowIncomplete = (bool) ($body['allowIncomplete'] ?? false);
            $overwritePolicies = (bool) ($body['overwritePoliciesFromIncomplete'] ?? false);
            $localPath = $run['local_rel_path'] !== null
                ? $this->backupCoordinator->resolveSafeLocalArchive((string) $run['local_rel_path'])
                : null;
            if (!$allowIncomplete && $localPath !== null && is_file($localPath) && $this->backupService !== null) {
                try {
                    $preview = $this->backupService->inspectArchive($localPath, false);
                    if (!($preview['completenessVerified'] ?? false)) {
                        return JsonResponse::error(
                            'BACKUP_INCOMPLETE',
                            'Refusing full --wipe restore from incomplete or legacy backup: ' . implode(' ', $preview['warnings'] ?? []),
                            422
                        );
                    }
                } catch (\Throwable $e) {
                    return JsonResponse::error('BACKUP_CORRUPT', $e->getMessage(), 422);
                }
            }

            $jobId = $this->backupCoordinator->enqueueJob(BackupCoordinator::JOB_RESTORE_APPLY, [
                'backupId' => $backupId,
                'wipe' => true,
                'allowIncomplete' => $allowIncomplete,
                'overwritePolicies' => $overwritePolicies,
            ], $ownerId, 1);
            $this->auditService?->record($ownerId, 'backup.restore_apply', 'backup_run', (string) $run['backup_uid'], null, ['jobId' => $jobId, 'allowIncomplete' => $allowIncomplete], $clientIp);
            return JsonResponse::ok([
                'queued' => true,
                'dryRun' => false,
                'requiresMaintenance' => true,
                'jobId' => $jobId,
            ]);
        }

        return JsonResponse::error('ROUTE_NOT_FOUND', 'Endpoint not found.', 404);
    }

    /**
     * Web session + CSRF handlers for browser pairing consent, device management, PATs, and extension downloads.
     *
     * @param array<string, mixed> $session
     * @param array<string, mixed> $body
     */
    private function handleIntegrationsRoute(
        string $method,
        string $path,
        array $session,
        array $body,
        string $clientIp,
    ): JsonResponse {
        $ownerId = (int) $session['ownerId'];
        $tokens = $this->tokensRepo();

        if ($method === 'GET' && $path === '/api/integrations/extensions') {
            return JsonResponse::ok($this->loadExtensionCatalog());
        }

        if ($method === 'GET' && preg_match('#^/api/integrations/pair/([A-Za-z0-9-]+)$#', $path, $m) === 1) {
            $pairing = $tokens->getPairingForWebApproval($m[1]);
            if ($pairing === null) {
                return JsonResponse::error('PAIRING_NOT_FOUND', 'Pairing verification code was not found.', 404);
            }
            if ($pairing['status'] === 'expired') {
                return JsonResponse::error('PAIRING_EXPIRED', 'This pairing request has expired. Start a new connection in your browser extension.', 410);
            }
            if ($pairing['status'] !== 'pending') {
                return JsonResponse::error('PAIRING_NOT_PENDING', 'This pairing request has already been processed.', 409);
            }
            return JsonResponse::ok([
                'pairing' => $pairing,
                'account' => [
                    'username' => (string) $session['username'],
                    'role' => (string) ($session['role'] ?? OwnerAuthService::ROLE_OWNER),
                ],
            ]);
        }

        if ($method === 'POST' && $path === '/api/integrations/pair/approve') {
            $code = (string) ($body['userCode'] ?? '');
            try {
                return JsonResponse::ok($tokens->approvePairing($ownerId, $code, $clientIp));
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                return match ($e->getMessage()) {
                    'PAIRING_NOT_FOUND' => JsonResponse::error('PAIRING_NOT_FOUND', 'Pairing verification code was not found.', 404),
                    'PAIRING_EXPIRED' => JsonResponse::error('PAIRING_EXPIRED', 'This pairing code has expired.', 410),
                    'PAIRING_NOT_PENDING' => JsonResponse::error('PAIRING_NOT_PENDING', 'This pairing request was already approved or denied.', 409),
                    'AUTH_ACCOUNT_PAUSED' => JsonResponse::error('AUTH_ACCOUNT_PAUSED', 'This account is suspended.', 403),
                    default => throw $e,
                };
            }
        }

        if ($method === 'POST' && $path === '/api/integrations/pair/deny') {
            $code = (string) ($body['userCode'] ?? '');
            try {
                $tokens->denyPairing($ownerId, $code, $clientIp);
                return JsonResponse::ok(['denied' => true]);
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            } catch (RuntimeException $e) {
                return match ($e->getMessage()) {
                    'PAIRING_NOT_FOUND' => JsonResponse::error('PAIRING_NOT_FOUND', 'Pairing verification code was not found.', 404),
                    'PAIRING_NOT_PENDING' => JsonResponse::error('PAIRING_NOT_PENDING', 'This pairing request was already processed.', 409),
                    default => throw $e,
                };
            }
        }

        if ($method === 'GET' && $path === '/api/integrations/devices') {
            return JsonResponse::ok([
                'devices' => $tokens->listDevicesForOwner($ownerId),
            ]);
        }

        if ($method === 'DELETE' && preg_match('#^/api/integrations/devices/(\d+)$#', $path, $m) === 1) {
            $ok = $tokens->revokeDevice($ownerId, (int) $m[1], 'user_revoked', $ownerId, $clientIp);
            if (!$ok) {
                return JsonResponse::error('NOT_FOUND', 'Connected device not found.', 404);
            }
            return JsonResponse::ok([
                'revoked' => true,
                'devices' => $tokens->listDevicesForOwner($ownerId),
            ]);
        }

        if ($method === 'GET' && $path === '/api/integrations/tokens') {
            return JsonResponse::ok([
                'tokens' => $tokens->listPatsForOwner($ownerId),
                'availableScopes' => ApiScopes::ALL,
                'defaultExpiryDays' => ApiTokenService::PAT_DEFAULT_DAYS,
                'maxExpiryDays' => ApiTokenService::PAT_MAX_DAYS,
            ]);
        }

        if ($method === 'POST' && $path === '/api/integrations/tokens') {
            if (!$this->hasRecentReauthOrPassword($ownerId, $body)) {
                return JsonResponse::error('REAUTH_REQUIRED', 'Account password confirmation is required before issuing a personal API token.', 403);
            }
            $name = (string) ($body['name'] ?? '');
            $scopes = is_array($body['scopes'] ?? null) ? $body['scopes'] : [];
            $expiresDays = isset($body['expiresDays']) ? (int) $body['expiresDays'] : ApiTokenService::PAT_DEFAULT_DAYS;
            try {
                $issued = $tokens->createPat($ownerId, $name, $scopes, $expiresDays, $clientIp);
                return JsonResponse::ok([
                    'token' => $issued['token'],
                    'plaintextToken' => $issued['plaintextToken'],
                    'tokens' => $tokens->listPatsForOwner($ownerId),
                ], 201);
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            }
        }

        if ($method === 'DELETE' && preg_match('#^/api/integrations/tokens/(\d+)$#', $path, $m) === 1) {
            $ok = $tokens->revokePat($ownerId, (int) $m[1], $ownerId, $clientIp);
            if (!$ok) {
                return JsonResponse::error('NOT_FOUND', 'API token not found.', 404);
            }
            return JsonResponse::ok([
                'revoked' => true,
                'tokens' => $tokens->listPatsForOwner($ownerId),
            ]);
        }

        return JsonResponse::error('ROUTE_NOT_FOUND', 'Integration endpoint not found.', 404);
    }

    /**
     * Reads published browser extension metadata from public/downloads/extensions/catalog.json without leaking server paths.
     *
     * @return array<string, mixed>
     */
    private function loadExtensionCatalog(): array
    {
        $catalogPath = dirname(__DIR__, 2) . '/public/downloads/extensions/catalog.json';
        if (is_file($catalogPath)) {
            $raw = file_get_contents($catalogPath);
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return [
            'companionVersion' => '1.0.3',
            'minServerVersion' => '1.4.0',
            'apiVersion' => 'v1',
            'releasedAtUtc' => null,
            'firefox' => [
                'id' => $this->config->companionExtensionId,
                'minBrowserVersion' => '140.0',
                'signingStatus' => 'not_built',
                'downloadUrl' => null,
                'updateManifestUrl' => null,
                'sha256' => null,
            ],
            'chromium' => [
                'minBrowserVersion' => '116',
                'cwsPublished' => false,
                'cwsUrl' => null,
                'zipUrl' => null,
                'sha256' => null,
            ],
            'changelog' => [],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function hasRecentReauthOrPassword(int $ownerId, array $body): bool
    {
        $pw = isset($body['password']) ? (string) $body['password'] : '';
        if ($pw !== '') {
            if ($this->auth->verifyPasswordForOwner($ownerId, $pw)) {
                $_SESSION['admin_reauth_at'] = time();
                return true;
            }
            return false;
        }
        $ts = isset($_SESSION['admin_reauth_at']) ? (int) $_SESSION['admin_reauth_at'] : 0;
        return $ts > 0 && (time() - $ts) <= 300;
    }
}
