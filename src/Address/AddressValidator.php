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
     * Normalizes a domain name to lowercase canonical ASCII/Punycode without trailing dots.
     */
    public static function normalizeDomain(string $domain): string
    {
        $candidate = trim($domain);
        if ($candidate === '') {
            throw new InvalidArgumentException('Domain must not be empty.');
        }

        if (preg_match('/[\x00-\x20\x7f]/', $candidate) === 1 || preg_match('~[:/@*?\\\\#]~', $candidate) === 1) {
            throw new InvalidArgumentException('Domain must be a plain hostname without URL schemes, ports, paths, or wildcards.');
        }

        if (str_ends_with($candidate, '.')) {
            $candidate = substr($candidate, 0, -1);
        }

        if ($candidate === '' || str_starts_with($candidate, '.') || str_contains($candidate, '..')) {
            throw new InvalidArgumentException('Invalid domain label syntax.');
        }

        $candidate = function_exists('mb_strtolower')
            ? mb_strtolower($candidate, 'UTF-8')
            : strtolower($candidate);

        if (preg_match('/[^\x20-\x7e]/', $candidate) === 1) {
            $ascii = self::idnDomainToAscii($candidate);
            $candidate = strtolower($ascii);
        } else {
            $candidate = strtolower($candidate);
        }

        if (strlen($candidate) > 253) {
            throw new InvalidArgumentException('Domain must not exceed 253 characters.');
        }

        if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9]{2,59})$/', $candidate)) {
            throw new InvalidArgumentException('Invalid domain format.');
        }

        return $candidate;
    }

    /**
     * Returns Unicode form of an ASCII/Punycode domain when it differs from canonical ASCII, or null for pure ASCII domains.
     */
    public static function domainToDisplayUnicode(string $asciiDomain): ?string
    {
        $normalized = strtolower(trim($asciiDomain));
        if ($normalized === '' || !str_contains($normalized, 'xn--')) {
            return null;
        }
        $unicode = self::idnDomainToUtf8($normalized);
        if (!is_string($unicode) || $unicode === '' || strtolower($unicode) === $normalized) {
            return null;
        }
        return $unicode;
    }

    /**
     * Validates and canonicalizes a mail receiving domain while rejecting Postfix system/host conflicts.
     *
     * @param list<string> $forbiddenSystemHosts
     * @return array{ascii: string, unicode: ?string}
     */
    public static function validateMailDomain(string $domain, array $forbiddenSystemHosts = []): array
    {
        $ascii = self::normalizeDomain($domain);

        $reserved = ['localhost', 'localhost.localdomain', 'localdomain', 'ip6-localhost', 'ip6-loopback'];
        foreach ($forbiddenSystemHosts as $host) {
            $h = rtrim(strtolower(trim($host)), '.');
            if ($h !== '') {
                $reserved[] = $h;
            }
        }

        if (in_array($ascii, array_unique($reserved), true)) {
            throw new InvalidArgumentException(sprintf('Domain "%s" conflicts with Postfix system or mail host domains.', $ascii));
        }

        return [
            'ascii' => $ascii,
            'unicode' => self::domainToDisplayUnicode($ascii),
        ];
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

    private static function idnDomainToAscii(string $unicodeDomain): string
    {
        if (function_exists('idn_to_ascii')) {
            $variant = defined('INTL_IDNA_VARIANT_UTS46') ? INTL_IDNA_VARIANT_UTS46 : 1;
            $ascii = idn_to_ascii($unicodeDomain, IDNA_DEFAULT, $variant);
            if ($ascii === false || $ascii === '') {
                throw new InvalidArgumentException('Invalid internationalized domain name.');
            }
            return strtolower($ascii);
        }

        // Pure-PHP RFC 3492 Bootstring fallback when ext-intl is unavailable
        if (preg_match('//u', $unicodeDomain) !== 1) {
            throw new InvalidArgumentException('Invalid UTF-8 domain encoding.');
        }
        $labels = explode('.', $unicodeDomain);
        $outLabels = [];
        foreach ($labels as $label) {
            if ($label === '') {
                throw new InvalidArgumentException('Invalid domain label syntax.');
            }
            $outLabels[] = preg_match('/[^\x20-\x7e]/', $label) === 1
                ? self::encodePunycodeLabel($label)
                : strtolower($label);
        }
        return implode('.', $outLabels);
    }

    private static function idnDomainToUtf8(string $asciiDomain): ?string
    {
        if (function_exists('idn_to_utf8')) {
            $variant = defined('INTL_IDNA_VARIANT_UTS46') ? INTL_IDNA_VARIANT_UTS46 : 1;
            $unicode = @idn_to_utf8($asciiDomain, IDNA_DEFAULT, $variant);
            return is_string($unicode) && $unicode !== '' ? $unicode : null;
        }

        $labels = explode('.', $asciiDomain);
        $outLabels = [];
        foreach ($labels as $label) {
            if (str_starts_with($label, 'xn--')) {
                $decoded = self::decodePunycodeLabel(substr($label, 4));
                if ($decoded === null) {
                    return null;
                }
                $outLabels[] = $decoded;
            } else {
                $outLabels[] = $label;
            }
        }
        return implode('.', $outLabels);
    }

    private static function punycodeAdapt(int $delta, int $numPoints, bool $firstTime): int
    {
        $delta = $firstTime ? intdiv($delta, 700) : ($delta >> 1);
        $delta += intdiv($delta, $numPoints);
        $k = 0;
        while ($delta > 455) { // ((36 - 1) * 26) / 2
            $delta = intdiv($delta, 35);
            $k += 36;
        }
        return $k + intdiv(36 * $delta, $delta + 38);
    }

    private static function encodePunycodeDigit(int $d): string
    {
        return chr($d < 26 ? $d + 97 : ($d - 26) + 48);
    }

    private static function encodePunycodeLabel(string $label): string
    {
        $chars = preg_split('//u', $label, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            throw new InvalidArgumentException('Invalid UTF-8 label.');
        }

        $codepoints = [];
        $output = '';
        $basicLen = 0;
        foreach ($chars as $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            if ($cp < 0 || $cp > 0x10FFFF) {
                throw new InvalidArgumentException('Invalid Unicode codepoint in domain.');
            }
            $codepoints[] = $cp;
            if ($cp < 0x80) {
                if (!preg_match('/^[a-z0-9-]$/', $ch)) {
                    throw new InvalidArgumentException('Invalid ASCII character inside IDN label.');
                }
                $output .= $ch;
                $basicLen++;
            }
        }

        $h = $basicLen;
        if ($basicLen > 0) {
            $output .= '-';
        }

        $n = 128;
        $delta = 0;
        $bias = 72;
        $total = count($codepoints);

        while ($h < $total) {
            $m = PHP_INT_MAX;
            foreach ($codepoints as $cp) {
                if ($cp >= $n && $cp < $m) {
                    $m = $cp;
                }
            }

            $delta += ($m - $n) * ($h + 1);
            $n = $m;

            foreach ($codepoints as $cp) {
                if ($cp < $n) {
                    $delta++;
                } elseif ($cp === $n) {
                    $q = $delta;
                    for ($k = 36; ; $k += 36) {
                        $t = $k <= $bias ? 1 : ($k >= $bias + 26 ? 26 : $k - $bias);
                        if ($q < $t) {
                            break;
                        }
                        $output .= self::encodePunycodeDigit($t + (($q - $t) % (36 - $t)));
                        $q = intdiv($q - $t, 36 - $t);
                    }
                    $output .= self::encodePunycodeDigit($q);
                    $bias = self::punycodeAdapt($delta, $h + 1, $h === $basicLen);
                    $delta = 0;
                    $h++;
                }
            }
            $delta++;
            $n++;
        }

        return 'xn--' . $output;
    }

    private static function decodePunycodeLabel(string $encoded): ?string
    {
        if ($encoded === '') {
            return null;
        }
        $codepoints = [];
        $pos = strrpos($encoded, '-');
        $index = 0;
        if ($pos !== false) {
            for ($j = 0; $j < $pos; $j++) {
                $ord = ord($encoded[$j]);
                if ($ord >= 0x80) {
                    return null;
                }
                $codepoints[] = $ord;
            }
            $index = $pos + 1;
        }

        $n = 128;
        $i = 0;
        $bias = 72;
        $len = strlen($encoded);

        while ($index < $len) {
            $oldi = $i;
            $w = 1;
            for ($k = 36; ; $k += 36) {
                if ($index >= $len) {
                    return null;
                }
                $ord = ord($encoded[$index++]);
                $digit = ($ord >= 97 && $ord <= 122) ? ($ord - 97)
                    : (($ord >= 48 && $ord <= 57) ? ($ord - 48 + 26)
                        : (($ord >= 65 && $ord <= 90) ? ($ord - 65) : -1));
                if ($digit < 0) {
                    return null;
                }
                $i += $digit * $w;
                $t = $k <= $bias ? 1 : ($k >= $bias + 26 ? 26 : $k - $bias);
                if ($digit < $t) {
                    break;
                }
                $w *= (36 - $t);
            }
            $outLen = count($codepoints) + 1;
            $bias = self::punycodeAdapt($i - $oldi, $outLen, $oldi === 0);
            $n += intdiv($i, $outLen);
            $i %= $outLen;
            array_splice($codepoints, $i, 0, [$n]);
            $i++;
        }

        $utf8 = '';
        foreach ($codepoints as $cp) {
            $ch = mb_chr($cp, 'UTF-8');
            if ($ch === false) {
                return null;
            }
            $utf8 .= $ch;
        }
        return $utf8;
    }
}
