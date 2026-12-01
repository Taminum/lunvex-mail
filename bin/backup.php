#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Backup\BackupService;
use LunvexMail\Bootstrap;

$options = getopt('', ['output:', 'mode::']);
$output = isset($options['output']) && is_string($options['output']) ? $options['output'] : '';
$mode = isset($options['mode']) && is_string($options['mode']) ? $options['mode'] : BackupService::MODE_ESSENTIAL;

$config = Bootstrap::loadConfig();
if ($output === '') {
    $output = $config->backupsPath . '/backup-' . gmdate('Ymd-His') . '-' . $mode;
}

$pdo = Bootstrap::createAppPdo($config);
$storage = Bootstrap::createStorage($config);
$backup = new BackupService($pdo, $storage);

$result = $backup->createBackup($output, $mode);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
