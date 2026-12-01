<?php

declare(strict_types=1);

namespace LunvexMail\Config;

use LunvexMail\Address\AddressValidator;
use LunvexMail\Address\TtlPreset;
use RuntimeException;

/**
 * Immutable typed application configuration loaded from environment variables or a .env file.
 */
final readonly class AppConfig
{
    public function __construct(
        public string $env,
        public bool $debug,
        public string $appUrl,
        public string $appSecret,
        public string $primaryDomain,
        public string $mailHost,
        public string $dbHost,
        public int $dbPort,
        public string $dbName,
        public string $dbUser,
        public string $dbPassword,
        public string $dbCharset,
        public string $ingestDbUser,
        public string $ingestDbPassword,
        public string $storagePath,
        public string $backupsPath,
        public string $logPath,
        public int $maxMessageBytes,
        public int $maxAttachmentBytes,
        public int $maxAttachmentsPerMessage,
        public int $maxMimeParts,
        public int $maxMimeDepth,
        public int $maxStorageBytes,
        public bool $storeRawEml,
        public TtlPreset $defaultTtlPreset,
        public bool $allowRandomAddressGeneration,
        public int $loginMaxAttempts,
        public int $loginLockoutSeconds,
        public string $sessionName,
        public int $sessionTtlSeconds,
        public bool $sessionCookieSecure,
        public string $sessionCookieSameSite,
    ) {
    }

    /**
     * Loads configuration from an explicit key-value map (environment or parsed .env).
     *
     * @param array<string, string> $envMap
     */
    public static function fromArray(array $envMap): self
    {
        $get = static function (string $key, ?string $default = null) use ($envMap): string {
            if (array_key_exists($key, $envMap) && $envMap[$key] !== '') {
                return trim($envMap[$key]);
            }
            if ($default !== null) {
                return $default;
            }
            throw new RuntimeException(sprintf('Missing required configuration key "%s".', $key));
        };

        $toBool = static fn (string $raw): bool => in_array(strtolower($raw), ['1', 'true', 'yes', 'on'], true);

        $toPositiveInt = static function (string $key, string $raw): int {
            if (!ctype_digit($raw) || (int) $raw <= 0) {
                throw new RuntimeException(sprintf('Configuration key "%s" must be a positive integer.', $key));
            }
            return (int) $raw;
        };

        $sameSite = ucfirst(strtolower($get('SESSION_COOKIE_SAMESITE', 'Lax')));
        if (!in_array($sameSite, ['Lax', 'Strict'], true)) {
            throw new RuntimeException('SESSION_COOKIE_SAMESITE must be "Lax" or "Strict".');
        }

        $secret = $get('APP_SECRET');
        if (strlen($secret) < 32 || str_starts_with($secret, 'replace-with-')) {
            throw new RuntimeException('APP_SECRET must be set to a cryptographically random value of at least 32 characters.');
        }

        return new self(
            env: $get('APP_ENV', 'production'),
            debug: $toBool($get('APP_DEBUG', 'false')),
            appUrl: rtrim($get('APP_URL'), '/'),
            appSecret: $secret,
            primaryDomain: AddressValidator::normalizeDomain($get('MAIL_PRIMARY_DOMAIN')),
            mailHost: AddressValidator::normalizeDomain($get('MAIL_HOST')),
            dbHost: $get('DB_HOST', '127.0.0.1'),
            dbPort: $toPositiveInt('DB_PORT', $get('DB_PORT', '3306')),
            dbName: $get('DB_NAME'),
            dbUser: $get('DB_USER'),
            dbPassword: $get('DB_PASSWORD'),
            dbCharset: $get('DB_CHARSET', 'utf8mb4'),
            ingestDbUser: $get('INGEST_DB_USER', $get('DB_USER')),
            ingestDbPassword: $get('INGEST_DB_PASSWORD', $get('DB_PASSWORD')),
            storagePath: rtrim($get('STORAGE_PATH'), '/\\'),
            backupsPath: rtrim($get('BACKUPS_PATH', '/var/backups/lunvex-mail'), '/\\'),
            logPath: rtrim($get('LOG_PATH', '/var/log/lunvex-mail'), '/\\'),
            maxMessageBytes: $toPositiveInt('MAX_MESSAGE_BYTES', $get('MAX_MESSAGE_BYTES', '10485760')),
            maxAttachmentBytes: $toPositiveInt('MAX_ATTACHMENT_BYTES', $get('MAX_ATTACHMENT_BYTES', '2097152')),
            maxAttachmentsPerMessage: $toPositiveInt('MAX_ATTACHMENTS_PER_MESSAGE', $get('MAX_ATTACHMENTS_PER_MESSAGE', '20')),
            maxMimeParts: $toPositiveInt('MAX_MIME_PARTS', $get('MAX_MIME_PARTS', '100')),
            maxMimeDepth: $toPositiveInt('MAX_MIME_DEPTH', $get('MAX_MIME_DEPTH', '12')),
            maxStorageBytes: $toPositiveInt('MAX_STORAGE_BYTES', $get('MAX_STORAGE_BYTES', '5368709120')),
            storeRawEml: $toBool($get('STORE_RAW_EML', 'true')),
            defaultTtlPreset: TtlPreset::fromInput($get('DEFAULT_TTL_PRESET', '24h')),
            allowRandomAddressGeneration: $toBool($get('ALLOW_RANDOM_ADDRESS_GENERATION', 'true')),
            loginMaxAttempts: $toPositiveInt('LOGIN_MAX_ATTEMPTS', $get('LOGIN_MAX_ATTEMPTS', '5')),
            loginLockoutSeconds: $toPositiveInt('LOGIN_LOCKOUT_SECONDS', $get('LOGIN_LOCKOUT_SECONDS', '900')),
            sessionName: $get('SESSION_NAME', 'lunvex_sid'),
            sessionTtlSeconds: $toPositiveInt('SESSION_TTL_SECONDS', $get('SESSION_TTL_SECONDS', '86400')),
            sessionCookieSecure: $toBool($get('SESSION_COOKIE_SECURE', 'true')),
            sessionCookieSameSite: $sameSite,
        );
    }

    /**
     * Parses a .env file into an associative array without mutating process globals.
     *
     * @return array<string, string>
     */
    public static function parseDotEnvFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException(sprintf('Environment file "%s" does not exist or is not readable.', $path));
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new RuntimeException(sprintf('Failed to read environment file "%s".', $path));
        }

        $values = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $pos));
            $val = trim(substr($trimmed, $pos + 1));
            if (strlen($val) >= 2 && (($val[0] === '"' && $val[-1] === '"') || ($val[0] === "'" && $val[-1] === "'"))) {
                $val = substr($val, 1, -1);
            }
            $values[$key] = $val;
        }

        return $values;
    }

    /**
     * Loads configuration from LUNVEX_ENV_FILE, <projectRoot>/.env, or process environment.
     */
    public static function loadFromProject(string $projectRoot): self
    {
        $envFile = $_SERVER['LUNVEX_ENV_FILE']
            ?? $_ENV['LUNVEX_ENV_FILE']
            ?? getenv('LUNVEX_ENV_FILE');
        if (is_string($envFile) && $envFile !== '') {
            $fileMap = self::parseDotEnvFile($envFile);
        } elseif (is_file($projectRoot . '/.env')) {
            $fileMap = self::parseDotEnvFile($projectRoot . '/.env');
        } else {
            $fileMap = [];
        }

        $merged = $fileMap;
        foreach ($_ENV as $k => $v) {
            if (is_string($k) && is_string($v) && $v !== '') {
                $merged[$k] = $v;
            }
        }
        foreach ($_SERVER as $k => $v) {
            if (is_string($k) && is_string($v) && $v !== '' && !array_key_exists($k, $merged)) {
                $merged[$k] = $v;
            }
        }

        return self::fromArray($merged);
    }
}
