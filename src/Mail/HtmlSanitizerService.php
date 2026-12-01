<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\UrlAttributeSanitizer;

/**
 * Allowlist-based email HTML sanitizer that blocks scripts, forms, active tags,
 * and remote resource loading while preserving safe inline formatting and cid: images.
 */
final class HtmlSanitizerService
{
    private const MAX_HTML_INPUT_BYTES = 524288;

    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $styleTargets = [
            'a', 'b', 'blockquote', 'code', 'div', 'em', 'font',
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img',
            'li', 'ol', 'p', 'pre', 's', 'small', 'span', 'strong',
            'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'u', 'ul',
        ];

        $config = (new HtmlSanitizerConfig())
            ->withMaxInputLength(self::MAX_HTML_INPUT_BYTES)
            ->allowSafeElements()
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowMediaSchemes([])
            ->allowRelativeLinks(false)
            ->allowRelativeMedias(false)
            ->dropElement('audio')
            ->dropElement('video')
            ->dropElement('source')
            ->dropElement('canvas')
            ->dropElement('portal')
            ->dropElement('marquee')
            ->dropElement('slot')
            ->dropElement('head')
            ->dropElement('title')
            ->dropElement('style')
            ->dropElement('script')
            ->dropElement('form')
            ->dropElement('input')
            ->dropElement('button')
            ->dropElement('select')
            ->dropElement('textarea')
            ->dropElement('iframe')
            ->dropElement('object')
            ->dropElement('embed')
            ->dropElement('svg')
            ->dropElement('math')
            ->dropAttribute('background', '*')
            ->dropAttribute('srcset', '*')
            ->allowAttribute('style', $styleTargets)
            ->forceAttribute('a', 'target', '_blank')
            ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow');

        foreach ($config->getAttributeSanitizers() as $existing) {
            if ($existing instanceof UrlAttributeSanitizer) {
                $config = $config->withoutAttributeSanitizer($existing);
            }
        }

        $config = $config
            ->withAttributeSanitizer(new CidAwareUrlAttributeSanitizer(new UrlAttributeSanitizer()))
            ->withAttributeSanitizer(new SafeInlineStyleSanitizer());

        $this->sanitizer = new HtmlSanitizer($config);
    }

    /**
     * Sanitizes untrusted email HTML and indicates whether remote resources were stripped/blocked.
     *
     * @return array{html: string, remoteResourcesBlocked: bool}
     */
    public function sanitize(string $rawHtml): array
    {
        $trimmed = trim($rawHtml);
        if ($trimmed === '') {
            return ['html' => '', 'remoteResourcesBlocked' => false];
        }

        if (strlen($trimmed) > self::MAX_HTML_INPUT_BYTES) {
            $trimmed = mb_strcut($trimmed, 0, self::MAX_HTML_INPUT_BYTES, 'UTF-8');
        }

        $remoteDetected = $this->detectRemoteResourceReferences($trimmed);
        $clean = $this->sanitizer->sanitize($trimmed);

        return [
            'html' => trim($clean),
            'remoteResourcesBlocked' => $remoteDetected,
        ];
    }

    /**
     * Checks whether raw email HTML references external images, stylesheets, fonts, or CSS url().
     */
    private function detectRemoteResourceReferences(string $rawHtml): bool
    {
        if (preg_match('/<(?:img|source|video|audio|track|embed|frame|iframe|link)\b[^>]*\b(?:src|href|srcset|poster)\s*=\s*["\']?\s*(?:https?:|\/\/)/i', $rawHtml) === 1) {
            return true;
        }

        if (preg_match('/\bbackground\s*=\s*["\']?\s*(?:https?:|\/\/)/i', $rawHtml) === 1) {
            return true;
        }

        if (preg_match('/url\s*\(\s*["\']?\s*(?:https?:|\/\/)/i', $rawHtml) === 1) {
            return true;
        }

        if (preg_match('/@import\b/i', $rawHtml) === 1) {
            return true;
        }

        return false;
    }
}

/**
 * Filters inline style attributes to a strict allowlist of non-fetching visual CSS declarations.
 *
 * @internal
 */
final class SafeInlineStyleSanitizer implements AttributeSanitizerInterface
{
    private const ALLOWED_PROPERTIES = [
        'background-color' => true,
        'border' => true,
        'border-bottom' => true,
        'border-collapse' => true,
        'border-left' => true,
        'border-radius' => true,
        'border-right' => true,
        'border-top' => true,
        'color' => true,
        'display' => true,
        'font-family' => true,
        'font-size' => true,
        'font-style' => true,
        'font-weight' => true,
        'height' => true,
        'letter-spacing' => true,
        'line-height' => true,
        'margin' => true,
        'margin-bottom' => true,
        'margin-left' => true,
        'margin-right' => true,
        'margin-top' => true,
        'max-width' => true,
        'min-width' => true,
        'padding' => true,
        'padding-bottom' => true,
        'padding-left' => true,
        'padding-right' => true,
        'padding-top' => true,
        'text-align' => true,
        'text-decoration' => true,
        'vertical-align' => true,
        'white-space' => true,
        'width' => true,
    ];

    public function getSupportedElements(): ?array
    {
        return null;
    }

    public function getSupportedAttributes(): ?array
    {
        return ['style'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if (strtolower($attribute) !== 'style') {
            return $value;
        }

        // Reject CSS backslash escapes globally; filter dangerous functions per declaration below
        if (str_contains($value, '\\')) {
            return null;
        }

        $safeDeclarations = [];
        foreach (explode(';', $value) as $declaration) {
            $colon = strpos($declaration, ':');
            if ($colon === false) {
                continue;
            }

            $prop = strtolower(trim(substr($declaration, 0, $colon)));
            $val = trim(substr($declaration, $colon + 1));

            if (!isset(self::ALLOWED_PROPERTIES[$prop]) || $val === '') {
                continue;
            }
            if (preg_match('/url\s*\(|expression\s*\(|@import|javascript:|vbscript:|behavior\s*:|-moz-binding/i', $val) === 1) {
                continue;
            }

            // Allow only benign value tokens (colors, lengths, keywords, safe font names)
            if (preg_match('/^[#a-zA-Z0-9\s.,%()-]+$/', $val) !== 1) {
                continue;
            }
            if (preg_match('/[()]/', $val) === 1 && preg_match('/^(?:rgb|rgba)\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)$/i', $val) !== 1) {
                continue;
            }
            if ($prop === 'display' && !in_array(strtolower($val), ['block', 'inline', 'inline-block', 'table', 'table-row', 'table-cell', 'none'], true)) {
                continue;
            }

            $safeDeclarations[] = $prop . ': ' . $val;
        }

        return $safeDeclarations === [] ? null : implode('; ', $safeDeclarations);
    }
}

/**
 * Allows strictly validated cid: references on <img> elements while delegating
 * all other URL checks to Symfony's UrlAttributeSanitizer.
 *
 * @internal
 */
final class CidAwareUrlAttributeSanitizer implements AttributeSanitizerInterface
{
    public function __construct(private readonly UrlAttributeSanitizer $delegate)
    {
    }

    public function getSupportedElements(): ?array
    {
        return $this->delegate->getSupportedElements();
    }

    public function getSupportedAttributes(): ?array
    {
        return $this->delegate->getSupportedAttributes();
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if ($element === 'img' && $attribute === 'src') {
            $trimmed = trim($value);
            if (preg_match('/^cid:([a-zA-Z0-9._@+-]{1,255})$/i', $trimmed, $m) === 1) {
                return 'cid:' . $m[1];
            }
            return null;
        }

        return $this->delegate->sanitizeAttribute($element, $attribute, $value, $config);
    }
}
