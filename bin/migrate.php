#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Bootstrap;
use LunvexMail\Database\Migrator;

$config = Bootstrap::loadConfig();
$pdo = Bootstrap::createAppPdo($config);
$migrator = new Migrator($pdo, Bootstrap::projectRoot() . '/migrations');

$applied = $migrator->migrate();
$domainId = $migrator->ensurePrimaryDomain($config->primaryDomain);

echo json_encode([
    'appliedMigrations' => $applied,
    'primaryDomain' => $config->primaryDomain,
    'primaryDomainId' => $domainId,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
