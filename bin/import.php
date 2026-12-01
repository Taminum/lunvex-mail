#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Bootstrap;
use LunvexMail\Mail\HtmlSanitizerService;
use LunvexMail\Mail\MessageClassifier;
use LunvexMail\Mail\OtpExtractor;
use LunvexMail\Migration\ImportService;

$dryRun = in_array('--dry-run', $argv, true);
$positional = array_values(array_filter(array_slice($argv, 1), static fn (string $arg): bool => !str_starts_with($arg, '--')));

if ($positional === []) {
    fwrite(STDERR, "Usage: php bin/import.php <bundle-dir> [--dry-run]\n");
    exit(1);
}

$config = Bootstrap::loadConfig();
$pdo = Bootstrap::createAppPdo($config);
$storage = Bootstrap::createStorage($config);

$importer = new ImportService(
    $pdo,
    $storage,
    new HtmlSanitizerService(),
    new OtpExtractor(),
    new MessageClassifier(),
);

$report = $importer->import($positional[0], $dryRun);
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;

exit($report['errors'] === [] ? 0 : 1);
