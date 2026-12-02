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
}