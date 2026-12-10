<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Integration;

use LunvexMail\Address\AddressRepository;
use LunvexMail\Address\AddressValidator;
use LunvexMail\Address\CollectionRepository;
use LunvexMail\Address\TtlPreset;
use LunvexMail\Admin\AuditLogService;
use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Auth\OwnerAuthService;
use LunvexMail\Auth\UserService;
use LunvexMail\Backup\BackupService;
use LunvexMail\Config\AppConfig;
use LunvexMail\Database\Connection;
use LunvexMail\Database\Migrator;
use LunvexMail\Domain\DnsDiagnosticService;
use LunvexMail\Domain\DnsResolverInterface;
use LunvexMail\Domain\DomainService;
use LunvexMail\Http\ApiRouter;
use LunvexMail\Mail\DeliveryService;
use LunvexMail\Mail\HtmlSanitizerService;
use LunvexMail\Mail\MessageClassifier;
use LunvexMail\Mail\MessageRepository;
use LunvexMail\Mail\MimeParserAdapter;
use LunvexMail\Mail\OtpExtractor;
use LunvexMail\Mail\RetentionService;
use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\NativeFilesystemProbe;
use LunvexMail\Storage\StorageMetricsService;
use LunvexMail\Storage\StorageQuotaService;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MultiDomainUsersIsolationTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $host = '';
    private int $port = 3306;
    private string $dbName = '';
    private string $user = '';
    private string $pass = '';
    private string $tmpDir = '';
    private AppConfig $config;

    protected function setUp(): void
    {
        $host = getenv('LUNVEX_TEST_DB_HOST');
        if (!is_string($host) || $host === '') {
            self::markTestSkipped('LUNVEX_TEST_DB_HOST is not configured.');
        }

        $this->host = $host;
        $this->port = (int) (getenv('LUNVEX_TEST_DB_PORT') ?: 3306);
        $this->dbName = (string) (getenv('LUNVEX_TEST_DB_NAME') ?: 'lunvex_test');
        $this->user = (string) (getenv('LUNVEX_TEST_DB_USER') ?: 'lunvex_app');
        $this->pass = (string) (getenv('LUNVEX_TEST_DB_PASSWORD') ?: 'test-app-password');

        $this->pdo = Connection::connect($this->host, $this->port, $this->dbName, $this->user, $this->pass);
        $this->dropAllDatabaseObjects($this->pdo);

        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_v130_it_' . bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0750, true);

        $this->config = AppConfig::fromArray([
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_URL' => 'https://temp.example.test',
            'APP_SECRET' => str_repeat('z', 64),
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'MAIL_HOST_IPV6_ENABLED' => 'false',
            'DB_HOST' => $this->host,
            'DB_PORT' => (string) $this->port,
            'DB_NAME' => $this->dbName,
            'DB_USER' => $this->user,
            'DB_PASSWORD' => $this->pass,
            'STORAGE_PATH' => $this->tmpDir . '/storage',
            'BACKUPS_PATH' => $this->tmpDir . '/backups',
            'LOGIN_MAX_ATTEMPTS' => '5',
            'LOGIN_LOCKOUT_SECONDS' => '60',
            'MAX_STORAGE_BYTES' => '20971520',
            'DISK_RESERVE_BYTES' => '0',
            'DISK_RESERVE_MIN_BYTES' => '0',
        ]);

        $migrator = new Migrator($this->pdo, dirname(__DIR__, 2) . '/migrations');
        $migrator->migrate();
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

    private function dropAllDatabaseObjects(PDO $pdo): void
    {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $tblRow) {
            $name = str_replace('`', '', (string) $tblRow[0]);
            $kind = (string) $tblRow[1];
            if ($kind === 'VIEW') {
                $pdo->exec("DROP VIEW IF EXISTS `{$name}`");
            } else {
                $pdo->exec("DROP TABLE IF EXISTS `{$name}`");
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function buildRouter(PDO $pdo, AppConfig $config): array
    {
        $storage = new FileStorage($config->storagePath, $config->maxStorageBytes);
        $auth = new OwnerAuthService($pdo, $config);
        $addrRepo = new AddressRepository($pdo);
        $msgRepo = new MessageRepository($pdo);
        $colRepo = new CollectionRepository($pdo);
        $policy = new PolicyService($pdo, $config);
        $audit = new AuditLogService($pdo);
        $events = new EventLogger($pdo);
        $metrics = new StorageMetricsService($config);
        $quota = new StorageQuotaService($pdo, $config->storagePath, new NativeFilesystemProbe());
        $resolver = new class implements DnsResolverInterface {
            public function queryRecords(string $hostname, int $type): array
            {
                if ($type === DNS_MX) {
                    return [['pri' => 10, 'target' => 'mail.example.test']];
                }
                if ($hostname === 'mail.example.test' && $type === DNS_A) {
                    return [['ip' => '203.0.113.10']];
                }
                return [];
            }
        };
        $dns = new DnsDiagnosticService($pdo, $config, $resolver, 0);
        $domains = new DomainService($pdo, $config, $audit, $events, $dns);
        $users = new UserService($pdo, $config, $auth, $policy, $audit, $events);
        $delivery = new DeliveryService(
            $pdo,
            $config,
            $storage,
            new MimeParserAdapter(10_485_760, 2_097_152, 20, 100, 12),
            new HtmlSanitizerService(),
            new OtpExtractor(),
            new MessageClassifier(),
            $policy,
            $quota,
            $events,
        );
        $router = new ApiRouter(
            $config,
            $auth,
            $addrRepo,
            $msgRepo,
            $storage,
            $policy,
            $metrics,
            $audit,
            $events,
            $pdo,
            null,
            null,
            null,
            null,
            null,
            null,
            $colRepo,
            $domains,
            $users,
        );

        return [
            'storage' => $storage,
            'auth' => $auth,
            'addrRepo' => $addrRepo,
            'msgRepo' => $msgRepo,
            'colRepo' => $colRepo,
            'policy' => $policy,
            'metrics' => $metrics,
            'quota' => $quota,
            'domains' => $domains,
            'users' => $users,
            'delivery' => $delivery,
            'router' => $router,
        ];
    }

    private function findDomainByName(DomainService $domains, string $name): ?array
    {
        foreach ($domains->listAllDomains() as $dom) {
            if ($dom['domain'] === $name) {
                return $dom;
            }
        }
        return null;
    }

    /**
     * @return array{csrf: string, ownerId: int, sessionSnapshot: array<string, mixed>, data: array<string, mixed>}
     */
    private function loginAs(ApiRouter $router, string $username, string $password): array
    {
        $_SESSION = [];
        $sessResp = $router->handle('GET', '/api/session', [], [], null, '127.0.0.1');
        self::assertSame(200, $sessResp->statusCode);
        $loginResp = $router->handle('POST', '/api/login', [], [
            'username' => $username,
            'password' => $password,
        ], (string) $sessResp->data['loginCsrf'], '127.0.0.1');
        self::assertSame(200, $loginResp->statusCode, json_encode($loginResp->data));
        return [
            'csrf' => (string) $loginResp->data['csrfToken'],
            'ownerId' => (int) $loginResp->data['ownerId'],
            'sessionSnapshot' => $_SESSION,
            'data' => $loginResp->data,
        ];
    }

    public function testDomainLifecyclePostfixViewsIdnAndDependencies(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);
        $ctx = $this->buildRouter($pdo, $this->config);
        $ownerId = $ctx['auth']->createOrResetOwner('owner', 'OwnerStrong#2026!');
        /** @var DomainService $domains */
        $domains = $ctx['domains'];
        /** @var AddressRepository $addrRepo */
        $addrRepo = $ctx['addrRepo'];
        /** @var DeliveryService $delivery */
        $delivery = $ctx['delivery'];

        // Primary domain starts Active & Default and appears in Postfix view
        $postfixDomains = $pdo->query('SELECT domain FROM v_active_postfix_domains ORDER BY domain')->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['example.test'], $postfixDomains);

        // New ASCII & IDN domains start Pending DNS (not yet in Postfix)
        $alt = $domains->createDomain($ownerId, ['domain' => 'alt.example.test', 'displayName' => 'Alternate'], '127.0.0.1');
        self::assertSame('pending_dns', $alt['status']);
        $idn = $domains->createDomain($ownerId, ['domain' => 'Пример.РФ', 'displayName' => 'Cyrillic'], '127.0.0.1');
        self::assertSame(AddressValidator::validateMailDomain('Пример.РФ', [])['ascii'], $idn['domain']);
        self::assertSame('пример.рф', $idn['unicodeDomain']);

        // Pending domain cannot be set default before activation
        try {
            $domains->updateDomain($ownerId, (int) $alt['id'], ['isDefault' => true], '127.0.0.1');
            self::fail('Expected DEFAULT_REQUIRES_ACTIVE_DOMAIN');
        } catch (RuntimeException $e) {
            self::assertSame('DEFAULT_REQUIRES_ACTIVE_DOMAIN', $e->getMessage());
        }

        // Activate alt + idn and set alt as default
        $domains->updateDomain($ownerId, (int) $alt['id'], ['action' => 'activate', 'isDefault' => true], '127.0.0.1');
        $domains->updateDomain($ownerId, (int) $idn['id'], ['action' => 'activate'], '127.0.0.1');

        $postfixDomains = $pdo->query('SELECT domain FROM v_active_postfix_domains ORDER BY domain')->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('alt.example.test', $postfixDomains);
        self::assertContains($idn['domain'], $postfixDomains);

        // Create mailbox on alt.example.test + IDN, verify Postfix recipient map and ingest delivery
        $addrAlt = $addrRepo->create($ownerId, 'alt.example.test', false, 'orders01', TtlPreset::Never, 'stripe.com');
        $addrIdn = $addrRepo->create($ownerId, $idn['domain'], false, 'pochta', TtlPreset::Never, null);
        $rcptView = $pdo->query('SELECT full_address FROM v_active_postfix_recipients ORDER BY full_address')->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([$addrAlt['fullAddress'], $addrIdn['fullAddress']], $rcptView);

        // Verify v_ingest_account_state never exposes password hashes
        $cols = $pdo->query('SHOW COLUMNS FROM v_ingest_account_state')->fetchAll(PDO::FETCH_COLUMN);
        self::assertNotContains('password_hash', $cols);
        self::assertSame(['id', 'role', 'status', 'quota_bytes'], $cols);

        $rawMail = "From: sender@remote.test\r\nTo: {$addrAlt['fullAddress']}\r\nSubject: Multi-domain Check\r\nMessage-ID: <md-1@remote.test>\r\n\r\nOK\r\n";
        $deliv = $delivery->deliver($addrAlt['fullAddress'], 'sender@remote.test', $rawMail);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $deliv['status']);

        // Pause domain -> disappears from Postfix & blocks new creates/delivery while preserving mail
        $domains->updateDomain($ownerId, (int) $alt['id'], ['action' => 'pause'], '127.0.0.1');
        $postfixDomainsAfterPause = $pdo->query('SELECT domain FROM v_active_postfix_domains ORDER BY domain')->fetchAll(PDO::FETCH_COLUMN);
        self::assertNotContains('alt.example.test', $postfixDomainsAfterPause);
        self::assertNotNull($ctx['msgRepo']->getMessage($ownerId, (int) $deliv['messageId']));

        // Domain with dependencies refuses hard delete (409 DOMAIN_HAS_DEPENDENCIES), allows safe archive
        $deps = $domains->inspectDependencies((int) $alt['id']);
        self::assertFalse($deps['canHardDelete']);
        self::assertSame(1, $deps['totalAddresses']);
        self::assertSame(1, $deps['totalMessages']);
        try {
            $domains->deleteOrArchive($ownerId, (int) $alt['id'], false, '127.0.0.1');
            self::fail('Expected DOMAIN_HAS_DEPENDENCIES');
        } catch (RuntimeException $e) {
            self::assertSame('DOMAIN_HAS_DEPENDENCIES', $e->getMessage());
        }

        $arch = $domains->deleteOrArchive($ownerId, (int) $alt['id'], true, '127.0.0.1');
        self::assertSame('archived', $arch['mode']);
        self::assertSame(DeliveryService::STATUS_REJECTED_RECIPIENT, $delivery->deliver($addrAlt['fullAddress'], 's@r.test', $rawMail)['status']);
        self::assertNotNull($ctx['msgRepo']->getMessage($ownerId, (int) $deliv['messageId']));

        // Empty unused domain without dependencies deletes cleanly
        $emptyDom = $domains->createDomain($ownerId, ['domain' => 'empty-tmp.example.test'], '127.0.0.1');
        $delEmpty = $domains->deleteOrArchive($ownerId, (int) $emptyDom['id'], false, '127.0.0.1');
        self::assertSame('deleted', $delEmpty['mode']);
        self::assertNull($domains->findById((int) $emptyDom['id']));
    }

    public function testUsersLifecycleSessionRevocationAndStrictApiIsolation(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);
        $ctx = $this->buildRouter($pdo, $this->config);
        $ownerId = $ctx['auth']->createOrResetOwner('owner', 'OwnerStrong#2026!');
        /** @var DomainService $domains */
        $domains = $ctx['domains'];
        /** @var UserService $users */
        $users = $ctx['users'];
        /** @var ApiRouter $router */
        $router = $ctx['router'];
        /** @var DeliveryService $delivery */
        $delivery = $ctx['delivery'];

        $dExample = $this->findDomainByName($domains, 'example.test');
        self::assertNotNull($dExample);
        $dAlt = $domains->createDomain($ownerId, ['domain' => 'alt.example.test'], '127.0.0.1');
        $domains->updateDomain($ownerId, (int) $dAlt['id'], ['action' => 'activate'], '127.0.0.1');

        // Last active Owner cannot pause self or demote self
        try {
            $users->updateUser($ownerId, $ownerId, ['status' => 'paused'], '127.0.0.1');
            self::fail('Expected SELF_PAUSE_FORBIDDEN');
        } catch (RuntimeException $e) {
            self::assertSame('SELF_PAUSE_FORBIDDEN', $e->getMessage());
        }
        try {
            $users->updateUser($ownerId, $ownerId, ['role' => 'user'], '127.0.0.1');
            self::fail('Expected LAST_OWNER_PROTECTED');
        } catch (RuntimeException $e) {
            self::assertSame('LAST_OWNER_PROTECTED', $e->getMessage());
        }

        // Create User A (only example.test), User B (only alt.example.test), User C (0 domains)
        $alice = $users->createUser($ownerId, [
            'username' => 'alice',
            'password' => 'AlicePass#2026!',
            'role' => 'user',
            'status' => 'active',
            'domainIds' => [(int) $dExample['id']],
        ], '127.0.0.1');
        $bob = $users->createUser($ownerId, [
            'username' => 'bob',
            'password' => 'BobPass#2026!',
            'role' => 'user',
            'status' => 'active',
            'domainIds' => [(int) $dAlt['id']],
        ], '127.0.0.1');
        $users->createUser($ownerId, [
            'username' => 'charlie',
            'password' => 'CharliePass#2026!',
            'role' => 'user',
            'status' => 'active',
            'domainIds' => [],
        ], '127.0.0.1');

        // Adding another active domain must NOT auto-grant to existing regular users
        $brandDom = $domains->createDomain($ownerId, ['domain' => 'brand.example.test'], '127.0.0.1');
        $domains->updateDomain($ownerId, (int) $brandDom['id'], ['action' => 'activate'], '127.0.0.1');

        // Login as Charlie (0 domains) -> cannot create addresses
        $charlieSess = $this->loginAs($router, 'charlie', 'CharliePass#2026!');
        self::assertSame([], $charlieSess['data']['domains']);
        $charlieCreate = $router->handle('POST', '/api/addresses', [], ['random' => true], $charlieSess['csrf'], '127.0.0.1');
        self::assertSame(403, $charlieCreate->statusCode);
        self::assertSame('NO_ALLOWED_DOMAINS', $charlieCreate->data['error']['code']);

        // Login as Alice -> forbidden on all /api/admin/* and alt.example.test
        $aliceSess = $this->loginAs($router, 'alice', 'AlicePass#2026!');
        self::assertSame('user', $aliceSess['data']['role']);
        self::assertSame(1, count($aliceSess['data']['domains']));
        self::assertSame('example.test', $aliceSess['data']['domains'][0]['domain']);

        foreach (['/api/admin/overview', '/api/admin/users', '/api/admin/domains', '/api/admin/logs'] as $adminPath) {
            $resp = $router->handle('GET', $adminPath, [], [], null, '127.0.0.1');
            self::assertSame(403, $resp->statusCode, "User reached {$adminPath}");
            self::assertSame('ADMIN_REQUIRED', $resp->data['error']['code']);
        }
        $aliceForbiddenDomain = $router->handle('POST', '/api/addresses', [], [
            'random' => false,
            'localPart' => 'sales',
            'domain' => 'alt.example.test',
        ], $aliceSess['csrf'], '127.0.0.1');
        self::assertSame(403, $aliceForbiddenDomain->statusCode);
        self::assertSame('DOMAIN_FORBIDDEN', $aliceForbiddenDomain->data['error']['code']);

        // Same local-part "sales" on different domains isolated per owner
        $aliceSalesResp = $router->handle('POST', '/api/addresses', [], [
            'random' => false,
            'localPart' => 'sales',
            'domain' => 'example.test',
        ], $aliceSess['csrf'], '127.0.0.1');
        self::assertSame(201, $aliceSalesResp->statusCode);
        $aliceAddrId = (int) $aliceSalesResp->data['address']['id'];
        $aliceColId = (int) $aliceSalesResp->data['address']['collectionId'];

        $aliceMail = "From: shop@vendor.test\r\nTo: sales@example.test\r\nSubject: Alice OTP 112233\r\nMessage-ID: <alice-1@vendor.test>\r\n\r\nCode 112233\r\n";
        $aliceDeliv = $delivery->deliver('sales@example.test', 'shop@vendor.test', $aliceMail);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $aliceDeliv['status']);
        $aliceMsgId = (int) $aliceDeliv['messageId'];

        // Login as Bob -> cannot access Alice's address, collection, message, OTP, or EML
        $bobSess = $this->loginAs($router, 'bob', 'BobPass#2026!');
        $bobSalesResp = $router->handle('POST', '/api/addresses', [], [
            'random' => false,
            'localPart' => 'sales',
            'domain' => 'alt.example.test',
        ], $bobSess['csrf'], '127.0.0.1');
        self::assertSame(201, $bobSalesResp->statusCode);

        self::assertSame(404, $router->handle('GET', "/api/messages/{$aliceMsgId}", [], [], null, '127.0.0.1')->statusCode);
        self::assertSame(404, $router->handle('POST', "/api/messages/{$aliceMsgId}/pin", [], ['isPinned' => true], $bobSess['csrf'], '127.0.0.1')->statusCode);
        self::assertSame(404, $router->handle('DELETE', "/api/messages/{$aliceMsgId}", [], [], $bobSess['csrf'], '127.0.0.1')->statusCode);
        self::assertSame(404, $router->handle('PATCH', "/api/addresses/{$aliceAddrId}", [], ['paused' => true], $bobSess['csrf'], '127.0.0.1')->statusCode);
        self::assertSame(404, $router->handle('PATCH', "/api/addresses/{$aliceAddrId}/collection", [], ['collectionId' => null], $bobSess['csrf'], '127.0.0.1')->statusCode);
        self::assertSame(404, $router->handle('DELETE', "/api/addresses/{$aliceAddrId}", [], [], $bobSess['csrf'], '127.0.0.1')->statusCode);
        self::assertSame(404, $router->handle('PATCH', "/api/collections/{$aliceColId}", [], ['name' => 'Hijack'], $bobSess['csrf'], '127.0.0.1')->statusCode);

        $bobMsgs = $router->handle('GET', '/api/messages', [], [], null, '127.0.0.1');
        self::assertSame(0, $bobMsgs->data['total']);

        // Owner also does NOT see Alice's or Bob's private mail in Owner personal inbox endpoints
        $ownerSess = $this->loginAs($router, 'owner', 'OwnerStrong#2026!');
        self::assertSame(0, $router->handle('GET', '/api/messages', [], [], null, '127.0.0.1')->data['total']);
        self::assertSame(404, $router->handle('GET', "/api/messages/{$aliceMsgId}", [], [], null, '127.0.0.1')->statusCode);

        // Tombstone uniqueness blocks Bob from recreating Alice's deleted address even if granted example.test
        $bobRevived = $users->updateUser($ownerId, (int) $bob['id'], ['domainIds' => [(int) $dExample['id'], (int) $dAlt['id']]], '127.0.0.1');
        self::assertCount(2, $bobRevived['domains']);

        $_SESSION = $aliceSess['sessionSnapshot'];
        $delAlice = $router->handle('DELETE', "/api/addresses/{$aliceAddrId}", [], [], $aliceSess['csrf'], '127.0.0.1');
        self::assertSame(200, $delAlice->statusCode);

        $_SESSION = $bobSess['sessionSnapshot'];
        $bobTombConflict = $router->handle('POST', '/api/addresses', [], [
            'random' => false,
            'localPart' => 'sales',
            'domain' => 'example.test',
        ], $bobSess['csrf'], '127.0.0.1');
        self::assertSame(409, $bobTombConflict->statusCode);
        self::assertSame('ADDRESS_CONFLICT', $bobTombConflict->data['error']['code']);
        self::assertStringNotContainsString('alice', strtolower(json_encode($bobTombConflict->data) ?: ''));

        // Same-second session revocation via auth_epoch: pausing or resetting password kills Alice's existing session immediately
        $users->revokeSessions($ownerId, (int) $alice['id'], '127.0.0.1');
        $_SESSION = $aliceSess['sessionSnapshot'];
        self::assertSame(401, $router->handle('GET', '/api/addresses', [], [], null, '127.0.0.1')->statusCode);

        // Pausing Alice rejects both SMTP delivery and login without exposing active mail
        $bobAddrId = (int) $bobSalesResp->data['address']['id'];
        $bobMail = "From: ok@v.test\r\nTo: sales@alt.example.test\r\nSubject: Bob OK\r\n\r\nHi Bob\r\n";
        self::assertSame(DeliveryService::STATUS_DELIVERED, $delivery->deliver('sales@alt.example.test', 'ok@v.test', $bobMail)['status']);

        $users->updateUser($ownerId, (int) $bob['id'], ['status' => 'paused'], '127.0.0.1');
        self::assertSame(DeliveryService::STATUS_REJECTED_RECIPIENT, $delivery->deliver('sales@alt.example.test', 'ok@v.test', $bobMail)['status']);
        $_SESSION = [];
        $s2 = $router->handle('GET', '/api/session', [], [], null, '127.0.0.1');
        $bobPausedLogin = $router->handle('POST', '/api/login', [], ['username' => 'bob', 'password' => 'BobPass#2026!'], (string) $s2->data['loginCsrf'], '127.0.0.1');
        self::assertSame(403, $bobPausedLogin->statusCode);
        self::assertSame('AUTH_ACCOUNT_PAUSED', $bobPausedLogin->data['error']['code']);
    }

    public function testDualLayerQuotasMaxAddressesAndReconcile(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);
        $ctx = $this->buildRouter($pdo, $this->config);
        $ownerId = $ctx['auth']->createOrResetOwner('owner', 'OwnerStrong#2026!');
        /** @var DomainService $domains */
        $domains = $ctx['domains'];
        /** @var UserService $users */
        $users = $ctx['users'];
        /** @var AddressRepository $addrRepo */
        $addrRepo = $ctx['addrRepo'];
        /** @var DeliveryService $delivery */
        $delivery = $ctx['delivery'];
        /** @var StorageQuotaService $quota */
        $quota = $ctx['quota'];

        $dExample = $this->findDomainByName($domains, 'example.test');
        self::assertNotNull($dExample);

        // Policy default user quota = 1 MiB, override User A max 2 active addresses & 1 MiB custom quota
        $ctx['policy']->updateSection($ownerId, PolicyService::SECTION_STORAGE, [
            'quotaBytes' => 20_971_520,
            'defaultUserQuotaBytes' => 1_048_576,
        ]);

        $alice = $users->createUser($ownerId, [
            'username' => 'quota_alice',
            'password' => 'QuotaPass#2026!',
            'role' => 'user',
            'quotaBytes' => 1_048_576,
            'maxActiveAddresses' => 2,
            'domainIds' => [(int) $dExample['id']],
        ], '127.0.0.1');
        $bob = $users->createUser($ownerId, [
            'username' => 'quota_bob',
            'password' => 'QuotaPass#2026!',
            'role' => 'user',
            'quotaBytes' => 5_242_880,
            'domainIds' => [(int) $dExample['id']],
        ], '127.0.0.1');

        $a1 = $addrRepo->create((int) $alice['id'], 'example.test', false, 'qa1', TtlPreset::Never, null);
        $a2 = $addrRepo->create((int) $alice['id'], 'example.test', false, 'qa2', TtlPreset::Never, null);
        try {
            $addrRepo->create((int) $alice['id'], 'example.test', false, 'qa3', TtlPreset::Never, null);
            self::fail('Expected MAX_ACTIVE_ADDRESSES_REACHED');
        } catch (RuntimeException $e) {
            self::assertSame('MAX_ACTIVE_ADDRESSES_REACHED', $e->getMessage());
        }

        // Deleting qa2 frees the active slot immediately
        $addrRepo->deleteAddress((int) $alice['id'], (int) $a2['id']);
        $a3 = $addrRepo->create((int) $alice['id'], 'example.test', false, 'qa3', TtlPreset::Never, null);
        self::assertSame('qa3@example.test', $a3['fullAddress']);

        $b1 = $addrRepo->create((int) $bob['id'], 'example.test', false, 'qb1', TtlPreset::Never, null);

        // Deliver ~600 KB to Alice -> ok; second ~600 KB exceeds 1 MiB personal quota -> quota_exceeded, while Bob STILL receives!
        $chunk600 = str_repeat('A', 600_000);
        $emlAlice1 = "From: a@s.test\r\nTo: qa1@example.test\r\nSubject: Big 1\r\nMessage-ID: <q1@s.test>\r\n\r\n{$chunk600}\r\n";
        $emlAlice2 = "From: a@s.test\r\nTo: qa1@example.test\r\nSubject: Big 2\r\nMessage-ID: <q2@s.test>\r\n\r\n{$chunk600}\r\n";
        self::assertSame(DeliveryService::STATUS_DELIVERED, $delivery->deliver('qa1@example.test', 'a@s.test', $emlAlice1)['status']);
        self::assertSame(DeliveryService::STATUS_QUOTA_EXCEEDED, $delivery->deliver('qa1@example.test', 'a@s.test', $emlAlice2)['status']);

        $emlBob1 = "From: b@s.test\r\nTo: qb1@example.test\r\nSubject: Bob OK\r\nMessage-ID: <qb1@s.test>\r\n\r\n{$chunk600}\r\n";
        self::assertSame(DeliveryService::STATUS_DELIVERED, $delivery->deliver('qb1@example.test', 'b@s.test', $emlBob1)['status']);

        // Soft quota reduction below current usage succeeds without deleting existing mail
        $users->updateUser($ownerId, (int) $bob['id'], ['quotaBytes' => 1_048_576], '127.0.0.1');
        $bobUsed = $ctx['metrics']->getOwnerUsedBytes($pdo, (int) $bob['id']);
        self::assertGreaterThan(500_000, $bobUsed);

        // Corrupt counters intentionally and reconcile both global + per-owner counters
        $pdo->exec('UPDATE storage_usage_counters SET committed_bytes = 99999999 WHERE id = 1');
        $pdo->exec('UPDATE owner_storage_usage_counters SET committed_bytes = 0');
        $diskUsed = $ctx['storage']->getUsedBytes();
        $reconciled = $quota->reconcileQuotaState($diskUsed, true);
        self::assertSame($diskUsed, $reconciled['reconciledCommittedBytes']);
        $aliceUsedAfter = $ctx['metrics']->getOwnerUsedBytes($pdo, (int) $alice['id']);
        $bobUsedAfter = $ctx['metrics']->getOwnerUsedBytes($pdo, (int) $bob['id']);
        self::assertGreaterThan(500_000, $aliceUsedAfter);
        self::assertGreaterThan(500_000, $bobUsedAfter);
    }

    public function testV120UpgradeIdempotencyAndBackupV5MultiUserRestoreDrill(): void
    {
        $pdo = $this->pdo;
        self::assertNotNull($pdo);

        // 1. Simulate non-destructive v1.2.0 -> v1.3.0 upgrade from migrations 001..005
        $this->dropAllDatabaseObjects($pdo);
        $migrationsDir = dirname(__DIR__, 2) . '/migrations';
        $preDir = $this->tmpDir . '/pre-migrations';
        mkdir($preDir, 0750, true);
        foreach ([
            '001_initial_schema.sql',
            '002_v110_policy_and_quota.sql',
            '003_v110_backups_and_jobs.sql',
            '004_v110_antispam_and_telemetry.sql',
            '005_v120_collections_and_ui_prefs.sql',
        ] as $mf) {
            copy($migrationsDir . DIRECTORY_SEPARATOR . $mf, $preDir . DIRECTORY_SEPARATOR . $mf);
        }
        (new Migrator($pdo, $preDir))->migrate();

        // Populate pre-v1.3.0 owner, domain, address, and stored message bytes
        $preHash = password_hash('LegacyOwner#2026!', PASSWORD_ARGON2ID);
        $pdo->prepare('INSERT INTO owners (username, password_hash, created_at, updated_at, password_changed_at) VALUES (\'owner\', :ph, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())')->execute(['ph' => $preHash]);
        $legacyOwnerId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO mail_domains (domain, is_active, is_primary, created_at) VALUES ('example.test', 1, 1, UTC_TIMESTAMP())");
        $legacyDomId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO mail_addresses (owner_id, domain_id, local_part, full_address, ttl_preset, status, created_at, updated_at) VALUES (:oid, :did, \'legacy\', \'legacy@example.test\', \'never\', \'active\', UTC_TIMESTAMP(), UTC_TIMESTAMP())')
            ->execute(['oid' => $legacyOwnerId, 'did' => $legacyDomId]);
        $legacyAddrId = (int) $pdo->lastInsertId();
        $preStorage = new FileStorage($this->config->storagePath, $this->config->maxStorageBytes);
        $preStorage->ensureDirectoryStructure();
        $preEmlPayload = "From: a@example.test\r\nTo: legacy@example.test\r\nSubject: Pre-upgrade\r\n\r\n" . str_repeat('X', 4020) . "\r\n";
        $preStaged = $preStorage->stageBytes('eml', 'eml', $preEmlPayload);
        $preStorage->promoteStaged($preStaged['stagingPath'], $preStaged['targetKey']);
        $preEmlSize = strlen($preEmlPayload);

        $pdo->prepare(
            'INSERT INTO messages (owner_id, address_id, delivery_fingerprint, envelope_recipient, subject, text_body, raw_eml_key, raw_eml_size, raw_eml_sha256, is_pinned, received_at)
             VALUES (:oid, :aid, :fp, \'legacy@example.test\', \'Pre-upgrade\', \'Body\', :ekey, :esize, :esha, 1, UTC_TIMESTAMP(6))'
        )->execute([
            'oid' => $legacyOwnerId,
            'aid' => $legacyAddrId,
            'fp' => hash('sha256', 'legacy-fixture-msg'),
            'ekey' => $preStaged['targetKey'],
            'esize' => $preEmlSize,
            'esha' => hash('sha256', $preEmlPayload),
        ]);

        // Run 006 upgrade + verify idempotency, statement re-execution, and backfill
        $preUpgradeMigrator = new Migrator($pdo, $migrationsDir);
        $applied = $preUpgradeMigrator->migrate();
        self::assertSame(['006_v130_domains_and_users', '007_v140_browser_integration'], $applied);
        self::assertSame([], $preUpgradeMigrator->migrate());

        $sql006 = file_get_contents($migrationsDir . '/006_v130_domains_and_users.sql');
        self::assertNotFalse($sql006);
        foreach (Migrator::splitStatements($sql006) as $stmt006) {
            $pdo->exec($stmt006);
        }

        $ownerRow = $pdo->query("SELECT role, status FROM owners WHERE id = {$legacyOwnerId}")->fetch();
        self::assertSame('owner', $ownerRow['role']);
        self::assertSame('active', $ownerRow['status']);
        $domRow = $pdo->query("SELECT status, is_default FROM mail_domains WHERE id = {$legacyDomId}")->fetch();
        self::assertSame('active', $domRow['status']);
        self::assertSame(1, (int) $domRow['is_default']);
        $backfilledBytes = (int) $pdo->query("SELECT committed_bytes FROM owner_storage_usage_counters WHERE owner_id = {$legacyOwnerId}")->fetchColumn();
        self::assertSame($preEmlSize, $backfilledBytes);

        // 2. Full Backup Manifest v5 create & isolated restore with 2 owners, 2 domains, binary attachment & permissions
        $ctx = $this->buildRouter($pdo, $this->config);
        $domains = $ctx['domains'];
        $users = $ctx['users'];
        $altDom = $domains->createDomain($legacyOwnerId, ['domain' => 'backup.example.test'], '127.0.0.1');
        $domains->updateDomain($legacyOwnerId, (int) $altDom['id'], ['action' => 'activate'], '127.0.0.1');

        $secondUser = $users->createUser($legacyOwnerId, [
            'username' => 'backup_user',
            'password' => 'BackupUser#2026!',
            'role' => 'user',
            'quotaBytes' => 4_194_304,
            'domainIds' => [(int) $altDom['id']],
        ], '127.0.0.1');
        $userCol = $ctx['colRepo']->create((int) $secondUser['id'], 'Receipts');
        $userAddr = $ctx['addrRepo']->create((int) $secondUser['id'], 'backup.example.test', false, 'inv', TtlPreset::Never, 'acme.test', (int) $userCol['id']);

        $pngBin = "\x89PNG\r\n\x1a\n" . random_bytes(128);
        $boundary = 'bnd-' . bin2hex(random_bytes(4));
        $emlWithAtt = "From: bill@acme.test\r\nTo: inv@backup.example.test\r\nSubject: Invoice Attachment\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nSee file.\r\n--{$boundary}\r\nContent-Type: image/png; name=\"logo.png\"\r\nContent-Disposition: attachment; filename=\"logo.png\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($pngBin)) . "\r\n--{$boundary}--\r\n";
        $delivAtt = $ctx['delivery']->deliver('inv@backup.example.test', 'bill@acme.test', $emlWithAtt);
        self::assertSame(DeliveryService::STATUS_DELIVERED, $delivAtt['status']);

        $attRow = $pdo->query("SELECT id, sha256, storage_key FROM message_attachments WHERE message_id = " . (int) $delivAtt['messageId'])->fetch();
        self::assertIsArray($attRow);
        $origSha = (string) $attRow['sha256'];
        self::assertSame(hash('sha256', $pngBin), $origSha);

        /** @var FileStorage $storage */
        $storage = $ctx['storage'];
        $backupSvc = new BackupService($pdo, $storage);
        $archivesDir = $this->tmpDir . '/v5-archives';
        $created = $backupSvc->createVerifiedArchive($archivesDir, 'v5-drill', BackupService::MODE_FULL);
        $inspect = $backupSvc->inspectArchive($created['archivePath'], true);
        self::assertSame(5, $inspect['manifestVersion']);
        self::assertTrue($inspect['bytesIntegrityVerified']);
        self::assertTrue($inspect['completenessVerified']);

        // Restore into wiped target environment with separate storage folder
        $targetStoragePath = $this->tmpDir . '/restored-storage';
        $targetStorage = new FileStorage($targetStoragePath, $this->config->maxStorageBytes);
        $this->dropAllDatabaseObjects($pdo);
        $freshMigrator = new Migrator($pdo, dirname(__DIR__, 2) . '/migrations');
        $freshMigrator->migrate();

        $restoreSvc = new BackupService($pdo, $targetStorage);
        $restoredCounts = $restoreSvc->restoreBackup($created['archivePath'], true);
        self::assertSame(2, $restoredCounts['owners']);
        self::assertSame(2, $restoredCounts['domains']);
        self::assertSame(1, $restoredCounts['domainPermissions']);
        self::assertGreaterThanOrEqual(1, $restoredCounts['attachments']);

        // Byte-for-byte SHA-256 verification of attachment + Postfix view + RBAC isolation after restore
        $restoredAtt = $pdo->query("SELECT storage_key, sha256 FROM message_attachments WHERE sha256 = " . $pdo->quote($origSha))->fetch();
        self::assertIsArray($restoredAtt);
        $restoredBytes = $targetStorage->readByKey((string) $restoredAtt['storage_key']);
        self::assertSame($origSha, hash('sha256', $restoredBytes));
        self::assertContains('backup.example.test', $pdo->query('SELECT domain FROM v_active_postfix_domains')->fetchAll(PDO::FETCH_COLUMN));

        $restoredCfg = AppConfig::fromArray([
            'APP_ENV' => 'testing',
            'APP_SECRET' => str_repeat('z', 64),
            'APP_URL' => 'https://temp.example.test',
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_HOST' => $this->host,
            'DB_PORT' => (string) $this->port,
            'DB_NAME' => $this->dbName,
            'DB_USER' => $this->user,
            'DB_PASSWORD' => $this->pass,
            'STORAGE_PATH' => $targetStoragePath,
            'BACKUPS_PATH' => $this->tmpDir . '/backups',
            'MAX_STORAGE_BYTES' => '20971520',
            'DISK_RESERVE_BYTES' => '0',
        ]);
        $postRestoreCtx = $this->buildRouter($pdo, $restoredCfg);
        $postUserSess = $this->loginAs($postRestoreCtx['router'], 'backup_user', 'BackupUser#2026!');
        self::assertSame('user', $postUserSess['data']['role']);
        self::assertSame(403, $postRestoreCtx['router']->handle('GET', '/api/admin/overview', [], [], null, '127.0.0.1')->statusCode);
        self::assertSame(1, $postRestoreCtx['router']->handle('GET', '/api/messages', [], [], null, '127.0.0.1')->data['total']);

        // Verify legacy Manifest v4 bundle blocks default --wipe and succeeds ONLY with allowIncomplete=true
        $v4Dir = $this->tmpDir . '/legacy-v4-bundle';
        $postRestoreCtx['storage']->ensureDirectoryStructure();
        (new BackupService($pdo, $postRestoreCtx['storage']))->createBackup($v4Dir, BackupService::MODE_FULL);
        $v4Manifest = json_decode((string) file_get_contents($v4Dir . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $v4Manifest['manifestVersion'] = 4;
        $v4Manifest['requiredTables'] = array_values(array_filter(
            $v4Manifest['requiredTables'],
            static fn (string $t): bool => $t !== 'owner_domain_permissions'
        ));
        unset($v4Manifest['data']['owner_domain_permissions'], $v4Manifest['counts']['domainPermissions']);
        file_put_contents($v4Dir . '/manifest.json', json_encode($v4Manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $v4Inspect = $restoreSvc->inspectArchive($v4Dir, true);
        self::assertFalse($v4Inspect['completenessVerified']);
        self::assertTrue($v4Inspect['legacyFormat']);

        try {
            $restoreSvc->restoreBackup($v4Dir, true);
            self::fail('Expected legacy v4 bundle --wipe without allowIncomplete to be rejected');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Refusing --wipe restore from an incomplete or legacy backup archive', $e->getMessage());
            self::assertStringContainsString('Legacy manifestVersion=4', $e->getMessage());
        }

        $v4Counts = $restoreSvc->restoreBackup($v4Dir, true, ['allowIncomplete' => true]);
        self::assertSame(2, $v4Counts['domains']);
    }
}
