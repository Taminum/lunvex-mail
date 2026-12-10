<?php

declare(strict_types=1);

namespace LunvexMail\Address;

use DateTimeImmutable;
use DateTimeZone;
use LunvexMail\Storage\StorageQuotaService;
use PDO;
use RuntimeException;

/**
 * Manages personal and temporary email addresses with tombstone protection and strict UTC/NULL TTL semantics.
 */
final class AddressRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Lists non-deleted addresses (and deleted addresses that still retain pinned archive messages) for the owner.
     *
     * @return list<array<string, mixed>>
     */
    public function listForOwner(int $ownerId): array
    {
        $sql = 'SELECT a.id, a.local_part, a.full_address, a.site_domain, a.collection_id, a.ttl_preset, a.status,
                       a.created_at, a.expires_at, a.paused_at, a.deleted_at,
                       d.domain, d.status AS domain_status,
                       c.name AS collection_name, c.slug_key AS collection_slug,
                       (SELECT COUNT(*) FROM messages m WHERE m.address_id = a.id AND m.is_read = 0 AND m.is_spam = 0) AS unread_count,
                       (SELECT COUNT(*) FROM messages m WHERE m.address_id = a.id AND m.is_spam = 0) AS total_count,
                       (SELECT COUNT(*) FROM messages m WHERE m.address_id = a.id AND m.is_pinned = 1) AS pinned_count
                FROM mail_addresses a
                INNER JOIN mail_domains d ON d.id = a.domain_id
                LEFT JOIN address_collections c ON c.id = a.collection_id AND c.owner_id = a.owner_id
                WHERE a.owner_id = :owner_id
                  AND (a.status <> \'deleted\' OR EXISTS (SELECT 1 FROM messages mp WHERE mp.address_id = a.id AND mp.is_pinned = 1))
                ORDER BY
                  CASE
                    WHEN a.status = \'active\' AND (a.expires_at IS NULL OR a.expires_at > UTC_TIMESTAMP()) THEN 0
                    WHEN a.status = \'paused\' THEN 1
                    ELSE 2
                  END ASC,
                  a.created_at DESC,
                  a.id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['owner_id' => $ownerId]);

        return array_map([$this, 'formatAddressRow'], $stmt->fetchAll());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOwned(int $ownerId, int $addressId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.id, a.local_part, a.full_address, a.site_domain, a.collection_id, a.ttl_preset, a.status,
                    a.created_at, a.expires_at, a.paused_at, a.deleted_at, d.domain, d.status AS domain_status,
                    c.name AS collection_name, c.slug_key AS collection_slug,
                    (SELECT COUNT(*) FROM messages m WHERE m.address_id = a.id AND m.is_read = 0 AND m.is_spam = 0) AS unread_count,
                    (SELECT COUNT(*) FROM messages m WHERE m.address_id = a.id AND m.is_spam = 0) AS total_count,
                    (SELECT COUNT(*) FROM messages m WHERE m.address_id = a.id AND m.is_pinned = 1) AS pinned_count
             FROM mail_addresses a
             INNER JOIN mail_domains d ON d.id = a.domain_id
             LEFT JOIN address_collections c ON c.id = a.collection_id AND c.owner_id = a.owner_id
             WHERE a.id = :id AND a.owner_id = :owner_id
             LIMIT 1'
        );
        $stmt->execute(['id' => $addressId, 'owner_id' => $ownerId]);
        $row = $stmt->fetch();

        return is_array($row) ? $this->formatAddressRow($row) : null;
    }

    /**
     * Creates either a random or manual address with domain permission enforcement,
     * transactional active address cap check, and global tombstone collision protection.
     *
     * @param list<string> $extraReserved
     * @param int|string|null $collectionSelection 'auto', 'none'/null, or explicit collection ID
     * @return array<string, mixed>
     */
    public function create(
        int $ownerId,
        string $primaryDomain,
        bool $random,
        ?string $manualLocalPart,
        TtlPreset $preset,
        ?string $siteDomainInput,
        int $randomLocalPartLength = 10,
        array $extraReserved = [],
        int $maxActiveAddresses = 0,
        int|string|null $collectionSelection = null,
        bool $enforceDomainPermission = true,
    ): array {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $nowSql = $now->format('Y-m-d H:i:s');
        $expiresSql = $preset->computeExpiresAtSql($now);

        $this->pdo->beginTransaction();
        try {
            // Lock owner row first, then verify domain & domain ACL atomically to prevent pause/revoke races
            $ownerStmt = $this->pdo->prepare(
                'SELECT role, status, max_active_addresses FROM owners WHERE id = :id LIMIT 1 FOR UPDATE'
            );
            $ownerStmt->execute(['id' => $ownerId]);
            $ownerRow = $ownerStmt->fetch();
            if (!is_array($ownerRow) || (string) ($ownerRow['status'] ?? 'active') !== 'active') {
                throw new RuntimeException('ACCOUNT_PAUSED');
            }
            $ownerRole = (string) ($ownerRow['role'] ?? 'owner');

            $domainRow = $this->getDomainForCreate($ownerId, $ownerRole, $primaryDomain, $enforceDomainPermission, true);
            $siteDomain = AddressValidator::normalizeSiteDomain($siteDomainInput);

            $collectionsRepo = new CollectionRepository($this->pdo);
            $resolvedCollectionId = null;
            if ($collectionSelection === 'auto') {
                $resolvedCollectionId = $collectionsRepo->resolveAutoCollectionId($ownerId, $preset);
            } elseif (is_int($collectionSelection) && $collectionSelection > 0) {
                if ($collectionsRepo->findOwned($ownerId, $collectionSelection) === null) {
                    throw new RuntimeException('COLLECTION_NOT_FOUND');
                }
                $resolvedCollectionId = $collectionSelection;
            } elseif (is_string($collectionSelection) && ctype_digit($collectionSelection) && (int) $collectionSelection > 0) {
                $cid = (int) $collectionSelection;
                if ($collectionsRepo->findOwned($ownerId, $cid) === null) {
                    throw new RuntimeException('COLLECTION_NOT_FOUND');
                }
                $resolvedCollectionId = $cid;
            }

            $ownerMax = $ownerRow['max_active_addresses'] !== null ? (int) $ownerRow['max_active_addresses'] : 0;
            $effectiveMaxActive = $ownerMax > 0 ? $ownerMax : $maxActiveAddresses;

            if ($effectiveMaxActive > 0) {
                $cntStmt = $this->pdo->prepare(
                    'SELECT COUNT(*) FROM mail_addresses
                     WHERE owner_id = :owner_id AND status IN (\'active\', \'paused\')
                       AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())'
                );
                $cntStmt->execute(['owner_id' => $ownerId]);
                if ((int) $cntStmt->fetchColumn() >= $effectiveMaxActive) {
                    throw new RuntimeException('MAX_ACTIVE_ADDRESSES_REACHED');
                }
            }

            if ($random) {
                $localPart = $this->pickUnusedRandomLocalPart($domainRow['domain'], $randomLocalPartLength, $extraReserved);
            } else {
                $localPart = AddressValidator::normalizeManualLocalPart((string) $manualLocalPart, $extraReserved);
                $candidateFull = $localPart . '@' . $domainRow['domain'];
                if ($this->addressOrTombstoneExists($candidateFull)) {
                    throw new RuntimeException('ADDRESS_CONFLICT');
                }
            }

            $fullAddress = $localPart . '@' . $domainRow['domain'];

            $ins = $this->pdo->prepare(
                'INSERT INTO mail_addresses (
                    owner_id, domain_id, local_part, full_address, site_domain, collection_id,
                    ttl_preset, status, created_at, updated_at, expires_at
                ) VALUES (
                    :owner_id, :domain_id, :local_part, :full_address, :site_domain, :collection_id,
                    :ttl_preset, \'active\', :created_at, :updated_at, :expires_at
                )'
            );
            try {
                $ins->execute([
                    'owner_id' => $ownerId,
                    'domain_id' => $domainRow['id'],
                    'local_part' => $localPart,
                    'full_address' => $fullAddress,
                    'site_domain' => $siteDomain,
                    'collection_id' => $resolvedCollectionId,
                    'ttl_preset' => $preset->value,
                    'created_at' => $nowSql,
                    'updated_at' => $nowSql,
                    'expires_at' => $expiresSql,
                ]);
            } catch (\PDOException $pdoEx) {
                if ((string) $pdoEx->getCode() === '23000') {
                    throw new RuntimeException('ADDRESS_CONFLICT', 0, $pdoEx);
                }
                throw $pdoEx;
            }

            $addressId = (int) $this->pdo->lastInsertId();

            $tomb = $this->pdo->prepare(
                'INSERT INTO address_tombstones (full_address, domain_id, original_address_id, reason, recorded_at)
                 VALUES (:full_address, :domain_id, :addr_id, \'issued\', :recorded_at)
                 ON DUPLICATE KEY UPDATE original_address_id = VALUES(original_address_id)'
            );
            $tomb->execute([
                'full_address' => $fullAddress,
                'domain_id' => $domainRow['id'],
                'addr_id' => $addressId,
                'recorded_at' => $nowSql,
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $created = $this->findOwned($ownerId, $addressId);
        if ($created === null) {
            throw new RuntimeException('Created address could not be loaded.');
        }

        return $created;
    }

    /**
     * Explicitly updates TTL preset (including finite -> never and never -> finite transitions) without overwriting never with defaults.
     *
     * @return array<string, mixed>
     */
    public function updateTtl(int $ownerId, int $addressId, TtlPreset $preset): array
    {
        $existing = $this->findOwned($ownerId, $addressId);
        if ($existing === null || $existing['status'] === 'deleted') {
            throw new RuntimeException('ADDRESS_NOT_FOUND');
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $expiresSql = $preset->computeExpiresAtSql($now);

        $upd = $this->pdo->prepare(
            'UPDATE mail_addresses
             SET ttl_preset = :preset,
                 expires_at = :expires_at,
                 updated_at = :updated_at
             WHERE id = :id AND owner_id = :owner_id'
        );
        $upd->execute([
            'preset' => $preset->value,
            'expires_at' => $expiresSql,
            'updated_at' => $now->format('Y-m-d H:i:s'),
            'id' => $addressId,
            'owner_id' => $ownerId,
        ]);

        return $this->findOwned($ownerId, $addressId) ?? throw new RuntimeException('ADDRESS_NOT_FOUND');
    }

    /**
     * @return array<string, mixed>
     */
    public function setPaused(int $ownerId, int $addressId, bool $paused): array
    {
        $existing = $this->findOwned($ownerId, $addressId);
        if ($existing === null || $existing['status'] === 'deleted') {
            throw new RuntimeException('ADDRESS_NOT_FOUND');
        }

        $newStatus = $paused ? 'paused' : 'active';
        $upd = $this->pdo->prepare(
            'UPDATE mail_addresses
             SET status = :status,
                 paused_at = CASE WHEN :is_paused = 1 THEN UTC_TIMESTAMP() ELSE NULL END,
                 updated_at = UTC_TIMESTAMP()
             WHERE id = :id AND owner_id = :owner_id'
        );
        $upd->execute([
            'status' => $newStatus,
            'is_paused' => $paused ? 1 : 0,
            'id' => $addressId,
            'owner_id' => $ownerId,
        ]);

        return $this->findOwned($ownerId, $addressId) ?? throw new RuntimeException('ADDRESS_NOT_FOUND');
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Moves an owned non-deleted address to a collection or Uncategorized (null).
     *
     * @return array<string, mixed>
     */
    public function updateCollection(int $ownerId, int $addressId, ?int $collectionId): array
    {
        $existing = $this->findOwned($ownerId, $addressId);
        if ($existing === null || $existing['status'] === 'deleted') {
            throw new RuntimeException('ADDRESS_NOT_FOUND');
        }

        if ($collectionId !== null) {
            $collections = new CollectionRepository($this->pdo);
            if ($collections->findOwned($ownerId, $collectionId) === null) {
                throw new RuntimeException('COLLECTION_NOT_FOUND');
            }
        }

        $upd = $this->pdo->prepare(
            'UPDATE mail_addresses
             SET collection_id = :collection_id, updated_at = UTC_TIMESTAMP()
             WHERE id = :id AND owner_id = :owner_id'
        );
        $upd->execute([
            'collection_id' => $collectionId,
            'id' => $addressId,
            'owner_id' => $ownerId,
        ]);

        return $this->findOwned($ownerId, $addressId) ?? $existing;
    }

    /**
     * Marks an address deleted, records a tombstone, removes unpinned messages, and preserves pinned messages in the owner archive.
     *
     * @return array{deletedUnpinnedMessages: int, preservedPinnedMessages: int, storageKeysToDelete: list<string>}
     */
    public function deleteAddress(int $ownerId, int $addressId): array
    {
        $existing = $this->findOwned($ownerId, $addressId);
        if ($existing === null) {
            throw new RuntimeException('ADDRESS_NOT_FOUND');
        }

        $this->pdo->beginTransaction();
        try {
            $upd = $this->pdo->prepare(
                'UPDATE mail_addresses
                 SET status = \'deleted\', deleted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND owner_id = :owner_id'
            );
            $upd->execute(['id' => $addressId, 'owner_id' => $ownerId]);

            $tomb = $this->pdo->prepare(
                'UPDATE address_tombstones SET reason = \'deleted\', recorded_at = UTC_TIMESTAMP() WHERE full_address = :addr'
            );
            $tomb->execute(['addr' => $existing['fullAddress']]);

            // Collect file keys and byte sizes for unpinned messages before deleting DB rows
            [$keys, $freedBytes] = $this->collectUnpinnedStorageData($addressId);

            $delMsg = $this->pdo->prepare('DELETE FROM messages WHERE address_id = :id AND owner_id = :owner_id AND is_pinned = 0');
            $delMsg->execute(['id' => $addressId, 'owner_id' => $ownerId]);
            $deletedUnpinned = $delMsg->rowCount();

            (new StorageQuotaService($this->pdo, ''))->subtractCommittedBytes($freedBytes, $ownerId);

            $pinnedStmt = $this->pdo->prepare('SELECT COUNT(*) FROM messages WHERE address_id = :id AND owner_id = :owner_id AND is_pinned = 1');
            $pinnedStmt->execute(['id' => $addressId, 'owner_id' => $ownerId]);
            $preservedPinned = (int) $pinnedStmt->fetchColumn();

            $this->pdo->commit();

            return [
                'deletedUnpinnedMessages' => $deletedUnpinned,
                'preservedPinnedMessages' => $preservedPinned,
                'storageKeysToDelete' => $keys,
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array{0: list<string>, 1: int}
     */
    private function collectUnpinnedStorageData(int $addressId): array
    {
        $keys = [];
        $freedBytes = 0;
        $emlStmt = $this->pdo->prepare('SELECT raw_eml_key, raw_eml_size FROM messages WHERE address_id = :id AND is_pinned = 0 AND raw_eml_key IS NOT NULL');
        $emlStmt->execute(['id' => $addressId]);
        foreach ($emlStmt->fetchAll() as $row) {
            $keys[] = (string) $row['raw_eml_key'];
            $freedBytes += max(0, (int) $row['raw_eml_size']);
        }

        $attStmt = $this->pdo->prepare(
            'SELECT ma.storage_key, ma.size_bytes
             FROM message_attachments ma
             INNER JOIN messages m ON m.id = ma.message_id
             WHERE m.address_id = :id AND m.is_pinned = 0'
        );
        $attStmt->execute(['id' => $addressId]);
        foreach ($attStmt->fetchAll() as $row) {
            $keys[] = (string) $row['storage_key'];
            $freedBytes += max(0, (int) $row['size_bytes']);
        }

        return [$keys, $freedBytes];
    }

    /**
     * @param list<string> $extraReserved
     */
    private function pickUnusedRandomLocalPart(string $domain, int $length = 10, array $extraReserved = []): string
    {
        for ($i = 0; $i < 25; $i++) {
            $candidate = AddressValidator::generateRandomLocalPart($length);
            if (!AddressValidator::isReservedLocalPart($candidate, $extraReserved) && !$this->addressOrTombstoneExists($candidate . '@' . $domain)) {
                return $candidate;
            }
        }

        throw new RuntimeException('Unable to allocate unique random address after multiple attempts.');
    }

    private function addressOrTombstoneExists(string $fullAddress): bool
    {
        $addrStmt = $this->pdo->prepare('SELECT 1 FROM mail_addresses WHERE full_address = :addr LIMIT 1');
        $addrStmt->execute(['addr' => $fullAddress]);
        if ($addrStmt->fetchColumn() !== false) {
            return true;
        }

        $tombStmt = $this->pdo->prepare('SELECT 1 FROM address_tombstones WHERE full_address = :addr LIMIT 1');
        $tombStmt->execute(['addr' => $fullAddress]);
        return $tombStmt->fetchColumn() !== false;
    }

    /**
     * Resolves an active domain and verifies optional per-user permission cleanly.
     *
     * @return array{id: int, domain: string}
     */
    private function getDomainForCreate(
        int $ownerId,
        string $ownerRole,
        string $domain,
        bool $enforcePermission,
        bool $lockRow = false,
    ): array {
        $normalized = AddressValidator::normalizeDomain($domain);
        $sql = 'SELECT id, domain, status, is_active FROM mail_domains WHERE domain = :domain LIMIT 1';
        if ($lockRow) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['domain' => $normalized]);
        $row = $stmt->fetch();

        if (!is_array($row) || (int) $row['is_active'] !== 1 || (string) ($row['status'] ?? 'active') !== 'active') {
            throw new RuntimeException('DOMAIN_NOT_ACTIVE');
        }

        if ($enforcePermission && $ownerRole !== 'owner') {
            $permSql = 'SELECT 1 FROM owner_domain_permissions WHERE owner_id = :owner_id AND domain_id = :domain_id LIMIT 1';
            if ($lockRow) {
                $permSql .= ' FOR UPDATE';
            }
            $permStmt = $this->pdo->prepare($permSql);
            $permStmt->execute(['owner_id' => $ownerId, 'domain_id' => (int) $row['id']]);
            if ($permStmt->fetchColumn() === false) {
                throw new RuntimeException('DOMAIN_FORBIDDEN');
            }
        }

        return ['id' => (int) $row['id'], 'domain' => (string) $row['domain']];
    }

    /**
     * Cursor-paginated owner-scoped address list for the versioned v1 integration API.
     *
     * @param array{
     *   q?: string|null,
     *   domain?: string|null,
     *   collectionId?: int|string|null,
     *   status?: string|null,
     *   afterId?: int|null,
     *   limit?: int
     * } $filters
     * @return array{items: list<array<string, mixed>>, nextAfterId: int|null, hasMore: bool}
     */
    public function listPaginatedForOwner(int $ownerId, array $filters = []): array
    {
        $limit = min(50, max(1, (int) ($filters['limit'] ?? 30)));
        $where = [
            'a.owner_id = :owner_id',
            '(a.status <> \'deleted\' OR EXISTS (SELECT 1 FROM messages mp WHERE mp.address_id = a.id AND mp.is_pinned = 1))',
        ];
        $params = ['owner_id' => $ownerId];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where[] = '(a.full_address LIKE :q1 ESCAPE \'\\\\\' OR COALESCE(a.site_domain, \'\') LIKE :q2 ESCAPE \'\\\\\')';
            $params['q1'] = $like;
            $params['q2'] = $like;
        }

        $domain = trim((string) ($filters['domain'] ?? ''));
        if ($domain !== '' && $domain !== 'all') {
            try {
                $params['dom'] = AddressValidator::normalizeDomain($domain);
            } catch (\Throwable) {
                $params['dom'] = '__invalid_domain__';
            }
            $where[] = 'd.domain = :dom';
        }

        $colFilter = $filters['collectionId'] ?? null;
        if ($colFilter === 'uncategorized') {
            $where[] = 'a.collection_id IS NULL';
        } elseif (is_int($colFilter) && $colFilter > 0) {
            $where[] = 'a.collection_id = :cid';
            $params['cid'] = $colFilter;
        }

        $statusFilter = strtolower(trim((string) ($filters['status'] ?? 'all')));
        if ($statusFilter === 'active') {
            $where[] = 'a.status = \'active\' AND (a.expires_at IS NULL OR a.expires_at > UTC_TIMESTAMP())';
        } elseif ($statusFilter === 'paused') {
            $where[] = 'a.status = \'paused\'';
        } elseif ($statusFilter === 'expired') {
            $where[] = 'a.status = \'active\' AND a.expires_at IS NOT NULL AND a.expires_at <= UTC_TIMESTAMP()';
        }

        if (isset($filters['afterId']) && is_int($filters['afterId']) && $filters['afterId'] > 0) {
            $where[] = 'a.id < :after_id';
            $params['after_id'] = $filters['afterId'];
        }

        $fetchLimit = $limit + 1;
        $whereSql = implode(' AND ', $where);
        $sql = "SELECT a.id, a.local_part, a.full_address, a.site_domain, a.collection_id, a.ttl_preset, a.status,
                       a.created_at, a.expires_at, a.paused_at, a.deleted_at,
                       d.domain, d.status AS domain_status,
                       c.name AS collection_name, c.slug_key AS collection_slug,
                       (SELECT COUNT(*) FROM messages m WHERE m.address_id = a.id AND m.is_read = 0 AND m.is_spam = 0) AS unread_count,
                       (SELECT COUNT(*) FROM messages m WHERE m.address_id = a.id AND m.is_spam = 0) AS total_count,
                       (SELECT COUNT(*) FROM messages m WHERE m.address_id = a.id AND m.is_pinned = 1) AS pinned_count
                FROM mail_addresses a
                INNER JOIN mail_domains d ON d.id = a.domain_id
                LEFT JOIN address_collections c ON c.id = a.collection_id AND c.owner_id = a.owner_id
                WHERE {$whereSql}
                ORDER BY a.id DESC
                LIMIT {$fetchLimit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }
        $items = array_map([$this, 'formatAddressRow'], $rows);
        $last = $items !== [] ? $items[count($items) - 1]['id'] : null;

        return [
            'items' => $items,
            'nextAfterId' => $hasMore && is_int($last) ? $last : null,
            'hasMore' => $hasMore,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatAddressRow(array $row): array
    {
        $expiresAt = $row['expires_at'] !== null ? (string) $row['expires_at'] : null;
        $nowUtc = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $isExpired = $expiresAt !== null && $expiresAt <= $nowUtc;

        $effectiveState = match ((string) $row['status']) {
            'deleted' => 'deleted',
            'paused' => 'paused',
            default => $isExpired ? 'expired' : 'active',
        };
        $domain = (string) $row['domain'];

        return [
            'id' => (int) $row['id'],
            'localPart' => (string) $row['local_part'],
            'fullAddress' => (string) $row['full_address'],
            'domain' => $domain,
            'unicodeDomain' => AddressValidator::domainToDisplayUnicode($domain),
            'domainStatus' => (string) ($row['domain_status'] ?? 'active'),
            'siteDomain' => $row['site_domain'] !== null ? (string) $row['site_domain'] : null,
            'collectionId' => isset($row['collection_id']) && $row['collection_id'] !== null ? (int) $row['collection_id'] : null,
            'collectionName' => isset($row['collection_name']) && $row['collection_name'] !== null ? (string) $row['collection_name'] : null,
            'collectionSlug' => isset($row['collection_slug']) && $row['collection_slug'] !== null ? (string) $row['collection_slug'] : null,
            'ttlPreset' => (string) $row['ttl_preset'],
            'status' => (string) $row['status'],
            'effectiveState' => $effectiveState,
            'isPermanent' => $expiresAt === null,
            'isExpired' => $isExpired,
            'createdAtUtc' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
            'expiresAtUtc' => $expiresAt !== null ? str_replace(' ', 'T', $expiresAt) . 'Z' : null,
            'unreadCount' => (int) $row['unread_count'],
            'totalCount' => (int) $row['total_count'],
            'pinnedCount' => (int) $row['pinned_count'],
        ];
    }
}
