<?php

declare(strict_types=1);

namespace LunvexMail\Integration;

use InvalidArgumentException;

/**
 * Canonical least-privilege scopes for the versioned v1 integration API and Browser Companion.
 * Administrative, mail body/EML/attachment, read-mutation, and deletion scopes are intentionally excluded.
 */
final class ApiScopes
{
    public const PROFILE_READ = 'profile:read';
    public const ADDRESSES_READ = 'addresses:read';
    public const ADDRESSES_CREATE = 'addresses:create';
    public const MESSAGES_READ = 'messages:read';
    public const CODES_READ = 'codes:read';
    public const EVENTS_READ = 'events:read';

    /** @var list<string> */
    public const ALL = [
        self::PROFILE_READ,
        self::ADDRESSES_READ,
        self::ADDRESSES_CREATE,
        self::MESSAGES_READ,
        self::CODES_READ,
        self::EVENTS_READ,
    ];

    /** @var list<string> */
    public const COMPANION_SCOPES = [
        self::PROFILE_READ,
        self::ADDRESSES_READ,
        self::ADDRESSES_CREATE,
        self::MESSAGES_READ,
        self::CODES_READ,
        self::EVENTS_READ,
    ];

    /**
     * Validates and normalizes an input scope list preserving canonical ordering.
     *
     * @param list<mixed> $requested
     * @return list<string>
     */
    public static function normalize(array $requested): array
    {
        if ($requested === []) {
            throw new InvalidArgumentException('At least one valid API scope is required.');
        }

        $wanted = [];
        foreach ($requested as $item) {
            if (!is_string($item)) {
                throw new InvalidArgumentException('API scope entries must be strings.');
            }
            $trimmed = strtolower(trim($item));
            if (!in_array($trimmed, self::ALL, true)) {
                throw new InvalidArgumentException(sprintf('Unsupported or forbidden API scope "%s".', $item));
            }
            $wanted[$trimmed] = true;
        }

        $ordered = [];
        foreach (self::ALL as $canonical) {
            if (isset($wanted[$canonical])) {
                $ordered[] = $canonical;
            }
        }

        return $ordered;
    }

    /**
     * @param list<string> $granted
     */
    public static function allows(array $granted, string $required): bool
    {
        return in_array($required, $granted, true);
    }
}
