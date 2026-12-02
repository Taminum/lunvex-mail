<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class PreflightScriptTest extends TestCase
{
    public function testPreflightValidatesEnvironmentDirectoriesAndExtensionStatus(): void
    {
        $root = dirname(__DIR__, 2);
        $tmpBase = sys_get_temp_dir() . '/lunvex-preflight-' . bin2hex(random_bytes(4));
        $storage = $tmpBase . '/storage';
        $backups = $tmpBase . '/backups';
        $logs = $tmpBase . '/logs';
        mkdir($storage, 0750, true);
        mkdir($backups, 0750, true);
        mkdir($logs, 0750, true);

        $envFile = $tmpBase . '/.env';
        $envContent = implode("\n", [
            'APP_ENV=production',
            'APP_DEBUG=false',
            'APP_URL=https://temp.example.test',
            'APP_SECRET=' . str_repeat('a', 64),
            'MAIL_PRIMARY_DOMAIN=example.test',
            'MAIL_HOST=mail.example.test',
            'DB_HOST=127.0.0.1',
            'DB_PORT=3306',
            'DB_NAME=lunvex_mail',
            'DB_USER=lunvex_app',
            'DB_PASSWORD=test-pass',
            'STORAGE_PATH=' . $storage,
            'BACKUPS_PATH=' . $backups,
            'LOG_PATH=' . $logs,
        ]) . "\n";
        file_put_contents($envFile, $envContent);

        try {
            $env = $_ENV;
            $env['LUNVEX_ENV_FILE'] = $envFile;
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open([PHP_BINARY, $root . '/bin/preflight.php', '--json'], $descriptors, $pipes, $root, $env);
            self::assertIsResource($proc);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);

            self::assertSame('', $stderr);
            $data = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);

            self::assertTrue($data['checks']['phpVersion']['ok']);
            self::assertTrue($data['checks']['config']['ok']);
            self::assertSame('example.test', $data['checks']['config']['primaryDomain']);
            self::assertTrue($data['checks']['directories']['storage']['writable']);

            $requiredExts = ['pdo', 'pdo_mysql', 'mbstring', 'fileinfo', 'json', 'xml', 'dom', 'openssl'];
            $expectedAllExtsLoaded = true;
            foreach ($requiredExts as $ext) {
                if (!extension_loaded($ext)) {
                    $expectedAllExtsLoaded = false;
                }
            }

            if ($expectedAllExtsLoaded) {
                self::assertSame(0, $code);
                self::assertTrue($data['ok']);
                self::assertTrue($data['checks']['extensions']['ok']);
            } else {
                self::assertSame(1, $code);
                self::assertFalse($data['ok']);
                self::assertFalse($data['checks']['extensions']['ok']);
            }
        } finally {
            @unlink($envFile);
            @rmdir($storage);
            @rmdir($backups);
            @rmdir($logs);
            @rmdir($tmpBase);
        }
    }
}
