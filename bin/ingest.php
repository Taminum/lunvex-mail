#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Bootstrap;
use LunvexMail\Mail\DeliveryService;
use LunvexMail\Mail\HtmlSanitizerService;
use LunvexMail\Mail\MessageClassifier;
use LunvexMail\Mail\MimeParserAdapter;
use LunvexMail\Mail\OtpExtractor;

// Standard sysexits.h codes expected by Postfix pipe(8)
const EX_OK = 0;
const EX_DATAERR = 65;
const EX_NOUSER = 67;
const EX_TEMPFAIL = 75;

$options = getopt('', ['recipient:', 'sender::']);
$recipient = isset($options['recipient']) && is_string($options['recipient']) ? trim($options['recipient']) : '';
$sender = isset($options['sender']) && is_string($options['sender']) ? trim($options['sender']) : '';

if ($recipient === '') {
    fwrite(STDERR, "Missing required --recipient envelope address.\n");
    exit(EX_DATAERR);
}

try {
    $config = Bootstrap::loadConfig();
} catch (Throwable $e) {
    fwrite(STDERR, 'Config initialization failed: ' . $e->getMessage() . PHP_EOL);
    exit(EX_TEMPFAIL);
}

$maxRead = $config->maxMessageBytes + 1;
$rawEml = '';
while (!feof(STDIN) && strlen($rawEml) < $maxRead) {
    $chunk = fread(STDIN, min(65536, $maxRead - strlen($rawEml)));
    if ($chunk === false) {
        fwrite(STDERR, "Failed reading raw message stream from STDIN.\n");
        exit(EX_TEMPFAIL);
    }
    if ($chunk === '') {
        break;
    }
    $rawEml .= $chunk;
}

if ($rawEml === '') {
    fwrite(STDERR, "Empty SMTP payload.\n");
    exit(EX_DATAERR);
}

if (strlen($rawEml) > $config->maxMessageBytes) {
    fwrite(STDERR, sprintf("Message exceeds limit of %d bytes.\n", $config->maxMessageBytes));
    exit(EX_DATAERR);
}

try {
    $pdo = Bootstrap::createIngestPdo($config);
    $storage = Bootstrap::createStorage($config);
    $delivery = new DeliveryService(
        $pdo,
        $config,
        $storage,
        new MimeParserAdapter(
            $config->maxMessageBytes,
            $config->maxAttachmentBytes,
            $config->maxAttachmentsPerMessage,
            $config->maxMimeParts,
            $config->maxMimeDepth,
        ),
        new HtmlSanitizerService(),
        new OtpExtractor(),
        new MessageClassifier(),
    );

    $result = $delivery->deliver($recipient, $sender, $rawEml);
} catch (Throwable $e) {
    // Log technical failure metadata only (never log message body or OTP)
    error_log(sprintf('[lunvex-ingest] TEMPFAIL recipient=%s err=%s', strtolower($recipient), $e->getMessage()));
    fwrite(STDERR, "Temporary delivery failure; deferred for retry.\n");
    exit(EX_TEMPFAIL);
}

switch ($result['status']) {
    case DeliveryService::STATUS_DELIVERED:
    case DeliveryService::STATUS_DUPLICATE:
        error_log(sprintf('[lunvex-ingest] %s recipient=%s message_id=%s', strtoupper($result['status']), strtolower($recipient), (string) $result['messageId']));
        exit(EX_OK);

    case DeliveryService::STATUS_REJECTED_RECIPIENT:
    case DeliveryService::STATUS_REJECTED_INVALID:
        error_log(sprintf('[lunvex-ingest] REJECT recipient=%s reason=%s', strtolower($recipient), $result['reason']));
        fwrite(STDERR, $result['reason'] . PHP_EOL);
        exit(EX_NOUSER);

    case DeliveryService::STATUS_QUOTA_EXCEEDED:
        error_log(sprintf('[lunvex-ingest] QUOTA_EXCEEDED recipient=%s', strtolower($recipient)));
        fwrite(STDERR, "Storage quota exceeded; deferred.\n");
        exit(EX_TEMPFAIL);

    default:
        exit(EX_TEMPFAIL);
}
