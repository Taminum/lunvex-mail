<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Admin\HeartbeatWriter;
use LunvexMail\Admin\SystemCollectorService;
use LunvexMail\Config\AppConfig;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ContainerConfigAndTelemetryUnitTest extends TestCase
{
    public function testSecretFilesResolveAndRejectConflictsOrMissingFiles(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_sec_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0700, true);
        $secretFile = $tmpDir . DIRECTORY_SEPARATOR . 'app_secret';
        $dbPassFile = $tmpDir . DIRECTORY_SEPARATOR . 'db_pass';
        $ingPassFile = $tmpDir . DIRECTORY_SEPARATOR . 'ing_pass';
        file_put_contents($secretFile, str_repeat('s', 64) . "\n");
        file_put_contents($dbPassFile, "db-secret-pass\r\n");
        file_put_contents($ingPassFile, "ingest-secret-pass\n");

        try {
            $cfg = AppConfig::fromArray([
                'APP_URL' => 'https://mail.example.test',
                'APP_SECRET_FILE' => $secretFile,
                'MAIL_PRIMARY_DOMAIN' => 'example.test',
                'MAIL_HOST' => 'mail.example.test',
                'DB_NAME' => 'lunvex_mail',
                'DB_USER' => 'lunvex_app',
                'DB_PASSWORD_FILE' => $dbPassFile,
                'INGEST_DB_USER' => 'lunvex_ingest',
                'INGEST_DB_PASSWORD_FILE' => $ingPassFile,
                'STORAGE_PATH' => $tmpDir,
                'RUNTIME_MODE' => 'docker',
                'SMTP_PROBE_HOST' => 'postfix',
                'SMTP_PROBE_PORT' => '25',
                'WEB_PROBE_URL' => 'http://web:80/healthz',
                'FPM_PROBE_URL' => 'http://web:80/_internal/fpm-ping',
                'TLS_MODE' => 'certbot',
            ]);

            self::assertSame(str_repeat('s', 64), $cfg->appSecret);
            self::assertSame('db-secret-pass', $cfg->dbPassword);
            self::assertSame('ingest-secret-pass', $cfg->ingestDbPassword);
            self::assertSame('docker', $cfg->runtimeMode);
            self::assertSame('postfix', $cfg->smtpProbeHost);
            self::assertSame(25, $cfg->smtpProbePort);
            self::assertSame('certbot', $cfg->tlsMode);

            try {
                AppConfig::fromArray([
                    'APP_URL' => 'https://mail.example.test',
                    'APP_SECRET' => str_repeat('a', 64),
                    'APP_SECRET_FILE' => $secretFile,
                    'MAIL_PRIMARY_DOMAIN' => 'example.test',
                    'MAIL_HOST' => 'mail.example.test',
                    'DB_NAME' => 'lunvex_mail',
                    'DB_USER' => 'lunvex_app',
                    'DB_PASSWORD_FILE' => $dbPassFile,
                    'STORAGE_PATH' => $tmpDir,
                ]);
                self::fail('Expected conflict between APP_SECRET and APP_SECRET_FILE.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Configuration conflict', $e->getMessage());
            }

            try {
                AppConfig::fromArray([
                    'APP_URL' => 'https://mail.example.test',
                    'APP_SECRET_FILE' => $tmpDir . DIRECTORY_SEPARATOR . 'missing_secret',
                    'MAIL_PRIMARY_DOMAIN' => 'example.test',
                    'MAIL_HOST' => 'mail.example.test',
                    'DB_NAME' => 'lunvex_mail',
                    'DB_USER' => 'lunvex_app',
                    'DB_PASSWORD_FILE' => $dbPassFile,
                    'STORAGE_PATH' => $tmpDir,
                ]);
                self::fail('Expected exception for missing secret file.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('does not exist', $e->getMessage());
            }
        } finally {
            @unlink($secretFile);
            @unlink($dbPassFile);
            @unlink($ingPassFile);
            @rmdir($tmpDir);
        }
    }

    public function testDockerTelemetryReportsHealthyOnlyWhenProbesAndCertAreValid(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_dtel_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0700, true);
        $queuePath = $tmpDir . DIRECTORY_SEPARATOR . 'postfix-queue.json';
        $schedPath = $tmpDir . DIRECTORY_SEPARATOR . 'scheduler-heartbeat.json';
        $workPath = $tmpDir . DIRECTORY_SEPARATOR . 'worker-heartbeat.json';
        $certPath = $tmpDir . DIRECTORY_SEPARATOR . 'fullchain.pem';

        $fixedNow = 1_797_000_000;
        $nowUtc = gmdate('Y-m-d\TH:i:s\Z', $fixedNow);

        file_put_contents($queuePath, json_encode([
            'status' => 'empty',
            'count' => 0,
            'oldestAgeSeconds' => null,
            'collectedAtUtc' => $nowUtc,
            'error' => null,
        ]));
        file_put_contents($schedPath, json_encode(['status' => 'ok', 'collectedAtUtc' => $nowUtc]));
        file_put_contents($workPath, json_encode(['status' => 'ok', 'collectedAtUtc' => $nowUtc]));

        // Generate real temporary X.509 certificate valid in the future if openssl extension permits
        $priv = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($priv);
        $csr = openssl_csr_new(['commonName' => 'inbox.example.test'], $priv);
        self::assertNotFalse($csr);
        $validDays = max(30, (int) ceil(($fixedNow - time()) / 86400) + 60);
        $x509 = openssl_csr_sign($csr, null, $priv, $validDays);
        self::assertNotFalse($x509);
        openssl_x509_export($x509, $pemOut);
        file_put_contents($certPath, $pemOut);

        $verStmt = $this->createStub(PDOStatement::class);
        $verStmt->method('fetchColumn')->willReturn('11.8.6-MariaDB');
        $insStmt = $this->createStub(PDOStatement::class);
        $insStmt->method('execute')->willReturn(true);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($verStmt);
        $pdo->method('prepare')->willReturn($insStmt);

        try {
            $cfg = AppConfig::fromArray([
                'APP_URL' => 'https://inbox.example.test',
                'APP_SECRET' => str_repeat('k', 64),
                'MAIL_PRIMARY_DOMAIN' => 'example.test',
                'MAIL_HOST' => 'mail.example.test',
                'DB_NAME' => 'lunvex_mail',
                'DB_USER' => 'lunvex_app',
                'DB_PASSWORD' => 'app-pass',
                'STORAGE_PATH' => $tmpDir,
                'RUNTIME_MODE' => 'docker',
                'SMTP_PROBE_HOST' => 'postfix',
                'SMTP_PROBE_PORT' => '25',
                'WEB_PROBE_URL' => 'http://web:80/healthz',
                'FPM_PROBE_URL' => 'http://web:80/_internal/fpm-ping',
                'POSTFIX_QUEUE_PROBE_PATH' => $queuePath,
                'SCHEDULER_HEARTBEAT_PATH' => $schedPath,
                'WORKER_HEARTBEAT_PATH' => $workPath,
                'TLS_MODE' => 'certbot',
                'TLS_CERT_PATH' => $certPath,
                'TELEMETRY_STALE_SECONDS' => '300',
            ]);

            $collector = new SystemCollectorService(
                $pdo,
                $cfg,
                dirname(__DIR__, 2),
                null,
                null,
                null,
                static fn (): ?bool => true,
                static fn (): int => $fixedNow,
                static fn (string $url): ?bool => true,
            );
            $payload = $collector->collectAndSave();
            self::assertSame('docker', $payload['runtimeMode']);
            self::assertFalse($payload['systemdAvailable']);
            self::assertSame('active', $payload['services']['nginx']);
            self::assertSame('active', $payload['services']['phpFpm']);
            self::assertSame('active', $payload['services']['postfix']);
            self::assertSame('active', $payload['services']['cleanupTimer']);
            self::assertSame('active', $payload['services']['backupWorkerTimer']);
            self::assertSame('active', $payload['services']['queueProbeTimer']);
            self::assertSame('valid', $payload['tls']['status']);

            $summary = $payload + ['collectorAvailable' => true, 'collectorStale' => false];
            $health = $collector->buildHealthAssessment($summary, ['constraints' => ['requiresServerConfiguration' => false]]);
            self::assertSame('healthy', $health['healthStatus']);
            self::assertSame([], $health['warnings']);

            // Stale worker heartbeat must NOT report Healthy
            file_put_contents($workPath, json_encode(['status' => 'ok', 'collectedAtUtc' => gmdate('Y-m-d\TH:i:s\Z', $fixedNow - 900)]));
            $stalePayload = $collector->collectAndSave();
            self::assertSame('stale', $stalePayload['services']['backupWorkerTimer']);
            $staleHealth = $collector->buildHealthAssessment($stalePayload + ['collectorAvailable' => true, 'collectorStale' => false], ['constraints' => ['requiresServerConfiguration' => false]]);
            self::assertSame('warning', $staleHealth['healthStatus']);

            // Unreachable nginx/postfix must report critical
            $downCollector = new SystemCollectorService(
                $pdo,
                $cfg,
                dirname(__DIR__, 2),
                null,
                null,
                null,
                static fn (): ?bool => false,
                static fn (): int => $fixedNow,
                static fn (string $url): ?bool => str_contains($url, 'healthz') ? false : true,
            );
            $downPayload = $downCollector->collectAndSave();
            $downHealth = $downCollector->buildHealthAssessment($downPayload + ['collectorAvailable' => true, 'collectorStale' => false], ['constraints' => ['requiresServerConfiguration' => false]]);
            self::assertSame('critical', $downHealth['healthStatus']);

            // HeartbeatWriter writes atomically
            $hbTest = $tmpDir . DIRECTORY_SEPARATOR . 'hb_test.json';
            self::assertTrue(HeartbeatWriter::write($hbTest, ['component' => 'test']));
            self::assertFileExists($hbTest);
        } finally {
            foreach ([$queuePath, $schedPath, $workPath, $certPath, $tmpDir . DIRECTORY_SEPARATOR . 'hb_test.json'] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }
}
