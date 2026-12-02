<?php

declare(strict_types=1);

namespace LunvexMail\Storage;

/**
 * Abstracts host filesystem space/device queries for testability and safe degradation.
 */
interface FilesystemProbeInterface
{
    public function getTotalSpace(string $path): ?int;

    public function getFreeSpace(string $path): ?int;

    public function getDeviceId(string $path): int|string|null;

    public function getDirectorySizeBytes(string $path): int;
}
