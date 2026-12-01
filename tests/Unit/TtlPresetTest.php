<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LunvexMail\Address\TtlPreset;
use PHPUnit\Framework\TestCase;

final class TtlPresetTest extends TestCase
{
    public function testNeverPresetStrictlyReturnsNull(): void
    {
        $preset = TtlPreset::fromInput('never');
        $now = new DateTimeImmutable('2026-12-01 20:00:00', new DateTimeZone('UTC'));

        self::assertTrue($preset->isPermanent());
        self::assertNull($preset->computeExpiresAt($now));
        self::assertNull($preset->computeExpiresAtSql($now));
    }

    public function testFinitePresetsCalculateUtcExpiration(): void
    {
        $now = new DateTimeImmutable('2026-12-01 20:00:00', new DateTimeZone('UTC'));

        self::assertSame('2026-12-01 20:10:00', TtlPreset::fromInput('10m')->computeExpiresAtSql($now));
        self::assertSame('2026-12-01 21:00:00', TtlPreset::fromInput('1h')->computeExpiresAtSql($now));
        self::assertSame('2026-12-02 20:00:00', TtlPreset::fromInput('24h')->computeExpiresAtSql($now));
        self::assertSame('2026-12-08 20:00:00', TtlPreset::fromInput('7d')->computeExpiresAtSql($now));
    }

    public function testReferenceTimestampIsNormalizedToUtc(): void
    {
        $localTime = new DateTimeImmutable('2026-12-02 01:00:00', new DateTimeZone('+05:00'));

        self::assertSame('2026-12-01 21:00:00', TtlPreset::OneHour->computeExpiresAtSql($localTime));
    }

    public function testUnknownPresetThrowsExplicitly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TtlPreset::fromInput('forever');
    }
}
