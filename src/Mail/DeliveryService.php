<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

use LunvexMail\Address\AddressValidator;
use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Config\AppConfig;
use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\StorageQuotaService;
use PDO;
use Throwable;

/**
 * Coordinates atomic delivery of incoming SMTP pipe messages into MariaDB and private storage.
 */
final class DeliveryService
{
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_DUPLICATE = 'duplicate';
    public const STATUS_REJECTED_RECIPIENT = 'rejected_recipient';
    public const STATUS_REJECTED_INVALID = 'rejected_invalid';
    public const STATUS_REJECTED_SPAM = 'rejected_spam';
    public const STATUS_QUOTA_EXCEEDED = 'quota_exceeded';
    public const DEFAULT_MAX_TX_ATTEMPTS = 10;

    private readonly int $maxTxAttempts;

    public function __construct(
        private readonly PDO $pdo,
        private readonly AppConfig $config,
        private readonly FileStorage $storage,
        private readonly MimeParserAdapter $mimeParser,
        private readonly HtmlSanitizerService $htmlSanitizer,
        private readonly OtpExtractor $otpExtractor,
        private readonly MessageClassifier $classifier,
        private readonly ?PolicyService $policyService = null,
        private readonly ?StorageQuotaService $quotaService = null,
        private readonly ?EventLogger $eventLogger = null,
        private readonly ?SpamFilterService $spamFilter = null,
        private readonly ?RspamdAdapterInterface $rspamd = null,
        int $maxTxAttempts = self::DEFAULT_MAX_TX_ATTEMPTS,
    ) {
        $this->maxTxAttempts = max(1, $maxTxAttempts);
    }

    /**
     * @return array{status: string, messageId: int|null, reason: string}
     */
    public function deliver(string $envelopeRecipient, string $envelopeSender, string $rawEml): array
    {
        $recipient = $this->normalizeEnvelopeRecipient($envelopeRecipient);
        if ($recipient === null || !$this->isValidRecipientSyntax($recipient)) {
            return ['status' => self::STATUS_REJECTED_INVALID, 'messageId' => null, 'reason' => 'Invalid envelope recipient'];
        }

        // Fast pre-check before heavy MIME parsing (verifies address + active domain + active user + domain permission)
        $preCheck = $this->findActiveRecipient($recipient, false);
        if ($preCheck === null) {
            return ['status' => self::STATUS_REJECTED_RECIPIENT, 'messageId' => null, 'reason' => 'Unknown, paused, expired, or unauthorized recipient'];
        }

        $policy = $this->policyService?->getEffectivePolicy();
        $mailPolicy = is_array($policy['mail'] ?? null) ? $policy['mail'] : [];
        $storagePolicy = is_array($policy['storage'] ?? null) ? $policy['storage'] : [];

        $effectiveStoreRawEml = array_key_exists('storeRawEml', $mailPolicy)
            ? (bool) $mailPolicy['storeRawEml']
            : $this->config->storeRawEml;
        $effectiveQuotaBytes = isset($storagePolicy['quotaBytes']) && is_int($storagePolicy['quotaBytes'])
            ? $storagePolicy['quotaBytes']
            : $this->config->maxStorageBytes;
        $defaultUserQuota = isset($storagePolicy['defaultUserQuotaBytes']) && is_int($storagePolicy['defaultUserQuotaBytes'])
            ? max(0, $storagePolicy['defaultUserQuotaBytes'])
            : 0;
        $ownerRole = $preCheck['owner_role'];
        $individualQuota = $preCheck['owner_quota_bytes'];
        if ($individualQuota !== null && $individualQuota > 0) {
            $effectiveOwnerQuotaBytes = $effectiveQuotaBytes > 0 ? min($individualQuota, $effectiveQuotaBytes) : $individualQuota;
        } elseif ($ownerRole === 'user' && $defaultUserQuota > 0) {
            $effectiveOwnerQuotaBytes = $effectiveQuotaBytes > 0 ? min($defaultUserQuota, $effectiveQuotaBytes) : $defaultUserQuota;
        } else {
            $effectiveOwnerQuotaBytes = $effectiveQuotaBytes;
        }

        $effectiveReserveBytes = isset($storagePolicy['diskReserveBytes']) && is_int($storagePolicy['diskReserveBytes'])
            ? $storagePolicy['diskReserveBytes']
            : $this->config->diskReserveBytes;

        $normalizedEnvSender = mb_substr(strtolower(trim($envelopeSender)), 0, 320);
        $rateLimitExceeded = $this->checkHourlyInboundRateLimits(
            $preCheck['owner_id'],
            $recipient,
            $normalizedEnvSender,
            (int) ($mailPolicy['maxMessagesPerHourPerRecipient'] ?? 0),
            (int) ($mailPolicy['maxMessagesPerHourPerSender'] ?? 0)
        );
        $rateAction = (string) ($mailPolicy['rateLimitAction'] ?? 'quarantine');
        if ($rateLimitExceeded !== null) {
            $this->eventLogger?->log(
                EventLogger::CHANNEL_INGEST,
                EventLogger::SEVERITY_WARNING,
                'INGEST_RATE_LIMIT',
                $rateLimitExceeded,
                ['recipient' => $recipient, 'envelopeSender' => $normalizedEnvSender, 'action' => $rateAction]
            );
            if ($rateAction === 'tempfail') {
                return ['status' => self::STATUS_QUOTA_EXCEEDED, 'messageId' => null, 'reason' => $rateLimitExceeded];
            }
        }

        $parsed = $this->mimeParser->parse($rawEml);
        $sanitized = $parsed->rawHtmlBody !== null
            ? $this->htmlSanitizer->sanitize($parsed->rawHtmlBody)
            : ['html' => '', 'remoteResourcesBlocked' => false];

        $htmlTextFallback = null;
        if ($sanitized['html'] !== '') {
            $withBreaks = preg_replace('/<(?:br|hr|\/?(?:p|div|h[1-6]|li|tr|td|th|blockquote))\b[^>]*>/i', "\n", $sanitized['html']) ?? $sanitized['html'];
            $htmlTextFallback = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $otp = $this->otpExtractor->extract($parsed->subject, $parsed->textBody, $htmlTextFallback);
        $category = $this->classifier->classify(
            $parsed->subject,
            $parsed->textBody ?? $htmlTextFallback ?? '',
            $otp !== null
        );

        $spamPolicy = is_array($policy['spam'] ?? null) ? $policy['spam'] : ['enabled' => true, 'preserveOtpQuarantine' => true];
        $rspamdResult = null;
        if (!empty($spamPolicy['rspamdEnabled']) && $this->rspamd !== null && $this->rspamd->isConfigured()) {
            $rspamdResult = $this->rspamd->scanMessage($rawEml, $normalizedEnvSender, $recipient);
            if (($rspamdResult['status'] ?? '') === 'degraded') {
                $this->eventLogger?->log(
                    EventLogger::CHANNEL_SPAM,
                    EventLogger::SEVERITY_WARNING,
                    'RSPAMD_DEGRADED',
                    (string) ($rspamdResult['error'] ?? 'Rspamd unavailable during ingest; using local spam rules.'),
                    ['recipient' => $recipient]
                );
            }
        }

        $effectiveSpamFilter = $this->spamFilter ?? new SpamFilterService($this->pdo, $this->rspamd);
        $spamEval = $effectiveSpamFilter->evaluate(
            $normalizedEnvSender,
            $parsed->senderAddress,
            $parsed->subject,
            $parsed->textBody ?? $htmlTextFallback ?? '',
            $parsed->rawHeaders,
            $spamPolicy,
            $rateAction === 'quarantine' ? $rateLimitExceeded : null,
            $rspamdResult,
            true
        );

        if ($spamEval['action'] === 'reject') {
            $this->eventLogger?->log(
                EventLogger::CHANNEL_SPAM,
                EventLogger::SEVERITY_WARNING,
                'SPAM_SMTP_REJECTED',
                (string) ($spamEval['reason'] ?? 'Rejected by Rspamd opt-in reject threshold'),
                ['recipient' => $recipient, 'score' => $spamEval['score']]
            );
            return ['status' => self::STATUS_REJECTED_SPAM, 'messageId' => null, 'reason' => (string) ($spamEval['reason'] ?? 'Rejected as spam')];
        }

        if ($spamEval['isSpam']) {
            $this->eventLogger?->log(
                EventLogger::CHANNEL_SPAM,
                EventLogger::SEVERITY_INFO,
                'MESSAGE_QUARANTINED',
                (string) ($spamEval['reason'] ?? 'Quarantined into Spam'),
                ['recipient' => $recipient, 'source' => $spamEval['source'], 'score' => $spamEval['score']]
            );
        }

        // Compute storage bytes required
        $rawEmlSize = strlen($rawEml);
        $rawEmlSha256 = hash('sha256', $rawEml);
        $neededBytes = $effectiveStoreRawEml ? $rawEmlSize : 0;
        foreach ($parsed->attachments as $att) {
            $neededBytes += $att->sizeBytes;
        }

        $reservationToken = null;
        if ($this->quotaService !== null) {
            $res = $this->quotaService->reserveForIngest(
                $neededBytes,
                $effectiveQuotaBytes,
                $effectiveReserveBytes,
                $preCheck['owner_id'],
                $effectiveOwnerQuotaBytes
            );
            if (!$res['ok']) {
                $reason = (string) ($res['reason'] ?? 'Storage quota exceeded');
                $this->eventLogger?->log(
                    EventLogger::CHANNEL_INGEST,
                    EventLogger::SEVERITY_WARNING,
                    'INGEST_QUOTA_TEMPFAIL',
                    $reason,
                    ['recipient' => $recipient, 'ownerId' => $preCheck['owner_id'], 'neededBytes' => $neededBytes, 'quotaBytes' => $effectiveQuotaBytes, 'ownerQuotaBytes' => $effectiveOwnerQuotaBytes]
                );
                return ['status' => self::STATUS_QUOTA_EXCEEDED, 'messageId' => null, 'reason' => $reason];
            }
            $reservationToken = $res['token'];
        } elseif (!$this->storage->hasCapacityFor($neededBytes)) {
            return ['status' => self::STATUS_QUOTA_EXCEEDED, 'messageId' => null, 'reason' => 'Storage quota exceeded'];
        }

        // Stable deduplication fingerprint scoped to recipient address (never trusting Message-ID alone)
        $fingerprint = hash('sha256', $this->canonicalFingerprintSource($parsed, $rawEmlSha256));

        $stagedFiles = [];
        $promotedKeys = [];

        try {
            $rawEmlKey = null;
            if ($effectiveStoreRawEml) {
                $stagedEml = $this->storage->stageBytes('eml', 'eml', $rawEml);
                $stagedFiles[] = $stagedEml;
                $rawEmlKey = $stagedEml['targetKey'];
            }

            $attachmentRows = [];
            foreach ($parsed->attachments as $att) {
                $ext = pathinfo($att->originalFilename, PATHINFO_EXTENSION);
                $stagedAtt = $this->storage->stageBytes('attachments', $ext !== '' ? $ext : 'bin', $att->bytes);
                $stagedFiles[] = $stagedAtt;
                $attachmentRows[] = [
                    'storage_key' => $stagedAtt['targetKey'],
                    'original_filename' => $att->originalFilename,
                    'mime_type' => $att->mimeType,
                    'size_bytes' => $att->sizeBytes,
                    'sha256' => $att->sha256,
                    'content_id' => $att->contentId,
                    'is_inline' => $att->isInline ? 1 : 0,
                    'is_safe_inline_image' => $att->isSafeInlineImage ? 1 : 0,
                ];
            }

            // Promote files to random final keys BEFORE DB commit so DB never references non-existent files
            foreach ($stagedFiles as $staged) {
                $this->storage->promoteStaged($staged['stagingPath'], $staged['targetKey']);
                $promotedKeys[] = $staged['targetKey'];
            }

            $warnings = $parsed->attachmentWarnings;
            if ($rateLimitExceeded !== null && $rateAction === 'quarantine') {
                $warnings[] = $rateLimitExceeded;
            }
            $warningsJson = $warnings !== []
                ? json_encode(array_values(array_unique($warnings)), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                : null;

            $messageId = 0;
            $maxTxAttempts = $this->maxTxAttempts;
            for ($txAttempt = 0; $txAttempt < $maxTxAttempts; $txAttempt++) {
                $this->pdo->beginTransaction();
                try {
                    // Canonical lock order first: serialize quota counter updates before reading/inserting
                    $this->quotaService?->lockCounterForCommit($preCheck['owner_id']);

                    // Re-verify active status, expiration, domain state, owner status, and permission under lock to prevent races
                    $lockedTarget = $this->findActiveRecipient($recipient, true);
                    if ($lockedTarget === null || $lockedTarget['owner_id'] !== $preCheck['owner_id']) {
                        $this->pdo->rollBack();
                        foreach ($promotedKeys as $key) {
                            $this->storage->deleteByKey($key);
                        }
                        $this->quotaService?->releaseReservation($reservationToken);
                        $this->eventLogger?->log(
                            EventLogger::CHANNEL_INGEST,
                            EventLogger::SEVERITY_WARNING,
                            'INGEST_RACE_REJECTED',
                            'Recipient, domain, permission, or account became inactive before commit.',
                            ['recipient' => $recipient, 'precheckOwnerId' => $preCheck['owner_id']]
                        );
                        return ['status' => self::STATUS_REJECTED_RECIPIENT, 'messageId' => null, 'reason' => 'Recipient became inactive before commit'];
                    }

                    $dupStmt = $this->pdo->prepare(
                        'SELECT id FROM messages WHERE address_id = :address_id AND delivery_fingerprint = :fp LIMIT 1'
                    );
                    $dupStmt->execute([
                        'address_id' => $lockedTarget['address_id'],
                        'fp' => $fingerprint,
                    ]);
                    $existingId = $dupStmt->fetchColumn();
                    if ($existingId !== false) {
                        $this->pdo->rollBack();
                        foreach ($promotedKeys as $key) {
                            $this->storage->deleteByKey($key);
                        }
                        $this->quotaService?->releaseReservation($reservationToken);
                        return ['status' => self::STATUS_DUPLICATE, 'messageId' => (int) $existingId, 'reason' => 'Duplicate delivery'];
                    }

                    $insertMsg = $this->pdo->prepare(
                        'INSERT INTO messages (
                            owner_id, address_id, delivery_fingerprint, message_id_header,
                            envelope_sender, envelope_recipient, sender_address, sender_name,
                            header_to, header_cc, subject, snippet, text_body, html_sanitized,
                            has_remote_resources_blocked, raw_headers, raw_eml_key, raw_eml_size, raw_eml_sha256,
                            otp_code, otp_context, category, is_read, is_pinned,
                            is_spam, spam_score, spam_source, spam_reason, auth_results_json,
                            has_attachments, attachment_warnings, sent_at, received_at
                        ) VALUES (
                            :owner_id, :address_id, :fp, :msg_id_hdr,
                            :env_sender, :env_rcpt, :sender_addr, :sender_name,
                            :hdr_to, :hdr_cc, :subject, :snippet, :text_body, :html_sanitized,
                            :remote_blocked, :raw_headers, :raw_eml_key, :raw_eml_size, :raw_eml_sha256,
                            :otp_code, :otp_context, :category, 0, 0,
                            :is_spam, :spam_score, :spam_source, :spam_reason, :auth_results_json,
                            :has_attachments, :att_warnings, :sent_at, UTC_TIMESTAMP(6)
                        )'
                    );

                    $insertMsg->execute([
                        'owner_id' => $lockedTarget['owner_id'],
                        'address_id' => $lockedTarget['address_id'],
                        'fp' => $fingerprint,
                        'msg_id_hdr' => $parsed->messageIdHeader,
                        'env_sender' => mb_substr(strtolower(trim($envelopeSender)), 0, 320),
                        'env_rcpt' => $recipient,
                        'sender_addr' => $parsed->senderAddress,
                        'sender_name' => $parsed->senderName,
                        'hdr_to' => $parsed->headerTo,
                        'hdr_cc' => $parsed->headerCc,
                        'subject' => $parsed->subject,
                        'snippet' => $parsed->snippet,
                        'text_body' => $parsed->textBody,
                        'html_sanitized' => $sanitized['html'] !== '' ? $sanitized['html'] : null,
                        'remote_blocked' => $sanitized['remoteResourcesBlocked'] ? 1 : 0,
                        'raw_headers' => $parsed->rawHeaders,
                        'raw_eml_key' => $rawEmlKey,
                        'raw_eml_size' => $rawEmlSize,
                        'raw_eml_sha256' => $rawEmlSha256,
                        'otp_code' => $otp !== null ? $otp['code'] : null,
                        'otp_context' => $otp !== null ? $otp['context'] : null,
                        'category' => $category,
                        'is_spam' => $spamEval['isSpam'] ? 1 : 0,
                        'spam_score' => $spamEval['score'],
                        'spam_source' => $spamEval['source'],
                        'spam_reason' => $spamEval['reason'] !== null ? mb_substr((string) $spamEval['reason'], 0, 255) : null,
                        'auth_results_json' => $spamEval['authResults'] !== null ? json_encode($spamEval['authResults'], JSON_UNESCAPED_UNICODE) : null,
                        'has_attachments' => $attachmentRows !== [] ? 1 : 0,
                        'att_warnings' => $warningsJson,
                        'sent_at' => $parsed->sentAtUtc,
                    ]);

                    $messageId = (int) $this->pdo->lastInsertId();

                    if ($attachmentRows !== []) {
                        $insertAtt = $this->pdo->prepare(
                            'INSERT INTO message_attachments (
                                message_id, storage_key, original_filename, mime_type,
                                size_bytes, sha256, content_id, is_inline, is_safe_inline_image, created_at
                            ) VALUES (
                                :message_id, :storage_key, :original_filename, :mime_type,
                                :size_bytes, :sha256, :content_id, :is_inline, :is_safe_inline_image, UTC_TIMESTAMP()
                            )'
                        );

                        foreach ($attachmentRows as $row) {
                            $insertAtt->execute([
                                'message_id' => $messageId,
                                'storage_key' => $row['storage_key'],
                                'original_filename' => $row['original_filename'],
                                'mime_type' => $row['mime_type'],
                                'size_bytes' => $row['size_bytes'],
                                'sha256' => $row['sha256'],
                                'content_id' => $row['content_id'],
                                'is_inline' => $row['is_inline'],
                                'is_safe_inline_image' => $row['is_safe_inline_image'],
                            ]);
                        }
                    }

                    $this->quotaService?->commitReservation($reservationToken, $neededBytes, $lockedTarget['owner_id']);
                    $this->pdo->commit();
                    break;
                } catch (Throwable $txEx) {
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                    if (($txAttempt + 1) < $maxTxAttempts && StorageQuotaService::isRetryableDatabaseConflict($txEx)) {
                        StorageQuotaService::sleepRetryBackoff($txAttempt);
                        continue;
                    }
                    throw $txEx;
                }
            }

            if ($parsed->attachmentWarnings !== []) {
                $this->eventLogger?->log(
                    EventLogger::CHANNEL_INGEST,
                    EventLogger::SEVERITY_WARNING,
                    'INGEST_ATTACHMENT_WARNINGS',
                    implode('; ', array_slice($parsed->attachmentWarnings, 0, 3)),
                    ['recipient' => $recipient, 'messageId' => $messageId]
                );
            }

            return ['status' => self::STATUS_DELIVERED, 'messageId' => $messageId, 'reason' => 'Delivered'];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->quotaService?->releaseReservation($reservationToken);
            $this->cleanupStaged($stagedFiles);
            foreach ($promotedKeys as $key) {
                $this->storage->deleteByKey($key);
            }
            throw $e;
        }
    }

    private function checkHourlyInboundRateLimits(
        int $ownerId,
        string $recipient,
        string $envelopeSender,
        int $maxPerRecipient,
        int $maxPerSender,
    ): ?string {
        if ($maxPerRecipient > 0) {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM messages
                 WHERE owner_id = :owner_id AND envelope_recipient = :rcpt AND received_at >= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 HOUR)'
            );
            $stmt->execute(['owner_id' => $ownerId, 'rcpt' => $recipient]);
            if ((int) $stmt->fetchColumn() >= $maxPerRecipient) {
                return sprintf('Recipient hourly rate limit (%d/hr) exceeded for %s.', $maxPerRecipient, $recipient);
            }
        }

        if ($maxPerSender > 0 && $envelopeSender !== '') {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM messages
                 WHERE owner_id = :owner_id AND envelope_sender = :sender AND received_at >= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 HOUR)'
            );
            $stmt->execute(['owner_id' => $ownerId, 'sender' => $envelopeSender]);
            if ((int) $stmt->fetchColumn() >= $maxPerSender) {
                return sprintf('Sender hourly rate limit (%d/hr) exceeded for %s.', $maxPerSender, $envelopeSender);
            }
        }

        return null;
    }

    private function normalizeEnvelopeRecipient(string $rawRecipient): ?string
    {
        $trimmed = trim($rawRecipient);
        $atPos = strrpos($trimmed, '@');
        if ($atPos === false || $atPos < 1) {
            return null;
        }
        $local = strtolower(substr($trimmed, 0, $atPos));
        $rawDomain = substr($trimmed, $atPos + 1);
        try {
            $canonicalDomain = AddressValidator::normalizeDomain($rawDomain);
        } catch (Throwable) {
            return null;
        }
        return $local . '@' . $canonicalDomain;
    }

    /**
     * @return array{address_id: int, owner_id: int, owner_role: string, owner_quota_bytes: int|null}|null
     */
    private function findActiveRecipient(string $fullAddress, bool $forShare): ?array
    {
        $sql = 'SELECT a.id AS address_id, a.owner_id, o.role AS owner_role, o.quota_bytes AS owner_quota_bytes
                FROM mail_addresses a
                INNER JOIN mail_domains d ON d.id = a.domain_id
                INNER JOIN v_ingest_account_state o ON o.id = a.owner_id
                LEFT JOIN owner_domain_permissions p ON p.owner_id = o.id AND p.domain_id = d.id
                WHERE a.full_address = :addr
                  AND d.status = \'active\'
                  AND d.is_active = 1
                  AND o.status = \'active\'
                  AND (o.role = \'owner\' OR p.id IS NOT NULL)
                  AND a.status = \'active\'
                  AND (a.expires_at IS NULL OR a.expires_at > UTC_TIMESTAMP())
                LIMIT 1';

        if ($forShare) {
            $sql .= ' LOCK IN SHARE MODE';
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['addr' => $fullAddress]);
        $row = $stmt->fetch();

        if (!is_array($row)) {
            return null;
        }

        return [
            'address_id' => (int) $row['address_id'],
            'owner_id' => (int) $row['owner_id'],
            'owner_role' => isset($row['owner_role']) ? (string) $row['owner_role'] : 'owner',
            'owner_quota_bytes' => isset($row['owner_quota_bytes']) && $row['owner_quota_bytes'] !== null ? (int) $row['owner_quota_bytes'] : null,
        ];
    }

    private function isValidRecipientSyntax(string $recipient): bool
    {
        $atPos = strrpos($recipient, '@');
        if ($atPos === false || $atPos < 1) {
            return false;
        }
        $local = substr($recipient, 0, $atPos);
        $domain = substr($recipient, $atPos + 1);

        if (strlen($local) > 64 || preg_match('/^[a-z0-9._+-]+$/i', $local) !== 1) {
            return false;
        }

        try {
            AddressValidator::normalizeDomain($domain);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function canonicalFingerprintSource(ParsedMessage $parsed, string $rawEmlSha256): string
    {
        // Combine parsed core content hashes with message-id & attachment digests so
        // identical retries deduplicate while different emails sharing a Message-ID do not collide.
        $attDigests = array_map(static fn (ParsedAttachment $a): string => $a->sha256, $parsed->attachments);

        return implode('|', [
            (string) $parsed->messageIdHeader,
            $parsed->senderAddress,
            $parsed->subject,
            (string) $parsed->sentAtUtc,
            hash('sha256', (string) $parsed->textBody),
            hash('sha256', (string) $parsed->rawHtmlBody),
            implode(',', $attDigests),
            $rawEmlSha256,
        ]);
    }

    /**
     * @param list<array{stagingPath: string, targetKey: string}> $stagedFiles
     */
    private function cleanupStaged(array $stagedFiles): void
    {
        $this->storage->cleanupStagingPaths(array_map(static fn (array $s): string => $s['stagingPath'], $stagedFiles));
    }
}
