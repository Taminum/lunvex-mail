<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Mail\HtmlSanitizerService;
use PHPUnit\Framework\TestCase;

final class HtmlSanitizerServiceTest extends TestCase
{
    public function testStripsScriptsFormsRemoteImagesAndCssTrackingWhileKeepingSafeHtml(): void
    {
        $sanitizer = new HtmlSanitizerService();

        $malicious = <<<'HTML'
        <div>
            <script>alert(1)</script>
            <form action="https://evil.example/steal"><input type="password"></form>
            <p onclick="alert(2)" style="color: #0f766e; background-image: url(https://track.example/px.png);">Код подтверждения</p>
            <img src="https://track.example/open.gif" width="1" height="1" alt="tracker">
            <img src="cid:logo-123" alt="Logo" style="max-width: 120px;">
            <a href="javascript:alert(3)">Bad link</a>
            <a href="https://example.test/verify">Verify</a>
        </div>
        HTML;

        $result = $sanitizer->sanitize($malicious);
        $clean = $result['html'];

        self::assertTrue($result['remoteResourcesBlocked']);
        self::assertStringNotContainsString('<script', $clean);
        self::assertStringNotContainsString('<form', $clean);
        self::assertStringNotContainsString('onclick', $clean);
        self::assertStringNotContainsString('javascript:', $clean);
        self::assertStringNotContainsString('https://track.example/open.gif', $clean);
        self::assertStringNotContainsString('background-image', $clean);
        self::assertStringContainsString('cid:logo-123', $clean);
        self::assertStringContainsString('color: #0f766e', $clean);
        self::assertStringContainsString('rel="noopener noreferrer nofollow"', $clean);
    }

    public function testLargeHtmlEmailIsNotTruncatedAt20Kb(): void
    {
        $sanitizer = new HtmlSanitizerService();
        $longParagraph = str_repeat('<p>Safe body line with Cyrillic текст.</p>', 700); // ~31 KB

        $result = $sanitizer->sanitize($longParagraph);

        self::assertGreaterThan(25000, strlen($result['html']));
    }
}
