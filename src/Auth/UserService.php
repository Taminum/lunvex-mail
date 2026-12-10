<?php

declare(strict_types=1);

namespace LunvexMail\Auth;

use InvalidArgumentException;
use LunvexMail\Address\CollectionRepository;
use LunvexMail\Admin\AuditLogService;
use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Config\AppConfig;
use PDO;
use RuntimeException;

/**
 * Owner-only administration service for multi-user accounts, lifecycle status,
 * per-user quotas, active address limits, session revocation, and domain permissions.
 */
final class UserService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AppConfig $config,
        private readonly OwnerAuthService $auth,
        private readonly ?PolicyService $policyService = null,
        private readonly ?AuditLogService $audit = null,
        private readonly ?EventLogger $events = null,
    ) {
    }

    /**
     * Resolves an account's effective storage quota and active address limit from explicit per-user overrides + global policies.
     * For Owner without explicit override, uses effective global quota; for User without explicit override, uses storage.defaultUserQuotaBytes (or global).
     * Never allows an individual cap to bypass global limits.
     *
     * @return array{
     *   globalQuotaBytes: int,
     *   quotaBytes: int,
     *   isIndividualQuota: bool,
     *   maxActiveAddresses: int,
     *   isIndividualAddressLimit: bool
     * }
     */
    public function resolveEffectiveLimits(int $ownerId, string $role, ?int $individualQuotaBytes, ?int $individualMaxAddresses): array
    {
        $policy = $this->policyService?->getEffectivePolicy() ?? [];
        $st = is_array($policy['storage'] ?? null) ? $policy['storage'] : [];
        $ret = is_array($policy['retention'] ?? null) ? $policy['retention'] : [];

        $globalQuota = max(0, (int) ($st['quotaBytes'] ?? $this->config->maxStorageBytes));
        $defaultUserQuota = max(0, (int) ($st['defaultUserQuotaBytes'] ?? 0));
        $defaultMaxAddr = max(0, (int) ($ret['maxActiveAddresses'] ?? 0));

        if ($individualQuotaBytes !== null && $individualQuotaBytes > 0) {
            $effQuota = $globalQuota > 0 ? min($individualQuotaBytes, $globalQuota) : $individualQuotaBytes;
            $isIndividualQuota = true;
        } elseif ($role === OwnerAuthService::ROLE_USER && $defaultUserQuota > 0) {
            $effQuota = $globalQuota > 0 ? min($defaultUserQuota, $globalQuota) : $defaultUserQuota;
            $isIndividualQuota = false;
        } else {
            $effQuota = $globalQuota;
            $isIndividualQuota = false;
        }

        if ($individualMaxAddresses !== null && $individualMaxAddresses > 0) {
            $effMaxAddr = $individualMaxAddresses;
            $isIndividualAddr = true;
        } else {
            $effMaxAddr = $defaultMaxAddr;
            $isIndividualAddr = false;
        }

        return [
            'globalQuotaBytes' => $globalQuota,
            'quotaBytes' => $effQuota,
            'isIndividualQuota' => $isIndividualQuota,
            'maxActiveAddresses' => $effMaxAddr,
            'isIndividualAddressLimit' => $isIndividualAddr,
        ];
    }

    /**
     * Lists all user & owner accounts with safe aggregates (never exposing password hashes).
     *
     * @return list<array<string, mixed>>
     */
    public function listUsers(): array
    {
        $sql = 'SELECT o.id, o.username, o.role, o.status, o.quota_bytes, o.max_active_addresses,
                       o.last_login_at, o.paused_at, o.archived_at, o.created_at, o.updated_at,
                       COALESCE(uc.committed_bytes, 0) AS committed_bytes,
                       COALESCE((
                           SELECT SUM(sr.reserved_bytes)
                           FROM storage_reservations sr
                           WHERE sr.owner_id = o.id AND sr.expires_at > UTC_TIMESTAMP()
                       ), 0) AS reserved_bytes,
                       (SELECT COUNT(*) FROM mail_addresses a WHERE a.owner_id = o.id AND a.status <> \'deleted\') AS total_addresses,
                       (SELECT COUNT(*) FROM mail_addresses a WHERE a.owner_id = o.id AND a.status IN (\'active\', \'paused\') AND (a.expires_at IS NULL OR a.expires_at > UTC_TIMESTAMP())) AS active_addresses,
                       (SELECT COUNT(*) FROM messages m WHERE m.owner_id = o.id) AS messages_count
                FROM owners o
                LEFT JOIN owner_storage_usage_counters uc ON uc.owner_id = o.id
                ORDER BY FIELD(o.role, \'owner\', \'user\'), o.id ASC';

        $rows = $this->pdo->query($sql)->fetchAll();

        $permRows = $this->pdo->query(
            'SELECT p.owner_id, d.id AS domain_id, d.domain, d.status AS domain_status
             FROM owner_domain_permissions p
             INNER JOIN mail_domains d ON d.id = p.domain_id
             ORDER BY d.domain ASC'
        )->fetchAll();

        $domainsByUser = [];
        foreach ($permRows as $pr) {
            $uid = (int) $pr['owner_id'];
            $domainsByUser[$uid][] = [
                'id' => (int) $pr['domain_id'],
                'domain' => (string) $pr['domain'],
                'status' => (string) $pr['domain_status'],
            ];
        }

        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->formatUserRow($r, $domainsByUser[(int) $r['id']] ?? []);
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $userId): ?array
    {
        foreach ($this->listUsers() as $u) {
            if ((int) $u['id'] === $userId) {
                return $u;
            }
        }
        return null;
    }

    /**
     * Creates a new standard User account with explicit domain permissions and optional individual limits.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createUser(int $actorId, array $input, string $clientIp = '0.0.0.0'): array
    {
        $username = strtolower(trim((string) ($input['username'] ?? '')));
        if (preg_match('/^[a-z0-9._-]{3,64}$/', $username) !== 1) {
            throw new InvalidArgumentException('Username must be 3-64 lowercase alphanumeric, dot, underscore, or hyphen characters.');
        }

        $plainPassword = (string) ($input['password'] ?? '');
        if (strlen($plainPassword) < 10) {
            throw new InvalidArgumentException('Initial password must be at least 10 characters long.');
        }

        $quotaBytes = $this->parseOptionalNullablePositiveInt($input['quotaBytes'] ?? null, 'quotaBytes', 1024);
        $maxActive = $this->parseOptionalNullablePositiveInt($input['maxActiveAddresses'] ?? null, 'maxActiveAddresses', 1);
        $domainIds = $this->parseDomainIds($input['domainIds'] ?? []);

        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        $hash = password_hash($plainPassword, $algo);

        $this->pdo->beginTransaction();
        try {
            $dup = $this->pdo->prepare('SELECT id FROM owners WHERE username = :username LIMIT 1 FOR UPDATE');
            $dup->execute(['username' => $username]);
            if ($dup->fetchColumn() !== false) {
                $this->pdo->rollBack();
                throw new RuntimeException('USERNAME_CONFLICT');
            }

            if ($domainIds !== []) {
                $this->assertDomainsExistTx($domainIds);
            }

            $ins = $this->pdo->prepare(
                'INSERT INTO owners (
                    username, role, status, quota_bytes, max_active_addresses,
                    password_hash, created_at, updated_at, password_changed_at
                 ) VALUES (
                    :username, \'user\', \'active\', :quota_bytes, :max_active,
                    :hash, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP()
                 )'
            );
            $ins->execute([
                'username' => $username,
                'quota_bytes' => $quotaBytes,
                'max_active' => $maxActive,
                'hash' => $hash,
            ]);
            $newUserId = (int) $this->pdo->lastInsertId();

            $this->pdo->prepare(
                'INSERT INTO owner_storage_usage_counters (owner_id, committed_bytes, reconciled_at)
                 VALUES (:id, 0, UTC_TIMESTAMP())'
            )->execute(['id' => $newUserId]);

            $this->replaceUserDomainPermissionsTx($newUserId, $domainIds, $actorId);

            $this->audit?->record($actorId, 'user.create', 'owner', (string) $newUserId, null, [
                'username' => $username,
                'role' => OwnerAuthService::ROLE_USER,
                'status' => OwnerAuthService::STATUS_ACTIVE,
                'quotaBytes' => $quotaBytes,
                'maxActiveAddresses' => $maxActive,
                'domainIds' => $domainIds,
            ], $clientIp);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        // Seed default Personal/Temporary/Work collections for the new user
        (new CollectionRepository($this->pdo))->seedDefaultsIfNeeded($newUserId);

        $this->events?->log(
            EventLogger::CHANNEL_ADMIN,
            EventLogger::SEVERITY_INFO,
            'USER_CREATED',
            sprintf('Created user account "%s" with %d assigned domain(s).', $username, count($domainIds)),
            ['userId' => $newUserId, 'username' => $username, 'domainCount' => count($domainIds)]
        );

        return $this->findById($newUserId) ?? throw new RuntimeException('USER_NOT_FOUND');
    }

    /**
     * Updates user status (active/paused), individual storage quota, max active addresses, or assigned domains.
     * Enforces last-Owner protection and revokes active sessions upon suspension.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateUser(int $actorId, int $userId, array $input, string $clientIp = '0.0.0.0'): array
    {
        $existing = $this->findById($userId);
        if ($existing === null) {
            throw new RuntimeException('USER_NOT_FOUND');
        }

        $nextStatus = (string) $existing['status'];
        if (isset($input['status']) && is_string($input['status'])) {
            $candStatus = strtolower(trim($input['status']));
            if (!in_array($candStatus, [OwnerAuthService::STATUS_ACTIVE, OwnerAuthService::STATUS_PAUSED], true)) {
                throw new InvalidArgumentException('Invalid user status.');
            }
            $nextStatus = $candStatus;
        }

        $nextRole = (string) $existing['role'];
        if (isset($input['role']) && is_string($input['role'])) {
            $candRole = strtolower(trim($input['role']));
            if (!in_array($candRole, [OwnerAuthService::ROLE_OWNER, OwnerAuthService::ROLE_USER], true)) {
                throw new InvalidArgumentException('Invalid account role.');
            }
            $nextRole = $candRole;
        }

        if ($existing['role'] === OwnerAuthService::ROLE_OWNER && ($nextStatus !== OwnerAuthService::STATUS_ACTIVE || $nextRole !== OwnerAuthService::ROLE_OWNER)) {
            if ($userId === $actorId && $nextStatus !== OwnerAuthService::STATUS_ACTIVE) {
                throw new RuntimeException('SELF_PAUSE_FORBIDDEN');
            }
            $otherActiveOwners = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM owners WHERE role = 'owner' AND status = 'active' AND id <> " . (int) $userId
            )->fetchColumn();
            if ($otherActiveOwners < 1) {
                throw new RuntimeException('LAST_OWNER_PROTECTED');
            }
        }

        $nextQuota = array_key_exists('quotaBytes', $input)
            ? $this->parseOptionalNullablePositiveInt($input['quotaBytes'], 'quotaBytes', 1024)
            : $existing['quotaBytes'];
        $nextMaxAddr = array_key_exists('maxActiveAddresses', $input)
            ? $this->parseOptionalNullablePositiveInt($input['maxActiveAddresses'], 'maxActiveAddresses', 1)
            : $existing['maxActiveAddresses'];
        $domainIds = array_key_exists('domainIds', $input)
            ? $this->parseDomainIds($input['domainIds'])
            : null;

        $this->pdo->beginTransaction();
        try {
            $lockStmt = $this->pdo->prepare('SELECT status, paused_at FROM owners WHERE id = :id LIMIT 1 FOR UPDATE');
            $lockStmt->execute(['id' => $userId]);
            $curRow = $lockStmt->fetch();
            if (!is_array($curRow)) {
                $this->pdo->rollBack();
                throw new RuntimeException('USER_NOT_FOUND');
            }

            if ($domainIds !== null && $domainIds !== []) {
                $this->assertDomainsExistTx($domainIds);
            }

            $pausedAtSql = $nextStatus === OwnerAuthService::STATUS_PAUSED
                ? (($curRow['paused_at'] ?? null) !== null ? (string) $curRow['paused_at'] : gmdate('Y-m-d H:i:s'))
                : null;

            $upd = $this->pdo->prepare(
                'UPDATE owners
                 SET role = :role,
                     status = :status,
                     quota_bytes = :quota_bytes,
                     max_active_addresses = :max_active,
                     paused_at = :paused_at,
                     updated_at = UTC_TIMESTAMP()
                 WHERE id = :id'
            );
            $upd->execute([
                'role' => $nextRole,
                'status' => $nextStatus,
                'quota_bytes' => $nextQuota,
                'max_active' => $nextMaxAddr,
                'paused_at' => $pausedAtSql,
                'id' => $userId,
            ]);

            if ($domainIds !== null) {
                $this->replaceUserDomainPermissionsTx($userId, $domainIds, $actorId);
            }

            $this->audit?->record($actorId, 'user.update', 'owner', (string) $userId, [
                'role' => $existing['role'],
                'status' => $existing['status'],
                'quotaBytes' => $existing['quotaBytes'],
                'maxActiveAddresses' => $existing['maxActiveAddresses'],
                'domainIds' => $existing['domainIds'],
            ], [
                'role' => $nextRole,
                'status' => $nextStatus,
                'quotaBytes' => $nextQuota,
                'maxActiveAddresses' => $nextMaxAddr,
                'domainIds' => $domainIds ?? $existing['domainIds'],
            ], $clientIp);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        if ($nextStatus === OwnerAuthService::STATUS_PAUSED || $nextRole !== $existing['role']) {
            $this->auth->bumpOwnerAuthEpoch($userId);
        }

        if ($existing['status'] !== $nextStatus) {
            $this->events?->log(
                EventLogger::CHANNEL_AUTH,
                EventLogger::SEVERITY_WARNING,
                $nextStatus === OwnerAuthService::STATUS_PAUSED ? 'USER_PAUSED' : 'USER_RESUMED',
                sprintf('User "%s" (%d) %s by owner.', $existing['username'], $userId, $nextStatus),
                ['userId' => $userId, 'username' => $existing['username'], 'status' => $nextStatus]
            );
        }

        return $this->findById($userId) ?? throw new RuntimeException('USER_NOT_FOUND');
    }

    /**
     * Admin password reset for an account without disclosing secrets to logs/audit.
     */
    public function resetUserPassword(int $actorId, int $userId, string $newPassword, string $clientIp = '0.0.0.0'): int
    {
        if (strlen($newPassword) < 10) {
            throw new InvalidArgumentException('New password must be at least 10 characters long.');
        }

        $target = $this->findById($userId);
        if ($target === null) {
            throw new RuntimeException('USER_NOT_FOUND');
        }

        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        $hash = password_hash($newPassword, $algo);

        $upd = $this->pdo->prepare(
            'UPDATE owners
             SET password_hash = :hash, updated_at = UTC_TIMESTAMP(), password_changed_at = UTC_TIMESTAMP()
             WHERE id = :id'
        );
        $upd->execute(['hash' => $hash, 'id' => $userId]);

        $newEpoch = $userId === $actorId
            ? $this->auth->revokeOtherSessions($userId)
            : $this->auth->bumpOwnerAuthEpoch($userId);

        $this->audit?->record($actorId, 'user.reset_password', 'owner', (string) $userId, null, [
            'username' => $target['username'],
            'sessionsRevokedEpoch' => $newEpoch,
        ], $clientIp);
        $this->events?->log(
            EventLogger::CHANNEL_AUTH,
            EventLogger::SEVERITY_WARNING,
            'USER_PASSWORD_RESET',
            sprintf('Administrator reset password for account "%s".', $target['username']),
            ['userId' => $userId, 'username' => $target['username']]
        );

        return $newEpoch;
    }

    public function revokeSessions(int $actorId, int $userId, string $clientIp = '0.0.0.0'): int
    {
        $target = $this->findById($userId);
        if ($target === null) {
            throw new RuntimeException('USER_NOT_FOUND');
        }

        $newEpoch = $userId === $actorId
            ? $this->auth->revokeOtherSessions($userId)
            : $this->auth->bumpOwnerAuthEpoch($userId);

        $this->audit?->record($actorId, 'user.revoke_sessions', 'owner', (string) $userId, null, [
            'username' => $target['username'],
            'newEpoch' => $newEpoch,
        ], $clientIp);
        $this->events?->log(
            EventLogger::CHANNEL_AUTH,
            EventLogger::SEVERITY_WARNING,
            'USER_SESSIONS_REVOKED',
            sprintf('Revoked active sessions for account "%s".', $target['username']),
            ['userId' => $userId, 'newEpoch' => $newEpoch]
        );

        return $newEpoch;
    }

    private function parseOptionalNullablePositiveInt(mixed $raw, string $field, int $minValue): ?int
    {
        if ($raw === null || $raw === '' || $raw === 0 || $raw === '0') {
            return null;
        }
        if (is_int($raw)) {
            $val = $raw;
        } elseif (is_string($raw) && ctype_digit(trim($raw))) {
            $val = (int) trim($raw);
        } else {
            throw new InvalidArgumentException(sprintf('Field "%s" must be null or a positive integer.', $field));
        }

        if ($val < $minValue) {
            throw new InvalidArgumentException(sprintf('Field "%s" must be at least %d bytes/items (or null for default).', $field, $minValue));
        }

        return $val;
    }

    /**
     * @return list<int>
     */
    private function parseDomainIds(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new InvalidArgumentException('domainIds must be an array.');
        }
        $ids = [];
        foreach ($raw as $v) {
            if (!is_int($v) && !(is_string($v) && ctype_digit($v))) {
                throw new InvalidArgumentException('Invalid domain ID in domainIds.');
            }
            $id = (int) $v;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * @param list<int> $domainIds
     */
    private function assertDomainsExistTx(array $domainIds): void
    {
        $ph = implode(',', array_fill(0, count($domainIds), '?'));
        $stmt = $this->pdo->prepare("SELECT id FROM mail_domains WHERE id IN ({$ph})");
        $stmt->execute($domainIds);
        $found = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if (count($found) !== count($domainIds)) {
            throw new RuntimeException('DOMAIN_NOT_FOUND');
        }
    }

    /**
     * @param list<int> $domainIds
     */
    private function replaceUserDomainPermissionsTx(int $userId, array $domainIds, int $actorId): void
    {
        $del = $this->pdo->prepare('DELETE FROM owner_domain_permissions WHERE owner_id = :owner_id');
        $del->execute(['owner_id' => $userId]);

        if ($domainIds === []) {
            return;
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO owner_domain_permissions (owner_id, domain_id, granted_by_owner_id, created_at)
             VALUES (:owner_id, :domain_id, :granter_id, UTC_TIMESTAMP())'
        );
        foreach ($domainIds as $did) {
            $ins->execute([
                'owner_id' => $userId,
                'domain_id' => $did,
                'granter_id' => $actorId,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $domains
     * @return array<string, mixed>
     */
    private function formatUserRow(array $row, array $domains): array
    {
        $id = (int) $row['id'];
        $role = (string) ($row['role'] ?? OwnerAuthService::ROLE_OWNER);
        $indQuota = $row['quota_bytes'] !== null ? (int) $row['quota_bytes'] : null;
        $indMaxAddr = $row['max_active_addresses'] !== null ? (int) $row['max_active_addresses'] : null;
        $eff = $this->resolveEffectiveLimits($id, $role, $indQuota, $indMaxAddr);

        $committed = max(0, (int) ($row['committed_bytes'] ?? 0));
        $reserved = max(0, (int) ($row['reserved_bytes'] ?? 0));
        $usedBytes = $committed + $reserved;

        return [
            'id' => $id,
            'username' => (string) $row['username'],
            'role' => $role,
            'status' => (string) ($row['status'] ?? OwnerAuthService::STATUS_ACTIVE),
            'quotaBytes' => $indQuota,
            'effectiveQuotaBytes' => $eff['quotaBytes'],
            'usedBytes' => $usedBytes,
            'committedBytes' => $committed,
            'reservedBytes' => $reserved,
            'maxActiveAddresses' => $indMaxAddr,
            'effectiveMaxActiveAddresses' => $eff['maxActiveAddresses'],
            'totalAddressesCount' => (int) ($row['total_addresses'] ?? 0),
            'activeAddressesCount' => (int) ($row['active_addresses'] ?? 0),
            'messagesCount' => (int) ($row['messages_count'] ?? 0),
            'domainIds' => array_map(static fn (array $d): int => (int) $d['id'], $domains),
            'domains' => $domains,
            'lastLoginAtUtc' => $row['last_login_at'] !== null ? str_replace(' ', 'T', (string) $row['last_login_at']) . 'Z' : null,
            'pausedAtUtc' => $row['paused_at'] !== null ? str_replace(' ', 'T', (string) $row['paused_at']) . 'Z' : null,
            'createdAtUtc' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
            'updatedAtUtc' => str_replace(' ', 'T', (string) $row['updated_at']) . 'Z',
        ];
    }
}
