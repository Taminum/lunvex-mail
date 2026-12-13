#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Bootstrap;
use LunvexMail\Mail\DeliveryService;
use LunvexMail\Mail\HtmlSanitizerService;
use LunvexMail\Mail\MessageClassifier;
use LunvexMail\Mail\MimeParserAdapter;
use LunvexMail\Mail\OtpExtractor;
use LunvexMail\Mail\RspamdAdapter;
use LunvexMail\Mail\SpamFilterService;
use LunvexMail\Storage\StorageQuotaService;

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
    $config = Bootstrap::loadConfig(true);
    $pdo = Bootstrap::createIngestPdo($config);
    $storage = Bootstrap::createStorage($config);
    $eventLogger = new EventLogger($pdo);
    $policyService = new PolicyService($pdo, $config, null, $eventLogger);
    $effectivePolicy = $policyService->getEffectivePolicy();
    $mailPolicy = $effectivePolicy['mail'];
    $quotaService = new StorageQuotaService($pdo, $config->storagePath);
} catch (Throwable $e) {
    fwrite(STDERR, 'Ingest initialization failed: ' . $e->getMessage() . PHP_EOL);
    exit(EX_TEMPFAIL);
}

$effectiveMaxMessageBytes = (int) $mailPolicy['maxMessageBytes'];
$maxRead = $effectiveMaxMessageBytes + 1;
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

if (strlen($rawEml) > $effectiveMaxMessageBytes) {
    $msg = sprintf('Message exceeds effective policy limit of %d bytes.', $effectiveMaxMessageBytes);
    $eventLogger->log(EventLogger::CHANNEL_INGEST, EventLogger::SEVERITY_WARNING, 'INGEST_SIZE_REJECTED', $msg, ['recipient' => strtolower($recipient), 'limitBytes' => $effectiveMaxMessageBytes]);
    fwrite(STDERR, $msg . PHP_EOL);
    exit(EX_DATAERR);
}

try {
    $delivery = new DeliveryService(
        $pdo,
        $config,
        $storage,
        new MimeParserAdapter(
            $effectiveMaxMessageBytes,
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
} catch (Throwable $e) {
    // Log technical failure metadata only (never log message body or OTP)
    $eventLogger->log(EventLogger::CHANNEL_INGEST, EventLogger::SEVERITY_ERROR, 'INGEST_TEMPFAIL', $e->getMessage(), ['recipient' => strtolower($recipient)]);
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

    case DeliveryService::STATUS_REJECTED_SPAM:
        error_log(sprintf('[lunvex-ingest] SPAM_REJECT recipient=%s reason=%s', strtolower($recipient), $result['reason']));
        fwrite(STDERR, $result['reason'] . PHP_EOL);
        exit(EX_DATAERR);

    case DeliveryService::STATUS_QUOTA_EXCEEDED:
        error_log(sprintf('[lunvex-ingest] QUOTA_EXCEEDED recipient=%s', strtolower($recipient)));
        fwrite(STDERR, "Storage quota exceeded; deferred.\n");
        exit(EX_TEMPFAIL);

    default:
        exit(EX_TEMPFAIL);
}
