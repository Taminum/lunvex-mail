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
 *   and pinned archive messages with their attachments/EML files (excluding transient unpinned mail).
 * - 'full' mode additionally includes unpinned transient messages currently present on disk.
 */
final class BackupService
{
    public const MODE_ESSENTIAL = 'essential';
    public const MODE_FULL = 'full';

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
            $owners = $this->pdo->query('SELECT * FROM owners ORDER BY id ASC')->fetchAll();
            $domains = $this->pdo->query('SELECT * FROM mail_domains ORDER BY id ASC')->fetchAll();
            $addresses = $this->pdo->query('SELECT * FROM mail_addresses ORDER BY id ASC')->fetchAll();
            $tombstones = $this->pdo->query('SELECT * FROM address_tombstones ORDER BY full_address ASC')->fetchAll();
            $settings = $this->pdo->query('SELECT * FROM app_settings ORDER BY owner_id ASC, setting_key ASC')->fetchAll();
            $policies = $this->tableExists('system_policies')
                ? $this->pdo->query('SELECT * FROM system_policies ORDER BY policy_key ASC')->fetchAll()
                : [];
            $spamRules = $this->tableExists('spam_rules')
                ? $this->pdo->query('SELECT * FROM spam_rules ORDER BY priority ASC, id ASC')->fetchAll()
                : [];
            $spamLists = $this->tableExists('spam_list_entries')
                ? $this->pdo->query('SELECT * FROM spam_list_entries ORDER BY id ASC')->fetchAll()
                : [];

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
            if (file_put_contents($dest, $bytes, LOCK_EX) === false) {
                throw new RuntimeException(sprintf('Failed to copy storage key "%s" into backup.', $key));
            }
            $fileChecksums[$key] = hash('sha256', $bytes);
        }

        $payload = [
            'format' => 'lunvex-backup-v1',
            'manifestVersion' => 2,
            'mode' => $mode,
            'createdAtUtc' => gmdate('Y-m-d\TH:i:s\Z'),
            'data' => [
                'owners' => $owners,
                'mail_domains' => $domains,
                'mail_addresses' => $addresses,
                'address_tombstones' => $tombstones,
                'app_settings' => $settings,
                'system_policies' => $policies,
                'spam_rules' => $spamRules,
                'spam_list_entries' => $spamLists,
                'messages' => $messages,
                'message_attachments' => $attachments,
            ],
            'files' => $fileChecksums,
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($targetDir . DIRECTORY_SEPARATOR . 'manifest.json', $json, LOCK_EX) === false) {
            throw new RuntimeException('Failed to write backup manifest.json.');
        }

        return [
            'bundleDir' => $targetDir,
            'mode' => $mode,
            'counts' => [
                'owners' => count($owners),
                'domains' => count($domains),
                'addresses' => count($addresses),
                'tombstones' => count($tombstones),
                'messages' => count($messages),
                'attachments' => count($attachments),
                'files' => count($fileChecksums),
            ],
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

            // Re-verify archive readability and inner manifest checksums
            $this->inspectArchive($finalPath, true);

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
     * @return array{format: string, manifestVersion: int, mode: string, createdAtUtc: string, counts: array<string, int>, checksumsVerified: bool}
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
     * @return array<string, int>
     */
    public function restoreBackup(string $bundleOrArchive, bool $wipeTargetTables = false): array
    {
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
            return $this->restoreExtractedDirectory($bundleDir, $wipeTargetTables);
        } finally {
            if ($tempDir !== null) {
                $this->removeDirectoryTree($tempDir);
            }
        }
    }

    /**
     * @return array{format: string, manifestVersion: int, mode: string, createdAtUtc: string, counts: array<string, int>, checksumsVerified: bool}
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

        $data = is_array($manifest['data'] ?? null) ? $manifest['data'] : [];
        $files = is_array($manifest['files'] ?? null) ? $manifest['files'] : [];

        if ($verifyChecksums && $files !== []) {
            $filesBase = realpath($bundleDir . DIRECTORY_SEPARATOR . 'files');
            if ($filesBase === false) {
                throw new RuntimeException('Backup files directory is missing.');
            }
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
            }
        }

        return [
            'format' => (string) $manifest['format'],
            'manifestVersion' => (int) ($manifest['manifestVersion'] ?? 1),
            'mode' => (string) ($manifest['mode'] ?? self::MODE_ESSENTIAL),
            'createdAtUtc' => (string) ($manifest['createdAtUtc'] ?? ''),
            'checksumsVerified' => $verifyChecksums,
            'counts' => [
                'owners' => count($data['owners'] ?? []),
                'domains' => count($data['mail_domains'] ?? []),
                'addresses' => count($data['mail_addresses'] ?? []),
                'tombstones' => count($data['address_tombstones'] ?? []),
                'policies' => count($data['system_policies'] ?? []),
                'messages' => count($data['messages'] ?? []),
                'attachments' => count($data['message_attachments'] ?? []),
                'files' => count($files),
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function restoreExtractedDirectory(string $bundleDir, bool $wipeTargetTables = false): array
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

        $data = $manifest['data'] ?? [];
        $files = $manifest['files'] ?? [];
        $filesBase = realpath($bundleDir . DIRECTORY_SEPARATOR . 'files');

        // Verify all file checksums and path safety before touching DB or storage
        $staged = [];
        foreach ($files as $key => $expectedSha) {
            $keyStr = (string) $key;
            $this->storage->resolveKeyPath($keyStr); // validates strict key format
            if ($filesBase === false) {
                throw new RuntimeException('Backup files directory is missing.');
            }
            $srcPath = $filesBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $keyStr);
            $realSrc = realpath($srcPath);
            if ($realSrc === false || !str_starts_with($realSrc, $filesBase . DIRECTORY_SEPARATOR) || !is_file($realSrc)) {
                throw new RuntimeException(sprintf('Missing or unsafe backup file "%s".', $keyStr));
            }
            $bytes = file_get_contents($realSrc);
            if ($bytes === false || !hash_equals((string) $expectedSha, hash('sha256', $bytes))) {
                throw new RuntimeException(sprintf('Checksum mismatch for backup file "%s".', $keyStr));
            }

            $ext = pathinfo($keyStr, PATHINFO_EXTENSION);
            $category = str_starts_with($keyStr, 'eml/') ? 'eml' : 'attachments';
            $tmp = $this->storage->stageBytes($category, $ext !== '' ? $ext : 'bin', $bytes);
            $staged[$keyStr] = $tmp;
        }

        $this->pdo->beginTransaction();
        try {
            if ($wipeTargetTables) {
                $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
                $tablesToWipe = ['message_attachments', 'messages', 'app_settings', 'address_tombstones', 'mail_addresses', 'mail_domains', 'owners'];
                if ($this->tableExists('system_policies')) {
                    $tablesToWipe[] = 'system_policies';
                }
                if ($this->tableExists('spam_rules')) {
                    $tablesToWipe[] = 'spam_rules';
                }
                if ($this->tableExists('spam_list_entries')) {
                    $tablesToWipe[] = 'spam_list_entries';
                }
                foreach ($tablesToWipe as $tbl) {
                    $this->pdo->exec("DELETE FROM {$tbl}");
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
            foreach ($data['mail_domains'] ?? [] as $row) {
                $this->insertRow('mail_domains', $row);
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
            if ($this->tableExists('system_policies')) {
                foreach ($data['system_policies'] ?? [] as $row) {
                    $this->insertRow('system_policies', $row);
                }
            }
            if ($this->tableExists('spam_rules')) {
                foreach ($data['spam_rules'] ?? [] as $row) {
                    $this->insertRow('spam_rules', $row);
                }
            }
            if ($this->tableExists('spam_list_entries')) {
                foreach ($data['spam_list_entries'] ?? [] as $row) {
                    $this->insertRow('spam_list_entries', $row);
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

        (new StorageQuotaService($this->pdo, ''))->reconcileCommittedBytes($this->storage->getUsedBytes());

        return [
            'owners' => count($data['owners'] ?? []),
            'domains' => count($data['mail_domains'] ?? []),
            'addresses' => count($data['mail_addresses'] ?? []),
            'tombstones' => count($data['address_tombstones'] ?? []),
            'messages' => count($data['messages'] ?? []),
            'attachments' => count($data['message_attachments'] ?? []),
            'files' => count($files),
        ];
    }

    private function tableExists(string $tableName): bool
    {
        try {
            $stmt = $this->pdo->prepare('SHOW TABLES LIKE :t');
            $stmt->execute(['t' => $tableName]);
            return $stmt->fetchColumn() !== false;
        } catch (Throwable) {
            return false;
        }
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
