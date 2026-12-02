<?php

declare(strict_types=1);

namespace LunvexMail\Backup;

/**
 * Abstraction for encrypted remote backup transport (fixed allowlisted rclone crypt destination).
 */
interface RcloneTransportInterface
{
    public function isConfigured(): bool;

    /**
     * @return array{ok: bool, status: string, remoteName: string|null, quotaTotalBytes: int|null, quotaUsedBytes: int|null, quotaFreeBytes: int|null, error: string|null}
     */
    public function testDestination(): array;

    /**
     * Uploads a locally verified backup archive and SHA-256 checksum via atomic staging and writes a completion marker last.
     *
     * @return array{ok: bool, remoteObjectName: string|null, verified: bool, error: string|null}
     */
    public function uploadVerifiedArchive(string $localArchivePath, string $archiveSha256, string $backupUid, bool $verifyAfterUpload): array;

    /**
     * Downloads and decrypts a remote backup into $targetLocalPath and verifies checksum.
     *
     * @return array{ok: bool, localPath: string|null, sha256: string|null, error: string|null}
     */
    public function downloadAndVerify(string $remoteObjectName, string $expectedSha256, string $targetLocalPath): array;

    public function deleteRemoteObject(string $remoteObjectName): bool;
}
