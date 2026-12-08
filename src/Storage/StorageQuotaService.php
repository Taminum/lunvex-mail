<?php

declare(strict_types=1);

namespace LunvexMail\Storage;

use PDO;
use PDOException;
use Throwable;

/**
 * Provides atomic MariaDB-backed capacity reservations for concurrent mail ingest
 * and reconciles committed disk usage counters on deletions, cleanup, and restores.
 */
final class StorageQuotaService
{
    public const DEFAULT_MAX_LOCK_RETRIES = 10;

    private readonly int $maxLockRetries;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $storagePath,
        private readonly FilesystemProbeInterface $probe = new NativeFilesystemProbe(),
        int $maxLockRetries = self::DEFAULT_MAX_LOCK_RETRIES,
    ) {
        $this->maxLockRetries = max(1, $maxLockRetries);
    }

    /**
     * Atomically checks filesystem free space, global instance quota, AND optional per-user quota,
     * creating a short-lived reservation row with strict canonical lock order.
     *
     * @return array{ok: bool, token: string|null, reason: string|null}
     */
    public function reserveForIngest(
        int $neededBytes,
        int $effectiveQuotaBytes,
        int $diskReserveBytes,
        ?int $ownerId = null,
        int $ownerQuotaBytes = 0,
    ): array {
        $needed = max(0, $neededBytes);
        $ownTx = !$this->pdo->inTransaction();
        $maxAttempts = $ownTx ? $this->maxLockRetries : 1;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $token = bin2hex(random_bytes(16));
            if ($ownTx) {
                $this->pdo->beginTransaction();
            }

            try {
                // Canonical lock order: acquire storage_usage_counters(id=1) FIRST before per-owner counters or reservations
                $counterStmt = $this->pdo->query('SELECT committed_bytes FROM storage_usage_counters WHERE id = 1 FOR UPDATE');
                $committed = (int) ($counterStmt !== false ? $counterStmt->fetchColumn() : 0);

                $this->pdo->exec('DELETE FROM storage_reservations WHERE expires_at <= UTC_TIMESTAMP()');

                $resStmt = $this->pdo->query('SELECT COALESCE(SUM(reserved_bytes), 0) FROM storage_reservations WHERE expires_at > UTC_TIMESTAMP()');
                $reserved = (int) ($resStmt !== false ? $resStmt->fetchColumn() : 0);

                $freeDisk = $this->probe->getFreeSpace($this->storagePath);
                if ($freeDisk !== null && $diskReserveBytes > 0 && ($freeDisk - $needed) < $diskReserveBytes) {
                    if ($ownTx) {
                        $this->pdo->rollBack();
                    }
                    return [
                        'ok' => false,
                        'token' => null,
                        'reason' => sprintf(
                            'Insufficient host filesystem free space (%d bytes free) preserving %d-byte OS reserve.',
                            $freeDisk,
                            $diskReserveBytes
                        ),
                    ];
                }

                if ($effectiveQuotaBytes > 0 && ($committed + $reserved + $needed) > $effectiveQuotaBytes) {
                    if ($ownTx) {
                        $this->pdo->rollBack();
                    }
                    return [
                        'ok' => false,
                        'token' => null,
                        'reason' => sprintf(
                            'Application storage quota exceeded (%d committed + %d reserved + %d needed > %d limit).',
                            $committed,
                            $reserved,
                            $needed,
                            $effectiveQuotaBytes
                        ),
                    ];
                }

                if ($ownerId !== null && $ownerId > 0 && $ownerQuotaBytes > 0) {
                    $ownerCommitted = $this->lockAndReadOwnerCommittedBytes($ownerId);
                    $ownerResStmt = $this->pdo->prepare(
                        'SELECT COALESCE(SUM(reserved_bytes), 0) FROM storage_reservations
                         WHERE owner_id = :owner_id AND expires_at > UTC_TIMESTAMP()'
                    );
                    $ownerResStmt->execute(['owner_id' => $ownerId]);
                    $ownerReserved = (int) $ownerResStmt->fetchColumn();

                    if (($ownerCommitted + $ownerReserved + $needed) > $ownerQuotaBytes) {
                        if ($ownTx) {
                            $this->pdo->rollBack();
                        }
                        return [
                            'ok' => false,
                            'token' => null,
                            'reason' => sprintf(
                                'User storage quota exceeded (%d committed + %d reserved + %d needed > %d limit).',
                                $ownerCommitted,
                                $ownerReserved,
                                $needed,
                                $ownerQuotaBytes
                            ),
                        ];
                    }
                }

                try {
                    $ins = $this->pdo->prepare(
                        'INSERT INTO storage_reservations (reservation_token, owner_id, reserved_bytes, created_at, expires_at)
                         VALUES (:token, :owner_id, :bytes, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 300 SECOND))'
                    );
                    $ins->execute([
                        'token' => $token,
                        'owner_id' => $ownerId,
                        'bytes' => $needed,
                    ]);
                } catch (Throwable $insEx) {
                    if (self::isRetryableDatabaseConflict($insEx) || !str_contains($insEx->getMessage(), 'Unknown column')) {
                        throw $insEx;
                    }
                    $ins = $this->pdo->prepare(
                        'INSERT INTO storage_reservations (reservation_token, reserved_bytes, created_at, expires_at)
                         VALUES (:token, :bytes, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 300 SECOND))'
                    );
                    $ins->execute([
                        'token' => $token,
                        'bytes' => $needed,
                    ]);
                }

                if ($ownTx) {
                    $this->pdo->commit();
                }

                return ['ok' => true, 'token' => $token, 'reason' => null];
            } catch (Throwable $e) {
                if ($ownTx && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                if ($ownTx && $attempt + 1 < $maxAttempts && self::isRetryableDatabaseConflict($e)) {
                    self::sleepRetryBackoff($attempt);
                    continue;
                }
                throw $e;
            }
        }

        return ['ok' => false, 'token' => null, 'reason' => 'Concurrent quota reservation retry limit reached.'];
    }

    /**
     * Acquires the canonical global + optional per-owner counter locks at the start of an ingest commit transaction.
     * Serializing on id=1 before consistent-read SELECTs avoids MariaDB 11.x ER_CHECKREAD (1020)
     * conflicts and deadlocks across concurrent deliveries.
     */
    public function lockCounterForCommit(?int $ownerId = null): void
    {
        $this->pdo->query('SELECT committed_bytes FROM storage_usage_counters WHERE id = 1 FOR UPDATE');
        if ($ownerId !== null && $ownerId > 0) {
            $this->lockAndReadOwnerCommittedBytes($ownerId);
        }
    }

    /**
     * Converts a reservation into committed bytes (global + per-owner) inside or right after a successful message commit.
     */
    public function commitReservation(?string $token, int $actualCommittedBytes, ?int $ownerId = null): void
    {
        // Canonical lock order matching reserveForIngest: global counter BEFORE per-owner counter BEFORE storage_reservations
        if ($actualCommittedBytes > 0) {
            $upd = $this->pdo->prepare(
                'UPDATE storage_usage_counters SET committed_bytes = committed_bytes + :delta WHERE id = 1'
            );
            $upd->execute(['delta' => $actualCommittedBytes]);

            if ($ownerId !== null && $ownerId > 0) {
                try {
                    $ownerUpd = $this->pdo->prepare(
                        'INSERT INTO owner_storage_usage_counters (owner_id, committed_bytes, reconciled_at)
                         VALUES (:owner_id, :delta, UTC_TIMESTAMP())
                         ON DUPLICATE KEY UPDATE owner_storage_usage_counters.committed_bytes = owner_storage_usage_counters.committed_bytes + VALUES(committed_bytes)'
                    );
                    $ownerUpd->execute(['owner_id' => $ownerId, 'delta' => $actualCommittedBytes]);
                } catch (Throwable $ownerEx) {
                    if (self::isRetryableDatabaseConflict($ownerEx)) {
                        throw $ownerEx;
                    }
                    // Tolerate pre-006 missing table ONLY
                }
            }
        } else {
            $this->lockCounterForCommit($ownerId);
        }

        if ($token !== null && $token !== '') {
            $del = $this->pdo->prepare('DELETE FROM storage_reservations WHERE reservation_token = :token');
            $del->execute(['token' => $token]);
        }
    }

    /**
     * Recognizes transient InnoDB/MariaDB concurrency conflicts safe for full-transaction rollback and retry,
     * including MariaDB ER_CHECKREAD (1020), deadlock (1213 / SQLSTATE 40001), and lock wait timeout (1205).
     */
    public static function isRetryableDatabaseConflict(Throwable $e): bool
    {
        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            $sqlState = strtoupper((string) $cur->getCode());
            if ($sqlState === '40001' || $sqlState === '1213' || $sqlState === '1205' || $sqlState === '1020') {
                return true;
            }
            if ($cur instanceof PDOException && is_array($cur->errorInfo ?? null)) {
                $driverCode = isset($cur->errorInfo[1]) ? (int) $cur->errorInfo[1] : 0;
                if (in_array($driverCode, [1020, 1205, 1213], true)) {
                    return true;
                }
                $driverSqlState = strtoupper((string) ($cur->errorInfo[0] ?? ''));
                if ($driverSqlState === '40001') {
                    return true;
                }
            }
            $msg = $cur->getMessage();
            if (
                str_contains($msg, '1020 Record has changed since last read')
                || str_contains($msg, 'Record has changed since last read')
                || str_contains($msg, '1213 Deadlock')
                || str_contains($msg, 'Deadlock found when trying to get lock')
                || str_contains($msg, '1205 Lock wait timeout')
                || str_contains($msg, 'Lock wait timeout exceeded')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sleeps with bounded exponential backoff and jitter to break retry lockstep under concurrency.
     */
    public static function sleepRetryBackoff(int $attempt): void
    {
        $capUs = min(120_000, 12_000 * (1 << min(max(0, $attempt), 4)));
        $minUs = max(1_000, intdiv($capUs, 3));
        usleep(random_int($minUs, $capUs));
    }

    public function releaseReservation(?string $token): void
    {
        if ($token === null || $token === '') {
            return;
        }

        try {
            $del = $this->pdo->prepare('DELETE FROM storage_reservations WHERE reservation_token = :token');
            $del->execute(['token' => $token]);
        } catch (Throwable) {
            // Stale reservations automatically expire after TTL
        }
    }

    public function subtractCommittedBytes(int $removedBytes, ?int $ownerId = null): void
    {
        if ($removedBytes <= 0) {
            return;
        }

        try {
            $upd = $this->pdo->prepare(
                'UPDATE storage_usage_counters
                 SET committed_bytes = CASE WHEN committed_bytes > :delta THEN committed_bytes - :delta2 ELSE 0 END
                 WHERE id = 1'
            );
            $upd->execute(['delta' => $removedBytes, 'delta2' => $removedBytes]);

            if ($ownerId !== null && $ownerId > 0) {
                $updOwner = $this->pdo->prepare(
                    'UPDATE owner_storage_usage_counters
                     SET committed_bytes = CASE WHEN committed_bytes > :delta THEN committed_bytes - :delta2 ELSE 0 END
                     WHERE owner_id = :owner_id'
                );
                $updOwner->execute(['delta' => $removedBytes, 'delta2' => $removedBytes, 'owner_id' => $ownerId]);
            }
        } catch (Throwable) {
            // Reconciled during periodic cleanup
        }
    }

    public function reconcileCommittedBytes(int $actualDiskUsedBytes): void
    {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO storage_usage_counters (id, committed_bytes, reconciled_at)
                 VALUES (1, :bytes, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE committed_bytes = VALUES(committed_bytes), reconciled_at = VALUES(reconciled_at)'
            );
            $stmt->execute(['bytes' => max(0, $actualDiskUsedBytes)]);
            $this->reconcilePerOwnerCommittedBytes();
        } catch (Throwable) {
            // Pre-migration tolerant
        }
    }

    public function reconcilePerOwnerCommittedBytes(): void
    {
        try {
            $this->pdo->exec(
                'INSERT INTO owner_storage_usage_counters (owner_id, committed_bytes, reconciled_at)
                 SELECT
                     o.id,
                     COALESCE((
                         SELECT SUM(CASE WHEN m.raw_eml_key IS NOT NULL THEN m.raw_eml_size ELSE 0 END)
                         FROM messages m WHERE m.owner_id = o.id
                     ), 0)
                     + COALESCE((
                         SELECT SUM(ma.size_bytes)
                         FROM message_attachments ma
                         INNER JOIN messages m2 ON m2.id = ma.message_id
                         WHERE m2.owner_id = o.id
                     ), 0) AS logical_bytes,
                     UTC_TIMESTAMP()
                 FROM owners o
                 ON DUPLICATE KEY UPDATE
                     owner_storage_usage_counters.committed_bytes = VALUES(committed_bytes),
                     owner_storage_usage_counters.reconciled_at = VALUES(reconciled_at)'
            );
        } catch (Throwable) {
            // Tolerate pre-006 or restricted ingest connections without owner_storage_usage_counters DDL
        }
    }

    private function lockAndReadOwnerCommittedBytes(int $ownerId): int
    {
        try {
            $ins = $this->pdo->prepare(
                'INSERT IGNORE INTO owner_storage_usage_counters (owner_id, committed_bytes, reconciled_at)
                 VALUES (:id, 0, UTC_TIMESTAMP())'
            );
            $ins->execute(['id' => $ownerId]);

            $stmt = $this->pdo->prepare(
                'SELECT committed_bytes FROM owner_storage_usage_counters WHERE owner_id = :id FOR UPDATE'
            );
            $stmt->execute(['id' => $ownerId]);
            $val = $stmt->fetchColumn();
            return $val !== false ? max(0, (int) $val) : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Reconciles committed storage counters with actual disk usage and clears stale/hanging
     * in-flight reservations without deleting any messages, attachments, or address records.
     *
     * @return array{
     *   previousCommittedBytes: int,
     *   reconciledCommittedBytes: int,
     *   clearedReservations: int,
     *   activeReservationsRemaining: int,
     *   deletedMessages: int
     * }
     */
    public function reconcileQuotaState(int $actualDiskUsedBytes, bool $purgeAllReservations = false): array
    {
        $diskBytes = max(0, $actualDiskUsedBytes);
        $ownTx = !$this->pdo->inTransaction();
        $maxAttempts = $ownTx ? $this->maxLockRetries : 1;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            if ($ownTx) {
                $this->pdo->beginTransaction();
            }

            try {
                $prevStmt = $this->pdo->query('SELECT committed_bytes FROM storage_usage_counters WHERE id = 1 FOR UPDATE');
                $prevBytes = (int) ($prevStmt !== false ? $prevStmt->fetchColumn() : 0);

                if ($purgeAllReservations) {
                    $cleared = (int) $this->pdo->exec('DELETE FROM storage_reservations');
                } else {
                    $cleared = (int) $this->pdo->exec('DELETE FROM storage_reservations WHERE expires_at <= UTC_TIMESTAMP()');
                }

                $remStmt = $this->pdo->query('SELECT COUNT(*) FROM storage_reservations WHERE expires_at > UTC_TIMESTAMP()');
                $remaining = (int) ($remStmt !== false ? $remStmt->fetchColumn() : 0);

                $upsert = $this->pdo->prepare(
                    'INSERT INTO storage_usage_counters (id, committed_bytes, reconciled_at)
                     VALUES (1, :bytes, UTC_TIMESTAMP())
                     ON DUPLICATE KEY UPDATE committed_bytes = VALUES(committed_bytes), reconciled_at = VALUES(reconciled_at)'
                );
                $upsert->execute(['bytes' => $diskBytes]);
                $this->reconcilePerOwnerCommittedBytes();

                if ($ownTx) {
                    $this->pdo->commit();
                }

                return [
                    'previousCommittedBytes' => max(0, $prevBytes),
                    'reconciledCommittedBytes' => $diskBytes,
                    'clearedReservations' => max(0, $cleared),
                    'activeReservationsRemaining' => max(0, $remaining),
                    'deletedMessages' => 0,
                ];
            } catch (Throwable $e) {
                if ($ownTx && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                if ($ownTx && $attempt + 1 < $maxAttempts && self::isRetryableDatabaseConflict($e)) {
                    self::sleepRetryBackoff($attempt);
                    continue;
                }
                throw $e;
            }
        }

        throw new \RuntimeException('Quota reconciliation exceeded concurrent retry limit.');
    }
}
