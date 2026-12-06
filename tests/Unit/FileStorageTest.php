<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Storage\FileStorage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FileStorageTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_fs_' . bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0750, true);
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $item) {
                if ($item->isLink() || $item->isFile()) {
                    @unlink($item->getPathname());
                } else {
                    @rmdir($item->getPathname());
                }
            }
            @rmdir($this->tmpDir);
        }
    }

    public function testStrictUmask0077ProducesSetgid2750DirectoriesAnd0640Files(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('POSIX permission test requires Linux/POSIX filesystem.');
        }

        $root = $this->tmpDir . '/storage';
        $storage = new FileStorage($root, 10_485_760);

        $prevUmask = umask(0077);
        try {
            $staged = $storage->stageBytes('eml', 'eml', "Subject: Test\r\n\r\nBody\r\n");
            clearstatcache(true, $staged['stagingPath']);
            self::assertSame(0600, fileperms($staged['stagingPath']) & 0777);

            $storage->promoteStaged($staged['stagingPath'], $staged['targetKey']);

            $att = $storage->stageBytes('attachments', 'pdf', '%PDF-1.4');
            // Simulate stale 0700 subdirectory left by an older version before promote
            $yearDir = $root . '/attachments/' . gmdate('Y');
            mkdir($yearDir, 0700, true);
            chmod($yearDir, 0700);
            $storage->promoteStaged($att['stagingPath'], $att['targetKey']);
        } finally {
            umask($prevUmask);
        }

        clearstatcache();
        self::assertSame(0700, fileperms($root . '/staging') & 07777);

        foreach ([$staged['targetKey'], $att['targetKey']] as $key) {
            $full = $storage->resolveKeyPath($key);
            self::assertSame(0640, fileperms($full) & 07777, $key);

            $cur = $root;
            foreach (explode('/', dirname($key)) as $part) {
                $cur .= '/' . $part;
                self::assertSame(02750, fileperms($cur) & 07777, $cur);
            }
        }

        $auditClean = $storage->auditAndRepairPermissions(false);
        self::assertTrue($auditClean['ok']);
        self::assertSame(0, $auditClean['driftDirCount']);
        self::assertSame(0, $auditClean['driftFileCount']);
    }

    public function testAuditAndRepairRepairsDriftAndBlocksSymlinkTraversal(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('POSIX permission test requires Linux/POSIX filesystem.');
        }

        $root = $this->tmpDir . '/storage_repair';
        $storage = new FileStorage($root, 10_485_760);
        $staged = $storage->stageBytes('eml', 'eml', 'Raw EML payload');
        $storage->promoteStaged($staged['stagingPath'], $staged['targetKey']);
        $fullPath = $storage->resolveKeyPath($staged['targetKey']);

        // Introduce intentional drift (0700 dir, 0600 file, 0755 staging)
        chmod($root . '/staging', 0755);
        chmod(dirname($fullPath), 0700);
        chmod($fullPath, 0600);

        $dryRun = $storage->auditAndRepairPermissions(false);
        self::assertFalse($dryRun['ok']);
        self::assertFalse($dryRun['applied']);
        self::assertSame(2, $dryRun['driftDirCount']);
        self::assertSame(1, $dryRun['driftFileCount']);

        // Dry-run must NOT mutate permissions
        clearstatcache(true, $fullPath);
        self::assertSame(0600, fileperms($fullPath) & 07777);

        // Apply fixes all drift cleanly
        $applied = $storage->auditAndRepairPermissions(true);
        self::assertTrue($applied['ok']);
        self::assertTrue($applied['applied']);
        self::assertSame(2, $applied['repairedDirs']);
        self::assertSame(1, $applied['repairedFiles']);

        clearstatcache();
        self::assertSame(0700, fileperms($root . '/staging') & 07777);
        self::assertSame(02750, fileperms(dirname($fullPath)) & 07777);
        self::assertSame(0640, fileperms($fullPath) & 07777);

        // Idempotent second run reports zero drift
        $second = $storage->auditAndRepairPermissions(true);
        self::assertTrue($second['ok']);
        self::assertSame(0, $second['repairedDirs']);
        self::assertSame(0, $second['repairedFiles']);

        // Symlink inside storage must cause refusal & fail audit cleanly without following it
        $outside = $this->tmpDir . '/outside_secret';
        mkdir($outside, 0750, true);
        symlink($outside, $root . '/eml/2099');

        $symAudit = $storage->auditAndRepairPermissions(true);
        self::assertFalse($symAudit['ok']);
        self::assertSame([$root . '/eml/2099'], $symAudit['symlinks']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Symlink detected');
        $storage->resolveKeyPath('eml/2099/01/01/' . str_repeat('a', 32) . '.eml');
    }
}
