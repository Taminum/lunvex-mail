<?php

declare(strict_types=1);

namespace LunvexMail\Backup;

use LunvexMail\Config\AppConfig;
use RuntimeException;

/**
 * Least-privilege CLI wrapper around `rclone` targeting an encrypted `crypt` remote.
 * Strictly executed from CLI worker (`bin/worker.php`), never from PHP-FPM HTTP processes.
 * Only operates on configured server `.env` RCLONE_REMOTE and sanitized archive filenames.
 */
final class RcloneTransport implements RcloneTransportInterface
{
    public function __construct(
        private readonly AppConfig $config,
        private readonly string $rcloneBinary = 'rclone',
    ) {
    }

    public function isConfigured(): bool
    {
        if ($this->config->rcloneRemote === null || $this->config->rcloneRemote === '') {
            return false;
        }
        if ($this->config->rcloneConfigPath !== null && !is_file($this->config->rcloneConfigPath)) {
            return false;
        }
        return $this->isBinaryAvailable();
    }

    public function testDestination(): array
    {
        $remote = $this->config->rcloneRemote;
        if ($remote === null || $remote === '') {
            return [
                'ok' => false,
                'status' => 'not_configured',
                'remoteName' => null,
                'quotaTotalBytes' => null,
                'quotaUsedBytes' => null,
                'quotaFreeBytes' => null,
                'error' => 'RCLONE_REMOTE is not configured in server .env.',
            ];
        }

        if ($this->config->rcloneConfigPath !== null && !is_readable($this->config->rcloneConfigPath)) {
            return [
                'ok' => false,
                'status' => 'unavailable',
                'remoteName' => $this->maskRemoteLabel($remote),
                'quotaTotalBytes' => null,
                'quotaUsedBytes' => null,
                'quotaFreeBytes' => null,
                'error' => 'Configured RCLONE_CONFIG file is missing or unreadable by the worker user.',
            ];
        }

        if (!$this->isBinaryAvailable()) {
            return [
                'ok' => false,
                'status' => 'unavailable',
                'remoteName' => $this->maskRemoteLabel($remote),
                'quotaTotalBytes' => null,
                'quotaUsedBytes' => null,
                'quotaFreeBytes' => null,
                'error' => 'rclone binary is not installed on host.',
            ];
        }

        // Verify directory access cleanly without destructive operations
        $mkdirRes = $this->execRclone(['mkdir', $remote]);
        if ($mkdirRes['exitCode'] !== 0) {
            return [
                'ok' => false,
                'status' => 'unavailable',
                'remoteName' => $this->maskRemoteLabel($remote),
                'quotaTotalBytes' => null,
                'quotaUsedBytes' => null,
                'quotaFreeBytes' => null,
                'error' => $this->sanitizeCliError($mkdirRes['stderr']),
            ];
        }

        $lsRes = $this->execRclone(['lsjson', '--max-depth', '1', $remote]);
        if ($lsRes['exitCode'] !== 0) {
            return [
                'ok' => false,
                'status' => 'unavailable',
                'remoteName' => $this->maskRemoteLabel($remote),
                'quotaTotalBytes' => null,
                'quotaUsedBytes' => null,
                'quotaFreeBytes' => null,
                'error' => $this->sanitizeCliError($lsRes['stderr']),
            ];
        }

        $quotaTotal = null;
        $quotaUsed = null;
        $quotaFree = null;
        $aboutRes = $this->execRclone(['about', $remote, '--json']);
        if ($aboutRes['exitCode'] === 0) {
            $about = json_decode($aboutRes['stdout'], true);
            if (is_array($about)) {
                $quotaTotal = isset($about['total']) && is_numeric($about['total']) ? (int) $about['total'] : null;
                $quotaUsed = isset($about['used']) && is_numeric($about['used']) ? (int) $about['used'] : null;
                $quotaFree = isset($about['free']) && is_numeric($about['free']) ? (int) $about['free'] : null;
            }
        }

        return [
            'ok' => true,
            'status' => 'connected',
            'remoteName' => $this->maskRemoteLabel($remote),
            'quotaTotalBytes' => $quotaTotal,
            'quotaUsedBytes' => $quotaUsed,
            'quotaFreeBytes' => $quotaFree,
            'error' => null,
        ];
    }

    public function uploadVerifiedArchive(
        string $localArchivePath,
        string $archiveSha256,
        string $backupUid,
        bool $verifyAfterUpload,
    ): array {
        $remote = $this->config->rcloneRemote;
        if ($remote === null || $remote === '' || !$this->isConfigured()) {
            return [
                'ok' => false,
                'remoteObjectName' => null,
                'verified' => false,
                'error' => 'Encrypted remote backup destination is not configured or unavailable.',
            ];
        }

        if (!is_file($localArchivePath)) {
            return [
                'ok' => false,
                'remoteObjectName' => null,
                'verified' => false,
                'error' => 'Local backup archive missing prior to upload.',
            ];
        }

        $safeUid = $this->sanitizeUid($backupUid);
        $remoteSubdir = rtrim($remote, '/') . '/' . $safeUid;
        $archiveFileName = $safeUid . '.tar.gz';
        $shaFileName = $safeUid . '.tar.gz.sha256';
        $markerFileName = $safeUid . '.verified.json';

        $mkRes = $this->execRclone(['mkdir', $remoteSubdir]);
        if ($mkRes['exitCode'] !== 0) {
            return ['ok' => false, 'remoteObjectName' => null, 'verified' => false, 'error' => $this->sanitizeCliError($mkRes['stderr'])];
        }

        // 1. Copy encrypted payload via copyto with partial staging semantics (never destructive sync)
        $partialTarget = $remoteSubdir . '/' . $archiveFileName . '.partial';
        $finalArchiveTarget = $remoteSubdir . '/' . $archiveFileName;
        $copyRes = $this->execRclone(['copyto', $localArchivePath, $partialTarget, '--retries', '2', '--low-level-retries', '3']);
        if ($copyRes['exitCode'] !== 0) {
            $this->execRclone(['deletefile', $partialTarget]);
            return ['ok' => false, 'remoteObjectName' => null, 'verified' => false, 'error' => $this->sanitizeCliError($copyRes['stderr'])];
        }

        $moveRes = $this->execRclone(['moveto', $partialTarget, $finalArchiveTarget]);
        if ($moveRes['exitCode'] !== 0) {
            $this->execRclone(['deletefile', $partialTarget]);
            return ['ok' => false, 'remoteObjectName' => null, 'verified' => false, 'error' => $this->sanitizeCliError($moveRes['stderr'])];
        }

        // 2. Upload SHA-256 sidecar
        $tmpDir = sys_get_temp_dir() . '/lunvex_rc_' . bin2hex(random_bytes(5));
        mkdir($tmpDir, 0700, true);
        try {
            $shaTmp = $tmpDir . '/' . $shaFileName;
            file_put_contents($shaTmp, $archiveSha256 . '  ' . $archiveFileName . "\n");
            $shaRes = $this->execRclone(['copyto', $shaTmp, $remoteSubdir . '/' . $shaFileName]);
            if ($shaRes['exitCode'] !== 0) {
                return ['ok' => false, 'remoteObjectName' => null, 'verified' => false, 'error' => $this->sanitizeCliError($shaRes['stderr'])];
            }

            // 3. Optional remote verification (re-download encrypted copy OR cryptcheck) before publishing final marker
            $verified = false;
            if ($verifyAfterUpload) {
                $verifyTmp = $tmpDir . '/verify_' . $archiveFileName;
                $dlRes = $this->execRclone(['copyto', $finalArchiveTarget, $verifyTmp]);
                if ($dlRes['exitCode'] !== 0 || !is_file($verifyTmp)) {
                    return ['ok' => false, 'remoteObjectName' => $safeUid, 'verified' => false, 'error' => 'Remote verification download failed: ' . $this->sanitizeCliError($dlRes['stderr'])];
                }
                $actualSha = hash_file('sha256', $verifyTmp);
                @unlink($verifyTmp);
                if (!is_string($actualSha) || !hash_equals($archiveSha256, $actualSha)) {
                    return ['ok' => false, 'remoteObjectName' => $safeUid, 'verified' => false, 'error' => 'Remote decrypted archive SHA-256 checksum mismatch!'];
                }
                $verified = true;
            }

            // 4. Write completion marker LAST
            $markerTmp = $tmpDir . '/' . $markerFileName;
            file_put_contents($markerTmp, json_encode([
                'backupUid' => $safeUid,
                'archiveSha256' => $archiveSha256,
                'verified' => $verified,
                'uploadedAtUtc' => gmdate('Y-m-d\TH:i:s\Z'),
            ], JSON_THROW_ON_ERROR));
            $markerRes = $this->execRclone(['copyto', $markerTmp, $remoteSubdir . '/' . $markerFileName]);
            if ($markerRes['exitCode'] !== 0) {
                return ['ok' => false, 'remoteObjectName' => $safeUid, 'verified' => $verified, 'error' => $this->sanitizeCliError($markerRes['stderr'])];
            }

            return [
                'ok' => true,
                'remoteObjectName' => $safeUid,
                'verified' => $verified,
                'error' => null,
            ];
        } finally {
            $this->rmTree($tmpDir);
        }
    }

    public function downloadAndVerify(string $remoteObjectName, string $expectedSha256, string $targetLocalPath): array
    {
        $remote = $this->config->rcloneRemote;
        if ($remote === null || $remote === '' || !$this->isConfigured()) {
            return ['ok' => false, 'localPath' => null, 'sha256' => null, 'error' => 'Remote backup destination is not configured.'];
        }

        $safeUid = $this->sanitizeUid($remoteObjectName);
        $remoteArchive = rtrim($remote, '/') . '/' . $safeUid . '/' . $safeUid . '.tar.gz';

        $parent = dirname($targetLocalPath);
        if (!is_dir($parent)) {
            mkdir($parent, 0750, true);
        }

        $dlRes = $this->execRclone(['copyto', $remoteArchive, $targetLocalPath]);
        if ($dlRes['exitCode'] !== 0 || !is_file($targetLocalPath)) {
            @unlink($targetLocalPath);
            return ['ok' => false, 'localPath' => null, 'sha256' => null, 'error' => $this->sanitizeCliError($dlRes['stderr'])];
        }

        $actualSha = hash_file('sha256', $targetLocalPath);
        if (!is_string($actualSha) || ($expectedSha256 !== '' && !hash_equals($expectedSha256, $actualSha))) {
            @unlink($targetLocalPath);
            return ['ok' => false, 'localPath' => null, 'sha256' => is_string($actualSha) ? $actualSha : null, 'error' => 'Downloaded backup archive SHA-256 mismatch.'];
        }

        return ['ok' => true, 'localPath' => $targetLocalPath, 'sha256' => $actualSha, 'error' => null];
    }

    public function deleteRemoteObject(string $remoteObjectName): bool
    {
        $remote = $this->config->rcloneRemote;
        if ($remote === null || $remote === '' || !$this->isConfigured()) {
            return false;
        }
        $safeUid = $this->sanitizeUid($remoteObjectName);
        $res = $this->execRclone(['purge', rtrim($remote, '/') . '/' . $safeUid]);
        return $res['exitCode'] === 0;
    }

    private function isBinaryAvailable(): bool
    {
        if (!function_exists('proc_open')) {
            return false;
        }
        $res = $this->execRclone(['version'], false);
        return $res['exitCode'] === 0;
    }

    /**
     * @param list<string> $args
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function execRclone(array $args, bool $includeConfig = true): array
    {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('proc_open is disabled in this PHP SAPI; worker must execute under PHP CLI.');
        }

        $cmd = [$this->rcloneBinary];
        if ($includeConfig && $this->config->rcloneConfigPath !== null && $this->config->rcloneConfigPath !== '') {
            $cmd[] = '--config=' . $this->config->rcloneConfigPath;
        }
        $cmd[] = '--no-console';
        $cmd[] = '--contimeout=15s';
        $cmd[] = '--timeout=120s';
        foreach ($args as $arg) {
            $cmd[] = $arg;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return ['exitCode' => 127, 'stdout' => '', 'stderr' => 'Failed to spawn rclone process.'];
        }

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return ['exitCode' => (int) $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function sanitizeUid(string $uid): string
    {
        if (preg_match('/^[a-zA-Z0-9._-]{6,80}$/', $uid) !== 1 || str_contains($uid, '..')) {
            throw new RuntimeException('Invalid backup UID.');
        }
        return $uid;
    }

    private function maskRemoteLabel(string $remote): string
    {
        $parts = explode(':', $remote, 2);
        return count($parts) === 2 ? $parts[0] . ':' . ltrim($parts[1], '/') : $remote;
    }

    private function sanitizeCliError(string $stderr): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $stderr) ?? 'rclone command failed.');
        return mb_substr($clean !== '' ? $clean : 'rclone command failed.', 0, 400);
    }

    private function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
