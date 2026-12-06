#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Backup\BackupService;
use LunvexMail\Bootstrap;

$options = getopt('', [
    'from:',
    'wipe',
    'dry-run',
    'allow-incomplete',
    'overwrite-policies-from-incomplete',
    'help',
]);

if (array_key_exists('help', $options)) {
    echo "Usage: php bin/restore.php --from=<backup-dir-or-tar-gz> [--wipe] [--dry-run] [--allow-incomplete] [--overwrite-policies-from-incomplete]\n";
    exit(0);
}

$from = isset($options['from']) && is_string($options['from']) ? $options['from'] : '';
$wipe = array_key_exists('wipe', $options);
$dryRun = array_key_exists('dry-run', $options);
$allowIncomplete = array_key_exists('allow-incomplete', $options);
$overwritePolicies = array_key_exists('overwrite-policies-from-incomplete', $options);

if ($from === '') {
    fwrite(STDERR, "Usage: php bin/restore.php --from=<backup-dir-or-tar-gz> [--wipe] [--dry-run] [--allow-incomplete] [--overwrite-policies-from-incomplete]\n");
    exit(1);
}

$config = Bootstrap::loadConfig();
$pdo = Bootstrap::createAppPdo($config);
$storage = Bootstrap::createStorage($config);
$backup = new BackupService($pdo, $storage);

if ($dryRun) {
    $inspected = $backup->inspectArchive($from, true);
    $inspected['restoreDrillTested'] = false;
    echo json_encode(['dryRun' => $inspected], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(($inspected['completenessVerified'] ?? false) || $allowIncomplete ? 0 : 2);
}

$counts = $backup->restoreBackup($from, $wipe, [
    'allowIncomplete' => $allowIncomplete,
    'preserveExistingPolicies' => !$overwritePolicies,
]);
echo json_encode(['restored' => $counts], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
