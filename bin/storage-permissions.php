#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Bootstrap;
use LunvexMail\Storage\FileStorage;

/**
 * Idempotent POSIX permissions audit and repair utility scoped strictly to STORAGE_PATH.
 * Refuses to follow symlinks and preserves private staging (0700) while ensuring eml/attachments (2750/0640)
 * remain readable by the backup group member (e.g., lunvex-backup in SupplementaryGroups=lunvex).
 */
$options = getopt('', ['dry-run', 'check', 'apply', 'group::', 'json', 'help']);
if (array_key_exists('help', $options)) {
    fwrite(
        STDOUT,
        "Usage: LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php bin/storage-permissions.php [--dry-run|--check|--apply] [--group=lunvex] [--json]\n"
    );
    exit(0);
}

$apply = array_key_exists('apply', $options);
if ($apply && (array_key_exists('dry-run', $options) || array_key_exists('check', $options))) {
    fwrite(STDERR, "Pass either --dry-run/--check OR --apply, not both.\n");
    exit(1);
}

$group = isset($options['group']) && is_string($options['group']) && trim($options['group']) !== ''
    ? trim($options['group'])
    : null;
$jsonOnly = array_key_exists('json', $options);

try {
    $config = Bootstrap::loadConfig();
    $storage = new FileStorage($config->storagePath, $config->maxStorageBytes, $group);
    $report = $storage->auditAndRepairPermissions($apply, $group);
} catch (Throwable $e) {
    $err = ['ok' => false, 'error' => $e->getMessage()];
    if ($jsonOnly) {
        echo json_encode($err, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    } else {
        fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    }
    exit(1);
}

if ($jsonOnly) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} else {
    $modeLabel = $apply ? 'APPLY' : 'DRY-RUN';
    echo sprintf(
        "[%s] storagePath=%s group=%s checkedDirs=%d checkedFiles=%d driftDirs=%d driftFiles=%d repairedDirs=%d repairedFiles=%d symlinks=%d ok=%s\n",
        $modeLabel,
        $report['storagePath'],
        $report['expectedGroup'] ?? 'default',
        $report['checkedDirs'],
        $report['checkedFiles'],
        $report['driftDirCount'],
        $report['driftFileCount'],
        $report['repairedDirs'],
        $report['repairedFiles'],
        count($report['symlinks']),
        $report['ok'] ? 'true' : 'false'
    );
    foreach ($report['errors'] as $errLine) {
        fwrite(STDERR, '  ERROR: ' . $errLine . PHP_EOL);
    }
}

exit($report['ok'] ? 0 : 2);
