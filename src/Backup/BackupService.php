<?php

declare(strict_types=1);

namespace LunvexMail\Backup;

use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\StorageQuotaService;
use PDO;
use Phar;
use PharData;
use RuntimeException;
use Throwable;

/**
 * Creates and restores consistent database + private file storage backups.
 *
 * - 'essential' mode preserves owner account, domains, addresses, tombstones, settings,
 *   system policies, anti-spam rules/lists, and pinned archive messages with their files
 *   (excluding unpinned transient temporary mail).
 * - 'full' mode preserves all durable tables including unpinned transient messages and files.
 * - Excluded transient/host-scoped tables by design: storage_usage_counters (recalculated on restore),
 *   storage_reservations, auth_rate_limits, backup_runs, admin_jobs, collector_snapshots,
 *   schema_migrations (recorded as metadata), and host security/audit logs (system_events,
 *   admin_audit_logs; excluded to avoid cross-host audit overwriting/tampering).
 * - Secrets (.env, OAuth tokens, rclone crypt passwords, TLS/private keys, PHP sessions) are never exported.
 */
final class BackupService
{
    public const MODE_ESSENTIAL = 'essential';
    public const MODE_FULL = 'full';
    public const CURRENT_MANIFEST_VERSION = 5;

    /** @var list<string> */
    public const REQUIRED_DURABLE_TABLES = [
        'owners',
        'mail_domains',
        'owner_domain_permissions',
        'address_collections',
        'mail_addresses',
        'address_tombstones',
        'app_settings',
        'system_policies',
        'spam_rules',
        'spam_list_entries',
        'messages',
        'message_attachments',
    ];

    /** @var array<string, string> */
    public const EXCLUDED_TABLES_POLICY = [
        'storage_usage_counters' => 'recalculated_on_restore',
        'owner_storage_usage_counters' => 'recalculated_on_restore',
        'storage_reservations' => 'excluded_transient_locks',
        'auth_rate_limits' => 'excluded_transient_rate_limits',
        'backup_runs' => 'excluded_host_execution_history',
        'admin_jobs' => 'excluded_host_worker_queue',
        'collector_snapshots' => 'excluded_host_telemetry_cache',
        'schema_migrations' => 'metadata_ledger_only',
        'system_events' => 'excluded_security_log_preserve_host_audit',
        'admin_audit_logs' => 'excluded_audit_log_preserve_host_audit',
        'api_pairing_flows' => 'excluded_transient_pairing_flows',
        'api_devices' => 'excluded_device_credentials_force_reauth',
        'api_tokens' => 'excluded_api_tokens_force_reauth',
        'api_idempotency_keys' => 'excluded_transient_idempotency',
        'api_rate_limits' => 'excluded_transient_rate_limits',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly FileStorage $storage,
    ) {
    }

    /**
     * Exports a consistent backup directory bundle with SHA-256 file manifests.
     *
     * @return array{bundleDir: string, mode: string, counts: array<string, int>}
     */
    public function createBackup(string $targetDir, string $mode = self::MODE_ESSENTIAL): array
    {
        if (!in_array($mode, [self::MODE_ESSENTIAL, self::MODE_FULL], true)) {
            throw new RuntimeException(sprintf('Unsupported backup mode "%s".', $mode));
        }

        if (!is_dir($targetDir) && !mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
            throw new RuntimeException(sprintf('Cannot create backup directory "%s".', $targetDir));
        }

        $filesDir = $targetDir . DIRECTORY_SEPARATOR . 'files';
        if (!is_dir($filesDir) && !mkdir($filesDir, 0750, true) && !is_dir($filesDir)) {
            throw new RuntimeException(sprintf('Cannot create backup files directory "%s".', $filesDir));
        }

        $this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo->beginTransaction();

        try {
            $missingSchema = [];
            foreach (self::REQUIRED_DURABLE_TABLES as $requiredTable) {
                if (!$this->tableExists($requiredTable)) {
                    $missingSchema[] = $requiredTable;
                }
            }
            if ($missingSchema !== []) {
                throw new RuntimeException(
                    'Cannot create complete backup; missing required database tables: ' . implode(', ', $missingSchema)
                );
            }

            $schemaMigrations = $this->tableExists('schema_migrations')
                ? $this->pdo->query('SELECT version FROM schema_migrations ORDER BY version ASC')->fetchAll(PDO::FETCH_COLUMN)
                : [];

            $owners = $this->pdo->query('SELECT * FROM owners ORDER BY id ASC')->fetchAll();
            $domains = $this->pdo->query('SELECT * FROM mail_domains ORDER BY id ASC')->fetchAll();
            $domainPerms = $this->pdo->query('SELECT * FROM owner_domain_permissions ORDER BY id ASC')->fetchAll();
            $collections = $this->pdo->query('SELECT * FROM address_collections ORDER BY id ASC')->fetchAll();
            $addresses = $this->pdo->query('SELECT * FROM mail_addresses ORDER BY id ASC')->fetchAll();
            $tombstones = $this->pdo->query('SELECT * FROM address_tombstones ORDER BY full_address ASC')->fetchAll();
            $settings = $this->pdo->query('SELECT * FROM app_settings ORDER BY owner_id ASC, setting_key ASC')->fetchAll();
            $policies = $this->pdo->query('SELECT * FROM system_policies ORDER BY policy_key ASC')->fetchAll();
            $spamRules = $this->pdo->query('SELECT * FROM spam_rules ORDER BY priority ASC, id ASC')->fetchAll();
            $spamLists = $this->pdo->query('SELECT * FROM spam_list_entries ORDER BY id ASC')->fetchAll();

            $msgSql = $mode === self::MODE_FULL
                ? 'SELECT * FROM messages ORDER BY id ASC'
                : 'SELECT * FROM messages WHERE is_pinned = 1 ORDER BY id ASC';
            $messages = $this->pdo->query($msgSql)->fetchAll();

            $attachments = [];
            if ($messages !== []) {
                $ids = array_map(static fn (array $m): int => (int) $m['id'], $messages);
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $attStmt = $this->pdo->prepare("SELECT * FROM message_attachments WHERE message_id IN ({$ph}) ORDER BY id ASC");
                $attStmt->execute($ids);
                $attachments = $attStmt->fetchAll();
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $fileChecksums = [];
        $referencedKeys = [];
        foreach ($messages as $m) {
            if (!empty($m['raw_eml_key'])) {
                $referencedKeys[] = (string) $m['raw_eml_key'];
            }
        }
        foreach ($attachments as $a) {
            $referencedKeys[] = (string) $a['storage_key'];
        }

        foreach (array_unique($referencedKeys) as $key) {
            $bytes = $this->storage->readByKey($key);
            $dest = $filesDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $key);
            $destParent = dirname($dest);
            if (!is_dir($destParent) && !mkdir($destParent, 0750, true) && !is_dir($destParent)) {
                throw new RuntimeException(sprintf('Cannot create directory "%s".', $destParent));
            }
            $written = file_put_contents($dest, $bytes, LOCK_EX);
            if ($written === false || $written !== strlen($bytes)) {
                throw new RuntimeException(sprintf('Failed to copy storage key "%s" into backup.', $key));
            }
            $fileChecksums[$key] = hash('sha256', $bytes);
        }

        $counts = [
            'owners' => count($owners),
            'domains' => count($domains),
            'domainPermissions' => count($domainPerms),
            'collections' => count($collections),
            'addresses' => count($addresses),
            'tombstones' => count($tombstones),
            'settings' => count($settings),
            'policies' => count($policies),
            'spamRules' => count($spamRules),
            'spamListEntries' => count($spamLists),
            'messages' => count($messages),
            'attachments' => count($attachments),
            'files' => count($fileChecksums),
        ];

        $dataMap = [
            'owners' => $owners,
            'mail_domains' => $domains,
            'owner_domain_permissions' => $domainPerms,
            'address_collections' => $collections,
            'mail_addresses' => $addresses,
            'address_tombstones' => $tombstones,
            'app_settings' => $settings,
            'system_policies' => $policies,
            'spam_rules' => $spamRules,
            'spam_list_entries' => $spamLists,
            'messages' => $messages,
            'message_attachments' => $attachments,
        ];

        $this->assertReferentialIntegrity($dataMap, $fileChecksums);

        $payload = [
            'format' => 'lunvex-backup-v1',
            'manifestVersion' => self::CURRENT_MANIFEST_VERSION,
            'mode' => $mode,
            'createdAtUtc' => gmdate('Y-m-d\TH:i:s\Z'),
            'schemaMigrations' => array_values(array_map('strval', $schemaMigrations)),
            'requiredTables' => self::REQUIRED_DURABLE_TABLES,
            'counts' => $counts,
            'policy' => [
                'modeScope' => $mode === self::MODE_FULL
                    ? 'Includes all durable application data, pinned and unpinned messages, attachments, and EML files.'
                    : 'Includes owner, domains, addresses, tombstones, settings, policies, anti-spam rules/lists, and pinned messages with files (unpinned transient mail excluded).',
                'excludedTables' => self::EXCLUDED_TABLES_POLICY,
                'sessionsExcluded' => true,
                'secretsExcluded' => true,
            ],
            'data' => $dataMap,
            'files' => $fileChecksums,
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($targetDir . DIRECTORY_SEPARATOR . 'manifest.json', $json, LOCK_EX) === false) {
            throw new RuntimeException('Failed to write backup manifest.json.');
        }

        return [
            'bundleDir' => $targetDir,
            'mode' => $mode,
            'counts' => $counts,
        ];
    }

    /**
     * Builds a verified local `.tar.gz` archive + SHA-256 checksum inside `<backupsRoot>/local/`.
     *
     * @return array{relPath: string, archivePath: string, archiveBytes: int, archiveSha256: string, counts: array<string, int>}
     */
    public function createVerifiedArchive(string $backupsRoot, string $backupUid, string $mode = self::MODE_ESSENTIAL): array
    {
        if (preg_match('/^[a-zA-Z0-9._-]{6,80}$/', $backupUid) !== 1 || str_contains($backupUid, '..')) {
            throw new RuntimeException('Invalid backup UID.');
        }

        $root = rtrim($backupsRoot, '/\\');
        $localDir = $root . DIRECTORY_SEPARATOR . 'local';
        $stagingRoot = $root . DIRECTORY_SEPARATOR . 'staging';
        $stageDir = $stagingRoot . DIRECTORY_SEPARATOR . $backupUid . '-' . bin2hex(random_bytes(4));
        if (!is_dir($localDir) && !mkdir($localDir, 0750, true) && !is_dir($localDir)) {
            throw new RuntimeException(sprintf('Cannot create local backup directory "%s".', $localDir));
        }
        if (!is_dir($stagingRoot) && !mkdir($stagingRoot, 0700, true) && !is_dir($stagingRoot)) {
            throw new RuntimeException(sprintf('Cannot create backup staging directory "%s".', $stagingRoot));
        }
        @chmod($stagingRoot, 0700);

        try {
            $bundleRes = $this->createBackup($stageDir, $mode);

            $tarStagePath = $stageDir . '.tar';
            $gzStagePath = $tarStagePath . '.gz';
            @unlink($tarStagePath);
            @unlink($gzStagePath);

            $phar = new PharData($tarStagePath);
            $phar->buildFromDirectory($stageDir);
            $phar->compress(Phar::GZ);
            unset($phar);
            @unlink($tarStagePath);

            if (!is_file($gzStagePath)) {
                throw new RuntimeException('Failed to compress backup archive.');
            }

            $relPath = 'local/' . $backupUid . '.tar.gz';
            $finalPath = $localDir . DIRECTORY_SEPARATOR . $backupUid . '.tar.gz';
            if (!@rename($gzStagePath, $finalPath)) {
                if (!@copy($gzStagePath, $finalPath)) {
                    throw new RuntimeException('Failed promoting backup archive to local store.');
                }
                @unlink($gzStagePath);
            }
            $localGroup = @filegroup($localDir);
            if ($localGroup !== false) {
                @chgrp($finalPath, $localGroup);
            }
            @chmod($finalPath, 0640);

            $sha = (string) hash_file('sha256', $finalPath);
            $bytes = (int) filesize($finalPath);
            $shaPath = $finalPath . '.sha256';
            file_put_contents($shaPath, $sha . '  ' . basename($finalPath) . "\n", LOCK_EX);
            if ($localGroup !== false) {
                @chgrp($shaPath, $localGroup);
            }
            @chmod($shaPath, 0640);

            // Re-verify archive readability, completeness, referential integrity, and inner manifest checksums
            $inspected = $this->inspectArchive($finalPath, true);
            if (!($inspected['completenessVerified'] ?? false)) {
                throw new RuntimeException(
                    'Generated backup archive failed completeness verification: ' . implode('; ', $inspected['warnings'] ?? ['incomplete manifest'])
                );
            }

            return [
                'relPath' => $relPath,
                'archivePath' => $finalPath,
                'archiveBytes' => $bytes,
                'archiveSha256' => $sha,
                'counts' => $bundleRes['counts'],
            ];
        } finally {
            @unlink($stageDir . '.tar');
            @unlink($stageDir . '.tar.gz');
            $this->removeDirectoryTree($stageDir);
        }
    }

    /**
     * Inspects a `.tar.gz` or directory backup bundle cleanly without mutating live DB/storage.
     *
     * @return array<string, mixed>
     */
    public function inspectArchive(string $sourcePath, bool $verifyChecksums = false): array
    {
        if (is_dir($sourcePath)) {
            return $this->inspectExtractedDirectory($sourcePath, $verifyChecksums);
        }
        if (!is_file($sourcePath)) {
            throw new RuntimeException(sprintf('Backup source "%s" does not exist.', $sourcePath));
        }

        $tmpExtract = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_inspect_' . bin2hex(random_bytes(5));
        mkdir($tmpExtract, 0700, true);
        try {
            $phar = new PharData($sourcePath);
            $phar->extractTo($tmpExtract, null, true);
            unset($phar);
            return $this->inspectExtractedDirectory($tmpExtract, $verifyChecksums);
        } finally {
            $this->removeDirectoryTree($tmpExtract);
        }
    }

    /**
     * Restores a backup directory bundle or compressed `.tar.gz` archive into an empty or target database and storage directory.
     *
     * @param array{allowIncomplete?: bool, preserveExistingPolicies?: bool} $options
     * @return array<string, mixed>
     */
    public function restoreBackup(string $bundleOrArchive, bool $wipeTargetTables = false, array $options = []): array
    {
        $allowIncomplete = (bool) ($options['allowIncomplete'] ?? false);
        $preserveExistingPolicies = array_key_exists('preserveExistingPolicies', $options)
            ? (bool) $options['preserveExistingPolicies']
            : true;

        $tempDir = null;
        $bundleDir = $bundleOrArchive;
        if (is_file($bundleOrArchive)) {
            $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_restore_' . bin2hex(random_bytes(5));
            mkdir($tempDir, 0700, true);
            $phar = new PharData($bundleOrArchive);
            $phar->extractTo($tempDir, null, true);
            unset($phar);
            $bundleDir = $tempDir;
        }

        try {
            return $this->restoreExtractedDirectory($bundleDir, $wipeTargetTables, $allowIncomplete, $preserveExistingPolicies);
        } finally {
            if ($tempDir !== null) {
                $this->removeDirectoryTree($tempDir);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function inspectExtractedDirectory(string $bundleDir, bool $verifyChecksums): array
    {
        $manifestPath = $bundleDir . DIRECTORY_SEPARATOR . 'manifest.json';
        if (!is_file($manifestPath)) {
            throw new RuntimeException(sprintf('Backup manifest not found at "%s".', $manifestPath));
        }

        $raw = file_get_contents($manifestPath);
        if ($raw === false) {
            throw new RuntimeException('Failed to read backup manifest.');
        }
        $manifest = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || ($manifest['format'] ?? '') !== 'lunvex-backup-v1') {
            throw new RuntimeException('Unsupported or invalid backup manifest format.');
        }

        $manifestVersion = (int) ($manifest['manifestVersion'] ?? 1);
        $data = is_array($manifest['data'] ?? null) ? $manifest['data'] : [];
        $files = is_array($manifest['files'] ?? null) ? $manifest['files'] : [];
        $warnings = [];
        $missingTables = [];

        foreach (self::REQUIRED_DURABLE_TABLES as $tbl) {
            if (!array_key_exists($tbl, $data) || !is_array($data[$tbl])) {
                $missingTables[] = $tbl;
            }
        }

        $legacyFormat = $manifestVersion < self::CURRENT_MANIFEST_VERSION;
        $legacySuspiciousTables = [];
        if ($legacyFormat) {
            if ($manifestVersion < 3) {
                foreach (['system_policies', 'spam_rules', 'spam_list_entries'] as $policyTbl) {
                    if (in_array($policyTbl, $missingTables, true) || ($data[$policyTbl] ?? []) === []) {
                        $legacySuspiciousTables[] = $policyTbl;
                    }
                }
            }
            if (in_array('address_collections', $missingTables, true) || !array_key_exists('address_collections', $data)) {
                $legacySuspiciousTables[] = 'address_collections';
            }
            if (in_array('owner_domain_permissions', $missingTables, true) || !array_key_exists('owner_domain_permissions', $data)) {
                $legacySuspiciousTables[] = 'owner_domain_permissions';
            }
            $warnings[] = sprintf(
                'Legacy manifestVersion=%d archive (%s): archive predates current v1.3.0 multi-user/multi-domain schema guarantees.',
                $manifestVersion,
                $legacySuspiciousTables !== [] ? implode(', ', $legacySuspiciousTables) : 'pre-v1.3.0 schema coverage'
            );
        }

        if ($missingTables !== []) {
            $warnings[] = 'Missing required tables in archive manifest: ' . implode(', ', $missingTables);
        }

        // Referential integrity & referenced file completeness check
        $referentialErrors = $this->collectReferentialErrors($data, $files);
        foreach ($referentialErrors as $refErr) {
            $warnings[] = $refErr;
        }

        if ($manifestVersion >= self::CURRENT_MANIFEST_VERSION) {
            $declaredRequired = $manifest['requiredTables'] ?? null;
            if (!is_array($declaredRequired) || array_diff(self::REQUIRED_DURABLE_TABLES, array_map('strval', $declaredRequired)) !== []) {
                $warnings[] = 'Archive manifest is missing the complete requiredTables declaration.';
            }
            if (is_array($manifest['counts'] ?? null)) {
                $declared = $manifest['counts'];
                $actual = [
                    'owners' => count($data['owners'] ?? []),
                    'domains' => count($data['mail_domains'] ?? []),
                    'domainPermissions' => count($data['owner_domain_permissions'] ?? []),
                    'collections' => count($data['address_collections'] ?? []),
                    'addresses' => count($data['mail_addresses'] ?? []),
                    'tombstones' => count($data['address_tombstones'] ?? []),
                    'settings' => count($data['app_settings'] ?? []),
                    'policies' => count($data['system_policies'] ?? []),
                    'spamRules' => count($data['spam_rules'] ?? []),
                    'spamListEntries' => count($data['spam_list_entries'] ?? []),
                    'messages' => count($data['messages'] ?? []),
                    'attachments' => count($data['message_attachments'] ?? []),
                    'files' => count($files),
                ];
                foreach ($actual as $k => $v) {
                    if (array_key_exists($k, $declared) && (int) $declared[$k] !== $v) {
                        $warnings[] = sprintf('Manifest count mismatch for "%s" (declared=%d, actual=%d).', $k, (int) $declared[$k], $v);
                    }
                }
            }
        }

        if ($verifyChecksums) {
            $filesDir = $bundleDir . DIRECTORY_SEPARATOR . 'files';
            if ($files !== []) {
                $filesBase = realpath($filesDir);
                if ($filesBase === false) {
                    throw new RuntimeException('Backup files directory is missing.');
                }
                $seenDiskKeys = [];
                foreach ($files as $key => $expectedSha) {
                    $keyStr = (string) $key;
                    $this->storage->resolveKeyPath($keyStr);
                    $realSrc = realpath($filesBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $keyStr));
                    if ($realSrc === false || !str_starts_with($realSrc, $filesBase . DIRECTORY_SEPARATOR) || !is_file($realSrc)) {
                        throw new RuntimeException(sprintf('Missing or unsafe backup file "%s".', $keyStr));
                    }
                    $bytes = file_get_contents($realSrc);
                    if ($bytes === false || !hash_equals((string) $expectedSha, hash('sha256', $bytes))) {
                        throw new RuntimeException(sprintf('Checksum mismatch for backup file "%s".', $keyStr));
                    }
                    $seenDiskKeys[$keyStr] = true;
                }

                // Ensure no extra unmanifested payload files sit inside files/
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($filesBase, \FilesystemIterator::SKIP_DOTS)
                );
                foreach ($it as $item) {
                    /** @var \SplFileInfo $item */
                    if (!$item->isFile()) {
                        continue;
                    }
                    $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($filesBase) + 1));
                    if (!isset($seenDiskKeys[$rel])) {
                        throw new RuntimeException(sprintf('Unmanifested stray file detected in backup files directory: "%s".', $rel));
                    }
                }
            }
        }

        $completenessVerified = !$legacyFormat
            && $missingTables === []
            && $referentialErrors === []
            && $warnings === [];

        return [
            'format' => (string) $manifest['format'],
            'manifestVersion' => $manifestVersion,
            'mode' => (string) ($manifest['mode'] ?? self::MODE_ESSENTIAL),
            'createdAtUtc' => (string) ($manifest['createdAtUtc'] ?? ''),
            'legacyFormat' => $legacyFormat,
            'checksumsVerified' => $verifyChecksums,
            'bytesIntegrityVerified' => $verifyChecksums,
            'completenessVerified' => $completenessVerified,
            'isComplete' => $completenessVerified,
            'missingTables' => $missingTables,
            'legacyUnverifiedTables' => $legacySuspiciousTables,
            'referentialErrors' => $referentialErrors,
            'warnings' => $warnings,
            'schemaMigrations' => is_array($manifest['schemaMigrations'] ?? null) ? array_values($manifest['schemaMigrations']) : [],
            'policy' => is_array($manifest['policy'] ?? null) ? $manifest['policy'] : null,
            'counts' => [
                'owners' => count($data['owners'] ?? []),
                'domains' => count($data['mail_domains'] ?? []),
                'domainPermissions' => count($data['owner_domain_permissions'] ?? []),
                'collections' => count($data['address_collections'] ?? []),
                'addresses' => count($data['mail_addresses'] ?? []),
                'tombstones' => count($data['address_tombstones'] ?? []),
                'settings' => count($data['app_settings'] ?? []),
                'policies' => count($data['system_policies'] ?? []),
                'spamRules' => count($data['spam_rules'] ?? []),
                'spamListEntries' => count($data['spam_list_entries'] ?? []),
                'messages' => count($data['messages'] ?? []),
                'attachments' => count($data['message_attachments'] ?? []),
                'files' => count($files),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function restoreExtractedDirectory(
        string $bundleDir,
        bool $wipeTargetTables = false,
        bool $allowIncomplete = false,
        bool $preserveExistingPolicies = true,
    ): array {
        $inspected = $this->inspectExtractedDirectory($bundleDir, true);
        if (!$inspected['isComplete']) {
            if ($wipeTargetTables && !$allowIncomplete) {
                throw new RuntimeException(
                    'Refusing --wipe restore from an incomplete or legacy backup archive. '
                    . implode(' ', $inspected['warnings'])
                    . ' Existing policies and anti-spam rules are protected; pass allowIncomplete explicitly only if intentional.'
                );
            }
            if (!$allowIncomplete && ($inspected['missingTables'] !== [] || ($inspected['referentialErrors'] ?? []) !== [])) {
                throw new RuntimeException(
                    'Backup archive failed completeness validation: ' . implode(' ', $inspected['warnings'])
                );
            }
            if (($inspected['referentialErrors'] ?? []) !== []) {
                throw new RuntimeException(
                    'Backup archive failed referential integrity check: ' . implode('; ', $inspected['referentialErrors'])
                );
            }
        }

        $manifestPath = $bundleDir . DIRECTORY_SEPARATOR . 'manifest.json';
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $data = $manifest['data'] ?? [];
        $files = $manifest['files'] ?? [];
        $filesBase = realpath($bundleDir . DIRECTORY_SEPARATOR . 'files');

        foreach (self::REQUIRED_DURABLE_TABLES as $requiredTarget) {
            if (!$this->tableExists($requiredTarget)) {
                throw new RuntimeException(sprintf('Target database is missing required table "%s"; run migrations first.', $requiredTarget));
            }
        }

        // Prevent silent erasure of existing policies/anti-spam on legacy/incomplete archives
        $policyTablesWithPreservedData = [];
        foreach (['system_policies', 'spam_rules', 'spam_list_entries'] as $policyTbl) {
            $archiveHasRows = is_array($data[$policyTbl] ?? null) && count($data[$policyTbl]) > 0;
            $archiveMissingOrSuspicious = !array_key_exists($policyTbl, $data)
                || in_array($policyTbl, $inspected['legacyUnverifiedTables'] ?? [], true);
            $targetRows = (int) $this->pdo->query("SELECT COUNT(*) FROM {$policyTbl}")->fetchColumn();

            if ($targetRows > 0 && $archiveMissingOrSuspicious && !$archiveHasRows) {
                if (!$allowIncomplete) {
                    throw new RuntimeException(
                        sprintf('Refusing restore: archive lacks verified "%s" data while target DB contains %d existing rows.', $policyTbl, $targetRows)
                    );
                }
                if ($preserveExistingPolicies) {
                    $policyTablesWithPreservedData[$policyTbl] = true;
                }
            }
        }

        $preserveExistingCollections = false;
        if (
            !array_key_exists('address_collections', $data)
            || in_array('address_collections', $inspected['legacyUnverifiedTables'] ?? [], true)
        ) {
            $targetColCount = (int) $this->pdo->query('SELECT COUNT(*) FROM address_collections')->fetchColumn();
            if ($targetColCount > 0 && $allowIncomplete && $preserveExistingPolicies) {
                $preserveExistingCollections = true;
            }
        }

        // Stage files into target private storage BEFORE mutating DB rows
        $staged = [];
        foreach ($files as $key => $expectedSha) {
            $keyStr = (string) $key;
            $this->storage->resolveKeyPath($keyStr);
            if ($filesBase === false) {
                throw new RuntimeException('Backup files directory is missing.');
            }
            $realSrc = realpath($filesBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $keyStr));
            if ($realSrc === false || !is_file($realSrc)) {
                throw new RuntimeException(sprintf('Missing backup file "%s".', $keyStr));
            }
            $bytes = file_get_contents($realSrc);
            if ($bytes === false || !hash_equals((string) $expectedSha, hash('sha256', $bytes))) {
                throw new RuntimeException(sprintf('Checksum mismatch for backup file "%s".', $keyStr));
            }

            $ext = pathinfo($keyStr, PATHINFO_EXTENSION);
            $category = str_starts_with($keyStr, 'eml/') ? 'eml' : 'attachments';
            $staged[$keyStr] = $this->storage->stageBytes($category, $ext !== '' ? $ext : 'bin', $bytes);
        }

        $this->pdo->beginTransaction();
        try {
            if ($wipeTargetTables) {
                $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
                $tablesToWipe = ['message_attachments', 'messages', 'app_settings', 'address_tombstones', 'mail_addresses', 'owner_domain_permissions', 'mail_domains', 'owners'];
                if ($this->tableExists('owner_storage_usage_counters')) {
                    $this->pdo->exec('DELETE FROM owner_storage_usage_counters');
                }
                foreach (['api_pairing_flows', 'api_devices', 'api_tokens', 'api_idempotency_keys', 'api_rate_limits'] as $apiTbl) {
                    if ($this->tableExists($apiTbl)) {
                        $this->pdo->exec("DELETE FROM {$apiTbl}");
                    }
                }
                if (!$preserveExistingCollections) {
                    $tablesToWipe[] = 'address_collections';
                }
                foreach (['system_policies', 'spam_rules', 'spam_list_entries'] as $pt) {
                    if (!isset($policyTablesWithPreservedData[$pt])) {
                        $tablesToWipe[] = $pt;
                    }
                }
                foreach ($tablesToWipe as $tbl) {
                    $this->pdo->exec("DELETE FROM {$tbl}");
                }
                if ($this->tableExists('storage_reservations')) {
                    $this->pdo->exec('DELETE FROM storage_reservations');
                }
                $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            }

            $existingOwners = (int) $this->pdo->query('SELECT COUNT(*) FROM owners')->fetchColumn();
            if ($existingOwners > 0) {
                throw new RuntimeException('Target database is not empty. Use --wipe on an isolated target database.');
            }

            foreach ($data['owners'] ?? [] as $row) {
                $this->insertRow('owners', $row);
            }
            if ($this->tableExists('collector_snapshots')) {
                // Force auth_epoch advance across restored accounts so stale/external device/PAT credentials stay invalid
                foreach ($data['owners'] ?? [] as $row) {
                    if (!is_array($row) || !isset($row['id'])) {
                        continue;
                    }
                    $oid = (int) $row['id'];
                    $key = 'owner_auth_epoch_' . $oid;
                    $curStmt = $this->pdo->prepare('SELECT payload_json FROM collector_snapshots WHERE snapshot_key = :k LIMIT 1');
                    $curStmt->execute(['k' => $key]);
                    $raw = $curStmt->fetchColumn();
                    $dec = is_string($raw) ? json_decode($raw, true) : null;
                    $curEpoch = is_array($dec) && isset($dec['epoch']) ? (int) $dec['epoch'] : 1;
                    $nextEpoch = max(2, $curEpoch + 1);
                    $this->pdo->prepare(
                        'INSERT INTO collector_snapshots (snapshot_key, payload_json, collected_at)
                         VALUES (:k, :json, UTC_TIMESTAMP())
                         ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), collected_at = UTC_TIMESTAMP()'
                    )->execute([
                        'k' => $key,
                        'json' => json_encode(['epoch' => $nextEpoch], JSON_THROW_ON_ERROR),
                    ]);
                }
            }
            foreach ($data['mail_domains'] ?? [] as $row) {
                $this->insertRow('mail_domains', $row);
            }
            if ((int) ($manifest['manifestVersion'] ?? 1) < 5) {
                // Ensure restored legacy domains stay aligned with v1.3.0 status and is_default columns
                $this->pdo->exec(
                    'UPDATE mail_domains
                     SET status = CASE WHEN is_active = 1 THEN \'active\' ELSE \'paused\' END,
                         is_default = CASE WHEN is_primary = 1 THEN 1 ELSE 0 END,
                         updated_at = COALESCE(updated_at, created_at)'
                );
            }
            foreach ($data['owner_domain_permissions'] ?? [] as $row) {
                $this->insertRow('owner_domain_permissions', $row);
            }
            if (!$preserveExistingCollections) {
                foreach ($data['address_collections'] ?? [] as $row) {
                    $this->insertRow('address_collections', $row);
                }
            }
            foreach ($data['mail_addresses'] ?? [] as $row) {
                $this->insertRow('mail_addresses', $row);
            }
            foreach ($data['address_tombstones'] ?? [] as $row) {
                $this->insertRow('address_tombstones', $row);
            }
            foreach ($data['app_settings'] ?? [] as $row) {
                $this->insertRow('app_settings', $row);
            }
            foreach (['system_policies', 'spam_rules', 'spam_list_entries'] as $pt) {
                if (!isset($policyTablesWithPreservedData[$pt])) {
                    foreach ($data[$pt] ?? [] as $row) {
                        $this->insertRow($pt, $row);
                    }
                }
            }

            foreach ($staged as $originalKey => $info) {
                $this->storage->promoteStaged($info['stagingPath'], $originalKey);
            }

            foreach ($data['messages'] ?? [] as $row) {
                $this->insertRow('messages', $row);
            }
            foreach ($data['message_attachments'] ?? [] as $row) {
                $this->insertRow('message_attachments', $row);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            foreach ($staged as $info) {
                if (is_file($info['stagingPath'])) {
                    @unlink($info['stagingPath']);
                }
            }
            throw $e;
        }

        (new StorageQuotaService($this->pdo, ''))->reconcileQuotaState($this->storage->getUsedBytes(), true);

        return [
            'owners' => count($data['owners'] ?? []),
            'domains' => count($data['mail_domains'] ?? []),
            'domainPermissions' => count($data['owner_domain_permissions'] ?? []),
            'collections' => $preserveExistingCollections ? 0 : count($data['address_collections'] ?? []),
            'addresses' => count($data['mail_addresses'] ?? []),
            'tombstones' => count($data['address_tombstones'] ?? []),
            'settings' => count($data['app_settings'] ?? []),
            'policies' => isset($policyTablesWithPreservedData['system_policies']) ? 0 : count($data['system_policies'] ?? []),
            'spamRules' => isset($policyTablesWithPreservedData['spam_rules']) ? 0 : count($data['spam_rules'] ?? []),
            'spamListEntries' => isset($policyTablesWithPreservedData['spam_list_entries']) ? 0 : count($data['spam_list_entries'] ?? []),
            'preservedExistingPolicies' => array_keys($policyTablesWithPreservedData),
            'warnings' => $inspected['warnings'],
            'messages' => count($data['messages'] ?? []),
            'attachments' => count($data['message_attachments'] ?? []),
            'files' => count($files),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $files
     */
    private function assertReferentialIntegrity(array $data, array $files): void
    {
        $errors = $this->collectReferentialErrors($data, $files);
        if ($errors !== []) {
            throw new RuntimeException('Backup referential integrity error: ' . implode('; ', $errors));
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $files
     * @return list<string>
     */
    private function collectReferentialErrors(array $data, array $files): array
    {
        $errors = [];

        $ownerIds = [];
        foreach ((array) ($data['owners'] ?? []) as $o) {
            if (is_array($o) && isset($o['id'])) {
                $ownerIds[(int) $o['id']] = true;
            }
        }
        $domainIds = [];
        foreach ((array) ($data['mail_domains'] ?? []) as $d) {
            if (is_array($d) && isset($d['id'])) {
                $domainIds[(int) $d['id']] = true;
            }
        }
        foreach ((array) ($data['owner_domain_permissions'] ?? []) as $p) {
            if (!is_array($p)) {
                continue;
            }
            if (isset($p['owner_id']) && !isset($ownerIds[(int) $p['owner_id']])) {
                $errors[] = sprintf('Domain permission references missing owner_id=%d.', (int) $p['owner_id']);
            }
            if (isset($p['domain_id']) && !isset($domainIds[(int) $p['domain_id']])) {
                $errors[] = sprintf('Domain permission references missing domain_id=%d.', (int) $p['domain_id']);
            }
        }
        $collectionOwnerById = [];
        foreach ((array) ($data['address_collections'] ?? []) as $c) {
            if (!is_array($c) || !isset($c['id'])) {
                continue;
            }
            $collectionOwnerById[(int) $c['id']] = isset($c['owner_id']) ? (int) $c['owner_id'] : null;
            if (isset($c['owner_id']) && !isset($ownerIds[(int) $c['owner_id']])) {
                $errors[] = sprintf('Collection id=%d references missing owner_id=%d.', (int) $c['id'], (int) $c['owner_id']);
            }
        }
        $addressOwnerById = [];
        foreach ((array) ($data['mail_addresses'] ?? []) as $a) {
            if (!is_array($a) || !isset($a['id'])) {
                continue;
            }
            $addrOwner = isset($a['owner_id']) ? (int) $a['owner_id'] : null;
            $addressOwnerById[(int) $a['id']] = $addrOwner;
            if ($addrOwner !== null && !isset($ownerIds[$addrOwner])) {
                $errors[] = sprintf('Address id=%d references missing owner_id=%d.', (int) $a['id'], $addrOwner);
            }
            if (isset($a['domain_id']) && !isset($domainIds[(int) $a['domain_id']])) {
                $errors[] = sprintf('Address id=%d references missing domain_id=%d.', (int) $a['id'], (int) $a['domain_id']);
            }
            if (isset($a['collection_id']) && $a['collection_id'] !== null) {
                $cid = (int) $a['collection_id'];
                if (!array_key_exists($cid, $collectionOwnerById)) {
                    $errors[] = sprintf('Address id=%d references missing collection_id=%d.', (int) $a['id'], $cid);
                } elseif ($addrOwner !== null && $collectionOwnerById[$cid] !== $addrOwner) {
                    $errors[] = sprintf('Address id=%d owner_id=%d disagrees with collection_id=%d owner_id=%d.', (int) $a['id'], $addrOwner, $cid, (int) $collectionOwnerById[$cid]);
                }
            }
        }

        $messageIds = [];
        foreach ((array) ($data['messages'] ?? []) as $m) {
            if (!is_array($m) || !isset($m['id'])) {
                continue;
            }
            $mid = (int) $m['id'];
            $messageIds[$mid] = true;
            $msgOwner = isset($m['owner_id']) ? (int) $m['owner_id'] : null;
            $msgAddr = isset($m['address_id']) ? (int) $m['address_id'] : null;
            if ($msgAddr !== null && !array_key_exists($msgAddr, $addressOwnerById)) {
                $errors[] = sprintf('Message id=%d references missing address_id=%d.', $mid, $msgAddr);
            } elseif ($msgAddr !== null && $msgOwner !== null && $addressOwnerById[$msgAddr] !== $msgOwner) {
                $errors[] = sprintf('Message id=%d owner_id=%d disagrees with address_id=%d owner_id=%d.', $mid, $msgOwner, $msgAddr, (int) $addressOwnerById[$msgAddr]);
            }
            if ($msgOwner !== null && !isset($ownerIds[$msgOwner])) {
                $errors[] = sprintf('Message id=%d references missing owner_id=%d.', $mid, $msgOwner);
            }
            if (!empty($m['raw_eml_key']) && !array_key_exists((string) $m['raw_eml_key'], $files)) {
                $errors[] = sprintf('Message id=%d raw_eml_key "%s" is missing from manifest files.', $mid, (string) $m['raw_eml_key']);
            }
        }

        foreach ((array) ($data['message_attachments'] ?? []) as $att) {
            if (!is_array($att) || !isset($att['id'])) {
                continue;
            }
            $aid = (int) $att['id'];
            if (isset($att['message_id']) && !isset($messageIds[(int) $att['message_id']])) {
                $errors[] = sprintf('Attachment id=%d references missing message_id=%d.', $aid, (int) $att['message_id']);
            }
            $skey = (string) ($att['storage_key'] ?? '');
            if ($skey === '' || !array_key_exists($skey, $files)) {
                $errors[] = sprintf('Attachment id=%d storage_key "%s" is missing from manifest files.', $aid, $skey);
            }
        }

        return $errors;
    }

    private function tableExists(string $tableName): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1'
        );
        $stmt->execute(['table' => $tableName]);
        return $stmt->fetchColumn() !== false;
    }

    private function removeDirectoryTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insertRow(string $table, array $row): void
    {
        if ($row === []) {
            return;
        }
        $cols = array_keys($row);
        foreach ($cols as $col) {
            if (preg_match('/^[a-z0-9_]+$/', (string) $col) !== 1) {
                throw new RuntimeException(sprintf('Invalid column name "%s".', $col));
            }
        }
        $colSql = implode(', ', $cols);
        $phSql = implode(', ', array_map(static fn (string $c): string => ':' . $c, $cols));
        $stmt = $this->pdo->prepare("INSERT INTO {$table} ({$colSql}) VALUES ({$phSql})");
        $stmt->execute($row);
    }
}
