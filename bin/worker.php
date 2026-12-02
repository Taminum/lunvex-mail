#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Admin\AuditLogService;
use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Admin\SystemCollectorService;
use LunvexMail\Backup\BackupCoordinator;
use LunvexMail\Backup\BackupService;
use LunvexMail\Backup\RcloneTransport;
use LunvexMail\Bootstrap;
use LunvexMail\Mail\RspamdAdapter;

/**
 * Dedicated least-privilege background worker for scheduled/triggered backups,
 * encrypted rclone remote uploads, integrity verification, and verified restores.
 *
 * Executed via CLI / systemd timer (never by PHP-FPM).
 */
$options = getopt('', ['tick', 'once', 'test-remote', 'run-now', 'mode::']);

$config = Bootstrap::loadConfig();
$pdo = Bootstrap::createAppPdo($config);
$storage = Bootstrap::createStorage($config);
$audit = new AuditLogService($pdo);
$events = new EventLogger($pdo);
$policyService = new PolicyService($pdo, $config, $audit, $events);
$backupService = new BackupService($pdo, $storage);
$rclone = new RcloneTransport($config);
$coordinator = new BackupCoordinator($pdo, $config, $storage, $policyService, $backupService, $rclone, $events, $audit);

$output = [];

if (array_key_exists('test-remote', $options)) {
    $coordinator->enqueueJob(BackupCoordinator::JOB_TEST_DESTINATION, [], null, 1);
    $output['processed'] = $coordinator->processPendingJobs(1);
    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
}

if (array_key_exists('run-now', $options)) {
    $mode = isset($options['mode']) && is_string($options['mode']) ? $options['mode'] : BackupService::MODE_ESSENTIAL;
    $output['enqueued'] = $coordinator->enqueueBackup(null, $mode, 'manual', 'manual');
    $output['processed'] = $coordinator->processPendingJobs(5);
    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
}

if (array_key_exists('tick', $options) || !array_key_exists('once', $options)) {
    try {
        $collector = new SystemCollectorService($pdo, $config, Bootstrap::projectRoot(), new RspamdAdapter($config));
        $output['telemetry'] = $collector->collectAndSave();
    } catch (Throwable $e) {
        $output['telemetryError'] = $e->getMessage();
    }
    $output['schedule'] = $coordinator->scheduleTick();
}

$output['processed'] = $coordinator->processPendingJobs(10);
echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
