<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use InvalidArgumentException;
use LunvexMail\Address\AddressValidator;
use PHPUnit\Framework\TestCase;

final class AddressValidatorTest extends TestCase
{
    public function testManualLocalPartNormalizesLowercase(): void
    {
        self::assertSame('shop.order-01', AddressValidator::normalizeManualLocalPart('  Shop.Order-01  '));
    }

    public function testReservedLocalPartIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AddressValidator::normalizeManualLocalPart('Postmaster');
    }

    public function testConsecutiveDotsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AddressValidator::normalizeManualLocalPart('user..name');
    }

    public function testSiteDomainNormalizationStripsSchemePathAndWww(): void
    {
        self::assertSame('github.com', AddressValidator::normalizeSiteDomain('https://www.GitHub.com/login?next=/dashboard'));
        self::assertSame('auth.example.test', AddressValidator::normalizeSiteDomain('auth.example.test:8443/oauth'));
        self::assertNull(AddressValidator::normalizeSiteDomain('   '));
    }

    public function testRandomLocalPartMeetsFormatAndAvoidsReservedNames(): void
    {
        $generated = AddressValidator::generateRandomLocalPart(12);

        self::assertSame(12, strlen($generated));
        self::assertMatchesRegularExpression('/^[a-z0-9]+$/', $generated);
        self::assertFalse(AddressValidator::isReservedLocalPart($generated));
    }
}
