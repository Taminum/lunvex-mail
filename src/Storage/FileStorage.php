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
    public function __construct(
        private readonly string $basePath,
        private readonly int $maxStorageBytes,
    ) {
    }

    public function ensureDirectoryStructure(): void
    {
        foreach (['staging', 'eml', 'attachments'] as $sub) {
            $dir = $this->basePath . DIRECTORY_SEPARATOR . $sub;
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new RuntimeException(sprintf('Unable to create storage subdirectory "%s".', $dir));
            }
        }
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
        $written = file_put_contents($stagingPath, $bytes, LOCK_EX);
        if ($written === false || $written !== strlen($bytes)) {
            @unlink($stagingPath);
            throw new RuntimeException('Failed to write staged file.');
        }

        return [
            'stagingPath' => $stagingPath,
            'targetKey' => $targetKey,
        ];
    }

    /**
     * Moves a staged file into its final committed storage path.
     */
    public function promoteStaged(string $stagingPath, string $targetKey): void
    {
        $destPath = $this->resolveKeyPath($targetKey);
        $destDir = dirname($destPath);
        if (!is_dir($destDir) && !mkdir($destDir, 0750, true) && !is_dir($destDir)) {
            throw new RuntimeException(sprintf('Unable to create target directory "%s".', $destDir));
        }

        if (!@rename($stagingPath, $destPath)) {
            if (!@copy($stagingPath, $destPath)) {
                throw new RuntimeException(sprintf('Failed to promote staged file to "%s".', $targetKey));
            }
            @unlink($stagingPath);
        }
        @chmod($destPath, 0640);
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
     * Resolves a validated internal storage key strictly inside basePath.
     */
    public function resolveKeyPath(string $key): string
    {
        if (preg_match('#^(?:eml|attachments)/\d{4}/\d{2}/\d{2}/[a-f0-9]{32}\.[a-z0-9]{1,10}$#', $key) !== 1) {
            throw new RuntimeException('Invalid storage key format.');
        }

        return $this->basePath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $key);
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
}
