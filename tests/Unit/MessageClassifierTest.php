<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Mail\MessageClassifier;
use PHPUnit\Framework\TestCase;

final class MessageClassifierTest extends TestCase
{
    public function testClassifiesAllSupportedCategories(): void
    {
        $classifier = new MessageClassifier();

        self::assertSame(MessageClassifier::CATEGORY_OTP, $classifier->classify('Notice', 'Body', true));
        self::assertSame(MessageClassifier::CATEGORY_ORDERS, $classifier->classify('Заказ #12345 оплачен', 'Чек доставки', false));
        self::assertSame(MessageClassifier::CATEGORY_ACCOUNT, $classifier->classify('Подтвердите аккаунт', 'Новый SSH key добавлен', false));
        self::assertSame(MessageClassifier::CATEGORY_NOTIFICATIONS, $classifier->classify('Еженедельное уведомление', 'Новое событие в проекте', false));
        self::assertSame(MessageClassifier::CATEGORY_OTHER, $classifier->classify('Привет', 'Обычное письмо без маркеров', false));
        self::assertSame(
            MessageClassifier::CATEGORY_OTHER,
            $classifier->classify(
                'Master Services Agreement v2',
                'Please review the attached subcontractor agreement. Our bank account details and key deliverables are listed in Annex A.',
                false
            )
        );
        self::assertSame(
            MessageClassifier::CATEGORY_OTHER,
            $classifier->classify(
                'Договор оказания услуг',
                'Просим согласовать ключевые условия договора подряда в приложении.',
                false
            )
        );
    }
}
