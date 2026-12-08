<?php

declare(strict_types=1);

namespace LunvexMail\Storage;

use LunvexMail\Config\AppConfig;
use PDO;

/**
 * Computes fast DB-counter storage metrics, host disk capacity/reserve availability,
 * and single-vs-separate filesystem awareness without double-counting shared mounts.
 */
final class StorageMetricsService
{
    public function __construct(
        private readonly AppConfig $config,
        private readonly FilesystemProbeInterface $probe = new NativeFilesystemProbe(),
    ) {
    }

    /**
     * Fast O(1) used bytes (committed counter + non-expired in-flight reservations),
     * falling back cleanly to live FileStorage directory scan if counter table is absent.
     */
    public function getFastUsedBytes(PDO $pdo, FileStorage $storage): int
    {
        try {
            $row = $pdo->query(
                'SELECT
                    COALESCE((SELECT committed_bytes FROM storage_usage_counters WHERE id = 1), 0) AS committed,
                    COALESCE((SELECT SUM(reserved_bytes) FROM storage_reservations WHERE expires_at > UTC_TIMESTAMP()), 0) AS reserved'
            )->fetch();
            if (is_array($row)) {
                return max(0, (int) ($row['committed'] ?? 0)) + max(0, (int) ($row['reserved'] ?? 0));
            }
        } catch (\Throwable) {
            // Fall back cleanly during pre-migration or partial upgrades
        }

        return $storage->getUsedBytes();
    }

    /**
     * Returns fast O(1) per-owner committed + reserved storage bytes for user UI/status isolation.
     */
    public function getOwnerUsedBytes(PDO $pdo, int $ownerId): int
    {
        if ($ownerId <= 0) {
            return 0;
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT
                    COALESCE((SELECT committed_bytes FROM owner_storage_usage_counters WHERE owner_id = :oid1), 0) AS committed,
                    COALESCE((SELECT SUM(reserved_bytes) FROM storage_reservations WHERE owner_id = :oid2 AND expires_at > UTC_TIMESTAMP()), 0) AS reserved'
            );
            $stmt->execute(['oid1' => $ownerId, 'oid2' => $ownerId]);
            $row = $stmt->fetch();
            if (is_array($row)) {
                return max(0, (int) ($row['committed'] ?? 0)) + max(0, (int) ($row['reserved'] ?? 0));
            }
        } catch (\Throwable) {
            // Fallback: aggregate owner logical bytes safely without reading other owners
        }

        $fallback = $pdo->prepare(
            'SELECT
                COALESCE((SELECT SUM(CASE WHEN raw_eml_key IS NOT NULL THEN raw_eml_size ELSE 0 END) FROM messages WHERE owner_id = :oid1), 0)
                + COALESCE((SELECT SUM(ma.size_bytes) FROM message_attachments ma INNER JOIN messages m ON m.id = ma.message_id WHERE m.owner_id = :oid2), 0)'
        );
        $fallback->execute(['oid1' => $ownerId, 'oid2' => $ownerId]);
        return max(0, (int) $fallback->fetchColumn());
    }

    /**
     * Measures mail storage, local backup size, host filesystem stats, and safe quota ceilings.
     *
     * @return array<string, mixed>
     */
    public function measure(
        PDO $pdo,
        FileStorage $storage,
        int $effectiveQuotaBytes,
        int $warningPct,
        int $criticalPct,
        int $diskReserveBytes,
        bool $forceDiskScan = false,
    ): array {
        $storagePath = $this->config->storagePath;
        $backupsPath = $this->config->backupsPath;

        $diskTotalBytes = $this->probe->getTotalSpace($storagePath);
        $diskFreeBytes = $this->probe->getFreeSpace($storagePath);
        $storageDev = $this->probe->getDeviceId($storagePath);
        $backupsDev = $this->probe->getDeviceId($backupsPath);
        $sameFilesystem = ($storageDev !== null && $backupsDev !== null)
            ? ($storageDev === $backupsDev)
            : null;

        $backupsDiskTotal = $sameFilesystem === false ? $this->probe->getTotalSpace($backupsPath) : $diskTotalBytes;
        $backupsDiskFree = $sameFilesystem === false ? $this->probe->getFreeSpace($backupsPath) : $diskFreeBytes;

        $mailDiskBytes = null;
        $rawEmlDiskBytes = null;
        $attachmentsDiskBytes = null;
        $stagingBytes = 0;
        $localBackupsBytes = 0;
        $cachedScanAtUtc = null;

        $cached = $forceDiskScan ? null : $this->loadCachedDiskBreakdown($pdo);
        if ($cached !== null && !$forceDiskScan) {
            $rawEmlDiskBytes = (int) ($cached['rawEmlBytes'] ?? 0);
            $attachmentsDiskBytes = (int) ($cached['attachmentsBytes'] ?? 0);
            $stagingBytes = (int) ($cached['stagingBytes'] ?? 0);
            $localBackupsBytes = (int) ($cached['localBackupsBytes'] ?? 0);
            $mailDiskBytes = $rawEmlDiskBytes + $attachmentsDiskBytes;
            $cachedScanAtUtc = isset($cached['collectedAtUtc']) ? (string) $cached['collectedAtUtc'] : null;
        } else {
            $rawEmlDiskBytes = $this->probe->getDirectorySizeBytes($storagePath . DIRECTORY_SEPARATOR . 'eml');
            $attachmentsDiskBytes = $this->probe->getDirectorySizeBytes($storagePath . DIRECTORY_SEPARATOR . 'attachments');
            $stagingBytes = $this->probe->getDirectorySizeBytes($storagePath . DIRECTORY_SEPARATOR . 'staging');
            $localBackupsBytes = $this->probe->getDirectorySizeBytes($backupsPath);
            $mailDiskBytes = $rawEmlDiskBytes + $attachmentsDiskBytes;
            $this->saveDiskBreakdown($pdo, $mailDiskBytes, $rawEmlDiskBytes, $attachmentsDiskBytes, $stagingBytes, $localBackupsBytes);
            $cachedScanAtUtc = gmdate('Y-m-d\TH:i:s\Z');
        }

        // Fast counter bytes stay live even when directory scan is cached
        $fastUsedBytes = $this->getFastUsedBytes($pdo, $storage);
        $usedBytes = $forceDiskScan ? $mailDiskBytes : $fastUsedBytes;

        // Logical DB breakdown fallback/comparison
        $dbBreakdown = $this->queryLogicalBreakdown($pdo);
        $reservedBytes = $this->queryActiveReservedBytes($pdo);

        $maxSafeByDisk = null;
        if ($diskFreeBytes !== null) {
            $usableFree = max(0, $diskFreeBytes - max(0, $diskReserveBytes));
            $maxSafeByDisk = $usedBytes + $usableFree;
        }

        $envCeiling = $this->config->storageQuotaCeilingBytes;
        $maxAllowedQuotaBytes = $maxSafeByDisk;
        $ceilingSource = $maxSafeByDisk !== null ? 'disk_reserve' : 'unlimited';

        if ($envCeiling > 0) {
            if ($maxAllowedQuotaBytes === null || $envCeiling < $maxAllowedQuotaBytes) {
                $maxAllowedQuotaBytes = $envCeiling;
                $ceilingSource = 'env_ceiling';
            }
        }

        $usagePercent = $effectiveQuotaBytes > 0
            ? round(($usedBytes / $effectiveQuotaBytes) * 100, 2)
            : 0.0;

        $quotaStatus = 'ok';
        if ($effectiveQuotaBytes > 0 && $usedBytes >= $effectiveQuotaBytes) {
            $quotaStatus = 'exceeded';
        } elseif ($usagePercent >= $criticalPct) {
            $quotaStatus = 'critical';
        } elseif ($usagePercent >= $warningPct) {
            $quotaStatus = 'warning';
        }

        return [
            'storagePath' => $storagePath,
            'backupsPath' => $backupsPath,
            'usedBytes' => $usedBytes,
            'diskUsedBytes' => $mailDiskBytes,
            'rawEmlBytes' => $dbBreakdown['rawEmlBytes'],
            'attachmentsBytes' => $dbBreakdown['attachmentsBytes'],
            'rawEmlDiskBytes' => $rawEmlDiskBytes,
            'attachmentsDiskBytes' => $attachmentsDiskBytes,
            'stagingBytes' => $stagingBytes,
            'reservedInFlightBytes' => $reservedBytes,
            'localBackupsBytes' => $localBackupsBytes,
            'quotaBytes' => $effectiveQuotaBytes,
            'warningThresholdPercent' => $warningPct,
            'criticalThresholdPercent' => $criticalPct,
            'diskReserveBytes' => $diskReserveBytes,
            'diskReserveMinBytes' => $this->config->diskReserveMinBytes,
            'envCeilingBytes' => $envCeiling > 0 ? $envCeiling : null,
            'maxSafeQuotaBytes' => $maxAllowedQuotaBytes,
            'ceilingSource' => $ceilingSource,
            'usagePercent' => $usagePercent,
            'quotaStatus' => $quotaStatus,
            'diskTotalBytes' => $diskTotalBytes,
            'diskFreeBytes' => $diskFreeBytes,
            'sameFilesystem' => $sameFilesystem,
            'backupsDiskTotalBytes' => $backupsDiskTotal,
            'backupsDiskFreeBytes' => $backupsDiskFree,
            'lastScanAtUtc' => $cachedScanAtUtc,
        ];
    }

    /**
     * @return array{rawEmlBytes: int, attachmentsBytes: int}
     */
    private function queryLogicalBreakdown(PDO $pdo): array
    {
        try {
            $row = $pdo->query(
                'SELECT
                    COALESCE((SELECT SUM(CASE WHEN raw_eml_key IS NOT NULL THEN raw_eml_size ELSE 0 END) FROM messages), 0) AS eml_bytes,
                    COALESCE((SELECT SUM(size_bytes) FROM message_attachments), 0) AS att_bytes'
            )->fetch();
            return [
                'rawEmlBytes' => is_array($row) ? max(0, (int) ($row['eml_bytes'] ?? 0)) : 0,
                'attachmentsBytes' => is_array($row) ? max(0, (int) ($row['att_bytes'] ?? 0)) : 0,
            ];
        } catch (\Throwable) {
            return ['rawEmlBytes' => 0, 'attachmentsBytes' => 0];
        }
    }

    private function queryActiveReservedBytes(PDO $pdo): int
    {
        try {
            $val = $pdo->query('SELECT COALESCE(SUM(reserved_bytes), 0) FROM storage_reservations WHERE expires_at > UTC_TIMESTAMP()')->fetchColumn();
            return max(0, (int) $val);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadCachedDiskBreakdown(PDO $pdo): ?array
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT payload_json, collected_at FROM collector_snapshots
                 WHERE snapshot_key = :k AND collected_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 SECOND)
                 LIMIT 1'
            );
            $stmt->execute(['k' => 'disk_breakdown']);
            $row = $stmt->fetch();
            if (!is_array($row)) {
                return null;
            }
            $data = json_decode((string) $row['payload_json'], true);
            if (!is_array($data)) {
                return null;
            }
            $data['collectedAtUtc'] = str_replace(' ', 'T', (string) $row['collected_at']) . 'Z';
            return $data;
        } catch (\Throwable) {
            return null;
        }
    }

    private function saveDiskBreakdown(
        PDO $pdo,
        int $mailDiskBytes,
        int $rawEmlBytes,
        int $attachmentsBytes,
        int $stagingBytes,
        int $localBackupsBytes,
    ): void {
        try {
            $payload = json_encode([
                'mailDiskBytes' => $mailDiskBytes,
                'rawEmlBytes' => $rawEmlBytes,
                'attachmentsBytes' => $attachmentsBytes,
                'stagingBytes' => $stagingBytes,
                'localBackupsBytes' => $localBackupsBytes,
            ], JSON_THROW_ON_ERROR);

            $stmt = $pdo->prepare(
                'INSERT INTO collector_snapshots (snapshot_key, payload_json, collected_at)
                 VALUES (:k, :payload, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), collected_at = UTC_TIMESTAMP()'
            );
            $stmt->execute(['k' => 'disk_breakdown', 'payload' => $payload]);

            $upd = $pdo->prepare(
                'UPDATE storage_usage_counters SET committed_bytes = :bytes, reconciled_at = UTC_TIMESTAMP() WHERE id = 1'
            );
            $upd->execute(['bytes' => max(0, $mailDiskBytes)]);
        } catch (\Throwable) {
            // Read-only / pre-migration tolerant
        }
    }
}
