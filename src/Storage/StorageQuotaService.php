<?php

declare(strict_types=1);

namespace LunvexMail\Storage;

use PDO;
use Throwable;

/**
 * Provides atomic MariaDB-backed capacity reservations for concurrent mail ingest
 * and reconciles committed disk usage counters on deletions, cleanup, and restores.
 */
final class StorageQuotaService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $storagePath,
        private readonly FilesystemProbeInterface $probe = new NativeFilesystemProbe(),
    ) {
    }

    /**
     * Atomically checks application quota + OS disk reserve and creates a short-lived reservation row.
     *
     * @return array{ok: bool, token: string|null, reason: string|null}
     */
    public function reserveForIngest(int $neededBytes, int $effectiveQuotaBytes, int $diskReserveBytes): array
    {
        $needed = max(0, $neededBytes);
        $ownTx = !$this->pdo->inTransaction();
        $maxAttempts = $ownTx ? 4 : 1;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $token = bin2hex(random_bytes(16));
            if ($ownTx) {
                $this->pdo->beginTransaction();
            }

            try {
                // Canonical lock order: acquire storage_usage_counters(id=1) FIRST before reading or mutating storage_reservations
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

                $ins = $this->pdo->prepare(
                    'INSERT INTO storage_reservations (reservation_token, reserved_bytes, created_at, expires_at)
                     VALUES (:token, :bytes, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 300 SECOND))'
                );
                $ins->execute([
                    'token' => $token,
                    'bytes' => $needed,
                ]);

                if ($ownTx) {
                    $this->pdo->commit();
                }

                return ['ok' => true, 'token' => $token, 'reason' => null];
            } catch (Throwable $e) {
                if ($ownTx && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                if ($ownTx && $attempt + 1 < $maxAttempts && $this->isDeadlockOrLockWait($e)) {
                    usleep(15_000 * ($attempt + 1));
                    continue;
                }
                throw $e;
            }
        }

        return ['ok' => false, 'token' => null, 'reason' => 'Concurrent quota reservation retry limit reached.'];
    }

    /**
     * Converts a reservation into committed bytes inside or right after a successful message commit.
     */
    public function commitReservation(?string $token, int $actualCommittedBytes): void
    {
        // Canonical lock order matching reserveForIngest: counter row BEFORE storage_reservations
        if ($actualCommittedBytes > 0) {
            $upd = $this->pdo->prepare(
                'UPDATE storage_usage_counters SET committed_bytes = committed_bytes + :delta WHERE id = 1'
            );
            $upd->execute(['delta' => $actualCommittedBytes]);
        } else {
            $this->pdo->query('SELECT committed_bytes FROM storage_usage_counters WHERE id = 1 FOR UPDATE');
        }

        if ($token !== null && $token !== '') {
            $del = $this->pdo->prepare('DELETE FROM storage_reservations WHERE reservation_token = :token');
            $del->execute(['token' => $token]);
        }
    }

    private function isDeadlockOrLockWait(Throwable $e): bool
    {
        $code = (string) $e->getCode();
        if ($code === '40001' || $code === '1213' || $code === '1205') {
            return true;
        }
        $msg = $e->getMessage();
        return str_contains($msg, '1213 Deadlock') || str_contains($msg, '1205 Lock wait timeout');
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

    public function subtractCommittedBytes(int $removedBytes): void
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
        } catch (Throwable) {
            // Pre-migration tolerant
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
            throw $e;
        }
    }
}
