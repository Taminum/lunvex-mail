<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Address\TtlPreset;
use LunvexMail\Config\AppConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AppConfigTest extends TestCase
{
    public function testConfigParsesValidEnvironmentMap(): void
    {
        $config = AppConfig::fromArray([
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_URL' => 'https://temp.example.test/',
            'APP_SECRET' => str_repeat('a', 64),
            'MAIL_PRIMARY_DOMAIN' => 'Example.Test.',
            'MAIL_HOST' => 'mail.example.test',
            'DB_NAME' => 'lunvex_mail',
            'DB_USER' => 'lunvex_app',
            'DB_PASSWORD' => 'secret-pass',
            'STORAGE_PATH' => '/var/lib/lunvex-mail/storage/',
            'DEFAULT_TTL_PRESET' => 'never',
        ]);

        self::assertSame('https://temp.example.test', $config->appUrl);
        self::assertSame('example.test', $config->primaryDomain);
        self::assertSame(TtlPreset::Never, $config->defaultTtlPreset);
        self::assertSame('/var/lib/lunvex-mail/storage', $config->storagePath);
    }

    public function testPlaceholderSecretIsRejected(): void
    {
        $this->expectException(RuntimeException::class);

        AppConfig::fromArray([
            'APP_URL' => 'https://temp.example.test',
            'APP_SECRET' => 'replace-with-64-hex-random-secret',
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_NAME' => 'lunvex_mail',
            'DB_USER' => 'lunvex_app',
            'DB_PASSWORD' => 'secret-pass',
            'STORAGE_PATH' => '/var/lib/lunvex-mail/storage',
        ]);
    }

    public function testPhpFpmServiceValidationAndNormalization(): void
    {
        self::assertNull(AppConfig::normalizePhpFpmService(null));
        self::assertNull(AppConfig::normalizePhpFpmService('   '));
        self::assertSame('php8.3-fpm.service', AppConfig::normalizePhpFpmService('php8.3-fpm'));
        self::assertSame('php8.5-fpm.service', AppConfig::normalizePhpFpmService('php8.5-fpm.service'));
        self::assertSame('php-fpm.service', AppConfig::normalizePhpFpmService('php-fpm'));

        $config = AppConfig::fromArray([
            'APP_URL' => 'https://temp.example.test',
            'APP_SECRET' => str_repeat('b', 64),
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_NAME' => 'lunvex_mail',
            'DB_USER' => 'lunvex_app',
            'DB_PASSWORD' => 'secret-pass',
            'STORAGE_PATH' => '/var/lib/lunvex-mail/storage',
            'PHP_FPM_SERVICE' => 'php8.5-fpm',
        ]);
        self::assertSame('php8.5-fpm.service', $config->phpFpmService);

        $this->expectException(RuntimeException::class);
        AppConfig::normalizePhpFpmService('nginx.service; id');
    }
}
