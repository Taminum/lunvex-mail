<?php

declare(strict_types=1);

namespace LunvexMail\Admin;

/**
 * Atomically persists lightweight non-sensitive liveness heartbeats for scheduler and worker ticks.
 */
final class HeartbeatWriter
{
    /**
     * @param array<string, mixed> $extra
     */
    public static function write(string $path, array $extra = []): bool
    {
        $trimmed = trim($path);
        if ($trimmed === '') {
            return false;
        }
        $dir = dirname($trimmed);
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0770, true) && !is_dir($dir)) {
                return false;
            }
        }
        if (!is_writable($dir)) {
            return false;
        }

        $payload = array_merge([
            'status' => 'ok',
            'collectedAtUtc' => gmdate('Y-m-d\TH:i:s\Z'),
            'pid' => getmypid() ?: null,
        ], $extra);

        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return false;
        }

        $tmp = $trimmed . '.tmp.' . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $encoded . "\n", LOCK_EX) === false) {
            @unlink($tmp);
            return false;
        }
        if (DIRECTORY_SEPARATOR === '/') {
            @chmod($tmp, 0640);
        }
        if (!@rename($tmp, $trimmed)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }
}
