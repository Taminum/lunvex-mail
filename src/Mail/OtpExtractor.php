<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

/**
 * Context-aware OTP verification code extractor for English and Russian messages.
 *
 * Avoids false positives on order IDs, tracking codes, phone numbers, dates, and monetary amounts.
 */
final class OtpExtractor
{
    private const CONTEXT_KEYWORDS =
        '(?:verification\s+code|security\s+code|confirmation\s+code|one[-\s]?time\s+(?:password|code|pin)|'
        . 'auth(?:entication)?\s+code|login\s+code|sign[-\s]?in\s+code|passcode|pin\s*code|\botp\b|\b2fa\b|\bmfa\b|'
        . '(?:use|enter|your)\s+code\b|'
        . 'код\s+подтверждения|проверочный\s+код|одноразовый\s+код|код\s+доступа|код\s+безопасности|код\s+входа|'
        . 'код\s+активации|код\s+авторизации|пин[-\s]?код|введите\s+код|ваш\s+код|code\s*(?:is|:|—|-)|код\s*(?::|—|-))';

    /**
     * @return array{code: string, context: string}|null
     */
    public function extract(string $subject, ?string $textBody, ?string $htmlTextFallback = null): ?array
    {
        $cleanText = $this->normalizeWhitespace($textBody ?? $htmlTextFallback ?? '');
        $cleanSubject = $this->normalizeWhitespace($subject);

        // 1. Check subject first if it explicitly carries a confirmation context + code
        $fromSubject = $this->findContextualCode($cleanSubject);
        if ($fromSubject !== null) {
            return $fromSubject;
        }

        // 2. Check normalized body text with confirmation context around candidate
        $fromBody = $this->findContextualCode($cleanText);
        if ($fromBody !== null) {
            return $fromBody;
        }

        // 3. Check standalone short code lines or separator-marked subject OTP only when overall message carries OTP intent
        $overall = $cleanSubject . ' ' . $cleanText;
        if (preg_match('/' . self::CONTEXT_KEYWORDS . '/iu', $overall) === 1) {
            $rawForLines = ($textBody !== null && trim($textBody) !== '') ? $textBody : ($htmlTextFallback ?? '');
            foreach (preg_split('/\R+/', $rawForLines) ?: [] as $line) {
                $trimmed = trim($line);
                if (preg_match('/^([0-9]{4,8}|[0-9]{3}[-\s][0-9]{3})$/', $trimmed, $m) === 1) {
                    $normalized = preg_replace('/[\s-]+/', '', $m[1]) ?? $m[1];
                    if (!$this->looksLikeYearOrNoise($normalized, $trimmed)) {
                        return [
                            'code' => $normalized,
                            'context' => 'Verification code',
                        ];
                    }
                }
            }

            if (preg_match('/(?:—|-|:)\s*((?:\d{3}[-\s]\d{3})|\d{4,8})\s*$/u', $cleanSubject, $sm) === 1) {
                $normalized = preg_replace('/[\s-]+/', '', $sm[1]) ?? $sm[1];
                if (!$this->looksLikeYearOrNoise($normalized, $sm[1])) {
                    return [
                        'code' => $normalized,
                        'context' => 'Subject verification code',
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @return array{code: string, context: string}|null
     */
    private function findContextualCode(string $text): ?array
    {
        if ($text === '') {
            return null;
        }

        // Pattern A: context phrase followed within 64 chars (allowing short line breaks) by numeric/hyphenated or uppercase alphanumeric token
        $patternForward = '/'
            . '(' . self::CONTEXT_KEYWORDS . ')'
            . '[\s\S]{0,64}?'
            . '(?<![#№@+\dA-Za-zА-Яа-яЁё_-]|\d\.)'
            . '((?:\d{3}[-\s]\d{3})|\d{4,8}|(?-i:(?=[A-Z0-9]*\d)[A-Z0-9]{5,8}))'
            . '(?![\dA-Za-zА-Яа-яЁё_-]|\.\d)'
            . '/iu';

        if (preg_match_all($patternForward, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $rawContext = trim($match[1][0]);
                $rawCode = $match[2][0];
                $offset = $match[2][1];
                if ($this->isExcludedSurroundings($text, $offset, strlen($rawCode))) {
                    continue;
                }
                $normalized = strtoupper(preg_replace('/[\s-]+/', '', $rawCode) ?? $rawCode);
                if ($this->looksLikeYearOrNoise($normalized, $rawCode)) {
                    continue;
                }
                return [
                    'code' => $normalized,
                    'context' => mb_substr($rawContext, 0, 100),
                ];
            }
        }

        // Pattern B: code followed shortly by context (e.g. "847291 — ваш код подтверждения")
        $patternReverse = '/'
            . '(?<![#№@+\dA-Za-zА-Яа-яЁё_-]|\d\.)'
            . '((?:\d{3}[-\s]\d{3})|\d{4,8})'
            . '(?![\dA-Za-zА-Яа-яЁё_-]|\.\d)'
            . '[\s\S]{0,40}?'
            . '(' . self::CONTEXT_KEYWORDS . ')'
            . '/iu';

        if (preg_match_all($patternReverse, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $rawCode = $match[1][0];
                $offset = $match[1][1];
                $rawContext = trim($match[2][0]);
                if ($this->isExcludedSurroundings($text, $offset, strlen($rawCode))) {
                    continue;
                }
                $normalized = preg_replace('/[\s-]+/', '', $rawCode) ?? $rawCode;
                if ($this->looksLikeYearOrNoise($normalized, $rawCode)) {
                    continue;
                }
                return [
                    'code' => $normalized,
                    'context' => mb_substr($rawContext, 0, 100),
                ];
            }
        }

        return null;
    }

    private function isExcludedSurroundings(string $text, int $offset, int $length): bool
    {
        $beforeStart = max(0, $offset - 24);
        $before = substr($text, $beforeStart, $offset - $beforeStart);
        $after = substr($text, $offset + $length, 16);

        // Exclude order numbers, tracking numbers, dates, currencies, and phone prefixes
        if (preg_match('/(?:order|заказ|track|трек|invoice|счет|счёт|id|tel|phone|тел)\s*[#№:-]*\s*$/iu', $before) === 1) {
            return true;
        }
        if (preg_match('/[+]\s*$/', $before) === 1) {
            return true;
        }
        if (preg_match('/^\s*(?:₽|\$|€|£|руб|usd|eur|rub|\.\d{2}\.\d{4})/iu', $after) === 1) {
            return true;
        }
        if (preg_match('/\d{2}[.\/-]\s*$/', $before) === 1 || preg_match('/^\s*[.\/-]\d{2}/', $after) === 1) {
            return true;
        }

        return false;
    }

    private function looksLikeYearOrNoise(string $normalized, string $raw): bool
    {
        if (preg_match('/^(?:19|20)\d{2}$/', $normalized) === 1 && !str_contains($raw, '-')) {
            return true;
        }

        return false;
    }

    private function normalizeWhitespace(string $input): string
    {
        return trim(preg_replace('/[ \t]+/', ' ', $input) ?? $input);
    }
}
