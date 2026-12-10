<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Integration;

use LunvexMail\Address\AddressRepository;
use LunvexMail\Address\CollectionRepository;
use LunvexMail\Admin\AuditLogService;
use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Auth\OwnerAuthService;
use LunvexMail\Backup\BackupCoordinator;
use LunvexMail\Backup\BackupService;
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
use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\StorageQuotaService;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CollectionsAndUiPrefsWorkflowTest extends TestCase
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

        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_col_' . bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0750, true);

        $this->config = AppConfig::fromArray([
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_URL' => 'https://temp.example.test',
            'APP_SECRET' => str_repeat('c', 64),
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_HOST' => $host,
            'DB_PORT' => (string) $port,
            'DB_NAME' => $dbName,
            'DB_USER' => $user,
            'DB_PASSWORD' => $pass,
            'STORAGE_PATH' => $this->tmpDir . '/storage',
            'BACKUPS_PATH' => $this->tmpDir . '/backups',
            'LOGIN_MAX_ATTEMPTS' => '5',
            'LOGIN_LOCKOUT_SECONDS' => '60',
            'MAX_STORAGE_BYTES' => '10485760',
            'DISK_RESERVE_BYTES' => '0',
            'DISK_RESERVE_MIN_BYTES' => '0',
        ]);

        $migrator = new Migrator($this->pdo, dirname(__DIR__, 2) . '/migrations');
        $migrator->migrate();
        $migrator->ensurePrimaryDomain('example.test');
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $this->pdo = null;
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

    public function testCollectionsLifecycleAutoFallbackUiPrefsAndBackupV4Compatibility(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);

        $auth = new OwnerAuthService($pdo, $this->config);
        $ownerId = $auth->createOrResetOwner('owner', 'StrongOwnerPass#2026');
        $addrRepo = new AddressRepository($pdo);
        $colRepo = new CollectionRepository($pdo);
        $msgRepo = new MessageRepository($pdo);
        $storage = new FileStorage($this->config->storagePath, $this->config->maxStorageBytes);
        $storage->ensureDirectoryStructure();
        $router = new ApiRouter($this->config, $auth, $addrRepo, $msgRepo, $storage, null, null, null, null, $pdo, null, null, null, null, null, null, $colRepo);

        // Pre-existing address created before seeding (simulates v1.1.0 -> v1.2.0 upgrade state)
        $legacyAddr = $addrRepo->create($ownerId, 'example.test', false, 'legacy-box', \LunvexMail\Address\TtlPreset::Never, null);
        self::assertNull($legacyAddr['collectionId']);

        // Authenticate via HTTP API
        $_SESSION = [];
        $sess = $router->handle('GET', '/api/session', [], [], null, '127.0.0.1');
        $login = $router->handle('POST', '/api/login', [], [
            'username' => 'owner',
            'password' => 'StrongOwnerPass#2026',
        ], $sess->data['loginCsrf'], '127.0.0.1');
        self::assertSame(200, $login->statusCode);
        $csrf = (string) $login->data['csrfToken'];

        // Default Personal, Temporary, Work seeded once
        $defaultCols = $login->data['collections'];
        self::assertCount(3, $defaultCols);
        $bySlug = [];
        foreach ($defaultCols as $c) {
            $bySlug[(string) $c['slugKey']] = $c;
        }
        self::assertArrayHasKey('personal', $bySlug);
        self::assertArrayHasKey('temporary', $bySlug);
        self::assertArrayHasKey('work', $bySlug);

        // Create permanent -> Auto maps to Personal; finite -> Temporary
        $autoPerm = $router->handle('POST', '/api/addresses', [], [
            'random' => false,
            'localPart' => 'auto-perm',
            'ttlPreset' => 'never',
            'collectionId' => 'auto',
        ], $csrf, '127.0.0.1');
        self::assertSame(201, $autoPerm->statusCode);
        self::assertSame($bySlug['personal']['id'], $autoPerm->data['address']['collectionId']);

        $autoTemp = $router->handle('POST', '/api/addresses', [], [
            'random' => false,
            'localPart' => 'auto-temp',
            'ttlPreset' => '24h',
            'collectionId' => 'auto',
        ], $csrf, '127.0.0.1');
        self::assertSame(201, $autoTemp->statusCode);
        self::assertSame($bySlug['temporary']['id'], $autoTemp->data['address']['collectionId']);

        // Create custom collection + duplicate conflict
        $hostingRes = $router->handle('POST', '/api/collections', [], ['name' => 'Hosting'], $csrf, '127.0.0.1');
        self::assertSame(201, $hostingRes->statusCode);
        $hostingId = (int) $hostingRes->data['collection']['id'];

        $dupRes = $router->handle('POST', '/api/collections', [], ['name' => ' hosting '], $csrf, '127.0.0.1');
        self::assertSame(409, $dupRes->statusCode);
        self::assertSame('COLLECTION_CONFLICT', $dupRes->data['error']['code']);

        // Rename Hosting -> Cloud Infra
        $renRes = $router->handle('PATCH', "/api/collections/{$hostingId}", [], ['name' => 'Cloud Infra'], $csrf, '127.0.0.1');
        self::assertSame(200, $renRes->statusCode);
        self::assertSame('Cloud Infra', $renRes->data['collection']['name']);

        // Move auto-perm into Cloud Infra
        $moveRes = $router->handle('PATCH', '/api/addresses/' . $autoPerm->data['address']['id'] . '/collection', [], [
            'collectionId' => $hostingId,
        ], $csrf, '127.0.0.1');
        self::assertSame(200, $moveRes->statusCode);
        self::assertSame($hostingId, $moveRes->data['address']['collectionId']);
        self::assertSame('Cloud Infra', $moveRes->data['address']['collectionName']);

        // Deliver 2 messages: one with OTP to Cloud Infra, one plain to legacy-box (uncategorized)
        $delivery = new DeliveryService(
            $pdo,
            $this->config,
            $storage,
            new MimeParserAdapter(),
            new HtmlSanitizerService(),
            new OtpExtractor(),
            new MessageClassifier(),
            null,
            new StorageQuotaService($pdo, $this->config->storagePath),
        );
        $d1 = $delivery->deliver(
            'auto-perm@example.test',
            'bounce@cloudflare.com',
            "From: Cloudflare <no-reply@cloudflare.com>\r\nTo: auto-perm@example.test\r\nSubject: Verify 849201\r\nMessage-ID: <c1@test>\r\n\r\nYour code is 849201."
        );
        $d2 = $delivery->deliver(
            'legacy-box@example.test',
            'alerts@host.example',
            "From: Hosting <alerts@host.example>\r\nTo: legacy-box@example.test\r\nSubject: Plain Server Notice\r\nMessage-ID: <c2@test>\r\n\r\nDisk check completed."
        );
        self::assertSame(DeliveryService::STATUS_DELIVERED, $d1['status']);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $d2['status']);

        // Verify collection-scoped message queries and counts
        $colMsgs = $router->handle('GET', '/api/messages', ['collection_id' => (string) $hostingId], [], null, '127.0.0.1');
        self::assertSame(1, $colMsgs->data['total']);
        self::assertSame(1, $colMsgs->data['codesTotal']);
        self::assertSame('Cloud Infra', $colMsgs->data['items'][0]['collectionName']);

        $uncatMsgs = $router->handle('GET', '/api/messages', ['collection_id' => 'uncategorized'], [], null, '127.0.0.1');
        self::assertSame(1, $uncatMsgs->data['total']);
        self::assertSame('legacy-box@example.test', $uncatMsgs->data['items'][0]['envelopeRecipient']);

        // Delete default 'Personal' -> never respawns on session/collection reload, and Auto permanent falls back to Uncategorized (null)
        $delPersonal = $router->handle('DELETE', '/api/collections/' . $bySlug['personal']['id'], [], [], $csrf, '127.0.0.1');
        self::assertSame(200, $delPersonal->statusCode);

        $relist = $router->handle('GET', '/api/collections', [], [], null, '127.0.0.1');
        $names = array_column($relist->data['collections'], 'name');
        self::assertNotContains('Personal', $names);
        self::assertContains('Cloud Infra', $names);

        $autoPermFallback = $router->handle('POST', '/api/addresses', [], [
            'random' => false,
            'localPart' => 'fallback-perm',
            'ttlPreset' => 'never',
            'collectionId' => 'auto',
        ], $csrf, '127.0.0.1');
        self::assertSame(201, $autoPermFallback->statusCode);
        self::assertNull($autoPermFallback->data['address']['collectionId']);

        // Deleting Cloud Infra moves auto-perm safely to Uncategorized while keeping address, TTL ('never'), and messages intact
        $delCloud = $router->handle('DELETE', "/api/collections/{$hostingId}", [], [], $csrf, '127.0.0.1');
        self::assertSame(200, $delCloud->statusCode);
        self::assertSame(1, $delCloud->data['movedAddressesCount']);

        $reloadedAddr = $addrRepo->findOwned($ownerId, (int) $autoPerm->data['address']['id']);
        self::assertNotNull($reloadedAddr);
        self::assertNull($reloadedAddr['collectionId']);
        self::assertSame('never', $reloadedAddr['ttlPreset']);
        self::assertSame(1, $reloadedAddr['totalCount']);

        // UI preferences persist & clamp cleanly
        $updSettings = $router->handle('PATCH', '/api/settings', [], [
            'sidebarOpen' => false,
            'sidebarWidth' => 500, // clamped to 420
            'readerShare' => 64.5,
            'readerWidth' => 'full',
        ], $csrf, '127.0.0.1');
        self::assertSame(200, $updSettings->statusCode);
        self::assertFalse($updSettings->data['settings']['sidebarOpen']);
        self::assertSame(420, $updSettings->data['settings']['sidebarWidth']);
        self::assertSame(64.5, $updSettings->data['settings']['readerShare']);
        self::assertSame('full', $updSettings->data['settings']['readerWidth']);

        $sessAfter = $router->handle('GET', '/api/session', [], [], null, '127.0.0.1');
        self::assertFalse($sessAfter->data['settings']['sidebarOpen']);
        self::assertSame(420, $sessAfter->data['settings']['sidebarWidth']);
        self::assertSame(64.5, $sessAfter->data['settings']['readerShare']);

        // Re-create custom collection and link address before testing Backup v4 + Legacy v3 compatibility
        $projectsRes = $router->handle('POST', '/api/collections', [], ['name' => 'Projects'], $csrf, '127.0.0.1');
        $projectsId = (int) $projectsRes->data['collection']['id'];
        $router->handle('PATCH', '/api/addresses/' . $autoPerm->data['address']['id'] . '/collection', [], [
            'collectionId' => $projectsId,
        ], $csrf, '127.0.0.1');

        $backupSvc = new BackupService($pdo, $storage);
        $v4 = $backupSvc->createVerifiedArchive($this->config->backupsPath, 'v4-full', BackupService::MODE_FULL);
        $v4Inspect = $backupSvc->inspectArchive($v4['archivePath'], true);
        self::assertTrue($v4Inspect['completenessVerified']);
        self::assertSame(BackupService::CURRENT_MANIFEST_VERSION, $v4Inspect['manifestVersion']);
        self::assertGreaterThanOrEqual(3, $v4Inspect['counts']['collections']);

        // Wipe and restore v4 -> deleted 'Personal' stays unseeded, 'Projects' + address link intact!
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec('DELETE FROM messages');
        $pdo->exec('DELETE FROM mail_addresses');
        $pdo->exec('DELETE FROM address_collections');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $restoredV4 = $backupSvc->restoreBackup($v4['archivePath'], true);
        self::assertGreaterThanOrEqual(3, $restoredV4['collections']);
        $afterRestoreCols = $colRepo->listForOwner($ownerId);
        self::assertNotContains('Personal', array_column($afterRestoreCols, 'name'));
        self::assertContains('Projects', array_column($afterRestoreCols, 'name'));
        $restoredAutoPerm = $addrRepo->findOwned($ownerId, (int) $autoPerm->data['address']['id']);
        self::assertSame($projectsId, $restoredAutoPerm['collectionId']);

        // Build genuine v3 legacy archive (no address_collections key, no collection_id on mail_addresses)
        $v3Dir = $this->tmpDir . '/v3_bundle';
        $backupSvc->createBackup($v3Dir, BackupService::MODE_FULL);
        $v3Manifest = json_decode((string) file_get_contents($v3Dir . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $v3Manifest['manifestVersion'] = 3;
        unset($v3Manifest['data']['address_collections'], $v3Manifest['counts']['collections']);
        $v3Manifest['requiredTables'] = array_values(array_diff($v3Manifest['requiredTables'], ['address_collections']));
        foreach ($v3Manifest['data']['mail_addresses'] as &$addrRow) {
            unset($addrRow['collection_id']);
        }
        unset($addrRow);
        file_put_contents($v3Dir . '/manifest.json', json_encode($v3Manifest, JSON_THROW_ON_ERROR));

        $v3Archive = $this->config->backupsPath . '/local/legacy-v3.tar.gz';
        $tarPath = $this->tmpDir . '/legacy-v3.tar';
        $phar = new \PharData($tarPath);
        $phar->buildFromDirectory($v3Dir);
        $phar->compress(\Phar::GZ);
        unset($phar);
        rename($tarPath . '.gz', $v3Archive);
        @unlink($tarPath);

        $v3Inspect = $backupSvc->inspectArchive($v3Archive, true);
        self::assertTrue($v3Inspect['legacyFormat']);
        self::assertFalse($v3Inspect['completenessVerified']);
        self::assertContains('address_collections', $v3Inspect['missingTables']);
        self::assertContains('address_collections', $v3Inspect['legacyUnverifiedTables']);

        // --wipe refused by default on v3 archive
        try {
            $backupSvc->restoreBackup($v3Archive, true);
            self::fail('Expected v3 archive --wipe to be refused without --allow-incomplete');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Refusing --wipe', $e->getMessage());
        }

        // Verify job must NOT mark legacy v3 archive passed
        $pdo->prepare(
            "INSERT INTO backup_runs (backup_uid, trigger_type, mode, schedule_tier, local_status, local_rel_path, archive_bytes, archive_sha256, created_at)
             VALUES ('legacy-v3', 'manual', 'full', 'manual', 'verified', 'local/legacy-v3.tar.gz', :sz, :sha, UTC_TIMESTAMP())"
        )->execute([
            'sz' => filesize($v3Archive),
            'sha' => hash_file('sha256', $v3Archive),
        ]);
        $v3RunId = (int) $pdo->lastInsertId();

        $coord = new BackupCoordinator($pdo, $this->config, $storage, new PolicyService($pdo, $this->config), $backupSvc, null, new EventLogger($pdo), new AuditLogService($pdo));
        $coord->enqueueJob(BackupCoordinator::JOB_VERIFY_BACKUP, ['backupId' => $v3RunId], $ownerId, 1);
        $coord->processPendingJobs(5);
        self::assertSame('failed', (string) $pdo->query("SELECT verify_status FROM backup_runs WHERE id = {$v3RunId}")->fetchColumn());

        // --allow-incomplete restores v3 cleanly into Uncategorized (null) and preserves existing target collections!
        $v3RestoreRes = $backupSvc->restoreBackup($v3Archive, true, ['allowIncomplete' => true]);
        self::assertSame(0, $v3RestoreRes['collections']);
        self::assertGreaterThanOrEqual(3, (int) $pdo->query("SELECT COUNT(*) FROM address_collections")->fetchColumn());
        $v3RestoredAddr = $addrRepo->findOwned($ownerId, (int) $autoPerm->data['address']['id']);
        self::assertNull($v3RestoredAddr['collectionId']);
    }
}
