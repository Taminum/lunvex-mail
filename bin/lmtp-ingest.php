#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Bootstrap;
use LunvexMail\Mail\DeliveryService;
use LunvexMail\Mail\HtmlSanitizerService;
use LunvexMail\Mail\LmtpSessionHandler;
use LunvexMail\Mail\MessageClassifier;
use LunvexMail\Mail\MimeParserAdapter;
use LunvexMail\Mail\OtpExtractor;
use LunvexMail\Mail\RspamdAdapter;
use LunvexMail\Mail\SpamFilterService;
use LunvexMail\Storage\StorageQuotaService;

$options = getopt('', ['listen::', 'max-children::', 'timeout::', 'help']);
if (array_key_exists('help', $options)) {
    fwrite(STDOUT, "Usage: php bin/lmtp-ingest.php [--listen=tcp://0.0.0.0:2424] [--max-children=16] [--timeout=60]\n");
    exit(0);
}

$listen = isset($options['listen']) && is_string($options['listen']) && trim($options['listen']) !== ''
    ? trim($options['listen'])
    : (string) (getenv('LUNVEX_LMTP_LISTEN') ?: 'tcp://0.0.0.0:2424');
$maxChildren = isset($options['max-children']) && ctype_digit((string) $options['max-children'])
    ? max(1, min(64, (int) $options['max-children']))
    : 16;
$ioTimeout = isset($options['timeout']) && ctype_digit((string) $options['timeout'])
    ? max(5, min(300, (int) $options['timeout']))
    : 60;

$config = Bootstrap::loadConfig(true);
$errno = 0;
$errstr = '';
$server = @stream_socket_server($listen, $errno, $errstr);
if (!is_resource($server)) {
    fwrite(STDERR, sprintf("[lunvex-lmtp] Failed to bind \"%s\": [%d] %s\n", $listen, $errno, $errstr));
    exit(1);
}

$stopRequested = false;
$hasPcntl = function_exists('pcntl_fork') && function_exists('pcntl_signal') && function_exists('pcntl_waitpid');
$activeChildren = [];

if ($hasPcntl) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stopRequested): void {
        $stopRequested = true;
    });
    pcntl_signal(SIGINT, static function () use (&$stopRequested): void {
        $stopRequested = true;
    });
}

$reapChildren = static function () use (&$activeChildren, $hasPcntl): void {
    if (!$hasPcntl) {
        return;
    }
    while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
        unset($activeChildren[$pid]);
    }
};

$runSession = static function ($conn) use ($config, $ioTimeout): void {
    stream_set_timeout($conn, $ioTimeout);
    $handler = new LmtpSessionHandler(
        deliverFn: static function (string $recipient, string $sender, string $rawEml) use ($config): array {
            $pdo = Bootstrap::createIngestPdo($config);
            $storage = Bootstrap::createStorage($config);
            $eventLogger = new EventLogger($pdo);
            $policyService = new PolicyService($pdo, $config, null, $eventLogger);
            $effectivePolicy = $policyService->getEffectivePolicy();
            $mailPolicy = $effectivePolicy['mail'];
            $quotaService = new StorageQuotaService($pdo, $config->storagePath);

            $delivery = new DeliveryService(
                $pdo,
                $config,
                $storage,
                new MimeParserAdapter(
                    (int) $mailPolicy['maxMessageBytes'],
                    (int) $mailPolicy['maxAttachmentBytes'],
                    (int) $mailPolicy['maxAttachmentsPerMessage'],
                    (int) $mailPolicy['maxMimeParts'],
                    (int) $mailPolicy['maxMimeDepth'],
                    (string) $mailPolicy['attachmentMode'],
                    $mailPolicy['allowedExtensions'],
                    $mailPolicy['deniedExtensions'],
                ),
                new HtmlSanitizerService(),
                new OtpExtractor(),
                new MessageClassifier(),
                $policyService,
                $quotaService,
                $eventLogger,
                new SpamFilterService($pdo),
                new RspamdAdapter($config),
            );

            $result = $delivery->deliver($recipient, $sender, $rawEml);
            error_log(sprintf(
                '[lunvex-lmtp] %s recipient=%s message_id=%s',
                strtoupper((string) $result['status']),
                strtolower($recipient),
                $result['messageId'] !== null ? (string) $result['messageId'] : '-'
            ));
            return $result;
        },
        defaultMaxMessageBytes: $config->maxMessageBytes,
        serverHostname: 'lunvex-ingest',
        maxBytesProvider: static function () use ($config): int {
            $pdo = Bootstrap::createIngestPdo($config);
            $policyService = new PolicyService($pdo, $config);
            return (int) $policyService->getEffectivePolicy()['mail']['maxMessageBytes'];
        },
        logger: static function (string $msg): void {
            error_log($msg);
        },
    );

    try {
        $handler->handle($conn, $conn);
    } finally {
        @fclose($conn);
    }
};

error_log(sprintf('[lunvex-lmtp] Listening on %s (pcntl=%s, maxChildren=%d)', $listen, $hasPcntl ? 'on' : 'off', $maxChildren));

while (!$stopRequested) {
    $reapChildren();
    $read = [$server];
    $write = null;
    $except = null;
    $ready = @stream_select($read, $write, $except, 1);
    if ($ready === false || $ready === 0) {
        continue;
    }
    $conn = @stream_socket_accept($server, 0);
    if (!is_resource($conn)) {
        continue;
    }

    if ($hasPcntl) {
        while (count($activeChildren) >= $maxChildren && !$stopRequested) {
            $pid = pcntl_waitpid(-1, $status);
            if ($pid > 0) {
                unset($activeChildren[$pid]);
            } else {
                break;
            }
        }
        $pid = pcntl_fork();
        if ($pid === 0) {
            @fclose($server);
            $runSession($conn);
            exit(0);
        }
        if ($pid > 0) {
            $activeChildren[$pid] = true;
            @fclose($conn);
            continue;
        }
    }

    $runSession($conn);
}

@fclose($server);
if ($hasPcntl) {
    foreach (array_keys($activeChildren) as $pid) {
        pcntl_waitpid($pid, $status);
    }
}
error_log('[lunvex-lmtp] Graceful shutdown complete.');
