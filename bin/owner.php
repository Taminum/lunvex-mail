#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Auth\OwnerAuthService;
use LunvexMail\Bootstrap;

$options = getopt('', ['username:', 'password::']);
$username = isset($options['username']) && is_string($options['username']) ? $options['username'] : '';

if ($username === '') {
    fwrite(STDERR, "Usage: php bin/owner.php --username=<owner> [--password=<pass>]\n");
    exit(1);
}

$password = isset($options['password']) && is_string($options['password']) ? $options['password'] : null;
if ($password === null) {
    fwrite(STDOUT, 'Enter new password (min 10 chars): ');
    if (function_exists('posix_isatty') && @posix_isatty(STDIN)) {
        shell_exec('stty -echo');
        $password = rtrim((string) fgets(STDIN), "\r\n");
        shell_exec('stty echo');
        fwrite(STDOUT, PHP_EOL);
    } else {
        $password = rtrim((string) fgets(STDIN), "\r\n");
    }
}

$config = Bootstrap::loadConfig();
$pdo = Bootstrap::createAppPdo($config);
$auth = new OwnerAuthService($pdo, $config);

try {
    $ownerId = $auth->createOrResetOwner($username, $password);
    fwrite(STDOUT, sprintf("Owner '%s' ready (id=%d). Existing web sessions invalidated.\n", strtolower(trim($username)), $ownerId));
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
