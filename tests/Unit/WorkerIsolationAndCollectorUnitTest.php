<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Admin\SystemCollectorService;
use LunvexMail\Backup\BackupCoordinator;
use LunvexMail\Backup\BackupService;
use LunvexMail\Backup\RcloneTransport;
use LunvexMail\Config\AppConfig;
use LunvexMail\Storage\FileStorage;
use PDO;
use PHPUnit\Framework\TestCase;

final class WorkerIsolationAndCollectorUnitTest extends TestCase
{
    public function testCollectorResolvesPhp83AndPhp85UnitsAndAllowlist(): void
    {
        $pdo = $this->createStub(PDO::class);

        $defaultCfg = AppConfig::fromArray([
            'APP_URL' => 'https://temp.example.test',
            'APP_SECRET' => str_repeat('a', 64),
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_NAME' => 'lunvex_mail',
            'DB_USER' => 'lunvex_app',
            'DB_PASSWORD' => 'secret-pass',
            'STORAGE_PATH' => '/var/lib/lunvex-mail/storage',
        ]);

        $collector85Runtime = new SystemCollectorService($pdo, $defaultCfg, dirname(__DIR__, 2), null, null, '8.5');
        self::assertSame('php8.5-fpm.service', $collector85Runtime->resolvePhpFpmUnit());
        self::assertSame('php8.5-fpm.service', $collector85Runtime->getAllowlistedUnits()['phpFpm']);

        $overrideCfg = AppConfig::fromArray([
            'APP_URL' => 'https://temp.example.test',
            'APP_SECRET' => str_repeat('b', 64),
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_NAME' => 'lunvex_mail',
            'DB_USER' => 'lunvex_app',
            'DB_PASSWORD' => 'secret-pass',
            'STORAGE_PATH' => '/var/lib/lunvex-mail/storage',
            'PHP_FPM_SERVICE' => 'php8.4-fpm.service',
        ]);
        $collectorOverride = new SystemCollectorService($pdo, $overrideCfg, dirname(__DIR__, 2), null, null, '8.3');
        self::assertSame('php8.4-fpm.service', $collectorOverride->resolvePhpFpmUnit());
    }

    public function testWorkerPreflightChecksRcloneConfigAndPermissions(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_worker_pf_' . bin2hex(random_bytes(4));
        $storageDir = $tmpDir . DIRECTORY_SEPARATOR . 'storage';
        $backupsDir = $tmpDir . DIRECTORY_SEPARATOR . 'backups';
        $logsDir = $tmpDir . DIRECTORY_SEPARATOR . 'logs';
        $rcloneDir = $tmpDir . DIRECTORY_SEPARATOR . 'rclone';
        mkdir($storageDir, 0750, true);
        mkdir($backupsDir, 0750, true);
        mkdir($logsDir, 0750, true);
        mkdir($rcloneDir, 0700, true);

        $rcloneConf = $rcloneDir . DIRECTORY_SEPARATOR . 'rclone.conf';
        file_put_contents($rcloneConf, "[gdrive-crypt]\ntype = crypt\n");
        chmod($rcloneConf, 0600);

        $envFile = $tmpDir . DIRECTORY_SEPARATOR . '.env';
        file_put_contents(
            $envFile,
            implode("\n", [
                'APP_ENV=testing',
                'APP_URL=https://temp.example.test',
                'APP_SECRET=' . str_repeat('c', 64),
                'MAIL_PRIMARY_DOMAIN=example.test',
                'MAIL_HOST=mail.example.test',
                'DB_NAME=lunvex_mail',
                'DB_USER=lunvex_app',
                'DB_PASSWORD=secret',
                'STORAGE_PATH=' . $storageDir,
                'BACKUPS_PATH=' . $backupsDir,
                'LOG_PATH=' . $logsDir,
                'RCLONE_CONFIG=' . $rcloneConf,
                'RCLONE_REMOTE=gdrive-crypt:Lunvex-Mail/backups',
            ]) . "\n"
        );

        $script = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'preflight.php';
        $cmd = sprintf(
            'LUNVEX_ENV_FILE=%s %s %s --verify-worker --json',
            escapeshellarg($envFile),
            escapeshellarg(PHP_BINARY),
            escapeshellarg($script)
        );
        if (DIRECTORY_SEPARATOR === '\\') {
            putenv('LUNVEX_ENV_FILE=' . $envFile);
            $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --verify-worker --json';
        }

        $out = [];
        $code = 1;
        exec($cmd, $out, $code);
        if (DIRECTORY_SEPARATOR === '\\') {
            putenv('LUNVEX_ENV_FILE');
        }

        $decoded = json_decode(implode("\n", $out), true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['checks']['rcloneWorker']['readable'] ?? false);
        self::assertTrue($decoded['checks']['rcloneWorker']['atomicRefreshWritable'] ?? false);

        if (DIRECTORY_SEPARATOR !== '\\') {
            self::assertTrue($decoded['checks']['rcloneWorker']['posixIsolated'] ?? false);
            $rcloneErrors = array_filter(
                (array) ($decoded['errors'] ?? []),
                static fn (string $err): bool => str_contains($err, 'RCLONE_CONFIG') || str_contains($err, 'Backups') || str_contains($err, 'Directory')
            );
            self::assertSame([], $rcloneErrors);
            if (($decoded['checks']['extensions']['ok'] ?? false) === true) {
                self::assertSame(0, $code);
                self::assertTrue($decoded['ok'] ?? false);
            }

            // Insecure 0640 rclone.conf must be flagged as non-isolated by --verify-worker
            chmod($rcloneConf, 0640);
            $outBad = [];
            $codeBad = 0;
            exec($cmd, $outBad, $codeBad);
            $decodedBad = json_decode(implode("\n", $outBad), true);
            self::assertSame(1, $codeBad);
            self::assertFalse($decodedBad['ok'] ?? true);
            self::assertFalse($decodedBad['checks']['rcloneWorker']['posixIsolated'] ?? true);
            self::assertTrue((bool) array_filter((array) ($decodedBad['errors'] ?? []), static fn (string $err): bool => str_contains($err, '0700 dir and 0600 file')));
        }

        @chmod($rcloneConf, 0600);
        @unlink($rcloneConf);
        @rmdir($rcloneDir);
        @unlink($envFile);
        @rmdir($logsDir);
        @rmdir($backupsDir);
        @rmdir($storageDir);
        @rmdir($tmpDir);
    }

    public function testBackupCoordinatorDetectsWritableVsReadOnlyStorageForRestore(): void
    {
        $pdo = $this->createStub(PDO::class);
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_ro_' . bin2hex(random_bytes(4));
        $storageDir = $tmpDir . DIRECTORY_SEPARATOR . 'storage';
        mkdir($storageDir, 0750, true);

        $cfg = AppConfig::fromArray([
            'APP_URL' => 'https://temp.example.test',
            'APP_SECRET' => str_repeat('d', 64),
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_NAME' => 'lunvex_mail',
            'DB_USER' => 'lunvex_app',
            'DB_PASSWORD' => 'secret',
            'STORAGE_PATH' => $storageDir,
        ]);
        $storage = new FileStorage($storageDir, 1024 * 1024);
        $coordinator = new BackupCoordinator(
            $pdo,
            $cfg,
            $storage,
            new \LunvexMail\Admin\PolicyService($pdo, $cfg),
            new BackupService($pdo, $storage),
            new RcloneTransport($cfg),
            new \LunvexMail\Admin\EventLogger($pdo),
            new \LunvexMail\Admin\AuditLogService($pdo),
        );

        self::assertTrue($coordinator->isStorageWritableForRestore());

        if (DIRECTORY_SEPARATOR !== '\\' && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            chmod($storageDir, 0550);
            self::assertFalse($coordinator->isStorageWritableForRestore());
            chmod($storageDir, 0750);
        }

        @rmdir($storageDir);
        @rmdir($tmpDir);
    }

    public function testNativeFilesystemProbeSafelyMeasuresAccessibleFiles(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_probe_ro_' . bin2hex(random_bytes(4));
        $readableSub = $tmpDir . DIRECTORY_SEPARATOR . 'local';
        $restrictedSub = $tmpDir . DIRECTORY_SEPARATOR . 'staging';
        mkdir($readableSub, 0750, true);
        mkdir($restrictedSub, 0700, true);
        file_put_contents($readableSub . DIRECTORY_SEPARATOR . 'sample.tar.gz', str_repeat('x', 256));
        file_put_contents($restrictedSub . DIRECTORY_SEPARATOR . 'secret.tmp', str_repeat('y', 512));

        $probe = new \LunvexMail\Storage\NativeFilesystemProbe();

        if (DIRECTORY_SEPARATOR !== '\\' && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            chmod($restrictedSub, 0000);
            self::assertSame(256, $probe->getDirectorySizeBytes($tmpDir));
            chmod($restrictedSub, 0700);
        } else {
            self::assertSame(768, $probe->getDirectorySizeBytes($tmpDir));
        }

        @unlink($readableSub . DIRECTORY_SEPARATOR . 'sample.tar.gz');
        @unlink($restrictedSub . DIRECTORY_SEPARATOR . 'secret.tmp');
        @rmdir($readableSub);
        @rmdir($restrictedSub);
        @rmdir($tmpDir);
    }

    public function testPostfixUnitFallbackQueueProbeStalenessAndUnifiedHealthAssessment(): void
    {
        $pdo = $this->createStub(PDO::class);
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_mon_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0750, true);
        $probeFile = $tmpDir . DIRECTORY_SEPARATOR . 'postfix-queue.json';

        $now = 1_760_000_000;
        $cfg = AppConfig::fromArray([
            'APP_URL' => 'https://temp.example.test',
            'APP_SECRET' => str_repeat('m', 64),
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_NAME' => 'lunvex_mail',
            'DB_USER' => 'lunvex_app',
            'DB_PASSWORD' => 'secret-pass',
            'STORAGE_PATH' => $tmpDir,
            'POSTFIX_QUEUE_PROBE_PATH' => $probeFile,
            'TELEMETRY_STALE_SECONDS' => '300',
        ]);

        // Case A: postfix@-.service not-found, postfix.service active/exited + :25 listening, fresh queued probe
        file_put_contents($probeFile, json_encode([
            'status' => 'queued',
            'count' => 3,
            'oldestAgeSeconds' => 42,
            'collectedAtUtc' => gmdate('Y-m-d\TH:i:s\Z', $now - 30),
            'error' => null,
        ], JSON_THROW_ON_ERROR));

        $runnerSingleUnit = static function (array $cmd): array {
            if (($cmd[0] ?? '') === 'systemctl' && ($cmd[1] ?? '') === '--version') {
                return ['exitCode' => 0, 'stdout' => "systemd 255\n", 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'systemctl' && ($cmd[1] ?? '') === 'show') {
                $unit = $cmd[2] ?? '';
                if ($unit === 'postfix@-.service') {
                    return ['exitCode' => 0, 'stdout' => "LoadState=not-found\nActiveState=inactive\nSubState=dead\n", 'stderr' => ''];
                }
                if ($unit === 'postfix.service') {
                    return ['exitCode' => 0, 'stdout' => "LoadState=loaded\nActiveState=active\nSubState=exited\n", 'stderr' => ''];
                }
                return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'unsupported'];
            }
            if (($cmd[0] ?? '') === 'systemctl' && ($cmd[1] ?? '') === 'is-active') {
                $unit = $cmd[2] ?? '';
                if ($unit === 'postfix@-.service') {
                    return ['exitCode' => 3, 'stdout' => "inactive\n", 'stderr' => ''];
                }
                if ($unit === 'rspamd.service') {
                    return ['exitCode' => 3, 'stdout' => "inactive\n", 'stderr' => ''];
                }
                return ['exitCode' => 0, 'stdout' => "active\n", 'stderr' => ''];
            }
            return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'unsupported'];
        };

        $stmtMock = $this->createStub(\PDOStatement::class);
        $stmtMock->method('fetchColumn')->willReturn('10.11.6-MariaDB');
        $stmtMock->method('execute')->willReturn(true);
        $pdo->method('query')->willReturn($stmtMock);
        $pdo->method('prepare')->willReturn($stmtMock);

        $collectorOk = new SystemCollectorService(
            $pdo,
            $cfg,
            dirname(__DIR__, 2),
            null,
            $runnerSingleUnit,
            '8.3',
            static fn (): bool => true,
            static fn (): int => $now,
        );
        $collected = $collectorOk->collectAndSave();
        self::assertSame('postfix.service', $collected['postfixUnit']);
        self::assertSame('active', $collected['services']['postfix']);
        self::assertSame('queued', $collected['postfixQueue']['status']);
        self::assertSame(3, $collected['postfixQueue']['count']);

        $fakeSummaryHealthy = [
            'collectorAvailable' => true,
            'collectorStale' => false,
            'services' => [
                'mariadb' => 'active',
                'nginx' => 'active',
                'phpFpm' => 'active',
                'postfix' => 'active',
                'cleanupTimer' => 'active',
                'backupWorkerTimer' => 'active',
                'queueProbeTimer' => 'active',
                'rspamd' => 'not_configured',
            ],
            'postfixQueue' => ['status' => 'empty', 'count' => 0, 'oldestAgeSeconds' => null],
            'paths' => ['rspamdConfigured' => false, 'rcloneConfigured' => false],
        ];
        $healthy = $collectorOk->buildHealthAssessment($fakeSummaryHealthy, ['spam' => ['rspamdEnabled' => false]], ['quotaStatus' => 'healthy']);
        self::assertSame('healthy', $healthy['healthStatus']);
        self::assertSame([], $healthy['warnings']);

        // Case B: postfix.service exited WITHOUT :25 listening + queue error -> MUST NOT look healthy
        $collectorDegraded = new SystemCollectorService(
            $pdo,
            $cfg,
            dirname(__DIR__, 2),
            null,
            $runnerSingleUnit,
            '8.3',
            static fn (): bool => false,
            static fn (): int => $now,
        );
        file_put_contents($probeFile, json_encode([
            'status' => 'error',
            'count' => null,
            'oldestAgeSeconds' => null,
            'collectedAtUtc' => gmdate('Y-m-d\TH:i:s\Z', $now - 5),
            'error' => 'showq unreachable',
        ], JSON_THROW_ON_ERROR));
        $badCollected = $collectorDegraded->collectAndSave();
        self::assertSame('degraded', $badCollected['services']['postfix']);
        self::assertSame('error', $badCollected['postfixQueue']['status']);
        self::assertNull($badCollected['postfixQueue']['count']);

        // Case C: stale queue probe must never report Healthy
        file_put_contents($probeFile, json_encode([
            'status' => 'empty',
            'count' => 0,
            'oldestAgeSeconds' => null,
            'collectedAtUtc' => gmdate('Y-m-d\TH:i:s\Z', $now - 900),
            'error' => null,
        ], JSON_THROW_ON_ERROR));
        $staleSummary = $fakeSummaryHealthy;
        $staleSummary['postfixQueue'] = $collectorOk->collectAndSave()['postfixQueue'];
        self::assertSame('stale', $staleSummary['postfixQueue']['status']);
        $staleAssess = $collectorOk->buildHealthAssessment($staleSummary, ['spam' => ['rspamdEnabled' => false]]);
        self::assertSame('warning', $staleAssess['healthStatus']);
        self::assertNotSame([], $staleAssess['warnings']);

        // Case D: non-systemd container telemetry gap vs actual stopped core service
        $containerSummary = [
            'collectorAvailable' => true,
            'collectorStale' => false,
            'systemdAvailable' => false,
            'smtpPort25Listening' => true,
            'services' => [
                'mariadb' => 'active',
                'nginx' => 'unknown',
                'phpFpm' => 'unknown',
                'postfix' => 'unknown',
                'cleanupTimer' => 'unknown',
                'backupWorkerTimer' => 'unknown',
                'queueProbeTimer' => 'unknown',
                'rspamd' => 'not_configured',
            ],
            'postfixQueue' => ['status' => 'empty', 'count' => 0, 'oldestAgeSeconds' => null],
            'paths' => ['rspamdConfigured' => false, 'rcloneConfigured' => false],
        ];
        $containerAssess = $collectorOk->buildHealthAssessment($containerSummary, ['spam' => ['rspamdEnabled' => false]], ['quotaStatus' => 'healthy']);
        self::assertSame('warning', $containerAssess['healthStatus']);
        self::assertSame('partial_telemetry', $containerAssess['healthDetail']);
        self::assertCount(1, $containerAssess['warnings']);
        self::assertSame('SYSTEMD_UNAVAILABLE', $containerAssess['warningItems'][0]['code']);

        // Stopped mandatory service still escalates cleanly to critical
        $stoppedSummary = $fakeSummaryHealthy;
        $stoppedSummary['systemdAvailable'] = true;
        $stoppedSummary['services']['postfix'] = 'inactive';
        $stoppedAssess = $collectorOk->buildHealthAssessment($stoppedSummary, ['spam' => ['rspamdEnabled' => false]], ['quotaStatus' => 'healthy']);
        self::assertSame('critical', $stoppedAssess['healthStatus']);
        self::assertSame('critical', $stoppedAssess['healthDetail']);

        // Case E (P2): cold boot / missing probe snapshot -> NEVER executes postqueue directly, returns pending & recovers
        @unlink($probeFile);
        $postqueueCalled = false;
        $strictNoPostqueueRunner = static function (array $cmd) use (&$postqueueCalled, $runnerSingleUnit): array {
            if (($cmd[0] ?? '') === 'postqueue') {
                $postqueueCalled = true;
                throw new \RuntimeException('Direct postqueue invocation from unprivileged collector is forbidden.');
            }
            return $runnerSingleUnit($cmd);
        };
        $coldCollector = new SystemCollectorService(
            $pdo,
            $cfg,
            dirname(__DIR__, 2),
            null,
            $strictNoPostqueueRunner,
            '8.3',
            static fn (): bool => true,
            static fn (): int => $now,
        );
        $coldCollected = $coldCollector->collectAndSave();
        self::assertFalse($postqueueCalled);
        self::assertSame('pending', $coldCollected['postfixQueue']['status']);
        self::assertSame('queue_probe_pending', $coldCollected['postfixQueue']['source']);
        self::assertNull($coldCollected['postfixQueue']['count']);
        self::assertNull($coldCollected['postfixQueue']['error']);

        $pendingSummary = $fakeSummaryHealthy;
        $pendingSummary['systemdAvailable'] = true;
        $pendingSummary['postfixQueue'] = $coldCollected['postfixQueue'];
        $pendingAssess = $coldCollector->buildHealthAssessment($pendingSummary, ['spam' => ['rspamdEnabled' => false]], ['quotaStatus' => 'healthy']);
        self::assertSame('warning', $pendingAssess['healthStatus']);
        self::assertSame('partial_telemetry', $pendingAssess['healthDetail']);
        self::assertSame('QUEUE_TELEMETRY_PENDING', $pendingAssess['warningItems'][0]['code']);

        // Recovery once queue-probe populates valid JSON
        file_put_contents($probeFile, json_encode([
            'status' => 'empty',
            'count' => 0,
            'oldestAgeSeconds' => null,
            'collectedAtUtc' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'error' => null,
        ], JSON_THROW_ON_ERROR));
        $recoveredCollected = $coldCollector->collectAndSave();
        self::assertSame('empty', $recoveredCollected['postfixQueue']['status']);
        $recoveredSummary = $fakeSummaryHealthy;
        $recoveredSummary['postfixQueue'] = $recoveredCollected['postfixQueue'];
        $recoveredAssess = $coldCollector->buildHealthAssessment($recoveredSummary, ['spam' => ['rspamdEnabled' => false]], ['quotaStatus' => 'healthy']);
        self::assertSame('healthy', $recoveredAssess['healthStatus']);
        self::assertSame([], $recoveredAssess['warnings']);

        @unlink($probeFile);
        @rmdir($tmpDir);
    }
}