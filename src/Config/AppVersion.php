<?php

declare(strict_types=1);

namespace LunvexMail\Config;

/**
 * Central release identifier and deterministic static-asset cache-busting helper.
 */
final class AppVersion
{
    public const VERSION = '1.3.0-rc.2';

    public static function assetVersion(string $projectRoot): string
    {
        $tracked = [
            $projectRoot . '/public/assets/css/app.css',
            $projectRoot . '/public/assets/js/app.js',
            $projectRoot . '/public/assets/js/admin.js',
            $projectRoot . '/public/assets/js/admin-domains-users.js',
            $projectRoot . '/public/assets/js/ui.js',
            $projectRoot . '/public/assets/js/state.js',
            $projectRoot . '/public/assets/js/api.js',
            $projectRoot . '/public/assets/js/i18n.js',
            $projectRoot . '/public/assets/js/notifications.js',
            $projectRoot . '/public/assets/i18n/en.js',
            $projectRoot . '/public/assets/i18n/ru.js',
            $projectRoot . '/public/assets/icons/icons-sprite.svg',
            $projectRoot . '/public/sw.js',
        ];

        $parts = [self::VERSION];
        foreach ($tracked as $file) {
            $mtime = @filemtime($file);
            $size = @filesize($file);
            $parts[] = basename($file) . ':' . ($mtime !== false ? (string) $mtime : '0') . ':' . ($size !== false ? (string) $size : '0');
        }

        return substr(hash('sha256', implode('|', $parts)), 0, 12);
    }
}
