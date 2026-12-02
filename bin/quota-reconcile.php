#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Bootstrap;
use LunvexMail\Storage\StorageMetricsService;
use LunvexMail\Storage\StorageQuotaService;

/**
 * Operational storage quota reconciler (non-destructive).
 *
 * Designed for maintenance windows (e.g., when upgrading back to v1.1.x after a temporary
 * rollback to v1.0.0 where mail arrived or was deleted without updating v1.1 counters).
 * Recalculates committed_bytes from actual files on disk and clears stale/hanging
 * storage_reservations without ever deleting messages, addresses, or attachments.
 */
$options = getopt('', ['purge-all-reservations', 'json', 'help']);
if (array_key_exists('help', $options)) {
    fwrite(
        STDOUT,
        "Usage: LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php bin/quota-reconcile.php [--purge-all-reservations] [--json]\n"
    );
    exit(0);
}

$purgeAll = array_key_exists('purge-all-reservations', $options);

$config = Bootstrap::loadConfig();
$storage = Bootstrap::createStorage($config);
$storage->ensureDirectoryStructure();

$pdo = Bootstrap::createAppPdo($config);
$events = new EventLogger($pdo);
$policyService = new PolicyService($pdo, $config, null, $events);
$quotaService = new StorageQuotaService($pdo, $config->storagePath);

$diskUsedBytes = $storage->getUsedBytes();
$reconcile = $quotaService->reconcileQuotaState($diskUsedBytes, $purgeAll);

$policy = $policyService->getEffectivePolicy()['storage'];
$metricsService = new StorageMetricsService($config);
$measured = $metricsService->measure(
    $pdo,
    $storage,
    (int) $policy['quotaBytes'],
    (int) $policy['warningThresholdPercent'],
    (int) $policy['criticalThresholdPercent'],
    (int) $policy['diskReserveBytes'],
    true
);

$logicalStmt = $pdo->query(
    'SELECT
        COALESCE((SELECT SUM(CASE WHEN raw_eml_key IS NOT NULL THEN raw_eml_size ELSE 0 END) FROM messages), 0)
        + COALESCE((SELECT SUM(size_bytes) FROM message_attachments), 0) AS logical_bytes'
);
$logicalDbBytes = (int) ($logicalStmt !== false ? $logicalStmt->fetchColumn() : 0);

$events->log(
    EventLogger::CHANNEL_ADMIN,
    EventLogger::SEVERITY_INFO,
    'QUOTA_RECONCILED',
    sprintf(
        'Reconciled storage quota counter (%d -> %d bytes) and cleared %d reservations without message deletion.',
        $reconcile['previousCommittedBytes'],
        $reconcile['reconciledCommittedBytes'],
        $reconcile['clearedReservations']
    ),
    [
        'purgeAllReservations' => $purgeAll,
        'previousCommittedBytes' => $reconcile['previousCommittedBytes'],
        'reconciledCommittedBytes' => $reconcile['reconciledCommittedBytes'],
        'logicalDbBytes' => $logicalDbBytes,
        'clearedReservations' => $reconcile['clearedReservations'],
        'activeReservationsRemaining' => $reconcile['activeReservationsRemaining'],
    ]
);

$report = [
    'ok' => true,
    'purgeAllReservations' => $purgeAll,
    'previousCommittedBytes' => $reconcile['previousCommittedBytes'],
    'reconciledCommittedBytes' => $reconcile['reconciledCommittedBytes'],
    'logicalDbBytes' => $logicalDbBytes,
    'clearedReservations' => $reconcile['clearedReservations'],
    'activeReservationsRemaining' => $reconcile['activeReservationsRemaining'],
    'deletedMessages' => 0,
    'usedBytes' => $measured['usedBytes'],
    'quotaBytes' => $measured['quotaBytes'],
    'usagePercent' => $measured['usagePercent'],
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
