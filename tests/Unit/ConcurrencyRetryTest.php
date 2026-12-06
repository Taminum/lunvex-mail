<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Config\AppConfig;
use LunvexMail\Mail\DeliveryService;
use LunvexMail\Mail\HtmlSanitizerService;
use LunvexMail\Mail\MessageClassifier;
use LunvexMail\Mail\MimeParserAdapter;
use LunvexMail\Mail\OtpExtractor;
use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\FilesystemProbeInterface;
use LunvexMail\Storage\StorageQuotaService;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConcurrencyRetryTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_retry_unit_' . bin2hex(random_bytes(5));
        mkdir($this->tmpDir . DIRECTORY_SEPARATOR . 'storage', 0750, true);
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

    public function testDetectsMariaDbCheckread1020AndOtherTransientConflicts(): void
    {
        $erCheckread = $this->makePdoConflictException(
            'HY000',
            1020,
            "SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'storage_usage_counters'"
        );
        self::assertTrue(StorageQuotaService::isRetryableDatabaseConflict($erCheckread));

        $deadlock = $this->makePdoConflictException('40001', 1213, 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
        self::assertTrue(StorageQuotaService::isRetryableDatabaseConflict($deadlock));

        $lockTimeout = $this->makePdoConflictException('HY000', 1205, 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
        self::assertTrue(StorageQuotaService::isRetryableDatabaseConflict($lockTimeout));

        $wrapped = new RuntimeException('Outer failure', 0, $erCheckread);
        self::assertTrue(StorageQuotaService::isRetryableDatabaseConflict($wrapped));

        $dupKey = $this->makePdoConflictException('23000', 1062, "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'x' for key 'PRIMARY'");
        self::assertFalse(StorageQuotaService::isRetryableDatabaseConflict($dupKey));
    }

    public function testReserveForIngestRetriesMariaDb1020WithFullRollbackAndSucceeds(): void
    {
        $pdo = new ScriptedQuotaPdo();
        // Trigger 1020 on attempts 1 and 2 when inserting reservation; succeed on attempt 3
        $pdo->failuresOnPattern['INSERT INTO storage_reservations'] = [
            $this->makePdoConflictException('HY000', 1020, "SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'storage_usage_counters'"),
            $this->makePdoConflictException('HY000', 1020, "SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'storage_usage_counters'"),
        ];

        $quota = new StorageQuotaService($pdo, $this->tmpDir . '/storage', $this->zeroFreeProbe(10_000_000), 4);
        $res = $quota->reserveForIngest(1024, 1_000_000, 0);

        self::assertTrue($res['ok']);
        self::assertNotNull($res['token']);
        self::assertSame(3, $pdo->beginCount);
        self::assertSame(2, $pdo->rollbackCount);
        self::assertSame(1, $pdo->commitCount);
        self::assertCount(1, $pdo->reservations);
        self::assertArrayHasKey($res['token'], $pdo->reservations);
    }

    public function testReserveForIngestThrowsAfterExhaustingRetriesWithCleanRollback(): void
    {
        $pdo = new ScriptedQuotaPdo();
        $err = $this->makePdoConflictException('HY000', 1020, "SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'storage_usage_counters'");
        $pdo->failuresOnPattern['storage_usage_counters WHERE id = 1 FOR UPDATE'] = [$err, $err, $err];

        $quota = new StorageQuotaService($pdo, $this->tmpDir . '/storage', $this->zeroFreeProbe(10_000_000), 3);

        try {
            $quota->reserveForIngest(1024, 1_000_000, 0);
            self::fail('Expected PDOException after exhausting lock retries.');
        } catch (PDOException $e) {
            self::assertStringContainsString('1020', $e->getMessage());
        }

        self::assertSame(3, $pdo->beginCount);
        self::assertSame(3, $pdo->rollbackCount);
        self::assertSame(0, $pdo->commitCount);
        self::assertFalse($pdo->inTransaction());
        self::assertCount(0, $pdo->reservations);
    }

    public function testReserveForIngestDoesNotSwallowOrRollbackOuterTransaction(): void
    {
        $pdo = new ScriptedQuotaPdo();
        $err = $this->makePdoConflictException('HY000', 1020, "SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'storage_usage_counters'");
        $pdo->failuresOnPattern['storage_usage_counters WHERE id = 1 FOR UPDATE'] = [$err];

        $pdo->beginTransaction();
        $quota = new StorageQuotaService($pdo, $this->tmpDir . '/storage', $this->zeroFreeProbe(10_000_000), 5);

        try {
            $quota->reserveForIngest(512, 1_000_000, 0);
            self::fail('Expected exception to bubble to outer transaction.');
        } catch (PDOException) {
            self::assertTrue($pdo->inTransaction(), 'Nested call must leave rollback control to outer transaction.');
            self::assertSame(0, $pdo->rollbackCount);
            self::assertSame(1, $pdo->beginCount);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public function testReconcileQuotaStateRetriesMariaDb1020Safely(): void
    {
        $pdo = new ScriptedQuotaPdo();
        $pdo->committedBytes = 500;
        $pdo->failuresOnPattern['ON DUPLICATE KEY UPDATE committed_bytes'] = [
            $this->makePdoConflictException('HY000', 1020, "SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'storage_usage_counters'"),
        ];

        $quota = new StorageQuotaService($pdo, $this->tmpDir . '/storage', $this->zeroFreeProbe(10_000_000), 4);
        $report = $quota->reconcileQuotaState(1234, false);

        self::assertSame(1234, $report['reconciledCommittedBytes']);
        self::assertSame(1234, $pdo->committedBytes);
        self::assertSame(2, $pdo->beginCount);
        self::assertSame(1, $pdo->rollbackCount);
        self::assertSame(1, $pdo->commitCount);
    }

    public function testDeliveryServiceRetriesOn1020WithoutDuplicateMessagesOrOrphanFiles(): void
    {
        $pdo = new ScriptedQuotaPdo();
        $err = $this->makePdoConflictException('HY000', 1020, "SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'storage_usage_counters'");
        // Fail on the counter update at end of transaction twice, then succeed on 3rd attempt
        $pdo->failuresOnPattern['UPDATE storage_usage_counters SET committed_bytes = committed_bytes +'] = [$err, $err];

        $delivery = $this->makeDeliveryService($pdo, 4);
        $rawEml = $this->sampleEmlWithAttachment();

        $res = $delivery->deliver('user@example.test', 'sender@example.org', $rawEml);

        self::assertSame(DeliveryService::STATUS_DELIVERED, $res['status']);
        self::assertGreaterThan(0, $res['messageId']);
        self::assertCount(1, $pdo->messages);
        self::assertCount(1, $pdo->attachments);
        self::assertCount(0, $pdo->reservations);
        // 1 transaction for reserveForIngest + 3 attempts inside deliver()
        self::assertSame(4, $pdo->beginCount);
        self::assertSame(2, $pdo->rollbackCount);
        self::assertSame(2, $pdo->commitCount);
        // Only 2 files exist on disk (1 EML + 1 attachment), no duplicates or leftovers
        self::assertSame(2, $this->countStoredMailFiles());
        self::assertSame([], glob($this->tmpDir . '/storage/staging/*.tmp') ?: []);
        self::assertSame(strlen($rawEml) + 12, $pdo->committedBytes);
    }

    public function testDeliveryServiceExhausting1020RetriesCleansFilesAndReservationsAndThrows(): void
    {
        $pdo = new ScriptedQuotaPdo();
        $err = $this->makePdoConflictException('HY000', 1020, "SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'storage_usage_counters'");
        $pdo->failuresOnPattern['UPDATE storage_usage_counters SET committed_bytes = committed_bytes +'] = [$err, $err, $err];

        $delivery = $this->makeDeliveryService($pdo, 3);
        $rawEml = $this->sampleEmlWithAttachment();

        try {
            $delivery->deliver('user@example.test', 'sender@example.org', $rawEml);
            self::fail('Expected PDOException on retry exhaustion (triggers EX_TEMPFAIL in bin/ingest.php).');
        } catch (PDOException $e) {
            self::assertStringContainsString('1020', $e->getMessage());
        }

        self::assertFalse($pdo->inTransaction());
        self::assertCount(0, $pdo->messages);
        self::assertCount(0, $pdo->attachments);
        self::assertCount(0, $pdo->reservations);
        self::assertSame(0, $pdo->committedBytes);
        self::assertSame(0, $this->countStoredMailFiles(), 'Promoted files must be deleted when all retry attempts fail.');
        self::assertSame([], glob($this->tmpDir . '/storage/staging/*.tmp') ?: []);
        self::assertSame(3, $pdo->rollbackCount);
    }

    public function testDeliveryServiceDoesNotRetryNonTransientErrors(): void
    {
        $pdo = new ScriptedQuotaPdo();
        $nonTransient = $this->makePdoConflictException('23000', 1062, 'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry');
        $pdo->failuresOnPattern['INSERT INTO messages'] = [$nonTransient];

        $delivery = $this->makeDeliveryService($pdo, 5);
        $rawEml = $this->sampleEmlWithAttachment();

        try {
            $delivery->deliver('user@example.test', 'sender@example.org', $rawEml);
            self::fail('Expected non-transient exception immediately.');
        } catch (PDOException $e) {
            self::assertSame('23000', (string) $e->getCode());
        }

        // 1 reserve tx + 1 single deliver tx attempt (zero retries!)
        self::assertSame(2, $pdo->beginCount);
        self::assertSame(1, $pdo->rollbackCount);
        self::assertSame(0, $this->countStoredMailFiles());
        self::assertCount(0, $pdo->reservations);
    }

    private function makeDeliveryService(ScriptedQuotaPdo $pdo, int $maxAttempts): DeliveryService
    {
        $storagePath = $this->tmpDir . '/storage';
        $config = AppConfig::fromArray([
            'APP_ENV' => 'testing',
            'APP_SECRET' => str_repeat('a', 64),
            'APP_URL' => 'https://temp.example.test',
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_NAME' => 'lunvex_test',
            'DB_USER' => 'lunvex_app',
            'DB_PASSWORD' => 'pw',
            'STORAGE_PATH' => $storagePath,
            'BACKUPS_PATH' => $this->tmpDir . '/backups',
            'MAX_STORAGE_BYTES' => '10485760',
            'DISK_RESERVE_BYTES' => '0',
        ]);
        $storage = new FileStorage($storagePath, 10_485_760);
        $quota = new StorageQuotaService($pdo, $storagePath, $this->zeroFreeProbe(10_000_000), $maxAttempts);

        return new DeliveryService(
            $pdo,
            $config,
            $storage,
            new MimeParserAdapter(10_485_760, 2_097_152, 20, 100, 12),
            new HtmlSanitizerService(),
            new OtpExtractor(),
            new MessageClassifier(),
            null,
            $quota,
            null,
            null,
            null,
            $maxAttempts
        );
    }

    private function sampleEmlWithAttachment(): string
    {
        return "From: Sender <sender@example.org>\r\n"
            . "To: user@example.test\r\n"
            . "Subject: Concurrent Test 918273\r\n"
            . "Message-ID: <msg-test@example.org>\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n"
            . "--b1\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nCode 918273\r\n"
            . "--b1\r\nContent-Type: text/plain; name=\"a.txt\"\r\nContent-Disposition: attachment; filename=\"a.txt\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . base64_encode('hello world!') . "\r\n--b1--\r\n";
    }

    private function countStoredMailFiles(): int
    {
        $count = 0;
        $storagePath = $this->tmpDir . '/storage';
        foreach (['eml', 'attachments'] as $sub) {
            $dir = $storagePath . '/' . $sub;
            if (!is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $count++;
                }
            }
        }
        return $count;
    }

    private function makePdoConflictException(string $sqlState, int $driverCode, string $message): PDOException
    {
        $ex = new PDOException($message, 0);
        $ex->errorInfo = [$sqlState, $driverCode, $message];
        // Emulate PDO::ATTR_ERRMODE => EXCEPTION where getCode() exposes SQLSTATE string
        $prop = new \ReflectionProperty(\Exception::class, 'code');
        $prop->setValue($ex, $sqlState);
        return $ex;
    }

    private function zeroFreeProbe(int $freeBytes): FilesystemProbeInterface
    {
        return new class ($freeBytes) implements FilesystemProbeInterface {
            public function __construct(private readonly int $freeBytes)
            {
            }

            public function getTotalSpace(string $path): ?int
            {
                return $this->freeBytes * 2;
            }

            public function getFreeSpace(string $path): ?int
            {
                return $this->freeBytes;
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
    }
}

/**
 * Minimal deterministic transactional PDO test double simulating MariaDB row locks & rollbacks
 * without depending on external DB drivers in pure Unit test runs.
 */
final class ScriptedQuotaPdo extends PDO
{
    public int $beginCount = 0;
    public int $commitCount = 0;
    public int $rollbackCount = 0;

    public int $committedBytes = 0;
    /** @var array<string, int> */
    public array $reservations = [];
    /** @var array<int, array<string, mixed>> */
    public array $messages = [];
    /** @var array<int, array<string, mixed>> */
    public array $attachments = [];
    /** @var array<string, list<PDOException>> */
    public array $failuresOnPattern = [];

    private bool $txActive = false;
    private int $nextMsgId = 1;
    private int $nextAttId = 1;
    private string $lastInsertTable = '';

    private int $txCommittedBytesSnapshot = 0;
    /** @var array<string, int> */
    private array $txReservationsSnapshot = [];
    /** @var array<int, array<string, mixed>> */
    private array $txMessagesSnapshot = [];
    /** @var array<int, array<string, mixed>> */
    private array $txAttachmentsSnapshot = [];

    public function __construct()
    {
    }

    public function beginTransaction(): bool
    {
        $this->beginCount++;
        $this->txActive = true;
        $this->txCommittedBytesSnapshot = $this->committedBytes;
        $this->txReservationsSnapshot = $this->reservations;
        $this->txMessagesSnapshot = $this->messages;
        $this->txAttachmentsSnapshot = $this->attachments;
        return true;
    }

    public function commit(): bool
    {
        $this->commitCount++;
        $this->txActive = false;
        return true;
    }

    public function rollBack(): bool
    {
        $this->rollbackCount++;
        $this->txActive = false;
        $this->committedBytes = $this->txCommittedBytesSnapshot;
        $this->reservations = $this->txReservationsSnapshot;
        $this->messages = $this->txMessagesSnapshot;
        $this->attachments = $this->txAttachmentsSnapshot;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->txActive;
    }

    public function exec(string $statement): int|false
    {
        $this->maybeThrow($statement);
        if (str_contains($statement, 'DELETE FROM storage_reservations')) {
            return 0;
        }
        return 0;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->maybeThrow($query);
        if (str_contains($query, 'FROM storage_usage_counters')) {
            return new ScriptedStatement($this, $query, $this->committedBytes);
        }
        if (str_contains($query, 'SUM(reserved_bytes)')) {
            return new ScriptedStatement($this, $query, array_sum($this->reservations));
        }
        if (str_contains($query, 'COUNT(*) FROM storage_reservations')) {
            return new ScriptedStatement($this, $query, count($this->reservations));
        }
        return new ScriptedStatement($this, $query, null);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new ScriptedStatement($this, $query, null);
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return (string) ($this->lastInsertTable === 'messages' ? ($this->nextMsgId - 1) : ($this->nextAttId - 1));
    }

    public function executePrepared(string $sql, array $params): mixed
    {
        $this->maybeThrow($sql);

        if (str_contains($sql, 'INSERT INTO storage_reservations')) {
            $this->reservations[(string) $params['token']] = (int) $params['bytes'];
            return true;
        }
        if (str_contains($sql, 'DELETE FROM storage_reservations WHERE reservation_token')) {
            unset($this->reservations[(string) $params['token']]);
            return true;
        }
        if (str_contains($sql, 'UPDATE storage_usage_counters SET committed_bytes = committed_bytes +')) {
            $this->committedBytes += (int) $params['delta'];
            return true;
        }
        if (str_contains($sql, 'ON DUPLICATE KEY UPDATE committed_bytes')) {
            $this->committedBytes = (int) $params['bytes'];
            return true;
        }
        if (str_contains($sql, 'FROM mail_addresses a')) {
            return ['address_id' => 1, 'owner_id' => 1];
        }
        if (str_contains($sql, 'SELECT id FROM messages WHERE address_id')) {
            foreach ($this->messages as $msg) {
                if ($msg['address_id'] === $params['address_id'] && $msg['fp'] === $params['fp']) {
                    return $msg['id'];
                }
            }
            return false;
        }
        if (str_contains($sql, 'INSERT INTO messages')) {
            $id = $this->nextMsgId++;
            $this->lastInsertTable = 'messages';
            $this->messages[$id] = ['id' => $id, 'address_id' => $params['address_id'], 'fp' => $params['fp']];
            return true;
        }
        if (str_contains($sql, 'INSERT INTO message_attachments')) {
            $id = $this->nextAttId++;
            $this->lastInsertTable = 'message_attachments';
            $this->attachments[$id] = $params;
            return true;
        }
        if (str_contains($sql, 'FROM spam_rules') || str_contains($sql, 'FROM spam_list_entries')) {
            return [];
        }

        return false;
    }

    private function maybeThrow(string $sql): void
    {
        foreach ($this->failuresOnPattern as $pattern => &$queue) {
            if (str_contains($sql, $pattern) && $queue !== []) {
                $ex = array_shift($queue);
                throw $ex;
            }
        }
    }
}

final class ScriptedStatement extends PDOStatement
{
    private mixed $result;

    public function __construct(
        private readonly ScriptedQuotaPdo $owner,
        private readonly string $sql,
        mixed $initialResult,
    ) {
        $this->result = $initialResult;
    }

    public function execute(?array $params = null): bool
    {
        $this->result = $this->owner->executePrepared($this->sql, $params ?? []);
        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->result;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->result;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return is_array($this->result) ? $this->result : [];
    }
}
