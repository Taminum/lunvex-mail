#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Backup\BackupService;
use LunvexMail\Bootstrap;

$options = getopt('', ['output::', 'mode::', 'verify', 'help']);
if (array_key_exists('help', $options)) {
    echo "Usage: php bin/backup.php [--output=<dir>] [--mode=essential|full] [--verify]\n";
    exit(0);
}

$output = isset($options['output']) && is_string($options['output']) ? $options['output'] : '';
$mode = isset($options['mode']) && is_string($options['mode']) ? $options['mode'] : BackupService::MODE_ESSENTIAL;
$verify = array_key_exists('verify', $options);

$config = Bootstrap::loadConfig();
if ($output === '') {
    $output = $config->backupsPath . '/backup-' . gmdate('Ymd-His') . '-' . $mode;
}

$pdo = Bootstrap::createAppPdo($config);
$storage = Bootstrap::createStorage($config);
$backup = new BackupService($pdo, $storage);

$result = $backup->createBackup($output, $mode);
if ($verify) {
    $inspected = $backup->inspectArchive($result['bundleDir'], true);
    if (!($inspected['completenessVerified'] ?? false)) {
        fwrite(STDERR, 'Backup completeness verification failed: ' . implode('; ', $inspected['warnings'] ?? []) . PHP_EOL);
        exit(2);
    }
    $result['verified'] = $inspected;
}
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
