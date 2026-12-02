<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\StorageQuotaService;
use PDO;

/**
 * Idempotent TTL expiration, separated archive/spam message retention (strictly preserving pinned archive),
 * tombstone updates, dry-run cleanup previews, and orphan file removal.
 */
final class RetentionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly FileStorage $storage,
        private readonly ?PolicyService $policyService = null,
        private readonly ?EventLogger $events = null,
    ) {
    }

    /**
     * Previews cleanup candidates across expired-address, deleted-address archive, and spam quarantine cohorts.
     *
     * @return array{expiredMessages: int, deletedArchiveMessages: int, spamMessages: int, totalMessages: int, estimatedFreedBytes: int}
     */
    public function previewCleanup(): array
    {
        [$expDays, $delDays, $spamDays] = $this->resolveRetentionDays();

        $expSql = 'SELECT COUNT(*) AS cnt, COALESCE(SUM(CASE WHEN m.raw_eml_key IS NOT NULL THEN m.raw_eml_size ELSE 0 END), 0) AS eml_bytes
                   FROM messages m INNER JOIN mail_addresses a ON a.id = m.address_id
                   WHERE m.is_pinned = 0 AND m.is_spam = 0 AND a.status <> \'deleted\'
                     AND a.expires_at IS NOT NULL AND DATE_ADD(a.expires_at, INTERVAL :d DAY) <= UTC_TIMESTAMP()';
        $expStmt = $this->pdo->prepare($expSql);
        $expStmt->bindValue(':d', $expDays, PDO::PARAM_INT);
        $expStmt->execute();
        $expRow = $expStmt->fetch() ?: [];

        $delSql = 'SELECT COUNT(*) AS cnt, COALESCE(SUM(CASE WHEN m.raw_eml_key IS NOT NULL THEN m.raw_eml_size ELSE 0 END), 0) AS eml_bytes
                   FROM messages m INNER JOIN mail_addresses a ON a.id = m.address_id
                   WHERE m.is_pinned = 0 AND m.is_spam = 0 AND a.status = \'deleted\'
                     AND (a.deleted_at IS NULL OR DATE_ADD(a.deleted_at, INTERVAL :d DAY) <= UTC_TIMESTAMP())';
        $delStmt = $this->pdo->prepare($delSql);
        $delStmt->bindValue(':d', $delDays, PDO::PARAM_INT);
        $delStmt->execute();
        $delRow = $delStmt->fetch() ?: [];

        $spamSql = 'SELECT COUNT(*) AS cnt, COALESCE(SUM(CASE WHEN m.raw_eml_key IS NOT NULL THEN m.raw_eml_size ELSE 0 END), 0) AS eml_bytes
                    FROM messages m
                    WHERE m.is_pinned = 0 AND m.is_spam = 1
                      AND DATE_ADD(m.received_at, INTERVAL :d DAY) <= UTC_TIMESTAMP()';
        $spamStmt = $this->pdo->prepare($spamSql);
        $spamStmt->bindValue(':d', $spamDays, PDO::PARAM_INT);
        $spamStmt->execute();
        $spamRow = $spamStmt->fetch() ?: [];

        $attBytesStmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(ma.size_bytes), 0)
             FROM message_attachments ma
             INNER JOIN messages m ON m.id = ma.message_id
             INNER JOIN mail_addresses a ON a.id = m.address_id
             WHERE m.is_pinned = 0 AND (
                (m.is_spam = 0 AND a.status <> \'deleted\' AND a.expires_at IS NOT NULL AND DATE_ADD(a.expires_at, INTERVAL :d1 DAY) <= UTC_TIMESTAMP())
                OR (m.is_spam = 0 AND a.status = \'deleted\' AND (a.deleted_at IS NULL OR DATE_ADD(a.deleted_at, INTERVAL :d2 DAY) <= UTC_TIMESTAMP()))
                OR (m.is_spam = 1 AND DATE_ADD(m.received_at, INTERVAL :d3 DAY) <= UTC_TIMESTAMP())
             )'
        );
        $attBytesStmt->bindValue(':d1', $expDays, PDO::PARAM_INT);
        $attBytesStmt->bindValue(':d2', $delDays, PDO::PARAM_INT);
        $attBytesStmt->bindValue(':d3', $spamDays, PDO::PARAM_INT);
        $attBytesStmt->execute();
        $attBytes = (int) $attBytesStmt->fetchColumn();

        $cExp = (int) ($expRow['cnt'] ?? 0);
        $cDel = (int) ($delRow['cnt'] ?? 0);
        $cSpam = (int) ($spamRow['cnt'] ?? 0);
        $emlBytes = (int) ($expRow['eml_bytes'] ?? 0) + (int) ($delRow['eml_bytes'] ?? 0) + (int) ($spamRow['eml_bytes'] ?? 0);

        return [
            'expiredMessages' => $cExp,
            'deletedArchiveMessages' => $cDel,
            'spamMessages' => $cSpam,
            'totalMessages' => $cExp + $cDel + $cSpam,
            'estimatedFreedBytes' => $emlBytes + $attBytes,
        ];
    }

    /**
     * @return array{expiredTombstones: int, deletedMessages: int, deletedSpamMessages: int, deletedFiles: int, purgedOrphans: int, ranAtUtc: string}
     */
    public function runCleanup(): array
    {
        [$expDays, $delDays, $spamDays] = $this->resolveRetentionDays();

        $expiredTombstones = $this->markExpiredTombstones();
        [$deletedNonSpam, $deletedNonSpamFiles] = $this->deleteEligibleMessagesBatch($expDays, $delDays, false);
        [$deletedSpam, $deletedSpamFiles] = $this->deleteEligibleMessagesBatch($expDays, $delDays, true, $spamDays);

        $referencedKeys = $this->collectAllReferencedStorageKeys();
        $purgedOrphans = $this->storage->purgeOrphans($referencedKeys);

        $this->pdo->exec('DELETE FROM auth_rate_limits WHERE first_attempt_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)');
        $this->pdo->exec('DELETE FROM storage_reservations WHERE expires_at <= UTC_TIMESTAMP()');
        $this->events?->pruneOlderThanDays(90);
        (new StorageQuotaService($this->pdo, ''))->reconcileCommittedBytes($this->storage->getUsedBytes());

        $report = [
            'expiredTombstones' => $expiredTombstones,
            'deletedMessages' => $deletedNonSpam,
            'deletedSpamMessages' => $deletedSpam,
            'deletedFiles' => $deletedNonSpamFiles + $deletedSpamFiles,
            'purgedOrphans' => $purgedOrphans,
            'ranAtUtc' => gmdate('Y-m-d\TH:i:s\Z'),
        ];

        $this->saveLastCleanupSnapshot($report);
        if ($deletedNonSpam > 0 || $deletedSpam > 0 || $purgedOrphans > 0) {
            $this->events?->log(
                EventLogger::CHANNEL_CLEANUP,
                EventLogger::SEVERITY_INFO,
                'CLEANUP_COMPLETED',
                sprintf('Removed %d expired/archive and %d spam unpinned messages (%d files, %d orphans).', $deletedNonSpam, $deletedSpam, $report['deletedFiles'], $purgedOrphans),
                $report
            );
        }

        return $report;
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function resolveRetentionDays(): array
    {
        if ($this->policyService === null) {
            return [0, 0, 14];
        }
        $ret = $this->policyService->getEffectivePolicy()['retention'] ?? [];
        return [
            max(0, (int) ($ret['expiredMessageRetentionDays'] ?? 0)),
            max(0, (int) ($ret['deletedAddressArchiveDays'] ?? 0)),
            max(1, (int) ($ret['spamRetentionDays'] ?? 14)),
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
    private function deleteEligibleMessagesBatch(int $expDays, int $delDays, bool $spamCohort, int $spamDays = 14): array
    {
        $this->pdo->beginTransaction();
        try {
            if ($spamCohort) {
                $selectStmt = $this->pdo->prepare(
                    'SELECT m.id, m.raw_eml_key
                     FROM messages m
                     WHERE m.is_pinned = 0
                       AND m.is_spam = 1
                       AND DATE_ADD(m.received_at, INTERVAL :sd DAY) <= UTC_TIMESTAMP()
                     LIMIT 500
                     FOR UPDATE'
                );
                $selectStmt->bindValue(':sd', $spamDays, PDO::PARAM_INT);
            } else {
                $selectStmt = $this->pdo->prepare(
                    'SELECT m.id, m.raw_eml_key
                     FROM messages m
                     INNER JOIN mail_addresses a ON a.id = m.address_id
                     WHERE m.is_pinned = 0
                       AND m.is_spam = 0
                       AND (
                           (a.status = \'deleted\' AND (a.deleted_at IS NULL OR DATE_ADD(a.deleted_at, INTERVAL :dd DAY) <= UTC_TIMESTAMP()))
                           OR (a.status <> \'deleted\' AND a.expires_at IS NOT NULL AND DATE_ADD(a.expires_at, INTERVAL :ed DAY) <= UTC_TIMESTAMP())
                       )
                     LIMIT 500
                     FOR UPDATE'
                );
                $selectStmt->bindValue(':dd', $delDays, PDO::PARAM_INT);
                $selectStmt->bindValue(':ed', $expDays, PDO::PARAM_INT);
            }
            $selectStmt->execute();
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
     * @param array<string, mixed> $report
     */
    private function saveLastCleanupSnapshot(array $report): void
    {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO collector_snapshots (snapshot_key, payload_json, collected_at)
                 VALUES (\'last_cleanup\', :json, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), collected_at = UTC_TIMESTAMP()'
            );
            $stmt->execute(['json' => json_encode($report, JSON_THROW_ON_ERROR)]);
        } catch (\Throwable) {
            // Ignore snapshot errors during partial migrations
        }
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
