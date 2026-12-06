<?php

declare(strict_types=1);

namespace LunvexMail\Storage;

use RuntimeException;

/**
 * Manages private disk storage outside the webroot using random internal keys,
 * staging writes, atomic commit promotions, and path-traversal protection.
 */
final class FileStorage
{
    public const MODE_STORAGE_ROOT = 0750;
    public const MODE_STAGING_DIR = 0700;
    public const MODE_STAGING_FILE = 0600;
    public const MODE_SHARED_DIR = 02750;
    public const MODE_SHARED_FILE = 0640;

    public function __construct(
        private readonly string $basePath,
        private readonly int $maxStorageBytes,
        private readonly ?string $expectedGroup = null,
    ) {
    }

    public function ensureDirectoryStructure(): void
    {
        $realBase = $this->ensureBaseDirectory();
        $targetGid = $this->resolveTargetGid();

        $stagingDir = $this->basePath . DIRECTORY_SEPARATOR . 'staging';
        if (is_link($stagingDir)) {
            throw new RuntimeException(sprintf('Symlink detected at staging directory "%s".', $stagingDir));
        }
        if (!is_dir($stagingDir) && !mkdir($stagingDir, self::MODE_STAGING_DIR, false) && !is_dir($stagingDir)) {
            throw new RuntimeException(sprintf('Unable to create storage subdirectory "%s".', $stagingDir));
        }
        $this->assertNotSymlinkAndContained($stagingDir, $realBase);
        $this->enforceDirModeAndGroup($stagingDir, self::MODE_STAGING_DIR, $targetGid);

        $this->ensureSharedDirectoryChain('eml', $realBase, $targetGid);
        $this->ensureSharedDirectoryChain('attachments', $realBase, $targetGid);
    }

    /**
     * Stages bytes to a temporary file before DB commit.
     *
     * @return array{stagingPath: string, targetKey: string}
     */
    public function stageBytes(string $category, string $extension, string $bytes): array
    {
        if (!in_array($category, ['eml', 'attachments'], true)) {
            throw new RuntimeException(sprintf('Invalid storage category "%s".', $category));
        }

        $this->ensureDirectoryStructure();

        $dateBucket = gmdate('Y/m/d');
        $randomId = bin2hex(random_bytes(16));
        $safeExt = preg_replace('/[^a-z0-9]/', '', strtolower($extension)) ?: 'bin';
        $targetKey = sprintf('%s/%s/%s.%s', $category, $dateBucket, $randomId, $safeExt);

        $stagingPath = $this->basePath . DIRECTORY_SEPARATOR . 'staging' . DIRECTORY_SEPARATOR . $randomId . '.tmp';
        if (is_link($stagingPath)) {
            throw new RuntimeException('Refusing to stage into a symbolic link.');
        }
        $written = file_put_contents($stagingPath, $bytes, LOCK_EX);
        if ($written === false || $written !== strlen($bytes)) {
            @unlink($stagingPath);
            throw new RuntimeException('Failed to write staged file.');
        }
        if ($this->isPosix() && !chmod($stagingPath, self::MODE_STAGING_FILE)) {
            @unlink($stagingPath);
            throw new RuntimeException(sprintf('Failed to chmod staged file "%s" to 0600.', $stagingPath));
        }

        return [
            'stagingPath' => $stagingPath,
            'targetKey' => $targetKey,
        ];
    }

    /**
     * Moves a staged file into its final committed storage path with strict POSIX group-readability (2750/0640)
     * even under restrictive parent umask (e.g. Postfix pipe umask 0077).
     */
    public function promoteStaged(string $stagingPath, string $targetKey): void
    {
        $realBase = $this->ensureBaseDirectory();
        if (!is_file($stagingPath) || is_link($stagingPath)) {
            throw new RuntimeException('Staged payload is missing or unsafe.');
        }
        $this->assertNotSymlinkAndContained($stagingPath, $realBase);

        $destPath = $this->resolveKeyPath($targetKey);
        if (is_link($destPath)) {
            throw new RuntimeException(sprintf('Symlink detected at destination storage path "%s".', $targetKey));
        }

        $targetGid = $this->resolveTargetGid();
        $relDir = str_replace('\\', '/', dirname($targetKey));
        $destDir = $this->ensureSharedDirectoryChain($relDir, $realBase, $targetGid);

        if (!@rename($stagingPath, $destPath)) {
            if (!@copy($stagingPath, $destPath)) {
                throw new RuntimeException(sprintf('Failed to promote staged file to "%s".', $targetKey));
            }
            @unlink($stagingPath);
        }

        try {
            $dirGid = $this->isPosix() ? @filegroup($destDir) : false;
            $effectiveGid = $targetGid ?? ($dirGid !== false ? $dirGid : null);
            $this->enforceFileModeAndGroup($destPath, self::MODE_SHARED_FILE, $effectiveGid);
        } catch (RuntimeException $e) {
            // Roll back partial/non-compliant promoted file so delivery fails loudly with EX_TEMPFAIL rather than leaving broken permissions
            if (is_file($destPath) && !is_link($destPath)) {
                @unlink($destPath);
            }
            throw $e;
        }
    }

    /**
     * @param list<string> $stagingPaths
     */
    public function cleanupStagingPaths(array $stagingPaths): void
    {
        foreach ($stagingPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function deleteByKey(?string $key): void
    {
        if ($key === null || $key === '') {
            return;
        }
        $path = $this->resolveKeyPath($key);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function readByKey(string $key): string
    {
        $path = $this->resolveKeyPath($key);
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException(sprintf('Stored file "%s" is missing or unreadable.', $key));
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException(sprintf('Failed to read stored file "%s".', $key));
        }

        return $bytes;
    }

    /**
     * Resolves a validated internal storage key strictly inside basePath, blocking symlinks at every level.
     */
    public function resolveKeyPath(string $key): string
    {
        if (preg_match('#^(?:eml|attachments)/\d{4}/\d{2}/\d{2}/[a-f0-9]{32}\.[a-z0-9]{1,10}$#', $key) !== 1) {
            throw new RuntimeException('Invalid storage key format.');
        }

        if (is_link($this->basePath)) {
            throw new RuntimeException(sprintf('Storage root "%s" cannot be a symbolic link.', $this->basePath));
        }

        $cursor = $this->basePath;
        foreach (explode('/', $key) as $segment) {
            $cursor .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($cursor)) {
                throw new RuntimeException(sprintf('Symlink detected inside storage key path "%s".', $key));
            }
        }

        if (file_exists($cursor)) {
            $realBase = realpath($this->basePath);
            $realTarget = realpath($cursor);
            if ($realBase === false || $realTarget === false || !str_starts_with($realTarget, $realBase . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException(sprintf('Storage key path "%s" escapes configured root.', $key));
            }
        }

        return $cursor;
    }

    /**
     * Audits (and optionally repairs) POSIX directory/file modes and group ownership inside basePath without following symlinks.
     *
     * @return array{
     *   ok: bool,
     *   applied: bool,
     *   storagePath: string,
     *   expectedGroup: string|null,
     *   checkedDirs: int,
     *   checkedFiles: int,
     *   driftDirCount: int,
     *   driftFileCount: int,
     *   repairedDirs: int,
     *   repairedFiles: int,
     *   symlinks: list<string>,
     *   errors: list<string>,
     *   driftSamples: list<array<string, string|null>>
     * }
     */
    public function auditAndRepairPermissions(bool $apply = false, ?string $groupName = null): array
    {
        $targetGid = $this->resolveTargetGid($groupName);
        $expectedGroupLabel = $this->resolveGroupName($targetGid, $groupName ?? $this->expectedGroup);
        $checkedDirs = 0;
        $checkedFiles = 0;
        $driftDirCount = 0;
        $driftFileCount = 0;
        $repairedDirs = 0;
        $repairedFiles = 0;
        $symlinks = [];
        $errors = [];
        $driftSamples = [];

        $recordDrift = static function (string $kind, string $path, string $actualMode, string $expectedMode, ?string $actualGroup, ?string $expectedGroup) use (&$driftSamples): void {
            if (count($driftSamples) < 100) {
                $driftSamples[] = [
                    'kind' => $kind,
                    'path' => $path,
                    'actualMode' => $actualMode,
                    'expectedMode' => $expectedMode,
                    'actualGroup' => $actualGroup,
                    'expectedGroup' => $expectedGroup,
                ];
            }
        };

        if (is_link($this->basePath)) {
            return [
                'ok' => false,
                'applied' => $apply,
                'storagePath' => $this->basePath,
                'expectedGroup' => $expectedGroupLabel,
                'checkedDirs' => 0,
                'checkedFiles' => 0,
                'driftDirCount' => 0,
                'driftFileCount' => 0,
                'repairedDirs' => 0,
                'repairedFiles' => 0,
                'symlinks' => [$this->basePath],
                'errors' => [sprintf('Storage root "%s" is a symbolic link.', $this->basePath)],
                'driftSamples' => [],
            ];
        }

        if (!is_dir($this->basePath)) {
            return [
                'ok' => false,
                'applied' => $apply,
                'storagePath' => $this->basePath,
                'expectedGroup' => $expectedGroupLabel,
                'checkedDirs' => 0,
                'checkedFiles' => 0,
                'driftDirCount' => 0,
                'driftFileCount' => 0,
                'repairedDirs' => 0,
                'repairedFiles' => 0,
                'symlinks' => [],
                'errors' => [sprintf('Storage root "%s" does not exist.', $this->basePath)],
                'driftSamples' => [],
            ];
        }

        $realBase = realpath($this->basePath);
        if ($realBase === false) {
            $errors[] = 'Failed to resolve realpath of storage root.';
            $realBase = $this->basePath;
        }

        $checkedDirs++;
        if ($this->isPosix()) {
            $rootPerms = fileperms($this->basePath) & 07777;
            $rootGid = @filegroup($this->basePath);
            $groupMismatch = $targetGid !== null && $rootGid !== $targetGid;
            $modeMismatch = !in_array($rootPerms, [self::MODE_STORAGE_ROOT, self::MODE_SHARED_DIR], true);
            if ($modeMismatch || $groupMismatch) {
                $driftDirCount++;
                $recordDrift('dir', $this->basePath, sprintf('%04o', $rootPerms), '0750', $this->resolveGroupName($rootGid !== false ? $rootGid : null, null), $expectedGroupLabel);
                if ($apply) {
                    try {
                        $desiredRoot = ($rootPerms & 02000) !== 0 ? self::MODE_SHARED_DIR : self::MODE_STORAGE_ROOT;
                        $this->enforceDirModeAndGroup($this->basePath, $desiredRoot, $targetGid);
                        $repairedDirs++;
                    } catch (RuntimeException $e) {
                        $errors[] = $e->getMessage();
                    }
                }
            }
        }

        $targets = [
            'staging' => ['dirMode' => self::MODE_STAGING_DIR, 'fileMode' => self::MODE_STAGING_FILE],
            'eml' => ['dirMode' => self::MODE_SHARED_DIR, 'fileMode' => self::MODE_SHARED_FILE],
            'attachments' => ['dirMode' => self::MODE_SHARED_DIR, 'fileMode' => self::MODE_SHARED_FILE],
        ];

        foreach ($targets as $sub => $modes) {
            $subPath = $this->basePath . DIRECTORY_SEPARATOR . $sub;
            if (is_link($subPath)) {
                $symlinks[] = $subPath;
                $errors[] = sprintf('Symlink detected at "%s".', $subPath);
                continue;
            }
            if (!file_exists($subPath)) {
                $driftDirCount++;
                $recordDrift(
                    'dir',
                    $subPath,
                    'missing',
                    sprintf('%04o', $modes['dirMode']),
                    null,
                    $sub === 'staging' ? null : $expectedGroupLabel
                );
                if ($apply) {
                    try {
                        if (!mkdir($subPath, $modes['dirMode'], false) && !is_dir($subPath)) {
                            throw new RuntimeException(sprintf('Unable to create storage subdirectory "%s".', $subPath));
                        }
                        $this->enforceDirModeAndGroup($subPath, $modes['dirMode'], $sub === 'staging' ? null : $targetGid);
                        $repairedDirs++;
                    } catch (RuntimeException $e) {
                        $errors[] = $e->getMessage();
                    }
                }
                continue;
            }
            if (!is_dir($subPath)) {
                $errors[] = sprintf('Expected directory "%s", found regular file.', $subPath);
                continue;
            }

            $queue = [$subPath];
            while ($queue !== []) {
                $curDir = array_shift($queue);
                if (is_link($curDir)) {
                    $symlinks[] = $curDir;
                    $errors[] = sprintf('Symlink detected at "%s".', $curDir);
                    continue;
                }
                $realCur = realpath($curDir);
                if ($realCur === false || ($realCur !== $realBase && !str_starts_with($realCur, $realBase . DIRECTORY_SEPARATOR))) {
                    $errors[] = sprintf('Directory "%s" escapes storage root.', $curDir);
                    continue;
                }

                $checkedDirs++;
                if ($this->isPosix()) {
                    clearstatcache(true, $curDir);
                    $actualPerms = fileperms($curDir) & 07777;
                    $actualGid = @filegroup($curDir);
                    $gidDiff = $sub !== 'staging' && $targetGid !== null && $actualGid !== $targetGid;
                    $modeDiff = ($actualPerms & 07777) !== $modes['dirMode'];
                    if ($modeDiff || $gidDiff) {
                        $driftDirCount++;
                        $recordDrift(
                            'dir',
                            $curDir,
                            sprintf('%04o', $actualPerms),
                            sprintf('%04o', $modes['dirMode']),
                            $this->resolveGroupName($actualGid !== false ? $actualGid : null, null),
                            $sub === 'staging' ? $this->resolveGroupName($actualGid !== false ? $actualGid : null, null) : $expectedGroupLabel
                        );
                        if ($apply) {
                            try {
                                $this->enforceDirModeAndGroup($curDir, $modes['dirMode'], $sub === 'staging' ? null : $targetGid);
                                $repairedDirs++;
                            } catch (RuntimeException $e) {
                                $errors[] = $e->getMessage();
                            }
                        }
                    }
                }

                $entries = @scandir($curDir);
                if ($entries === false) {
                    $errors[] = sprintf('Failed scanning directory "%s".', $curDir);
                    continue;
                }
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $child = $curDir . DIRECTORY_SEPARATOR . $entry;
                    if (is_link($child)) {
                        $symlinks[] = $child;
                        $errors[] = sprintf('Symlink detected inside storage path: "%s".', $child);
                        continue;
                    }
                    if (is_dir($child)) {
                        $queue[] = $child;
                        continue;
                    }
                    if (!is_file($child)) {
                        $errors[] = sprintf('Unsupported filesystem entry "%s".', $child);
                        continue;
                    }

                    $checkedFiles++;
                    if ($this->isPosix()) {
                        clearstatcache(true, $child);
                        $actualFilePerms = fileperms($child) & 07777;
                        $actualFileGid = @filegroup($child);
                        $fileGidDiff = $sub !== 'staging' && $targetGid !== null && $actualFileGid !== $targetGid;
                        $fileModeDiff = $actualFilePerms !== $modes['fileMode'];
                        if ($fileModeDiff || $fileGidDiff) {
                            $driftFileCount++;
                            $recordDrift(
                                'file',
                                $child,
                                sprintf('%04o', $actualFilePerms),
                                sprintf('%04o', $modes['fileMode']),
                                $this->resolveGroupName($actualFileGid !== false ? $actualFileGid : null, null),
                                $sub === 'staging' ? $this->resolveGroupName($actualFileGid !== false ? $actualFileGid : null, null) : $expectedGroupLabel
                            );
                            if ($apply) {
                                try {
                                    $this->enforceFileModeAndGroup($child, $modes['fileMode'], $sub === 'staging' ? null : $targetGid);
                                    $repairedFiles++;
                                } catch (RuntimeException $e) {
                                    $errors[] = $e->getMessage();
                                }
                            }
                        }
                    }
                }
            }
        }

        $remainingDrift = ($driftDirCount - $repairedDirs) + ($driftFileCount - $repairedFiles);
        return [
            'ok' => $symlinks === [] && $errors === [] && ($apply ? $remainingDrift <= 0 : ($driftDirCount === 0 && $driftFileCount === 0)),
            'applied' => $apply,
            'storagePath' => $this->basePath,
            'expectedGroup' => $expectedGroupLabel,
            'checkedDirs' => $checkedDirs,
            'checkedFiles' => $checkedFiles,
            'driftDirCount' => $driftDirCount,
            'driftFileCount' => $driftFileCount,
            'repairedDirs' => $repairedDirs,
            'repairedFiles' => $repairedFiles,
            'symlinks' => $symlinks,
            'errors' => $errors,
            'driftSamples' => $driftSamples,
        ];
    }

    /**
     * Computes current total bytes consumed under eml/ and attachments/.
     */
    public function getUsedBytes(): int
    {
        $total = 0;
        foreach (['eml', 'attachments'] as $sub) {
            $root = $this->basePath . DIRECTORY_SEPARATOR . $sub;
            if (!is_dir($root)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isLink()) {
                    throw new RuntimeException(sprintf('Symlink detected inside storage path "%s".', $file->getPathname()));
                }
                if ($file->isFile()) {
                    $total += $file->getSize();
                }
            }
        }

        return $total;
    }

    public function hasCapacityFor(int $additionalBytes): bool
    {
        return ($this->getUsedBytes() + max(0, $additionalBytes)) <= $this->maxStorageBytes;
    }

    public function getMaxStorageBytes(): int
    {
        return $this->maxStorageBytes;
    }

    /**
     * Removes unreferenced files in eml/ and attachments/ and stale staging files older than $stagingMaxAgeSeconds.
     *
     * @param array<string, true> $referencedKeys
     */
    public function purgeOrphans(array $referencedKeys, int $stagingMaxAgeSeconds = 900): int
    {
        $removed = 0;
        $now = time();

        $stagingDir = $this->basePath . DIRECTORY_SEPARATOR . 'staging';
        if (is_dir($stagingDir)) {
            foreach (glob($stagingDir . DIRECTORY_SEPARATOR . '*.tmp') ?: [] as $tmp) {
                $mtime = filemtime($tmp);
                if ($mtime !== false && ($now - $mtime) >= $stagingMaxAgeSeconds) {
                    if (@unlink($tmp)) {
                        $removed++;
                    }
                }
            }
        }

        foreach (['eml', 'attachments'] as $sub) {
            $root = $this->basePath . DIRECTORY_SEPARATOR . $sub;
            if (!is_dir($root)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                /** @var \SplFileInfo $file */
                if (!$file->isFile()) {
                    continue;
                }
                // Skip very fresh files (< 120s) to avoid racing with in-flight commits
                $mtime = $file->getMTime();
                if ($mtime !== false && ($now - $mtime) < 120) {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($this->basePath) + 1));
                if (!isset($referencedKeys[$rel]) && @unlink($file->getPathname())) {
                    $removed++;
                }
            }
        }

        return $removed;
    }

    private function isPosix(): bool
    {
        return DIRECTORY_SEPARATOR === '/';
    }

    private function ensureBaseDirectory(): string
    {
        if (is_link($this->basePath)) {
            throw new RuntimeException(sprintf('Storage root "%s" cannot be a symbolic link.', $this->basePath));
        }
        $created = false;
        if (!is_dir($this->basePath)) {
            if (!mkdir($this->basePath, self::MODE_STORAGE_ROOT, true) && !is_dir($this->basePath)) {
                throw new RuntimeException(sprintf('Unable to create storage base directory "%s".', $this->basePath));
            }
            $created = true;
        }
        if (is_link($this->basePath)) {
            throw new RuntimeException(sprintf('Storage root "%s" cannot be a symbolic link.', $this->basePath));
        }
        if ($created && $this->isPosix() && !chmod($this->basePath, self::MODE_STORAGE_ROOT)) {
            throw new RuntimeException(sprintf('Unable to enforce permissions 0750 on newly created storage base "%s".', $this->basePath));
        }
        $realBase = realpath($this->basePath);
        if ($realBase === false) {
            throw new RuntimeException(sprintf('Unable to resolve storage base directory "%s".', $this->basePath));
        }

        return $realBase;
    }

    private function ensureSharedDirectoryChain(string $relativeSubdir, string $realBase, ?int $targetGid): string
    {
        $clean = trim(str_replace('\\', '/', $relativeSubdir), '/');
        if ($clean === '') {
            throw new RuntimeException('Storage subdirectory cannot be empty.');
        }

        $cursor = $this->basePath;
        foreach (explode('/', $clean) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, "\0")) {
                throw new RuntimeException(sprintf('Invalid storage directory segment "%s".', $segment));
            }
            $cursor .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($cursor)) {
                throw new RuntimeException(sprintf('Symlink detected inside storage directory chain "%s".', $cursor));
            }
            if (!is_dir($cursor) && !mkdir($cursor, self::MODE_SHARED_DIR, false) && !is_dir($cursor)) {
                throw new RuntimeException(sprintf('Unable to create storage directory "%s".', $cursor));
            }
            $this->assertNotSymlinkAndContained($cursor, $realBase);
            $this->enforceDirModeAndGroup($cursor, self::MODE_SHARED_DIR, $targetGid);
        }

        return $cursor;
    }

    private function assertNotSymlinkAndContained(string $path, string $realBase): void
    {
        if (is_link($path)) {
            throw new RuntimeException(sprintf('Symlink detected inside storage path "%s".', $path));
        }
        $real = realpath($path);
        if ($real === false || ($real !== $realBase && !str_starts_with($real, $realBase . DIRECTORY_SEPARATOR))) {
            throw new RuntimeException(sprintf('Storage path "%s" escapes configured root.', $path));
        }
    }

    private function enforceDirModeAndGroup(string $dirPath, int $mode, ?int $targetGid): void
    {
        if (!$this->isPosix()) {
            return;
        }
        if (is_link($dirPath)) {
            throw new RuntimeException(sprintf('Refusing chmod/chgrp on symlink "%s".', $dirPath));
        }
        if ($targetGid !== null) {
            clearstatcache(true, $dirPath);
            $currentGid = @filegroup($dirPath);
            if ($currentGid !== $targetGid) {
                if (!@chgrp($dirPath, $targetGid)) {
                    throw new RuntimeException(sprintf('Failed to assign storage group on directory "%s".', $dirPath));
                }
            }
        }
        if (!chmod($dirPath, $mode)) {
            throw new RuntimeException(sprintf('Failed to chmod directory "%s" to %04o.', $dirPath, $mode));
        }
        clearstatcache(true, $dirPath);
        $actual = fileperms($dirPath) & 07777;
        if ($actual !== $mode) {
            throw new RuntimeException(sprintf('Directory "%s" permissions %04o do not match required %04o.', $dirPath, $actual, $mode));
        }
    }

    private function enforceFileModeAndGroup(string $filePath, int $mode, ?int $targetGid): void
    {
        if (!$this->isPosix()) {
            return;
        }
        if (is_link($filePath)) {
            throw new RuntimeException(sprintf('Refusing chmod/chgrp on symlink "%s".', $filePath));
        }
        if ($targetGid !== null) {
            clearstatcache(true, $filePath);
            $currentGid = @filegroup($filePath);
            if ($currentGid !== $targetGid) {
                if (!@chgrp($filePath, $targetGid)) {
                    throw new RuntimeException(sprintf('Failed to assign storage group on file "%s".', $filePath));
                }
            }
        }
        if (!chmod($filePath, $mode)) {
            throw new RuntimeException(sprintf('Failed to chmod file "%s" to %04o.', $filePath, $mode));
        }
        clearstatcache(true, $filePath);
        $actual = fileperms($filePath) & 07777;
        if ($actual !== $mode) {
            throw new RuntimeException(sprintf('File "%s" permissions %04o do not match required %04o.', $filePath, $actual, $mode));
        }
    }

    private function resolveTargetGid(?string $overrideGroupName = null): ?int
    {
        if (!$this->isPosix()) {
            return null;
        }
        $groupName = $overrideGroupName ?? $this->expectedGroup;
        if ($groupName !== null && $groupName !== '') {
            if (!function_exists('posix_getgrnam')) {
                throw new RuntimeException('posix extension is required when specifying explicit group ownership.');
            }
            $info = posix_getgrnam($groupName);
            if (!is_array($info) || !isset($info['gid'])) {
                throw new RuntimeException(sprintf('Configured storage group "%s" does not exist.', $groupName));
            }
            return (int) $info['gid'];
        }
        if (is_dir($this->basePath)) {
            $gid = @filegroup($this->basePath);
            return $gid !== false ? $gid : null;
        }
        return function_exists('posix_getegid') ? posix_getegid() : null;
    }

    private function resolveGroupName(?int $gid, ?string $fallback): ?string
    {
        if ($gid !== null && function_exists('posix_getgrgid')) {
            $info = @posix_getgrgid($gid);
            if (is_array($info) && isset($info['name'])) {
                return (string) $info['name'];
            }
        }
        return $fallback ?? ($gid !== null ? (string) $gid : null);
    }
}
