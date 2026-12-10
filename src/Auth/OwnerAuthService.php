<?php

declare(strict_types=1);

namespace LunvexMail\Auth;

use LunvexMail\Address\TtlPreset;
use LunvexMail\Config\AppConfig;
use PDO;
use RuntimeException;

/**
 * Single-owner authentication, session hardening, CSRF verification, and owner settings.
 */
final class OwnerAuthService
{
    public const ROLE_OWNER = 'owner';
    public const ROLE_USER = 'user';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const DEFAULT_THEME = 'dark';
    public const DEFAULT_LOCALE = 'en';

    private const DUMMY_BCRYPT_HASH = '$2y$10$abcdefghijklmnopqrstuuW9C2sC.hS48G3fH9v72z.0I/M3xO1Q6';

    public function __construct(
        private readonly PDO $pdo,
        private readonly AppConfig $config,
    ) {
    }

    /**
     * CLI provisioning or password reset for an Owner administrator account.
     */
    public function createOrResetOwner(string $username, string $plainPassword): int
    {
        $normalizedUser = strtolower(trim($username));
        if (preg_match('/^[a-z0-9._-]{3,64}$/', $normalizedUser) !== 1) {
            throw new RuntimeException('Username must be 3-64 lowercase alphanumeric/dot/underscore/hyphen characters.');
        }

        if (strlen($plainPassword) < 10) {
            throw new RuntimeException('Password must be at least 10 characters long.');
        }

        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        $hash = password_hash($plainPassword, $algo);
        $hasV130 = $this->hasV130OwnerColumns();

        if ($hasV130) {
            $existingStmt = $this->pdo->prepare('SELECT id, role FROM owners WHERE username = :username LIMIT 1');
            $existingStmt->execute(['username' => $normalizedUser]);
            $existing = $existingStmt->fetch();

            if (is_array($existing)) {
                if ((string) ($existing['role'] ?? self::ROLE_OWNER) !== self::ROLE_OWNER) {
                    throw new RuntimeException(sprintf('Account "%s" is a regular user; manage regular users via Administration -> Users.', $normalizedUser));
                }
                $upd = $this->pdo->prepare(
                    'UPDATE owners
                     SET password_hash = :hash,
                         status = \'active\',
                         paused_at = NULL,
                         updated_at = UTC_TIMESTAMP(),
                         password_changed_at = UTC_TIMESTAMP()
                     WHERE id = :id'
                );
                $upd->execute(['hash' => $hash, 'id' => (int) $existing['id']]);
                $this->bumpOwnerAuthEpoch((int) $existing['id']);
                return (int) $existing['id'];
            }

            $countOwners = (int) $this->pdo->query("SELECT COUNT(*) FROM owners WHERE role = 'owner'")->fetchColumn();
            if ($countOwners > 0) {
                throw new RuntimeException('An owner account already exists. Pass the existing owner username to reset its password.');
            }

            $ins = $this->pdo->prepare(
                'INSERT INTO owners (username, role, status, password_hash, created_at, updated_at, password_changed_at)
                 VALUES (:username, \'owner\', \'active\', :hash, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );
            $ins->execute(['username' => $normalizedUser, 'hash' => $hash]);
            $ownerId = (int) $this->pdo->lastInsertId();
            $this->ensureStorageCounterRow($ownerId);

            return $ownerId;
        }

        // Pre-006 schema fallback (single-owner compatibility during v1.0-v1.2 rollback/upgrade drills)
        $existingStmt = $this->pdo->prepare('SELECT id FROM owners WHERE username = :username LIMIT 1');
        $existingStmt->execute(['username' => $normalizedUser]);
        $existingId = $existingStmt->fetchColumn();
        if ($existingId !== false) {
            $upd = $this->pdo->prepare(
                'UPDATE owners SET password_hash = :hash, updated_at = UTC_TIMESTAMP(), password_changed_at = UTC_TIMESTAMP() WHERE id = :id'
            );
            $upd->execute(['hash' => $hash, 'id' => (int) $existingId]);
            return (int) $existingId;
        }
        if ((int) $this->pdo->query('SELECT COUNT(*) FROM owners')->fetchColumn() > 0) {
            throw new RuntimeException('An owner account already exists. Pass the existing owner username to reset its password.');
        }
        $ins = $this->pdo->prepare(
            'INSERT INTO owners (username, password_hash, created_at, updated_at, password_changed_at)
             VALUES (:username, :hash, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())'
        );
        $ins->execute(['username' => $normalizedUser, 'hash' => $hash]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Verifies credentials with persistent MariaDB rate-limiting and non-enumerating errors.
     *
     * @return array{ok: bool, ownerId: int|null, username: string|null, role: string|null, errorCode: string|null, retryAfterSeconds: int}
     */
    public function authenticate(string $username, string $password, string $clientIp): array
    {
        $normalizedUser = strtolower(trim($username));
        $scopeKey = hash('sha256', $clientIp . '|' . $normalizedUser);

        $lockRemaining = $this->getLockoutRemainingSeconds($scopeKey);
        if ($lockRemaining > 0) {
            return [
                'ok' => false,
                'ownerId' => null,
                'username' => null,
                'role' => null,
                'errorCode' => 'AUTH_RATE_LIMITED',
                'retryAfterSeconds' => $lockRemaining,
            ];
        }

        $hasV130 = $this->hasV130OwnerColumns();
        $sql = $hasV130
            ? 'SELECT id, username, role, status, password_hash FROM owners WHERE username = :username LIMIT 1'
            : 'SELECT id, username, password_hash FROM owners WHERE username = :username LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['username' => $normalizedUser]);
        $row = $stmt->fetch();

        if (!is_array($row)) {
            password_verify($password, self::DUMMY_BCRYPT_HASH);
            $this->recordFailedAttempt($scopeKey);
            return [
                'ok' => false,
                'ownerId' => null,
                'username' => null,
                'role' => null,
                'errorCode' => 'AUTH_INVALID_CREDENTIALS',
                'retryAfterSeconds' => 0,
            ];
        }

        if (!password_verify($password, (string) $row['password_hash'])) {
            $this->recordFailedAttempt($scopeKey);
            return [
                'ok' => false,
                'ownerId' => null,
                'username' => null,
                'role' => null,
                'errorCode' => 'AUTH_INVALID_CREDENTIALS',
                'retryAfterSeconds' => 0,
            ];
        }

        if ((string) ($row['status'] ?? self::STATUS_ACTIVE) !== self::STATUS_ACTIVE) {
            $this->clearRateLimit($scopeKey);
            return [
                'ok' => false,
                'ownerId' => (int) $row['id'],
                'username' => (string) $row['username'],
                'role' => (string) ($row['role'] ?? self::ROLE_USER),
                'errorCode' => 'AUTH_ACCOUNT_PAUSED',
                'retryAfterSeconds' => 0,
            ];
        }

        $this->clearRateLimit($scopeKey);

        if (password_needs_rehash((string) $row['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT)) {
            $newHash = password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
            $updSql = $hasV130
                ? 'UPDATE owners SET password_hash = :hash, last_login_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id'
                : 'UPDATE owners SET password_hash = :hash, updated_at = UTC_TIMESTAMP() WHERE id = :id';
            $upd = $this->pdo->prepare($updSql);
            $upd->execute(['hash' => $newHash, 'id' => (int) $row['id']]);
        } elseif ($hasV130) {
            $upd = $this->pdo->prepare('UPDATE owners SET last_login_at = UTC_TIMESTAMP() WHERE id = :id');
            $upd->execute(['id' => (int) $row['id']]);
        }

        return [
            'ok' => true,
            'ownerId' => (int) $row['id'],
            'username' => (string) $row['username'],
            'role' => (string) ($row['role'] ?? self::ROLE_OWNER),
            'errorCode' => null,
            'retryAfterSeconds' => 0,
        ];
    }

    public function verifyPasswordForOwner(int $ownerId, string $password): bool
    {
        if ($password === '') {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT password_hash FROM owners WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $ownerId]);
        $hash = $stmt->fetchColumn();

        return is_string($hash) && password_verify($password, $hash);
    }

    public function changePassword(int $ownerId, string $currentPassword, string $newPassword): void
    {
        if (strlen($newPassword) < 10) {
            throw new RuntimeException('PASSWORD_TOO_SHORT');
        }

        $stmt = $this->pdo->prepare('SELECT password_hash FROM owners WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $ownerId]);
        $hash = $stmt->fetchColumn();

        if (!is_string($hash) || !password_verify($currentPassword, $hash)) {
            throw new RuntimeException('CURRENT_PASSWORD_INVALID');
        }

        $newHash = password_hash($newPassword, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
        $upd = $this->pdo->prepare(
            'UPDATE owners SET password_hash = :hash, updated_at = UTC_TIMESTAMP(), password_changed_at = UTC_TIMESTAMP() WHERE id = :id'
        );
        $upd->execute(['hash' => $newHash, 'id' => $ownerId]);
        $this->bumpOwnerAuthEpoch($ownerId);
    }

    public function startHttpSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $secure = $this->config->sessionCookieSecure && $isHttps;

        session_name($this->config->sessionName);
        session_set_cookie_params([
            'lifetime' => $this->config->sessionTtlSeconds,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => $this->config->sessionCookieSameSite,
        ]);

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_start();
    }

    public function loginSession(int $ownerId, string $username, string $role = self::ROLE_OWNER): string
    {
        $this->startHttpSession();
        session_regenerate_id(true);
        $_SESSION['owner_id'] = $ownerId;
        $_SESSION['owner_username'] = $username;
        $_SESSION['owner_role'] = $role === self::ROLE_USER ? self::ROLE_USER : self::ROLE_OWNER;
        $_SESSION['logged_in_at'] = time();
        $_SESSION['auth_epoch'] = $this->getOwnerAuthEpoch($ownerId);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        return $_SESSION['csrf_token'];
    }

    public function logoutSession(): void
    {
        $this->startHttpSession();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires' => time() - 3600,
                    'path' => $params['path'] ?: '/',
                    'domain' => $params['domain'] ?: '',
                    'secure' => (bool) $params['secure'],
                    'httponly' => true,
                    'samesite' => $params['samesite'] ?: 'Lax',
                ]
            );
        }
        session_destroy();
    }

    /**
     * @return array{ownerId: int, username: string, role: string, quotaBytes: int|null, maxActiveAddresses: int|null, csrfToken: string}|null
     */
    public function getAuthenticatedSession(): ?array
    {
        $this->startHttpSession();
        if (!isset($_SESSION['owner_id'], $_SESSION['owner_username'], $_SESSION['csrf_token'], $_SESSION['logged_in_at'])) {
            return null;
        }

        if ((time() - (int) $_SESSION['logged_in_at']) > $this->config->sessionTtlSeconds) {
            $this->logoutSession();
            return null;
        }

        $ownerId = (int) $_SESSION['owner_id'];
        $hasV130 = $this->hasV130OwnerColumns();
        // Confirm account exists, is active, and session wasn't invalidated by password reset, suspension, or epoch bump
        $sql = $hasV130
            ? 'SELECT username, role, status, quota_bytes, max_active_addresses, UNIX_TIMESTAMP(password_changed_at) AS pw_changed FROM owners WHERE id = :id LIMIT 1'
            : 'SELECT username, UNIX_TIMESTAMP(password_changed_at) AS pw_changed FROM owners WHERE id = :id LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['id' => $ownerId]);
        $row = $stmt->fetch();
        if (
            !is_array($row)
            || (string) ($row['status'] ?? self::STATUS_ACTIVE) !== self::STATUS_ACTIVE
            || (int) $row['pw_changed'] > (int) $_SESSION['logged_in_at']
        ) {
            $this->logoutSession();
            return null;
        }

        $currentEpoch = $this->getOwnerAuthEpoch($ownerId);
        $sessionEpoch = isset($_SESSION['auth_epoch']) ? (int) $_SESSION['auth_epoch'] : 1;
        if ($sessionEpoch < $currentEpoch) {
            $this->logoutSession();
            return null;
        }

        $role = (string) ($row['role'] ?? self::ROLE_OWNER);
        $_SESSION['owner_username'] = (string) $row['username'];
        $_SESSION['owner_role'] = $role;

        return [
            'ownerId' => $ownerId,
            'username' => (string) $row['username'],
            'role' => $role,
            'quotaBytes' => isset($row['quota_bytes']) && $row['quota_bytes'] !== null ? (int) $row['quota_bytes'] : null,
            'maxActiveAddresses' => isset($row['max_active_addresses']) && $row['max_active_addresses'] !== null ? (int) $row['max_active_addresses'] : null,
            'csrfToken' => (string) $_SESSION['csrf_token'],
        ];
    }

    /**
     * Increments auth_epoch in DB without altering the caller's PHP session (safe for revoking another user's sessions).
     */
    public function bumpOwnerAuthEpoch(int $ownerId): int
    {
        $key = 'owner_auth_epoch_' . $ownerId;
        $nextEpoch = $this->getOwnerAuthEpoch($ownerId) + 1;
        $payload = json_encode(['epoch' => $nextEpoch], JSON_THROW_ON_ERROR);
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO collector_snapshots (snapshot_key, payload_json, collected_at)
                 VALUES (:k, :json, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), collected_at = UTC_TIMESTAMP()'
            );
            $stmt->execute(['k' => $key, 'json' => $payload]);
        } catch (\Throwable) {
            // Tolerate pre-004 unit/rollback states where collector_snapshots does not yet exist
        }

        return $nextEpoch;
    }

    private function hasV130OwnerColumns(): bool
    {
        try {
            $stmt = $this->pdo->query("SHOW COLUMNS FROM owners LIKE 'role'");
            return $stmt !== false && $stmt->fetch() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Revokes all other active sessions for $ownerId while keeping the caller's own session active when $ownerId === caller.
     */
    public function revokeOtherSessions(int $ownerId): int
    {
        $nextEpoch = $this->bumpOwnerAuthEpoch($ownerId);

        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['owner_id']) && (int) $_SESSION['owner_id'] === $ownerId) {
            session_regenerate_id(true);
            $_SESSION['auth_epoch'] = $nextEpoch;
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $nextEpoch;
    }

    public function ensureStorageCounterRow(int $ownerId): void
    {
        if ($ownerId <= 0) {
            return;
        }
        try {
            $stmt = $this->pdo->prepare(
                'INSERT IGNORE INTO owner_storage_usage_counters (owner_id, committed_bytes, reconciled_at)
                 VALUES (:id, 0, UTC_TIMESTAMP())'
            );
            $stmt->execute(['id' => $ownerId]);
        } catch (\Throwable) {
            // Tolerate pre-006 unit scenarios
        }
    }

    public function getOwnerAuthEpoch(int $ownerId): int
    {
        try {
            $stmt = $this->pdo->prepare('SELECT payload_json FROM collector_snapshots WHERE snapshot_key = :k LIMIT 1');
            $stmt->execute(['k' => 'owner_auth_epoch_' . $ownerId]);
            $raw = $stmt->fetchColumn();
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && isset($decoded['epoch'])) {
                    return max(1, (int) $decoded['epoch']);
                }
            }
        } catch (\Throwable) {
            // Fall back cleanly during pre-migration
        }
        return 1;
    }

    public function verifyCsrfToken(?string $headerToken): bool
    {
        $session = $this->getAuthenticatedSession();
        if ($session === null || $headerToken === null || $headerToken === '') {
            return false;
        }

        return hash_equals($session['csrfToken'], $headerToken);
    }

    /**
     * @return array{locale: string, theme: string, readerWidth: string, uiScale: string, fontSize: string, density: string, defaultTtl: string, soundEnabled: bool, desktopNotifications: bool}
     */
    public function getSettings(int $ownerId): array
    {
        $stmt = $this->pdo->prepare('SELECT setting_key, setting_value FROM app_settings WHERE owner_id = :owner_id');
        $stmt->execute(['owner_id' => $ownerId]);
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[(string) $row['setting_key']] = (string) $row['setting_value'];
        }

        $locale = in_array($map['locale'] ?? '', ['en', 'ru'], true) ? $map['locale'] : self::DEFAULT_LOCALE;
        $theme = in_array($map['theme'] ?? '', ['dark', 'light', 'system'], true) ? $map['theme'] : self::DEFAULT_THEME;
        $readerWidth = in_array($map['reader_width'] ?? '', ['compact', 'full'], true) ? $map['reader_width'] : 'compact';
        $uiScale = isset($map['ui_scale'])
            ? self::normalizeUiScale($map['ui_scale'])
            : self::normalizeUiScale($map['font_size'] ?? 'default');
        $fontSize = in_array($map['font_size'] ?? '', ['small', 'default', 'large'], true)
            ? $map['font_size']
            : match ($uiScale) {
                '90' => 'small',
                '125', '150' => 'large',
                default => 'default',
            };
        $density = in_array($map['density'] ?? '', ['compact', 'comfortable'], true) ? $map['density'] : 'comfortable';
        $defaultTtl = $map['default_ttl'] ?? $this->config->defaultTtlPreset->value;
        try {
            $defaultTtl = TtlPreset::fromInput($defaultTtl)->value;
        } catch (\Throwable) {
            $defaultTtl = $this->config->defaultTtlPreset->value;
        }
        $sidebarOpen = ($map['sidebar_open'] ?? '1') !== '0';
        $sidebarWidth = self::clampInt($map['sidebar_width'] ?? 272, 180, 420, 272);
        $readerShare = self::clampFloat($map['reader_share'] ?? 58, 30.0, 70.0, 58.0);
        $defaultDomain = isset($map['default_domain']) && $map['default_domain'] !== '' ? strtolower(trim($map['default_domain'])) : null;

        return [
            'locale' => $locale,
            'theme' => $theme,
            'readerWidth' => $readerWidth,
            'uiScale' => $uiScale,
            'fontSize' => $fontSize,
            'density' => $density,
            'defaultTtl' => $defaultTtl,
            'defaultDomain' => $defaultDomain,
            'soundEnabled' => ($map['sound_enabled'] ?? '0') === '1',
            'desktopNotifications' => ($map['desktop_notifications'] ?? '0') === '1',
            'sidebarOpen' => $sidebarOpen,
            'sidebarWidth' => $sidebarWidth,
            'readerShare' => $readerShare,
        ];
    }

    private static function clampInt(mixed $raw, int $min, int $max, int $fallback): int
    {
        if (!is_numeric($raw)) {
            return $fallback;
        }
        return max($min, min($max, (int) round((float) $raw)));
    }

    private static function clampFloat(mixed $raw, float $min, float $max, float $fallback): float
    {
        if (!is_numeric($raw)) {
            return $fallback;
        }
        return round(max($min, min($max, (float) $raw)), 2);
    }

    public static function normalizeUiScale(mixed $raw): string
    {
        $val = is_scalar($raw) ? strtolower(trim((string) $raw)) : '';
        return match ($val) {
            '90', 'small' => '90',
            '110' => '110',
            '125', 'large' => '125',
            '150' => '150',
            default => '100',
        };
    }

    /**
     * @param array<string, mixed> $input
     * @return array{locale: string, theme: string, readerWidth: string, uiScale: string, fontSize: string, density: string, defaultTtl: string, soundEnabled: bool, desktopNotifications: bool}
     */
    public function updateSettings(int $ownerId, array $input): array
    {
        $current = $this->getSettings($ownerId);

        if (isset($input['locale']) && in_array($input['locale'], ['en', 'ru'], true)) {
            $current['locale'] = (string) $input['locale'];
        }
        if (isset($input['theme']) && in_array($input['theme'], ['dark', 'light', 'system'], true)) {
            $current['theme'] = (string) $input['theme'];
        }
        if (isset($input['readerWidth']) && in_array($input['readerWidth'], ['compact', 'full'], true)) {
            $current['readerWidth'] = (string) $input['readerWidth'];
        }
        if (isset($input['uiScale']) && is_scalar($input['uiScale'])) {
            $rawScale = strtolower(trim((string) $input['uiScale']));
            if (in_array($rawScale, ['90', '100', '110', '125', '150', 'small', 'default', 'large'], true)) {
                $current['uiScale'] = self::normalizeUiScale($rawScale);
                $current['fontSize'] = match ($current['uiScale']) {
                    '90' => 'small',
                    '125', '150' => 'large',
                    default => 'default',
                };
            }
        }
        if (isset($input['fontSize']) && is_scalar($input['fontSize'])) {
            $rawFont = strtolower(trim((string) $input['fontSize']));
            if (in_array($rawFont, ['small', 'default', 'large'], true)) {
                $current['fontSize'] = $rawFont;
                if (!isset($input['uiScale'])) {
                    $current['uiScale'] = self::normalizeUiScale($rawFont);
                }
            } elseif (in_array($rawFont, ['90', '100', '110', '125', '150'], true)) {
                $current['uiScale'] = $rawFont;
                $current['fontSize'] = match ($rawFont) {
                    '90' => 'small',
                    '125', '150' => 'large',
                    default => 'default',
                };
            }
        }
        if (isset($input['density']) && in_array($input['density'], ['compact', 'comfortable'], true)) {
            $current['density'] = (string) $input['density'];
        }
        if (isset($input['defaultTtl']) && is_string($input['defaultTtl'])) {
            $current['defaultTtl'] = TtlPreset::fromInput($input['defaultTtl'])->value;
        }
        if (array_key_exists('soundEnabled', $input)) {
            $current['soundEnabled'] = (bool) $input['soundEnabled'];
        }
        if (array_key_exists('desktopNotifications', $input)) {
            $current['desktopNotifications'] = (bool) $input['desktopNotifications'];
        }
        if (array_key_exists('sidebarOpen', $input)) {
            $current['sidebarOpen'] = (bool) $input['sidebarOpen'];
        }
        if (array_key_exists('sidebarWidth', $input) && is_numeric($input['sidebarWidth'])) {
            $current['sidebarWidth'] = self::clampInt($input['sidebarWidth'], 180, 420, (int) $current['sidebarWidth']);
        }
        if (array_key_exists('readerShare', $input) && is_numeric($input['readerShare'])) {
            $current['readerShare'] = self::clampFloat($input['readerShare'], 30.0, 70.0, (float) $current['readerShare']);
        }
        if (array_key_exists('defaultDomain', $input)) {
            $rawDom = $input['defaultDomain'];
            if ($rawDom === null || $rawDom === '') {
                $current['defaultDomain'] = null;
            } elseif (is_string($rawDom)) {
                $current['defaultDomain'] = \LunvexMail\Address\AddressValidator::normalizeDomain($rawDom);
            }
        }

        $pairs = [
            'locale' => $current['locale'],
            'theme' => $current['theme'],
            'reader_width' => $current['readerWidth'],
            'ui_scale' => $current['uiScale'],
            'font_size' => $current['fontSize'],
            'density' => $current['density'],
            'default_ttl' => $current['defaultTtl'],
            'default_domain' => (string) ($current['defaultDomain'] ?? ''),
            'sound_enabled' => $current['soundEnabled'] ? '1' : '0',
            'desktop_notifications' => $current['desktopNotifications'] ? '1' : '0',
            'sidebar_open' => $current['sidebarOpen'] ? '1' : '0',
            'sidebar_width' => (string) $current['sidebarWidth'],
            'reader_share' => (string) $current['readerShare'],
        ];

        $stmt = $this->pdo->prepare(
            'INSERT INTO app_settings (owner_id, setting_key, setting_value, updated_at)
             VALUES (:owner_id, :k, :v, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = UTC_TIMESTAMP()'
        );
        foreach ($pairs as $k => $v) {
            $stmt->execute(['owner_id' => $ownerId, 'k' => $k, 'v' => $v]);
        }

        return $current;
    }

    private function getLockoutRemainingSeconds(string $scopeKey): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), locked_until)) AS remaining
             FROM auth_rate_limits
             WHERE scope_key = :scope AND locked_until IS NOT NULL AND locked_until > UTC_TIMESTAMP()
             LIMIT 1'
        );
        $stmt->execute(['scope' => $scopeKey]);
        $val = $stmt->fetchColumn();

        return $val !== false ? (int) $val : 0;
    }

    private function recordFailedAttempt(string $scopeKey): void
    {
        $stmt = $this->pdo->prepare('SELECT attempts, TIMESTAMPDIFF(SECOND, first_attempt_at, UTC_TIMESTAMP()) AS age FROM auth_rate_limits WHERE scope_key = :scope LIMIT 1');
        $stmt->execute(['scope' => $scopeKey]);
        $row = $stmt->fetch();

        $windowSeconds = $this->config->loginLockoutSeconds;
        if (!is_array($row) || (int) $row['age'] > $windowSeconds) {
            $attempts = 1;
            $lockedExpr = $attempts >= $this->config->loginMaxAttempts
                ? sprintf('DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND)', $windowSeconds)
                : 'NULL';

            $upsert = $this->pdo->prepare(
                "INSERT INTO auth_rate_limits (scope_key, attempts, first_attempt_at, locked_until)
                 VALUES (:scope, 1, UTC_TIMESTAMP(), {$lockedExpr})
                 ON DUPLICATE KEY UPDATE attempts = 1, first_attempt_at = UTC_TIMESTAMP(), locked_until = {$lockedExpr}"
            );
            $upsert->execute(['scope' => $scopeKey]);
            return;
        }

        $attempts = ((int) $row['attempts']) + 1;
        $lockedExpr = $attempts >= $this->config->loginMaxAttempts
            ? sprintf('DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND)', $windowSeconds)
            : 'NULL';

        $upd = $this->pdo->prepare(
            "UPDATE auth_rate_limits SET attempts = :attempts, locked_until = {$lockedExpr} WHERE scope_key = :scope"
        );
        $upd->execute(['attempts' => $attempts, 'scope' => $scopeKey]);
    }

    private function clearRateLimit(string $scopeKey): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM auth_rate_limits WHERE scope_key = :scope');
        $stmt->execute(['scope' => $scopeKey]);
    }
}
