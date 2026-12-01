<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Mail\HtmlSanitizerService;
use LunvexMail\Mail\MimeParserAdapter;
use PHPUnit\Framework\TestCase;

final class SecurityAndSanitizerEdgeTest extends TestCase
{
    public function testSanitizerBlocksDangerousAttributesCssAndProtocols(): void
    {
        $sanitizer = new HtmlSanitizerService();

        $payload = <<<'HTML'
        <svg onload="alert(1)"><circle cx="10" cy="10" r="5"/></svg>
        <iframe src="https://evil.example/frame"></iframe>
        <table background="https://evil.example/bg.png">
            <tr>
                <td style="color: #111111; behavior: url(#default#VML); width: 200px;">Cell</td>
            </tr>
        </table>
        <img srcset="https://evil.example/2x.png 2x" src="javascript:alert(1)">
        <a href="data:text/html,<script>alert(1)</script>">DataLink</a>
        HTML;

        $res = $sanitizer->sanitize($payload);
        $clean = $res['html'];

        self::assertTrue($res['remoteResourcesBlocked']);
        self::assertStringNotContainsString('<svg', $clean);
        self::assertStringNotContainsString('<iframe', $clean);
        self::assertStringNotContainsString('background=', $clean);
        self::assertStringNotContainsString('behavior', $clean);
        self::assertStringNotContainsString('srcset', $clean);
        self::assertStringNotContainsString('javascript:', $clean);
        self::assertStringNotContainsString('data:text/html', $clean);
        self::assertStringContainsString('color: #111111', $clean);
    }

    public function testMalformedMimeMessageDoesNotCrashParser(): void
    {
        $malformed = "From: Broken <broken@example.test>\r\n"
            . "Subject: =?UNKNOWN-CHARSET?B?brokenbase64===?=\r\n"
            . "Content-Type: multipart/mixed; boundary=\"unclosed\"\r\n\r\n"
            . "--unclosed\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
            . "Fallback body content\r\n";

        $parser = new MimeParserAdapter();
        $parsed = $parser->parse($malformed);

        self::assertSame('broken@example.test', $parsed->senderAddress);
        self::assertStringContainsString('Fallback body content', (string) $parsed->textBody);
    }
}
