<?php

declare(strict_types=1);

namespace LunvexMail\Domain;

use LunvexMail\Address\AddressValidator;
use LunvexMail\Admin\AuditLogService;
use LunvexMail\Admin\EventLogger;
use LunvexMail\Config\AppConfig;
use PDO;
use RuntimeException;

/**
 * Manages multiple receiving mail domains, lifecycle states (pending_dns, active, paused, archived),
 * default domain designation, per-user domain permissions, and safe dependency-checked archiving.
 */
final class DomainService
{
    public const STATUS_PENDING_DNS = 'pending_dns';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_ARCHIVED = 'archived';

    public const VALID_STATUSES = [
        self::STATUS_PENDING_DNS,
        self::STATUS_ACTIVE,
        self::STATUS_PAUSED,
        self::STATUS_ARCHIVED,
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AppConfig $config,
        private readonly ?AuditLogService $audit = null,
        private readonly ?EventLogger $events = null,
        private readonly ?DnsDiagnosticService $dnsDiagnostics = null,
    ) {
    }

    /**
     * Lists all domains with usage, dependency counts, DNS check summary, and explicit user permissions.
     *
     * @return list<array<string, mixed>>
     */
    public function listAllDomains(): array
    {
        $sql = 'SELECT d.id, d.domain, d.status, d.is_active, d.is_primary, d.is_default, d.display_name,
                       d.created_at, d.updated_at, d.deactivated_at, d.archived_at,
                       d.dns_last_checked_at, d.dns_last_status, d.dns_last_summary_json,
                       (SELECT COUNT(*) FROM mail_addresses a WHERE a.domain_id = d.id AND a.status <> \'deleted\') AS non_deleted_addresses,
                       (SELECT COUNT(*) FROM mail_addresses a WHERE a.domain_id = d.id AND a.status = \'active\' AND (a.expires_at IS NULL OR a.expires_at > UTC_TIMESTAMP())) AS active_addresses,
                       (SELECT COUNT(*) FROM mail_addresses a WHERE a.domain_id = d.id) AS total_addresses_all,
                       (SELECT COUNT(*) FROM address_tombstones t WHERE t.domain_id = d.id) AS tombstones_count,
                       (SELECT COUNT(*) FROM messages m INNER JOIN mail_addresses a2 ON a2.id = m.address_id WHERE a2.domain_id = d.id) AS messages_count,
                       (SELECT MAX(m2.received_at) FROM messages m2 INNER JOIN mail_addresses a3 ON a3.id = m2.address_id WHERE a3.domain_id = d.id) AS last_received_at
                FROM mail_domains d
                ORDER BY d.is_default DESC, d.is_primary DESC, FIELD(d.status, \'active\', \'pending_dns\', \'paused\', \'archived\'), d.domain ASC';

        $rows = $this->pdo->query($sql)->fetchAll();

        $permRows = $this->pdo->query(
            'SELECT p.domain_id, o.id AS user_id, o.username, o.role, o.status AS user_status
             FROM owner_domain_permissions p
             INNER JOIN owners o ON o.id = p.owner_id
             ORDER BY o.username ASC'
        )->fetchAll();

        $usersByDomain = [];
        foreach ($permRows as $pr) {
            $did = (int) $pr['domain_id'];
            $usersByDomain[$did][] = [
                'id' => (int) $pr['user_id'],
                'username' => (string) $pr['username'],
                'role' => (string) $pr['role'],
                'status' => (string) $pr['user_status'],
            ];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->formatDomainRow($row, $usersByDomain[(int) $row['id']] ?? []);
        }

        return $out;
    }

    /**
     * Lists domains available for creating NEW addresses (must be active + permitted for account)
     * plus existing domains where the account already holds non-deleted addresses (for filtering).
     *
     * @return array{selectable: list<array<string, mixed>>, filterable: list<array<string, mixed>>}
     */
    public function listAccountDomainScopes(int $ownerId, string $role): array
    {
        if ($role === 'owner') {
            $selStmt = $this->pdo->query(
                'SELECT id, domain, display_name, status, is_default, is_primary
                 FROM mail_domains
                 WHERE status = \'active\' AND is_active = 1
                 ORDER BY is_default DESC, is_primary DESC, domain ASC'
            );
            $selectableRows = $selStmt !== false ? $selStmt->fetchAll() : [];
        } else {
            $selStmt = $this->pdo->prepare(
                'SELECT d.id, d.domain, d.display_name, d.status, d.is_default, d.is_primary
                 FROM mail_domains d
                 INNER JOIN owner_domain_permissions p ON p.domain_id = d.id AND p.owner_id = :owner_id
                 WHERE d.status = \'active\' AND d.is_active = 1
                 ORDER BY d.is_default DESC, d.is_primary DESC, d.domain ASC'
            );
            $selStmt->execute(['owner_id' => $ownerId]);
            $selectableRows = $selStmt->fetchAll();
        }

        $filterStmt = $this->pdo->prepare(
            'SELECT DISTINCT d.id, d.domain, d.display_name, d.status, d.is_default, d.is_primary
             FROM mail_domains d
             LEFT JOIN owner_domain_permissions p ON p.domain_id = d.id AND p.owner_id = :owner_id1
             LEFT JOIN mail_addresses a ON a.domain_id = d.id AND a.owner_id = :owner_id2
               AND (a.status <> \'deleted\' OR EXISTS (SELECT 1 FROM messages mp WHERE mp.address_id = a.id AND mp.is_pinned = 1))
             WHERE (:is_owner = 1 AND (d.status = \'active\' OR a.id IS NOT NULL))
                OR (:is_owner2 = 0 AND (p.id IS NOT NULL OR a.id IS NOT NULL))
             ORDER BY d.is_default DESC, d.is_primary DESC, d.domain ASC'
        );
        $isOwner = $role === 'owner' ? 1 : 0;
        $filterStmt->execute([
            'owner_id1' => $ownerId,
            'owner_id2' => $ownerId,
            'is_owner' => $isOwner,
            'is_owner2' => $isOwner,
        ]);
        $filterRows = $filterStmt->fetchAll();

        $fmt = static function (array $r): array {
            $dom = (string) $r['domain'];
            return [
                'id' => (int) $r['id'],
                'domain' => $dom,
                'unicodeDomain' => AddressValidator::domainToDisplayUnicode($dom),
                'displayName' => $r['display_name'] !== null && $r['display_name'] !== '' ? (string) $r['display_name'] : null,
                'status' => (string) $r['status'],
                'isDefault' => (int) ($r['is_default'] ?? 0) === 1,
                'isPrimary' => (int) ($r['is_primary'] ?? 0) === 1,
            ];
        };

        return [
            'selectable' => array_map($fmt, $selectableRows),
            'filterable' => array_map($fmt, $filterRows),
        ];
    }

    /**
     * Checks if a user/owner is permitted to create new addresses on a given active domain.
     *
     * @return array{id: int, domain: string, status: string}
     */
    public function assertCanUseDomainForCreate(int $ownerId, string $role, string $domainName): array
    {
        $normalized = AddressValidator::normalizeDomain($domainName);
        $stmt = $this->pdo->prepare('SELECT id, domain, status, is_active FROM mail_domains WHERE domain = :domain LIMIT 1');
        $stmt->execute(['domain' => $normalized]);
        $dom = $stmt->fetch();

        if (!is_array($dom) || (string) $dom['status'] !== self::STATUS_ACTIVE || (int) $dom['is_active'] !== 1) {
            throw new RuntimeException('DOMAIN_NOT_ACTIVE');
        }

        if ($role !== 'owner') {
            $perm = $this->pdo->prepare(
                'SELECT 1 FROM owner_domain_permissions WHERE owner_id = :owner_id AND domain_id = :domain_id LIMIT 1'
            );
            $perm->execute(['owner_id' => $ownerId, 'domain_id' => (int) $dom['id']]);
            if ($perm->fetchColumn() === false) {
                throw new RuntimeException('DOMAIN_FORBIDDEN');
            }
        }

        return [
            'id' => (int) $dom['id'],
            'domain' => (string) $dom['domain'],
            'status' => (string) $dom['status'],
        ];
    }

    /**
     * Resolves an account's default selectable active domain if caller omits an explicit domain, or null when none allowed.
     */
    public function resolveDefaultSelectableDomain(int $ownerId, string $role): ?string
    {
        $scopes = $this->listAccountDomainScopes($ownerId, $role);
        return $scopes['selectable'][0]['domain'] ?? null;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createDomain(int $actorId, array $input, string $clientIp = '0.0.0.0'): array
    {
        $rawDomain = (string) ($input['domain'] ?? '');
        $validated = AddressValidator::validateMailDomain($rawDomain, $this->forbiddenSystemHosts());
        $ascii = $validated['ascii'];

        $displayName = $this->sanitizeDisplayName($input['displayName'] ?? null);
        $allowedUserIds = $this->normalizeUserIdList($input['allowedUserIds'] ?? []);

        $this->pdo->beginTransaction();
        try {
            $dupStmt = $this->pdo->prepare('SELECT id FROM mail_domains WHERE domain = :domain LIMIT 1 FOR UPDATE');
            $dupStmt->execute(['domain' => $ascii]);
            if ($dupStmt->fetchColumn() !== false) {
                $this->pdo->rollBack();
                throw new RuntimeException('DOMAIN_CONFLICT');
            }

            $ins = $this->pdo->prepare(
                'INSERT INTO mail_domains (
                    domain, status, is_active, is_primary, is_default, display_name, created_at, updated_at
                 ) VALUES (
                    :domain, \'pending_dns\', 0, 0, 0, :display_name, UTC_TIMESTAMP(), UTC_TIMESTAMP()
                 )'
            );
            $ins->execute([
                'domain' => $ascii,
                'display_name' => $displayName,
            ]);
            $domainId = (int) $this->pdo->lastInsertId();

            if ($allowedUserIds !== []) {
                $this->replaceDomainPermissionsTx($domainId, $allowedUserIds, $actorId);
            }

            $this->audit?->record($actorId, 'domain.create', 'mail_domain', (string) $domainId, null, [
                'domain' => $ascii,
                'status' => self::STATUS_PENDING_DNS,
                'displayName' => $displayName,
                'allowedUserIds' => $allowedUserIds,
            ], $clientIp);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $this->events?->log(
            EventLogger::CHANNEL_ADMIN,
            EventLogger::SEVERITY_INFO,
            'DOMAIN_CREATED',
            sprintf('Added mail domain %s in Pending DNS state.', $ascii),
            ['domainId' => $domainId, 'domain' => $ascii]
        );

        return $this->findById($domainId) ?? throw new RuntimeException('DOMAIN_NOT_FOUND');
    }

    /**
     * Updates display name, administrative status (activate/pause/resume/archive), default flag, or user permissions.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateDomain(int $actorId, int $domainId, array $input, string $clientIp = '0.0.0.0'): array
    {
        $existing = $this->findById($domainId);
        if ($existing === null) {
            throw new RuntimeException('DOMAIN_NOT_FOUND');
        }

        $nextStatus = (string) $existing['status'];
        if (isset($input['status']) && is_string($input['status'])) {
            $requested = strtolower(trim($input['status']));
            if (!in_array($requested, self::VALID_STATUSES, true)) {
                throw new \InvalidArgumentException('Invalid domain status.');
            }
            $nextStatus = $requested;
        }
        if (isset($input['action']) && is_string($input['action'])) {
            $act = strtolower(trim($input['action']));
            $nextStatus = match ($act) {
                'activate', 'resume' => self::STATUS_ACTIVE,
                'pause' => self::STATUS_PAUSED,
                'archive' => self::STATUS_ARCHIVED,
                'pending_dns' => self::STATUS_PENDING_DNS,
                default => throw new \InvalidArgumentException('Unknown domain action.'),
            };
        }

        $nextDisplayName = array_key_exists('displayName', $input)
            ? $this->sanitizeDisplayName($input['displayName'])
            : $existing['displayName'];
        $setDefault = array_key_exists('isDefault', $input) ? (bool) $input['isDefault'] : null;
        $allowedUserIds = array_key_exists('allowedUserIds', $input)
            ? $this->normalizeUserIdList($input['allowedUserIds'])
            : null;

        if ($nextStatus === self::STATUS_ACTIVE) {
            // Re-verify no conflict with configured Postfix system hosts before activating
            AddressValidator::validateMailDomain($existing['domain'], $this->forbiddenSystemHosts());
        }

        if ($setDefault === true && $nextStatus !== self::STATUS_ACTIVE) {
            throw new RuntimeException('DEFAULT_REQUIRES_ACTIVE_DOMAIN');
        }

        $this->pdo->beginTransaction();
        try {
            $curStmt = $this->pdo->prepare('SELECT * FROM mail_domains WHERE id = :id LIMIT 1 FOR UPDATE');
            $curStmt->execute(['id' => $domainId]);
            $curRow = $curStmt->fetch();
            if (!is_array($curRow)) {
                $this->pdo->rollBack();
                throw new RuntimeException('DOMAIN_NOT_FOUND');
            }

            $nextIsActive = $nextStatus === self::STATUS_ACTIVE ? 1 : 0;
            $nextIsDefault = $setDefault !== null
                ? ($setDefault ? 1 : 0)
                : ((int) $curRow['is_default'] === 1 && $nextIsActive === 1 ? 1 : 0);

            if ($nextIsDefault === 1) {
                $this->pdo->exec('UPDATE mail_domains SET is_default = 0 WHERE is_default = 1');
            }

            $deactivatedAtSql = match ($nextStatus) {
                self::STATUS_PAUSED, self::STATUS_ARCHIVED => ($curRow['deactivated_at'] ?? null) !== null ? (string) $curRow['deactivated_at'] : gmdate('Y-m-d H:i:s'),
                self::STATUS_ACTIVE, self::STATUS_PENDING_DNS => null,
            };
            $archivedAtSql = $nextStatus === self::STATUS_ARCHIVED
                ? (($curRow['archived_at'] ?? null) !== null ? (string) $curRow['archived_at'] : gmdate('Y-m-d H:i:s'))
                : null;

            $upd = $this->pdo->prepare(
                'UPDATE mail_domains
                 SET status = :status,
                     is_active = :is_active,
                     is_default = :is_default,
                     display_name = :display_name,
                     deactivated_at = :deactivated_at,
                     archived_at = :archived_at,
                     updated_at = UTC_TIMESTAMP()
                 WHERE id = :id'
            );
            $upd->execute([
                'status' => $nextStatus,
                'is_active' => $nextIsActive,
                'is_default' => $nextIsDefault,
                'display_name' => $nextDisplayName,
                'deactivated_at' => $deactivatedAtSql,
                'archived_at' => $archivedAtSql,
                'id' => $domainId,
            ]);

            if ($nextIsActive === 0 && (int) $curRow['is_default'] === 1) {
                $this->promoteFallbackDefaultDomainTx($domainId);
            }

            if ($allowedUserIds !== null) {
                $this->replaceDomainPermissionsTx($domainId, $allowedUserIds, $actorId);
            }

            $this->audit?->record($actorId, 'domain.update', 'mail_domain', (string) $domainId, [
                'status' => $existing['status'],
                'isDefault' => $existing['isDefault'],
                'displayName' => $existing['displayName'],
            ], [
                'status' => $nextStatus,
                'isDefault' => $nextIsDefault === 1,
                'displayName' => $nextDisplayName,
                'allowedUserIds' => $allowedUserIds,
            ], $clientIp);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        if ($existing['status'] !== $nextStatus) {
            $this->events?->log(
                EventLogger::CHANNEL_ADMIN,
                EventLogger::SEVERITY_INFO,
                'DOMAIN_STATUS_CHANGED',
                sprintf('Domain %s transitioned from %s to %s.', $existing['domain'], $existing['status'], $nextStatus),
                ['domainId' => $domainId, 'domain' => $existing['domain'], 'from' => $existing['status'], 'to' => $nextStatus]
            );
        }

        return $this->findById($domainId) ?? throw new RuntimeException('DOMAIN_NOT_FOUND');
    }

    /**
     * Inspects dependencies before deleting or archiving a domain.
     *
     * @return array<string, mixed>
     */
    public function inspectDependencies(int $domainId): array
    {
        $dom = $this->findById($domainId);
        if ($dom === null) {
            throw new RuntimeException('DOMAIN_NOT_FOUND');
        }

        $addrStmt = $this->pdo->prepare(
            'SELECT
                COUNT(*) AS total_addresses,
                SUM(CASE WHEN status = \'active\' AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()) THEN 1 ELSE 0 END) AS active_addresses,
                SUM(CASE WHEN status = \'paused\' THEN 1 ELSE 0 END) AS paused_addresses,
                SUM(CASE WHEN status = \'deleted\' THEN 1 ELSE 0 END) AS deleted_addresses
             FROM mail_addresses WHERE domain_id = :id'
        );
        $addrStmt->execute(['id' => $domainId]);
        $a = $addrStmt->fetch() ?: [];

        $msgStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS total_messages, SUM(CASE WHEN m.is_pinned = 1 THEN 1 ELSE 0 END) AS pinned_messages
             FROM messages m INNER JOIN mail_addresses a ON a.id = m.address_id
             WHERE a.domain_id = :id'
        );
        $msgStmt->execute(['id' => $domainId]);
        $m = $msgStmt->fetch() ?: [];

        $tombStmt = $this->pdo->prepare('SELECT COUNT(*) FROM address_tombstones WHERE domain_id = :id');
        $tombStmt->execute(['id' => $domainId]);
        $tombCount = (int) $tombStmt->fetchColumn();

        $permStmt = $this->pdo->prepare('SELECT COUNT(*) FROM owner_domain_permissions WHERE domain_id = :id');
        $permStmt->execute(['id' => $domainId]);
        $permCount = (int) $permStmt->fetchColumn();

        $totalAddr = (int) ($a['total_addresses'] ?? 0);
        $totalMsg = (int) ($m['total_messages'] ?? 0);

        return [
            'domainId' => $domainId,
            'domain' => $dom['domain'],
            'status' => $dom['status'],
            'isPrimary' => $dom['isPrimary'],
            'totalAddresses' => $totalAddr,
            'activeAddresses' => (int) ($a['active_addresses'] ?? 0),
            'pausedAddresses' => (int) ($a['paused_addresses'] ?? 0),
            'deletedAddresses' => (int) ($a['deleted_addresses'] ?? 0),
            'totalMessages' => $totalMsg,
            'pinnedMessages' => (int) ($m['pinned_messages'] ?? 0),
            'tombstonesCount' => $tombCount,
            'userPermissionsCount' => $permCount,
            'canHardDelete' => !$dom['isPrimary'] && $totalAddr === 0 && $totalMsg === 0 && $tombCount === 0,
        ];
    }

    /**
     * Archives a domain non-destructively (or hard-deletes ONLY when zero historical dependencies exist).
     *
     * @return array{mode: string, domain: array<string, mixed>|null, dependencies: array<string, mixed>}
     */
    public function deleteOrArchive(int $actorId, int $domainId, bool $allowArchiveFallback = false, string $clientIp = '0.0.0.0'): array
    {
        $deps = $this->inspectDependencies($domainId);

        if (!$deps['canHardDelete']) {
            if (!$allowArchiveFallback) {
                throw new RuntimeException('DOMAIN_HAS_DEPENDENCIES');
            }
            $archived = $this->updateDomain($actorId, $domainId, ['action' => 'archive'], $clientIp);
            return [
                'mode' => 'archived',
                'domain' => $archived,
                'dependencies' => $deps,
            ];
        }

        $this->pdo->beginTransaction();
        try {
            $delPerm = $this->pdo->prepare('DELETE FROM owner_domain_permissions WHERE domain_id = :id');
            $delPerm->execute(['id' => $domainId]);

            $del = $this->pdo->prepare('DELETE FROM mail_domains WHERE id = :id');
            $del->execute(['id' => $domainId]);
            if ($del->rowCount() === 0) {
                $this->pdo->rollBack();
                throw new RuntimeException('DOMAIN_NOT_FOUND');
            }

            $this->audit?->record($actorId, 'domain.delete', 'mail_domain', (string) $domainId, [
                'domain' => $deps['domain'],
            ], null, $clientIp);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'mode' => 'deleted',
            'domain' => null,
            'dependencies' => $deps,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function checkDns(int $actorId, int $domainId, bool $bypassRateLimit = false, string $clientIp = '0.0.0.0'): array
    {
        $checker = $this->dnsDiagnostics ?? new DnsDiagnosticService($this->pdo, $this->config);
        $report = $checker->checkDomain($domainId, $bypassRateLimit);
        $this->audit?->record($actorId, 'domain.dns_check', 'mail_domain', (string) $domainId, null, [
            'domain' => $report['domain'] ?? '',
            'status' => $report['status'] ?? 'unknown',
            'rateLimited' => (bool) ($report['rateLimited'] ?? false),
        ], $clientIp);

        return $report;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $domainId): ?array
    {
        foreach ($this->listAllDomains() as $dom) {
            if ((int) $dom['id'] === $domainId) {
                return $dom;
            }
        }
        return null;
    }

    /**
     * @return list<string>
     */
    private function forbiddenSystemHosts(): array
    {
        return [$this->config->mailHost];
    }

    private function sanitizeDisplayName(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = preg_replace('/[\x00-\x1f\x7f]+/', ' ', trim($raw)) ?? '';
        $trimmed = trim($trimmed);
        if ($trimmed === '') {
            return null;
        }
        return function_exists('mb_substr') ? mb_substr($trimmed, 0, 120) : substr($trimmed, 0, 120);
    }

    /**
     * @return list<int>
     */
    private function normalizeUserIdList(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('allowedUserIds must be an array of user IDs.');
        }
        $ids = [];
        foreach ($raw as $v) {
            if (!is_int($v) && !(is_string($v) && ctype_digit($v))) {
                throw new \InvalidArgumentException('Invalid user identifier in domain assignments.');
            }
            $id = (int) $v;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * @param list<int> $userIds
     */
    private function replaceDomainPermissionsTx(int $domainId, array $userIds, int $actorId): void
    {
        $del = $this->pdo->prepare('DELETE FROM owner_domain_permissions WHERE domain_id = :domain_id');
        $del->execute(['domain_id' => $domainId]);

        if ($userIds === []) {
            return;
        }

        $ph = implode(',', array_fill(0, count($userIds), '?'));
        $validStmt = $this->pdo->prepare("SELECT id FROM owners WHERE id IN ({$ph})");
        $validStmt->execute($userIds);
        $existingIds = array_map('intval', $validStmt->fetchAll(PDO::FETCH_COLUMN));

        if (count($existingIds) !== count($userIds)) {
            throw new RuntimeException('USER_NOT_FOUND');
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO owner_domain_permissions (owner_id, domain_id, granted_by_owner_id, created_at)
             VALUES (:owner_id, :domain_id, :granter_id, UTC_TIMESTAMP())'
        );
        foreach ($existingIds as $uid) {
            $ins->execute([
                'owner_id' => $uid,
                'domain_id' => $domainId,
                'granter_id' => $actorId,
            ]);
        }
    }

    private function promoteFallbackDefaultDomainTx(int $excludedDomainId): void
    {
        $nextStmt = $this->pdo->prepare(
            'SELECT id FROM mail_domains
             WHERE id <> :excluded AND status = \'active\' AND is_active = 1
             ORDER BY is_primary DESC, id ASC
             LIMIT 1'
        );
        $nextStmt->execute(['excluded' => $excludedDomainId]);
        $nextId = $nextStmt->fetchColumn();
        if ($nextId !== false) {
            $upd = $this->pdo->prepare('UPDATE mail_domains SET is_default = 1 WHERE id = :id');
            $upd->execute(['id' => (int) $nextId]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $allowedUsers
     * @return array<string, mixed>
     */
    private function formatDomainRow(array $row, array $allowedUsers): array
    {
        $domain = (string) $row['domain'];
        $summary = is_string($row['dns_last_summary_json'] ?? null)
            ? json_decode((string) $row['dns_last_summary_json'], true)
            : null;
        $lastReceived = $row['last_received_at'] !== null
            ? str_replace(' ', 'T', explode('.', (string) $row['last_received_at'])[0]) . 'Z'
            : null;
        $dnsChecked = $row['dns_last_checked_at'] !== null
            ? str_replace(' ', 'T', explode('.', (string) $row['dns_last_checked_at'])[0]) . 'Z'
            : null;

        return [
            'id' => (int) $row['id'],
            'domain' => $domain,
            'unicodeDomain' => AddressValidator::domainToDisplayUnicode($domain),
            'displayName' => $row['display_name'] !== null && $row['display_name'] !== '' ? (string) $row['display_name'] : null,
            'status' => (string) $row['status'],
            'isActive' => (string) $row['status'] === self::STATUS_ACTIVE && (int) $row['is_active'] === 1,
            'isPrimary' => (int) $row['is_primary'] === 1,
            'isDefault' => (int) ($row['is_default'] ?? 0) === 1,
            'addressesCount' => (int) ($row['non_deleted_addresses'] ?? 0),
            'activeAddressesCount' => (int) ($row['active_addresses'] ?? 0),
            'totalAddressesAll' => (int) ($row['total_addresses_all'] ?? 0),
            'messagesCount' => (int) ($row['messages_count'] ?? 0),
            'tombstonesCount' => (int) ($row['tombstones_count'] ?? 0),
            'allowedUsersCount' => count($allowedUsers),
            'allowedUsers' => $allowedUsers,
            'lastReceivedAtUtc' => $lastReceived,
            'dnsLastCheckedAtUtc' => $dnsChecked,
            'dnsLastStatus' => $row['dns_last_status'] !== null ? (string) $row['dns_last_status'] : 'unchecked',
            'dnsSummary' => is_array($summary) ? $summary : null,
            'expectedMailHost' => $this->config->mailHost,
            'ipv6Enabled' => $this->config->mailHostIpv6Enabled,
            'createdAtUtc' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
            'updatedAtUtc' => $row['updated_at'] !== null ? str_replace(' ', 'T', (string) $row['updated_at']) . 'Z' : null,
            'deactivatedAtUtc' => $row['deactivated_at'] !== null ? str_replace(' ', 'T', (string) $row['deactivated_at']) . 'Z' : null,
            'archivedAtUtc' => $row['archived_at'] !== null ? str_replace(' ', 'T', (string) $row['archived_at']) . 'Z' : null,
        ];
    }
}
