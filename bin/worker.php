#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Admin\AuditLogService;
use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\HeartbeatWriter;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Backup\BackupCoordinator;
use LunvexMail\Backup\BackupService;
use LunvexMail\Backup\RcloneTransport;
use LunvexMail\Bootstrap;

/**
 * Dedicated least-privilege background worker (runs as unprivileged lunvex-backup)
 * for scheduled/triggered backups, encrypted rclone remote uploads, and verification.
 *
 * Executed via CLI / systemd timer (never by PHP-FPM).
 */
$options = getopt('', ['tick', 'once', 'test-remote', 'run-now', 'mode::', 'retention-dry-run', 'allow-legacy-prune', 'help']);

if (array_key_exists('help', $options)) {
    fwrite(STDOUT, "Usage: php bin/worker.php [--tick | --once | --test-remote | --run-now --mode=essential|full | --retention-dry-run [--allow-legacy-prune]]\n");
    exit(0);
}

$config = Bootstrap::loadConfig();
$pdo = Bootstrap::createAppPdo($config);
$storage = Bootstrap::createStorage($config);
$audit = new AuditLogService($pdo);
$events = new EventLogger($pdo);
$policyService = new PolicyService($pdo, $config, $audit, $events);
$backupService = new BackupService($pdo, $storage);
$rclone = new RcloneTransport($config);
$coordinator = new BackupCoordinator($pdo, $config, $storage, $policyService, $backupService, $rclone, $events, $audit);

if (array_key_exists('retention-dry-run', $options)) {
    $allowLegacy = array_key_exists('allow-legacy-prune', $options);
    $plan = $coordinator->dryRunRetention($policyService->getEffectivePolicy()['backups'], $allowLegacy);
    echo json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit(0);
}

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
    $output['schedule'] = $coordinator->scheduleTick();
}

$output['processed'] = $coordinator->processPendingJobs(10);
HeartbeatWriter::write($config->workerHeartbeatPath, ['component' => 'backup-worker']);
echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
