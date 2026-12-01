<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Mail\MimeParserAdapter;
use PHPUnit\Framework\TestCase;

final class MimeParserAdapterTest extends TestCase
{
    public function testParsesLegacyCharsetMultipartInlineCidAndSanitizesFilenames(): void
    {
        $png1x1 = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
        self::assertIsString($png1x1);

        $koi8rText = iconv('UTF-8', 'KOI8-R', 'Привет, ваш код: 654321');
        self::assertIsString($koi8rText);

        $svgBytes = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        $subjectB64 = base64_encode('Код подтверждения');
        $eml = "From: =?UTF-8?B?0KLQtdGB0YI=?= <sender@example.test>\r\n"
            . "To: recipient@example.test\r\n"
            . "Subject: =?UTF-8?B?{$subjectB64}?=\r\n"
            . "Date: Tue, 01 Dec 2026 23:10:00 +0300\r\n"
            . "Message-ID: <test-1@example.test>\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"mix-1\"\r\n"
            . "\r\n"
            . "--mix-1\r\n"
            . "Content-Type: multipart/related; boundary=\"rel-1\"\r\n"
            . "\r\n"
            . "--rel-1\r\n"
            . "Content-Type: text/plain; charset=KOI8-R\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "\r\n"
            . chunk_split(base64_encode($koi8rText))
            . "--rel-1\r\n"
            . "Content-Type: image/png\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-ID: <inline-logo@example.test>\r\n"
            . "Content-Disposition: inline; filename=\"logo.png\"\r\n"
            . "\r\n"
            . chunk_split(base64_encode($png1x1))
            . "--rel-1--\r\n"
            . "--mix-1\r\n"
            . "Content-Type: image/svg+xml\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: inline; filename=\"../../etc/evil.svg\"\r\n"
            . "\r\n"
            . chunk_split(base64_encode($svgBytes))
            . "--mix-1--\r\n";

        $adapter = new MimeParserAdapter();
        $parsed = $adapter->parse($eml);

        self::assertSame('sender@example.test', $parsed->senderAddress);
        self::assertSame('Тест', $parsed->senderName);
        self::assertSame('Код подтверждения', $parsed->subject);
        self::assertSame('2026-12-01 20:10:00', $parsed->sentAtUtc);
        self::assertStringContainsString('Привет, ваш код: 654321', (string) $parsed->textBody);
        self::assertCount(2, $parsed->attachments);

        $pngAtt = $parsed->attachments[0];
        self::assertSame('image/png', $pngAtt->mimeType);
        self::assertSame('inline-logo@example.test', $pngAtt->contentId);
        self::assertTrue($pngAtt->isSafeInlineImage);

        $svgAtt = $parsed->attachments[1];
        self::assertFalse($svgAtt->isSafeInlineImage);
        self::assertStringNotContainsString('..', $svgAtt->originalFilename);
        self::assertStringNotContainsString('/', $svgAtt->originalFilename);
    }

    public function testOversizedAttachmentEmitsWarningWithoutCrashing(): void
    {
        $payload = str_repeat('A', 200);
        $eml = "From: a@example.test\r\n"
            . "To: b@example.test\r\n"
            . "Subject: Big attachment\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n"
            . "--b1\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nBody text\r\n"
            . "--b1\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=\"huge.bin\"\r\n\r\n"
            . $payload . "\r\n--b1--\r\n";

        $adapter = new MimeParserAdapter(maxMessageBytes: 10000, maxAttachmentBytes: 100);
        $parsed = $adapter->parse($eml);

        self::assertSame('Body text', trim((string) $parsed->textBody));
        self::assertCount(0, $parsed->attachments);
        self::assertNotEmpty($parsed->attachmentWarnings);
        self::assertStringContainsString('huge.bin', $parsed->attachmentWarnings[0]);
    }

    public function testDetectsInlineCidImageInMultipartRelatedEvenWithAttachmentDisposition(): void
    {
        $png1x1 = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
        self::assertIsString($png1x1);

        $eml = "From: sender@example.test\r\n"
            . "To: recipient@example.test\r\n"
            . "Subject: CID disposition edge\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"mix-cid\"\r\n\r\n"
            . "--mix-cid\r\n"
            . "Content-Type: multipart/related; boundary=\"rel-cid\"\r\n\r\n"
            . "--rel-cid\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n\r\n"
            . "<p>Hi <img src=\"cid:badge-logo\"></p>\r\n"
            . "--rel-cid\r\n"
            . "Content-Type: image/png\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment; filename=\"badge.png\"\r\n"
            . "Content-ID: <badge-logo>\r\n\r\n"
            . chunk_split(base64_encode($png1x1))
            . "--rel-cid--\r\n"
            . "--mix-cid\r\n"
            . "Content-Type: image/png\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment; filename=\"standalone.png\"\r\n"
            . "Content-ID: <unused-att>\r\n\r\n"
            . chunk_split(base64_encode($png1x1))
            . "--mix-cid--\r\n";

        $parsed = (new MimeParserAdapter())->parse($eml);

        self::assertCount(2, $parsed->attachments);
        self::assertSame('badge.png', $parsed->attachments[0]->originalFilename);
        self::assertTrue($parsed->attachments[0]->isInline);
        self::assertTrue($parsed->attachments[0]->isSafeInlineImage);

        self::assertSame('standalone.png', $parsed->attachments[1]->originalFilename);
        self::assertFalse($parsed->attachments[1]->isInline);
        self::assertFalse($parsed->attachments[1]->isSafeInlineImage);
    }
}
