<?php

declare(strict_types=1);

namespace LunvexMail\Integration;

use InvalidArgumentException;
use LunvexMail\Address\AddressRepository;
use LunvexMail\Address\CollectionRepository;
use LunvexMail\Address\TtlPreset;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Auth\OwnerAuthService;
use LunvexMail\Auth\UserService;
use LunvexMail\Config\AppConfig;
use LunvexMail\Config\AppVersion;
use LunvexMail\Domain\DomainService;
use LunvexMail\Http\JsonResponse;
use LunvexMail\Mail\MessageRepository;
use PDO;
use RuntimeException;

/**
 * Versioned external REST API (/api/v1/*) for Browser Companion and scoped PAT clients.
 * Reuses existing domain services and enforces strict account isolation, scopes, idempotency,
 * cursor safety, rate limits, and no-store caching.
 */
final class IntegrationApiRouter
{
    public const API_VERSION = 'v1';
    public const MIN_COMPANION_VERSION = '1.0.0';

    private const FORBIDDEN_QUERY_AUTH_PARAMS = [
        'token',
        'access_token',
        'bearer',
        'refresh_token',
        'api_key',
        'pat',
    ];

    public function __construct(
        private readonly AppConfig $config,
        private readonly PDO $pdo,
        private readonly OwnerAuthService $auth,
        private readonly ApiTokenService $tokens,
        private readonly AddressRepository $addresses,
        private readonly MessageRepository $messages,
        private readonly CollectionRepository $collections,
        private readonly DomainService $domains,
        private readonly UserService $users,
        private readonly PolicyService $policies,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     */
    public function handle(
        string $method,
        string $path,
        array $query,
        array $body,
        ?string $authorizationHeader,
        string $clientIp,
        ?string $idempotencyKey = null,
    ): JsonResponse {
        $method = strtoupper($method);
        $path = '/' . trim($path, '/');

        foreach (self::FORBIDDEN_QUERY_AUTH_PARAMS as $badParam) {
            if (array_key_exists($badParam, $query)) {
                return JsonResponse::error(
                    'TOKEN_IN_QUERY_FORBIDDEN',
                    'Credentials must be passed in the Authorization: Bearer header, never in query parameters.',
                    401
                );
            }
        }

        if ($method === 'POST' && $path === '/api/v1/auth/pair/start') {
            $rl = $this->tokens->consumeRateLimit('v1_pair_start_ip:' . $clientIp, 20, 300);
            if (!$rl['allowed']) {
                return $this->rateLimitedResponse($rl['retryAfterSeconds']);
            }
            try {
                return JsonResponse::ok($this->tokens->startPairing($body, $clientIp), 201);
            } catch (InvalidArgumentException $e) {
                return JsonResponse::error('INVALID_INPUT', $e->getMessage(), 422);
            }
        }

        if ($method === 'POST' && $path === '/api/v1/auth/pair/poll') {
            $rl = $this->tokens->consumeRateLimit('v1_pair_poll_ip:' . $clientIp, 120, 300);
            if (!$rl['allowed']) {
                return $this->rateLimitedResponse($rl['retryAfterSeconds']);
            }
            $flowToken = (string) ($body['flowToken'] ?? '');
            $verifier = (string) ($body['codeVerifier'] ?? '');
            try {
                return JsonResponse::ok($this->tokens->pollPairing($flowToken, $verifier, $clientIp));
            } catch (RuntimeException $e) {
                return match ($e->getMessage()) {
                    'PAIRING_EXPIRED' => JsonResponse::error('PAIRING_EXPIRED', 'Pairing code has expired.', 410),
                    'PAIRING_DENIED' => JsonResponse::error('PAIRING_DENIED', 'Pairing request was denied.', 403),
                    'PAIRING_ALREADY_CONSUMED' => JsonResponse::error('PAIRING_ALREADY_CONSUMED', 'Pairing code was already exchanged.', 409),
                    'AUTH_ACCOUNT_PAUSED' => JsonResponse::error('AUTH_ACCOUNT_PAUSED', 'This account has been suspended.', 403),
                    'PAIRING_VERIFIER_INVALID', 'PAIRING_INVALID' => JsonResponse::error($e->getMessage(), 'Invalid pairing flow or verifier.', 401),
                    default => throw $e,
                };
            }
        }

        if ($method === 'POST' && $path === '/api/v1/auth/refresh') {
            $rl = $this->tokens->consumeRateLimit('v1_refresh_ip:' . $clientIp, 60, 300);
            if (!$rl['allowed']) {
                return $this->rateLimitedResponse($rl['retryAfterSeconds']);
            }
            $refreshToken = (string) ($body['refreshToken'] ?? '');
            try {
                return JsonResponse::ok($this->tokens->refreshDeviceToken($refreshToken, $clientIp));
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'AUTH_ACCOUNT_PAUSED') {
                    return JsonResponse::error('AUTH_ACCOUNT_PAUSED', 'This account has been suspended.', 403);
                }
                return JsonResponse::error($e->getMessage(), 'Refresh credential is invalid, expired, or revoked.', 401);
            }
        }

        // All routes below require Authorization: Bearer <token>
        $bearer = $this->extractBearerToken($authorizationHeader);
        if ($bearer === null) {
            return JsonResponse::error('AUTH_REQUIRED', 'Authorization Bearer token is required.', 401);
        }

        $ipRl = $this->tokens->consumeRateLimit('v1_ip:' . $clientIp, 240, 60);
        if (!$ipRl['allowed']) {
            return $this->rateLimitedResponse($ipRl['retryAfterSeconds']);
        }

        try {
            $cred = $this->tokens->authenticateBearer($bearer, $clientIp);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'AUTH_ACCOUNT_PAUSED') {
                return JsonResponse::error('AUTH_ACCOUNT_PAUSED', 'This account has been suspended.', 403);
            }
            return JsonResponse::error($e->getMessage(), 'Bearer token is invalid, expired, or revoked.', 401);
        }

        $credRl = $this->tokens->consumeRateLimit('v1_cred:' . $cred['type'] . ':' . $cred['credentialId'], 180, 60);
        if (!$credRl['allowed']) {
            return $this->rateLimitedResponse($credRl['retryAfterSeconds']);
        }

        $ownerId = $cred['ownerId'];
        $role = $cred['role'];
        $scopes = $cred['scopes'];

        if ($method === 'POST' && $path === '/api/v1/devices/revoke-self') {
            if ($cred['type'] !== 'device') {
                return JsonResponse::error('DEVICE_CREDENTIAL_REQUIRED', 'revoke-self applies only to paired device credentials.', 403);
            }
            $this->tokens->revokeDevice($ownerId, $cred['credentialId'], 'device_self_revoked', $ownerId, $clientIp);
            return JsonResponse::ok(['revoked' => true, 'deviceId' => $cred['credentialId']]);
        }

        if ($method === 'GET' && $path === '/api/v1/me') {
            if (!ApiScopes::allows($scopes, ApiScopes::PROFILE_READ)) {
                return $this->insufficientScopeResponse(ApiScopes::PROFILE_READ);
            }
            return $this->handleMe($cred);
        }

        if ($method === 'GET' && $path === '/api/v1/domains') {
            if (!ApiScopes::allows($scopes, ApiScopes::ADDRESSES_READ)) {
                return $this->insufficientScopeResponse(ApiScopes::ADDRESSES_READ);
            }
            return $this->handleDomains($cred);
        }

        if ($method === 'GET' && $path === '/api/v1/collections') {
            if (!ApiScopes::allows($scopes, ApiScopes::ADDRESSES_READ)) {
                return $this->insufficientScopeResponse(ApiScopes::ADDRESSES_READ);
            }
            $cols = $this->collections->listForOwner($ownerId);
            $uncatStats = $this->getUncategorizedStats($ownerId);
            return JsonResponse::ok([
                'collections' => $cols,
                'virtualUncategorized' => $uncatStats,
            ]);
        }

        if ($method === 'GET' && $path === '/api/v1/addresses') {
            if (!ApiScopes::allows($scopes, ApiScopes::ADDRESSES_READ)) {
                return $this->insufficientScopeResponse(ApiScopes::ADDRESSES_READ);
            }
            return $this->handleListAddresses($ownerId, $query);
        }

        if ($method === 'POST' && $path === '/api/v1/addresses') {
            if (!ApiScopes::allows($scopes, ApiScopes::ADDRESSES_CREATE)) {
                return $this->insufficientScopeResponse(ApiScopes::ADDRESSES_CREATE);
            }
            return $this->handleCreateAddress($cred, $body, $clientIp, $idempotencyKey);
        }

        if ($method === 'GET' && $path === '/api/v1/messages') {
            if (!ApiScopes::allows($scopes, ApiScopes::MESSAGES_READ)) {
                return $this->insufficientScopeResponse(ApiScopes::MESSAGES_READ);
            }
            return $this->handleListMessages($ownerId, $query);
        }

        if ($method === 'GET' && $path === '/api/v1/codes') {
            if (!ApiScopes::allows($scopes, ApiScopes::CODES_READ)) {
                return $this->insufficientScopeResponse(ApiScopes::CODES_READ);
            }
            return $this->handleListCodes($ownerId, $query);
        }

        if ($method === 'GET' && $path === '/api/v1/events') {
            if (!ApiScopes::allows($scopes, ApiScopes::EVENTS_READ)) {
                return $this->insufficientScopeResponse(ApiScopes::EVENTS_READ);
            }
            return $this->handleListEvents($ownerId, $query);
        }

        return JsonResponse::error('ROUTE_NOT_FOUND', 'Integration API endpoint not found.', 404);
    }

    /**
     * @param array<string, mixed> $cred
     */
    private function handleMe(array $cred): JsonResponse
    {
        $ownerId = (int) $cred['ownerId'];
        $role = (string) $cred['role'];
        $settings = $this->auth->getSettings($ownerId);
        $limits = $this->users->resolveEffectiveLimits($ownerId, $role, $cred['quotaBytes'], $cred['maxActiveAddresses']);
        $domainScopes = $this->domains->listAccountDomainScopes($ownerId, $role);
        $effPolicy = $this->policies->getEffectivePolicy();
        $retention = is_array($effPolicy['retention'] ?? null) ? $effPolicy['retention'] : [];

        $usageStmt = $this->pdo->prepare('SELECT committed_bytes FROM owner_storage_usage_counters WHERE owner_id = :oid LIMIT 1');
        $usageStmt->execute(['oid' => $ownerId]);
        $usedBytes = (int) ($usageStmt->fetchColumn() ?: 0);

        $activeStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM mail_addresses WHERE owner_id = :oid AND status IN (\'active\', \'paused\') AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())'
        );
        $activeStmt->execute(['oid' => $ownerId]);
        $activeAddresses = (int) $activeStmt->fetchColumn();

        $selectable = $domainScopes['selectable'];
        $domNames = array_column($selectable, 'domain');
        $defaultDomain = $settings['defaultDomain'] ?? null;
        if (!is_string($defaultDomain) || !in_array($defaultDomain, $domNames, true)) {
            $defaultDomain = $selectable[0]['domain'] ?? null;
        }

        $maxAddresses = (int) ($limits['maxActiveAddresses'] ?? 0);
        $quotaBytes = (int) ($limits['quotaBytes'] ?? 0);

        return JsonResponse::ok([
            'apiVersion' => self::API_VERSION,
            'serverVersion' => AppVersion::VERSION,
            'minClientVersion' => self::MIN_COMPANION_VERSION,
            'account' => [
                'id' => $ownerId,
                'username' => $cred['username'],
                'role' => $role,
                'credentialType' => $cred['type'],
                'deviceName' => $cred['deviceName'],
                'scopes' => $cred['scopes'],
            ],
            'capabilities' => [
                'receiveOnly' => true,
                'canCreateAddress' => count($selectable) > 0 && ($maxAddresses <= 0 || $activeAddresses < $maxAddresses),
                'allowRandomAddressGeneration' => (bool) ($retention['allowRandomAddresses'] ?? $this->config->allowRandomAddressGeneration),
                'enabledTtlPresets' => $retention['enabledTtlPresets'] ?? ['10m', '1h', '24h', '7d', 'never'],
                'defaultTtlPreset' => (string) ($settings['defaultTtl'] ?? ($retention['defaultTtlPreset'] ?? $this->config->defaultTtlPreset->value)),
            ],
            'preferences' => [
                'locale' => $settings['locale'],
                'theme' => $settings['theme'],
                'defaultDomain' => $defaultDomain,
            ],
            'quotas' => [
                'storageUsedBytes' => $usedBytes,
                'storageQuotaBytes' => $quotaBytes > 0 ? $quotaBytes : null,
                'activeAddresses' => $activeAddresses,
                'maxActiveAddresses' => $maxAddresses > 0 ? $maxAddresses : null,
            ],
            'allowedDomainsCount' => count($selectable),
        ]);
    }

    /**
     * @param array<string, mixed> $cred
     */
    private function handleDomains(array $cred): JsonResponse
    {
        $ownerId = (int) $cred['ownerId'];
        $role = (string) $cred['role'];
        $domainScopes = $this->domains->listAccountDomainScopes($ownerId, $role);
        $limits = $this->users->resolveEffectiveLimits($ownerId, $role, $cred['quotaBytes'], $cred['maxActiveAddresses']);
        $maxActive = (int) ($limits['maxActiveAddresses'] ?? 0);

        $activeStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM mail_addresses WHERE owner_id = :oid AND status IN (\'active\', \'paused\') AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())'
        );
        $activeStmt->execute(['oid' => $ownerId]);
        $activeCount = (int) $activeStmt->fetchColumn();
        $canCreate = count($domainScopes['selectable']) > 0 && ($maxActive <= 0 || $activeCount < $maxActive);

        $domains = array_map(
            static fn (array $d): array => $d + ['canCreate' => $canCreate],
            $domainScopes['selectable']
        );

        return JsonResponse::ok([
            'domains' => $domains,
            'canCreate' => $canCreate,
            'activeAddresses' => $activeCount,
            'maxActiveAddresses' => $maxActive > 0 ? $maxActive : null,
        ]);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function handleListAddresses(int $ownerId, array $query): JsonResponse
    {
        $rawCol = $query['collectionId'] ?? ($query['collection_id'] ?? null);
        $colFilter = null;
        if ($rawCol === 'uncategorized') {
            $colFilter = 'uncategorized';
        } elseif ($rawCol !== null && $rawCol !== '') {
            if (!is_string($rawCol) || !ctype_digit($rawCol) || (int) $rawCol <= 0) {
                return JsonResponse::error('INVALID_INPUT', 'Invalid collectionId parameter.', 400);
            }
            $cid = (int) $rawCol;
            if ($this->collections->findOwned($ownerId, $cid) === null) {
                return JsonResponse::error('NOT_FOUND', 'Collection not found.', 404);
            }
            $colFilter = $cid;
        }

        $afterId = null;
        $cursorRaw = isset($query['cursor']) ? trim((string) $query['cursor']) : '';
        if ($cursorRaw !== '') {
            $decoded = $this->decodeCursor($cursorRaw, 'addr', $ownerId);
            if ($decoded === null) {
                return JsonResponse::error('INVALID_CURSOR', 'Invalid pagination cursor.', 400);
            }
            $afterId = $decoded;
        }

        $limit = $this->parseBoundedLimit($query['limit'] ?? null, 30, 50);
        if ($limit === null) {
            return JsonResponse::error('INVALID_INPUT', 'limit must be between 1 and 50.', 400);
        }

        $res = $this->addresses->listPaginatedForOwner($ownerId, [
            'q' => isset($query['q']) ? (string) $query['q'] : null,
            'domain' => isset($query['domain']) ? (string) $query['domain'] : null,
            'collectionId' => $colFilter,
            'status' => isset($query['status']) ? (string) $query['status'] : 'all',
            'afterId' => $afterId,
            'limit' => $limit,
        ]);

        return JsonResponse::ok([
            'addresses' => $res['items'],
            'hasMore' => $res['hasMore'],
            'nextCursor' => $res['nextAfterId'] !== null ? $this->encodeCursor('addr', $ownerId, $res['nextAfterId']) : null,
        ]);
    }

    /**
     * @param array<string, mixed> $cred
     * @param array<string, mixed> $body
     */
    private function handleCreateAddress(array $cred, array $body, string $clientIp, ?string $idempotencyKey): JsonResponse
    {
        $ownerId = (int) $cred['ownerId'];
        $role = (string) $cred['role'];

        $cleanKey = null;
        $bodyHash = null;
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $cleanKey = trim($idempotencyKey);
            if (strlen($cleanKey) > 128 || preg_match('/^[\x21-\x7E]+$/', $cleanKey) !== 1) {
                return JsonResponse::error('INVALID_IDEMPOTENCY_KEY', 'Idempotency-Key must be 1-128 visible ASCII characters.', 400);
            }
            $canonicalBody = [
                'random' => array_key_exists('random', $body) ? (bool) $body['random'] : true,
                'localPart' => isset($body['localPart']) ? (string) $body['localPart'] : null,
                'domain' => isset($body['domain']) ? (string) $body['domain'] : null,
                'siteDomain' => isset($body['siteDomain']) ? (string) $body['siteDomain'] : null,
                'ttlPreset' => isset($body['ttlPreset']) ? (string) $body['ttlPreset'] : null,
                'collectionId' => $body['collectionId'] ?? 'auto',
            ];
            $bodyHash = hash('sha256', json_encode($canonicalBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $existing = $this->tokens->findIdempotency($ownerId, 'create_address', $cleanKey, $bodyHash);
            if ($existing['hit']) {
                if (!empty($existing['conflict'])) {
                    return JsonResponse::error('IDEMPOTENCY_CONFLICT', 'Idempotency-Key was reused with a different request payload.', 409);
                }
                return JsonResponse::ok($existing['body'] ?? [], (int) ($existing['status'] ?? 201));
            }
        }

        $acctRl = $this->tokens->consumeRateLimit('v1_addr_create:' . $ownerId, 30, 60);
        if (!$acctRl['allowed']) {
            return $this->rateLimitedResponse($acctRl['retryAfterSeconds']);
        }

        $effectivePolicy = $this->policies->getEffectivePolicy();
        $retentionPolicy = is_array($effectivePolicy['retention'] ?? null) ? $effectivePolicy['retention'] : [];
        $defaultTtl = (string) ($retentionPolicy['defaultTtlPreset'] ?? $this->config->defaultTtlPreset->value);
        $allowRandom = array_key_exists('allowRandomAddresses', $retentionPolicy)
            ? (bool) $retentionPolicy['allowRandomAddresses']
            : $this->config->allowRandomAddressGeneration;

        $random = (bool) ($body['random'] ?? true);
        $localPart = isset($body['localPart']) ? (string) $body['localPart'] : null;
        $siteDomain = isset($body['siteDomain']) ? (string) $body['siteDomain'] : null;
        $ttlRaw = isset($body['ttlPreset']) && is_string($body['ttlPreset']) && trim($body['ttlPreset']) !== ''
            ? (string) $body['ttlPreset']
            : (string) ($this->auth->getSettings($ownerId)['defaultTtl'] ?? $defaultTtl);
        $requestedDomain = isset($body['domain']) && is_string($body['domain']) && trim($body['domain']) !== ''
            ? trim($body['domain'])
            : null;

        if ($random && !$allowRandom) {
            return JsonResponse::error('RANDOM_DISABLED', 'Random address generation is disabled by policy.', 403);
        }

        try {
            if ($requestedDomain === null) {
                $resolvedDefault = $this->domains->resolveDefaultSelectableDomain($ownerId, $role);
                if ($resolvedDefault === null) {
                    return JsonResponse::error('NO_ALLOWED_DOMAINS', 'No active mail domains are assigned to this account.', 403);
                }
                $requestedDomain = $resolvedDefault;
            }
            $domainInfo = $this->domains->assertCanUseDomainForCreate($ownerId, $role, $requestedDomain);

            $preset = TtlPreset::fromInput($ttlRaw);
            $enabledTtlPresets = is_array($retentionPolicy['enabledTtlPresets'] ?? null)
                ? $retentionPolicy['enabledTtlPresets']
                : ['10m', '1h', '24h', '7d', 'never'];
            if (!in_array($preset->value, $enabledTtlPresets, true)) {
                return JsonResponse::error('TTL_PRESET_DISABLED', sprintf('TTL preset "%s" is disabled by retention policy.', $preset->value), 422);
            }

            $randomLen = (int) ($retentionPolicy['randomLocalPartLength'] ?? 10);
            $extraReserved = is_array($retentionPolicy['extraReservedLocalParts'] ?? null) ? $retentionPolicy['extraReservedLocalParts'] : [];
            $limits = $this->users->resolveEffectiveLimits($ownerId, $role, $cred['quotaBytes'], $cred['maxActiveAddresses']);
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
            $this->auth->updateSettings($ownerId, ['defaultDomain' => $domainInfo['domain']]);

            $payload = [
                'address' => $created,
            ];
            if ($cleanKey !== null && $bodyHash !== null) {
                $this->tokens->storeIdempotency($ownerId, 'create_address', $cleanKey, $bodyHash, 201, $payload);
            }

            return JsonResponse::ok($payload, 201);
        } catch (InvalidArgumentException $e) {
            return JsonResponse::error('INVALID_ADDRESS_INPUT', $e->getMessage(), 422);
        } catch (RuntimeException $e) {
            return match ($e->getMessage()) {
                'DOMAIN_FORBIDDEN' => JsonResponse::error('DOMAIN_FORBIDDEN', 'You do not have permission to create addresses on this domain.', 403),
                'DOMAIN_NOT_ACTIVE' => JsonResponse::error('DOMAIN_NOT_ACTIVE', 'Selected domain is paused, archived, or pending activation.', 422),
                'ACCOUNT_PAUSED' => JsonResponse::error('AUTH_ACCOUNT_PAUSED', 'This account is suspended.', 403),
                'COLLECTION_NOT_FOUND' => JsonResponse::error('NOT_FOUND', 'Selected collection not found.', 404),
                'ADDRESS_CONFLICT' => JsonResponse::error('ADDRESS_CONFLICT', 'This address already exists or is reserved by tombstone history.', 409),
                'MAX_ACTIVE_ADDRESSES_REACHED' => JsonResponse::error('MAX_ACTIVE_ADDRESSES_REACHED', 'Maximum active mailbox limit reached for this account.', 422),
                default => throw $e,
            };
        }
    }

    /**
     * @param array<string, mixed> $query
     */
    private function handleListMessages(int $ownerId, array $query): JsonResponse
    {
        $addressId = $this->parseOptionalOwnedAddressId($ownerId, $query['addressId'] ?? ($query['address_id'] ?? null));
        if ($addressId === false) {
            return JsonResponse::error('NOT_FOUND', 'Address not found.', 404);
        }
        if ($addressId === -1) {
            return JsonResponse::error('INVALID_INPUT', 'addressId must be a positive integer.', 400);
        }

        $afterId = null;
        $cursorRaw = isset($query['cursor']) ? trim((string) $query['cursor']) : '';
        if ($cursorRaw !== '') {
            $decoded = $this->decodeCursor($cursorRaw, 'msg', $ownerId);
            if ($decoded === null) {
                return JsonResponse::error('INVALID_CURSOR', 'Invalid pagination cursor.', 400);
            }
            $afterId = $decoded;
        }

        $limit = $this->parseBoundedLimit($query['limit'] ?? null, 20, 50);
        if ($limit === null) {
            return JsonResponse::error('INVALID_INPUT', 'limit must be between 1 and 50.', 400);
        }

        $unreadRaw = (string) ($query['unreadOnly'] ?? ($query['unread'] ?? ''));
        $unreadOnly = in_array(strtolower($unreadRaw), ['1', 'true', 'yes'], true);

        $res = $this->messages->listMetadataCursorForOwner($ownerId, [
            'addressId' => $addressId,
            'unreadOnly' => $unreadOnly,
            'afterId' => $afterId,
            'limit' => $limit,
        ]);

        return JsonResponse::ok([
            'messages' => $res['items'],
            'unreadTotal' => $res['unreadTotal'],
            'hasMore' => $res['hasMore'],
            'nextCursor' => $res['nextAfterId'] !== null ? $this->encodeCursor('msg', $ownerId, $res['nextAfterId']) : null,
        ]);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function handleListCodes(int $ownerId, array $query): JsonResponse
    {
        $addressId = $this->parseOptionalOwnedAddressId($ownerId, $query['addressId'] ?? ($query['address_id'] ?? null));
        if ($addressId === false) {
            return JsonResponse::error('NOT_FOUND', 'Address not found.', 404);
        }
        if ($addressId === -1) {
            return JsonResponse::error('INVALID_INPUT', 'addressId must be a positive integer.', 400);
        }

        $limit = $this->parseBoundedLimit($query['limit'] ?? null, 10, 30);
        if ($limit === null) {
            return JsonResponse::error('INVALID_INPUT', 'limit must be between 1 and 30.', 400);
        }

        $unreadRaw = (string) ($query['unreadOnly'] ?? ($query['unread'] ?? ''));
        $unreadOnly = in_array(strtolower($unreadRaw), ['1', 'true', 'yes'], true);

        $codes = $this->messages->listCodesForOwner($ownerId, $addressId, $unreadOnly, $limit);
        return JsonResponse::ok([
            'codes' => $codes,
            'readSideEffects' => false,
            'spamExcluded' => true,
        ]);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function handleListEvents(int $ownerId, array $query): JsonResponse
    {
        $sinceRaw = isset($query['since']) ? trim((string) $query['since']) : '';
        $sinceMsgId = null;
        if ($sinceRaw !== '') {
            $decoded = $this->decodeCursor($sinceRaw, 'evt', $ownerId);
            if ($decoded === null) {
                return JsonResponse::error('INVALID_CURSOR', 'Invalid event stream cursor.', 400);
            }
            $sinceMsgId = $decoded;
        }

        $limit = $this->parseBoundedLimit($query['limit'] ?? null, 25, 50);
        if ($limit === null) {
            return JsonResponse::error('INVALID_INPUT', 'limit must be between 1 and 50.', 400);
        }

        $stream = $this->messages->listEventsForOwner($ownerId, $sinceMsgId, $limit);
        $nextCursor = $this->encodeCursor('evt', $ownerId, $stream['cursorId']);

        return JsonResponse::ok([
            'cursor' => $nextCursor,
            'baseline' => $stream['baseline'],
            'resyncRequired' => $stream['resyncRequired'],
            'hasMore' => $stream['hasMore'],
            'unreadCount' => $stream['unreadCount'],
            'latestOtp' => $stream['latestOtp'],
            'events' => $stream['events'],
        ]);
    }

    /**
     * @return array{id: null, slugKey: string, name: string, addressCount: int, unreadCount: int}
     */
    private function getUncategorizedStats(int $ownerId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                COUNT(DISTINCT CASE WHEN a.collection_id IS NULL AND a.status <> \'deleted\' THEN a.id END) AS addr_count,
                COALESCE((
                    SELECT COUNT(*)
                    FROM messages m
                    INNER JOIN mail_addresses a2 ON a2.id = m.address_id
                    WHERE a2.owner_id = :oid1 AND a2.collection_id IS NULL AND m.is_read = 0 AND m.is_spam = 0
                ), 0) AS unread_count
             FROM mail_addresses a
             WHERE a.owner_id = :oid2'
        );
        $stmt->execute(['oid1' => $ownerId, 'oid2' => $ownerId]);
        $row = $stmt->fetch() ?: [];

        return [
            'id' => null,
            'slugKey' => 'uncategorized',
            'name' => 'Uncategorized',
            'addressCount' => (int) ($row['addr_count'] ?? 0),
            'unreadCount' => (int) ($row['unread_count'] ?? 0),
        ];
    }

    /**
     * @return int|null|false -1 = invalid format, false = not owned/not found, null = omitted, int = valid owned ID
     */
    private function parseOptionalOwnedAddressId(int $ownerId, mixed $raw): int|null|false
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $str = is_string($raw) ? trim($raw) : (is_int($raw) ? (string) $raw : '');
        if ($str === '' || !ctype_digit($str) || (int) $str <= 0) {
            return -1;
        }
        $id = (int) $str;
        if ($this->addresses->findOwned($ownerId, $id) === null) {
            return false;
        }
        return $id;
    }

    private function parseBoundedLimit(mixed $raw, int $default, int $max): ?int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        $str = is_string($raw) ? trim($raw) : (is_int($raw) ? (string) $raw : '');
        if ($str === '' || !ctype_digit($str)) {
            return null;
        }
        $val = (int) $str;
        if ($val < 1 || $val > $max) {
            return null;
        }
        return $val;
    }

    private function encodeCursor(string $kind, int $ownerId, int $lastId): string
    {
        $payload = $kind . ':' . $ownerId . ':' . max(0, $lastId);
        $sig = substr(hash_hmac('sha256', $payload, $this->config->appSecret), 0, 20);
        return $payload . ':' . $sig;
    }

    private function decodeCursor(string $cursor, string $expectedKind, int $expectedOwnerId): ?int
    {
        $parts = explode(':', trim($cursor));
        if (count($parts) !== 4) {
            return null;
        }
        [$kind, $oidStr, $idStr, $sig] = $parts;
        if ($kind !== $expectedKind || !ctype_digit($oidStr) || !ctype_digit($idStr) || (int) $oidStr !== $expectedOwnerId) {
            return null;
        }
        $payload = $kind . ':' . $oidStr . ':' . $idStr;
        $expectedSig = substr(hash_hmac('sha256', $payload, $this->config->appSecret), 0, 20);
        if (!hash_equals($expectedSig, $sig)) {
            return null;
        }
        return (int) $idStr;
    }

    private function extractBearerToken(?string $header): ?string
    {
        if ($header === null || trim($header) === '') {
            return null;
        }
        if (preg_match('/^\s*Bearer\s+([^\s]+)\s*$/i', $header, $m) !== 1) {
            return null;
        }
        return $m[1];
    }

    private function insufficientScopeResponse(string $requiredScope): JsonResponse
    {
        return JsonResponse::error(
            'INSUFFICIENT_SCOPE',
            sprintf('Required API scope "%s" is not granted to this credential.', $requiredScope),
            403
        );
    }

    private function rateLimitedResponse(int $retryAfterSeconds): JsonResponse
    {
        $secs = max(1, $retryAfterSeconds);
        return new JsonResponse(
            429,
            [
                'error' => [
                    'code' => 'RATE_LIMITED',
                    'message' => 'Rate limit exceeded. Retry after the indicated interval.',
                ],
                'retryAfterSeconds' => $secs,
            ],
            ['Retry-After' => (string) $secs]
        );
    }
}
