<?php

declare(strict_types=1);

namespace LunvexMail\Admin;

use DateTimeZone;
use InvalidArgumentException;
use LunvexMail\Address\AddressValidator;
use LunvexMail\Address\TtlPreset;
use LunvexMail\Config\AppConfig;
use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\StorageMetricsService;
use PDO;
use RuntimeException;

/**
 * Centralized Effective Runtime Policy across Web UI, API, Postfix ingest, cleanup, and backup worker.
 * Resolution precedence: immutable .env host ceilings > valid saved DB policy > .env defaults > built-in defaults.
 */
final class PolicyService
{
    public const SECTION_STORAGE = 'storage';
    public const SECTION_MAIL = 'mail';
    public const SECTION_BACKUPS = 'backups';
    public const SECTION_SPAM = 'spam';
    public const SECTION_RETENTION = 'retention';

    public const DEFAULT_DENIED_EXTENSIONS = ['exe', 'bat', 'cmd', 'com', 'msi', 'scr', 'pif', 'vbs', 'vbe', 'js', 'jse', 'ps1', 'psm1', 'sh', 'dll', 'iso', 'img', 'lnk', 'hta', 'jar'];
    public const DEFAULT_ALLOWED_EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'txt', 'csv', 'json', 'xml', 'zip', 'doc', 'docx', 'xls', 'xlsx'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AppConfig $config,
        private readonly ?AuditLogService $audit = null,
        private readonly ?EventLogger $events = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getEffectivePolicy(): array
    {
        $saved = $this->loadAllSavedRows();

        $storage = $this->resolveStoragePolicy($saved[self::SECTION_STORAGE] ?? []);
        $mail = $this->resolveMailPolicy($saved[self::SECTION_MAIL] ?? []);
        $backups = $this->resolveBackupsPolicy($saved[self::SECTION_BACKUPS] ?? []);
        $spam = $this->resolveSpamPolicy($saved[self::SECTION_SPAM] ?? []);
        $retention = $this->resolveRetentionPolicy($saved[self::SECTION_RETENTION] ?? []);

        $postfixLimit = $this->readPostfixLimitBytes();
        $requiresServerConfig = $postfixLimit !== null && $mail['maxMessageBytes'] > $postfixLimit;

        return [
            'storage' => $storage,
            'mail' => $mail,
            'backups' => $backups,
            'spam' => $spam,
            'retention' => $retention,
            'constraints' => [
                'storageQuotaCeilingBytes' => $this->config->storageQuotaCeilingBytes > 0 ? $this->config->storageQuotaCeilingBytes : null,
                'diskReserveMinBytes' => $this->config->diskReserveMinBytes,
                'mailMaxMessageCeilingBytes' => $this->config->mailMaxMessageCeilingBytes,
                'postfixMessageSizeLimitBytes' => $postfixLimit,
                'requiresServerConfiguration' => $requiresServerConfig,
                'estimatedMaxDecodedAttachmentBytes' => (int) floor($mail['maxMessageBytes'] * 0.72),
                'rcloneConfigured' => $this->config->rcloneRemote !== null,
                'rspamdConfigured' => $this->config->rspamdUrl !== null,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateSection(
        int $ownerId,
        string $section,
        array $input,
        string $clientIp = '0.0.0.0',
        ?StorageMetricsService $metrics = null,
        ?FileStorage $storage = null,
    ): array {
        $effectiveBefore = $this->getEffectivePolicy();
        $before = $effectiveBefore[$section] ?? throw new InvalidArgumentException('Unknown policy section.');

        $next = match ($section) {
            self::SECTION_STORAGE => $this->validateStorageUpdate($before, $input, $metrics, $storage),
            self::SECTION_MAIL => $this->validateMailUpdate($before, $input),
            self::SECTION_BACKUPS => $this->validateBackupsUpdate($before, $input),
            self::SECTION_SPAM => $this->validateSpamUpdate($before, $input),
            self::SECTION_RETENTION => $this->validateRetentionUpdate($before, $input),
            default => throw new InvalidArgumentException('Unknown policy section.'),
        };

        $encoded = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO system_policies (policy_key, policy_json, updated_by_owner_id, updated_at)
                 VALUES (:k, :json, :owner_id, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE
                   policy_json = VALUES(policy_json),
                   updated_by_owner_id = VALUES(updated_by_owner_id),
                   updated_at = UTC_TIMESTAMP()'
            );
            $stmt->execute([
                'k' => $section,
                'json' => $encoded,
                'owner_id' => $ownerId,
            ]);

            $this->audit?->record($ownerId, 'policy.update.' . $section, 'system_policy', $section, $before, $next, $clientIp);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $this->events?->log(
            EventLogger::CHANNEL_ADMIN,
            EventLogger::SEVERITY_INFO,
            'POLICY_UPDATED',
            sprintf('Updated %s policy settings.', $section),
            ['section' => $section, 'ownerId' => $ownerId]
        );

        return $this->getEffectivePolicy();
    }

    /**
     * @return array<string, mixed>
     */
    public function readPostfixLimitBytes(): ?int
    {
        try {
            $stmt = $this->pdo->prepare('SELECT payload_json FROM collector_snapshots WHERE snapshot_key = :k LIMIT 1');
            $stmt->execute(['k' => 'host_status']);
            $raw = $stmt->fetchColumn();
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && isset($decoded['postfixMessageSizeLimitBytes']) && is_int($decoded['postfixMessageSizeLimitBytes'])) {
                    return $decoded['postfixMessageSizeLimitBytes'] > 0 ? $decoded['postfixMessageSizeLimitBytes'] : null;
                }
            }
        } catch (\Throwable) {
            // Fall back cleanly
        }

        return $this->config->postfixMessageSizeLimitBytes;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadAllSavedRows(): array
    {
        $rows = [];
        try {
            $stmt = $this->pdo->query('SELECT policy_key, policy_json FROM system_policies');
            if ($stmt === false) {
                return [];
            }
            foreach ($stmt->fetchAll() as $row) {
                $decoded = json_decode((string) ($row['policy_json'] ?? ''), true);
                if (is_array($decoded)) {
                    $rows[(string) $row['policy_key']] = $decoded;
                }
            }
        } catch (\Throwable) {
            // Pre-migration or ingest without optional table access falls back to env defaults cleanly
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $saved
     * @return array<string, mixed>
     */
    private function resolveStoragePolicy(array $saved): array
    {
        $quota = isset($saved['quotaBytes']) && is_int($saved['quotaBytes']) && $saved['quotaBytes'] > 0
            ? $saved['quotaBytes']
            : $this->config->maxStorageBytes;
        if ($this->config->storageQuotaCeilingBytes > 0) {
            $quota = min($quota, $this->config->storageQuotaCeilingBytes);
        }

        $reserve = isset($saved['diskReserveBytes']) && is_int($saved['diskReserveBytes']) && $saved['diskReserveBytes'] >= 0
            ? $saved['diskReserveBytes']
            : $this->config->diskReserveBytes;
        $reserve = max($reserve, $this->config->diskReserveMinBytes);

        $warn = isset($saved['warningThresholdPercent']) && is_int($saved['warningThresholdPercent'])
            ? max(50, min(98, $saved['warningThresholdPercent']))
            : 80;
        $crit = isset($saved['criticalThresholdPercent']) && is_int($saved['criticalThresholdPercent'])
            ? max($warn + 1, min(99, $saved['criticalThresholdPercent']))
            : max($warn + 1, 95);
        $defaultUserQuota = isset($saved['defaultUserQuotaBytes']) && is_int($saved['defaultUserQuotaBytes']) && $saved['defaultUserQuotaBytes'] > 0
            ? min($quota, $saved['defaultUserQuotaBytes'])
            : 0;

        return [
            'quotaBytes' => $quota,
            'defaultUserQuotaBytes' => $defaultUserQuota,
            'warningThresholdPercent' => $warn,
            'criticalThresholdPercent' => $crit,
            'diskReserveBytes' => $reserve,
        ];
    }

    /**
     * @param array<string, mixed> $saved
     * @return array<string, mixed>
     */
    private function resolveMailPolicy(array $saved): array
    {
        $ceiling = max(65536, $this->config->mailMaxMessageCeilingBytes);
        $maxMsg = isset($saved['maxMessageBytes']) && is_int($saved['maxMessageBytes']) && $saved['maxMessageBytes'] >= 65536
            ? min($ceiling, $saved['maxMessageBytes'])
            : min($ceiling, $this->config->maxMessageBytes);

        $maxAtt = isset($saved['maxAttachmentBytes']) && is_int($saved['maxAttachmentBytes']) && $saved['maxAttachmentBytes'] >= 0
            ? min($maxMsg, $saved['maxAttachmentBytes'])
            : min($maxMsg, $this->config->maxAttachmentBytes);

        $maxCount = isset($saved['maxAttachmentsPerMessage']) && is_int($saved['maxAttachmentsPerMessage'])
            ? max(0, min(200, $saved['maxAttachmentsPerMessage']))
            : $this->config->maxAttachmentsPerMessage;

        $maxParts = isset($saved['maxMimeParts']) && is_int($saved['maxMimeParts'])
            ? max(10, min(1000, $saved['maxMimeParts']))
            : $this->config->maxMimeParts;

        $maxDepth = isset($saved['maxMimeDepth']) && is_int($saved['maxMimeDepth'])
            ? max(3, min(64, $saved['maxMimeDepth']))
            : $this->config->maxMimeDepth;

        $storeRawEml = array_key_exists('storeRawEml', $saved) && is_bool($saved['storeRawEml'])
            ? $saved['storeRawEml']
            : $this->config->storeRawEml;

        $mode = isset($saved['attachmentMode']) && in_array($saved['attachmentMode'], ['allow_safe', 'allowlist', 'denylist', 'block_all'], true)
            ? (string) $saved['attachmentMode']
            : 'allow_safe';

        $allowedExt = isset($saved['allowedExtensions']) && is_array($saved['allowedExtensions'])
            ? $this->normalizeExtensions($saved['allowedExtensions'])
            : self::DEFAULT_ALLOWED_EXTENSIONS;
        $deniedExt = isset($saved['deniedExtensions']) && is_array($saved['deniedExtensions'])
            ? $this->normalizeExtensions($saved['deniedExtensions'])
            : self::DEFAULT_DENIED_EXTENSIONS;

        $rateRcpt = isset($saved['maxMessagesPerHourPerRecipient']) && is_int($saved['maxMessagesPerHourPerRecipient'])
            ? max(0, min(100000, $saved['maxMessagesPerHourPerRecipient']))
            : 120;
        $rateSender = isset($saved['maxMessagesPerHourPerSender']) && is_int($saved['maxMessagesPerHourPerSender'])
            ? max(0, min(100000, $saved['maxMessagesPerHourPerSender']))
            : 200;
        $rateAction = isset($saved['rateLimitAction']) && in_array($saved['rateLimitAction'], ['quarantine', 'tempfail'], true)
            ? (string) $saved['rateLimitAction']
            : 'quarantine';

        return [
            'maxMessageBytes' => $maxMsg,
            'maxAttachmentBytes' => $maxAtt,
            'maxAttachmentsPerMessage' => $maxCount,
            'maxMimeParts' => $maxParts,
            'maxMimeDepth' => $maxDepth,
            'storeRawEml' => $storeRawEml,
            'attachmentMode' => $mode,
            'allowedExtensions' => $allowedExt,
            'deniedExtensions' => $deniedExt,
            'maxMessagesPerHourPerRecipient' => $rateRcpt,
            'maxMessagesPerHourPerSender' => $rateSender,
            'rateLimitAction' => $rateAction,
        ];
    }

    /**
     * @param array<string, mixed> $saved
     * @return array<string, mixed>
     */
    private function resolveBackupsPolicy(array $saved): array
    {
        $tz = 'UTC';
        if (isset($saved['timezone']) && is_string($saved['timezone']) && in_array($saved['timezone'], DateTimeZone::listIdentifiers(), true)) {
            $tz = $saved['timezone'];
        }

        return [
            'scheduleEnabled' => array_key_exists('scheduleEnabled', $saved) ? (bool) $saved['scheduleEnabled'] : true,
            'timezone' => $tz,
            'dailyHour' => isset($saved['dailyHour']) && is_int($saved['dailyHour']) ? max(0, min(23, $saved['dailyHour'])) : 3,
            'weeklyDay' => isset($saved['weeklyDay']) && is_int($saved['weeklyDay']) ? max(0, min(6, $saved['weeklyDay'])) : 0,
            'dailyMode' => isset($saved['dailyMode']) && in_array($saved['dailyMode'], ['essential', 'full'], true) ? $saved['dailyMode'] : 'essential',
            'weeklyMode' => isset($saved['weeklyMode']) && in_array($saved['weeklyMode'], ['essential', 'full'], true) ? $saved['weeklyMode'] : 'full',
            'localEnabled' => array_key_exists('localEnabled', $saved) ? (bool) $saved['localEnabled'] : true,
            'localKeepDaily' => isset($saved['localKeepDaily']) && is_int($saved['localKeepDaily']) ? max(1, min(365, $saved['localKeepDaily'])) : 7,
            'localKeepWeekly' => isset($saved['localKeepWeekly']) && is_int($saved['localKeepWeekly']) ? max(0, min(104, $saved['localKeepWeekly'])) : 4,
            'localKeepManualFull' => isset($saved['localKeepManualFull']) && is_int($saved['localKeepManualFull']) ? max(0, min(365, $saved['localKeepManualFull'])) : 3,
            'localKeepManualEssential' => isset($saved['localKeepManualEssential']) && is_int($saved['localKeepManualEssential']) ? max(0, min(365, $saved['localKeepManualEssential'])) : 1,
            'remoteEnabled' => array_key_exists('remoteEnabled', $saved) ? (bool) $saved['remoteEnabled'] : false,
            'remoteDestinationId' => 'gdrive_crypt',
            'remoteKeepDaily' => isset($saved['remoteKeepDaily']) && is_int($saved['remoteKeepDaily']) ? max(1, min(365, $saved['remoteKeepDaily'])) : 30,
            'remoteKeepWeekly' => isset($saved['remoteKeepWeekly']) && is_int($saved['remoteKeepWeekly']) ? max(0, min(104, $saved['remoteKeepWeekly'])) : 12,
            'remoteKeepManualFull' => isset($saved['remoteKeepManualFull']) && is_int($saved['remoteKeepManualFull']) ? max(0, min(365, $saved['remoteKeepManualFull'])) : 10,
            'remoteKeepManualEssential' => isset($saved['remoteKeepManualEssential']) && is_int($saved['remoteKeepManualEssential']) ? max(0, min(365, $saved['remoteKeepManualEssential'])) : 3,
            'uploadRetries' => isset($saved['uploadRetries']) && is_int($saved['uploadRetries']) ? max(0, min(10, $saved['uploadRetries'])) : 3,
            'verifyAfterUpload' => array_key_exists('verifyAfterUpload', $saved) ? (bool) $saved['verifyAfterUpload'] : true,
        ];
    }

    /**
     * @param array<string, mixed> $saved
     * @return array<string, mixed>
     */
    private function resolveSpamPolicy(array $saved): array
    {
        return [
            'enabled' => array_key_exists('enabled', $saved) ? (bool) $saved['enabled'] : true,
            'defaultAction' => 'quarantine',
            'preserveOtpQuarantine' => array_key_exists('preserveOtpQuarantine', $saved) ? (bool) $saved['preserveOtpQuarantine'] : true,
            'quarantineThreshold' => isset($saved['quarantineThreshold']) && (is_float($saved['quarantineThreshold']) || is_int($saved['quarantineThreshold']))
                ? max(1.0, min(100.0, (float) $saved['quarantineThreshold']))
                : 5.0,
            'optInSmtpReject' => array_key_exists('optInSmtpReject', $saved) ? (bool) $saved['optInSmtpReject'] : false,
            'rejectThreshold' => isset($saved['rejectThreshold']) && (is_float($saved['rejectThreshold']) || is_int($saved['rejectThreshold']))
                ? max(5.0, min(200.0, (float) $saved['rejectThreshold']))
                : 15.0,
            'rspamdEnabled' => array_key_exists('rspamdEnabled', $saved) ? (bool) $saved['rspamdEnabled'] : false,
            'trustBoundaryHeaders' => array_key_exists('trustBoundaryHeaders', $saved) ? (bool) $saved['trustBoundaryHeaders'] : true,
        ];
    }

    /**
     * @param array<string, mixed> $saved
     * @return array<string, mixed>
     */
    private function resolveRetentionPolicy(array $saved): array
    {
        $validPresets = ['10m', '1h', '24h', '7d', 'never'];
        $enabled = $validPresets;
        if (isset($saved['enabledTtlPresets']) && is_array($saved['enabledTtlPresets'])) {
            $filtered = array_values(array_intersect($validPresets, array_map('strval', $saved['enabledTtlPresets'])));
            if ($filtered !== []) {
                $enabled = $filtered;
            }
        }

        $defaultTtl = $this->config->defaultTtlPreset->value;
        if (isset($saved['defaultTtlPreset']) && in_array($saved['defaultTtlPreset'], $validPresets, true)) {
            $defaultTtl = (string) $saved['defaultTtlPreset'];
        }
        if (!in_array($defaultTtl, $enabled, true)) {
            $defaultTtl = $enabled[0];
        }

        $extraReserved = [];
        if (isset($saved['extraReservedLocalParts']) && is_array($saved['extraReservedLocalParts'])) {
            foreach ($saved['extraReservedLocalParts'] as $part) {
                $clean = strtolower(trim((string) $part));
                if ($clean !== '' && preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $clean) === 1) {
                    $extraReserved[] = $clean;
                }
            }
        }

        return [
            'defaultTtlPreset' => $defaultTtl,
            'enabledTtlPresets' => $enabled,
            'allowRandomAddresses' => array_key_exists('allowRandomAddresses', $saved)
                ? (bool) $saved['allowRandomAddresses']
                : $this->config->allowRandomAddressGeneration,
            'randomLocalPartLength' => isset($saved['randomLocalPartLength']) && is_int($saved['randomLocalPartLength'])
                ? max(6, min(24, $saved['randomLocalPartLength']))
                : 10,
            'maxActiveAddresses' => isset($saved['maxActiveAddresses']) && is_int($saved['maxActiveAddresses'])
                ? max(0, min(10000, $saved['maxActiveAddresses']))
                : 0,
            'extraReservedLocalParts' => array_values(array_unique($extraReserved)),
            'expiredMessageRetentionDays' => isset($saved['expiredMessageRetentionDays']) && is_int($saved['expiredMessageRetentionDays'])
                ? max(0, min(3650, $saved['expiredMessageRetentionDays']))
                : 0,
            'deletedAddressArchiveDays' => isset($saved['deletedAddressArchiveDays']) && is_int($saved['deletedAddressArchiveDays'])
                ? max(0, min(3650, $saved['deletedAddressArchiveDays']))
                : 0,
            'spamRetentionDays' => isset($saved['spamRetentionDays']) && is_int($saved['spamRetentionDays'])
                ? max(1, min(3650, $saved['spamRetentionDays']))
                : 14,
            'protectPinnedAlways' => true,
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function validateStorageUpdate(
        array $before,
        array $input,
        ?StorageMetricsService $metrics,
        ?FileStorage $storage,
    ): array {
        $quotaBytes = array_key_exists('quotaBytes', $input)
            ? $this->requireInt($input['quotaBytes'], 'quotaBytes', 10_485_760, PHP_INT_MAX)
            : (int) $before['quotaBytes'];

        $warn = array_key_exists('warningThresholdPercent', $input)
            ? $this->requireInt($input['warningThresholdPercent'], 'warningThresholdPercent', 50, 98)
            : (int) $before['warningThresholdPercent'];

        $crit = array_key_exists('criticalThresholdPercent', $input)
            ? $this->requireInt($input['criticalThresholdPercent'], 'criticalThresholdPercent', 51, 99)
            : (int) $before['criticalThresholdPercent'];

        if ($crit <= $warn) {
            throw new InvalidArgumentException('Critical threshold percentage must exceed warning threshold percentage.');
        }

        $reserve = array_key_exists('diskReserveBytes', $input)
            ? $this->requireInt($input['diskReserveBytes'], 'diskReserveBytes', $this->config->diskReserveMinBytes, 1_099_511_627_776)
            : (int) $before['diskReserveBytes'];

        $defaultUserQuota = array_key_exists('defaultUserQuotaBytes', $input)
            ? $this->requireInt($input['defaultUserQuotaBytes'], 'defaultUserQuotaBytes', 0, $quotaBytes)
            : min($quotaBytes, (int) ($before['defaultUserQuotaBytes'] ?? 0));
        if ($defaultUserQuota > 0 && $defaultUserQuota < 1_048_576) {
            throw new InvalidArgumentException('defaultUserQuotaBytes must be 0 (inherit global) or at least 1048576 bytes (1 MiB).');
        }

        if ($this->config->storageQuotaCeilingBytes > 0 && $quotaBytes > $this->config->storageQuotaCeilingBytes) {
            throw new RuntimeException('QUOTA_ABOVE_CEILING');
        }

        if ($metrics !== null && $storage !== null) {
            $measured = $metrics->measure($this->pdo, $storage, $quotaBytes, $warn, $crit, $reserve, true);
            $usedBytes = (int) $measured['usedBytes'];
            if ($quotaBytes < $usedBytes) {
                throw new RuntimeException('QUOTA_BELOW_USED');
            }
            if (is_int($measured['maxSafeQuotaBytes']) && $quotaBytes > $measured['maxSafeQuotaBytes']) {
                throw new RuntimeException('QUOTA_EXCEEDS_DISK');
            }
        }

        return [
            'quotaBytes' => $quotaBytes,
            'defaultUserQuotaBytes' => $defaultUserQuota,
            'warningThresholdPercent' => $warn,
            'criticalThresholdPercent' => $crit,
            'diskReserveBytes' => $reserve,
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function validateMailUpdate(array $before, array $input): array
    {
        $ceiling = max(65536, $this->config->mailMaxMessageCeilingBytes);

        $maxMessageBytes = array_key_exists('maxMessageBytes', $input)
            ? $this->requireInt($input['maxMessageBytes'], 'maxMessageBytes', 65536, $ceiling)
            : (int) $before['maxMessageBytes'];

        $maxAttachmentBytes = array_key_exists('maxAttachmentBytes', $input)
            ? $this->requireInt($input['maxAttachmentBytes'], 'maxAttachmentBytes', 0, $maxMessageBytes)
            : min($maxMessageBytes, (int) $before['maxAttachmentBytes']);

        $maxAttachmentsPerMessage = array_key_exists('maxAttachmentsPerMessage', $input)
            ? $this->requireInt($input['maxAttachmentsPerMessage'], 'maxAttachmentsPerMessage', 0, 200)
            : (int) $before['maxAttachmentsPerMessage'];

        $maxMimeParts = array_key_exists('maxMimeParts', $input)
            ? $this->requireInt($input['maxMimeParts'], 'maxMimeParts', 10, 1000)
            : (int) $before['maxMimeParts'];

        $maxMimeDepth = array_key_exists('maxMimeDepth', $input)
            ? $this->requireInt($input['maxMimeDepth'], 'maxMimeDepth', 3, 64)
            : (int) $before['maxMimeDepth'];

        $storeRawEml = array_key_exists('storeRawEml', $input)
            ? $this->requireBool($input['storeRawEml'], 'storeRawEml')
            : (bool) $before['storeRawEml'];

        $mode = array_key_exists('attachmentMode', $input)
            ? (string) $input['attachmentMode']
            : (string) $before['attachmentMode'];
        if (!in_array($mode, ['allow_safe', 'allowlist', 'denylist', 'block_all'], true)) {
            throw new InvalidArgumentException('Invalid attachmentMode.');
        }

        $allowedExt = array_key_exists('allowedExtensions', $input)
            ? $this->parseExtensionInput($input['allowedExtensions'])
            : $before['allowedExtensions'];
        $deniedExt = array_key_exists('deniedExtensions', $input)
            ? $this->parseExtensionInput($input['deniedExtensions'])
            : $before['deniedExtensions'];

        $rateRcpt = array_key_exists('maxMessagesPerHourPerRecipient', $input)
            ? $this->requireInt($input['maxMessagesPerHourPerRecipient'], 'maxMessagesPerHourPerRecipient', 0, 100000)
            : (int) $before['maxMessagesPerHourPerRecipient'];
        $rateSender = array_key_exists('maxMessagesPerHourPerSender', $input)
            ? $this->requireInt($input['maxMessagesPerHourPerSender'], 'maxMessagesPerHourPerSender', 0, 100000)
            : (int) $before['maxMessagesPerHourPerSender'];

        $rateAction = array_key_exists('rateLimitAction', $input)
            ? (string) $input['rateLimitAction']
            : (string) $before['rateLimitAction'];
        if (!in_array($rateAction, ['quarantine', 'tempfail'], true)) {
            throw new InvalidArgumentException('Invalid rateLimitAction.');
        }

        return [
            'maxMessageBytes' => $maxMessageBytes,
            'maxAttachmentBytes' => $maxAttachmentBytes,
            'maxAttachmentsPerMessage' => $maxAttachmentsPerMessage,
            'maxMimeParts' => $maxMimeParts,
            'maxMimeDepth' => $maxMimeDepth,
            'storeRawEml' => $storeRawEml,
            'attachmentMode' => $mode,
            'allowedExtensions' => $allowedExt,
            'deniedExtensions' => $deniedExt,
            'maxMessagesPerHourPerRecipient' => $rateRcpt,
            'maxMessagesPerHourPerSender' => $rateSender,
            'rateLimitAction' => $rateAction,
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function validateBackupsUpdate(array $before, array $input): array
    {
        $tz = array_key_exists('timezone', $input) ? trim((string) $input['timezone']) : (string) $before['timezone'];
        if (!in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('Invalid timezone identifier.');
        }

        $dailyMode = array_key_exists('dailyMode', $input) ? (string) $input['dailyMode'] : (string) $before['dailyMode'];
        $weeklyMode = array_key_exists('weeklyMode', $input) ? (string) $input['weeklyMode'] : (string) $before['weeklyMode'];
        if (!in_array($dailyMode, ['essential', 'full'], true) || !in_array($weeklyMode, ['essential', 'full'], true)) {
            throw new InvalidArgumentException('Backup mode must be essential or full.');
        }

        $localEnabled = array_key_exists('localEnabled', $input)
            ? $this->requireBool($input['localEnabled'], 'localEnabled')
            : (bool) $before['localEnabled'];
        $remoteEnabled = array_key_exists('remoteEnabled', $input)
            ? $this->requireBool($input['remoteEnabled'], 'remoteEnabled')
            : (bool) $before['remoteEnabled'];

        if (!$localEnabled && !$remoteEnabled) {
            throw new InvalidArgumentException('At least local or remote backup destination must remain enabled.');
        }

        // Security boundary: reject arbitrary user remote strings; only allowlisted gdrive_crypt supported
        if (array_key_exists('remoteDestinationId', $input) && (string) $input['remoteDestinationId'] !== 'gdrive_crypt') {
            throw new InvalidArgumentException('Unsupported backup destination ID.');
        }

        return [
            'scheduleEnabled' => array_key_exists('scheduleEnabled', $input)
                ? $this->requireBool($input['scheduleEnabled'], 'scheduleEnabled')
                : (bool) $before['scheduleEnabled'],
            'timezone' => $tz,
            'dailyHour' => array_key_exists('dailyHour', $input)
                ? $this->requireInt($input['dailyHour'], 'dailyHour', 0, 23)
                : (int) $before['dailyHour'],
            'weeklyDay' => array_key_exists('weeklyDay', $input)
                ? $this->requireInt($input['weeklyDay'], 'weeklyDay', 0, 6)
                : (int) $before['weeklyDay'],
            'dailyMode' => $dailyMode,
            'weeklyMode' => $weeklyMode,
            'localEnabled' => $localEnabled,
            'localKeepDaily' => array_key_exists('localKeepDaily', $input)
                ? $this->requireInt($input['localKeepDaily'], 'localKeepDaily', 1, 365)
                : (int) $before['localKeepDaily'],
            'localKeepWeekly' => array_key_exists('localKeepWeekly', $input)
                ? $this->requireInt($input['localKeepWeekly'], 'localKeepWeekly', 0, 104)
                : (int) $before['localKeepWeekly'],
            'localKeepManualFull' => array_key_exists('localKeepManualFull', $input)
                ? $this->requireInt($input['localKeepManualFull'], 'localKeepManualFull', 0, 365)
                : (int) $before['localKeepManualFull'],
            'localKeepManualEssential' => array_key_exists('localKeepManualEssential', $input)
                ? $this->requireInt($input['localKeepManualEssential'], 'localKeepManualEssential', 0, 365)
                : (int) $before['localKeepManualEssential'],
            'remoteEnabled' => $remoteEnabled,
            'remoteDestinationId' => 'gdrive_crypt',
            'remoteKeepDaily' => array_key_exists('remoteKeepDaily', $input)
                ? $this->requireInt($input['remoteKeepDaily'], 'remoteKeepDaily', 1, 365)
                : (int) $before['remoteKeepDaily'],
            'remoteKeepWeekly' => array_key_exists('remoteKeepWeekly', $input)
                ? $this->requireInt($input['remoteKeepWeekly'], 'remoteKeepWeekly', 0, 104)
                : (int) $before['remoteKeepWeekly'],
            'remoteKeepManualFull' => array_key_exists('remoteKeepManualFull', $input)
                ? $this->requireInt($input['remoteKeepManualFull'], 'remoteKeepManualFull', 0, 365)
                : (int) $before['remoteKeepManualFull'],
            'remoteKeepManualEssential' => array_key_exists('remoteKeepManualEssential', $input)
                ? $this->requireInt($input['remoteKeepManualEssential'], 'remoteKeepManualEssential', 0, 365)
                : (int) $before['remoteKeepManualEssential'],
            'uploadRetries' => array_key_exists('uploadRetries', $input)
                ? $this->requireInt($input['uploadRetries'], 'uploadRetries', 0, 10)
                : (int) $before['uploadRetries'],
            'verifyAfterUpload' => array_key_exists('verifyAfterUpload', $input)
                ? $this->requireBool($input['verifyAfterUpload'], 'verifyAfterUpload')
                : (bool) $before['verifyAfterUpload'],
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function validateSpamUpdate(array $before, array $input): array
    {
        $qThresh = array_key_exists('quarantineThreshold', $input)
            ? (float) $input['quarantineThreshold']
            : (float) $before['quarantineThreshold'];
        if (!is_finite($qThresh) || $qThresh < 1.0 || $qThresh > 100.0) {
            throw new InvalidArgumentException('quarantineThreshold must be between 1.0 and 100.0.');
        }

        $rThresh = array_key_exists('rejectThreshold', $input)
            ? (float) $input['rejectThreshold']
            : (float) $before['rejectThreshold'];
        if (!is_finite($rThresh) || $rThresh < max($qThresh + 1.0, 5.0) || $rThresh > 200.0) {
            throw new InvalidArgumentException('rejectThreshold must exceed quarantineThreshold (max 200.0).');
        }

        return [
            'enabled' => array_key_exists('enabled', $input) ? $this->requireBool($input['enabled'], 'enabled') : (bool) $before['enabled'],
            'defaultAction' => 'quarantine',
            'preserveOtpQuarantine' => array_key_exists('preserveOtpQuarantine', $input)
                ? $this->requireBool($input['preserveOtpQuarantine'], 'preserveOtpQuarantine')
                : (bool) $before['preserveOtpQuarantine'],
            'quarantineThreshold' => round($qThresh, 2),
            'optInSmtpReject' => array_key_exists('optInSmtpReject', $input)
                ? $this->requireBool($input['optInSmtpReject'], 'optInSmtpReject')
                : (bool) $before['optInSmtpReject'],
            'rejectThreshold' => round($rThresh, 2),
            'rspamdEnabled' => array_key_exists('rspamdEnabled', $input)
                ? $this->requireBool($input['rspamdEnabled'], 'rspamdEnabled')
                : (bool) $before['rspamdEnabled'],
            'trustBoundaryHeaders' => array_key_exists('trustBoundaryHeaders', $input)
                ? $this->requireBool($input['trustBoundaryHeaders'], 'trustBoundaryHeaders')
                : (bool) $before['trustBoundaryHeaders'],
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function validateRetentionUpdate(array $before, array $input): array
    {
        $valid = ['10m', '1h', '24h', '7d', 'never'];
        $enabled = array_key_exists('enabledTtlPresets', $input)
            ? (is_array($input['enabledTtlPresets']) ? array_values(array_intersect($valid, array_map('strval', $input['enabledTtlPresets']))) : [])
            : $before['enabledTtlPresets'];

        if ($enabled === []) {
            throw new InvalidArgumentException('At least one TTL preset must remain enabled.');
        }

        $defaultTtl = array_key_exists('defaultTtlPreset', $input)
            ? TtlPreset::fromInput((string) $input['defaultTtlPreset'])->value
            : (string) $before['defaultTtlPreset'];

        if (!in_array($defaultTtl, $enabled, true)) {
            throw new InvalidArgumentException('defaultTtlPreset must be included in enabledTtlPresets.');
        }

        $extraReserved = $before['extraReservedLocalParts'];
        if (array_key_exists('extraReservedLocalParts', $input)) {
            $rawList = is_string($input['extraReservedLocalParts'])
                ? preg_split('/[\s,;]+/', $input['extraReservedLocalParts']) ?: []
                : (is_array($input['extraReservedLocalParts']) ? $input['extraReservedLocalParts'] : throw new InvalidArgumentException('Invalid extraReservedLocalParts.'));
            $extraReserved = [];
            foreach ($rawList as $item) {
                $clean = strtolower(trim((string) $item));
                if ($clean === '') {
                    continue;
                }
                if (preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $clean) !== 1) {
                    throw new InvalidArgumentException(sprintf('Invalid reserved local-part "%s".', $clean));
                }
                $extraReserved[] = $clean;
            }
            $extraReserved = array_values(array_unique($extraReserved));
        }

        return [
            'defaultTtlPreset' => $defaultTtl,
            'enabledTtlPresets' => $enabled,
            'allowRandomAddresses' => array_key_exists('allowRandomAddresses', $input)
                ? $this->requireBool($input['allowRandomAddresses'], 'allowRandomAddresses')
                : (bool) $before['allowRandomAddresses'],
            'randomLocalPartLength' => array_key_exists('randomLocalPartLength', $input)
                ? $this->requireInt($input['randomLocalPartLength'], 'randomLocalPartLength', 6, 24)
                : (int) $before['randomLocalPartLength'],
            'maxActiveAddresses' => array_key_exists('maxActiveAddresses', $input)
                ? $this->requireInt($input['maxActiveAddresses'], 'maxActiveAddresses', 0, 10000)
                : (int) $before['maxActiveAddresses'],
            'extraReservedLocalParts' => $extraReserved,
            'expiredMessageRetentionDays' => array_key_exists('expiredMessageRetentionDays', $input)
                ? $this->requireInt($input['expiredMessageRetentionDays'], 'expiredMessageRetentionDays', 0, 3650)
                : (int) $before['expiredMessageRetentionDays'],
            'deletedAddressArchiveDays' => array_key_exists('deletedAddressArchiveDays', $input)
                ? $this->requireInt($input['deletedAddressArchiveDays'], 'deletedAddressArchiveDays', 0, 3650)
                : (int) $before['deletedAddressArchiveDays'],
            'spamRetentionDays' => array_key_exists('spamRetentionDays', $input)
                ? $this->requireInt($input['spamRetentionDays'], 'spamRetentionDays', 1, 3650)
                : (int) $before['spamRetentionDays'],
            'protectPinnedAlways' => true,
        ];
    }

    private function requireInt(mixed $value, string $field, int $min, int $max): int
    {
        if (is_bool($value) || (!is_int($value) && !(is_string($value) && ctype_digit(trim($value))))) {
            throw new InvalidArgumentException(sprintf('Field "%s" must be an integer.', $field));
        }
        $int = (int) $value;
        if ($int < $min || $int > $max) {
            throw new InvalidArgumentException(sprintf('Field "%s" must be between %d and %d.', $field, $min, $max));
        }
        return $int;
    }

    private function requireBool(mixed $value, string $field): bool
    {
        if (!is_bool($value)) {
            throw new InvalidArgumentException(sprintf('Field "%s" must be a boolean.', $field));
        }
        return $value;
    }

    /**
     * @return list<string>
     */
    private function parseExtensionInput(mixed $input): array
    {
        $items = is_string($input)
            ? (preg_split('/[\s,;]+/', $input) ?: [])
            : (is_array($input) ? $input : throw new InvalidArgumentException('Extensions must be an array or comma-separated string.'));

        return $this->normalizeExtensions($items);
    }

    /**
     * @param array<int, mixed> $items
     * @return list<string>
     */
    private function normalizeExtensions(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $clean = ltrim(strtolower(trim((string) $item)), '.');
            if ($clean === '') {
                continue;
            }
            if (preg_match('/^[a-z0-9]{1,16}$/', $clean) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid file extension "%s".', $clean));
            }
            $out[] = $clean;
        }
        return array_values(array_unique($out));
    }
}
