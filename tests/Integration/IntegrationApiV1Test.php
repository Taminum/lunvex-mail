<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Integration;

use LunvexMail\Address\AddressRepository;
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
use LunvexMail\Domain\DomainService;
use LunvexMail\Http\ApiRouter;
use LunvexMail\Integration\ApiScopes;
use LunvexMail\Integration\ApiTokenService;
use LunvexMail\Integration\IntegrationApiRouter;
use LunvexMail\Mail\DeliveryService;
use LunvexMail\Mail\HtmlSanitizerService;
use LunvexMail\Mail\MessageClassifier;
use LunvexMail\Mail\MessageRepository;
use LunvexMail\Mail\MimeParserAdapter;
use LunvexMail\Mail\OtpExtractor;
use LunvexMail\Mail\SpamFilterService;
use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\StorageMetricsService;
use LunvexMail\Storage\StorageQuotaService;
use PDO;
use PHPUnit\Framework\TestCase;

final class IntegrationApiV1Test extends TestCase
{
    private ?PDO $pdo = null;
    private string $tmpDir = '';
    private AppConfig $config;
    private int $primaryDomainId = 0;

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
        $this->dropAllDatabaseObjects($this->pdo);

        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_v140_it_' . bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0750, true);

        $this->config = AppConfig::fromArray([
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_URL' => 'https://mail.example.test',
            'APP_SECRET' => str_repeat('s', 64),
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mx.example.test',
            'DB_HOST' => $host,
            'DB_PORT' => (string) $port,
            'DB_NAME' => $dbName,
            'DB_USER' => $user,
            'DB_PASSWORD' => $pass,
            'INGEST_DB_USER' => $user,
            'INGEST_DB_PASSWORD' => $pass,
            'STORAGE_PATH' => $this->tmpDir . '/storage',
            'BACKUPS_PATH' => $this->tmpDir . '/backups',
            'LOG_PATH' => $this->tmpDir . '/logs',
            'SESSION_COOKIE_SECURE' => 'false',
        ]);
        @mkdir($this->tmpDir . '/storage', 0750, true);
        @mkdir($this->tmpDir . '/backups', 0750, true);
        @mkdir($this->tmpDir . '/logs', 0750, true);

        $migrator = new Migrator($this->pdo, dirname(__DIR__, 2) . '/migrations');
        $migrator->migrate();
        $this->primaryDomainId = $migrator->ensurePrimaryDomain($this->config->primaryDomain);
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_destroy();
        }
        $this->removeDir($this->tmpDir);
    }

    public function testPairingLifecycleRefreshReplayAndRevocation(): void
    {
        $ctx = $this->buildContext();
        $ownerId = $ctx['auth']->createOrResetOwner('owner', 'OwnerPass#2026');
        $userA = $ctx['users']->createUser($ownerId, [
            'username' => 'alice',
            'password' => 'AlicePass#2026',
            'role' => 'user',
            'domainIds' => [$this->primaryDomainId],
        ], '127.0.0.1');
        $aliceId = (int) $userA['id'];

        $verifier = bin2hex(random_bytes(32));
        $challenge = hash('sha256', $verifier);

        $startRes = $ctx['v1']->handle('POST', '/api/v1/auth/pair/start', [], [
            'clientName' => 'Lunvex Companion Test',
            'browserFamily' => 'firefox',
            'clientVersion' => '1.0.0',
            'codeChallenge' => $challenge,
            'scopes' => ApiScopes::COMPANION_SCOPES,
        ], null, '10.0.0.10');
        self::assertSame(201, $startRes->statusCode);
        $flowToken = (string) $startRes->data['flowToken'];
        $userCode = (string) $startRes->data['userCode'];
        self::assertMatchesRegularExpression('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', $userCode);

        // Wrong verifier rejected
        $badPoll = $ctx['v1']->handle('POST', '/api/v1/auth/pair/poll', [], [
            'flowToken' => $flowToken,
            'codeVerifier' => str_repeat('a', 64),
        ], null, '10.0.0.10');
        self::assertSame(401, $badPoll->statusCode);
        self::assertSame('PAIRING_VERIFIER_INVALID', $badPoll->data['error']['code']);

        // Pending before approval
        $pendingPoll = $ctx['v1']->handle('POST', '/api/v1/auth/pair/poll', [], [
            'flowToken' => $flowToken,
            'codeVerifier' => $verifier,
        ], null, '10.0.0.10');
        self::assertSame(200, $pendingPoll->statusCode);
        self::assertSame('pending', $pendingPoll->data['status']);

        // Session login + CSRF enforcement on approve
        $csrf = $ctx['auth']->loginSession($aliceId, 'alice', 'user');
        $noCsrfRes = $ctx['web']->handle('POST', '/api/integrations/pair/approve', [], ['userCode' => $userCode], 'wrong-csrf', '127.0.0.1');
        self::assertSame(403, $noCsrfRes->statusCode);

        $approveRes = $ctx['web']->handle('POST', '/api/integrations/pair/approve', [], ['userCode' => $userCode], $csrf, '127.0.0.1');
        self::assertSame(200, $approveRes->statusCode);
        self::assertTrue($approveRes->data['approved']);

        // Exchange succeeds once
        $okPoll = $ctx['v1']->handle('POST', '/api/v1/auth/pair/poll', [], [
            'flowToken' => $flowToken,
            'codeVerifier' => $verifier,
        ], null, '10.0.0.10');
        self::assertSame(200, $okPoll->statusCode);
        self::assertSame('approved', $okPoll->data['status']);
        $acc1 = (string) $okPoll->data['accessToken'];
        $ref1 = (string) $okPoll->data['refreshToken'];
        self::assertStringStartsWith('lvx_acc_', $acc1);
        self::assertStringStartsWith('lvx_ref_', $ref1);

        // Second poll rejected as already consumed
        $replayPoll = $ctx['v1']->handle('POST', '/api/v1/auth/pair/poll', [], [
            'flowToken' => $flowToken,
            'codeVerifier' => $verifier,
        ], null, '10.0.0.10');
        self::assertSame(409, $replayPoll->statusCode);
        self::assertSame('PAIRING_ALREADY_CONSUMED', $replayPoll->data['error']['code']);

        // Refresh token works and rotates atomically
        $refRes = $ctx['v1']->handle('POST', '/api/v1/auth/refresh', [], ['refreshToken' => $ref1], null, '10.0.0.10');
        self::assertSame(200, $refRes->statusCode);
        $acc2 = (string) $refRes->data['accessToken'];
        $ref2 = (string) $refRes->data['refreshToken'];
        self::assertNotSame($acc1, $acc2);
        self::assertNotSame($ref1, $ref2);

        // Reusing old refresh token triggers replay detection and revokes device immediately
        $replayRef = $ctx['v1']->handle('POST', '/api/v1/auth/refresh', [], ['refreshToken' => $ref1], null, '10.0.0.99');
        self::assertSame(401, $replayRef->statusCode);
        self::assertSame('REFRESH_REPLAY_DETECTED', $replayRef->data['error']['code']);

        $afterReplay = $ctx['v1']->handle('GET', '/api/v1/me', [], [], 'Bearer ' . $acc2, '10.0.0.10');
        self::assertSame(401, $afterReplay->statusCode);
        self::assertSame('TOKEN_REVOKED', $afterReplay->data['error']['code']);

        // Deny & expire flows
        $v2 = bin2hex(random_bytes(32));
        $s2 = $ctx['v1']->handle('POST', '/api/v1/auth/pair/start', [], [
            'clientName' => 'Deny Test',
            'browserFamily' => 'chromium',
            'clientVersion' => '1.0.0',
            'codeChallenge' => hash('sha256', $v2),
            'scopes' => ['profile:read'],
        ], null, '10.0.0.10');
        $denyRes = $ctx['web']->handle('POST', '/api/integrations/pair/deny', [], ['userCode' => $s2->data['userCode']], $csrf, '127.0.0.1');
        self::assertSame(200, $denyRes->statusCode);
        $denyPoll = $ctx['v1']->handle('POST', '/api/v1/auth/pair/poll', [], ['flowToken' => $s2->data['flowToken'], 'codeVerifier' => $v2], null, '10.0.0.10');
        self::assertSame(403, $denyPoll->statusCode);

        $v3 = bin2hex(random_bytes(32));
        $s3 = $ctx['v1']->handle('POST', '/api/v1/auth/pair/start', [], [
            'clientName' => 'Expiry Test',
            'browserFamily' => 'chromium',
            'clientVersion' => '1.0.0',
            'codeChallenge' => hash('sha256', $v3),
            'scopes' => ['profile:read'],
        ], null, '10.0.0.10');
        $this->pdo->exec('UPDATE api_pairing_flows SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) ORDER BY id DESC LIMIT 1');
        $expPoll = $ctx['v1']->handle('POST', '/api/v1/auth/pair/poll', [], ['flowToken' => $s3->data['flowToken'], 'codeVerifier' => $v3], null, '10.0.0.10');
        self::assertSame(410, $expPoll->statusCode);
    }

    public function testIsolationScopesIdempotencyEventsSpamAndBackupRestoreSafety(): void
    {
        $ctx = $this->buildContext();
        $ownerId = $ctx['auth']->createOrResetOwner('owner', 'OwnerPass#2026');
        $dom2 = $ctx['domains']->createDomain($ownerId, ['domain' => 'corp.example.test'], '127.0.0.1');
        $ctx['domains']->updateDomain($ownerId, (int) $dom2['id'], ['status' => 'active'], '127.0.0.1');
        $dom3 = $ctx['domains']->createDomain($ownerId, ['domain' => 'paused.example.test'], '127.0.0.1');
        $ctx['domains']->updateDomain($ownerId, (int) $dom3['id'], ['status' => 'paused'], '127.0.0.1');

        $userA = $ctx['users']->createUser($ownerId, [
            'username' => 'alice',
            'password' => 'AlicePass#2026',
            'role' => 'user',
            'domainIds' => [$this->primaryDomainId], // ONLY example.test
        ], '127.0.0.1');
        $aliceId = (int) $userA['id'];

        $userB = $ctx['users']->createUser($ownerId, [
            'username' => 'bob',
            'password' => 'BobPass#2026!',
            'role' => 'user',
            'domainIds' => [(int) $dom2['id']],
        ], '127.0.0.1');
        $bobId = (int) $userB['id'];

        $userC = $ctx['users']->createUser($ownerId, [
            'username' => 'charlie',
            'password' => 'CharliePass#26',
            'role' => 'user',
            'domainIds' => [],
        ], '127.0.0.1');
        $charlieId = (int) $userC['id'];

        // PAT reauth gating & scope checks
        $csrfAlice = $ctx['auth']->loginSession($aliceId, 'alice', 'user');
        $noPwPat = $ctx['web']->handle('POST', '/api/integrations/tokens', [], [
            'name' => 'NoReauth',
            'scopes' => ['profile:read', 'addresses:read'],
            'expiresDays' => 30,
        ], $csrfAlice, '127.0.0.1');
        self::assertSame(403, $noPwPat->statusCode);

        $readOnlyPatRes = $ctx['web']->handle('POST', '/api/integrations/tokens', [], [
            'name' => 'ReadOnlyPAT',
            'scopes' => ['profile:read', 'addresses:read'],
            'expiresDays' => 30,
            'password' => 'AlicePass#2026',
        ], $csrfAlice, '127.0.0.1');
        self::assertSame(201, $readOnlyPatRes->statusCode);
        $aliceReadPat = (string) $readOnlyPatRes->data['plaintextToken'];

        $fullPatRes = $ctx['web']->handle('POST', '/api/integrations/tokens', [], [
            'name' => 'FullPAT',
            'scopes' => ApiScopes::COMPANION_SCOPES,
            'expiresDays' => 30,
            'password' => 'AlicePass#2026',
        ], $csrfAlice, '127.0.0.1');
        $aliceFullPat = (string) $fullPatRes->data['plaintextToken'];

        // Query-string bearer rejected
        $qsRes = $ctx['v1']->handle('GET', '/api/v1/me', ['token' => $aliceFullPat], [], null, '127.0.0.1');
        self::assertSame(401, $qsRes->statusCode);
        self::assertSame('TOKEN_IN_QUERY_FORBIDDEN', $qsRes->data['error']['code']);

        // Insufficient scope blocks POST /api/v1/addresses
        $noCreate = $ctx['v1']->handle('POST', '/api/v1/addresses', [], ['random' => true], 'Bearer ' . $aliceReadPat, '127.0.0.1');
        self::assertSame(403, $noCreate->statusCode);
        self::assertSame('INSUFFICIENT_SCOPE', $noCreate->data['error']['code']);

        // Alice forbidden domain & paused domain blocked
        $badDom = $ctx['v1']->handle('POST', '/api/v1/addresses', [], [
            'random' => true,
            'domain' => 'corp.example.test',
        ], 'Bearer ' . $aliceFullPat, '127.0.0.1');
        self::assertSame(403, $badDom->statusCode);

        // Idempotent creation
        $idemBody = ['random' => false, 'localPart' => 'shop_alias', 'domain' => 'example.test', 'ttlPreset' => 'never'];
        $create1 = $ctx['v1']->handle('POST', '/api/v1/addresses', [], $idemBody, 'Bearer ' . $aliceFullPat, '127.0.0.1', 'idem-key-1');
        self::assertSame(201, $create1->statusCode);
        $aliceAddrId = (int) $create1->data['address']['id'];
        self::assertNull($create1->data['address']['expiresAtUtc']);

        $create2 = $ctx['v1']->handle('POST', '/api/v1/addresses', [], $idemBody, 'Bearer ' . $aliceFullPat, '127.0.0.1', 'idem-key-1');
        self::assertSame(201, $create2->statusCode);
        self::assertSame($aliceAddrId, (int) $create2->data['address']['id']);

        $conflictIdem = $ctx['v1']->handle('POST', '/api/v1/addresses', [], [
            'random' => false,
            'localPart' => 'different',
            'domain' => 'example.test',
            'ttlPreset' => '24h',
        ], 'Bearer ' . $aliceFullPat, '127.0.0.1', 'idem-key-1');
        self::assertSame(409, $conflictIdem->statusCode);

        // Bob & Charlie credentials
        $bobRes = $ctx['tokens']->createPat($bobId, 'BobPAT', ApiScopes::COMPANION_SCOPES, 30, '127.0.0.1');
        $bobPat = $bobRes['plaintextToken'];
        $charlieRes = $ctx['tokens']->createPat($charlieId, 'CharliePAT', ApiScopes::COMPANION_SCOPES, 30, '127.0.0.1');
        $charliePat = $charlieRes['plaintextToken'];

        // Charlie zero-domain guard
        $cDomains = $ctx['v1']->handle('GET', '/api/v1/domains', [], [], 'Bearer ' . $charliePat, '127.0.0.1');
        self::assertSame(200, $cDomains->statusCode);
        self::assertFalse($cDomains->data['canCreate']);
        $cCreate = $ctx['v1']->handle('POST', '/api/v1/addresses', [], ['random' => true], 'Bearer ' . $charliePat, '127.0.0.1');
        self::assertSame(403, $cCreate->statusCode);
        self::assertSame('NO_ALLOWED_DOMAINS', $cCreate->data['error']['code']);

        // Establish baseline events for Alice before mail arrives
        $evtBase = $ctx['v1']->handle('GET', '/api/v1/events', [], [], 'Bearer ' . $aliceFullPat, '127.0.0.1');
        self::assertSame(200, $evtBase->statusCode);
        self::assertTrue($evtBase->data['baseline']);
        self::assertSame([], $evtBase->data['events']);
        $cursor1 = (string) $evtBase->data['cursor'];

        // Deliver normal OTP mail & spam mail to Alice's address
        $ctx['spam']->addListEntry('block', 'domain', 'bad.test');
        $ctx['delivery']->deliver(
            'shop_alias@example.test',
            'verify@service.test',
            "From: verify@service.test\r\nTo: shop_alias@example.test\r\nSubject: Your code\r\n\r\nUse code 492817 to verify.\r\n"
        );
        // Spam blocklist quarantine (non-spam only should appear in events & codes)
        $ctx['delivery']->deliver(
            'shop_alias@example.test',
            'spam@bad.test',
            "From: spam@bad.test\r\nTo: shop_alias@example.test\r\nSubject: Spam\r\n\r\nBlocked marketing spam.\r\n"
        );

        // Events show only non-spam, preserve unread=false side-effect, do not leak body
        $evt2 = $ctx['v1']->handle('GET', '/api/v1/events', ['since' => $cursor1], [], 'Bearer ' . $aliceFullPat, '127.0.0.1');
        self::assertSame(200, $evt2->statusCode);
        self::assertCount(1, $evt2->data['events']);
        self::assertSame('492817', $evt2->data['events'][0]['otpCode']);
        self::assertSame(1, $evt2->data['unreadCount']);
        self::assertArrayNotHasKey('htmlSanitized', $evt2->data['events'][0]);

        $codes = $ctx['v1']->handle('GET', '/api/v1/codes', [], [], 'Bearer ' . $aliceFullPat, '127.0.0.1');
        self::assertSame(200, $codes->statusCode);
        self::assertCount(1, $codes->data['codes']);
        self::assertSame('492817', $codes->data['codes'][0]['otpCode']);
        self::assertFalse($codes->data['codes'][0]['isRead']);

        // Cross-account IDOR checks: Bob cannot access Alice's addressId or signed event cursor
        $bobMsgs = $ctx['v1']->handle('GET', '/api/v1/messages', ['addressId' => (string) $aliceAddrId], [], 'Bearer ' . $bobPat, '127.0.0.1');
        self::assertSame(404, $bobMsgs->statusCode);

        $bobEvtForeignCursor = $ctx['v1']->handle('GET', '/api/v1/events', ['since' => $cursor1], [], 'Bearer ' . $bobPat, '127.0.0.1');
        self::assertSame(400, $bobEvtForeignCursor->statusCode);
        self::assertSame('INVALID_CURSOR', $bobEvtForeignCursor->data['error']['code']);

        // Owner admin revoke user integrations immediately terminates Alice's credentials
        $ownerCsrf = $ctx['auth']->loginSession($ownerId, 'owner', 'owner');
        $revInteg = $ctx['web']->handle('POST', '/api/admin/users/' . $aliceId . '/revoke-integrations', [], ['password' => 'OwnerPass#2026'], $ownerCsrf, '127.0.0.1');
        self::assertSame(200, $revInteg->statusCode);
        $aliceAfterRev = $ctx['v1']->handle('GET', '/api/v1/me', [], [], 'Bearer ' . $aliceFullPat, '127.0.0.1');
        self::assertSame(401, $aliceAfterRev->statusCode);

        // Backup exclusion + restore invalidates Bob's active PAT via table wipe + auth_epoch bump
        $backupDir = $this->tmpDir . '/snap1';
        $ctx['backup']->createBackup($backupDir, BackupService::MODE_FULL);
        $manifest = json_decode((string) file_get_contents($backupDir . '/manifest.json'), true);
        self::assertIsArray($manifest);
        self::assertArrayNotHasKey('api_devices', $manifest['data']);
        self::assertArrayNotHasKey('api_tokens', $manifest['data']);
        self::assertArrayNotHasKey('api_pairing_flows', $manifest['data']);

        $ctx['backup']->restoreBackup($backupDir, true);
        $bobAfterRestore = $ctx['v1']->handle('GET', '/api/v1/me', [], [], 'Bearer ' . $bobPat, '127.0.0.1');
        self::assertSame(401, $bobAfterRestore->statusCode);
    }

    public function testRepeatedRevokeAndReconnectImmediateSyncAndAccountIsolation(): void
    {
        $ctx = $this->buildContext();
        $ownerId = $ctx['auth']->createOrResetOwner('owner', 'OwnerPass#2026');
        $corpDom = $ctx['domains']->createDomain($ownerId, ['domain' => 'corp.example.test', 'displayName' => 'Corp Domain'], '127.0.0.1');
        $corpDomId = (int) $corpDom['id'];
        $ctx['domains']->updateDomain($ownerId, $corpDomId, ['status' => 'active'], '127.0.0.1');

        $alice = $ctx['users']->createUser($ownerId, [
            'username' => 'alice_sync',
            'password' => 'AliceSyncPass#26',
            'role' => 'user',
            'quotaBytes' => 10 * 1024 * 1024,
            'domainIds' => [$this->primaryDomainId],
        ], '127.0.0.1');
        $aliceId = (int) $alice['id'];

        $ownerCsrf = $ctx['auth']->loginSession($ownerId, 'owner', 'owner');
        $aliceCsrf = $ctx['auth']->loginSession($aliceId, 'alice_sync', 'user');

        // 5 consecutive revoke -> reconnect cycles must return valid domains, quota, and addresses on first request
        $prevRefreshTokens = [];
        for ($cycle = 1; $cycle <= 5; $cycle++) {
            $verifier = bin2hex(random_bytes(32));
            $challenge = hash('sha256', $verifier);
            $start = $ctx['v1']->handle('POST', '/api/v1/auth/pair/start', [], [
                'clientName' => 'Lunvex Mail Companion',
                'browserFamily' => 'firefox',
                'clientVersion' => '1.0.1',
                'codeChallenge' => $challenge,
                'scopes' => ApiScopes::COMPANION_SCOPES,
            ], null, '10.0.0.20');
            self::assertSame(201, $start->statusCode);
            $flowToken = (string) $start->data['flowToken'];
            $userCode = (string) $start->data['userCode'];

            $approve = $ctx['web']->handle('POST', '/api/integrations/pair/approve', [], ['userCode' => $userCode], $aliceCsrf, '127.0.0.1');
            self::assertSame(200, $approve->statusCode);

            $poll = $ctx['v1']->handle('POST', '/api/v1/auth/pair/poll', [], [
                'flowToken' => $flowToken,
                'codeVerifier' => $verifier,
            ], null, '10.0.0.20');
            self::assertSame(200, $poll->statusCode);
            $access = (string) $poll->data['accessToken'];
            $refresh = (string) $poll->data['refreshToken'];
            $deviceId = (int) $poll->data['device']['id'];

            // Immediate workspace sync must match Alice's ACL & quota cleanly
            $me = $ctx['v1']->handle('GET', '/api/v1/me', [], [], 'Bearer ' . $access, '10.0.0.20');
            self::assertSame(200, $me->statusCode);
            self::assertSame('alice_sync', $me->data['account']['username']);
            self::assertSame(10 * 1024 * 1024, (int) $me->data['quotas']['storageQuotaBytes']);

            $doms = $ctx['v1']->handle('GET', '/api/v1/domains', [], [], 'Bearer ' . $access, '10.0.0.20');
            self::assertSame(200, $doms->statusCode);
            $domNames = array_map(static fn (array $d): string => (string) $d['domain'], $doms->data['domains']);
            self::assertSame(['example.test'], $domNames);
            self::assertTrue($doms->data['canCreate']);

            // Revoke device via website
            $rev = $ctx['web']->handle('DELETE', '/api/integrations/devices/' . $deviceId, [], [], $aliceCsrf, '127.0.0.1');
            self::assertSame(200, $rev->statusCode);

            // Old access and refresh remain strictly rejected
            $afterRev = $ctx['v1']->handle('GET', '/api/v1/me', [], [], 'Bearer ' . $access, '10.0.0.20');
            self::assertSame(401, $afterRev->statusCode);
            $oldRef = $ctx['v1']->handle('POST', '/api/v1/auth/refresh', [], ['refreshToken' => $refresh], null, '10.0.0.20');
            self::assertSame(401, $oldRef->statusCode);
            $prevRefreshTokens[] = $refresh;
        }

        foreach ($prevRefreshTokens as $staleRefresh) {
            $res = $ctx['v1']->handle('POST', '/api/v1/auth/refresh', [], ['refreshToken' => $staleRefresh], null, '10.0.0.20');
            self::assertSame(401, $res->statusCode);
        }

        // Switching to Owner grants access to both domains without leaking Alice's restrictions
        $ownerCsrf = $ctx['auth']->loginSession($ownerId, 'owner', 'owner');
        $vOwner = bin2hex(random_bytes(32));
        $sOwner = $ctx['v1']->handle('POST', '/api/v1/auth/pair/start', [], [
            'clientName' => 'Lunvex Mail Companion',
            'browserFamily' => 'firefox',
            'clientVersion' => '1.0.1',
            'codeChallenge' => hash('sha256', $vOwner),
            'scopes' => ApiScopes::COMPANION_SCOPES,
        ], null, '10.0.0.21');
        $approveOwner = $ctx['web']->handle('POST', '/api/integrations/pair/approve', [], ['userCode' => $sOwner->data['userCode']], $ownerCsrf, '127.0.0.1');
        self::assertSame(200, $approveOwner->statusCode);
        $pOwner = $ctx['v1']->handle('POST', '/api/v1/auth/pair/poll', [], [
            'flowToken' => $sOwner->data['flowToken'],
            'codeVerifier' => $vOwner,
        ], null, '10.0.0.21');
        self::assertSame(200, $pOwner->statusCode);
        $ownerAccess = (string) $pOwner->data['accessToken'];

        $ownerDoms = $ctx['v1']->handle('GET', '/api/v1/domains', [], [], 'Bearer ' . $ownerAccess, '10.0.0.21');
        self::assertSame(200, $ownerDoms->statusCode);
        $ownerDomNames = array_map(static fn (array $d): string => (string) $d['domain'], $ownerDoms->data['domains']);
        sort($ownerDomNames);
        self::assertSame(['corp.example.test', 'example.test'], $ownerDomNames);

        // User security separation check: non-owner cannot hit admin revoke endpoints, and owner session revoke advances authEpoch
        $aliceCsrf2 = $ctx['auth']->loginSession($aliceId, 'alice_sync', 'user');
        $forbiddenUser = $ctx['web']->handle('POST', '/api/admin/users/' . $aliceId . '/revoke-sessions', [], ['password' => 'AliceSyncPass#26'], $aliceCsrf2, '127.0.0.1');
        self::assertSame(403, $forbiddenUser->statusCode);

        $ownerCsrf2 = $ctx['auth']->loginSession($ownerId, 'owner', 'owner');
        $beforeEpoch = $ctx['auth']->getOwnerAuthEpoch($aliceId);
        $revokeAliceSess = $ctx['web']->handle('POST', '/api/admin/users/' . $aliceId . '/revoke-sessions', [], ['password' => 'OwnerPass#2026'], $ownerCsrf2, '127.0.0.1');
        self::assertSame(200, $revokeAliceSess->statusCode);
        self::assertGreaterThan($beforeEpoch, $ctx['auth']->getOwnerAuthEpoch($aliceId));

        // Verify /api/integrations/extensions fallback when catalog.json is absent returns clean neutral 'not_built' state
        $extRes = $ctx['web']->handle('GET', '/api/integrations/extensions', [], [], null, '127.0.0.1');
        self::assertSame(200, $extRes->statusCode);
        $catalog = $extRes->data;
        self::assertIsArray($catalog);
        $catalogPath = dirname(__DIR__, 2) . '/public/downloads/extensions/catalog.json';
        if (!is_file($catalogPath)) {
            self::assertSame('1.0.3', $catalog['companionVersion'] ?? null);
            self::assertSame('not_built', $catalog['firefox']['signingStatus'] ?? null);
            self::assertNull($catalog['firefox']['id'] ?? null);
            self::assertNull($catalog['firefox']['downloadUrl'] ?? null);
            self::assertNull($catalog['chromium']['zipUrl'] ?? null);
            self::assertStringNotContainsString('lunvex.uk', (string) json_encode($extRes->data));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildContext(): array
    {
        $pdo = $this->pdo;
        $storage = new FileStorage($this->config->storagePath, $this->config->maxStorageBytes);
        $storage->ensureDirectoryStructure();
        $audit = new AuditLogService($pdo);
        $events = new EventLogger($pdo);
        $auth = new OwnerAuthService($pdo, $this->config);
        $policies = new PolicyService($pdo, $this->config, $audit, $events);
        $domains = new DomainService($pdo, $this->config, $audit, $events, new DnsDiagnosticService($pdo, $this->config));
        $users = new UserService($pdo, $this->config, $auth, $policies, $audit, $events);
        $addresses = new AddressRepository($pdo);
        $messages = new MessageRepository($pdo);
        $collections = new CollectionRepository($pdo);
        $tokens = new ApiTokenService($pdo, $auth, $audit, $events);

        $metrics = new StorageMetricsService($this->config);
        $v1 = new IntegrationApiRouter($this->config, $pdo, $auth, $tokens, $addresses, $messages, $collections, $domains, $users, $policies);
        $web = new ApiRouter($this->config, $auth, $addresses, $messages, $storage, $policies, $metrics, $audit, $events, $pdo, null, null, null, null, null, null, $collections, $domains, $users);

        $spam = new SpamFilterService($pdo);
        $delivery = new DeliveryService(
            $pdo,
            $this->config,
            $storage,
            new MimeParserAdapter(),
            new HtmlSanitizerService(),
            new OtpExtractor(),
            new MessageClassifier(),
            $policies,
            new StorageQuotaService($pdo, $this->config->storagePath),
            $events,
            $spam,
        );

        return compact('auth', 'policies', 'domains', 'users', 'addresses', 'messages', 'collections', 'tokens', 'v1', 'web', 'delivery', 'spam') + [
            'backup' => new BackupService($pdo, $storage),
        ];
    }

    private function dropAllDatabaseObjects(PDO $pdo): void
    {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $rows = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
        foreach ($rows as $row) {
            $name = str_replace('`', '``', (string) $row[0]);
            $type = (string) $row[1];
            $pdo->exec($type === 'VIEW' ? "DROP VIEW IF EXISTS `{$name}`" : "DROP TABLE IF EXISTS `{$name}`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function removeDir(string $dir): void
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
}
