<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\StorageQuotaService;
use PDO;

/**
 * Idempotent TTL expiration, unpinned message cleanup, tombstone updates, and orphan file removal.
 */
final class RetentionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly FileStorage $storage,
    ) {
    }

    /**
     * @return array{expiredTombstones: int, deletedMessages: int, deletedFiles: int, purgedOrphans: int}
     */
    public function runCleanup(): array
    {
        $expiredTombstones = $this->markExpiredTombstones();
        [$deletedMessages, $deletedFiles] = $this->deleteExpiredUnpinnedMessages();

        $referencedKeys = $this->collectAllReferencedStorageKeys();
        $purgedOrphans = $this->storage->purgeOrphans($referencedKeys);

        $this->pdo->exec('DELETE FROM auth_rate_limits WHERE first_attempt_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)');
        $this->pdo->exec('DELETE FROM storage_reservations WHERE expires_at <= UTC_TIMESTAMP()');
        (new StorageQuotaService($this->pdo, ''))->reconcileCommittedBytes($this->storage->getUsedBytes());

        return [
            'expiredTombstones' => $expiredTombstones,
            'deletedMessages' => $deletedMessages,
            'deletedFiles' => $deletedFiles,
            'purgedOrphans' => $purgedOrphans,
        ];
    }

    private function markExpiredTombstones(): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE address_tombstones t
             INNER JOIN mail_addresses a ON a.full_address = t.full_address
             SET t.reason = \'expired\', t.recorded_at = UTC_TIMESTAMP()
             WHERE t.reason = \'issued\'
               AND a.status <> \'deleted\'
               AND a.expires_at IS NOT NULL
               AND a.expires_at <= UTC_TIMESTAMP()'
        );
        $stmt->execute();

        return $stmt->rowCount();
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function deleteExpiredUnpinnedMessages(): array
    {
        $this->pdo->beginTransaction();
        try {
            // Lock candidate unpinned messages belonging to expired or deleted addresses to avoid racing with pinning
            $selectStmt = $this->pdo->query(
                'SELECT m.id, m.raw_eml_key
                 FROM messages m
                 INNER JOIN mail_addresses a ON a.id = m.address_id
                 WHERE m.is_pinned = 0
                   AND (
                       a.status = \'deleted\'
                       OR (a.expires_at IS NOT NULL AND a.expires_at <= UTC_TIMESTAMP())
                   )
                 LIMIT 500
                 FOR UPDATE'
            );
            $rows = $selectStmt->fetchAll();
            if ($rows === []) {
                $this->pdo->commit();
                return [0, 0];
            }

            $ids = [];
            $keys = [];
            foreach ($rows as $row) {
                $ids[] = (int) $row['id'];
                if ($row['raw_eml_key'] !== null) {
                    $keys[] = (string) $row['raw_eml_key'];
                }
            }

            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $attStmt = $this->pdo->prepare("SELECT storage_key FROM message_attachments WHERE message_id IN ({$placeholders})");
            $attStmt->execute($ids);
            foreach ($attStmt->fetchAll(PDO::FETCH_COLUMN) as $k) {
                $keys[] = (string) $k;
            }

            $delStmt = $this->pdo->prepare("DELETE FROM messages WHERE id IN ({$placeholders}) AND is_pinned = 0");
            $delStmt->execute($ids);
            $deletedCount = $delStmt->rowCount();

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $deletedFiles = 0;
        foreach (array_unique($keys) as $key) {
            $this->storage->deleteByKey($key);
            $deletedFiles++;
        }

        return [$deletedCount, $deletedFiles];
    }

    /**
     * @return array<string, true>
     */
    private function collectAllReferencedStorageKeys(): array
    {
        $keys = [];
        foreach ($this->pdo->query('SELECT raw_eml_key FROM messages WHERE raw_eml_key IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $k) {
            $keys[(string) $k] = true;
        }
        foreach ($this->pdo->query('SELECT storage_key FROM message_attachments')->fetchAll(PDO::FETCH_COLUMN) as $k) {
            $keys[(string) $k] = true;
        }

        return $keys;
    }
}
