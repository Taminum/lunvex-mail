<?php

declare(strict_types=1);

namespace LunvexMail;

use LunvexMail\Config\AppConfig;
use LunvexMail\Database\Connection;
use LunvexMail\Storage\FileStorage;
use PDO;

/**
 * Shared application bootstrapper for CLI commands and HTTP entrypoints.
 */
final class Bootstrap
{
    public static function projectRoot(): string
    {
        return dirname(__DIR__);
    }

    public static function loadConfig(bool $ingestOnly = false): AppConfig
    {
        return AppConfig::loadFromProject(self::projectRoot(), $ingestOnly);
    }

    public static function createAppPdo(AppConfig $config): PDO
    {
        return Connection::createForApp($config);
    }

    public static function createIngestPdo(AppConfig $config): PDO
    {
        return Connection::createForIngest($config);
    }

    public static function createStorage(AppConfig $config): FileStorage
    {
        return new FileStorage($config->storagePath, $config->maxStorageBytes);
    }
}
