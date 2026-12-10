<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Integration;

use LunvexMail\Address\AddressRepository;
use LunvexMail\Address\TtlPreset;
use LunvexMail\Admin\AuditLogService;
use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Admin\SystemCollectorService;
use LunvexMail\Auth\OwnerAuthService;
use LunvexMail\Backup\BackupCoordinator;
use LunvexMail\Backup\BackupService;
use LunvexMail\Backup\RcloneTransportInterface;
use LunvexMail\Config\AppConfig;
use LunvexMail\Database\Connection;
use LunvexMail\Database\Migrator;
use LunvexMail\Http\ApiRouter;
use LunvexMail\Mail\DeliveryService;
use LunvexMail\Mail\HtmlSanitizerService;
use LunvexMail\Mail\MessageClassifier;
use LunvexMail\Mail\MessageRepository;
use LunvexMail\Mail\MimeParserAdapter;
use LunvexMail\Mail\OtpExtractor;
use LunvexMail\Mail\RetentionService;
use LunvexMail\Mail\RspamdAdapterInterface;
use LunvexMail\Mail\SpamFilterService;
use LunvexMail\Migration\ImportService;
use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\FilesystemProbeInterface;
use LunvexMail\Storage\NativeFilesystemProbe;
use LunvexMail\Storage\StorageMetricsService;
use LunvexMail\Storage\StorageQuotaService;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseWorkflowTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $tmpDir = '';
    private AppConfig $config;

    protected function setUp(): void
    {
        $host = getenv('LUNVEX_TEST_DB_HOST');
        if (!is_string($host) || $host === '') {
            self::markTestSkipped('LUNVEX_TEST_DB_HOST is not configured.');
        }

        $port = (int) (getenv('LUNVEX_TEST_DB_PORT') ?: 3306);
        $dbName = (string) (getenv('LUNVEX_TEST_DB_NAME') ?: 'lunvex_test');
        $user = (string) (getenv('LUNVEX_TEST_DB_USER') ?: 'lunvex_app');
        $pass = (string) (getenv('LUNVEX_TEST_DB_PASSWORD') ?: 'test-app-password');

        $this->pdo = Connection::connect($host, $port, $dbName, $user, $pass);

        // Clean schema dynamically for deterministic test run across migrations
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $tblRow) {
            $name = str_replace('`', '', (string) $tblRow[0]);
            $kind = (string) $tblRow[1];
            if ($kind === 'VIEW') {
                $this->pdo->exec("DROP VIEW IF EXISTS `{$name}`");
            } else {
                $this->pdo->exec("DROP TABLE IF EXISTS `{$name}`");
            }
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_it_' . bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0750, true);

        $this->config = AppConfig::fromArray([
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_URL' => 'https://temp.example.test',
            'APP_SECRET' => str_repeat('k', 64),
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_HOST' => $host,
            'DB_PORT' => (string) $port,
            'DB_NAME' => $dbName,
            'DB_USER' => $user,
            'DB_PASSWORD' => $pass,
            'STORAGE_PATH' => $this->tmpDir . '/storage',
            'BACKUPS_PATH' => $this->tmpDir . '/backups',
            'LOGIN_MAX_ATTEMPTS' => '3',
            'LOGIN_LOCKOUT_SECONDS' => '60',
            'MAX_STORAGE_BYTES' => '10485760',
            'DISK_RESERVE_BYTES' => '0',
            'DISK_RESERVE_MIN_BYTES' => '0',
        ]);

        $migrator = new Migrator($this->pdo, dirname(__DIR__, 2) . '/migrations');
        $migrator->migrate();
        // Idempotent second run must apply nothing
        self::assertSame([], $migrator->migrate());
        $migrator->ensurePrimaryDomain('example.test');
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($this->tmpDir);
        }
    }

    public function testEndToEndLifecycleAuthAddressesDeliveryRetentionBackupAndImport(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);
        $storage = new FileStorage($this->config->storagePath, $this->config->maxStorageBytes);
        $auth = new OwnerAuthService($pdo, $this->config);
        $addrRepo = new AddressRepository($pdo);
        $msgRepo = new MessageRepository($pdo);
        $delivery = new DeliveryService(
            $pdo,
            $this->config,
            $storage,
            new MimeParserAdapter(),
            new HtmlSanitizerService(),
            new OtpExtractor(),
            new MessageClassifier(),
        );

        // 1. Owner provisioning + rate limiting
        $ownerId = $auth->createOrResetOwner('owner', 'StrongPass#2026!');
        for ($i = 0; $i < 3; $i++) {
            $bad = $auth->authenticate('owner', 'wrong-pass', '127.0.0.1');
            self::assertFalse($bad['ok']);
        }
        $locked = $auth->authenticate('owner', 'StrongPass#2026!', '127.0.0.1');
        self::assertFalse($locked['ok']);
        self::assertSame('AUTH_RATE_LIMITED', $locked['errorCode']);

        $ok = $auth->authenticate('owner', 'StrongPass#2026!', '127.0.0.2');
        self::assertTrue($ok['ok']);

        // Legacy rc.1 settings compatibility: missing reader_width defaults to compact while keeping custom values
        $auth->updateSettings($ownerId, ['locale' => 'ru', 'theme' => 'light', 'defaultTtl' => '7d']);
        $pdo->exec("DELETE FROM app_settings WHERE setting_key = 'reader_width'");
        $compatSettings = $auth->getSettings($ownerId);
        self::assertSame('compact', $compatSettings['readerWidth']);
        self::assertSame('ru', $compatSettings['locale']);
        self::assertSame('light', $compatSettings['theme']);

        $updatedSettings = $auth->updateSettings($ownerId, ['readerWidth' => 'full']);
        self::assertSame('full', $updatedSettings['readerWidth']);
        self::assertSame('ru', $updatedSettings['locale']);
        // Invalid readerWidth values are ignored cleanly
        $stillFull = $auth->updateSettings($ownerId, ['readerWidth' => 'invalid-mode']);
        self::assertSame('full', $stillFull['readerWidth']);
        // Reset back cleanly for remaining assertions
        $auth->updateSettings($ownerId, ['locale' => 'en', 'theme' => 'dark', 'readerWidth' => 'compact']);

        // 2. Address creation, never -> NULL, finite <-> never transitions, tombstone check
        $perm = $addrRepo->create($ownerId, 'example.test', false, 'perm-box', TtlPreset::Never, 'https://www.github.com/login');
        self::assertNull($perm['expiresAtUtc']);
        self::assertTrue($perm['isPermanent']);
        self::assertSame('github.com', $perm['siteDomain']);

        $temp = $addrRepo->create($ownerId, 'example.test', false, 'temp-box', TtlPreset::TenMinutes, null);
        self::assertNotNull($temp['expiresAtUtc']);
        self::assertFalse($temp['isPermanent']);

        // Switch temp -> never -> 1h
        $switchedNever = $addrRepo->updateTtl($ownerId, $temp['id'], TtlPreset::Never);
        self::assertNull($switchedNever['expiresAtUtc']);
        $switchedFinite = $addrRepo->updateTtl($ownerId, $temp['id'], TtlPreset::OneHour);
        self::assertNotNull($switchedFinite['expiresAtUtc']);

        // Postfix active recipient view check
        $activeCount = (int) $pdo->query("SELECT COUNT(*) FROM v_active_postfix_recipients WHERE full_address = 'perm-box@example.test'")->fetchColumn();
        self::assertSame(1, $activeCount);

        // 3. Delivery, multi-recipient independence, BCC envelope routing, deduplication
        $eml1 = "From: Security <sec@nordcloud.example>\r\n"
            . "To: other-alias@external.example\r\n"
            . "Subject: Your verification code: 551920\r\n"
            . "Message-ID: <shared-id@nordcloud.example>\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n\r\n"
            . "<p>Code: <b>551920</b></p><img src=\"https://track.example/px.gif\"><script>alert(1)</script>";

        $res1 = $delivery->deliver('perm-box@example.test', 'bounce@nordcloud.example', $eml1);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $res1['status']);

        // Same email delivered to temp-box (multi-recipient must not collapse across addresses)
        $res2 = $delivery->deliver('temp-box@example.test', 'bounce@nordcloud.example', $eml1);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $res2['status']);
        self::assertNotSame($res1['messageId'], $res2['messageId']);

        // Exact retry to perm-box -> duplicate
        $dup = $delivery->deliver('perm-box@example.test', 'bounce@nordcloud.example', $eml1);
        self::assertSame(DeliveryService::STATUS_DUPLICATE, $dup['status']);

        // Different body sharing the same Message-ID -> must still deliver!
        $emlDiffBodySameMsgId = str_replace('551920', '998877', $eml1);
        $res3 = $delivery->deliver('perm-box@example.test', 'bounce@nordcloud.example', $emlDiffBodySameMsgId);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $res3['status']);

        // Pause blocks delivery immediately + removes from v_active_postfix_recipients
        $addrRepo->setPaused($ownerId, $temp['id'], true);
        $pausedView = (int) $pdo->query("SELECT COUNT(*) FROM v_active_postfix_recipients WHERE full_address = 'temp-box@example.test'")->fetchColumn();
        self::assertSame(0, $pausedView);
        $rejPaused = $delivery->deliver('temp-box@example.test', 'b@example.test', $eml1);
        self::assertSame(DeliveryService::STATUS_REJECTED_RECIPIENT, $rejPaused['status']);
        $addrRepo->setPaused($ownerId, $temp['id'], false);

        // 4. Pin message #2 on temp-box, add another unpinned message on temp-box, then expire temp-box and run retention
        $msgRepo->setPinned($ownerId, (int) $res2['messageId'], true);
        $emlUnpinned = "From: Shop <shop@example.test>\r\nTo: temp-box@example.test\r\nSubject: Order #12345\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nOrder shipped.";
        $resUnpinned = $delivery->deliver('temp-box@example.test', 'shop@example.test', $emlUnpinned);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $resUnpinned['status']);

        // Force temp-box expiration in UTC past
        $pdo->exec("UPDATE mail_addresses SET expires_at = '2020-01-01 00:00:00' WHERE id = " . (int) $temp['id']);
        self::assertSame(
            DeliveryService::STATUS_REJECTED_RECIPIENT,
            $delivery->deliver('temp-box@example.test', 'x@example.test', $emlUnpinned)['status']
        );

        $retention = new RetentionService($pdo, $storage);
        $cleanupReport = $retention->runCleanup();
        self::assertSame(1, $cleanupReport['deletedMessages']);
        // Pinned message on expired temp-box survived!
        self::assertNotNull($msgRepo->getMessage($ownerId, (int) $res2['messageId']));
        // Unpinned message on expired temp-box was removed!
        self::assertNull($msgRepo->getMessage($ownerId, (int) $resUnpinned['messageId']));
        // Permanent address messages are untouched
        self::assertNotNull($msgRepo->getMessage($ownerId, (int) $res1['messageId']));

        // 5. Essential Backup & Restore into clean DB
        $backupDir = $this->tmpDir . '/backup-essential';
        $backupSvc = new BackupService($pdo, $storage);
        $bk = $backupSvc->createBackup($backupDir, BackupService::MODE_ESSENTIAL);
        self::assertSame(1, $bk['counts']['messages']); // only the 1 pinned message

        $restoredCounts = $backupSvc->restoreBackup($backupDir, true);
        self::assertSame(1, $restoredCounts['messages']);
        self::assertNotNull($msgRepo->getMessage($ownerId, (int) $res2['messageId']));

        // 6. Neutral Migration Import (dry-run + actual + idempotent repeat + path traversal rejection)
        $bundleDir = $this->tmpDir . '/import-bundle';
        mkdir($bundleDir . '/files', 0750, true);
        $attBytes = 'imported attachment payload';
        file_put_contents($bundleDir . '/files/note.txt', $attBytes);

        $bundle = [
            'format' => 'lunvex-export-v1',
            'exportedAtUtc' => '2026-12-01T12:00:00Z',
            'domains' => [['domain' => 'example.test', 'isActive' => true, 'isPrimary' => true]],
            'addresses' => [[
                'fullAddress' => 'legacy-keep@example.test',
                'domain' => 'example.test',
                'localPart' => 'legacy-keep',
                'siteDomain' => 'legacy.example',
                'ttlPreset' => 'never',
                'status' => 'active',
                'createdAtUtc' => '2026-01-01T00:00:00Z',
                'expiresAtUtc' => null,
            ]],
            'tombstones' => [[
                'fullAddress' => 'retired-old@example.test',
                'domain' => 'example.test',
                'reason' => 'deleted',
                'recordedAtUtc' => '2026-06-01T00:00:00Z',
            ]],
            'messages' => [[
                'externalKey' => 'legacy-msg-1',
                'recipientAddress' => 'legacy-keep@example.test',
                'senderAddress' => 'hello@legacy.example',
                'senderName' => 'Legacy Sender',
                'subject' => 'Imported OTP: 445566',
                'textBody' => 'Your confirmation code is 445566.',
                'rawHtmlBody' => '<p>Hi</p><script>alert(1)</script>',
                'isPinned' => true,
                'isRead' => true,
                'receivedAtUtc' => '2026-11-01T09:00:00Z',
                'attachments' => [[
                    'filename' => 'note.txt',
                    'mimeType' => 'text/plain',
                    'sizeBytes' => strlen($attBytes),
                    'sha256' => hash('sha256', $attBytes),
                    'relPath' => 'files/note.txt',
                ]],
            ]],
        ];
        file_put_contents($bundleDir . '/bundle.json', json_encode($bundle, JSON_THROW_ON_ERROR));

        $importer = new ImportService($pdo, $storage, new HtmlSanitizerService(), new OtpExtractor(), new MessageClassifier());
        $dry = $importer->import($bundleDir, true);
        self::assertTrue($dry['dryRun']);
        self::assertSame([], $dry['errors']);
        self::assertSame(1, $dry['counts']['messagesCreated']);

        $actual = $importer->import($bundleDir, false);
        self::assertSame([], $actual['errors']);
        self::assertSame(1, $actual['counts']['messagesCreated']);
        self::assertSame(1, $actual['counts']['attachmentsCreated']);

        // Second import is idempotent
        $repeat = $importer->import($bundleDir, false);
        self::assertSame(1, $repeat['counts']['messagesSkipped']);
        self::assertSame(0, $repeat['counts']['messagesCreated']);

        // Unauthenticated API check
        $router = new ApiRouter($this->config, $auth, $addrRepo, $msgRepo, $storage);
        $unauthResp = $router->handle('GET', '/api/addresses', [], [], null, '127.0.0.1');
        self::assertSame(401, $unauthResp->statusCode);
    }

    public function testPolicyQuotaReservationAndStoreRawEmlToggle(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);

        $constrainedConfig = AppConfig::fromArray([
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_URL' => 'https://temp.example.test',
            'APP_SECRET' => str_repeat('q', 64),
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_HOST' => $this->config->dbHost,
            'DB_PORT' => (string) $this->config->dbPort,
            'DB_NAME' => $this->config->dbName,
            'DB_USER' => $this->config->dbUser,
            'DB_PASSWORD' => $this->config->dbPassword,
            'STORAGE_PATH' => $this->tmpDir . '/storage',
            'BACKUPS_PATH' => $this->tmpDir . '/backups',
            'MAX_STORAGE_BYTES' => '20971520',
            'STORAGE_QUOTA_CEILING_BYTES' => '52428800',
            'DISK_RESERVE_BYTES' => '1048576',
            'DISK_RESERVE_MIN_BYTES' => '1048576',
        ]);

        $storage = new FileStorage($constrainedConfig->storagePath, $constrainedConfig->maxStorageBytes);
        $audit = new AuditLogService($pdo);
        $events = new EventLogger($pdo);
        $policyService = new PolicyService($pdo, $constrainedConfig, $audit, $events);
        $auth = new OwnerAuthService($pdo, $constrainedConfig);
        $ownerId = $auth->createOrResetOwner('owner', 'TestOwner#2026!');

        $addrRepo = new AddressRepository($pdo);
        $addr = $addrRepo->create($ownerId, 'example.test', false, 'quota-box', TtlPreset::Never, null);

        $lowDiskProbe = new class implements FilesystemProbeInterface {
            public function getTotalSpace(string $path): ?int
            {
                return 60_000_000;
            }

            public function getFreeSpace(string $path): ?int
            {
                return 40_000_000; // minus 1 MiB reserve (~38.9 MiB free)
            }

            public function getDeviceId(string $path): int|string|null
            {
                return 1;
            }

            public function getDirectorySizeBytes(string $path): int
            {
                return 0;
            }
        };

        $metrics = new StorageMetricsService($constrainedConfig, $lowDiskProbe);
        $quotaService = new StorageQuotaService($pdo, $constrainedConfig->storagePath, $lowDiskProbe);

        $delivery = new DeliveryService(
            $pdo,
            $constrainedConfig,
            $storage,
            new MimeParserAdapter(),
            new HtmlSanitizerService(),
            new OtpExtractor(),
            new MessageClassifier(),
            $policyService,
            $quotaService,
            $events,
        );

        // Deliver first email WITH storeRawEml=true
        $raw1 = "From: a@example.org\r\nTo: quota-box@example.test\r\nSubject: First Raw\r\nMessage-ID: <q1@example.org>\r\n\r\nCode 112233\r\n";
        $res1 = $delivery->deliver('quota-box@example.test', 'a@example.org', $raw1);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $res1['status']);

        // Disable storeRawEml via PolicyService and confirm audit log created and second email omits raw_eml_key while keeping first EML intact
        $policyService->updateSection($ownerId, PolicyService::SECTION_MAIL, ['storeRawEml' => false], '127.0.0.1', $metrics, $storage);
        $raw2 = "From: b@example.org\r\nTo: quota-box@example.test\r\nSubject: Second NoRaw\r\nMessage-ID: <q2@example.org>\r\n\r\nBody only\r\n";
        $res2 = $delivery->deliver('quota-box@example.test', 'b@example.org', $raw2);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $res2['status']);

        $msgRepo = new MessageRepository($pdo);
        $msg1 = $msgRepo->getMessage($ownerId, (int) $res1['messageId']);
        $msg2 = $msgRepo->getMessage($ownerId, (int) $res2['messageId']);
        self::assertTrue($msg1['hasRawEml']);
        self::assertFalse($msg2['hasRawEml']);

        // Ceiling enforcement (> STORAGE_QUOTA_CEILING_BYTES 50 MiB)
        try {
            $policyService->updateSection($ownerId, PolicyService::SECTION_STORAGE, ['quotaBytes' => 60_000_000], '127.0.0.1', $metrics, $storage);
            self::fail('Expected QUOTA_ABOVE_CEILING');
        } catch (RuntimeException $e) {
            self::assertSame('QUOTA_ABOVE_CEILING', $e->getMessage());
        }

        // Disk reserve enforcement (> free - reserve ~ 38.95 MiB)
        try {
            $policyService->updateSection($ownerId, PolicyService::SECTION_STORAGE, ['quotaBytes' => 45_000_000], '127.0.0.1', $metrics, $storage);
            self::fail('Expected QUOTA_EXCEEDS_DISK');
        } catch (RuntimeException $e) {
            self::assertSame('QUOTA_EXCEEDS_DISK', $e->getMessage());
        }

        // Valid update to 15 MiB and verify concurrent reservation blocking
        $updatedPolicy = $policyService->updateSection($ownerId, PolicyService::SECTION_STORAGE, ['quotaBytes' => 15_728_640, 'warningThresholdPercent' => 75, 'criticalThresholdPercent' => 90], '127.0.0.1', $metrics, $storage);
        self::assertSame(15_728_640, $updatedPolicy['storage']['quotaBytes']);

        // First reservation grabs almost entire remaining 15 MiB quota
        $r1 = $quotaService->reserveForIngest(15_700_000, 15_728_640, 1_048_576);
        self::assertTrue($r1['ok']);
        // Overlapping concurrent reservation must fail cleanly
        $r2 = $quotaService->reserveForIngest(100_000, 15_728_640, 1_048_576);
        self::assertFalse($r2['ok']);
        // Releasing reservation allows next attempt
        $quotaService->releaseReservation($r1['token']);
        $r3 = $quotaService->reserveForIngest(100_000, 15_728_640, 1_048_576);
        self::assertTrue($r3['ok']);
        $quotaService->releaseReservation($r3['token']);

        // System status uses dynamic updated quota & warning threshold
        $sys = $msgRepo->getSystemStatus($ownerId, $storage, $policyService, $metrics);
        self::assertSame(15_728_640, $sys['storageLimitBytes']);
        self::assertSame(75, $sys['storageWarningThresholdPercent']);
        self::assertSame(90, $sys['storageCriticalThresholdPercent']);

        // Verify audit logs recorded changes without leaking secrets
        $auditRows = $audit->listLogs(1, 10);
        self::assertGreaterThanOrEqual(2, $auditRows['total']);
        self::assertSame('owner', $auditRows['items'][0]['actor']);
    }

    public function testBackupCoordinatorArchiveUploadFailureIsolationVerifyAndRestore(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);

        $auth = new OwnerAuthService($pdo, $this->config);
        $ownerId = $auth->createOrResetOwner('owner', 'TestOwner#2026!');
        $addrRepo = new AddressRepository($pdo);
        $addr = $addrRepo->create($ownerId, 'example.test', false, 'bk-box', TtlPreset::Never, null);

        $storage = new FileStorage($this->config->storagePath, $this->config->maxStorageBytes);
        $delivery = new DeliveryService(
            $pdo,
            $this->config,
            $storage,
            new MimeParserAdapter(),
            new HtmlSanitizerService(),
            new OtpExtractor(),
            new MessageClassifier()
        );
        $raw = "From: svc@example.org\r\nTo: bk-box@example.test\r\nSubject: Backup Target\r\nMessage-ID: <bk1@example.org>\r\n\r\nYour verification code is 998877\r\n";
        $del = $delivery->deliver('bk-box@example.test', 'svc@example.org', $raw);
        $msgRepo = new MessageRepository($pdo);
        $msgRepo->setPinned($ownerId, (int) $del['messageId'], true);

        $audit = new AuditLogService($pdo);
        $events = new EventLogger($pdo);
        $policyService = new PolicyService($pdo, $this->config, $audit, $events);
        $backupService = new BackupService($pdo, $storage);

        $remoteVaultDir = $this->tmpDir . '/mock-remote';
        mkdir($remoteVaultDir, 0750, true);

        // Phase 1: Failing remote transport must leave local verified archive intact and queue retry
        $failingTransport = new class implements RcloneTransportInterface {
            public function isConfigured(): bool { return true; }
            public function testDestination(): array
            {
                return ['ok' => false, 'status' => 'unavailable', 'remoteName' => 'gdrive-crypt:Lunvex-Mail/backups', 'quotaTotalBytes' => null, 'quotaUsedBytes' => null, 'quotaFreeBytes' => null, 'error' => 'Simulated Drive outage'];
            }
            public function uploadVerifiedArchive(string $localArchivePath, string $archiveSha256, string $backupUid, bool $verifyAfterUpload): array
            {
                return ['ok' => false, 'remoteObjectName' => null, 'verified' => false, 'error' => 'Simulated upload timeout'];
            }
            public function downloadAndVerify(string $remoteObjectName, string $expectedSha256, string $targetLocalPath): array
            {
                return ['ok' => false, 'localPath' => null, 'sha256' => null, 'error' => 'Unavailable'];
            }
            public function deleteRemoteObject(string $remoteObjectName): bool { return false; }
        };

        $coordFail = new BackupCoordinator($pdo, $this->config, $storage, $policyService, $backupService, $failingTransport, $events, $audit);
        $enq1 = $coordFail->enqueueBackup($ownerId, BackupService::MODE_ESSENTIAL, 'manual', 'manual', true);
        $coordFail->processPendingJobs(1);

        $run1 = $coordFail->findRunById($enq1['backupId']);
        self::assertNotNull($run1);
        self::assertSame('verified', $run1['local_status']);
        self::assertSame('passed', $run1['verify_status']);
        self::assertSame('failed', $run1['remote_status']);
        $localArchive = $coordFail->resolveSafeLocalArchive((string) $run1['local_rel_path']);
        self::assertNotNull($localArchive);
        self::assertFileExists($localArchive);

        // Phase 2: Recover remote transport, test connection, retry upload, delete local copy & verify remote download/checksum
        $workingTransport = new class ($remoteVaultDir) implements RcloneTransportInterface {
            public function __construct(private readonly string $vault) {}
            public function isConfigured(): bool { return true; }
            public function testDestination(): array
            {
                return ['ok' => true, 'status' => 'connected', 'remoteName' => 'gdrive-crypt:Lunvex-Mail/backups', 'quotaTotalBytes' => 15_000_000_000, 'quotaUsedBytes' => 1_000_000, 'quotaFreeBytes' => 14_999_000_000, 'error' => null];
            }
            public function uploadVerifiedArchive(string $localArchivePath, string $archiveSha256, string $backupUid, bool $verifyAfterUpload): array
            {
                copy($localArchivePath, $this->vault . '/' . $backupUid . '.tar.gz');
                return ['ok' => true, 'remoteObjectName' => $backupUid, 'verified' => true, 'error' => null];
            }
            public function downloadAndVerify(string $remoteObjectName, string $expectedSha256, string $targetLocalPath): array
            {
                $src = $this->vault . '/' . $remoteObjectName . '.tar.gz';
                if (!is_file($src)) return ['ok' => false, 'localPath' => null, 'sha256' => null, 'error' => 'Missing'];
                copy($src, $targetLocalPath);
                return ['ok' => true, 'localPath' => $targetLocalPath, 'sha256' => hash_file('sha256', $targetLocalPath), 'error' => null];
            }
            public function deleteRemoteObject(string $remoteObjectName): bool
            {
                return @unlink($this->vault . '/' . $remoteObjectName . '.tar.gz');
            }
        };

        $coordOk = new BackupCoordinator($pdo, $this->config, $storage, $policyService, $backupService, $workingTransport, $events, $audit);
        $coordOk->enqueueJob(BackupCoordinator::JOB_TEST_DESTINATION, [], $ownerId, 1);
        // Set retry job next_attempt_at to UTC_TIMESTAMP() so immediate test run claims it
        $pdo->exec("UPDATE admin_jobs SET next_attempt_at = UTC_TIMESTAMP() WHERE job_type = 'backup_retry_upload'");
        $coordOk->processPendingJobs(5);

        $run1After = $coordOk->findRunById($enq1['backupId']);
        self::assertSame('verified', $run1After['remote_status']);
        self::assertSame(1, (int) $run1After['is_protected_last_good']);

        $summary = $coordOk->getUiSummary();
        self::assertSame('connected', $summary['destinations']['gdrive_crypt']['status']);

        // Remote-only verification drill (remove local archive temporarily and verify remote copy decodes/hashes cleanly)
        $archiveCopy = $this->tmpDir . '/restore-source.tar.gz';
        copy($localArchive, $archiveCopy);
        @unlink($localArchive);
        $coordOk->enqueueJob(BackupCoordinator::JOB_VERIFY_BACKUP, ['backupId' => $enq1['backupId']], $ownerId, 1);
        $coordOk->processPendingJobs(1);
        $run1VerifiedRemote = $coordOk->findRunById($enq1['backupId']);
        self::assertSame('passed', $run1VerifiedRemote['verify_status']);

        // Restore .tar.gz onto wiped database & clean storage, verifying pinned message returns
        $restoredCounts = $backupService->restoreBackup($archiveCopy, true);
        self::assertSame(1, $restoredCounts['messages']);
        $restoredMsg = $msgRepo->getMessage($ownerId, (int) $del['messageId']);
        self::assertNotNull($restoredMsg);
        self::assertSame('998877', $restoredMsg['otpCode']);
    }

    public function testAntispamQuarantineManualRescueRulesRspamdAndRetention(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);

        $auth = new OwnerAuthService($pdo, $this->config);
        $ownerId = $auth->createOrResetOwner('owner', 'TestOwner#2026!');
        $addrRepo = new AddressRepository($pdo);
        $perm = $addrRepo->create($ownerId, 'example.test', false, 'spam-box', TtlPreset::Never, null);

        $audit = new AuditLogService($pdo);
        $events = new EventLogger($pdo);
        $policyService = new PolicyService($pdo, $this->config, $audit, $events);
        $spamFilter = new SpamFilterService($pdo);
        $storage = new FileStorage($this->config->storagePath, $this->config->maxStorageBytes);
        $msgRepo = new MessageRepository($pdo);

        // Configure blocklist domain & allowlist exception with From-header vs envelope semantics
        $spamFilter->addListEntry('block', 'domain', 'spammy.example', true, 'both', 'Blocked spammer domain');
        $spamFilter->addListEntry('allow', 'email', 'vip@sub.spammy.example', true, 'from_header', 'Allow VIP From header');
        $rule = $spamFilter->createRule([
            'name' => 'Promo quarantine',
            'priority' => 50,
            'targetField' => 'subject',
            'matchMode' => 'contains',
            'pattern' => 'lottery winner',
            'action' => 'quarantine',
        ]);

        // Synthetic test verifies allowlist precedence + authBypassPrevented flag on From-header match
        $polSpam = $policyService->getEffectivePolicy()['spam'];
        $evalVip = $spamFilter->evaluate('bounce@other.org', 'vip@sub.spammy.example', 'Monthly alert', 'Hello', '', $polSpam, null, null, false);
        self::assertFalse($evalVip['isSpam']);
        self::assertSame('allowlist', $evalVip['source']);
        self::assertTrue($evalVip['authBypassPrevented']);

        // Degraded Rspamd mock must still deliver mail without error, while mock high score quarantines
        $rspamdDegraded = new class implements RspamdAdapterInterface {
            public function isConfigured(): bool { return true; }
            public function probeHealth(): array { return ['configured' => true, 'status' => 'degraded', 'version' => null, 'error' => 'Timeout']; }
            public function scanMessage(string $rawEml, string $envelopeSender, string $envelopeRecipient): array
            {
                return ['status' => 'degraded', 'score' => null, 'threshold' => null, 'action' => null, 'symbols' => [], 'authResults' => null, 'error' => 'Connection refused'];
            }
        };

        $policyService->updateSection($ownerId, PolicyService::SECTION_SPAM, ['rspamdEnabled' => true, 'quarantineThreshold' => 5.0]);

        $delivery = new DeliveryService(
            $pdo,
            $this->config,
            $storage,
            new MimeParserAdapter(),
            new HtmlSanitizerService(),
            new OtpExtractor(),
            new MessageClassifier(),
            $policyService,
            new StorageQuotaService($pdo, $this->config->storagePath),
            $events,
            $spamFilter,
            $rspamdDegraded,
        );

        // Deliver OTP message matching custom spam rule: goes to Spam while preserving category=otp, excluded from Inbox & OTP banner
        $spamOtpEml = "From: promo@bad.example\r\nTo: spam-box@example.test\r\nSubject: Lottery winner verification\r\nMessage-ID: <sp1@bad.example>\r\n\r\nYour verification code is 554433\r\n";
        $delSpam = $delivery->deliver('spam-box@example.test', 'promo@bad.example', $spamOtpEml);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $delSpam['status']);

        $inbox = $msgRepo->listMessages($ownerId, ['spamOnly' => false]);
        self::assertSame(0, $inbox['total']);
        self::assertSame(1, $inbox['spamTotal']);
        self::assertNull($inbox['latestOtp']);

        $spamList = $msgRepo->listMessages($ownerId, ['spamOnly' => true]);
        self::assertSame(1, $spamList['total']);
        self::assertSame('otp', $spamList['items'][0]['category']);
        self::assertTrue($spamList['items'][0]['isSpam']);

        // Rescue manually ("Not spam") and ensure rescan preserves manual override!
        $rescued = $msgRepo->setSpam($ownerId, (int) $delSpam['messageId'], false);
        self::assertFalse($rescued['isSpam']);
        self::assertSame('not_spam', $rescued['spamManualOverride']);

        $rescan = $spamFilter->rescanExistingMessages($ownerId, $policyService->getEffectivePolicy()['spam']);
        self::assertSame(1, $rescan['skippedManualOverride']);
        $afterRescan = $msgRepo->getMessage($ownerId, (int) $delSpam['messageId']);
        self::assertFalse($afterRescan['isSpam']);

        // Test Rspamd real scoring + SPF/DKIM/DMARC telemetry + optInSmtpReject
        $rspamdLive = new class implements RspamdAdapterInterface {
            public function isConfigured(): bool { return true; }
            public function probeHealth(): array { return ['configured' => true, 'status' => 'connected', 'version' => '3.8', 'error' => null]; }
            public function scanMessage(string $rawEml, string $envelopeSender, string $envelopeRecipient): array
            {
                return [
                    'status' => 'ok',
                    'score' => 7.2,
                    'threshold' => 5.0,
                    'action' => 'add header',
                    'symbols' => ['BAYES_SPAM', 'R_SPF_ALLOW', 'R_DKIM_ALLOW'],
                    'authResults' => ['spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'none', 'trustedSource' => 'rspamd_milter'],
                    'error' => null,
                ];
            }
        };
        $deliveryLive = new DeliveryService(
            $pdo,
            $this->config,
            $storage,
            new MimeParserAdapter(),
            new HtmlSanitizerService(),
            new OtpExtractor(),
            new MessageClassifier(),
            $policyService,
            new StorageQuotaService($pdo, $this->config->storagePath),
            $events,
            $spamFilter,
            $rspamdLive,
        );
        $rspRes = $deliveryLive->deliver('spam-box@example.test', 'news@random.example', "From: news@random.example\r\nTo: spam-box@example.test\r\nSubject: Neutral text\r\nMessage-ID: <sp2@random.example>\r\n\r\nBody text\r\n");
        $rspMsg = $msgRepo->getMessage($ownerId, (int) $rspRes['messageId']);
        self::assertTrue($rspMsg['isSpam']);
        self::assertSame('rspamd', $rspMsg['spamSource']);
        self::assertSame('pass', $rspMsg['authResults']['spf']);

        // Retention address limits & spam retention cleanup protecting pinned archive
        $policyService->updateSection($ownerId, PolicyService::SECTION_RETENTION, [
            'maxActiveAddresses' => 1,
            'extraReservedLocalParts' => ['honeypot'],
            'spamRetentionDays' => 1,
        ]);
        try {
            $addrRepo->create($ownerId, 'example.test', false, 'second-box', TtlPreset::OneHour, null, 10, ['honeypot'], 1);
            self::fail('Expected MAX_ACTIVE_ADDRESSES_REACHED');
        } catch (RuntimeException $e) {
            self::assertSame('MAX_ACTIVE_ADDRESSES_REACHED', $e->getMessage());
        }

        // Backdate spam message 3 days; confirm unpinned deleted & pinned spam stays protected
        $pdo->exec('UPDATE messages SET received_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3 DAY) WHERE id = ' . (int) $rspRes['messageId']);
        $retService = new RetentionService($pdo, $storage, $policyService, $events);
        $preview = $retService->previewCleanup();
        self::assertSame(1, $preview['spamMessages']);
        $cleanReport = $retService->runCleanup();
        self::assertSame(1, $cleanReport['deletedSpamMessages']);
        self::assertNotNull($msgRepo->getMessage($ownerId, (int) $delSpam['messageId']));
    }

    public function testSystemCollectorTelemetryEventFilteringAndSessionRevocation(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);

        $auth = new OwnerAuthService($pdo, $this->config);
        $ownerId = $auth->createOrResetOwner('owner', 'TestOwner#2026!');

        $events = new EventLogger($pdo);
        $audit = new AuditLogService($pdo);

        // Secret keys must never leak in audit/event context JSON
        $events->log(EventLogger::CHANNEL_AUTH, EventLogger::SEVERITY_WARNING, 'AUTH_LOGIN_FAILED', 'Wrong password attempt', [
            'clientIp' => '198.51.100.7',
            'password' => 'SuperSecretPassword!',
            'token' => 'tok-123456',
        ]);
        $events->log(EventLogger::CHANNEL_BACKUP, EventLogger::SEVERITY_INFO, 'BACKUP_OK', 'Backup finished cleanly', [
            'mode' => 'essential',
        ]);
        $audit->record($ownerId, 'policy.mail.update', 'policy', 'mail', ['maxMessageBytes' => 1000], ['maxMessageBytes' => 2000], '198.51.100.7');

        $filteredEvents = $events->listEvents(1, 20, 'auth', 'warning', 'Wrong');
        self::assertSame(1, $filteredEvents['total']);
        self::assertSame('AUTH_LOGIN_FAILED', $filteredEvents['items'][0]['eventCode']);
        self::assertSame('[REDACTED]', $filteredEvents['items'][0]['context']['password'] ?? null);
        self::assertSame('[REDACTED]', $filteredEvents['items'][0]['context']['token'] ?? null);

        $auditList = $audit->listLogs(1, 20, 'policy.mail');
        self::assertSame(1, $auditList['total']);
        self::assertSame('policy.mail.update', $auditList['items'][0]['action']);

        // Retention pruning cleans events older than threshold while keeping recent ones
        $pdo->exec('UPDATE system_events SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 120 DAY) WHERE event_code = \'BACKUP_OK\'');
        $pruned = $events->pruneOlderThanDays(90);
        self::assertSame(1, $pruned);
        self::assertSame(1, $events->listEvents(1, 20)['total']);

        // Collector safely saves snapshot and reports 'unknown' honestly for unobservable services
        $collector = new SystemCollectorService($pdo, $this->config, dirname(__DIR__, 2), null);
        $beforeCollect = $collector->getSystemSummary();
        self::assertFalse($beforeCollect['collectorAvailable']);
        self::assertSame('unknown', $beforeCollect['postfixQueue']['status']);
        self::assertSame('active', $beforeCollect['services']['mariadb']);

        $collected = $collector->collectAndSave();
        self::assertArrayHasKey('services', $collected);
        $afterCollect = $collector->getSystemSummary();
        self::assertTrue($afterCollect['collectorAvailable']);
        self::assertNotNull($afterCollect['collectedAtUtc']);
        self::assertIsInt($afterCollect['dbSizeBytes']);
        self::assertGreaterThan(0, $afterCollect['dbSizeBytes']);

        // Owner auth epoch bumps cleanly
        self::assertSame(1, $auth->getOwnerAuthEpoch($ownerId));
        $newEpoch = $auth->revokeOtherSessions($ownerId);
        self::assertSame(2, $newEpoch);
        self::assertSame(2, $auth->getOwnerAuthEpoch($ownerId));
    }

    public function testStageEReaderSettingsHtmlOtpDeliveryAndCrudOnlyMigrator(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);

        // Routine re-run of Migrator when up-to-date must succeed without CREATE/ALTER/DROP DDL
        $migrationsDir = dirname(__DIR__, 2) . '/migrations';
        $migrator = new Migrator($pdo, $migrationsDir);
        self::assertSame([], $migrator->migrate());

        $auth = new OwnerAuthService($pdo, $this->config);
        $ownerId = $auth->createOrResetOwner('owner', 'TestOwner#2026!');
        $updatedSettings = $auth->updateSettings($ownerId, [
            'fontSize' => 'large',
            'density' => 'compact',
            'readerWidth' => 'full',
        ]);
        self::assertSame('large', $updatedSettings['fontSize']);
        self::assertSame('125', $updatedSettings['uiScale']);
        self::assertSame('compact', $updatedSettings['density']);
        self::assertSame('full', $updatedSettings['readerWidth']);

        $scaledSettings = $auth->updateSettings($ownerId, ['uiScale' => '150']);
        self::assertSame('150', $scaledSettings['uiScale']);
        self::assertSame('compact', $scaledSettings['density']);
        $auth->updateSettings($ownerId, ['uiScale' => '100', 'density' => 'comfortable', 'readerWidth' => 'compact']);

        // HTML-only OTP delivery with block heading break and bare "Use code" must extract 619402 cleanly
        $addrRepo = new AddressRepository($pdo);
        $addr = $addrRepo->create($ownerId, 'example.test', false, 'stage-e', TtlPreset::Never, null);
        $audit = new AuditLogService($pdo);
        $events = new EventLogger($pdo);
        $policyService = new PolicyService($pdo, $this->config, $audit, $events);
        $storage = new FileStorage($this->config->storagePath, $this->config->maxStorageBytes);
        $msgRepo = new MessageRepository($pdo);
        $delivery = new DeliveryService(
            $pdo,
            $this->config,
            $storage,
            new MimeParserAdapter(),
            new HtmlSanitizerService(),
            new OtpExtractor(),
            new MessageClassifier(),
            $policyService,
            new StorageQuotaService($pdo, $this->config->storagePath),
            $events,
            new SpamFilterService($pdo),
            null,
        );

        $htmlOtpEml = "From: sec@service.example\r\nTo: stage-e@example.test\r\nSubject: RC2 Dark Theme Short HTML — 619402\r\nMessage-ID: <stage-e-otp@service.example>\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n<html><body><h2>Security Code</h2><p>Use code 619402 to sign in.</p></body></html>\r\n";
        $otpRes = $delivery->deliver('stage-e@example.test', 'sec@service.example', $htmlOtpEml);
        self::assertSame('delivered', $otpRes['status']);
        $otpMsg = $msgRepo->getMessage($ownerId, (int) $otpRes['messageId']);
        self::assertSame('619402', $otpMsg['otpCode']);
        self::assertSame('otp', $otpMsg['category']);

        $contractEml = "From: legal@vendor.example\r\nTo: stage-e@example.test\r\nSubject: Commercial Service Agreement\r\nMessage-ID: <stage-e-contract@vendor.example>\r\n\r\nAttached is our commercial agreement referencing your vendor account code 5654161 for archival review.\r\n";
        $contractRes = $delivery->deliver('stage-e@example.test', 'legal@vendor.example', $contractEml);
        $contractMsg = $msgRepo->getMessage($ownerId, (int) $contractRes['messageId']);
        self::assertNull($contractMsg['otpCode']);
        self::assertSame('other', $contractMsg['category']);
    }

    public function testUpgradeFromV100RollbackActivityAndNonDestructiveReUpgradeQuotaReconcile(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);

        // Reset DB to v1.0.0 (only migration 001_initial_schema.sql)
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $tblRow) {
            $name = str_replace('`', '', (string) $tblRow[0]);
            $kind = (string) $tblRow[1];
            $pdo->exec($kind === 'VIEW' ? "DROP VIEW IF EXISTS `{$name}`" : "DROP TABLE IF EXISTS `{$name}`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $v1Migrations = $this->tmpDir . '/v1_migrations';
        mkdir($v1Migrations, 0750, true);
        copy(dirname(__DIR__, 2) . '/migrations/001_initial_schema.sql', $v1Migrations . '/001_initial_schema.sql');

        $v1Migrator = new Migrator($pdo, $v1Migrations);
        self::assertSame(['001_initial_schema'], $v1Migrator->migrate());
        $v1Migrator->ensurePrimaryDomain('example.test');

        $auth = new OwnerAuthService($pdo, $this->config);
        $ownerId = $auth->createOrResetOwner('owner', 'TestOwner#2026!');
        $domainId = (int) $pdo->query("SELECT id FROM mail_domains WHERE domain = 'example.test' LIMIT 1")->fetchColumn();
        $pdo->prepare(
            "INSERT INTO mail_addresses (owner_id, domain_id, local_part, full_address, ttl_preset, status, created_at, updated_at, expires_at)
             VALUES (:oid, :did, 'v1-perm', 'v1-perm@example.test', 'never', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP(), NULL)"
        )->execute(['oid' => $ownerId, 'did' => $domainId]);
        $permAddrId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO address_tombstones (full_address, domain_id, original_address_id, reason, recorded_at)
             VALUES ('v1-perm@example.test', :did, :aid, 'issued', UTC_TIMESTAMP())"
        )->execute(['did' => $domainId, 'aid' => $permAddrId]);
        $permAddr = ['id' => $permAddrId];

        $storage = new FileStorage($this->config->storagePath, $this->config->maxStorageBytes);
        $storage->ensureDirectoryStructure();

        // Insert two v1.0.0 messages + real EML/attachment files on disk
        $emlPinned = "From: a@example.org\r\nSubject: Pinned V100\r\n\r\nPinned body bytes";
        $emlTransient = "From: b@example.org\r\nSubject: Transient V100\r\n\r\nTemp body to delete later";
        $attContent = str_repeat('A', 2048);
        $sPinned = $storage->stageBytes('eml', 'eml', $emlPinned);
        $storage->promoteStaged($sPinned['stagingPath'], $sPinned['targetKey']);
        $keyPinned = $sPinned['targetKey'];

        $sTransient = $storage->stageBytes('eml', 'eml', $emlTransient);
        $storage->promoteStaged($sTransient['stagingPath'], $sTransient['targetKey']);
        $keyTransient = $sTransient['targetKey'];

        $sAtt = $storage->stageBytes('attachments', 'bin', $attContent);
        $storage->promoteStaged($sAtt['stagingPath'], $sAtt['targetKey']);
        $keyAtt = $sAtt['targetKey'];

        $insMsg = $pdo->prepare(
            'INSERT INTO messages (owner_id, address_id, delivery_fingerprint, envelope_sender, envelope_recipient, sender_address, subject, snippet, text_body, raw_eml_key, raw_eml_size, raw_eml_sha256, is_pinned, received_at)
             VALUES (:owner, :addr, :fp, :envSender, :rcpt, :hdrSender, :subj, :snip, :body, :emlKey, :emlSize, :emlSha, :pinned, UTC_TIMESTAMP())'
        );
        $insMsg->execute([
            'owner' => $ownerId,
            'addr' => $permAddr['id'],
            'fp' => hash('sha256', 'v1-pinned'),
            'envSender' => 'a@example.org',
            'rcpt' => 'v1-perm@example.test',
            'hdrSender' => 'a@example.org',
            'subj' => 'Pinned V100',
            'snip' => 'Pinned',
            'body' => 'Pinned body bytes',
            'emlKey' => $keyPinned,
            'emlSize' => strlen($emlPinned),
            'emlSha' => hash('sha256', $emlPinned),
            'pinned' => 1,
        ]);
        $pinnedId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO message_attachments (message_id, storage_key, original_filename, mime_type, size_bytes, sha256, is_inline, is_safe_inline_image, created_at)
             VALUES (:mid, :skey, :fn, :mime, :sz, :sha, 0, 0, UTC_TIMESTAMP())'
        )->execute([
            'mid' => $pinnedId,
            'skey' => $keyAtt,
            'fn' => 'v1-att.bin',
            'mime' => 'application/octet-stream',
            'sz' => strlen($attContent),
            'sha' => hash('sha256', $attContent),
        ]);

        $insMsg->execute([
            'owner' => $ownerId,
            'addr' => $permAddr['id'],
            'fp' => hash('sha256', 'v1-transient'),
            'envSender' => 'b@example.org',
            'rcpt' => 'v1-perm@example.test',
            'hdrSender' => 'b@example.org',
            'subj' => 'Transient V100',
            'snip' => 'Transient',
            'body' => 'Temp body to delete later',
            'emlKey' => $keyTransient,
            'emlSize' => strlen($emlTransient),
            'emlSha' => hash('sha256', $emlTransient),
            'pinned' => 0,
        ]);
        $transientId = (int) $pdo->lastInsertId();

        // Upgrade from v1.0.0 -> v1.2.0-rc.1 (002..005 applied, counter backfilled)
        $fullMigrator = new Migrator($pdo, dirname(__DIR__, 2) . '/migrations');
        self::assertSame(
            [
                '002_v110_policy_and_quota',
                '003_v110_backups_and_jobs',
                '004_v110_antispam_and_telemetry',
                '005_v120_collections_and_ui_prefs',
                '006_v130_domains_and_users',
                '007_v140_browser_integration',
            ],
            $fullMigrator->migrate()
        );
        self::assertSame([], $fullMigrator->migrate());

        $initialBackfilled = (int) $pdo->query('SELECT committed_bytes FROM storage_usage_counters WHERE id = 1')->fetchColumn();
        self::assertSame(strlen($emlPinned) + strlen($emlTransient) + strlen($attContent), $initialBackfilled);

        // Simulate rollback to v1.0.0: v1.0.0 deletes transient message + delivers new message without touching v1.1 counters
        $pdo->prepare('DELETE FROM messages WHERE id = :id')->execute(['id' => $transientId]);
        $storage->deleteByKey($keyTransient);

        $emlRollbackArrival = "From: c@example.org\r\nSubject: Arrived During v1.0.0 Rollback\r\n\r\nImportant OTP 445566 arrived on v1.0.0";
        $sRollback = $storage->stageBytes('eml', 'eml', $emlRollbackArrival);
        $storage->promoteStaged($sRollback['stagingPath'], $sRollback['targetKey']);
        $keyRollbackArrival = $sRollback['targetKey'];
        $insMsg->execute([
            'owner' => $ownerId,
            'addr' => $permAddr['id'],
            'fp' => hash('sha256', 'v1-rollback-arrival'),
            'envSender' => 'c@example.org',
            'rcpt' => 'v1-perm@example.test',
            'hdrSender' => 'c@example.org',
            'subj' => 'Arrived During v1.0.0 Rollback',
            'snip' => 'Important OTP',
            'body' => 'Important OTP 445566 arrived on v1.0.0',
            'emlKey' => $keyRollbackArrival,
            'emlSize' => strlen($emlRollbackArrival),
            'emlSha' => hash('sha256', $emlRollbackArrival),
            'pinned' => 0,
        ]);

        // Also leave both an expired and a hanging in-flight reservation behind
        $pdo->exec("INSERT INTO storage_reservations (reservation_token, reserved_bytes, expires_at, created_at) VALUES ('expired_tok_00000000000000000001', 12345, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE), UTC_TIMESTAMP())");
        $pdo->exec("INSERT INTO storage_reservations (reservation_token, reserved_bytes, expires_at, created_at) VALUES ('hanging_tok_00000000000000000002', 99999, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE), UTC_TIMESTAMP())");

        // Drift exists before reconciliation
        $actualDiskBytes = $storage->getUsedBytes();
        self::assertSame(strlen($emlPinned) + strlen($attContent) + strlen($emlRollbackArrival), $actualDiskBytes);
        self::assertNotSame($actualDiskBytes, $initialBackfilled);

        // Re-upgrade reconciliation must reconcile counters cleanly & clear reservations without deleting ANY message
        $quotaService = new StorageQuotaService($pdo, $this->config->storagePath);
        $reconcile = $quotaService->reconcileQuotaState($actualDiskBytes, true);
        self::assertSame($initialBackfilled, $reconcile['previousCommittedBytes']);
        self::assertSame($actualDiskBytes, $reconcile['reconciledCommittedBytes']);
        self::assertSame(2, $reconcile['clearedReservations']);
        self::assertSame(0, $reconcile['activeReservationsRemaining']);
        self::assertSame(0, $reconcile['deletedMessages']);

        // Confirm zero messages lost (both pinned v1 message and rollback-window arrival remain intact)
        $msgCountAfter = (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn();
        self::assertSame(2, $msgCountAfter);
        self::assertSame($actualDiskBytes, (int) $pdo->query('SELECT committed_bytes FROM storage_usage_counters WHERE id = 1')->fetchColumn());
    }

    public function testSystemCollectorSupportsPhp83Through85UnitsWithCustomRunner(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);

        $seenUnits = [];
        $fakeRunner = static function (array $cmd) use (&$seenUnits): array {
            if (($cmd[0] ?? '') === 'systemctl' && ($cmd[1] ?? '') === '--version') {
                return ['exitCode' => 0, 'stdout' => "systemd 255\n", 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'systemctl' && ($cmd[1] ?? '') === 'is-active') {
                $unit = (string) ($cmd[2] ?? '');
                $seenUnits[] = $unit;
                if (in_array($unit, ['nginx.service', 'php8.5-fpm.service', 'php8.3-fpm.service', 'postfix@-.service', 'mariadb.service', 'lunvex-cleanup.timer', 'lunvex-backup-worker.timer'], true)) {
                    return ['exitCode' => 0, 'stdout' => "active\n", 'stderr' => ''];
                }
                return ['exitCode' => 3, 'stdout' => "inactive\n", 'stderr' => ''];
            }
            return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'unsupported'];
        };

        // 1. Auto-detect runtime PHP 8.3 fallback
        $collector83 = new SystemCollectorService($pdo, $this->config, dirname(__DIR__, 2), null, $fakeRunner, '8.3');
        self::assertSame('php8.3-fpm.service', $collector83->resolvePhpFpmUnit());
        $payload83 = $collector83->collectAndSave();
        self::assertSame('php8.3-fpm.service', $payload83['phpFpmUnit']);
        self::assertContains('php8.3-fpm.service', $seenUnits);
        self::assertSame('active', $payload83['services']['phpFpm']);

        // 2. Explicit PHP_FPM_SERVICE override for PHP 8.5
        $seenUnits = [];
        $config85 = AppConfig::fromArray([
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_URL' => 'https://temp.example.test',
            'APP_SECRET' => str_repeat('z', 64),
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_HOST' => $this->config->dbHost,
            'DB_PORT' => (string) $this->config->dbPort,
            'DB_NAME' => $this->config->dbName,
            'DB_USER' => $this->config->dbUser,
            'DB_PASSWORD' => $this->config->dbPassword,
            'STORAGE_PATH' => $this->tmpDir . '/storage',
            'BACKUPS_PATH' => $this->tmpDir . '/backups',
            'PHP_FPM_SERVICE' => 'php8.5-fpm',
        ]);
        $collector85 = new SystemCollectorService($pdo, $config85, dirname(__DIR__, 2), null, $fakeRunner, '8.3');
        self::assertSame('php8.5-fpm.service', $collector85->resolvePhpFpmUnit());
        $payload85 = $collector85->collectAndSave();
        self::assertSame('php8.5-fpm.service', $payload85['phpFpmUnit']);
        self::assertContains('php8.5-fpm.service', $seenUnits);
        self::assertNotContains('php8.3-fpm.service', $seenUnits);
        self::assertSame('active', $payload85['services']['phpFpm']);
        self::assertSame('php8.5-fpm.service', $collector85->getSystemSummary()['phpFpmUnit']);
    }

    public function testBackupCompletenessSafetyAndLegacyProtection(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);
        self::assertFalse((bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));

        $storage = new FileStorage($this->config->storagePath, $this->config->maxStorageBytes);
        $storage->ensureDirectoryStructure();
        $auth = new OwnerAuthService($pdo, $this->config);
        $ownerId = $auth->createOrResetOwner('owner', 'StrongPass#2026!');

        $events = new EventLogger($pdo);
        $audit = new AuditLogService($pdo);
        $policySvc = new PolicyService($pdo, $this->config, $audit, $events);
        $policySvc->updateSection($ownerId, PolicyService::SECTION_RETENTION, ['enabledTtlPresets' => ['10m', '1h', '24h', '7d', 'never']], '127.0.0.1');
        $policySvc->updateSection($ownerId, PolicyService::SECTION_SPAM, ['quarantineThreshold' => 6.0, 'rejectThreshold' => 11.5], '127.0.0.1');

        $spamSvc = new SpamFilterService($pdo);
        $rule = $spamSvc->createRule([
            'name' => 'Custom Invoice Phish',
            'targetField' => 'subject',
            'matchMode' => 'contains',
            'pattern' => 'urgent wire',
            'action' => 'quarantine',
            'priority' => 10,
            'isEnabled' => true,
        ]);
        $listEntry = $spamSvc->addListEntry('allow', 'domain', 'trusted.example.org', true, 'both', 'Known vendor');
        self::assertGreaterThan(0, (int) $rule['id']);
        self::assertSame('trusted.example.org', $listEntry['pattern']);

        $addrRepo = new AddressRepository($pdo);
        $msgRepo = new MessageRepository($pdo);
        $delivery = new DeliveryService(
            $pdo,
            $this->config,
            $storage,
            new MimeParserAdapter(),
            new HtmlSanitizerService(),
            new OtpExtractor(),
            new MessageClassifier(),
            $policySvc,
            null,
            $events,
            $spamSvc,
        );
        $addrRepo->create($ownerId, 'example.test', false, 'archive', TtlPreset::Never, 'https://archive.example.org');
        $addrRepo->create($ownerId, 'example.test', false, 'tempbox', TtlPreset::OneHour, null);

        // Seed host events/audit logs to verify explicit exclusion policy
        $events->log(EventLogger::CHANNEL_ADMIN, EventLogger::SEVERITY_INFO, 'TEST_HOST_EVENT', 'Host local event must not be exported');
        $audit->record($ownerId, 'test.action', 'system', 'local', null, ['k' => 'v'], '127.0.0.1');

        $attBytes = "%PDF-1.4\nSample attachment bytes";
        $boundary = 'bnd_' . bin2hex(random_bytes(4));
        $emlPinned = "From: a@trusted.example.org\r\n"
            . "To: archive@example.test\r\n"
            . "Subject: Pinned Doc\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
            . "Pinned OTP 123456\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: application/pdf; name=\"doc.pdf\"\r\n"
            . "Content-Disposition: attachment; filename=\"doc.pdf\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($attBytes))
            . "--{$boundary}--\r\n";
        $emlTemp = "From: b@example.org\r\nTo: tempbox@example.test\r\nSubject: Temp Note\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nTemporary body\r\n";

        $delPinned = $delivery->deliver('archive@example.test', 'a@trusted.example.org', $emlPinned);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $delPinned['status']);
        $msgRepo->setPinned($ownerId, (int) $delPinned['messageId'], true);

        $delTemp = $delivery->deliver('tempbox@example.test', 'b@example.org', $emlTemp);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $delTemp['status']);

        $pinnedMsg = $msgRepo->getMessage($ownerId, (int) $delPinned['messageId']);
        self::assertNotNull($pinnedMsg);
        self::assertCount(1, $pinnedMsg['attachments']);
        $attStorageKey = (string) $pdo->query('SELECT storage_key FROM message_attachments WHERE message_id = ' . (int) $delPinned['messageId'])->fetchColumn();
        self::assertNotSame('', $attStorageKey);

        $backupSvc = new BackupService($pdo, $storage);

        // 1. Essential archive includes all 10 required tables & excludes host audit/security logs
        $essential = $backupSvc->createVerifiedArchive($this->config->backupsPath, 'test-ess-v3', BackupService::MODE_ESSENTIAL);
        $essInspect = $backupSvc->inspectArchive($essential['archivePath'], true);
        self::assertTrue($essInspect['completenessVerified']);
        self::assertTrue($essInspect['bytesIntegrityVerified']);
        self::assertFalse($essInspect['legacyFormat']);
        self::assertSame([], $essInspect['missingTables']);
        self::assertSame([], $essInspect['warnings']);
        self::assertSame(BackupService::CURRENT_MANIFEST_VERSION, $essInspect['manifestVersion']);
        self::assertGreaterThanOrEqual(2, $essInspect['counts']['policies']);
        self::assertSame(1, $essInspect['counts']['spamRules']);
        self::assertSame(1, $essInspect['counts']['spamListEntries']);
        self::assertSame(1, $essInspect['counts']['messages']);
        self::assertSame(1, $essInspect['counts']['attachments']);
        self::assertArrayHasKey('system_events', $essInspect['policy']['excludedTables'] ?? []);
        self::assertArrayHasKey('admin_audit_logs', $essInspect['policy']['excludedTables'] ?? []);

        // 2. Full archive captures unpinned messages too + clean wipe restore preserves policies & spam rules
        $full = $backupSvc->createVerifiedArchive($this->config->backupsPath, 'test-full-v3', BackupService::MODE_FULL);
        $fullInspect = $backupSvc->inspectArchive($full['archivePath'], true);
        self::assertTrue($fullInspect['completenessVerified']);
        self::assertSame(2, $fullInspect['counts']['messages']);

        // Mutate DB after backup and restore full archive with --wipe
        $pdo->exec('DELETE FROM spam_rules');
        $pdo->exec('DELETE FROM spam_list_entries');
        $pdo->exec('DELETE FROM system_policies');
        $restored = $backupSvc->restoreBackup($full['archivePath'], true);
        self::assertSame(2, $restored['messages']);
        self::assertSame(1, $restored['spamRules']);
        self::assertSame(1, $restored['spamListEntries']);
        self::assertGreaterThanOrEqual(2, $restored['policies']);
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM spam_rules WHERE pattern = 'urgent wire'")->fetchColumn());
        self::assertSame(11.5, (float) $policySvc->getEffectivePolicy()['spam']['rejectThreshold']);
        self::assertSame($attBytes, $storage->readByKey($attStorageKey));

        // 3. Corrupted payload or stray file must fail inspectArchive(..., true)
        $badBundle = $this->tmpDir . '/corrupt_bundle';
        $backupSvc->createBackup($badBundle, BackupService::MODE_ESSENTIAL);
        file_put_contents($badBundle . '/files/stray.txt', 'unexpected');
        try {
            $backupSvc->inspectArchive($badBundle, true);
            self::fail('Expected unmanifested stray file to fail inspection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Unmanifested stray file', $e->getMessage());
        }

        // 4. Legacy v1/v2 incomplete archive: never Verified, --wipe blocked by default, existing policies preserved when --allow-incomplete used
        $legacyDir = $this->tmpDir . '/legacy_v2_bundle';
        $backupSvc->createBackup($legacyDir, BackupService::MODE_ESSENTIAL);
        $legacyManifest = json_decode((string) file_get_contents($legacyDir . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        unset($legacyManifest['manifestVersion'], $legacyManifest['requiredTables']);
        $legacyManifest['manifestVersion'] = 2;
        $legacyManifest['data']['system_policies'] = [];
        $legacyManifest['data']['spam_rules'] = [];
        $legacyManifest['data']['spam_list_entries'] = [];
        file_put_contents($legacyDir . '/manifest.json', json_encode($legacyManifest, JSON_THROW_ON_ERROR));

        $legacyArchive = $this->config->backupsPath . '/local/legacy-v2.tar.gz';
        $tarPath = $this->tmpDir . '/legacy-v2.tar';
        $phar = new \PharData($tarPath);
        $phar->buildFromDirectory($legacyDir);
        $phar->compress(\Phar::GZ);
        unset($phar);
        rename($tarPath . '.gz', $legacyArchive);
        @unlink($tarPath);

        $legacyInspect = $backupSvc->inspectArchive($legacyArchive, true);
        self::assertFalse($legacyInspect['completenessVerified']);
        self::assertTrue($legacyInspect['bytesIntegrityVerified']);
        self::assertTrue($legacyInspect['legacyFormat']);
        self::assertSame(['system_policies', 'spam_rules', 'spam_list_entries'], $legacyInspect['legacyUnverifiedTables']);

        // Refuses --wipe by default
        try {
            $backupSvc->restoreBackup($legacyArchive, true);
            self::fail('Expected --wipe on legacy incomplete archive to be refused.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Refusing --wipe', $e->getMessage());
        }

        // Coordinator runVerifyJob MUST NOT mark legacy incomplete archive as passed/Verified!
        $pdo->prepare(
            "INSERT INTO backup_runs (backup_uid, trigger_type, mode, schedule_tier, local_status, local_rel_path, archive_bytes, archive_sha256, created_at)
             VALUES ('legacy-v2', 'manual', 'essential', 'manual', 'verified', 'local/legacy-v2.tar.gz', :sz, :sha, UTC_TIMESTAMP())"
        )->execute([
            'sz' => filesize($legacyArchive),
            'sha' => hash_file('sha256', $legacyArchive),
        ]);
        $legacyRunId = (int) $pdo->lastInsertId();

        $coordinator = new BackupCoordinator($pdo, $this->config, $storage, $policySvc, $backupSvc, null, $events, $audit);
        $verifyJobId = $coordinator->enqueueJob(BackupCoordinator::JOB_VERIFY_BACKUP, ['backupId' => $legacyRunId], $ownerId, 1);
        $processed = $coordinator->processPendingJobs(5);
        self::assertSame('failed', $processed[0]['status']);
        self::assertSame('failed', (string) $pdo->query("SELECT verify_status FROM backup_runs WHERE id = {$legacyRunId}")->fetchColumn());
        self::assertSame($verifyJobId, $processed[0]['jobId']);

        // Dry-run reports completeness=false and restoreDrillTested=false distinctly
        $dryJobId = $coordinator->enqueueJob(BackupCoordinator::JOB_RESTORE_DRY_RUN, ['backupId' => $legacyRunId], $ownerId, 1);
        $dryRes = $coordinator->processPendingJobs(5);
        self::assertSame('succeeded', $dryRes[0]['status']);
        $dryJson = json_decode((string) $pdo->query("SELECT result_json FROM admin_jobs WHERE id = {$dryJobId}")->fetchColumn(), true);
        self::assertTrue($dryJson['bytesIntegrityVerified']);
        self::assertFalse($dryJson['completenessVerified']);
        self::assertFalse($dryJson['restoreDrillTested']);

        // Preserves existing target policies & anti-spam rules when --allow-incomplete is explicitly specified
        $allowRes = $backupSvc->restoreBackup($legacyArchive, true, ['allowIncomplete' => true]);
        self::assertSame(['system_policies', 'spam_rules', 'spam_list_entries'], $allowRes['preservedExistingPolicies']);
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM spam_rules WHERE pattern = 'urgent wire'")->fetchColumn());
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM spam_list_entries WHERE pattern = 'trusted.example.org'")->fetchColumn());
        self::assertSame(11.5, (float) $policySvc->getEffectivePolicy()['spam']['rejectThreshold']);

        // 5. Collector freshness & unified health consistency (missing/stale telemetry never reports Healthy)
        $clockTime = time();
        $staleProbeCollector = new SystemCollectorService(
            $pdo,
            $this->config,
            dirname(__DIR__, 2),
            null,
            static fn (array $cmd): array => match ($cmd[1] ?? '') {
                '--version' => ['exitCode' => 0, 'stdout' => "systemd 255\n", 'stderr' => ''],
                'is-active' => ['exitCode' => 0, 'stdout' => "active\n", 'stderr' => ''],
                default => ['exitCode' => 1, 'stdout' => '', 'stderr' => 'unsupported'],
            },
            '8.3',
            static fn (): bool => true,
            static function () use (&$clockTime): int {
                return $clockTime;
            }
        );
        $staleProbeCollector->collectAndSave();
        $freshSum = $staleProbeCollector->getSystemSummary();
        self::assertTrue($freshSum['collectorAvailable']);
        self::assertFalse($freshSum['collectorStale']);
        self::assertSame('healthy', $freshSum['telemetryStatus']);

        // Advance virtual clock beyond TELEMETRY_STALE_SECONDS (300s) -> collectorStale = true, healthStatus != healthy
        $clockTime += 601;
        $staleSum = $staleProbeCollector->getSystemSummary();
        self::assertTrue($staleSum['collectorStale']);
        self::assertSame('stale', $staleSum['telemetryStatus']);
        $healthStale = $staleProbeCollector->buildHealthAssessment($staleSum, $policySvc->getEffectivePolicy());
        self::assertSame('warning', $healthStale['healthStatus']);
        self::assertNotEmpty($healthStale['warnings']);
    }

    public function testBackupRetentionFourCategoriesScheduleRetriesAndPreviewStates(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);

        $auth = new OwnerAuthService($pdo, $this->config);
        $ownerId = $auth->createOrResetOwner('owner', 'TestOwner#2026!');
        $audit = new AuditLogService($pdo);
        $events = new EventLogger($pdo);
        $policySvc = new PolicyService($pdo, $this->config, $audit, $events);
        $storage = new FileStorage($this->config->storagePath, $this->config->maxStorageBytes);
        $backupSvc = new BackupService($pdo, $storage);

        $remoteVault = $this->tmpDir . '/ret-vault';
        mkdir($remoteVault, 0750, true);
        $remoteEnabledFlag = true;

        $mockTransport = new class ($remoteVault, $remoteEnabledFlag) implements RcloneTransportInterface {
            /** @var list<string> */
            public array $deleted = [];

            public function __construct(private readonly string $vault, public bool &$uploadOk)
            {
            }

            public function isConfigured(): bool { return true; }
            public function testDestination(): array
            {
                return ['ok' => true, 'status' => 'connected', 'remoteName' => 'gdrive-crypt:Lunvex-Mail/backups', 'quotaTotalBytes' => 10_000_000, 'quotaUsedBytes' => 1000, 'quotaFreeBytes' => 9_999_000, 'error' => null];
            }
            public function uploadVerifiedArchive(string $localArchivePath, string $archiveSha256, string $backupUid, bool $verifyAfterUpload): array
            {
                if (!$this->uploadOk) {
                    return ['ok' => false, 'remoteObjectName' => null, 'verified' => false, 'error' => 'Simulated outage'];
                }
                copy($localArchivePath, $this->vault . '/' . $backupUid . '.tar.gz');
                return ['ok' => true, 'remoteObjectName' => $backupUid, 'verified' => true, 'error' => null];
            }
            public function downloadAndVerify(string $remoteObjectName, string $expectedSha256, string $targetLocalPath): array
            {
                $src = $this->vault . '/' . $remoteObjectName . '.tar.gz';
                if (!is_file($src)) {
                    return ['ok' => false, 'localPath' => null, 'sha256' => null, 'error' => 'Missing'];
                }
                copy($src, $targetLocalPath);
                return ['ok' => true, 'localPath' => $targetLocalPath, 'sha256' => hash_file('sha256', $targetLocalPath), 'error' => null];
            }
            public function deleteRemoteObject(string $remoteObjectName): bool
            {
                $this->deleted[] = $remoteObjectName;
                @unlink($this->vault . '/' . $remoteObjectName . '.tar.gz');
                return true;
            }
        };

        $clockTs = strtotime('2026-12-01 03:00:00 UTC');
        $coord = new BackupCoordinator($pdo, $this->config, $storage, $policySvc, $backupSvc, $mockTransport, $events, $audit, new NativeFilesystemProbe(), static function () use (&$clockTs): int {
            return $clockTs;
        });

        // 1. Verify scheduleTick + Weekly Full preservation for ALL 7 weekdays (0..6) with trailing daily essential runs
        for ($weeklyDay = 0; $weeklyDay <= 6; $weeklyDay++) {
            $pdo->exec('DELETE FROM backup_runs');
            $pdo->exec('DELETE FROM admin_jobs');
            $policySvc->updateSection($ownerId, PolicyService::SECTION_BACKUPS, [
                'scheduleEnabled' => true,
                'timezone' => 'UTC',
                'dailyHour' => 3,
                'weeklyDay' => $weeklyDay,
                'dailyMode' => 'essential',
                'weeklyMode' => 'full',
                'localKeepDaily' => 7,
                'localKeepWeekly' => 4,
                'localKeepManualFull' => 3,
                'localKeepManualEssential' => 1,
                'remoteEnabled' => false,
                'remoteKeepDaily' => 30,
                'remoteKeepWeekly' => 12,
                'remoteKeepManualFull' => 10,
                'remoteKeepManualEssential' => 3,
            ]);

            $startTs = strtotime('2026-11-30 03:05:00 UTC');
            $weeklyUids = [];
            for ($day = 0; $day < 35; $day++) {
                $clockTs = $startTs + ($day * 86400);
                $tick = $coord->scheduleTick();
                self::assertCount(1, $tick['enqueuedScheduled'], "Day {$day} for weeklyDay={$weeklyDay} must enqueue exactly 1 run.");
                $bid = $tick['enqueuedScheduled'][0]['backupId'];
                $uid = $tick['enqueuedScheduled'][0]['backupUid'];
                $dow = (int) gmdate('w', $clockTs);
                $runRow = $coord->findRunById($bid);
                self::assertNotNull($runRow);
                if ($dow === $weeklyDay) {
                    self::assertSame('weekly', $runRow['schedule_tier']);
                    self::assertSame('full', $runRow['mode']);
                    $weeklyUids[] = $uid;
                } else {
                    self::assertSame('daily', $runRow['schedule_tier']);
                    self::assertSame('essential', $runRow['mode']);
                }
                // Mark run verified directly & run retention without tar overhead for 35*7=245 iterations
                $pdo->prepare('UPDATE backup_runs SET local_status = \'verified\', verify_status = \'passed\', archive_sha256 = :sha, verified_at = created_at, completed_at = created_at WHERE id = :id')
                    ->execute(['sha' => str_repeat('e', 64), 'id' => $bid]);
            }
            $pdo->exec('DELETE FROM admin_jobs');
            $coord->applyRetention($policySvc->getEffectivePolicy()['backups']);
            $keptWeekly = $pdo->query("SELECT backup_uid FROM backup_runs WHERE schedule_tier = 'weekly' AND local_status = 'verified' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
            self::assertSame(array_slice($weeklyUids, -4), $keptWeekly, "Latest 4 weekly full runs must survive for weeklyDay={$weeklyDay}");
        }

        // 2. Real files, different Local/Cloud retention limits, Manual before & after scheduled, retry outage, failed scheduled retry, policy edit & dry-run parity
        $pdo->exec('DELETE FROM backup_runs');
        $pdo->exec('DELETE FROM admin_jobs');
        $policySvc->updateSection($ownerId, PolicyService::SECTION_BACKUPS, [
            'scheduleEnabled' => true,
            'timezone' => 'Asia/Yekaterinburg',
            'dailyHour' => 3,
            'weeklyDay' => 0,
            'dailyMode' => 'essential',
            'weeklyMode' => 'full',
            'localKeepDaily' => 1,
            'localKeepWeekly' => 1,
            'localKeepManualFull' => 2,
            'localKeepManualEssential' => 1,
            'remoteEnabled' => true,
            'remoteKeepDaily' => 5,
            'remoteKeepWeekly' => 4,
            'remoteKeepManualFull' => 5,
            'remoteKeepManualEssential' => 3,
        ]);

        // Dec 28 (Mon): manual full BEFORE scheduled, then scheduled daily essential -> manual full must NOT be deleted!
        $clockTs = strtotime('2026-12-28 01:00:00 UTC'); // 06:00 Yekaterinburg
        $mf1 = $coord->enqueueBackup($ownerId, BackupService::MODE_FULL, 'manual', 'manual', true);
        $coord->processPendingJobs(2);
        // Same day afternoon: manual essential & 2nd/3rd manual fulls (same day!)
        $clockTs = strtotime('2026-12-28 06:00:00 UTC');
        $sd1 = $coord->enqueueBackup(null, BackupService::MODE_ESSENTIAL, 'scheduled', 'daily', true);
        $coord->processPendingJobs(2);
        $clockTs = strtotime('2026-12-28 08:00:00 UTC');
        $mf2 = $coord->enqueueBackup($ownerId, BackupService::MODE_FULL, 'manual', 'manual', true);
        $coord->processPendingJobs(2);
        $clockTs = strtotime('2026-12-28 10:00:00 UTC');
        $mf3 = $coord->enqueueBackup($ownerId, BackupService::MODE_FULL, 'manual', 'manual', true);
        $coord->processPendingJobs(2);

        $mf1Row = $coord->findRunById($mf1['backupId']);
        $mf2Row = $coord->findRunById($mf2['backupId']);
        $mf3Row = $coord->findRunById($mf3['backupId']);
        self::assertSame('pruned', $mf1Row['local_status'], 'Oldest of 3 manual fulls pruned locally when localKeepManualFull=2.');
        self::assertSame('verified', $mf1Row['remote_status'], 'Oldest of 3 manual fulls KEPT on Cloud when remoteKeepManualFull=5.');
        self::assertFileExists($this->config->backupsPath . '/local/' . $mf2['backupUid'] . '.tar.gz');
        self::assertFileExists($this->config->backupsPath . '/local/' . $mf3['backupUid'] . '.tar.gz');
        self::assertFileExists($remoteVault . '/' . $mf1['backupUid'] . '.tar.gz');

        // Upload outage prevents local pruning while awaiting retry; subsequent success allows local rotation on next cycle
        $remoteEnabledFlag = false;
        $clockTs = strtotime('2026-12-29 03:00:00 UTC');
        $sdFailUp = $coord->enqueueBackup(null, BackupService::MODE_ESSENTIAL, 'scheduled', 'daily', true);
        $coord->processPendingJobs(2);
        $clockTs = strtotime('2026-12-30 03:00:00 UTC');
        $remoteEnabledFlag = true;
        $sdOk = $coord->enqueueBackup(null, BackupService::MODE_ESSENTIAL, 'scheduled', 'daily', true);
        $coord->processPendingJobs(2);
        $sdFailRowDuringOutage = $coord->findRunById($sdFailUp['backupId']);
        self::assertSame('verified', $sdFailRowDuringOutage['local_status'], 'Local copy awaiting failed remote upload must stay protected.');
        self::assertSame('failed', $sdFailRowDuringOutage['remote_status']);

        // Execute retry upload once Drive recovers -> local copy now eligible for local pruning on next cycle (keeping remote copy)
        $pdo->exec("UPDATE admin_jobs SET next_attempt_at = UTC_TIMESTAMP() WHERE job_type = 'backup_retry_upload'");
        $coord->processPendingJobs(3);
        $sdAfterRetry = $coord->findRunById($sdFailUp['backupId']);
        self::assertSame('verified', $sdAfterRetry['remote_status']);
        self::assertSame('pruned', $sdAfterRetry['local_status']);

        // Dry-run matches policy edit cleanly without mutating DB
        $policySvc->updateSection($ownerId, PolicyService::SECTION_BACKUPS, ['localKeepManualFull' => 1]);
        $dryBefore = $coord->dryRunRetention($policySvc->getEffectivePolicy()['backups']);
        $dryPruneIds = array_column($dryBefore['local']['prune'], 'id');
        self::assertContains($mf2['backupId'], $dryPruneIds);
        $applied = $coord->applyRetention($policySvc->getEffectivePolicy()['backups']);
        self::assertSame(count($dryPruneIds), $applied['prunedLocal']);
        self::assertFileDoesNotExist($this->config->backupsPath . '/local/' . $mf2['backupUid'] . '.tar.gz');

        // Rule 10: Failed scheduled run -> cooldown respected -> bounded retry ONCE -> retry_exhausted cap prevents infinite loop
        $pdo->exec('DELETE FROM backup_runs');
        $pdo->exec('DELETE FROM admin_jobs');
        $policySvc->updateSection($ownerId, PolicyService::SECTION_BACKUPS, ['timezone' => 'UTC', 'dailyHour' => 3, 'weeklyDay' => 0]);
        $clockTs = strtotime('2026-12-13 03:10:00 UTC'); // Sunday
        $t1 = $coord->scheduleTick();
        self::assertSame('enqueued', $t1['status']);
        $firstId = $t1['enqueuedScheduled'][0]['backupId'];
        // Simulate failure during archive build
        $pdo->prepare("UPDATE backup_runs SET local_status = 'failed', verify_status = 'failed', completed_at = :c WHERE id = :id")
            ->execute(['c' => gmdate('Y-m-d H:i:s', $clockTs), 'id' => $firstId]);
        // 5 minutes later -> cooldown blocks retry
        $clockTs += 300;
        self::assertSame('cooldown_active', $coord->scheduleTick()['status']);
        // 20 minutes after failure -> bounded retry fires preserving weekly tier
        $clockTs += 950;
        $tRetry = $coord->scheduleTick();
        self::assertSame('retried', $tRetry['status']);
        $retryRow = $coord->findRunById($tRetry['enqueuedScheduled'][0]['backupId']);
        self::assertSame('weekly', $retryRow['schedule_tier']);
        // Fail retry too -> exhausted cap stops further retries today
        $pdo->prepare("UPDATE backup_runs SET local_status = 'failed', verify_status = 'failed', completed_at = :c WHERE id = :id")
            ->execute(['c' => gmdate('Y-m-d H:i:s', $clockTs), 'id' => $retryRow['id']]);
        $clockTs += 3600;
        self::assertSame('retry_exhausted', $coord->scheduleTick()['status']);

        // Rule 13 (P3): Restore / Preview integrity status transitions: pending -> passed -> failed
        $pdo->exec('DELETE FROM backup_runs');
        $pdo->exec('DELETE FROM admin_jobs');
        $p3Run = $coord->enqueueBackup($ownerId, BackupService::MODE_ESSENTIAL, 'manual', 'manual', false);
        $coord->processPendingJobs(2);
        $rRow = $coord->findRunById($p3Run['backupId']);
        self::assertSame('pending', $coord->getLatestIntegrityCheckForRun($rRow)['status'], 'Uninspected backup preview must report pending (not unknown).');

        $coord->enqueueJob(BackupCoordinator::JOB_RESTORE_DRY_RUN, ['backupId' => $p3Run['backupId']], $ownerId, 1);
        $coord->processPendingJobs(1);
        $rRowAfterDry = $coord->findRunById($p3Run['backupId']);
        self::assertSame('passed', $coord->getLatestIntegrityCheckForRun($rRowAfterDry)['status']);

        // Tamper archive file and verify dry-run failure switches status cleanly to 'failed'
        file_put_contents($this->config->backupsPath . '/local/' . $p3Run['backupUid'] . '.tar.gz', 'corrupted-bytes');
        $coord->enqueueJob(BackupCoordinator::JOB_RESTORE_DRY_RUN, ['backupId' => $p3Run['backupId']], $ownerId, 1);
        $coord->processPendingJobs(1);
        $rRowFailed = $coord->findRunById($p3Run['backupId']);
        self::assertSame('failed', $coord->getLatestIntegrityCheckForRun($rRowFailed)['status']);
    }

    public function testConcurrentIngestWavesDeduplicationAndExTempfail(): void
    {
        self::assertNotNull($this->pdo);
        $pdo = $this->pdo;
        $auth = new OwnerAuthService($pdo, $this->config);
        $ownerId = $auth->createOrResetOwner('owner', 'StrongPass#2026');
        $addrRepo = new AddressRepository($pdo);
        $addr = $addrRepo->create($ownerId, 'example.test', false, 'burst', TtlPreset::Never, null);
        $recipient = $addr['fullAddress'];

        $host = (string) (getenv('LUNVEX_TEST_DB_HOST') ?: '127.0.0.1');
        $port = (int) (getenv('LUNVEX_TEST_DB_PORT') ?: 3306);
        $dbName = (string) (getenv('LUNVEX_TEST_DB_NAME') ?: 'lunvex_test');
        $user = (string) (getenv('LUNVEX_TEST_DB_USER') ?: 'lunvex_app');
        $pass = (string) (getenv('LUNVEX_TEST_DB_PASSWORD') ?: 'test-app-password');

        $envPath = $this->tmpDir . '/concurrent.env';
        $logDir = $this->tmpDir . '/logs';
        @mkdir($logDir, 0750, true);
        file_put_contents($envPath, implode("\n", [
            'APP_ENV=testing',
            'APP_DEBUG=false',
            'APP_URL=https://temp.example.test',
            'APP_SECRET=' . str_repeat('k', 64),
            'MAIL_PRIMARY_DOMAIN=example.test',
            'MAIL_HOST=mail.example.test',
            'DB_HOST=' . $host,
            'DB_PORT=' . $port,
            'DB_NAME=' . $dbName,
            'DB_USER=' . $user,
            'DB_PASSWORD=' . $pass,
            'DB_CHARSET=utf8mb4',
            'INGEST_DB_USER=' . $user,
            'INGEST_DB_PASSWORD=' . $pass,
            'STORAGE_PATH=' . $this->config->storagePath,
            'BACKUPS_PATH=' . $this->config->backupsPath,
            'LOG_PATH=' . $logDir,
            'MAX_STORAGE_BYTES=104857600',
            'DISK_RESERVE_BYTES=0',
            'DISK_RESERVE_MIN_BYTES=0',
            'RSPAMD_URL=',
            '',
        ]));

        $ingestBin = dirname(__DIR__, 2) . '/bin/ingest.php';
        $storage = new FileStorage($this->config->storagePath, 104_857_600);

        $resetWaveState = function () use ($pdo): void {
            $pdo->exec('DELETE FROM message_attachments');
            $pdo->exec('DELETE FROM messages');
            $pdo->exec('DELETE FROM storage_reservations');
            $pdo->exec('DELETE FROM system_events');
            $pdo->exec('UPDATE storage_usage_counters SET committed_bytes = 0, reconciled_at = UTC_TIMESTAMP() WHERE id = 1');
            foreach (['eml', 'attachments', 'staging'] as $sub) {
                $dir = $this->config->storagePath . '/' . $sub;
                if (!is_dir($dir)) {
                    continue;
                }
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($it as $item) {
                    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
                }
            }
        };

        $runBurst = function (array $payloads) use ($ingestBin, $envPath, $recipient): array {
            $procs = [];
            foreach ($payloads as $i => $eml) {
                $desc = [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ];
                $env = ['LUNVEX_ENV_FILE' => $envPath, 'PATH' => (string) getenv('PATH')];
                $cmd = [PHP_BINARY, $ingestBin, '--recipient=' . $recipient, '--sender=sender' . $i . '@example.org'];
                $proc = proc_open($cmd, $desc, $pipes, dirname(__DIR__, 2), $env);
                self::assertIsResource($proc);
                fwrite($pipes[0], $eml);
                fclose($pipes[0]);
                $procs[] = ['proc' => $proc, 'pipes' => $pipes];
            }

            $results = [];
            foreach ($procs as $entry) {
                $stdout = stream_get_contents($entry['pipes'][1]);
                $stderr = stream_get_contents($entry['pipes'][2]);
                fclose($entry['pipes'][1]);
                fclose($entry['pipes'][2]);
                $code = proc_close($entry['proc']);
                $results[] = ['exitCode' => $code, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
            }
            return $results;
        };

        // 1. Concurrent waves of 2, 10, and 50 distinct emails with attachments
        foreach ([2, 10, 50] as $waveSize) {
            $resetWaveState();
            $payloads = [];
            for ($i = 1; $i <= $waveSize; $i++) {
                $b = 'B' . $waveSize . '_' . $i;
                $payloads[] = "From: Burst {$i} <s{$i}@example.org>\r\n"
                    . "To: {$recipient}\r\n"
                    . "Subject: Concurrent Wave {$waveSize} #{$i}\r\n"
                    . "Message-ID: <w{$waveSize}-{$i}-" . bin2hex(random_bytes(3)) . "@example.org>\r\n"
                    . "MIME-Version: 1.0\r\n"
                    . "Content-Type: multipart/mixed; boundary=\"{$b}\"\r\n\r\n"
                    . "--{$b}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nCode 424242\r\n"
                    . "--{$b}\r\nContent-Type: text/plain; name=\"att_{$i}.txt\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"att_{$i}.txt\"\r\n\r\n"
                    . base64_encode("Payload {$waveSize}-{$i}\n") . "\r\n--{$b}--\r\n";
            }

            $results = $runBurst($payloads);
            foreach ($results as $idx => $res) {
                self::assertSame(0, $res['exitCode'], "Wave {$waveSize} item {$idx} failed: {$res['stderr']}");
            }

            $msgCount = (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn();
            $attCount = (int) $pdo->query('SELECT COUNT(*) FROM message_attachments')->fetchColumn();
            $resCount = (int) $pdo->query('SELECT COUNT(*) FROM storage_reservations')->fetchColumn();
            $committed = (int) $pdo->query('SELECT committed_bytes FROM storage_usage_counters WHERE id = 1')->fetchColumn();
            $logical = (int) $pdo->query('SELECT COALESCE(SUM(raw_eml_size), 0) + COALESCE((SELECT SUM(size_bytes) FROM message_attachments), 0) FROM messages')->fetchColumn();
            $diskBytes = $storage->getUsedBytes();
            $stagingLeft = glob($this->config->storagePath . '/staging/*.tmp') ?: [];
            $tempfailCount = (int) $pdo->query("SELECT COUNT(*) FROM system_events WHERE event_code = 'INGEST_TEMPFAIL'")->fetchColumn();

            self::assertSame($waveSize, $msgCount, "Wave {$waveSize} message count mismatch");
            self::assertSame($waveSize, $attCount, "Wave {$waveSize} attachment count mismatch");
            self::assertSame(0, $resCount, "Wave {$waveSize} leaked storage reservations");
            self::assertSame([], $stagingLeft, "Wave {$waveSize} leaked staging files");
            self::assertSame($logical, $committed, "Wave {$waveSize} committed_bytes mismatch");
            self::assertSame($diskBytes, $committed, "Wave {$waveSize} disk bytes mismatch");
            self::assertSame(0, $tempfailCount, "Wave {$waveSize} produced unexpected INGEST_TEMPFAIL");
        }

        // 2. Concurrent duplicate race: 10 identical copies -> strictly 1 stored row & 1 EML file
        $resetWaveState();
        $dupEml = "From: Dup <dup@example.org>\r\nTo: {$recipient}\r\nSubject: Identical Copy\r\nMessage-ID: <dup-race@example.org>\r\n\r\nSame body.\r\n";
        $dupResults = $runBurst(array_fill(0, 10, $dupEml));
        foreach ($dupResults as $res) {
            self::assertSame(0, $res['exitCode'], 'Concurrent duplicate delivery must exit EX_OK: ' . $res['stderr']);
        }
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM storage_reservations')->fetchColumn());
        self::assertSame(strlen($dupEml), (int) $pdo->query('SELECT committed_bytes FROM storage_usage_counters WHERE id = 1')->fetchColumn());
        self::assertSame(strlen($dupEml), $storage->getUsedBytes());

        // 3. Exhaustion / lock contention keeps EX_TEMPFAIL=75, zero leaks, and allows subsequent recovery
        $resetWaveState();
        $blockingPdo = Connection::connect($host, $port, $dbName, $user, $pass);
        $blockingPdo->beginTransaction();
        $blockingPdo->query('SELECT committed_bytes FROM storage_usage_counters WHERE id = 1 FOR UPDATE');

        $contendedPdo = Connection::connect($host, $port, $dbName, $user, $pass);
        $contendedPdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $contendedQuota = new StorageQuotaService($contendedPdo, $this->config->storagePath, new NativeFilesystemProbe(), 2);
        $contendedDelivery = new DeliveryService(
            $contendedPdo,
            AppConfig::fromArray([
                'APP_ENV' => 'testing',
                'APP_SECRET' => str_repeat('k', 64),
                'APP_URL' => 'https://temp.example.test',
                'MAIL_PRIMARY_DOMAIN' => 'example.test',
                'MAIL_HOST' => 'mail.example.test',
                'DB_HOST' => $host,
                'DB_PORT' => (string) $port,
                'DB_NAME' => $dbName,
                'DB_USER' => $user,
                'DB_PASSWORD' => $pass,
                'STORAGE_PATH' => $this->config->storagePath,
                'BACKUPS_PATH' => $this->config->backupsPath,
                'MAX_STORAGE_BYTES' => '104857600',
                'DISK_RESERVE_BYTES' => '0',
            ]),
            $storage,
            new MimeParserAdapter(104_857_600, 2_097_152, 20, 100, 12),
            new HtmlSanitizerService(),
            new OtpExtractor(),
            new MessageClassifier(),
            null,
            $contendedQuota,
            null,
            null,
            null,
            2
        );

        try {
            $contendedDelivery->deliver($recipient, 'lock@example.org', $dupEml);
            self::fail('Expected lock timeout exception after retry exhaustion.');
        } catch (\Throwable $e) {
            self::assertTrue(StorageQuotaService::isRetryableDatabaseConflict($e));
        } finally {
            if ($blockingPdo->inTransaction()) {
                $blockingPdo->commit();
            }
        }
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM storage_reservations')->fetchColumn());
        self::assertSame(0, $storage->getUsedBytes());

        // Also confirm bin/ingest.php returns EX_TEMPFAIL (75) when capacity/quota check aborts delivery
        $policySvc = new PolicyService($pdo, $this->config);
        $policySvc->updateSection($ownerId, PolicyService::SECTION_STORAGE, ['quotaBytes' => 10_485_760]);
        $pdo->exec('UPDATE storage_usage_counters SET committed_bytes = 10485750 WHERE id = 1');
        $exTempfailRun = $runBurst([$dupEml])[0];
        self::assertSame(75, $exTempfailRun['exitCode']);
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM storage_reservations')->fetchColumn());
        self::assertSame(0, $storage->getUsedBytes());

        // Reconcile counter back to disk usage (0) and confirm retry delivery succeeds with EX_OK (0)
        $reconciled = (new StorageQuotaService($pdo, $this->config->storagePath))->reconcileQuotaState(0, true);
        self::assertSame(0, $reconciled['reconciledCommittedBytes']);
        $recoveryRun = $runBurst([$dupEml])[0];
        self::assertSame(0, $recoveryRun['exitCode'], $recoveryRun['stderr']);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn());
        self::assertSame(strlen($dupEml), (int) $pdo->query('SELECT committed_bytes FROM storage_usage_counters WHERE id = 1')->fetchColumn());
        self::assertSame(strlen($dupEml), $storage->getUsedBytes());
    }
}
