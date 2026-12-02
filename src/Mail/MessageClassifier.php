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
        $subjectLower = mb_strtolower($subject);

        if (preg_match('/\b(?:order|invoice|receipt|shipment|delivery|tracking|payment|refund|purchase|subscription)\b|заказ|чек|доставк|оплат|покупк|счёт|счет|квитанц/u', $haystack) === 1) {
            return self::CATEGORY_ORDERS;
        }

        $strongAccountSubject = preg_match('/\b(?:welcome|account|password|login|sign[-\s]?in|verify\s+your\s+email|ssh\s+key|security\s+alert)\b|аккаунт|учётн|учетн|парол|регистрац|вход\s+в/u', $subjectLower) === 1;
        $strongAccountBody = preg_match('/\b(?:verify\s+your\s+(?:email|account)|confirm\s+your\s+(?:account|email|registration)|activate\s+your\s+account|account\s+(?:created|registered|verified|suspended|security|recovery|settings)|password\s+(?:reset|changed|expiry|expired)|reset\s+your\s+password|new\s+(?:login|sign[-\s]?in)\s+from|ssh\s+key|api\s+(?:key|token)|two[-\s]?factor|security\s+alert|unrecognized\s+(?:device|login))\b|подтверд.*(?:аккаунт|почт|email)|активац.*аккаунт|сброс.*парол|восстановлен.*парол|смен.*парол|новый\s+вход|учётн(?:ая|ой|ую)\s+запис|учетн(?:ая|ой|ую)\s+запис|ssh[-\s]?ключ/u', $haystack) === 1;

        if ($strongAccountSubject || $strongAccountBody) {
            return self::CATEGORY_ACCOUNT;
        }

        if (preg_match('/\b(?:notification|alert|digest|summary|update|reminder|comment|mentioned)\b|уведомлен|напоминан|обновлен|отчёт|отчет|событи/u', $haystack) === 1) {
            return self::CATEGORY_NOTIFICATIONS;
        }

        return self::CATEGORY_OTHER;
    }
}
