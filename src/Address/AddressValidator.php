<?php

declare(strict_types=1);

namespace LunvexMail\Address;

use InvalidArgumentException;

/**
 * Validates and normalizes mailbox local-parts, domains, and optional site bindings.
 */
final class AddressValidator
{
    /**
     * Reserved local-parts that cannot be allocated as user addresses.
     *
     * @var list<string>
     */
    private const RESERVED_LOCAL_PARTS = [
        'abuse',
        'admin',
        'administrator',
        'billing',
        'contact',
        'daemon',
        'devnull',
        'dns',
        'ftp',
        'hostmaster',
        'info',
        'list',
        'listserv',
        'mail',
        'mailer-daemon',
        'majordomo',
        'noc',
        'no-reply',
        'noreply',
        'null',
        'operator',
        'owner',
        'postmaster',
        'privacy',
        'root',
        'security',
        'ssl',
        'support',
        'sysadmin',
        'system',
        'usenet',
        'uucp',
        'webmaster',
        'www',
    ];

    /**
     * Normalizes and validates a manual local-part for a receiving address.
     *
     * @param list<string> $extraReserved
     */
    public static function normalizeManualLocalPart(string $input, array $extraReserved = []): string
    {
        $localPart = strtolower(trim($input));

        if ($localPart === '') {
            throw new InvalidArgumentException('Address local-part must not be empty.');
        }

        if (strlen($localPart) < 3 || strlen($localPart) > 64) {
            throw new InvalidArgumentException('Address local-part must be between 3 and 64 characters.');
        }

        if (!preg_match('/^[a-z0-9](?:[a-z0-9._-]{1,62}[a-z0-9])$/', $localPart)) {
            throw new InvalidArgumentException(
                'Address local-part may contain only lowercase Latin letters, digits, dots, underscores, and hyphens, and must start and end with a letter or digit.'
            );
        }

        if (str_contains($localPart, '..')) {
            throw new InvalidArgumentException('Address local-part must not contain consecutive dots.');
        }

        if (self::isReservedLocalPart($localPart, $extraReserved)) {
            throw new InvalidArgumentException(sprintf('Address local-part "%s" is reserved.', $localPart));
        }

        return $localPart;
    }

    /**
     * @param list<string> $extraReserved
     */
    public static function isReservedLocalPart(string $localPart, array $extraReserved = []): bool
    {
        $normalized = strtolower(trim($localPart));
        if (in_array($normalized, self::RESERVED_LOCAL_PARTS, true)) {
            return true;
        }
        return in_array($normalized, array_map(static fn (string $s): string => strtolower(trim($s)), $extraReserved), true);
    }

    /**
     * Normalizes a domain name to lowercase ASCII without trailing dots.
     */
    public static function normalizeDomain(string $domain): string
    {
        $normalized = rtrim(strtolower(trim($domain)), '.');

        if ($normalized === '' || strlen($normalized) > 253) {
            throw new InvalidArgumentException('Domain must be between 1 and 253 characters.');
        }

        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $normalized) === 1) {
            $ascii = idn_to_ascii($normalized, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false) {
                throw new InvalidArgumentException('Invalid internationalized domain name.');
            }
            $normalized = strtolower($ascii);
        }

        if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $normalized)) {
            throw new InvalidArgumentException('Invalid domain format.');
        }

        return $normalized;
    }

    /**
     * Normalizes an optional "For site" binding (URL or hostname) offline without network requests.
     */
    public static function normalizeSiteDomain(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $trimmed = trim($input);
        if ($trimmed === '') {
            return null;
        }

        $candidate = $trimmed;
        if (str_contains($candidate, '://')) {
            $host = parse_url($candidate, PHP_URL_HOST);
            if (!is_string($host) || $host === '') {
                throw new InvalidArgumentException('Unable to extract a valid hostname from the site URL.');
            }
            $candidate = $host;
        } else {
            // Strip optional path, query, fragment, or port when the user enters "example.com/login".
            $candidate = preg_replace('~[/?#].*$~', '', $candidate) ?? $candidate;
            $candidate = preg_replace('~:\d+$~', '', $candidate) ?? $candidate;
        }

        $candidate = ltrim(strtolower(trim($candidate)), '.');
        if (str_starts_with($candidate, 'www.') && substr_count($candidate, '.') >= 2) {
            $candidate = substr($candidate, 4);
        }

        return self::normalizeDomain($candidate);
    }

    /**
     * Generates a cryptographically random URL/mail-safe local-part.
     */
    public static function generateRandomLocalPart(int $length = 10): string
    {
        if ($length < 6 || $length > 32) {
            throw new InvalidArgumentException('Random local-part length must be between 6 and 32 characters.');
        }

        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $maxIndex = strlen($alphabet) - 1;

        do {
            $result = '';
            for ($i = 0; $i < $length; $i++) {
                $result .= $alphabet[random_int(0, $maxIndex)];
            }
        } while (self::isReservedLocalPart($result));

        return $result;
    }
}
