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
        public int $storageQuotaCeilingBytes = 0,
        public int $diskReserveBytes = 134_217_728,
        public int $diskReserveMinBytes = 0,
        public int $mailMaxMessageCeilingBytes = 104_857_600,
        public ?int $postfixMessageSizeLimitBytes = null,
        public ?string $rcloneRemote = null,
        public ?string $rcloneConfigPath = null,
        public ?string $rspamdUrl = null,
        public ?string $phpFpmService = null,
        public string $postfixQueueProbePath = '/run/lunvex-mail/postfix-queue.json',
        public int $telemetryStaleSeconds = 300,
        public bool $mailHostIpv6Enabled = false,
        public ?string $companionExtensionId = null,
        public string $runtimeMode = 'native',
        public string $smtpProbeHost = '127.0.0.1',
        public int $smtpProbePort = 25,
        public ?string $webProbeUrl = null,
        public ?string $fpmProbeUrl = null,
        public string $schedulerHeartbeatPath = '/run/lunvex-mail/scheduler-heartbeat.json',
        public string $workerHeartbeatPath = '/run/lunvex-mail/worker-heartbeat.json',
        public string $tlsMode = 'auto',
        public ?string $tlsCertPath = null,
        public ?string $tlsMailCertPath = null,
    ) {
    }

    /**
     * Loads configuration from an explicit key-value map (environment or parsed .env).
     *
     * @param array<string, string> $envMap
     */
    public static function fromArray(array $envMap, bool $ingestOnly = false): self
    {
        $resolveRaw = static function (string $key) use ($envMap): ?string {
            $hasDirect = array_key_exists($key, $envMap) && trim($envMap[$key]) !== '';
            $fileKey = $key . '_FILE';
            $hasFile = array_key_exists($fileKey, $envMap) && trim($envMap[$fileKey]) !== '';
            if ($hasDirect && $hasFile) {
                throw new RuntimeException(sprintf('Configuration conflict: set either "%s" or "%s", not both.', $key, $fileKey));
            }
            if ($hasDirect) {
                return trim($envMap[$key]);
            }
            if ($hasFile) {
                $path = trim($envMap[$fileKey]);
                if (!is_file($path) || !is_readable($path)) {
                    throw new RuntimeException(sprintf('Configuration file "%s" referenced by "%s" does not exist or is not readable.', $path, $fileKey));
                }
                $contents = file_get_contents($path);
                if (!is_string($contents)) {
                    throw new RuntimeException(sprintf('Failed reading configuration file "%s" referenced by "%s".', $path, $fileKey));
                }
                $trimmed = trim($contents);
                if ($trimmed === '') {
                    throw new RuntimeException(sprintf('Configuration file "%s" referenced by "%s" is empty.', $path, $fileKey));
                }
                return $trimmed;
            }
            return null;
        };

        $get = static function (string $key, ?string $default = null) use ($resolveRaw): string {
            $val = $resolveRaw($key);
            if ($val !== null) {
                return $val;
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

        $toNonNegativeInt = static function (string $key, string $raw): int {
            if (!ctype_digit($raw)) {
                throw new RuntimeException(sprintf('Configuration key "%s" must be a non-negative integer.', $key));
            }
            return (int) $raw;
        };

        $optionalStr = static fn (string $key): ?string => $resolveRaw($key);

        $sameSite = ucfirst(strtolower($get('SESSION_COOKIE_SAMESITE', 'Lax')));
        if (!in_array($sameSite, ['Lax', 'Strict'], true)) {
            throw new RuntimeException('SESSION_COOKIE_SAMESITE must be "Lax" or "Strict".');
        }

        $runtimeMode = strtolower($get('RUNTIME_MODE', 'native'));
        if (!in_array($runtimeMode, ['native', 'docker'], true)) {
            throw new RuntimeException('RUNTIME_MODE must be "native" or "docker".');
        }

        $tlsMode = strtolower($get('TLS_MODE', 'auto'));
        if (!in_array($tlsMode, ['auto', 'certbot', 'external_proxy', 'disabled'], true)) {
            throw new RuntimeException('TLS_MODE must be "auto", "certbot", "external_proxy", or "disabled".');
        }

        $smtpProbeHost = self::normalizeProbeHost($get('SMTP_PROBE_HOST', '127.0.0.1'));
        $smtpProbePort = $toPositiveInt('SMTP_PROBE_PORT', $get('SMTP_PROBE_PORT', '25'));
        if ($smtpProbePort > 65535) {
            throw new RuntimeException('Configuration key "SMTP_PROBE_PORT" must be between 1 and 65535.');
        }

        $secret = $get('APP_SECRET');
        if (strlen($secret) < 32 || str_starts_with($secret, 'replace-with-')) {
            throw new RuntimeException('APP_SECRET must be set to a cryptographically random value of at least 32 characters.');
        }

        $ingestUser = $get('INGEST_DB_USER', $ingestOnly ? 'lunvex_ingest' : $get('DB_USER'));
        $ingestPass = $resolveRaw('INGEST_DB_PASSWORD');
        $dbUser = $ingestOnly ? $get('DB_USER', $ingestUser) : $get('DB_USER');
        $dbPassword = $ingestOnly
            ? ($resolveRaw('DB_PASSWORD') ?? $ingestPass ?? $get('DB_PASSWORD'))
            : $get('DB_PASSWORD');
        $ingestPassFinal = $ingestPass ?? $dbPassword;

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
            dbUser: $dbUser,
            dbPassword: $dbPassword,
            dbCharset: $get('DB_CHARSET', 'utf8mb4'),
            ingestDbUser: $ingestUser,
            ingestDbPassword: $ingestPassFinal,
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
            storageQuotaCeilingBytes: $toNonNegativeInt('STORAGE_QUOTA_CEILING_BYTES', $get('STORAGE_QUOTA_CEILING_BYTES', '0')),
            diskReserveBytes: $toNonNegativeInt('DISK_RESERVE_BYTES', $get('DISK_RESERVE_BYTES', '134217728')),
            diskReserveMinBytes: $toNonNegativeInt('DISK_RESERVE_MIN_BYTES', $get('DISK_RESERVE_MIN_BYTES', '0')),
            mailMaxMessageCeilingBytes: $toPositiveInt('MAIL_MAX_MESSAGE_CEILING_BYTES', $get('MAIL_MAX_MESSAGE_CEILING_BYTES', '104857600')),
            postfixMessageSizeLimitBytes: ($rawPostfix = $optionalStr('POSTFIX_MESSAGE_SIZE_LIMIT')) !== null
                ? $toPositiveInt('POSTFIX_MESSAGE_SIZE_LIMIT', $rawPostfix)
                : null,
            rcloneRemote: $optionalStr('RCLONE_REMOTE'),
            rcloneConfigPath: $optionalStr('RCLONE_CONFIG'),
            rspamdUrl: $optionalStr('RSPAMD_URL'),
            phpFpmService: self::normalizePhpFpmService($optionalStr('PHP_FPM_SERVICE')),
            postfixQueueProbePath: $optionalStr('POSTFIX_QUEUE_PROBE_PATH') ?? '/run/lunvex-mail/postfix-queue.json',
            telemetryStaleSeconds: $toPositiveInt('TELEMETRY_STALE_SECONDS', $get('TELEMETRY_STALE_SECONDS', '300')),
            mailHostIpv6Enabled: $toBool($get('MAIL_HOST_IPV6_ENABLED', 'false')),
            companionExtensionId: self::normalizeCompanionExtensionId($optionalStr('COMPANION_EXTENSION_ID')),
            runtimeMode: $runtimeMode,
            smtpProbeHost: $smtpProbeHost,
            smtpProbePort: $smtpProbePort,
            webProbeUrl: self::normalizeOptionalInternalUrl('WEB_PROBE_URL', $optionalStr('WEB_PROBE_URL')),
            fpmProbeUrl: self::normalizeOptionalInternalUrl('FPM_PROBE_URL', $optionalStr('FPM_PROBE_URL')),
            schedulerHeartbeatPath: $optionalStr('SCHEDULER_HEARTBEAT_PATH') ?? '/run/lunvex-mail/scheduler-heartbeat.json',
            workerHeartbeatPath: $optionalStr('WORKER_HEARTBEAT_PATH') ?? '/run/lunvex-mail/worker-heartbeat.json',
            tlsMode: $tlsMode,
            tlsCertPath: $optionalStr('TLS_CERT_PATH'),
            tlsMailCertPath: $optionalStr('TLS_MAIL_CERT_PATH'),
        );
    }

    private static function normalizeProbeHost(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || strlen($trimmed) > 253 || preg_match('/^[A-Za-z0-9.:_-]+$/', $trimmed) !== 1) {
            throw new RuntimeException('Configuration key "SMTP_PROBE_HOST" must be a valid hostname or IP literal.');
        }
        return $trimmed;
    }

    private static function normalizeOptionalInternalUrl(string $key, ?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        $parsed = parse_url($trimmed);
        $scheme = is_array($parsed) ? strtolower((string) ($parsed['scheme'] ?? '')) : '';
        if (!is_array($parsed) || !in_array($scheme, ['http', 'https'], true) || empty($parsed['host'])) {
            throw new RuntimeException(sprintf('Configuration key "%s" must be an http:// or https:// URL.', $key));
        }
        return $trimmed;
    }

    public static function normalizeCompanionExtensionId(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        $isEmailLike = strlen($trimmed) <= 128 && preg_match('/^[A-Za-z0-9._-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/', $trimmed) === 1;
        $isUuid = preg_match('/^\{[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\}$/', $trimmed) === 1;
        if (!$isEmailLike && !$isUuid) {
            throw new RuntimeException(
                'Configuration key "COMPANION_EXTENSION_ID" must be a valid Firefox add-on ID (email-style or {UUID}).'
            );
        }
        return $trimmed;
    }

    public static function normalizePhpFpmService(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = strtolower(trim($raw));
        if ($trimmed === '') {
            return null;
        }
        if (strlen($trimmed) > 64 || preg_match('/^(?:php(?:\d+\.\d+)?-fpm|php-fpm)(?:\.service)?$/', $trimmed) !== 1) {
            throw new RuntimeException(
                'Configuration key "PHP_FPM_SERVICE" must name a valid PHP-FPM systemd unit (e.g. php8.3-fpm.service or php8.5-fpm.service).'
            );
        }
        return str_ends_with($trimmed, '.service') ? $trimmed : $trimmed . '.service';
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
    public static function loadFromProject(string $projectRoot, bool $ingestOnly = false): self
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
        $procEnv = getenv();
        if (is_array($procEnv)) {
            foreach ($procEnv as $k => $v) {
                if (is_string($k) && is_string($v) && $v !== '') {
                    $merged[$k] = $v;
                }
            }
        }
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

        return self::fromArray($merged, $ingestOnly);
    }
}
