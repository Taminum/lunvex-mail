<?php

declare(strict_types=1);

namespace LunvexMail\Storage;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Default native PHP filesystem probe inspecting mounted disk capacities and directory usage.
 */
final class NativeFilesystemProbe implements FilesystemProbeInterface
{
    public function getTotalSpace(string $path): ?int
    {
        $resolved = $this->resolveExistingAncestor($path);
        if ($resolved === null) {
            return null;
        }
        $bytes = @disk_total_space($resolved);
        return is_float($bytes) || is_int($bytes) ? max(0, (int) $bytes) : null;
    }

    public function getFreeSpace(string $path): ?int
    {
        $resolved = $this->resolveExistingAncestor($path);
        if ($resolved === null) {
            return null;
        }
        $bytes = @disk_free_space($resolved);
        return is_float($bytes) || is_int($bytes) ? max(0, (int) $bytes) : null;
    }

    public function getDeviceId(string $path): int|string|null
    {
        $resolved = $this->resolveExistingAncestor($path);
        if ($resolved === null) {
            return null;
        }
        $stat = @stat($resolved);
        if (!is_array($stat) || !isset($stat['dev'])) {
            return null;
        }

        return $stat['dev'];
    }

    public function getDirectorySizeBytes(string $path): int
    {
        if (!is_dir($path)) {
            return 0;
        }

        $total = 0;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            /** @var SplFileInfo $file */
            if ($file->isFile()) {
                $size = $file->getSize();
                if ($size > 0) {
                    $total += $size;
                }
            }
        }

        return $total;
    }

    private function resolveExistingAncestor(string $path): ?string
    {
        $candidate = rtrim($path, '/\\');
        if ($candidate === '') {
            $candidate = DIRECTORY_SEPARATOR;
        }

        for ($i = 0; $i < 12; $i++) {
            if (file_exists($candidate)) {
                return $candidate;
            }
            $parent = dirname($candidate);
            if ($parent === $candidate) {
                break;
            }
            $candidate = $parent;
        }

        return null;
    }
}
