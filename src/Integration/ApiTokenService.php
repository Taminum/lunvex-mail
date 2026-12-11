<?php

declare(strict_types=1);

namespace LunvexMail\Integration;

use InvalidArgumentException;
use LunvexMail\Admin\AuditLogService;
use LunvexMail\Admin\EventLogger;
use LunvexMail\Auth\OwnerAuthService;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Manages device pairing flows, short-lived device access tokens, rotating refresh tokens
 * with replay detection, Personal API Tokens (PATs), scoped rate limiting, and API idempotency.
 */
final class ApiTokenService
{
    public const PAIRING_TTL_SECONDS = 600;       // 10 minutes
    public const PAIRING_MAX_POLL_ATTEMPTS = 60;
    public const ACCESS_TTL_SECONDS = 900;        // 15 minutes
    public const REFRESH_INACTIVITY_DAYS = 30;
    public const REFRESH_ABSOLUTE_DAYS = 90;
    public const PAT_DEFAULT_DAYS = 30;
    public const PAT_MAX_DAYS = 90;
    public const IDEMPOTENCY_TTL_SECONDS = 86400; // 24 hours

    public const PREFIX_PAIR_FLOW = 'lvx_pf_';
    public const PREFIX_ACCESS = 'lvx_acc_';
    public const PREFIX_REFRESH = 'lvx_ref_';
    public const PREFIX_PAT = 'lvx_pat_';

    private const USER_CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** @var list<string> */
    public const BROWSER_FAMILIES = ['firefox', 'chromium', 'chrome', 'edge', 'brave', 'vivaldi', 'other'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly OwnerAuthService $auth,
        private readonly ?AuditLogService $audit = null,
        private readonly ?EventLogger $events = null,
    ) {
    }

    /**
     * Starts an OAuth-style device pairing flow using a caller-supplied 256-bit challenge.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function startPairing(array $input, string $clientIp = '0.0.0.0'): array
    {
        $clientName = $this->sanitizeLabel((string) ($input['clientName'] ?? 'Lunvex Mail Companion'), 80);
        if ($clientName === '') {
            throw new InvalidArgumentException('clientName is required.');
        }

        $browserFamily = strtolower(trim((string) ($input['browserFamily'] ?? 'other')));
        if (!in_array($browserFamily, self::BROWSER_FAMILIES, true)) {
            $browserFamily = 'other';
        }

        $clientVersion = $this->sanitizeVersion((string) ($input['clientVersion'] ?? '1.0.0'));
        $rawScopes = is_array($input['scopes'] ?? null) ? $input['scopes'] : ApiScopes::COMPANION_SCOPES;
        $scopes = ApiScopes::normalize($rawScopes);

        $challengeHex = $this->normalizeCodeChallenge((string) ($input['codeChallenge'] ?? ''));

        $flowToken = self::PREFIX_PAIR_FLOW . bin2hex(random_bytes(32));
        $flowTokenHash = $this->hashToken($flowToken);

        $userCode = $this->generateUserCode();
        $userCodeHash = $this->hashUserCode($userCode);

        $this->pdo->prepare('DELETE FROM api_pairing_flows WHERE expires_at < UTC_TIMESTAMP() AND status = \'pending\'')->execute();

        $stmt = $this->pdo->prepare(
            'INSERT INTO api_pairing_flows (
                flow_token_hash, user_code_hash, code_challenge, client_name, browser_family, client_version,
                requested_scopes_json, status, created_ip, expires_at, created_at
             ) VALUES (
                :fth, :uch, :cc, :cname, :bfam, :cver,
                :scopes, \'pending\', :ip, DATE_ADD(UTC_TIMESTAMP(), INTERVAL :ttl SECOND), UTC_TIMESTAMP()
             )'
        );
        $stmt->execute([
            'fth' => $flowTokenHash,
            'uch' => $userCodeHash,
            'cc' => $challengeHex,
            'cname' => $clientName,
            'bfam' => $browserFamily,
            'cver' => $clientVersion,
            'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),
            'ip' => mb_substr($clientIp, 0, 64),
            'ttl' => self::PAIRING_TTL_SECONDS,
        ]);

        $this->events?->log(
            EventLogger::CHANNEL_AUTH,
            EventLogger::SEVERITY_INFO,
            'API_PAIR_STARTED',
            sprintf('Browser pairing requested for %s (%s %s).', $clientName, $browserFamily, $clientVersion),
            ['browserFamily' => $browserFamily, 'clientVersion' => $clientVersion, 'clientIp' => $clientIp]
        );

        return [
            'flowToken' => $flowToken,
            'userCode' => $userCode,
            'expiresInSeconds' => self::PAIRING_TTL_SECONDS,
            'pollIntervalSeconds' => 2,
            'scopes' => $scopes,
            'verificationHash' => '#pair?code=' . rawurlencode($userCode),
        ];
    }

    /**
     * Looks up a pending pairing flow by human verification code for authenticated web approval UI.
     *
     * @return array<string, mixed>|null
     */
    public function getPairingForWebApproval(string $rawUserCode): ?array
    {
        $normalized = $this->normalizeUserCode($rawUserCode);
        if ($normalized === null) {
            return null;
        }
        $codeHash = $this->hashUserCode($normalized);

        $stmt = $this->pdo->prepare(
            'SELECT id, client_name, browser_family, client_version, requested_scopes_json, status, expires_at, created_at,
                    (expires_at <= UTC_TIMESTAMP()) AS is_expired
             FROM api_pairing_flows
             WHERE user_code_hash = :uch
             LIMIT 1'
        );
        $stmt->execute(['uch' => $codeHash]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }

        $status = (string) $row['status'];
        if ($status === 'pending' && (int) ($row['is_expired'] ?? 0) === 1) {
            $status = 'expired';
        }
        if ($status !== 'pending') {
            return [
                'flowId' => (int) $row['id'],
                'userCode' => $this->formatUserCode($normalized),
                'clientName' => (string) $row['client_name'],
                'browserFamily' => (string) $row['browser_family'],
                'clientVersion' => (string) $row['client_version'],
                'scopes' => [],
                'status' => $status,
                'expiresAtUtc' => $this->formatUtc((string) $row['expires_at']),
            ];
        }

        $scopes = json_decode((string) ($row['requested_scopes_json'] ?? '[]'), true);
        return [
            'flowId' => (int) $row['id'],
            'userCode' => $this->formatUserCode($normalized),
            'clientName' => (string) $row['client_name'],
            'browserFamily' => (string) $row['browser_family'],
            'clientVersion' => (string) $row['client_version'],
            'scopes' => is_array($scopes) ? array_values(array_map('strval', $scopes)) : [],
            'status' => $status,
            'expiresAtUtc' => $this->formatUtc((string) $row['expires_at']),
        ];
    }

    /**
     * Explicitly approves a pending device pairing flow after CSRF-verified user confirmation.
     *
     * @return array<string, mixed>
     */
    public function approvePairing(int $ownerId, string $rawUserCode, string $clientIp = '0.0.0.0'): array
    {
        $normalized = $this->normalizeUserCode($rawUserCode);
        if ($normalized === null) {
            throw new InvalidArgumentException('Invalid pairing verification code format.');
        }
        $codeHash = $this->hashUserCode($normalized);

        $this->pdo->beginTransaction();
        try {
            $ownerStmt = $this->pdo->prepare('SELECT id, username, status FROM owners WHERE id = :id LIMIT 1 FOR UPDATE');
            $ownerStmt->execute(['id' => $ownerId]);
            $owner = $ownerStmt->fetch();
            if (!is_array($owner) || (string) ($owner['status'] ?? OwnerAuthService::STATUS_ACTIVE) !== OwnerAuthService::STATUS_ACTIVE) {
                throw new RuntimeException('AUTH_ACCOUNT_PAUSED');
            }

            $stmt = $this->pdo->prepare(
                'SELECT id, client_name, browser_family, client_version, requested_scopes_json, status,
                        (expires_at <= UTC_TIMESTAMP()) AS is_expired
                 FROM api_pairing_flows
                 WHERE user_code_hash = :uch
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->execute(['uch' => $codeHash]);
            $row = $stmt->fetch();
            if (!is_array($row)) {
                throw new RuntimeException('PAIRING_NOT_FOUND');
            }

            $status = (string) $row['status'];
            if ($status === 'pending' && (int) ($row['is_expired'] ?? 0) === 1) {
                $this->pdo->prepare('UPDATE api_pairing_flows SET status = \'expired\' WHERE id = :id')->execute(['id' => (int) $row['id']]);
                $this->pdo->commit();
                throw new RuntimeException('PAIRING_EXPIRED');
            }
            if ($status !== 'pending') {
                throw new RuntimeException('PAIRING_NOT_PENDING');
            }

            $scopes = json_decode((string) ($row['requested_scopes_json'] ?? '[]'), true);
            $scopesList = ApiScopes::normalize(is_array($scopes) ? $scopes : ApiScopes::COMPANION_SCOPES);

            $upd = $this->pdo->prepare(
                'UPDATE api_pairing_flows
                 SET status = \'approved\',
                     owner_id = :oid,
                     approved_scopes_json = :scopes,
                     approved_at = UTC_TIMESTAMP()
                 WHERE id = :id AND status = \'pending\''
            );
            $upd->execute([
                'oid' => $ownerId,
                'scopes' => json_encode($scopesList, JSON_THROW_ON_ERROR),
                'id' => (int) $row['id'],
            ]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException('PAIRING_NOT_PENDING');
            }

            $this->audit?->record($ownerId, 'api.pair_approve', 'api_pairing_flow', (string) $row['id'], null, [
                'clientName' => (string) $row['client_name'],
                'browserFamily' => (string) $row['browser_family'],
                'clientVersion' => (string) $row['client_version'],
                'scopes' => $scopesList,
            ], $clientIp);

            $this->pdo->commit();

            $this->events?->log(
                EventLogger::CHANNEL_AUTH,
                EventLogger::SEVERITY_INFO,
                'API_PAIR_APPROVED',
                sprintf('User "%s" approved browser connection for %s.', (string) $owner['username'], (string) $row['client_name']),
                ['ownerId' => $ownerId, 'flowId' => (int) $row['id'], 'browserFamily' => (string) $row['browser_family']]
            );

            return [
                'approved' => true,
                'flowId' => (int) $row['id'],
                'clientName' => (string) $row['client_name'],
                'browserFamily' => (string) $row['browser_family'],
                'scopes' => $scopesList,
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function denyPairing(int $ownerId, string $rawUserCode, string $clientIp = '0.0.0.0'): void
    {
        $normalized = $this->normalizeUserCode($rawUserCode);
        if ($normalized === null) {
            throw new InvalidArgumentException('Invalid pairing verification code format.');
        }
        $codeHash = $this->hashUserCode($normalized);

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT id, client_name, browser_family, status FROM api_pairing_flows WHERE user_code_hash = :uch LIMIT 1 FOR UPDATE'
            );
            $stmt->execute(['uch' => $codeHash]);
            $row = $stmt->fetch();
            if (!is_array($row)) {
                throw new RuntimeException('PAIRING_NOT_FOUND');
            }
            if ((string) $row['status'] !== 'pending') {
                throw new RuntimeException('PAIRING_NOT_PENDING');
            }

            $this->pdo->prepare(
                'UPDATE api_pairing_flows SET status = \'denied\', owner_id = :oid WHERE id = :id AND status = \'pending\''
            )->execute(['oid' => $ownerId, 'id' => (int) $row['id']]);

            $this->audit?->record($ownerId, 'api.pair_deny', 'api_pairing_flow', (string) $row['id'], null, [
                'clientName' => (string) $row['client_name'],
                'browserFamily' => (string) $row['browser_family'],
            ], $clientIp);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $this->events?->log(
            EventLogger::CHANNEL_AUTH,
            EventLogger::SEVERITY_WARNING,
            'API_PAIR_DENIED',
            'Browser extension pairing request was denied.',
            ['ownerId' => $ownerId, 'clientIp' => $clientIp]
        );
    }

    /**
     * Polled by the extension background context; exchanges an approved flow once for device tokens.
     *
     * @return array<string, mixed>
     */
    public function pollPairing(string $flowToken, string $codeVerifier, string $clientIp = '0.0.0.0'): array
    {
        if (!str_starts_with($flowToken, self::PREFIX_PAIR_FLOW) || strlen($flowToken) < 40) {
            throw new RuntimeException('PAIRING_INVALID');
        }
        if (strlen($codeVerifier) < 32 || strlen($codeVerifier) > 256) {
            throw new RuntimeException('PAIRING_VERIFIER_INVALID');
        }

        $flowTokenHash = $this->hashToken($flowToken);
        $verifierChallengeHex = hash('sha256', $codeVerifier);

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT *, (expires_at <= UTC_TIMESTAMP()) AS is_expired
                 FROM api_pairing_flows
                 WHERE flow_token_hash = :fth
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->execute(['fth' => $flowTokenHash]);
            $row = $stmt->fetch();
            if (!is_array($row)) {
                throw new RuntimeException('PAIRING_INVALID');
            }

            if (!hash_equals((string) $row['code_challenge'], $verifierChallengeHex)) {
                $this->pdo->prepare(
                    'UPDATE api_pairing_flows SET poll_attempts = poll_attempts + 1, last_polled_at = UTC_TIMESTAMP() WHERE id = :id'
                )->execute(['id' => (int) $row['id']]);
                $this->pdo->commit();
                $this->events?->log(
                    EventLogger::CHANNEL_AUTH,
                    EventLogger::SEVERITY_WARNING,
                    'API_PAIR_VERIFIER_MISMATCH',
                    'Rejected pairing poll with invalid code verifier.',
                    ['flowId' => (int) $row['id'], 'clientIp' => $clientIp]
                );
                throw new RuntimeException('PAIRING_VERIFIER_INVALID');
            }

            $attempts = (int) $row['poll_attempts'] + 1;
            $status = (string) $row['status'];
            $isExpired = (int) ($row['is_expired'] ?? 0) === 1;

            if ($status === 'consumed') {
                $this->pdo->commit();
                throw new RuntimeException('PAIRING_ALREADY_CONSUMED');
            }
            if ($status === 'denied') {
                $this->pdo->commit();
                throw new RuntimeException('PAIRING_DENIED');
            }
            if ($status === 'expired' || $isExpired || $attempts > self::PAIRING_MAX_POLL_ATTEMPTS) {
                $this->pdo->prepare(
                    'UPDATE api_pairing_flows SET status = \'expired\', poll_attempts = :att, last_polled_at = UTC_TIMESTAMP() WHERE id = :id'
                )->execute(['att' => $attempts, 'id' => (int) $row['id']]);
                $this->pdo->commit();
                throw new RuntimeException('PAIRING_EXPIRED');
            }

            if ($status === 'pending') {
                $this->pdo->prepare(
                    'UPDATE api_pairing_flows SET poll_attempts = :att, last_polled_at = UTC_TIMESTAMP() WHERE id = :id'
                )->execute(['att' => $attempts, 'id' => (int) $row['id']]);
                $this->pdo->commit();
                return ['status' => 'pending'];
            }

            if ($status !== 'approved' || $row['owner_id'] === null) {
                $this->pdo->commit();
                throw new RuntimeException('PAIRING_INVALID');
            }

            $ownerId = (int) $row['owner_id'];
            $ownerStmt = $this->pdo->prepare('SELECT id, username, role, status FROM owners WHERE id = :id LIMIT 1 FOR UPDATE');
            $ownerStmt->execute(['id' => $ownerId]);
            $owner = $ownerStmt->fetch();
            if (!is_array($owner) || (string) ($owner['status'] ?? OwnerAuthService::STATUS_ACTIVE) !== OwnerAuthService::STATUS_ACTIVE) {
                $this->pdo->prepare('UPDATE api_pairing_flows SET status = \'denied\' WHERE id = :id')->execute(['id' => (int) $row['id']]);
                $this->pdo->commit();
                throw new RuntimeException('AUTH_ACCOUNT_PAUSED');
            }

            $scopesRaw = json_decode((string) ($row['approved_scopes_json'] ?? $row['requested_scopes_json']), true);
            $scopes = ApiScopes::normalize(is_array($scopesRaw) ? $scopesRaw : ApiScopes::COMPANION_SCOPES);
            $epoch = $this->auth->getOwnerAuthEpoch($ownerId);

            $accessToken = self::PREFIX_ACCESS . bin2hex(random_bytes(32));
            $refreshToken = self::PREFIX_REFRESH . bin2hex(random_bytes(32));

            $ins = $this->pdo->prepare(
                'INSERT INTO api_devices (
                    owner_id, device_name, browser_family, client_version, scopes_json, auth_epoch,
                    access_token_hash, access_expires_at,
                    refresh_token_hash, refresh_prev_hash, refresh_generation,
                    refresh_expires_at, absolute_expires_at,
                    status, last_seen_at, last_ip, created_at
                 ) VALUES (
                    :oid, :dname, :bfam, :cver, :scopes, :epoch,
                    :ahash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL :asec SECOND),
                    :rhash, NULL, 1,
                    DATE_ADD(UTC_TIMESTAMP(), INTERVAL :rdays DAY), DATE_ADD(UTC_TIMESTAMP(), INTERVAL :adays DAY),
                    \'active\', UTC_TIMESTAMP(), :ip, UTC_TIMESTAMP()
                 )'
            );
            $ins->execute([
                'oid' => $ownerId,
                'dname' => (string) $row['client_name'],
                'bfam' => (string) $row['browser_family'],
                'cver' => (string) $row['client_version'],
                'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),
                'epoch' => $epoch,
                'ahash' => $this->hashToken($accessToken),
                'asec' => self::ACCESS_TTL_SECONDS,
                'rhash' => $this->hashToken($refreshToken),
                'rdays' => self::REFRESH_INACTIVITY_DAYS,
                'adays' => self::REFRESH_ABSOLUTE_DAYS,
                'ip' => mb_substr($clientIp, 0, 64),
            ]);
            $deviceId = (int) $this->pdo->lastInsertId();

            $mark = $this->pdo->prepare(
                'UPDATE api_pairing_flows
                 SET status = \'consumed\',
                     device_id = :did,
                     poll_attempts = :att,
                     last_polled_at = UTC_TIMESTAMP(),
                     consumed_at = UTC_TIMESTAMP()
                 WHERE id = :id AND status = \'approved\''
            );
            $mark->execute(['did' => $deviceId, 'att' => $attempts, 'id' => (int) $row['id']]);
            if ($mark->rowCount() !== 1) {
                throw new RuntimeException('PAIRING_ALREADY_CONSUMED');
            }

            $devStmt = $this->pdo->prepare('SELECT access_expires_at, refresh_expires_at, absolute_expires_at, created_at FROM api_devices WHERE id = :id LIMIT 1');
            $devStmt->execute(['id' => $deviceId]);
            $devTimes = $devStmt->fetch() ?: [];

            $this->audit?->record($ownerId, 'api.device_paired', 'api_device', (string) $deviceId, null, [
                'deviceName' => (string) $row['client_name'],
                'browserFamily' => (string) $row['browser_family'],
                'clientVersion' => (string) $row['client_version'],
                'scopes' => $scopes,
            ], $clientIp);

            $this->pdo->commit();

            $this->events?->log(
                EventLogger::CHANNEL_AUTH,
                EventLogger::SEVERITY_INFO,
                'API_DEVICE_PAIRED',
                sprintf('Device #%d (%s) paired to account "%s".', $deviceId, (string) $row['client_name'], (string) $owner['username']),
                ['ownerId' => $ownerId, 'deviceId' => $deviceId, 'browserFamily' => (string) $row['browser_family']]
            );

            return [
                'status' => 'approved',
                'tokenType' => 'Bearer',
                'accessToken' => $accessToken,
                'refreshToken' => $refreshToken,
                'expiresInSeconds' => self::ACCESS_TTL_SECONDS,
                'accessExpiresAtUtc' => isset($devTimes['access_expires_at']) ? $this->formatUtc((string) $devTimes['access_expires_at']) : null,
                'refreshExpiresAtUtc' => isset($devTimes['refresh_expires_at']) ? $this->formatUtc((string) $devTimes['refresh_expires_at']) : null,
                'absoluteExpiresAtUtc' => isset($devTimes['absolute_expires_at']) ? $this->formatUtc((string) $devTimes['absolute_expires_at']) : null,
                'scopes' => $scopes,
                'device' => [
                    'id' => $deviceId,
                    'deviceName' => (string) $row['client_name'],
                    'browserFamily' => (string) $row['browser_family'],
                    'clientVersion' => (string) $row['client_version'],
                    'username' => (string) $owner['username'],
                    'role' => (string) ($owner['role'] ?? OwnerAuthService::ROLE_OWNER),
                ],
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Atomically rotates device access + refresh tokens with replay detection.
     *
     * @return array<string, mixed>
     */
    public function refreshDeviceToken(string $refreshToken, string $clientIp = '0.0.0.0'): array
    {
        if (!str_starts_with($refreshToken, self::PREFIX_REFRESH) || strlen($refreshToken) < 40) {
            throw new RuntimeException('TOKEN_INVALID');
        }
        $hash = $this->hashToken($refreshToken);

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT d.*, o.username, o.role, o.status AS owner_status,
                        (d.refresh_expires_at <= UTC_TIMESTAMP()) AS is_refresh_expired,
                        (d.absolute_expires_at <= UTC_TIMESTAMP()) AS is_abs_expired
                 FROM api_devices d
                 INNER JOIN owners o ON o.id = d.owner_id
                 WHERE d.refresh_token_hash = :h1 OR d.refresh_prev_hash = :h2
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->execute(['h1' => $hash, 'h2' => $hash]);
            $row = $stmt->fetch();
            if (!is_array($row)) {
                $this->pdo->commit();
                throw new RuntimeException('TOKEN_INVALID');
            }

            $deviceId = (int) $row['id'];
            $ownerId = (int) $row['owner_id'];

            // Replay detection: presenting an already-rotated previous refresh token revokes the device immediately
            if (is_string($row['refresh_prev_hash']) && $row['refresh_prev_hash'] !== '' && hash_equals($row['refresh_prev_hash'], $hash)) {
                $this->pdo->prepare(
                    'UPDATE api_devices SET status = \'revoked\', revoked_at = COALESCE(revoked_at, UTC_TIMESTAMP()), revoked_reason = \'refresh_replay_detected\' WHERE id = :id'
                )->execute(['id' => $deviceId]);
                $this->audit?->record($ownerId, 'api.refresh_replay', 'api_device', (string) $deviceId, null, [
                    'deviceName' => (string) $row['device_name'],
                    'generation' => (int) $row['refresh_generation'],
                ], $clientIp);
                $this->pdo->commit();
                $this->events?->log(
                    EventLogger::CHANNEL_AUTH,
                    EventLogger::SEVERITY_WARNING,
                    'API_REFRESH_REPLAY',
                    sprintf('Detected rotated refresh token replay on device #%d; device revoked.', $deviceId),
                    ['ownerId' => $ownerId, 'deviceId' => $deviceId, 'clientIp' => $clientIp]
                );
                throw new RuntimeException('REFRESH_REPLAY_DETECTED');
            }

            if ((string) $row['status'] !== 'active') {
                $this->pdo->commit();
                throw new RuntimeException('TOKEN_REVOKED');
            }

            if ((string) ($row['owner_status'] ?? OwnerAuthService::STATUS_ACTIVE) !== OwnerAuthService::STATUS_ACTIVE) {
                $this->pdo->commit();
                throw new RuntimeException('AUTH_ACCOUNT_PAUSED');
            }

            $currentEpoch = $this->auth->getOwnerAuthEpoch($ownerId);
            if ((int) $row['auth_epoch'] < $currentEpoch) {
                $this->pdo->prepare(
                    'UPDATE api_devices SET status = \'revoked\', revoked_at = UTC_TIMESTAMP(), revoked_reason = \'session_epoch_revoked\' WHERE id = :id'
                )->execute(['id' => $deviceId]);
                $this->pdo->commit();
                throw new RuntimeException('TOKEN_REVOKED');
            }

            if ((int) ($row['is_refresh_expired'] ?? 0) === 1 || (int) ($row['is_abs_expired'] ?? 0) === 1) {
                $this->pdo->prepare(
                    'UPDATE api_devices SET status = \'revoked\', revoked_at = UTC_TIMESTAMP(), revoked_reason = \'refresh_expired\' WHERE id = :id'
                )->execute(['id' => $deviceId]);
                $this->pdo->commit();
                throw new RuntimeException('TOKEN_EXPIRED');
            }

            $newAccess = self::PREFIX_ACCESS . bin2hex(random_bytes(32));
            $newRefresh = self::PREFIX_REFRESH . bin2hex(random_bytes(32));
            $nextGen = (int) $row['refresh_generation'] + 1;

            $upd = $this->pdo->prepare(
                'UPDATE api_devices
                 SET access_token_hash = :ahash,
                     access_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL :asec SECOND),
                     refresh_prev_hash = :prev,
                     refresh_token_hash = :rhash,
                     refresh_generation = :gen,
                     refresh_expires_at = LEAST(absolute_expires_at, DATE_ADD(UTC_TIMESTAMP(), INTERVAL :rdays DAY)),
                     last_seen_at = UTC_TIMESTAMP(),
                     last_ip = :ip
                 WHERE id = :id AND status = \'active\' AND refresh_token_hash = :cur'
            );
            $upd->execute([
                'ahash' => $this->hashToken($newAccess),
                'asec' => self::ACCESS_TTL_SECONDS,
                'prev' => (string) $row['refresh_token_hash'],
                'rhash' => $this->hashToken($newRefresh),
                'gen' => $nextGen,
                'rdays' => self::REFRESH_INACTIVITY_DAYS,
                'ip' => mb_substr($clientIp, 0, 64),
                'id' => $deviceId,
                'cur' => (string) $row['refresh_token_hash'],
            ]);

            $timesStmt = $this->pdo->prepare('SELECT access_expires_at, refresh_expires_at, absolute_expires_at FROM api_devices WHERE id = :id LIMIT 1');
            $timesStmt->execute(['id' => $deviceId]);
            $times = $timesStmt->fetch() ?: [];

            $this->pdo->commit();

            $scopesRaw = json_decode((string) ($row['scopes_json'] ?? '[]'), true);
            $scopes = is_array($scopesRaw) ? array_values(array_map('strval', $scopesRaw)) : [];

            return [
                'tokenType' => 'Bearer',
                'accessToken' => $newAccess,
                'refreshToken' => $newRefresh,
                'expiresInSeconds' => self::ACCESS_TTL_SECONDS,
                'accessExpiresAtUtc' => isset($times['access_expires_at']) ? $this->formatUtc((string) $times['access_expires_at']) : null,
                'refreshExpiresAtUtc' => isset($times['refresh_expires_at']) ? $this->formatUtc((string) $times['refresh_expires_at']) : null,
                'absoluteExpiresAtUtc' => isset($times['absolute_expires_at']) ? $this->formatUtc((string) $times['absolute_expires_at']) : null,
                'scopes' => $scopes,
                'deviceId' => $deviceId,
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Validates a Bearer credential (short-lived device access token or explicit PAT) against DB state,
     * expiry, owner status, and current auth_epoch. Never accepts refresh or pairing tokens.
     *
     * @return array{
     *   type: string,
     *   credentialId: int,
     *   ownerId: int,
     *   username: string,
     *   role: string,
     *   quotaBytes: int|null,
     *   maxActiveAddresses: int|null,
     *   scopes: list<string>,
     *   deviceName: string|null
     * }
     */
    public function authenticateBearer(string $bearerToken, string $clientIp = '0.0.0.0'): array
    {
        if (str_starts_with($bearerToken, self::PREFIX_ACCESS) && strlen($bearerToken) >= 40) {
            return $this->authenticateDeviceAccess($bearerToken, $clientIp);
        }
        if (str_starts_with($bearerToken, self::PREFIX_PAT) && strlen($bearerToken) >= 40) {
            return $this->authenticatePat($bearerToken, $clientIp);
        }
        throw new RuntimeException('TOKEN_INVALID');
    }

    /**
     * @return array<string, mixed>
     */
    private function authenticateDeviceAccess(string $token, string $clientIp): array
    {
        $hash = $this->hashToken($token);
        $stmt = $this->pdo->prepare(
            'SELECT d.id, d.owner_id, d.device_name, d.scopes_json, d.auth_epoch, d.status,
                    (d.access_expires_at <= UTC_TIMESTAMP()) AS is_expired,
                    o.username, o.role, o.status AS owner_status, o.quota_bytes, o.max_active_addresses
             FROM api_devices d
             INNER JOIN owners o ON o.id = d.owner_id
             WHERE d.access_token_hash = :h
             LIMIT 1'
        );
        $stmt->execute(['h' => $hash]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('TOKEN_INVALID');
        }
        if ((string) $row['status'] !== 'active') {
            throw new RuntimeException('TOKEN_REVOKED');
        }
        if ((string) ($row['owner_status'] ?? OwnerAuthService::STATUS_ACTIVE) !== OwnerAuthService::STATUS_ACTIVE) {
            throw new RuntimeException('AUTH_ACCOUNT_PAUSED');
        }
        $ownerId = (int) $row['owner_id'];
        if ((int) $row['auth_epoch'] < $this->auth->getOwnerAuthEpoch($ownerId)) {
            $this->pdo->prepare(
                'UPDATE api_devices SET status = \'revoked\', revoked_at = UTC_TIMESTAMP(), revoked_reason = \'session_epoch_revoked\' WHERE id = :id'
            )->execute(['id' => (int) $row['id']]);
            throw new RuntimeException('TOKEN_REVOKED');
        }
        if ((int) ($row['is_expired'] ?? 0) === 1) {
            throw new RuntimeException('TOKEN_EXPIRED');
        }

        try {
            $this->pdo->prepare(
                'UPDATE api_devices
                 SET last_seen_at = UTC_TIMESTAMP(), last_ip = :ip
                 WHERE id = :id
                   AND (last_seen_at IS NULL OR last_seen_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 SECOND))'
            )->execute(['ip' => mb_substr($clientIp, 0, 64), 'id' => (int) $row['id']]);
        } catch (PDOException) {
            // Concurrent read requests must never fail due to non-critical last_seen_at telemetry contention
        }

        $scopesRaw = json_decode((string) ($row['scopes_json'] ?? '[]'), true);
        return [
            'type' => 'device',
            'credentialId' => (int) $row['id'],
            'ownerId' => $ownerId,
            'username' => (string) $row['username'],
            'role' => (string) ($row['role'] ?? OwnerAuthService::ROLE_OWNER),
            'quotaBytes' => isset($row['quota_bytes']) && $row['quota_bytes'] !== null ? (int) $row['quota_bytes'] : null,
            'maxActiveAddresses' => isset($row['max_active_addresses']) && $row['max_active_addresses'] !== null ? (int) $row['max_active_addresses'] : null,
            'scopes' => is_array($scopesRaw) ? array_values(array_map('strval', $scopesRaw)) : [],
            'deviceName' => (string) $row['device_name'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function authenticatePat(string $token, string $clientIp): array
    {
        $hash = $this->hashToken($token);
        $stmt = $this->pdo->prepare(
            'SELECT t.id, t.owner_id, t.name, t.scopes_json, t.auth_epoch, t.status,
                    (t.expires_at <= UTC_TIMESTAMP()) AS is_expired,
                    o.username, o.role, o.status AS owner_status, o.quota_bytes, o.max_active_addresses
             FROM api_tokens t
             INNER JOIN owners o ON o.id = t.owner_id
             WHERE t.token_hash = :h
             LIMIT 1'
        );
        $stmt->execute(['h' => $hash]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('TOKEN_INVALID');
        }
        if ((string) $row['status'] !== 'active') {
            throw new RuntimeException('TOKEN_REVOKED');
        }
        if ((string) ($row['owner_status'] ?? OwnerAuthService::STATUS_ACTIVE) !== OwnerAuthService::STATUS_ACTIVE) {
            throw new RuntimeException('AUTH_ACCOUNT_PAUSED');
        }
        $ownerId = (int) $row['owner_id'];
        if ((int) $row['auth_epoch'] < $this->auth->getOwnerAuthEpoch($ownerId)) {
            $this->pdo->prepare(
                'UPDATE api_tokens SET status = \'revoked\', revoked_at = UTC_TIMESTAMP() WHERE id = :id'
            )->execute(['id' => (int) $row['id']]);
            throw new RuntimeException('TOKEN_REVOKED');
        }
        if ((int) ($row['is_expired'] ?? 0) === 1) {
            throw new RuntimeException('TOKEN_EXPIRED');
        }

        try {
            $this->pdo->prepare(
                'UPDATE api_tokens
                 SET last_used_at = UTC_TIMESTAMP(), last_ip = :ip
                 WHERE id = :id
                   AND (last_used_at IS NULL OR last_used_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 SECOND))'
            )->execute(['ip' => mb_substr($clientIp, 0, 64), 'id' => (int) $row['id']]);
        } catch (PDOException) {
            // Concurrent read requests must never fail due to non-critical last_used_at telemetry contention
        }

        $scopesRaw = json_decode((string) ($row['scopes_json'] ?? '[]'), true);
        return [
            'type' => 'pat',
            'credentialId' => (int) $row['id'],
            'ownerId' => $ownerId,
            'username' => (string) $row['username'],
            'role' => (string) ($row['role'] ?? OwnerAuthService::ROLE_OWNER),
            'quotaBytes' => isset($row['quota_bytes']) && $row['quota_bytes'] !== null ? (int) $row['quota_bytes'] : null,
            'maxActiveAddresses' => isset($row['max_active_addresses']) && $row['max_active_addresses'] !== null ? (int) $row['max_active_addresses'] : null,
            'scopes' => is_array($scopesRaw) ? array_values(array_map('strval', $scopesRaw)) : [],
            'deviceName' => null,
        ];
    }

    /**
     * Issues a personal API token (PAT) with explicit scopes and bounded lifetime, revealing plaintext once.
     *
     * @param list<mixed> $requestedScopes
     * @return array<string, mixed>
     */
    public function createPat(
        int $ownerId,
        string $name,
        array $requestedScopes,
        int $expiresDays = self::PAT_DEFAULT_DAYS,
        string $clientIp = '0.0.0.0',
    ): array {
        $cleanName = $this->sanitizeLabel($name, 80);
        if ($cleanName === '') {
            throw new InvalidArgumentException('Token name is required.');
        }
        $scopes = ApiScopes::normalize($requestedScopes);
        if ($expiresDays < 1 || $expiresDays > self::PAT_MAX_DAYS) {
            throw new InvalidArgumentException(sprintf('Token expiration must be between 1 and %d days.', self::PAT_MAX_DAYS));
        }

        $epoch = $this->auth->getOwnerAuthEpoch($ownerId);
        $plaintext = self::PREFIX_PAT . bin2hex(random_bytes(32));
        $prefix = substr($plaintext, 0, 14) . '…';
        $hash = $this->hashToken($plaintext);

        $stmt = $this->pdo->prepare(
            'INSERT INTO api_tokens (
                owner_id, name, token_prefix, token_hash, scopes_json, auth_epoch, expires_at, status, created_at
             ) VALUES (
                :oid, :name, :prefix, :hash, :scopes, :epoch, DATE_ADD(UTC_TIMESTAMP(), INTERVAL :days DAY), \'active\', UTC_TIMESTAMP()
             )'
        );
        $stmt->execute([
            'oid' => $ownerId,
            'name' => $cleanName,
            'prefix' => $prefix,
            'hash' => $hash,
            'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),
            'epoch' => $epoch,
            'days' => $expiresDays,
        ]);
        $tokenId = (int) $this->pdo->lastInsertId();

        $rowStmt = $this->pdo->prepare('SELECT expires_at, created_at FROM api_tokens WHERE id = :id LIMIT 1');
        $rowStmt->execute(['id' => $tokenId]);
        $row = $rowStmt->fetch() ?: [];

        $this->audit?->record($ownerId, 'api.pat_create', 'api_token', (string) $tokenId, null, [
            'name' => $cleanName,
            'prefix' => $prefix,
            'scopes' => $scopes,
            'expiresDays' => $expiresDays,
        ], $clientIp);
        $this->events?->log(
            EventLogger::CHANNEL_AUTH,
            EventLogger::SEVERITY_INFO,
            'API_PAT_CREATED',
            sprintf('Personal API token "%s" (%s) created.', $cleanName, $prefix),
            ['ownerId' => $ownerId, 'tokenId' => $tokenId, 'scopes' => $scopes]
        );

        return [
            'token' => [
                'id' => $tokenId,
                'name' => $cleanName,
                'prefix' => $prefix,
                'scopes' => $scopes,
                'status' => 'active',
                'expiresAtUtc' => isset($row['expires_at']) ? $this->formatUtc((string) $row['expires_at']) : null,
                'createdAtUtc' => isset($row['created_at']) ? $this->formatUtc((string) $row['created_at']) : null,
                'lastUsedAtUtc' => null,
            ],
            'plaintextToken' => $plaintext,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listDevicesForOwner(int $ownerId): array
    {
        $epoch = $this->auth->getOwnerAuthEpoch($ownerId);
        $stmt = $this->pdo->prepare(
            'SELECT id, device_name, browser_family, client_version, scopes_json, auth_epoch,
                    access_expires_at, refresh_expires_at, absolute_expires_at,
                    status, revoked_at, revoked_reason, last_seen_at, created_at,
                    (refresh_expires_at <= UTC_TIMESTAMP() OR absolute_expires_at <= UTC_TIMESTAMP()) AS is_expired
             FROM api_devices
             WHERE owner_id = :oid
             ORDER BY (status = \'active\') DESC, COALESCE(last_seen_at, created_at) DESC, id DESC
             LIMIT 100'
        );
        $stmt->execute(['oid' => $ownerId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $scopes = json_decode((string) ($row['scopes_json'] ?? '[]'), true);
            $effStatus = (string) $row['status'];
            if ($effStatus === 'active' && (int) $row['auth_epoch'] < $epoch) {
                $effStatus = 'revoked';
            } elseif ($effStatus === 'active' && (int) ($row['is_expired'] ?? 0) === 1) {
                $effStatus = 'expired';
            }
            $out[] = [
                'id' => (int) $row['id'],
                'deviceName' => (string) $row['device_name'],
                'browserFamily' => (string) $row['browser_family'],
                'clientVersion' => (string) $row['client_version'],
                'scopes' => is_array($scopes) ? array_values(array_map('strval', $scopes)) : [],
                'status' => $effStatus,
                'revokedReason' => $row['revoked_reason'] !== null ? (string) $row['revoked_reason'] : null,
                'createdAtUtc' => $this->formatUtc((string) $row['created_at']),
                'lastSeenAtUtc' => $row['last_seen_at'] !== null ? $this->formatUtc((string) $row['last_seen_at']) : null,
                'revokedAtUtc' => $row['revoked_at'] !== null ? $this->formatUtc((string) $row['revoked_at']) : null,
                'expiresAtUtc' => $this->formatUtc((string) $row['refresh_expires_at']),
            ];
        }
        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPatsForOwner(int $ownerId): array
    {
        $epoch = $this->auth->getOwnerAuthEpoch($ownerId);
        $stmt = $this->pdo->prepare(
            'SELECT id, name, token_prefix, scopes_json, auth_epoch, expires_at, status, revoked_at, last_used_at, created_at,
                    (expires_at <= UTC_TIMESTAMP()) AS is_expired
             FROM api_tokens
             WHERE owner_id = :oid
             ORDER BY (status = \'active\') DESC, id DESC
             LIMIT 100'
        );
        $stmt->execute(['oid' => $ownerId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $scopes = json_decode((string) ($row['scopes_json'] ?? '[]'), true);
            $effStatus = (string) $row['status'];
            if ($effStatus === 'active' && (int) $row['auth_epoch'] < $epoch) {
                $effStatus = 'revoked';
            } elseif ($effStatus === 'active' && (int) ($row['is_expired'] ?? 0) === 1) {
                $effStatus = 'expired';
            }
            $out[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'prefix' => (string) $row['token_prefix'],
                'scopes' => is_array($scopes) ? array_values(array_map('strval', $scopes)) : [],
                'status' => $effStatus,
                'expiresAtUtc' => $this->formatUtc((string) $row['expires_at']),
                'createdAtUtc' => $this->formatUtc((string) $row['created_at']),
                'lastUsedAtUtc' => $row['last_used_at'] !== null ? $this->formatUtc((string) $row['last_used_at']) : null,
                'revokedAtUtc' => $row['revoked_at'] !== null ? $this->formatUtc((string) $row['revoked_at']) : null,
            ];
        }
        return $out;
    }

    public function revokeDevice(int $ownerId, int $deviceId, string $reason = 'owner_revoked', ?int $actorId = null, string $clientIp = '0.0.0.0'): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE api_devices
             SET status = \'revoked\', revoked_at = COALESCE(revoked_at, UTC_TIMESTAMP()), revoked_reason = :reason
             WHERE id = :id AND owner_id = :oid'
        );
        $stmt->execute(['reason' => mb_substr($reason, 0, 64), 'id' => $deviceId, 'oid' => $ownerId]);
        if ($stmt->rowCount() < 1) {
            $chk = $this->pdo->prepare('SELECT id FROM api_devices WHERE id = :id AND owner_id = :oid LIMIT 1');
            $chk->execute(['id' => $deviceId, 'oid' => $ownerId]);
            if ($chk->fetchColumn() === false) {
                return false;
            }
        }
        $this->audit?->record($actorId ?? $ownerId, 'api.device_revoke', 'api_device', (string) $deviceId, null, [
            'targetOwnerId' => $ownerId,
            'reason' => $reason,
        ], $clientIp);
        $this->events?->log(
            EventLogger::CHANNEL_AUTH,
            EventLogger::SEVERITY_INFO,
            'API_DEVICE_REVOKED',
            sprintf('Browser device #%d revoked (%s).', $deviceId, $reason),
            ['ownerId' => $ownerId, 'deviceId' => $deviceId, 'reason' => $reason]
        );
        return true;
    }

    public function revokePat(int $ownerId, int $tokenId, ?int $actorId = null, string $clientIp = '0.0.0.0'): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE api_tokens
             SET status = \'revoked\', revoked_at = COALESCE(revoked_at, UTC_TIMESTAMP())
             WHERE id = :id AND owner_id = :oid'
        );
        $stmt->execute(['id' => $tokenId, 'oid' => $ownerId]);
        if ($stmt->rowCount() < 1) {
            $chk = $this->pdo->prepare('SELECT id FROM api_tokens WHERE id = :id AND owner_id = :oid LIMIT 1');
            $chk->execute(['id' => $tokenId, 'oid' => $ownerId]);
            if ($chk->fetchColumn() === false) {
                return false;
            }
        }
        $this->audit?->record($actorId ?? $ownerId, 'api.pat_revoke', 'api_token', (string) $tokenId, null, [
            'targetOwnerId' => $ownerId,
        ], $clientIp);
        $this->events?->log(
            EventLogger::CHANNEL_AUTH,
            EventLogger::SEVERITY_INFO,
            'API_PAT_REVOKED',
            sprintf('Personal API token #%d revoked.', $tokenId),
            ['ownerId' => $ownerId, 'tokenId' => $tokenId]
        );
        return true;
    }

    /**
     * Revokes all active devices and PATs belonging to $targetOwnerId (used by Owner admin security actions).
     *
     * @return array{devicesRevoked: int, tokensRevoked: int}
     */
    public function revokeAllForOwner(int $targetOwnerId, int $actorId, string $reason = 'admin_revoked', string $clientIp = '0.0.0.0'): array
    {
        $devStmt = $this->pdo->prepare(
            'UPDATE api_devices
             SET status = \'revoked\', revoked_at = UTC_TIMESTAMP(), revoked_reason = :reason
             WHERE owner_id = :oid AND status = \'active\''
        );
        $devStmt->execute(['reason' => mb_substr($reason, 0, 64), 'oid' => $targetOwnerId]);
        $devCount = $devStmt->rowCount();

        $patStmt = $this->pdo->prepare(
            'UPDATE api_tokens
             SET status = \'revoked\', revoked_at = UTC_TIMESTAMP()
             WHERE owner_id = :oid AND status = \'active\''
        );
        $patStmt->execute(['oid' => $targetOwnerId]);
        $patCount = $patStmt->rowCount();

        $this->audit?->record($actorId, 'api.user_integrations_revoke', 'owner', (string) $targetOwnerId, null, [
            'devicesRevoked' => $devCount,
            'tokensRevoked' => $patCount,
            'reason' => $reason,
        ], $clientIp);
        $this->events?->log(
            EventLogger::CHANNEL_AUTH,
            EventLogger::SEVERITY_WARNING,
            'API_USER_INTEGRATIONS_REVOKED',
            sprintf('Revoked %d device(s) and %d API token(s) for account #%d.', $devCount, $patCount, $targetOwnerId),
            ['targetOwnerId' => $targetOwnerId, 'actorId' => $actorId]
        );

        return ['devicesRevoked' => $devCount, 'tokensRevoked' => $patCount];
    }

    /**
     * Consumes one token-bucket unit inside a bounded fixed UTC window.
     *
     * @return array{allowed: bool, remaining: int, retryAfterSeconds: int}
     */
    public function consumeRateLimit(string $bucketKey, int $limit, int $windowSeconds): array
    {
        $bucket = mb_substr($bucketKey, 0, 160);
        $windowSeconds = max(1, $windowSeconds);
        $limit = max(1, $limit);

        $maxAttempts = 5;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                // hit_count evaluates left-to-right before window_reset_at is reassigned when expired
                $upsert = $this->pdo->prepare(
                    'INSERT INTO api_rate_limits (bucket_key, hit_count, window_reset_at)
                     VALUES (:b, 1, DATE_ADD(UTC_TIMESTAMP(), INTERVAL :win1 SECOND))
                     ON DUPLICATE KEY UPDATE
                         hit_count = IF(window_reset_at <= UTC_TIMESTAMP(), 1, hit_count + 1),
                         window_reset_at = IF(window_reset_at <= UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL :win2 SECOND), window_reset_at)'
                );
                $upsert->execute([
                    'b' => $bucket,
                    'win1' => $windowSeconds,
                    'win2' => $windowSeconds,
                ]);

                $stmt = $this->pdo->prepare(
                    'SELECT hit_count, GREATEST(1, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), window_reset_at)) AS secs_left
                     FROM api_rate_limits
                     WHERE bucket_key = :b
                     LIMIT 1'
                );
                $stmt->execute(['b' => $bucket]);
                $row = $stmt->fetch() ?: [];

                $count = max(1, (int) ($row['hit_count'] ?? 1));
                $secsLeft = max(1, (int) ($row['secs_left'] ?? $windowSeconds));

                return [
                    'allowed' => $count <= $limit,
                    'remaining' => max(0, $limit - $count),
                    'retryAfterSeconds' => $count > $limit ? $secsLeft : 0,
                ];
            } catch (PDOException $e) {
                $errno = (int) ($e->errorInfo[1] ?? 0);
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                $isTransient = in_array($errno, [1020, 1205, 1213], true) || $sqlState === '40001';
                if (!$isTransient || $attempt >= $maxAttempts) {
                    throw $e;
                }
                usleep(5000 * $attempt);
            }
        }

        throw new RuntimeException('Rate limit update retries exhausted.');
    }

    /**
     * Checks an existing idempotency entry scoped strictly to (owner_id, operation, key).
     *
     * @return array{hit: bool, conflict?: bool, status?: int, body?: array<string, mixed>}
     */
    public function findIdempotency(int $ownerId, string $operation, string $idempotencyKey, string $requestBodyHash): array
    {
        $keyHash = hash('sha256', $idempotencyKey);
        $this->pdo->prepare('DELETE FROM api_idempotency_keys WHERE expires_at <= UTC_TIMESTAMP() AND owner_id = :oid')->execute(['oid' => $ownerId]);

        $stmt = $this->pdo->prepare(
            'SELECT request_body_hash, response_status, response_json
             FROM api_idempotency_keys
             WHERE owner_id = :oid AND operation = :op AND idempotency_key_hash = :kh AND expires_at > UTC_TIMESTAMP()
             LIMIT 1'
        );
        $stmt->execute(['oid' => $ownerId, 'op' => $operation, 'kh' => $keyHash]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return ['hit' => false];
        }
        if (!hash_equals((string) $row['request_body_hash'], $requestBodyHash)) {
            return ['hit' => true, 'conflict' => true];
        }
        $decoded = json_decode((string) $row['response_json'], true);
        return [
            'hit' => true,
            'conflict' => false,
            'status' => (int) $row['response_status'],
            'body' => is_array($decoded) ? $decoded : [],
        ];
    }

    /**
     * @param array<string, mixed> $responseBody
     */
    public function storeIdempotency(
        int $ownerId,
        string $operation,
        string $idempotencyKey,
        string $requestBodyHash,
        int $statusCode,
        array $responseBody,
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO api_idempotency_keys (
                owner_id, operation, idempotency_key_hash, request_body_hash, response_status, response_json, expires_at, created_at
             ) VALUES (
                :oid, :op, :kh, :bh, :st, :rj, DATE_ADD(UTC_TIMESTAMP(), INTERVAL :ttl SECOND), UTC_TIMESTAMP()
             )'
        );
        $stmt->execute([
            'oid' => $ownerId,
            'op' => $operation,
            'kh' => hash('sha256', $idempotencyKey),
            'bh' => $requestBodyHash,
            'st' => $statusCode,
            'rj' => json_encode($responseBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'ttl' => self::IDEMPOTENCY_TTL_SECONDS,
        ]);
    }

    private function normalizeCodeChallenge(string $raw): string
    {
        $trimmed = trim($raw);
        if (preg_match('/^[a-f0-9]{64}$/i', $trimmed) === 1) {
            return strtolower($trimmed);
        }
        if (preg_match('/^[A-Za-z0-9_-]{43,44}=*$/', $trimmed) === 1) {
            $b64 = strtr(rtrim($trimmed, '='), '-_', '+/');
            $pad = strlen($b64) % 4;
            if ($pad > 0) {
                $b64 .= str_repeat('=', 4 - $pad);
            }
            $bin = base64_decode($b64, true);
            if ($bin !== false && strlen($bin) === 32) {
                return bin2hex($bin);
            }
        }
        throw new InvalidArgumentException('codeChallenge must be a 32-byte SHA-256 hex or base64url digest.');
    }

    private function generateUserCode(): string
    {
        $alphabet = self::USER_CODE_ALPHABET;
        $max = strlen($alphabet) - 1;
        $chars = '';
        for ($i = 0; $i < 8; $i++) {
            $chars .= $alphabet[random_int(0, $max)];
        }
        return substr($chars, 0, 4) . '-' . substr($chars, 4, 4);
    }

    private function normalizeUserCode(string $raw): ?string
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($raw)));
        if (strlen($clean) !== 8) {
            return null;
        }
        return $clean;
    }

    private function formatUserCode(string $clean8): string
    {
        return substr($clean8, 0, 4) . '-' . substr($clean8, 4, 4);
    }

    private function hashUserCode(string $cleanOrFormatted): string
    {
        $norm = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $cleanOrFormatted));
        return hash('sha256', $norm);
    }

    private function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    private function sanitizeLabel(string $raw, int $maxLen): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $raw));
        $clean = (string) preg_replace('/\s+/u', ' ', $clean);
        return mb_substr($clean, 0, $maxLen);
    }

    private function sanitizeVersion(string $raw): string
    {
        $clean = trim((string) preg_replace('/[^A-Za-z0-9._+-]/', '', $raw));
        return $clean !== '' ? mb_substr($clean, 0, 32) : '1.0.0';
    }

    private function formatUtc(string $mysqlDt): string
    {
        return str_replace(' ', 'T', explode('.', $mysqlDt)[0]) . 'Z';
    }
}
