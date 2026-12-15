#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\HeartbeatWriter;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Bootstrap;
use LunvexMail\Mail\RetentionService;

$config = Bootstrap::loadConfig();
$storage = Bootstrap::createStorage($config);
$storage->ensureDirectoryStructure();

$lockPath = $config->storagePath . '/cleanup.lock';
$lockHandle = fopen($lockPath, 'c+');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another cleanup run is currently active; exiting.\n");
    exit(0);
}

try {
    $pdo = Bootstrap::createAppPdo($config);
    $events = new EventLogger($pdo);
    $policyService = new PolicyService($pdo, $config, null, $events);
    $retention = new RetentionService($pdo, $storage, $policyService, $events);
    $report = $retention->runCleanup();
    HeartbeatWriter::write($config->schedulerHeartbeatPath, ['component' => 'cleanup']);
    echo json_encode($report, JSON_UNESCAPED_SLASHES) . PHP_EOL;
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
