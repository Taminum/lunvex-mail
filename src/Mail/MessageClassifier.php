<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

/**
 * Deterministic local rule-based message category classifier without external APIs.
 */
final class MessageClassifier
{
    public const CATEGORY_OTP = 'otp';
    public const CATEGORY_ACCOUNT = 'account';
    public const CATEGORY_ORDERS = 'orders';
    public const CATEGORY_NOTIFICATIONS = 'notifications';
    public const CATEGORY_OTHER = 'other';

    public function classify(string $subject, string $bodyText, bool $hasOtp): string
    {
        if ($hasOtp) {
            return self::CATEGORY_OTP;
        }

        $haystack = mb_strtolower($subject . ' ' . mb_substr($bodyText, 0, 2000));

        if (preg_match('/\b(?:order|invoice|receipt|shipment|delivery|tracking|payment|refund|purchase|subscription)\b|заказ|чек|доставк|оплат|покупк|счёт|счет|квитанц/u', $haystack) === 1) {
            return self::CATEGORY_ORDERS;
        }

        if (preg_match('/\b(?:welcome|verify\s+your\s+email|confirm\s+your\s+account|password|ssh\s+key|sign\s*up|account|security\s+alert|login)\b|регистрац|подтверд.*аккаунт|парол|учётн|учетн|ключ|безопасност|вход\s+в/u', $haystack) === 1) {
            return self::CATEGORY_ACCOUNT;
        }

        if (preg_match('/\b(?:notification|alert|digest|summary|update|reminder|comment|mentioned)\b|уведомлен|напоминан|обновлен|отчёт|отчет|событи/u', $haystack) === 1) {
            return self::CATEGORY_NOTIFICATIONS;
        }

        return self::CATEGORY_OTHER;
    }
}
