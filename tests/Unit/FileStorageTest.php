<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Storage\FileStorage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FileStorageTest extends TestCase
{
    public function testStagePromoteReadAndPathTraversalRejection(): void
    {
        $tmpBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_storage_' . bin2hex(random_bytes(6));
        $storage = new FileStorage($tmpBase, 1024 * 1024);

        try {
            $staged = $storage->stageBytes('attachments', 'txt', 'hello world');
            self::assertFileExists($staged['stagingPath']);

            $storage->promoteStaged($staged['stagingPath'], $staged['targetKey']);
            self::assertFileDoesNotExist($staged['stagingPath']);
            self::assertSame('hello world', $storage->readByKey($staged['targetKey']));
            self::assertSame(11, $storage->getUsedBytes());

            $storage->deleteByKey($staged['targetKey']);
            self::assertSame(0, $storage->getUsedBytes());

            $this->expectException(RuntimeException::class);
            $storage->resolveKeyPath('../../etc/passwd');
        } finally {
            $this->removeDirectory($tmpBase);
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
