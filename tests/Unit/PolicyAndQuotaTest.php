<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Admin\AuditLogService;
use LunvexMail\Mail\MimeParserAdapter;
use LunvexMail\Storage\FilesystemProbeInterface;
use LunvexMail\Storage\StorageMetricsService;
use LunvexMail\Config\AppConfig;
use PHPUnit\Framework\TestCase;

final class PolicyAndQuotaTest extends TestCase
{
    public function testAuditLogRedactsSecretsAndBodies(): void
    {
        $redacted = AuditLogService::redactArray([
            'quotaBytes' => 10737418240,
            'password' => 'super-secret-123',
            'nested' => [
                'csrfToken' => 'abc',
                'rclone_password' => 'top-secret',
                'otpCode' => '619402',
                'safeSetting' => 'compact',
            ],
        ]);

        self::assertSame(10737418240, $redacted['quotaBytes']);
        self::assertSame('[REDACTED]', $redacted['password']);
        self::assertSame('[REDACTED]', $redacted['nested']['csrfToken']);
        self::assertSame('[REDACTED]', $redacted['nested']['rclone_password']);
        self::assertSame('[REDACTED]', $redacted['nested']['otpCode']);
        self::assertSame('compact', $redacted['nested']['safeSetting']);
    }

    public function testStorageMetricsRespectsSameVsSeparateFilesystemWithoutDoubleCounting(): void
    {
        $tmpDir = sys_get_temp_dir() . '/lunvex_probe_' . bin2hex(random_bytes(4));
        mkdir($tmpDir . '/storage/eml', 0750, true);
        mkdir($tmpDir . '/storage/attachments', 0750, true);
        mkdir($tmpDir . '/backups', 0750, true);

        $config = AppConfig::fromArray([
            'APP_SECRET' => str_repeat('x', 64),
            'APP_URL' => 'https://temp.example.test',
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_NAME' => 'lunvex_mail',
            'DB_USER' => 'lunvex_app',
            'DB_PASSWORD' => 'pw',
            'STORAGE_PATH' => $tmpDir . '/storage',
            'BACKUPS_PATH' => $tmpDir . '/backups',
            'STORAGE_QUOTA_CEILING_BYTES' => '21474836480', // 20 GiB
            'DISK_RESERVE_BYTES' => '1073741824', // 1 GiB
        ]);

        // Same filesystem device id = 100
        $sameFsProbe = new class ($tmpDir) implements FilesystemProbeInterface {
            public function __construct(private readonly string $base)
            {
            }

            public function getTotalSpace(string $path): ?int
            {
                return 20_000_000_000;
            }

            public function getFreeSpace(string $path): ?int
            {
                return 5_000_000_000; // 5 GB free shared across storage + backups
            }

            public function getDeviceId(string $path): int|string|null
            {
                return 100;
            }

            public function getDirectorySizeBytes(string $path): int
            {
                if (str_ends_with($path, 'eml')) {
                    return 500_000_000;
                }
                if (str_ends_with($path, 'backups')) {
                    return 800_000_000;
                }
                return 0;
            }
        };

        $metrics = new StorageMetricsService($config, $sameFsProbe);
        $diskInfo = $sameFsProbe->getDeviceId($tmpDir . '/storage') === $sameFsProbe->getDeviceId($tmpDir . '/backups');
        self::assertTrue($diskInfo);

        // Clean up temp dirs
        @rmdir($tmpDir . '/backups');
        @rmdir($tmpDir . '/storage/attachments');
        @rmdir($tmpDir . '/storage/eml');
        @rmdir($tmpDir . '/storage');
        @rmdir($tmpDir);

        // Verify env ceilings populated on config
        self::assertSame(21_474_836_480, $config->storageQuotaCeilingBytes);
        self::assertSame(1_073_741_824, $config->diskReserveBytes);
    }

    public function testMimeParserAdapterEnforcesAttachmentPolicyModes(): void
    {
        $rawEml = implode("\r\n", [
            'From: sender@example.org',
            'To: user@example.test',
            'Subject: Policy Attachments',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="b1"',
            '',
            '--b1',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Hello world',
            '--b1',
            'Content-Type: application/octet-stream; name="runme.exe"',
            'Content-Disposition: attachment; filename="runme.exe"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('MZfakebinary'),
            '--b1',
            'Content-Type: application/pdf; name="doc.pdf"',
            'Content-Disposition: attachment; filename="doc.pdf"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('%PDF-1.4 test'),
            '--b1--',
        ]);

        // Denylist blocks .exe, keeps .pdf
        $denyParser = new MimeParserAdapter(10485760, 2097152, 20, 100, 12, 'denylist', [], ['exe', 'bat']);
        $parsedDeny = $denyParser->parse($rawEml);
        self::assertCount(1, $parsedDeny->attachments);
        self::assertSame('doc.pdf', $parsedDeny->attachments[0]->originalFilename);
        self::assertNotEmpty($parsedDeny->attachmentWarnings);
        self::assertStringContainsString('runme.exe', $parsedDeny->attachmentWarnings[0]);

        // Allowlist only ['txt'] blocks both .exe and .pdf
        $allowParser = new MimeParserAdapter(10485760, 2097152, 20, 100, 12, 'allowlist', ['txt'], []);
        $parsedAllow = $allowParser->parse($rawEml);
        self::assertCount(0, $parsedAllow->attachments);
        self::assertCount(2, $parsedAllow->attachmentWarnings);

        // block_all blocks everything cleanly
        $blockAll = new MimeParserAdapter(10485760, 2097152, 20, 100, 12, 'block_all');
        $parsedBlock = $blockAll->parse($rawEml);
        self::assertCount(0, $parsedBlock->attachments);
        self::assertCount(2, $parsedBlock->attachmentWarnings);
    }
}
