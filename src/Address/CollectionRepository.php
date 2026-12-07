<?php

declare(strict_types=1);

namespace LunvexMail\Address;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Owner-scoped address collections repository.
 *
 * Each mailbox address belongs to at most one collection (or NULL = Uncategorized).
 * Default collections (Personal, Temporary, Work) are seeded at most once per owner;
 * deleted defaults are never recreated automatically.
 */
final class CollectionRepository
{
    public const MAX_NAME_LENGTH = 48;

    private const SEEDED_SETTING_KEY = 'collections_seeded';

    /** @var list<array{slug: string, name: string}> */
    private const SYSTEM_DEFAULTS = [
        ['slug' => 'personal', 'name' => 'Personal'],
        ['slug' => 'temporary', 'name' => 'Temporary'],
        ['slug' => 'work', 'name' => 'Work'],
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Seeds default Personal / Temporary / Work collections once for an owner if not already seeded.
     */
    public function seedDefaultsIfNeeded(int $ownerId): void
    {
        if ($ownerId <= 0) {
            return;
        }

        $flagStmt = $this->pdo->prepare(
            'SELECT setting_value FROM app_settings WHERE owner_id = :owner_id AND setting_key = :key LIMIT 1'
        );
        $flagStmt->execute(['owner_id' => $ownerId, 'key' => self::SEEDED_SETTING_KEY]);
        if ($flagStmt->fetchColumn() === '1') {
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $lockStmt = $this->pdo->prepare(
                'SELECT setting_value FROM app_settings WHERE owner_id = :owner_id AND setting_key = :key LIMIT 1 FOR UPDATE'
            );
            $lockStmt->execute(['owner_id' => $ownerId, 'key' => self::SEEDED_SETTING_KEY]);
            if ($lockStmt->fetchColumn() === '1') {
                $this->pdo->commit();
                return;
            }

            $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM address_collections WHERE owner_id = :owner_id FOR UPDATE');
            $countStmt->execute(['owner_id' => $ownerId]);
            $existingCount = (int) $countStmt->fetchColumn();

            if ($existingCount === 0) {
                $ins = $this->pdo->prepare(
                    'INSERT IGNORE INTO address_collections
                        (owner_id, slug_key, name, normalized_name, is_system_default, created_at, updated_at)
                     VALUES
                        (:owner_id, :slug, :name, :norm, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
                );
                foreach (self::SYSTEM_DEFAULTS as $def) {
                    $ins->execute([
                        'owner_id' => $ownerId,
                        'slug' => $def['slug'],
                        'name' => $def['name'],
                        'norm' => strtolower($def['name']),
                    ]);
                }
            }

            $mark = $this->pdo->prepare(
                'INSERT INTO app_settings (owner_id, setting_key, setting_value, updated_at)
                 VALUES (:owner_id, :key, \'1\', UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE setting_value = \'1\', updated_at = UTC_TIMESTAMP()'
            );
            $mark->execute(['owner_id' => $ownerId, 'key' => self::SEEDED_SETTING_KEY]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForOwner(int $ownerId): array
    {
        $this->seedDefaultsIfNeeded($ownerId);

        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.slug_key, c.name, c.is_system_default, c.created_at, c.updated_at,
                    COUNT(CASE WHEN a.status <> \'deleted\' THEN a.id END) AS address_count,
                    COUNT(CASE WHEN a.status IN (\'active\', \'paused\') AND (a.expires_at IS NULL OR a.expires_at > UTC_TIMESTAMP()) THEN a.id END) AS active_address_count,
                    COALESCE((
                        SELECT COUNT(*)
                        FROM messages m
                        INNER JOIN mail_addresses a2 ON a2.id = m.address_id
                        WHERE a2.owner_id = c.owner_id
                          AND a2.collection_id = c.id
                          AND m.is_read = 0
                          AND m.is_spam = 0
                    ), 0) AS unread_count
             FROM address_collections c
             LEFT JOIN mail_addresses a ON a.collection_id = c.id AND a.owner_id = c.owner_id
             WHERE c.owner_id = :owner_id
             GROUP BY c.id, c.slug_key, c.name, c.is_system_default, c.created_at, c.updated_at
             ORDER BY
                CASE c.slug_key
                    WHEN \'personal\' THEN 1
                    WHEN \'temporary\' THEN 2
                    WHEN \'work\' THEN 3
                    ELSE 4
                END,
                c.name ASC,
                c.id ASC'
        );
        $stmt->execute(['owner_id' => $ownerId]);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = $this->formatCollectionRow($row);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOwned(int $ownerId, int $collectionId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.slug_key, c.name, c.is_system_default, c.created_at, c.updated_at,
                    (SELECT COUNT(*) FROM mail_addresses a WHERE a.owner_id = c.owner_id AND a.collection_id = c.id AND a.status <> \'deleted\') AS address_count,
                    (SELECT COUNT(*) FROM mail_addresses a WHERE a.owner_id = c.owner_id AND a.collection_id = c.id AND a.status IN (\'active\', \'paused\') AND (a.expires_at IS NULL OR a.expires_at > UTC_TIMESTAMP())) AS active_address_count,
                    (SELECT COUNT(*) FROM messages m INNER JOIN mail_addresses a2 ON a2.id = m.address_id WHERE a2.owner_id = c.owner_id AND a2.collection_id = c.id AND m.is_read = 0 AND m.is_spam = 0) AS unread_count
             FROM address_collections c
             WHERE c.id = :id AND c.owner_id = :owner_id
             LIMIT 1'
        );
        $stmt->execute(['id' => $collectionId, 'owner_id' => $ownerId]);
        $row = $stmt->fetch();

        return is_array($row) ? $this->formatCollectionRow($row) : null;
    }

    /**
     * Resolves Auto collection target: permanent -> Personal (if present), finite TTL -> Temporary (if present),
     * falling back safely to NULL (Uncategorized) if that default collection was deleted.
     */
    public function resolveAutoCollectionId(int $ownerId, TtlPreset $preset): ?int
    {
        $this->seedDefaultsIfNeeded($ownerId);

        $slug = $preset === TtlPreset::Never ? 'personal' : 'temporary';
        $stmt = $this->pdo->prepare(
            'SELECT id FROM address_collections WHERE owner_id = :owner_id AND slug_key = :slug LIMIT 1'
        );
        $stmt->execute(['owner_id' => $ownerId, 'slug' => $slug]);
        $id = $stmt->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function create(int $ownerId, string $rawName): array
    {
        $this->seedDefaultsIfNeeded($ownerId);
        ['name' => $name, 'normalized' => $normalized] = $this->validateAndNormalizeName($rawName);

        $dup = $this->pdo->prepare(
            'SELECT id FROM address_collections WHERE owner_id = :owner_id AND normalized_name = :norm LIMIT 1'
        );
        $dup->execute(['owner_id' => $ownerId, 'norm' => $normalized]);
        if ($dup->fetchColumn() !== false) {
            throw new RuntimeException('COLLECTION_CONFLICT');
        }

        try {
            $ins = $this->pdo->prepare(
                'INSERT INTO address_collections
                    (owner_id, slug_key, name, normalized_name, is_system_default, created_at, updated_at)
                 VALUES
                    (:owner_id, NULL, :name, :norm, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );
            $ins->execute([
                'owner_id' => $ownerId,
                'name' => $name,
                'norm' => $normalized,
            ]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new RuntimeException('COLLECTION_CONFLICT', 0, $e);
            }
            throw $e;
        }

        $created = $this->findOwned($ownerId, (int) $this->pdo->lastInsertId());
        if ($created === null) {
            throw new RuntimeException('Failed reading created collection.');
        }

        return $created;
    }

    /**
     * @return array<string, mixed>
     */
    public function rename(int $ownerId, int $collectionId, string $rawName): array
    {
        $existing = $this->findOwned($ownerId, $collectionId);
        if ($existing === null) {
            throw new RuntimeException('COLLECTION_NOT_FOUND');
        }

        ['name' => $name, 'normalized' => $normalized] = $this->validateAndNormalizeName($rawName);

        $dup = $this->pdo->prepare(
            'SELECT id FROM address_collections WHERE owner_id = :owner_id AND normalized_name = :norm AND id <> :id LIMIT 1'
        );
        $dup->execute(['owner_id' => $ownerId, 'norm' => $normalized, 'id' => $collectionId]);
        if ($dup->fetchColumn() !== false) {
            throw new RuntimeException('COLLECTION_CONFLICT');
        }

        try {
            $upd = $this->pdo->prepare(
                'UPDATE address_collections
                 SET name = :name, normalized_name = :norm, updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND owner_id = :owner_id'
            );
            $upd->execute([
                'name' => $name,
                'norm' => $normalized,
                'id' => $collectionId,
                'owner_id' => $ownerId,
            ]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new RuntimeException('COLLECTION_CONFLICT', 0, $e);
            }
            throw $e;
        }

        return $this->findOwned($ownerId, $collectionId) ?? $existing;
    }

    /**
     * Deletes an owned collection while preserving all addresses and messages
     * by moving them safely to Uncategorized (collection_id = NULL).
     *
     * @return array{deletedCollectionId: int, movedAddressesCount: int}
     */
    public function delete(int $ownerId, int $collectionId): array
    {
        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->prepare(
                'SELECT id FROM address_collections WHERE id = :id AND owner_id = :owner_id LIMIT 1 FOR UPDATE'
            );
            $lock->execute(['id' => $collectionId, 'owner_id' => $ownerId]);
            if ($lock->fetchColumn() === false) {
                $this->pdo->rollBack();
                throw new RuntimeException('COLLECTION_NOT_FOUND');
            }

            $detach = $this->pdo->prepare(
                'UPDATE mail_addresses
                 SET collection_id = NULL, updated_at = UTC_TIMESTAMP()
                 WHERE owner_id = :owner_id AND collection_id = :collection_id'
            );
            $detach->execute(['owner_id' => $ownerId, 'collection_id' => $collectionId]);
            $movedCount = $detach->rowCount();

            $del = $this->pdo->prepare('DELETE FROM address_collections WHERE id = :id AND owner_id = :owner_id');
            $del->execute(['id' => $collectionId, 'owner_id' => $ownerId]);

            $this->pdo->commit();

            return [
                'deletedCollectionId' => $collectionId,
                'movedAddressesCount' => $movedCount,
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array{name: string, normalized: string}
     */
    public function validateAndNormalizeName(string $rawName): array
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($rawName));
        $name = is_string($collapsed) ? trim($collapsed) : trim($rawName);

        if ($name === '') {
            throw new InvalidArgumentException('Collection name is required.');
        }

        if (preg_match('/[\r\n\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $rawName) === 1) {
            throw new InvalidArgumentException('Collection name contains invalid control characters.');
        }

        if (mb_strlen($name, 'UTF-8') > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException(sprintf('Collection name must be at most %d characters.', self::MAX_NAME_LENGTH));
        }

        return [
            'name' => $name,
            'normalized' => mb_strtolower($name, 'UTF-8'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatCollectionRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'slugKey' => $row['slug_key'] !== null ? (string) $row['slug_key'] : null,
            'name' => (string) $row['name'],
            'isSystemDefault' => (int) $row['is_system_default'] === 1,
            'addressCount' => (int) ($row['address_count'] ?? 0),
            'activeAddressCount' => (int) ($row['active_address_count'] ?? 0),
            'unreadCount' => (int) ($row['unread_count'] ?? 0),
            'createdAtUtc' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
            'updatedAtUtc' => str_replace(' ', 'T', (string) $row['updated_at']) . 'Z',
        ];
    }
}
