#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Bootstrap;

/**
 * Read-only compatibility, configuration, filesystem, and database preflight check.
 * Does not mutate database records, files, or secrets.
 */
$checkDb = in_array('--verify-db', $argv, true);
$checkIngest = in_array('--verify-ingest', $argv, true);
$checkWorker = in_array('--verify-worker', $argv, true);
$jsonOnly = in_array('--json', $argv, true);

if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
    fwrite(STDOUT, "Usage: LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php bin/preflight.php [--verify-db] [--verify-ingest] [--verify-worker] [--json]\n");
    exit(0);
}

$checks = [];
$errors = [];

$phpOk = version_compare(PHP_VERSION, '8.3.0', '>=');
$checks['phpVersion'] = ['ok' => $phpOk, 'value' => PHP_VERSION];
if (!$phpOk) {
    $errors[] = sprintf('PHP 8.3.0+ is required; detected %s.', PHP_VERSION);
}

$requiredExts = ['pdo', 'pdo_mysql', 'mbstring', 'fileinfo', 'json', 'xml', 'dom', 'openssl'];
$missingExts = array_values(array_filter($requiredExts, static fn (string $ext): bool => !extension_loaded($ext)));
$recommendedExts = ['intl', 'iconv'];
$missingRecommended = array_values(array_filter($recommendedExts, static fn (string $ext): bool => !extension_loaded($ext)));
$checks['extensions'] = [
    'ok' => $missingExts === [],
    'missing' => $missingExts,
    'recommendedMissing' => $missingRecommended,
];
if ($missingExts !== []) {
    $errors[] = 'Missing required PHP extensions: ' . implode(', ', $missingExts);
}

$config = null;
try {
    $config = Bootstrap::loadConfig();
    $checks['config'] = [
        'ok' => true,
        'env' => $config->env,
        'appUrl' => $config->appUrl,
        'primaryDomain' => $config->primaryDomain,
        'mailHost' => $config->mailHost,
        'storagePath' => $config->storagePath,
        'backupsPath' => $config->backupsPath,
        'logPath' => $config->logPath,
        'maxMessageBytes' => $config->maxMessageBytes,
        'storeRawEml' => $config->storeRawEml,
        'sessionCookieSecure' => $config->sessionCookieSecure,
    ];
} catch (Throwable $e) {
    $checks['config'] = ['ok' => false, 'error' => $e->getMessage()];
    $errors[] = 'Config validation failed: ' . $e->getMessage();
}

if ($config !== null) {
    $pathStatus = [];
    foreach (['storage' => $config->storagePath, 'backups' => $config->backupsPath, 'logs' => $config->logPath] as $label => $dir) {
        $exists = is_dir($dir);
        $readable = $exists && is_readable($dir);
        $writable = $exists && is_writable($dir);
        $perms = $exists ? substr(sprintf('%o', @fileperms($dir)), -4) : null;
        $pathStatus[$label] = [
            'path' => $dir,
            'exists' => $exists,
            'readable' => $readable,
            'writable' => $writable,
            'mode' => $perms,
        ];

        if ($label === 'backups') {
            if ($checkWorker) {
                if (!$exists || !$writable) {
                    $errors[] = sprintf('Backups directory "%s" must exist and be writable by the backup worker user.', $dir);
                }
            } elseif (!$exists || !$readable) {
                $errors[] = sprintf('Backups directory "%s" must exist and be readable by the application user.', $dir);
            }
            continue;
        }

        if ($checkWorker) {
            if ($label === 'storage' && (!$exists || !$readable)) {
                $errors[] = sprintf('Directory "%s" (%s) must exist and be readable by the backup worker.', $dir, $label);
            }
            continue;
        }

        if (!$exists || !$writable) {
            $errors[] = sprintf('Directory "%s" (%s) must exist and be writable by the current user.', $dir, $label);
        }
    }
    $checks['directories'] = $pathStatus;

    if ($checkWorker) {
        $rcloneCfg = $config->rcloneConfigPath;
        if ($rcloneCfg !== null) {
            $cfgDir = dirname($rcloneCfg);
            $dirPerms = is_dir($cfgDir) ? (@fileperms($cfgDir) & 0777) : null;
            $filePerms = is_file($rcloneCfg) ? (@fileperms($rcloneCfg) & 0777) : null;
            $workerReadable = is_file($rcloneCfg) && is_readable($rcloneCfg);
            $atomicRefreshOk = is_dir($cfgDir) && is_writable($cfgDir) && (!is_file($rcloneCfg) || is_writable($rcloneCfg));
            $posixIsolated = ($dirPerms === null || ($dirPerms & 0077) === 0)
                && ($filePerms === null || ($filePerms & 0077) === 0);

            $checks['rcloneWorker'] = [
                'configPath' => $rcloneCfg,
                'readable' => $workerReadable,
                'atomicRefreshWritable' => $atomicRefreshOk,
                'dirMode' => $dirPerms !== null ? sprintf('%04o', $dirPerms) : null,
                'fileMode' => $filePerms !== null ? sprintf('%04o', $filePerms) : null,
                'posixIsolated' => $posixIsolated,
            ];
            if (!$workerReadable || !$atomicRefreshOk) {
                $errors[] = sprintf('RCLONE_CONFIG "%s" and its parent directory must allow atomic read/write by the worker user.', $rcloneCfg);
            }
            if (!$posixIsolated) {
                $errors[] = sprintf('RCLONE_CONFIG "%s" or its directory has group/world permissions; expected 0700 dir and 0600 file owned by lunvex-backup.', $rcloneCfg);
            }
        } else {
            $checks['rcloneWorker'] = ['configPath' => null, 'status' => 'not_configured'];
        }
    }
}

if ($config !== null && ($checkDb || $checkIngest)) {
    try {
        $pdo = Bootstrap::createAppPdo($config);
        $dbVersion = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $tzCheck = (string) $pdo->query("SELECT DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%dT%H:%i:%SZ')")->fetchColumn();

        $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
        $tableMap = [];
        foreach ($tables as $row) {
            $tableMap[(string) $row[0]] = (string) $row[1];
        }

        $expectedObjects = [
            'schema_migrations' => 'BASE TABLE',
            'owners' => 'BASE TABLE',
            'auth_rate_limits' => 'BASE TABLE',
            'mail_domains' => 'BASE TABLE',
            'owner_domain_permissions' => 'BASE TABLE',
            'address_collections' => 'BASE TABLE',
            'mail_addresses' => 'BASE TABLE',
            'address_tombstones' => 'BASE TABLE',
            'messages' => 'BASE TABLE',
            'message_attachments' => 'BASE TABLE',
            'app_settings' => 'BASE TABLE',
            'system_policies' => 'BASE TABLE',
            'storage_usage_counters' => 'BASE TABLE',
            'owner_storage_usage_counters' => 'BASE TABLE',
            'storage_reservations' => 'BASE TABLE',
            'admin_audit_logs' => 'BASE TABLE',
            'system_events' => 'BASE TABLE',
            'collector_snapshots' => 'BASE TABLE',
            'backup_runs' => 'BASE TABLE',
            'admin_jobs' => 'BASE TABLE',
            'spam_list_entries' => 'BASE TABLE',
            'spam_rules' => 'BASE TABLE',
            'api_pairing_flows' => 'BASE TABLE',
            'api_devices' => 'BASE TABLE',
            'api_tokens' => 'BASE TABLE',
            'api_idempotency_keys' => 'BASE TABLE',
            'api_rate_limits' => 'BASE TABLE',
            'v_active_postfix_domains' => 'VIEW',
            'v_active_postfix_recipients' => 'VIEW',
            'v_ingest_account_state' => 'VIEW',
        ];
        $missingObjects = [];
        foreach ($expectedObjects as $obj => $kind) {
            if (($tableMap[$obj] ?? null) !== $kind) {
                $missingObjects[] = "{$obj} ({$kind})";
            }
        }

        $counts = [];
        $invariants = [];
        if ($missingObjects === []) {
            $counts = [
                'migrations' => (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn(),
                'owners' => (int) $pdo->query('SELECT COUNT(*) FROM owners')->fetchColumn(),
                'domains' => (int) $pdo->query('SELECT COUNT(*) FROM mail_domains')->fetchColumn(),
                'addressesTotal' => (int) $pdo->query('SELECT COUNT(*) FROM mail_addresses')->fetchColumn(),
                'addressesPermanent' => (int) $pdo->query("SELECT COUNT(*) FROM mail_addresses WHERE ttl_preset = 'never' AND expires_at IS NULL")->fetchColumn(),
                'activePostfixViewRows' => (int) $pdo->query('SELECT COUNT(*) FROM v_active_postfix_recipients')->fetchColumn(),
                'tombstones' => (int) $pdo->query('SELECT COUNT(*) FROM address_tombstones')->fetchColumn(),
                'messagesTotal' => (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn(),
                'messagesPinned' => (int) $pdo->query('SELECT COUNT(*) FROM messages WHERE is_pinned = 1')->fetchColumn(),
                'attachmentsTotal' => (int) $pdo->query('SELECT COUNT(*) FROM message_attachments')->fetchColumn(),
            ];

            $brokenNever = (int) $pdo->query("SELECT COUNT(*) FROM mail_addresses WHERE ttl_preset = 'never' AND expires_at IS NOT NULL")->fetchColumn();
            $invariants['neverWithoutNullExpiresAt'] = $brokenNever;
            if ($brokenNever > 0) {
                $errors[] = sprintf('Invariant violation: %d permanent ("never") address rows have non-NULL expires_at.', $brokenNever);
            }
        } else {
            $errors[] = 'Missing expected schema objects: ' . implode(', ', $missingObjects);
        }

        $checks['database'] = [
            'ok' => $missingObjects === [],
            'version' => $dbVersion,
            'utcSample' => $tzCheck,
            'missingObjects' => $missingObjects,
            'counts' => $counts,
            'invariants' => $invariants,
        ];
    } catch (Throwable $e) {
        $checks['database'] = ['ok' => false, 'error' => $e->getMessage()];
        $errors[] = 'App DB connection failed: ' . $e->getMessage();
    }
}

if ($config !== null && $checkIngest) {
    try {
        $ingestPdo = Bootstrap::createIngestPdo($config);
        $ingestCount = (int) $ingestPdo->query('SELECT COUNT(*) FROM mail_domains')->fetchColumn();
        $ingestPdo->query('SELECT COUNT(*) FROM owner_domain_permissions')->fetchColumn();
        $ingestPdo->query('SELECT COUNT(*) FROM v_ingest_account_state')->fetchColumn();
        $ingestPdo->query('SELECT COUNT(*) FROM owner_storage_usage_counters')->fetchColumn();
        $ingestPdo->query('SELECT COUNT(*) FROM system_policies')->fetchColumn();
        $ingestPdo->query('SELECT committed_bytes FROM storage_usage_counters WHERE id = 1')->fetchColumn();
        $ingestPdo->query('SELECT COUNT(*) FROM storage_reservations')->fetchColumn();
        $ingestPdo->query('SELECT COUNT(*) FROM spam_list_entries')->fetchColumn();
        $ingestPdo->query('SELECT COUNT(*) FROM spam_rules')->fetchColumn();
        $checks['ingestDb'] = ['ok' => true, 'visibleDomains' => $ingestCount];
    } catch (Throwable $e) {
        $checks['ingestDb'] = ['ok' => false, 'error' => $e->getMessage()];
        $errors[] = 'Ingest DB connection or privileges failed: ' . $e->getMessage();
    }
}

$output = [
    'ok' => $errors === [],
    'checks' => $checks,
    'errors' => $errors,
];

echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($errors === [] ? 0 : 1);
