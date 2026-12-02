#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Admin\SystemCollectorService;
use LunvexMail\Bootstrap;
use LunvexMail\Mail\RspamdAdapter;

/**
 * Restricted non-root telemetry collector recording observable service states,
 * Postfix message_size_limit, and Postfix mail queue summary into collector_snapshots.
 */
$config = Bootstrap::loadConfig();
$pdo = Bootstrap::createAppPdo($config);
$collector = new SystemCollectorService($pdo, $config, Bootstrap::projectRoot(), new RspamdAdapter($config));

$snapshot = $collector->collectAndSave();
echo json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
