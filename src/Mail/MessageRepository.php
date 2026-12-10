<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

use LunvexMail\Address\AddressValidator;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\StorageMetricsService;
use LunvexMail\Storage\StorageQuotaService;
use PDO;

/**
 * Owner-scoped repository for inbox queries, message actions, attachments, and diagnostics.
 */
final class MessageRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array{
     *   addressId?: int|null,
     *   collectionId?: int|null,
     *   uncategorizedOnly?: bool,
     *   sort?: string|null,
     *   category?: string|null,
     *   codesOnly?: bool,
     *   unreadOnly?: bool,
     *   pinnedOnly?: bool,
     *   attachmentsOnly?: bool,
     *   spamOnly?: bool,
     *   search?: string|null,
     *   page?: int,
     *   perPage?: int
     * } $filters
     * @return array{
     *   items: list<array<string, mixed>>,
     *   total: int,
     *   page: int,
     *   perPage: int,
     *   totalPages: int,
     *   scopeTotal: int,
     *   codesTotal: int,
     *   unreadTotal: int,
     *   pinnedTotal: int,
     *   spamTotal: int,
     *   latestOtp: array<string, mixed>|null
     * }
     */
    public function listMessages(int $ownerId, array $filters = []): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['perPage'] ?? 30)));
        $offset = ($page - 1) * $perPage;
        $sortDir = strtolower((string) ($filters['sort'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';

        $scopeWhere = ['m.owner_id = :owner_id'];
        $scopeParams = ['owner_id' => $ownerId];

        $addressId = $filters['addressId'] ?? null;
        $collectionId = $filters['collectionId'] ?? null;
        $uncategorizedOnly = !empty($filters['uncategorizedOnly']);
        $domainFilter = null;
        if (isset($filters['domain']) && is_string($filters['domain']) && trim($filters['domain']) !== '') {
            try {
                $domainFilter = AddressValidator::normalizeDomain($filters['domain']);
            } catch (\Throwable) {
                $domainFilter = '__invalid_domain__';
            }
        }

        if (is_int($addressId) && $addressId > 0) {
            $scopeWhere[] = 'm.address_id = :address_id';
            $scopeParams['address_id'] = $addressId;
        } elseif ($uncategorizedOnly) {
            $scopeWhere[] = 'a.collection_id IS NULL';
        } elseif (is_int($collectionId) && $collectionId > 0) {
            $scopeWhere[] = 'a.collection_id = :collection_id';
            $scopeParams['collection_id'] = $collectionId;
        }
        if ($domainFilter !== null) {
            $scopeWhere[] = 'd.domain = :domain_filter';
            $scopeParams['domain_filter'] = $domainFilter;
        }

        $where = $scopeWhere;
        $params = $scopeParams;
        $spamOnly = !empty($filters['spamOnly']);
        $where[] = $spamOnly ? 'm.is_spam = 1' : 'm.is_spam = 0';

        $category = $filters['category'] ?? null;
        $validCategories = [
            MessageClassifier::CATEGORY_OTP,
            MessageClassifier::CATEGORY_ACCOUNT,
            MessageClassifier::CATEGORY_ORDERS,
            MessageClassifier::CATEGORY_NOTIFICATIONS,
            MessageClassifier::CATEGORY_OTHER,
        ];
        if (is_string($category) && in_array($category, $validCategories, true)) {
            $where[] = 'm.category = :category';
            $params['category'] = $category;
        }

        if (!empty($filters['codesOnly'])) {
            $where[] = 'm.otp_code IS NOT NULL';
        }
        if (!empty($filters['unreadOnly'])) {
            $where[] = 'm.is_read = 0';
        }
        if (!empty($filters['pinnedOnly'])) {
            $where[] = 'm.is_pinned = 1';
        }
        if (!empty($filters['attachmentsOnly'])) {
            $where[] = 'm.has_attachments = 1';
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . $this->escapeLike($search) . '%';
            $where[] = '(m.subject LIKE :q1 ESCAPE \'\\\\\' OR m.sender_name LIKE :q2 ESCAPE \'\\\\\' OR m.sender_address LIKE :q3 ESCAPE \'\\\\\' OR m.envelope_recipient LIKE :q4 ESCAPE \'\\\\\' OR m.snippet LIKE :q5 ESCAPE \'\\\\\' OR m.otp_code LIKE :q6 ESCAPE \'\\\\\')';
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
            $params['q5'] = $like;
            $params['q6'] = $like;
        }

        $whereSql = implode(' AND ', $where);
        $scopeSql = implode(' AND ', $scopeWhere);

        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*)
             FROM messages m
             INNER JOIN mail_addresses a ON a.id = m.address_id
             INNER JOIN mail_domains d ON d.id = a.domain_id
             WHERE {$whereSql}"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $perPage));

        $listSql = "SELECT m.id, m.address_id, m.envelope_recipient, m.sender_address, m.sender_name,
                           m.subject, m.snippet, m.otp_code, m.otp_context, m.category,
                           m.is_read, m.is_pinned, m.is_spam, m.spam_score, m.spam_source, m.spam_reason, m.spam_manual_override,
                           m.has_attachments, m.received_at,
                           a.collection_id,
                           d.domain AS address_domain,
                           ac.name AS collection_name,
                           (SELECT COUNT(*) FROM message_attachments ma WHERE ma.message_id = m.id) AS attachment_count
                    FROM messages m
                    INNER JOIN mail_addresses a ON a.id = m.address_id
                    INNER JOIN mail_domains d ON d.id = a.domain_id
                    LEFT JOIN address_collections ac ON ac.id = a.collection_id AND ac.owner_id = a.owner_id
                    WHERE {$whereSql}
                    ORDER BY m.received_at {$sortDir}, m.id {$sortDir}
                    LIMIT {$perPage} OFFSET {$offset}";

        $listStmt = $this->pdo->prepare($listSql);
        $listStmt->execute($params);
        $items = array_map([$this, 'formatListRow'], $listStmt->fetchAll());

        // Scope summary counters across all non-search messages in current scope
        $statsStmt = $this->pdo->prepare(
            "SELECT
                SUM(CASE WHEN m.is_spam = 0 THEN 1 ELSE 0 END) AS scope_total,
                SUM(CASE WHEN m.otp_code IS NOT NULL AND m.is_spam = 0 THEN 1 ELSE 0 END) AS codes_total,
                SUM(CASE WHEN m.is_read = 0 AND m.is_spam = 0 THEN 1 ELSE 0 END) AS unread_total,
                SUM(CASE WHEN m.is_pinned = 1 AND m.is_spam = 0 THEN 1 ELSE 0 END) AS pinned_total,
                SUM(CASE WHEN m.is_spam = 1 THEN 1 ELSE 0 END) AS spam_total
             FROM messages m
             INNER JOIN mail_addresses a ON a.id = m.address_id
             INNER JOIN mail_domains d ON d.id = a.domain_id
             WHERE {$scopeSql}"
        );
        $statsStmt->execute($scopeParams);
        $stats = $statsStmt->fetch() ?: [];

        $latestOtp = $spamOnly
            ? null
            : $this->findLatestUnreadOtp(
                $ownerId,
                is_int($addressId) && $addressId > 0 ? $addressId : null,
                is_int($collectionId) && $collectionId > 0 ? $collectionId : null,
                $uncategorizedOnly,
                $domainFilter
            );

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => $totalPages,
            'scopeTotal' => (int) ($stats['scope_total'] ?? 0),
            'codesTotal' => (int) ($stats['codes_total'] ?? 0),
            'unreadTotal' => (int) ($stats['unread_total'] ?? 0),
            'pinnedTotal' => (int) ($stats['pinned_total'] ?? 0),
            'spamTotal' => (int) ($stats['spam_total'] ?? 0),
            'latestOtp' => $latestOtp,
        ];
    }

    /**
     * Returns full message details strictly scoped to $ownerId without mutating is_read.
     *
     * @return array<string, mixed>|null
     */
    public function getMessage(int $ownerId, int $messageId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT m.*, a.status AS address_status, a.expires_at AS address_expires_at,
                    a.collection_id, ac.name AS collection_name, d.domain AS address_domain
             FROM messages m
             INNER JOIN mail_addresses a ON a.id = m.address_id
             INNER JOIN mail_domains d ON d.id = a.domain_id
             LEFT JOIN address_collections ac ON ac.id = a.collection_id AND ac.owner_id = a.owner_id
             WHERE m.id = :id AND m.owner_id = :owner_id
             LIMIT 1'
        );
        $stmt->execute(['id' => $messageId, 'owner_id' => $ownerId]);
        $row = $stmt->fetch();

        if (!is_array($row)) {
            return null;
        }

        $attStmt = $this->pdo->prepare(
            'SELECT id, original_filename, mime_type, size_bytes, content_id, is_inline, is_safe_inline_image
             FROM message_attachments
             WHERE message_id = :msg_id
             ORDER BY id ASC'
        );
        $attStmt->execute(['msg_id' => $messageId]);
        $attachments = [];
        foreach ($attStmt->fetchAll() as $att) {
            $attachments[] = [
                'id' => (int) $att['id'],
                'filename' => (string) $att['original_filename'],
                'mimeType' => (string) $att['mime_type'],
                'sizeBytes' => (int) $att['size_bytes'],
                'contentId' => $att['content_id'] !== null ? (string) $att['content_id'] : null,
                'isInline' => (int) $att['is_inline'] === 1,
                'isSafeInlineImage' => (int) $att['is_safe_inline_image'] === 1,
            ];
        }

        $warnings = [];
        if ($row['attachment_warnings'] !== null && $row['attachment_warnings'] !== '') {
            $decoded = json_decode((string) $row['attachment_warnings'], true);
            if (is_array($decoded)) {
                $warnings = array_values(array_map('strval', $decoded));
            }
        }

        return [
            'id' => (int) $row['id'],
            'addressId' => (int) $row['address_id'],
            'collectionId' => isset($row['collection_id']) && $row['collection_id'] !== null ? (int) $row['collection_id'] : null,
            'collectionName' => isset($row['collection_name']) && $row['collection_name'] !== null ? (string) $row['collection_name'] : null,
            'domain' => isset($row['address_domain']) ? (string) $row['address_domain'] : null,
            'envelopeRecipient' => (string) $row['envelope_recipient'],
            'envelopeSender' => (string) $row['envelope_sender'],
            'senderAddress' => (string) $row['sender_address'],
            'senderName' => (string) $row['sender_name'],
            'headerTo' => $row['header_to'] !== null ? (string) $row['header_to'] : null,
            'headerCc' => $row['header_cc'] !== null ? (string) $row['header_cc'] : null,
            'messageIdHeader' => $row['message_id_header'] !== null ? (string) $row['message_id_header'] : null,
            'subject' => (string) $row['subject'],
            'snippet' => (string) $row['snippet'],
            'textBody' => $row['text_body'] !== null ? (string) $row['text_body'] : null,
            'htmlSanitized' => $row['html_sanitized'] !== null ? (string) $row['html_sanitized'] : null,
            'hasRemoteResourcesBlocked' => (int) $row['has_remote_resources_blocked'] === 1,
            'rawHeaders' => (string) ($row['raw_headers'] ?? ''),
            'hasRawEml' => $row['raw_eml_key'] !== null,
            'rawEmlSize' => (int) $row['raw_eml_size'],
            'otpCode' => $row['otp_code'] !== null ? (string) $row['otp_code'] : null,
            'otpContext' => $row['otp_context'] !== null ? (string) $row['otp_context'] : null,
            'category' => (string) $row['category'],
            'isRead' => (int) $row['is_read'] === 1,
            'isPinned' => (int) $row['is_pinned'] === 1,
            'isSpam' => (int) ($row['is_spam'] ?? 0) === 1,
            'spamScore' => isset($row['spam_score']) && $row['spam_score'] !== null ? (float) $row['spam_score'] : null,
            'spamSource' => $row['spam_source'] !== null ? (string) $row['spam_source'] : null,
            'spamReason' => $row['spam_reason'] !== null ? (string) $row['spam_reason'] : null,
            'spamManualOverride' => $row['spam_manual_override'] !== null ? (string) $row['spam_manual_override'] : null,
            'authResults' => is_string($row['auth_results_json'] ?? null) ? json_decode((string) $row['auth_results_json'], true) : null,
            'hasAttachments' => (int) $row['has_attachments'] === 1,
            'attachmentWarnings' => $warnings,
            'attachments' => $attachments,
            'sentAtUtc' => $row['sent_at'] !== null ? str_replace(' ', 'T', (string) $row['sent_at']) . 'Z' : null,
            'receivedAtUtc' => $this->formatUtcMicro((string) $row['received_at']),
            'addressExpired' => $row['address_expires_at'] !== null && (string) $row['address_expires_at'] <= gmdate('Y-m-d H:i:s'),
            'addressStatus' => (string) $row['address_status'],
        ];
    }

    public function setRead(int $ownerId, int $messageId, bool $isRead): bool
    {
        $stmt = $this->pdo->prepare('UPDATE messages SET is_read = :is_read WHERE id = :id AND owner_id = :owner_id');
        $stmt->execute(['is_read' => $isRead ? 1 : 0, 'id' => $messageId, 'owner_id' => $ownerId]);

        $check = $this->pdo->prepare('SELECT 1 FROM messages WHERE id = :id AND owner_id = :owner_id LIMIT 1');
        $check->execute(['id' => $messageId, 'owner_id' => $ownerId]);
        return $check->fetchColumn() !== false;
    }

    public function setPinned(int $ownerId, int $messageId, bool $isPinned): ?array
    {
        $stmt = $this->pdo->prepare('UPDATE messages SET is_pinned = :is_pinned WHERE id = :id AND owner_id = :owner_id');
        $stmt->execute(['is_pinned' => $isPinned ? 1 : 0, 'id' => $messageId, 'owner_id' => $ownerId]);

        $msg = $this->getMessage($ownerId, $messageId);
        if ($msg === null) {
            return null;
        }

        $willExpireCleanup = !$isPinned && ($msg['addressExpired'] || $msg['addressStatus'] === 'deleted');

        return [
            'message' => $msg,
            'subjectToCleanupWarning' => $willExpireCleanup,
        ];
    }

    /**
     * Marks a message manually as Spam or rescues it back to Inbox ('not_spam' override).
     *
     * @return array<string, mixed>|null
     */
    public function setSpam(int $ownerId, int $messageId, bool $isSpam): ?array
    {
        $stmt = $this->pdo->prepare(
            'UPDATE messages
             SET is_spam = :is_spam,
                 spam_manual_override = :override,
                 spam_source = \'manual\',
                 spam_reason = :reason
             WHERE id = :id AND owner_id = :owner_id'
        );
        $stmt->execute([
            'is_spam' => $isSpam ? 1 : 0,
            'override' => $isSpam ? 'spam' : 'not_spam',
            'reason' => $isSpam ? 'Marked as spam manually' : 'Marked as not spam manually (restored to Inbox)',
            'id' => $messageId,
            'owner_id' => $ownerId,
        ]);

        return $this->getMessage($ownerId, $messageId);
    }

    /**
     * Deletes a single message owned by $ownerId and returns storage keys to unlink.
     *
     * @return list<string>|null null if message does not exist for owner
     */
    public function deleteMessage(int $ownerId, int $messageId): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $msgStmt = $this->pdo->prepare('SELECT raw_eml_key, raw_eml_size FROM messages WHERE id = :id AND owner_id = :owner_id LIMIT 1 FOR UPDATE');
            $msgStmt->execute(['id' => $messageId, 'owner_id' => $ownerId]);
            $msg = $msgStmt->fetch();
            if (!is_array($msg)) {
                $this->pdo->rollBack();
                return null;
            }

            $keys = [];
            $freedBytes = 0;
            if ($msg['raw_eml_key'] !== null) {
                $keys[] = (string) $msg['raw_eml_key'];
                $freedBytes += max(0, (int) $msg['raw_eml_size']);
            }

            $attStmt = $this->pdo->prepare('SELECT storage_key, size_bytes FROM message_attachments WHERE message_id = :id');
            $attStmt->execute(['id' => $messageId]);
            foreach ($attStmt->fetchAll() as $attRow) {
                $keys[] = (string) $attRow['storage_key'];
                $freedBytes += max(0, (int) $attRow['size_bytes']);
            }

            $del = $this->pdo->prepare('DELETE FROM messages WHERE id = :id AND owner_id = :owner_id');
            $del->execute(['id' => $messageId, 'owner_id' => $ownerId]);

            (new StorageQuotaService($this->pdo, ''))->subtractCommittedBytes($freedBytes, $ownerId);

            $this->pdo->commit();
            return $keys;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getOwnedAttachment(int $ownerId, int $attachmentId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ma.id, ma.message_id, ma.storage_key, ma.original_filename, ma.mime_type,
                    ma.size_bytes, ma.is_inline, ma.is_safe_inline_image
             FROM message_attachments ma
             INNER JOIN messages m ON m.id = ma.message_id
             WHERE ma.id = :att_id AND m.owner_id = :owner_id
             LIMIT 1'
        );
        $stmt->execute(['att_id' => $attachmentId, 'owner_id' => $ownerId]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array{id: int, raw_eml_key: string, subject: string}|null
     */
    public function getOwnedRawEmlMeta(int $ownerId, int $messageId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, raw_eml_key, subject FROM messages WHERE id = :id AND owner_id = :owner_id AND raw_eml_key IS NOT NULL LIMIT 1'
        );
        $stmt->execute(['id' => $messageId, 'owner_id' => $ownerId]);
        $row = $stmt->fetch();

        return is_array($row)
            ? ['id' => (int) $row['id'], 'raw_eml_key' => (string) $row['raw_eml_key'], 'subject' => (string) $row['subject']]
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSystemStatus(
        int $ownerId,
        FileStorage $storage,
        ?PolicyService $policyService = null,
        ?StorageMetricsService $metricsService = null,
        ?int $explicitOwnerQuotaBytes = null,
        ?int $explicitOwnerMaxActiveAddresses = null,
    ): array {
        $usedBytes = $metricsService !== null
            ? $metricsService->getOwnerUsedBytes($this->pdo, $ownerId)
            : $this->computeOwnerLogicalBytes($ownerId);

        $warningPct = 80;
        $criticalPct = 95;
        $maxBytes = $storage->getMaxStorageBytes();
        $defaultUserQuota = 0;
        $maxActiveLimit = 0;
        $userRole = 'owner';
        $userQuotaCol = null;
        $userMaxAddrCol = null;
        try {
            $ownerStmt = $this->pdo->prepare('SELECT role, quota_bytes, max_active_addresses FROM owners WHERE id = :id LIMIT 1');
            $ownerStmt->execute(['id' => $ownerId]);
            $ownerRow = $ownerStmt->fetch();
            if (is_array($ownerRow)) {
                $userRole = (string) ($ownerRow['role'] ?? 'owner');
                $userQuotaCol = $ownerRow['quota_bytes'] !== null ? (int) $ownerRow['quota_bytes'] : null;
                $userMaxAddrCol = $ownerRow['max_active_addresses'] !== null ? (int) $ownerRow['max_active_addresses'] : null;
            }
        } catch (\Throwable) {
            // Tolerate pre-006
        }

        if ($policyService !== null) {
            $policy = $policyService->getEffectivePolicy();
            $storagePol = is_array($policy['storage'] ?? null) ? $policy['storage'] : [];
            $retPol = is_array($policy['retention'] ?? null) ? $policy['retention'] : [];
            if (isset($storagePol['quotaBytes']) && is_int($storagePol['quotaBytes']) && $storagePol['quotaBytes'] > 0) {
                $maxBytes = $storagePol['quotaBytes'];
            }
            $defaultUserQuota = max(0, (int) ($storagePol['defaultUserQuotaBytes'] ?? 0));
            $maxActiveLimit = max(0, (int) ($retPol['maxActiveAddresses'] ?? 0));
            if (isset($storagePol['warningThresholdPercent']) && is_int($storagePol['warningThresholdPercent'])) {
                $warningPct = $storagePol['warningThresholdPercent'];
            }
            if (isset($storagePol['criticalThresholdPercent']) && is_int($storagePol['criticalThresholdPercent'])) {
                $criticalPct = $storagePol['criticalThresholdPercent'];
            }
        }

        if ($explicitOwnerQuotaBytes !== null && $explicitOwnerQuotaBytes > 0) {
            $maxBytes = $maxBytes > 0 ? min($maxBytes, $explicitOwnerQuotaBytes) : $explicitOwnerQuotaBytes;
        } elseif ($userQuotaCol !== null && $userQuotaCol > 0) {
            $maxBytes = $maxBytes > 0 ? min($maxBytes, $userQuotaCol) : $userQuotaCol;
        } elseif ($userRole === 'user' && $defaultUserQuota > 0) {
            $maxBytes = $maxBytes > 0 ? min($maxBytes, $defaultUserQuota) : $defaultUserQuota;
        }

        if ($explicitOwnerMaxActiveAddresses !== null && $explicitOwnerMaxActiveAddresses > 0) {
            $maxActiveLimit = $explicitOwnerMaxActiveAddresses;
        } elseif ($userMaxAddrCol !== null && $userMaxAddrCol > 0) {
            $maxActiveLimit = $userMaxAddrCol;
        }

        $usagePct = $maxBytes > 0 ? round(($usedBytes / $maxBytes) * 100, 2) : 0.0;
        $quotaStatus = 'ok';
        if ($maxBytes > 0 && $usedBytes >= $maxBytes) {
            $quotaStatus = 'exceeded';
        } elseif ($usagePct >= $criticalPct) {
            $quotaStatus = 'critical';
        } elseif ($usagePct >= $warningPct) {
            $quotaStatus = 'warning';
        }

        $addrStats = $this->pdo->prepare(
            'SELECT
                COUNT(*) AS total_addresses,
                SUM(CASE WHEN status = \'active\' AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()) THEN 1 ELSE 0 END) AS active_addresses
             FROM mail_addresses WHERE owner_id = :owner_id AND status <> \'deleted\''
        );
        $addrStats->execute(['owner_id' => $ownerId]);
        $a = $addrStats->fetch() ?: [];

        $msgStats = $this->pdo->prepare(
            'SELECT COUNT(*) AS total_messages,
                    SUM(CASE WHEN is_pinned = 1 THEN 1 ELSE 0 END) AS pinned_messages,
                    SUM(CASE WHEN is_spam = 1 THEN 1 ELSE 0 END) AS spam_messages,
                    MAX(received_at) AS last_received_at
             FROM messages WHERE owner_id = :owner_id'
        );
        $msgStats->execute(['owner_id' => $ownerId]);
        $m = $msgStats->fetch() ?: [];

        return [
            'storageUsedBytes' => $usedBytes,
            'storageLimitBytes' => $maxBytes,
            'storageWarningThresholdPercent' => $warningPct,
            'storageCriticalThresholdPercent' => $criticalPct,
            'storageUsagePercent' => $usagePct,
            'storageQuotaStatus' => $quotaStatus,
            'storageQuotaNearLimit' => $usagePct >= $warningPct,
            'storageQuotaExceeded' => $maxBytes > 0 ? $usedBytes >= $maxBytes : false,
            'maxActiveAddresses' => $maxActiveLimit,
            'totalAddresses' => (int) ($a['total_addresses'] ?? 0),
            'activeAddresses' => (int) ($a['active_addresses'] ?? 0),
            'totalMessages' => (int) ($m['total_messages'] ?? 0),
            'pinnedMessages' => (int) ($m['pinned_messages'] ?? 0),
            'spamMessages' => (int) ($m['spam_messages'] ?? 0),
            'lastReceivedAtUtc' => $m['last_received_at'] !== null ? $this->formatUtcMicro((string) $m['last_received_at']) : null,
        ];
    }

    private function computeOwnerLogicalBytes(int $ownerId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                COALESCE((SELECT SUM(CASE WHEN raw_eml_key IS NOT NULL THEN raw_eml_size ELSE 0 END) FROM messages WHERE owner_id = :oid1), 0)
                + COALESCE((SELECT SUM(ma.size_bytes) FROM message_attachments ma INNER JOIN messages m ON m.id = ma.message_id WHERE m.owner_id = :oid2), 0)'
        );
        $stmt->execute(['oid1' => $ownerId, 'oid2' => $ownerId]);
        return max(0, (int) $stmt->fetchColumn());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findLatestUnreadOtp(
        int $ownerId,
        ?int $addressId,
        ?int $collectionId = null,
        bool $uncategorizedOnly = false,
        ?string $domain = null,
    ): ?array {
        $sql = 'SELECT m.id, m.address_id, m.envelope_recipient, m.sender_name, m.subject, m.otp_code, m.otp_context, m.received_at
                FROM messages m
                INNER JOIN mail_addresses a ON a.id = m.address_id
                INNER JOIN mail_domains d ON d.id = a.domain_id
                WHERE m.owner_id = :owner_id
                  AND m.is_read = 0
                  AND m.is_spam = 0
                  AND m.otp_code IS NOT NULL';
        $params = ['owner_id' => $ownerId];
        if ($addressId !== null) {
            $sql .= ' AND m.address_id = :address_id';
            $params['address_id'] = $addressId;
        } elseif ($uncategorizedOnly) {
            $sql .= ' AND a.collection_id IS NULL';
        } elseif ($collectionId !== null) {
            $sql .= ' AND a.collection_id = :collection_id';
            $params['collection_id'] = $collectionId;
        }
        if ($domain !== null) {
            $sql .= ' AND d.domain = :domain_filter';
            $params['domain_filter'] = $domain;
        }
        $sql .= ' ORDER BY m.received_at DESC, m.id DESC LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }

        return [
            'messageId' => (int) $row['id'],
            'addressId' => (int) $row['address_id'],
            'envelopeRecipient' => (string) $row['envelope_recipient'],
            'senderName' => (string) $row['sender_name'],
            'subject' => (string) $row['subject'],
            'otpCode' => (string) $row['otp_code'],
            'otpContext' => $row['otp_context'] !== null ? (string) $row['otp_context'] : null,
            'receivedAtUtc' => $this->formatUtcMicro((string) $row['received_at']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatListRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'addressId' => (int) $row['address_id'],
            'collectionId' => isset($row['collection_id']) && $row['collection_id'] !== null ? (int) $row['collection_id'] : null,
            'collectionName' => isset($row['collection_name']) && $row['collection_name'] !== null ? (string) $row['collection_name'] : null,
            'domain' => isset($row['address_domain']) ? (string) $row['address_domain'] : null,
            'envelopeRecipient' => (string) $row['envelope_recipient'],
            'senderAddress' => (string) $row['sender_address'],
            'senderName' => (string) $row['sender_name'],
            'subject' => (string) $row['subject'],
            'snippet' => (string) $row['snippet'],
            'otpCode' => $row['otp_code'] !== null ? (string) $row['otp_code'] : null,
            'otpContext' => $row['otp_context'] !== null ? (string) $row['otp_context'] : null,
            'category' => (string) $row['category'],
            'isRead' => (int) $row['is_read'] === 1,
            'isPinned' => (int) $row['is_pinned'] === 1,
            'isSpam' => (int) ($row['is_spam'] ?? 0) === 1,
            'spamScore' => isset($row['spam_score']) && $row['spam_score'] !== null ? (float) $row['spam_score'] : null,
            'spamSource' => $row['spam_source'] !== null ? (string) $row['spam_source'] : null,
            'spamReason' => $row['spam_reason'] !== null ? (string) $row['spam_reason'] : null,
            'spamManualOverride' => $row['spam_manual_override'] !== null ? (string) $row['spam_manual_override'] : null,
            'hasAttachments' => (int) $row['has_attachments'] === 1,
            'attachmentCount' => (int) $row['attachment_count'],
            'receivedAtUtc' => $this->formatUtcMicro((string) $row['received_at']),
        ];
    }

    private function formatUtcMicro(string $mysqlDt): string
    {
        $base = explode('.', $mysqlDt)[0];
        return str_replace(' ', 'T', $base) . 'Z';
    }

    /**
     * Returns bounded metadata-only non-spam messages with DESC id cursor pagination (zero read-state mutation).
     *
     * @param array{addressId?: int|null, unreadOnly?: bool, afterId?: int|null, limit?: int} $filters
     * @return array{items: list<array<string, mixed>>, nextAfterId: int|null, hasMore: bool, unreadTotal: int}
     */
    public function listMetadataCursorForOwner(int $ownerId, array $filters = []): array
    {
        $limit = min(50, max(1, (int) ($filters['limit'] ?? 20)));
        $where = ['m.owner_id = :owner_id', 'm.is_spam = 0'];
        $params = ['owner_id' => $ownerId];

        if (isset($filters['addressId']) && is_int($filters['addressId']) && $filters['addressId'] > 0) {
            $where[] = 'm.address_id = :address_id';
            $params['address_id'] = $filters['addressId'];
        }
        if (!empty($filters['unreadOnly'])) {
            $where[] = 'm.is_read = 0';
        }
        if (isset($filters['afterId']) && is_int($filters['afterId']) && $filters['afterId'] > 0) {
            $where[] = 'm.id < :after_id';
            $params['after_id'] = $filters['afterId'];
        }

        $fetchLimit = $limit + 1;
        $whereSql = implode(' AND ', $where);
        $sql = "SELECT m.id, m.address_id, m.envelope_recipient, m.sender_address, m.sender_name,
                       m.subject, m.snippet, m.otp_code, m.otp_context, m.category,
                       m.is_read, m.is_pinned, m.has_attachments, m.received_at,
                       a.collection_id, d.domain AS address_domain, ac.name AS collection_name,
                       (SELECT COUNT(*) FROM message_attachments ma WHERE ma.message_id = m.id) AS attachment_count
                FROM messages m
                INNER JOIN mail_addresses a ON a.id = m.address_id
                INNER JOIN mail_domains d ON d.id = a.domain_id
                LEFT JOIN address_collections ac ON ac.id = a.collection_id AND ac.owner_id = a.owner_id
                WHERE {$whereSql}
                ORDER BY m.id DESC
                LIMIT {$fetchLimit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $items = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $items[] = [
                'id' => $id,
                'addressId' => (int) $row['address_id'],
                'collectionId' => isset($row['collection_id']) && $row['collection_id'] !== null ? (int) $row['collection_id'] : null,
                'collectionName' => isset($row['collection_name']) && $row['collection_name'] !== null ? (string) $row['collection_name'] : null,
                'domain' => isset($row['address_domain']) ? (string) $row['address_domain'] : null,
                'envelopeRecipient' => (string) $row['envelope_recipient'],
                'senderAddress' => (string) $row['sender_address'],
                'senderName' => (string) $row['sender_name'],
                'subject' => (string) $row['subject'],
                'snippet' => (string) $row['snippet'],
                'otpCode' => $row['otp_code'] !== null ? (string) $row['otp_code'] : null,
                'category' => (string) $row['category'],
                'isRead' => (int) $row['is_read'] === 1,
                'isPinned' => (int) $row['is_pinned'] === 1,
                'hasAttachments' => (int) $row['has_attachments'] === 1,
                'attachmentCount' => (int) $row['attachment_count'],
                'receivedAtUtc' => $this->formatUtcMicro((string) $row['received_at']),
                'webPath' => '/#mail?msg=' . $id,
            ];
        }

        $unreadStmt = $this->pdo->prepare('SELECT COUNT(*) FROM messages WHERE owner_id = :owner_id AND is_spam = 0 AND is_read = 0');
        $unreadStmt->execute(['owner_id' => $ownerId]);
        $unreadTotal = (int) $unreadStmt->fetchColumn();

        $lastId = $items !== [] ? $items[count($items) - 1]['id'] : null;

        return [
            'items' => $items,
            'nextAfterId' => $hasMore && is_int($lastId) ? $lastId : null,
            'hasMore' => $hasMore,
            'unreadTotal' => $unreadTotal,
        ];
    }

    /**
     * Returns recent OTP verification codes for $ownerId strictly excluding spam/quarantine without marking read.
     *
     * @return list<array<string, mixed>>
     */
    public function listCodesForOwner(int $ownerId, ?int $addressId = null, bool $unreadOnly = false, int $limit = 10): array
    {
        $limit = min(30, max(1, $limit));
        $where = ['m.owner_id = :owner_id', 'm.is_spam = 0', 'm.otp_code IS NOT NULL'];
        $params = ['owner_id' => $ownerId];
        if ($addressId !== null) {
            $where[] = 'm.address_id = :address_id';
            $params['address_id'] = $addressId;
        }
        if ($unreadOnly) {
            $where[] = 'm.is_read = 0';
        }

        $whereSql = implode(' AND ', $where);
        $sql = "SELECT m.id, m.address_id, m.envelope_recipient, m.sender_address, m.sender_name,
                       m.subject, m.otp_code, m.otp_context, m.is_read, m.received_at,
                       a.collection_id, d.domain AS address_domain, ac.name AS collection_name
                FROM messages m
                INNER JOIN mail_addresses a ON a.id = m.address_id
                INNER JOIN mail_domains d ON d.id = a.domain_id
                LEFT JOIN address_collections ac ON ac.id = a.collection_id AND ac.owner_id = a.owner_id
                WHERE {$whereSql}
                ORDER BY m.received_at DESC, m.id DESC
                LIMIT {$limit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $id = (int) $row['id'];
            $out[] = [
                'messageId' => $id,
                'addressId' => (int) $row['address_id'],
                'collectionId' => isset($row['collection_id']) && $row['collection_id'] !== null ? (int) $row['collection_id'] : null,
                'collectionName' => isset($row['collection_name']) && $row['collection_name'] !== null ? (string) $row['collection_name'] : null,
                'domain' => isset($row['address_domain']) ? (string) $row['address_domain'] : null,
                'envelopeRecipient' => (string) $row['envelope_recipient'],
                'senderAddress' => (string) $row['sender_address'],
                'senderName' => (string) $row['sender_name'],
                'subject' => (string) $row['subject'],
                'otpCode' => (string) $row['otp_code'],
                'otpContext' => $row['otp_context'] !== null ? (string) $row['otp_context'] : null,
                'isRead' => (int) $row['is_read'] === 1,
                'receivedAtUtc' => $this->formatUtcMicro((string) $row['received_at']),
                'webPath' => '/#mail?msg=' . $id,
            ];
        }

        return $out;
    }

    /**
     * Incremental non-spam metadata stream for extension polling.
     * Baseline ($sinceMsgId === null) returns current maxId without replaying historical events.
     *
     * @return array{
     *   baseline: bool,
     *   resyncRequired: bool,
     *   cursorId: int,
     *   hasMore: bool,
     *   unreadCount: int,
     *   latestOtp: array<string, mixed>|null,
     *   events: list<array<string, mixed>>
     * }
     */
    public function listEventsForOwner(int $ownerId, ?int $sinceMsgId, int $limit = 25): array
    {
        $limit = min(50, max(1, $limit));

        $boundsStmt = $this->pdo->prepare(
            'SELECT COALESCE(MAX(id), 0) AS max_id,
                    COALESCE(MIN(id), 0) AS min_id,
                    COALESCE(SUM(CASE WHEN is_read = 0 AND is_spam = 0 THEN 1 ELSE 0 END), 0) AS unread_count
             FROM messages
             WHERE owner_id = :owner_id AND is_spam = 0'
        );
        $boundsStmt->execute(['owner_id' => $ownerId]);
        $bounds = $boundsStmt->fetch() ?: [];
        $maxId = (int) ($bounds['max_id'] ?? 0);
        $unreadCount = (int) ($bounds['unread_count'] ?? 0);
        $latestOtp = $this->findLatestUnreadOtp($ownerId, null);

        if ($sinceMsgId === null) {
            return [
                'baseline' => true,
                'resyncRequired' => false,
                'cursorId' => $maxId,
                'hasMore' => false,
                'unreadCount' => $unreadCount,
                'latestOtp' => $latestOtp,
                'events' => [],
            ];
        }

        // If DB was restored/rolled back or truncated past caller's last cursor, request explicit resync
        if ($sinceMsgId > $maxId) {
            return [
                'baseline' => true,
                'resyncRequired' => true,
                'cursorId' => $maxId,
                'hasMore' => false,
                'unreadCount' => $unreadCount,
                'latestOtp' => $latestOtp,
                'events' => [],
            ];
        }

        $fetchLimit = $limit + 1;
        $stmt = $this->pdo->prepare(
            "SELECT m.id, m.address_id, m.envelope_recipient, m.sender_address, m.sender_name,
                    m.subject, m.otp_code, m.category, m.is_read, m.received_at,
                    d.domain AS address_domain
             FROM messages m
             INNER JOIN mail_addresses a ON a.id = m.address_id
             INNER JOIN mail_domains d ON d.id = a.domain_id
             WHERE m.owner_id = :owner_id
               AND m.is_spam = 0
               AND m.id > :since_id
             ORDER BY m.id ASC
             LIMIT {$fetchLimit}"
        );
        $stmt->execute(['owner_id' => $ownerId, 'since_id' => $sinceMsgId]);
        $rows = $stmt->fetchAll();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $events = [];
        $lastId = $sinceMsgId;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $lastId = $id;
            $events[] = [
                'eventId' => 'msg_' . $id,
                'type' => 'message.received',
                'messageId' => $id,
                'addressId' => (int) $row['address_id'],
                'domain' => (string) $row['address_domain'],
                'envelopeRecipient' => (string) $row['envelope_recipient'],
                'senderAddress' => (string) $row['sender_address'],
                'senderName' => (string) $row['sender_name'],
                'subject' => (string) $row['subject'],
                'category' => (string) $row['category'],
                'hasOtp' => $row['otp_code'] !== null,
                'otpCode' => $row['otp_code'] !== null ? (string) $row['otp_code'] : null,
                'isRead' => (int) $row['is_read'] === 1,
                'receivedAtUtc' => $this->formatUtcMicro((string) $row['received_at']),
                'webPath' => '/#mail?msg=' . $id,
            ];
        }

        return [
            'baseline' => false,
            'resyncRequired' => false,
            'cursorId' => $lastId,
            'hasMore' => $hasMore,
            'unreadCount' => $unreadCount,
            'latestOtp' => $latestOtp,
            'events' => $events,
        ];
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
