#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Backup\BackupService;
use LunvexMail\Bootstrap;

$options = getopt('', ['from:', 'wipe']);
$from = isset($options['from']) && is_string($options['from']) ? $options['from'] : '';
$wipe = array_key_exists('wipe', $options);

if ($from === '') {
    fwrite(STDERR, "Usage: php bin/restore.php --from=<backup-dir> [--wipe]\n");
    exit(1);
}

$config = Bootstrap::loadConfig();
$pdo = Bootstrap::createAppPdo($config);
$storage = Bootstrap::createStorage($config);
$backup = new BackupService($pdo, $storage);

$counts = $backup->restoreBackup($from, $wipe);
echo json_encode(['restored' => $counts], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
