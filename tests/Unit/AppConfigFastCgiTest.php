<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Config\AppConfig;
use PHPUnit\Framework\TestCase;

final class AppConfigFastCgiTest extends TestCase
{
    public function testLoadFromProjectReadsServerFastCgiEnvFilePath(): void
    {
        $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lunvex_fcgi_' . bin2hex(random_bytes(5)) . '.env';
        file_put_contents(
            $tmpFile,
            "APP_URL=https://temp.example.test\n"
            . "APP_SECRET=" . str_repeat('z', 64) . "\n"
            . "MAIL_PRIMARY_DOMAIN=fcgi.example.test\n"
            . "MAIL_HOST=mail.fcgi.example.test\n"
            . "DB_NAME=lunvex_mail\n"
            . "DB_USER=lunvex_app\n"
            . "DB_PASSWORD=pw\n"
            . "STORAGE_PATH=/var/lib/lunvex-mail/storage\n"
        );

        $prevServer = $_SERVER['LUNVEX_ENV_FILE'] ?? null;
        $_SERVER['LUNVEX_ENV_FILE'] = $tmpFile;

        try {
            $cfg = AppConfig::loadFromProject(sys_get_temp_dir());
            self::assertSame('fcgi.example.test', $cfg->primaryDomain);
        } finally {
            if ($prevServer === null) {
                unset($_SERVER['LUNVEX_ENV_FILE']);
            } else {
                $_SERVER['LUNVEX_ENV_FILE'] = $prevServer;
            }
            @unlink($tmpFile);
        }
    }
}
