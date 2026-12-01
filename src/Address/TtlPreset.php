<?php

declare(strict_types=1);

namespace LunvexMail\Address;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Supported TTL presets for personal and temporary addresses.
 */
enum TtlPreset: string
{
    case TenMinutes = '10m';
    case OneHour = '1h';
    case TwentyFourHours = '24h';
    case SevenDays = '7d';
    case Never = 'never';

    /**
     * Parses a user-supplied preset string strictly without silent fallback.
     */
    public static function fromInput(string $value): self
    {
        $normalized = strtolower(trim($value));
        $preset = self::tryFrom($normalized);

        if ($preset === null) {
            throw new InvalidArgumentException(sprintf('Unsupported TTL preset "%s".', $value));
        }

        return $preset;
    }

    /**
     * Computes UTC expiration timestamp from a reference UTC time, or null for permanent ('never') addresses.
     */
    public function computeExpiresAt(?DateTimeImmutable $now = null): ?DateTimeImmutable
    {
        $utcNow = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));

        return match ($this) {
            self::TenMinutes => $utcNow->add(new DateInterval('PT10M')),
            self::OneHour => $utcNow->add(new DateInterval('PT1H')),
            self::TwentyFourHours => $utcNow->add(new DateInterval('PT24H')),
            self::SevenDays => $utcNow->add(new DateInterval('P7D')),
            self::Never => null,
        };
    }

    /**
     * Formats UTC expiration for MariaDB DATETIME columns (or null for permanent addresses).
     */
    public function computeExpiresAtSql(?DateTimeImmutable $now = null): ?string
    {
        $expiresAt = $this->computeExpiresAt($now);

        return $expiresAt?->format('Y-m-d H:i:s');
    }

    public function isPermanent(): bool
    {
        return $this === self::Never;
    }
}
