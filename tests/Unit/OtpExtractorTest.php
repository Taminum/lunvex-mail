<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Mail\OtpExtractor;
use PHPUnit\Framework\TestCase;

final class OtpExtractorTest extends TestCase
{
    public function testExtractsRussianAndEnglishOtpWithContext(): void
    {
        $extractor = new OtpExtractor();

        $ru = $extractor->extract('Ваш код подтверждения входа: 847291', 'Введите одноразовый код 847291.');
        self::assertNotNull($ru);
        self::assertSame('847291', $ru['code']);

        $hyphenated = $extractor->extract('Deploy token', 'Your confirmation code is 394-018 for 10 minutes.');
        self::assertNotNull($hyphenated);
        self::assertSame('394018', $hyphenated['code']);

        $alnum = $extractor->extract('Security check', 'Use verification code A7K92P to continue.');
        self::assertNotNull($alnum);
        self::assertSame('A7K92P', $alnum['code']);
    }

    public function testIgnoresOrderNumbersPhonesDatesAndCurrencies(): void
    {
        $extractor = new OtpExtractor();

        $order = $extractor->extract(
            'Заказ #408219 передан в доставку',
            'Заказ №408219 на сумму 12500 ₽ от 02.12.2026. Тел: +79991234567. Трек-номер: 9918204.'
        );
        self::assertNull($order);

        $yearOnly = $extractor->extract('Annual statement 2026', 'Your verification code summary for 2026 is attached.');
        self::assertNull($yearOnly);
    }
}
