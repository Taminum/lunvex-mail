<?php

declare(strict_types=1);

namespace LunvexMail\Migration;

use DateTimeImmutable;
use DateTimeZone;
use LunvexMail\Address\AddressValidator;
use LunvexMail\Address\TtlPreset;
use LunvexMail\Mail\HtmlSanitizerService;
use LunvexMail\Mail\MessageClassifier;
use LunvexMail\Mail\OtpExtractor;
use LunvexMail\Storage\FileStorage;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Validated idempotent importer for neutral 'lunvex-export-v1' migration bundles.
 */
final class ImportService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly FileStorage $storage,
        private readonly HtmlSanitizerService $sanitizer,
        private readonly OtpExtractor $otpExtractor,
        private readonly MessageClassifier $classifier,
    ) {
    }

    /**
     * Validates and optionally imports a neutral export directory containing bundle.json.
     *
     * @return array{
     *   dryRun: bool,
     *   counts: array<string, int>,
     *   errors: list<string>
     * }
     */
    public function import(string $bundleDir, bool $dryRun = true): array
    {
        $realBundleDir = realpath($bundleDir);
        if ($realBundleDir === false || !is_dir($realBundleDir)) {
            throw new RuntimeException(sprintf('Migration bundle directory "%s" does not exist.', $bundleDir));
        }

        $bundlePath = $realBundleDir . DIRECTORY_SEPARATOR . 'bundle.json';
        if (!is_file($bundlePath)) {
            throw new RuntimeException(sprintf('Migration bundle manifest "%s" not found.', $bundlePath));
        }

        $raw = file_get_contents($bundlePath);
        if ($raw === false) {
            throw new RuntimeException('Failed to read bundle.json.');
        }

        $bundle = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($bundle) || ($bundle['format'] ?? '') !== 'lunvex-export-v1') {
            throw new RuntimeException('Invalid bundle format; expected "lunvex-export-v1".');
        }

        $errors = [];
        $counts = [
            'domainsCreated' => 0,
            'addressesCreated' => 0,
            'addressesSkipped' => 0,
            'tombstonesCreated' => 0,
            'messagesCreated' => 0,
            'messagesSkipped' => 0,
            'attachmentsCreated' => 0,
            'filesVerified' => 0,
        ];

        $domains = is_array($bundle['domains'] ?? null) ? $bundle['domains'] : [];
        $addresses = is_array($bundle['addresses'] ?? null) ? $bundle['addresses'] : [];
        $tombstones = is_array($bundle['tombstones'] ?? null) ? $bundle['tombstones'] : [];
        $messages = is_array($bundle['messages'] ?? null) ? $bundle['messages'] : [];

        // Validate domains, addresses, tombstones, and attachment relative paths/hashes first
        $knownAddressSet = [];
        foreach ($addresses as $idx => $addr) {
            if (!is_array($addr) || empty($addr['fullAddress']) || empty($addr['domain']) || empty($addr['localPart'])) {
                $errors[] = sprintf('Address entry #%d is missing required fields.', $idx);
                continue;
            }
            try {
                AddressValidator::normalizeDomain((string) $addr['domain']);
                TtlPreset::fromInput((string) ($addr['ttlPreset'] ?? '24h'));
                $this->parseUtcTimestamp((string) ($addr['createdAtUtc'] ?? ''));
                if (array_key_exists('expiresAtUtc', $addr) && $addr['expiresAtUtc'] !== null) {
                    $this->parseUtcTimestamp((string) $addr['expiresAtUtc']);
                }
                $full = strtolower(trim((string) $addr['fullAddress']));
                $knownAddressSet[$full] = true;
            } catch (Throwable $e) {
                $errors[] = sprintf('Address #%d (%s): %s', $idx, (string) ($addr['fullAddress'] ?? ''), $e->getMessage());
            }
        }

        foreach ($messages as $idx => $msg) {
            if (!is_array($msg) || empty($msg['externalKey']) || empty($msg['recipientAddress'])) {
                $errors[] = sprintf('Message entry #%d is missing externalKey or recipientAddress.', $idx);
                continue;
            }
            $rcpt = strtolower(trim((string) $msg['recipientAddress']));
            if (!isset($knownAddressSet[$rcpt]) && !$this->addressExistsInDb($rcpt)) {
                $errors[] = sprintf('Message #%d references unknown recipient "%s".', $idx, $rcpt);
            }

            if (!empty($msg['rawEmlRelPath'])) {
                $err = $this->validateBundleFile($realBundleDir, (string) $msg['rawEmlRelPath'], $msg['rawEmlSha256'] ?? null, $counts);
                if ($err !== null) {
                    $errors[] = sprintf('Message #%d raw EML: %s', $idx, $err);
                }
            }

            foreach ($msg['attachments'] ?? [] as $attIdx => $att) {
                if (!is_array($att) || empty($att['relPath']) || empty($att['filename'])) {
                    $errors[] = sprintf('Message #%d attachment #%d missing relPath or filename.', $idx, $attIdx);
                    continue;
                }
                $err = $this->validateBundleFile($realBundleDir, (string) $att['relPath'], $att['sha256'] ?? null, $counts);
                if ($err !== null) {
                    $errors[] = sprintf('Message #%d attachment #%d: %s', $idx, $attIdx, $err);
                }
            }
        }

        if ($errors !== [] || $dryRun) {
            if ($errors === [] && $dryRun) {
                // Report projected counts accurately in dry-run
                $counts['addressesCreated'] = count($addresses);
                $counts['tombstonesCreated'] = count($tombstones);
                $counts['messagesCreated'] = count($messages);
            }
            return [
                'dryRun' => $dryRun,
                'counts' => $counts,
                'errors' => $errors,
            ];
        }

        $ownerId = $this->resolveOrCreateOwner($bundle['owner'] ?? null);
        $stagedFiles = [];

        $this->pdo->beginTransaction();
        try {
            $domainIds = [];
            foreach ($domains as $d) {
                $domName = AddressValidator::normalizeDomain((string) $d['domain']);
                $stmt = $this->pdo->prepare('SELECT id FROM mail_domains WHERE domain = :domain LIMIT 1');
                $stmt->execute(['domain' => $domName]);
                $id = $stmt->fetchColumn();
                if ($id === false) {
                    $ins = $this->pdo->prepare(
                        'INSERT INTO mail_domains (domain, is_active, is_primary, created_at) VALUES (:d, :active, :primary, UTC_TIMESTAMP())'
                    );
                    $ins->execute([
                        'd' => $domName,
                        'active' => !empty($d['isActive']) ? 1 : 0,
                        'primary' => !empty($d['isPrimary']) ? 1 : 0,
                    ]);
                    $id = (int) $this->pdo->lastInsertId();
                    $counts['domainsCreated']++;
                }
                $domainIds[$domName] = (int) $id;
            }

            $addressMap = [];
            foreach ($addresses as $addr) {
                $full = strtolower(trim((string) $addr['fullAddress']));
                $domName = AddressValidator::normalizeDomain((string) $addr['domain']);
                $domId = $domainIds[$domName] ?? $this->ensureDomain($domName, $counts);

                $existingStmt = $this->pdo->prepare('SELECT id FROM mail_addresses WHERE full_address = :addr LIMIT 1');
                $existingStmt->execute(['addr' => $full]);
                $existingId = $existingStmt->fetchColumn();
                if ($existingId !== false) {
                    $addressMap[$full] = (int) $existingId;
                    $counts['addressesSkipped']++;
                    continue;
                }

                $preset = TtlPreset::fromInput((string) ($addr['ttlPreset'] ?? '24h'));
                $status = in_array($addr['status'] ?? 'active', ['active', 'paused', 'deleted'], true)
                    ? (string) $addr['status']
                    : 'active';
                $createdSql = $this->parseUtcTimestamp((string) $addr['createdAtUtc']);
                $expiresSql = ($addr['expiresAtUtc'] ?? null) !== null
                    ? $this->parseUtcTimestamp((string) $addr['expiresAtUtc'])
                    : null;
                $site = AddressValidator::normalizeSiteDomain(isset($addr['siteDomain']) ? (string) $addr['siteDomain'] : null);

                $ins = $this->pdo->prepare(
                    'INSERT INTO mail_addresses (
                        owner_id, domain_id, local_part, full_address, site_domain,
                        ttl_preset, status, created_at, updated_at, expires_at, paused_at, deleted_at
                    ) VALUES (
                        :owner_id, :domain_id, :local_part, :full_address, :site_domain,
                        :ttl_preset, :status, :created_at, :updated_at, :expires_at, :paused_at, :deleted_at
                    )'
                );
                $ins->execute([
                    'owner_id' => $ownerId,
                    'domain_id' => $domId,
                    'local_part' => strtolower(trim((string) $addr['localPart'])),
                    'full_address' => $full,
                    'site_domain' => $site,
                    'ttl_preset' => $preset->value,
                    'status' => $status,
                    'created_at' => $createdSql,
                    'updated_at' => $createdSql,
                    'expires_at' => $expiresSql,
                    'paused_at' => !empty($addr['pausedAtUtc']) ? $this->parseUtcTimestamp((string) $addr['pausedAtUtc']) : null,
                    'deleted_at' => !empty($addr['deletedAtUtc']) ? $this->parseUtcTimestamp((string) $addr['deletedAtUtc']) : null,
                ]);

                $addressId = (int) $this->pdo->lastInsertId();
                $addressMap[$full] = $addressId;
                $counts['addressesCreated']++;

                $this->insertTombstone($full, $domId, $addressId, $status === 'deleted' ? 'deleted' : 'issued', $createdSql);
            }

            foreach ($tombstones as $t) {
                $full = strtolower(trim((string) ($t['fullAddress'] ?? '')));
                $domName = AddressValidator::normalizeDomain((string) ($t['domain'] ?? ''));
                $domId = $domainIds[$domName] ?? $this->ensureDomain($domName, $counts);
                $reason = in_array($t['reason'] ?? 'issued', ['issued', 'expired', 'deleted', 'reserved'], true)
                    ? (string) $t['reason']
                    : 'issued';
                $recorded = !empty($t['recordedAtUtc']) ? $this->parseUtcTimestamp((string) $t['recordedAtUtc']) : gmdate('Y-m-d H:i:s');

                if ($this->insertTombstone($full, $domId, null, $reason, $recorded)) {
                    $counts['tombstonesCreated']++;
                }
            }

            foreach ($messages as $msg) {
                $rcpt = strtolower(trim((string) $msg['recipientAddress']));
                $addressId = $addressMap[$rcpt] ?? $this->lookupAddressId($rcpt);
                if ($addressId === null) {
                    throw new RuntimeException(sprintf('Address "%s" missing during message import.', $rcpt));
                }

                $fingerprint = hash('sha256', 'import|' . (string) $msg['externalKey']);
                $dupStmt = $this->pdo->prepare('SELECT 1 FROM messages WHERE address_id = :aid AND delivery_fingerprint = :fp LIMIT 1');
                $dupStmt->execute(['aid' => $addressId, 'fp' => $fingerprint]);
                if ($dupStmt->fetchColumn() !== false) {
                    $counts['messagesSkipped']++;
                    continue;
                }

                $rawEmlKey = null;
                $rawEmlSize = 0;
                $rawEmlSha = null;
                if (!empty($msg['rawEmlRelPath'])) {
                    $emlBytes = $this->readValidatedBundleFile($realBundleDir, (string) $msg['rawEmlRelPath']);
                    $staged = $this->storage->stageBytes('eml', 'eml', $emlBytes);
                    $this->storage->promoteStaged($staged['stagingPath'], $staged['targetKey']);
                    $stagedFiles[] = $staged['targetKey'];
                    $rawEmlKey = $staged['targetKey'];
                    $rawEmlSize = strlen($emlBytes);
                    $rawEmlSha = hash('sha256', $emlBytes);
                }

                $rawHtml = isset($msg['rawHtmlBody']) ? (string) $msg['rawHtmlBody'] : '';
                $sanitized = $rawHtml !== '' ? $this->sanitizer->sanitize($rawHtml) : ['html' => '', 'remoteResourcesBlocked' => false];
                $textBody = isset($msg['textBody']) ? (string) $msg['textBody'] : null;
                $subject = (string) ($msg['subject'] ?? '');

                $otpCode = isset($msg['otpCode']) && $msg['otpCode'] !== null ? (string) $msg['otpCode'] : null;
                $otpContext = isset($msg['otpContext']) && $msg['otpContext'] !== null ? (string) $msg['otpContext'] : null;
                if ($otpCode === null) {
                    $extracted = $this->otpExtractor->extract($subject, $textBody);
                    if ($extracted !== null) {
                        $otpCode = $extracted['code'];
                        $otpContext = $extracted['context'];
                    }
                }

                $category = (string) ($msg['category'] ?? '');
                if (!in_array($category, ['otp', 'account', 'orders', 'notifications', 'other'], true)) {
                    $category = $this->classifier->classify($subject, (string) ($textBody ?? ''), $otpCode !== null);
                }

                $snippetSrc = $textBody ?? strip_tags($sanitized['html']);
                $snippet = mb_substr(trim(preg_replace('/\s+/u', ' ', $snippetSrc) ?? ''), 0, 240);
                $receivedSql = $this->parseUtcTimestamp((string) ($msg['receivedAtUtc'] ?? gmdate('Y-m-d\TH:i:s\Z')));
                $sentSql = !empty($msg['sentAtUtc']) ? $this->parseUtcTimestamp((string) $msg['sentAtUtc']) : null;
                $attList = is_array($msg['attachments'] ?? null) ? $msg['attachments'] : [];

                $insMsg = $this->pdo->prepare(
                    'INSERT INTO messages (
                        owner_id, address_id, delivery_fingerprint, message_id_header,
                        envelope_sender, envelope_recipient, sender_address, sender_name,
                        header_to, header_cc, subject, snippet, text_body, html_sanitized,
                        has_remote_resources_blocked, raw_headers, raw_eml_key, raw_eml_size, raw_eml_sha256,
                        otp_code, otp_context, category, is_read, is_pinned, has_attachments,
                        sent_at, received_at
                    ) VALUES (
                        :owner_id, :address_id, :fp, :msg_id_hdr,
                        :env_sender, :env_rcpt, :sender_addr, :sender_name,
                        :hdr_to, :hdr_cc, :subject, :snippet, :text_body, :html_sanitized,
                        :remote_blocked, :raw_headers, :raw_eml_key, :raw_eml_size, :raw_eml_sha256,
                        :otp_code, :otp_context, :category, :is_read, :is_pinned, :has_att,
                        :sent_at, :received_at
                    )'
                );
                $insMsg->execute([
                    'owner_id' => $ownerId,
                    'address_id' => $addressId,
                    'fp' => $fingerprint,
                    'msg_id_hdr' => $msg['messageIdHeader'] ?? null,
                    'env_sender' => strtolower((string) ($msg['envelopeSender'] ?? '')),
                    'env_rcpt' => $rcpt,
                    'sender_addr' => strtolower((string) ($msg['senderAddress'] ?? '')),
                    'sender_name' => (string) ($msg['senderName'] ?? ''),
                    'hdr_to' => $msg['headerTo'] ?? null,
                    'hdr_cc' => $msg['headerCc'] ?? null,
                    'subject' => mb_substr($subject, 0, 998),
                    'snippet' => $snippet,
                    'text_body' => $textBody,
                    'html_sanitized' => $sanitized['html'] !== '' ? $sanitized['html'] : null,
                    'remote_blocked' => $sanitized['remoteResourcesBlocked'] ? 1 : 0,
                    'raw_headers' => (string) ($msg['rawHeaders'] ?? ''),
                    'raw_eml_key' => $rawEmlKey,
                    'raw_eml_size' => $rawEmlSize,
                    'raw_eml_sha256' => $rawEmlSha,
                    'otp_code' => $otpCode,
                    'otp_context' => $otpContext,
                    'category' => $category,
                    'is_read' => !empty($msg['isRead']) ? 1 : 0,
                    'is_pinned' => !empty($msg['isPinned']) ? 1 : 0,
                    'has_att' => $attList !== [] ? 1 : 0,
                    'sent_at' => $sentSql,
                    'received_at' => $receivedSql,
                ]);
                $msgId = (int) $this->pdo->lastInsertId();
                $counts['messagesCreated']++;

                foreach ($attList as $att) {
                    $bytes = $this->readValidatedBundleFile($realBundleDir, (string) $att['relPath']);
                    $safeName = basename(str_replace(['..', '\\', '/'], '_', (string) $att['filename']));
                    $ext = pathinfo($safeName, PATHINFO_EXTENSION);
                    $staged = $this->storage->stageBytes('attachments', $ext !== '' ? $ext : 'bin', $bytes);
                    $this->storage->promoteStaged($staged['stagingPath'], $staged['targetKey']);
                    $stagedFiles[] = $staged['targetKey'];

                    $mime = strtolower((string) ($att['mimeType'] ?? 'application/octet-stream'));
                    $isInline = !empty($att['isInline']);
                    $isSafeImg = $isInline && in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true);

                    $insAtt = $this->pdo->prepare(
                        'INSERT INTO message_attachments (
                            message_id, storage_key, original_filename, mime_type,
                            size_bytes, sha256, content_id, is_inline, is_safe_inline_image, created_at
                        ) VALUES (
                            :mid, :key, :fname, :mime, :sz, :sha, :cid, :inline, :safe_img, UTC_TIMESTAMP()
                        )'
                    );
                    $insAtt->execute([
                        'mid' => $msgId,
                        'key' => $staged['targetKey'],
                        'fname' => $safeName,
                        'mime' => $mime,
                        'sz' => strlen($bytes),
                        'sha' => hash('sha256', $bytes),
                        'cid' => $att['contentId'] ?? null,
                        'inline' => $isInline ? 1 : 0,
                        'safe_img' => $isSafeImg ? 1 : 0,
                    ]);
                    $counts['attachmentsCreated']++;
                }
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            foreach ($stagedFiles as $k) {
                $this->storage->deleteByKey($k);
            }
            throw $e;
        }

        return [
            'dryRun' => false,
            'counts' => $counts,
            'errors' => [],
        ];
    }

    private function validateBundleFile(string $realBundleDir, string $relPath, mixed $expectedSha, array &$counts): ?string
    {
        if (str_contains($relPath, '..') || str_starts_with($relPath, '/') || str_starts_with($relPath, '\\') || preg_match('/^[a-zA-Z]:/', $relPath) === 1) {
            return sprintf('Rejected unsafe relative path "%s".', $relPath);
        }

        $candidate = $realBundleDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
        $realFile = realpath($candidate);
        if ($realFile === false || !str_starts_with($realFile, $realBundleDir . DIRECTORY_SEPARATOR) || !is_file($realFile)) {
            return sprintf('Referenced file "%s" does not exist inside bundle.', $relPath);
        }

        $bytes = file_get_contents($realFile);
        if ($bytes === false) {
            return sprintf('Cannot read file "%s".', $relPath);
        }
        if (is_string($expectedSha) && $expectedSha !== '' && !hash_equals(strtolower($expectedSha), hash('sha256', $bytes))) {
            return sprintf('SHA-256 mismatch on file "%s".', $relPath);
        }

        $counts['filesVerified']++;
        return null;
    }

    private function readValidatedBundleFile(string $realBundleDir, string $relPath): string
    {
        $realFile = realpath($realBundleDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath));
        if ($realFile === false || !str_starts_with($realFile, $realBundleDir . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException(sprintf('Unsafe bundle path "%s".', $relPath));
        }
        $bytes = file_get_contents($realFile);
        if ($bytes === false) {
            throw new RuntimeException(sprintf('Failed to read bundle file "%s".', $relPath));
        }
        return $bytes;
    }

    private function parseUtcTimestamp(string $iso): string
    {
        $dt = new DateTimeImmutable($iso);
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function resolveOrCreateOwner(mixed $ownerData): int
    {
        $existing = $this->pdo->query('SELECT id FROM owners ORDER BY id ASC LIMIT 1')->fetchColumn();
        if ($existing !== false) {
            return (int) $existing;
        }

        if (!is_array($ownerData) || empty($ownerData['username'])) {
            throw new RuntimeException('No owner exists in target DB and bundle provides no owner metadata. Provision owner via bin/owner.php first.');
        }

        $hash = is_string($ownerData['passwordHash'] ?? null) && $ownerData['passwordHash'] !== ''
            ? $ownerData['passwordHash']
            : password_hash(bin2hex(random_bytes(24)), defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);

        $ins = $this->pdo->prepare(
            'INSERT INTO owners (username, password_hash, created_at, updated_at, password_changed_at)
             VALUES (:u, :h, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())'
        );
        $ins->execute([
            'u' => strtolower(trim((string) $ownerData['username'])),
            'h' => $hash,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function addressExistsInDb(string $fullAddress): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM mail_addresses WHERE full_address = :addr LIMIT 1');
        $stmt->execute(['addr' => $fullAddress]);
        return $stmt->fetchColumn() !== false;
    }

    private function lookupAddressId(string $fullAddress): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM mail_addresses WHERE full_address = :addr LIMIT 1');
        $stmt->execute(['addr' => $fullAddress]);
        $val = $stmt->fetchColumn();
        return $val !== false ? (int) $val : null;
    }

    private function ensureDomain(string $domain, array &$counts): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM mail_domains WHERE domain = :d LIMIT 1');
        $stmt->execute(['d' => $domain]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        $ins = $this->pdo->prepare('INSERT INTO mail_domains (domain, is_active, is_primary, created_at) VALUES (:d, 1, 0, UTC_TIMESTAMP())');
        $ins->execute(['d' => $domain]);
        $counts['domainsCreated']++;
        return (int) $this->pdo->lastInsertId();
    }

    private function insertTombstone(string $fullAddress, int $domainId, ?int $addressId, string $reason, string $recordedSql): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM address_tombstones WHERE full_address = :addr LIMIT 1');
        $stmt->execute(['addr' => $fullAddress]);
        if ($stmt->fetchColumn() !== false) {
            return false;
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO address_tombstones (full_address, domain_id, original_address_id, reason, recorded_at)
             VALUES (:addr, :dom, :aid, :reason, :rec)'
        );
        $ins->execute([
            'addr' => $fullAddress,
            'dom' => $domainId,
            'aid' => $addressId,
            'reason' => $reason,
            'rec' => $recordedSql,
        ]);

        return true;
    }
}
