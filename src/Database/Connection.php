<?php

declare(strict_types=1);

namespace LunvexMail\Database;

use LunvexMail\Config\AppConfig;
use PDO;

/**
 * Creates hardened MariaDB PDO connections configured strictly in UTC.
 */
final class Connection
{
    public static function createForApp(AppConfig $config): PDO
    {
        return self::connect(
            $config->dbHost,
            $config->dbPort,
            $config->dbName,
            $config->dbUser,
            $config->dbPassword,
            $config->dbCharset
        );
    }

    public static function createForIngest(AppConfig $config): PDO
    {
        return self::connect(
            $config->dbHost,
            $config->dbPort,
            $config->dbName,
            $config->ingestDbUser,
            $config->ingestDbPassword,
            $config->dbCharset
        );
    }

    public static function connect(
        string $host,
        int $port,
        string $dbName,
        string $user,
        string $password,
        string $charset = 'utf8mb4',
    ): PDO {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $dbName, $charset);

        $pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);

        $pdo->exec("SET time_zone = '+00:00'");

        return $pdo;
    }
}
