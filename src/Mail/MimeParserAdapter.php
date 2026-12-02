<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

use DateTimeZone;
use finfo;
use InvalidArgumentException;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\Header\DateHeader;
use ZBateson\MailMimeParser\MailMimeParser;
use ZBateson\MailMimeParser\Message\IMessagePart;
use ZBateson\MailMimeParser\Message\IMimePart;

/**
 * Adapter around zbateson/mail-mime-parser enforcing size, MIME depth, part count,
 * UTF-8 sanitization, and safe attachment handling.
 */
final class MimeParserAdapter
{
    private const SAFE_INLINE_IMAGE_MIMES = [
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/webp',
    ];

    private const DANGEROUS_MIMES = [
        'application/x-dosexec',
        'application/x-msdownload',
        'application/x-executable',
        'application/x-sh',
        'application/javascript',
        'text/javascript',
        'application/vnd.microsoft.portable-executable',
    ];

    /**
     * @param list<string> $allowedExtensions
     * @param list<string> $deniedExtensions
     */
    public function __construct(
        private readonly int $maxMessageBytes = 10_485_760,
        private readonly int $maxAttachmentBytes = 2_097_152,
        private readonly int $maxAttachmentsPerMessage = 20,
        private readonly int $maxMimeParts = 100,
        private readonly int $maxMimeDepth = 12,
        private readonly string $attachmentMode = 'allow_safe',
        private readonly array $allowedExtensions = [],
        private readonly array $deniedExtensions = [],
    ) {
    }

    public function parse(string $rawEml): ParsedMessage
    {
        if (strlen($rawEml) > $this->maxMessageBytes) {
            throw new InvalidArgumentException(
                sprintf('Message size %d bytes exceeds limit of %d bytes.', strlen($rawEml), $this->maxMessageBytes)
            );
        }

        $parser = new MailMimeParser();
        $message = $parser->parse($rawEml, false);
        $warnings = [];

        $partCount = $message->getPartCount();
        if ($partCount > $this->maxMimeParts) {
            $warnings[] = sprintf('MIME part count (%d) exceeded limit (%d); extra parts may be skipped.', $partCount, $this->maxMimeParts);
        }

        $depth = $this->computeDepth($message, 1);
        if ($depth > $this->maxMimeDepth) {
            $warnings[] = sprintf('MIME nesting depth (%d) exceeded limit (%d).', $depth, $this->maxMimeDepth);
        }

        [$senderAddress, $senderName] = $this->extractSender($message->getHeader('From'));
        $subject = $this->cleanUtf8((string) ($message->getSubject() ?? ''));
        $messageId = $message->getMessageId();
        if ($messageId !== null) {
            $messageId = mb_substr($this->cleanUtf8(trim($messageId)), 0, 512);
        }

        $headerTo = $this->formatAddressHeader($message->getHeader('To'));
        $headerCc = $this->formatAddressHeader($message->getHeader('Cc'));

        $sentAtUtc = null;
        $dateHeader = $message->getHeader('Date');
        if ($dateHeader instanceof DateHeader) {
            $dt = $dateHeader->getDateTimeImmutable();
            if ($dt !== null) {
                $sentAtUtc = $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }

        $textBody = $this->extractCombinedBody($message, true);
        $htmlBody = $this->extractCombinedBody($message, false);

        $rawHeaders = $this->extractRawHeaderBlock($rawEml);
        $snippet = $this->buildSnippet($textBody, $htmlBody);

        $attachments = [];
        $finfo = new finfo(FILEINFO_MIME_TYPE);

        $processedCount = 0;
        foreach ($message->getAllAttachmentParts() as $part) {
            if ($processedCount >= $this->maxMimeParts) {
                $warnings[] = 'MIME part limit reached while reading attachments.';
                break;
            }
            $processedCount++;

            if ($this->getPartDepth($part) > $this->maxMimeDepth) {
                $warnings[] = 'Skipped attachment exceeding maximum MIME nesting depth.';
                continue;
            }

            if (count($attachments) >= $this->maxAttachmentsPerMessage) {
                $warnings[] = sprintf(
                    'Attachment limit (%d) reached; remaining attachments were skipped.',
                    $this->maxAttachmentsPerMessage
                );
                break;
            }

            $rawFilename = $part->getFilename();
            $filename = $this->sanitizeFilename($rawFilename, $part->getContentType('application/octet-stream'), count($attachments) + 1);

            $stream = $part->getBinaryContentStream();
            if ($stream === null) {
                continue;
            }

            $bytes = $this->readBoundedStream($stream, $this->maxAttachmentBytes + 1);
            $actualSize = strlen($bytes);
            if ($actualSize > $this->maxAttachmentBytes) {
                $warnings[] = sprintf(
                    'Skipped attachment "%s" because it exceeds the %d-byte limit.',
                    $filename,
                    $this->maxAttachmentBytes
                );
                continue;
            }

            $detectedMime = $actualSize > 0 ? ($finfo->buffer($bytes) ?: 'application/octet-stream') : 'application/octet-stream';
            $detectedMime = strtolower(trim(explode(';', $detectedMime)[0]));
            if ($detectedMime === 'application/octet-stream') {
                $declaredMime = strtolower(trim(explode(';', $part->getContentType('application/octet-stream'))[0]));
                if ($declaredMime === 'text/plain' || $declaredMime === 'text/csv') {
                    $detectedMime = $declaredMime;
                }
            }

            $policyReason = $this->checkAttachmentPolicy($filename, $detectedMime);
            if ($policyReason !== null) {
                $warnings[] = $policyReason;
                continue;
            }

            $contentId = $part->getContentId();
            if ($contentId !== null) {
                $contentId = trim($contentId, "<> \t\r\n");
                if ($contentId === '') {
                    $contentId = null;
                }
            }

            $rawDisposition = $part->getContentDisposition(null);
            $disposition = $rawDisposition !== null ? strtolower(trim($rawDisposition)) : null;
            $parentType = strtolower(trim(explode(';', (string) ($part->getParent()?->getContentType('') ?? ''))[0]));
            $referencedInHtml = $contentId !== null
                && $htmlBody !== null
                && stripos($htmlBody, 'cid:' . $contentId) !== false;
            $isInline = $disposition === 'inline'
                || ($contentId !== null && ($disposition === null || $parentType === 'multipart/related' || $referencedInHtml));
            $isSafeInlineImage = $isInline && in_array($detectedMime, self::SAFE_INLINE_IMAGE_MIMES, true);

            $attachments[] = new ParsedAttachment(
                originalFilename: $filename,
                mimeType: $detectedMime,
                sizeBytes: $actualSize,
                sha256: hash('sha256', $bytes),
                contentId: $contentId,
                isInline: $isInline,
                isSafeInlineImage: $isSafeInlineImage,
                bytes: $bytes,
            );
        }

        return new ParsedMessage(
            messageIdHeader: $messageId,
            senderAddress: $senderAddress,
            senderName: $senderName,
            headerTo: $headerTo,
            headerCc: $headerCc,
            subject: mb_substr($subject, 0, 998),
            snippet: $snippet,
            textBody: $textBody,
            rawHtmlBody: $htmlBody,
            rawHeaders: $rawHeaders,
            sentAtUtc: $sentAtUtc,
            attachments: $attachments,
            attachmentWarnings: array_values(array_unique($warnings)),
        );
    }

    private function extractCombinedBody(\ZBateson\MailMimeParser\IMessage $message, bool $plain): ?string
    {
        $count = $plain ? $message->getTextPartCount() : $message->getHtmlPartCount();
        if ($count === 0) {
            return null;
        }

        $chunks = [];
        for ($i = 0; $i < $count && $i < $this->maxMimeParts; $i++) {
            $part = $plain ? $message->getTextPart($i) : $message->getHtmlPart($i);
            if ($part === null || $this->getPartDepth($part) > $this->maxMimeDepth) {
                continue;
            }
            $content = $plain ? $message->getTextContent($i) : $message->getHtmlContent($i);
            if ($content !== null && trim($content) !== '') {
                $chunks[] = $this->cleanUtf8($content);
            }
        }

        if ($chunks === []) {
            return null;
        }

        return implode($plain ? "\n\n" : "\n", $chunks);
    }

    private function checkAttachmentPolicy(string $filename, string $detectedMime): ?string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($this->attachmentMode === 'block_all') {
            return sprintf('Blocked attachment "%s" by mail policy (attachments disabled).', $filename);
        }

        if ($this->attachmentMode === 'allowlist') {
            if ($ext === '' || !in_array($ext, $this->allowedExtensions, true)) {
                return sprintf('Blocked attachment "%s" because extension ".%s" is not in the mail allowlist.', $filename, $ext !== '' ? $ext : 'none');
            }
            if (in_array($detectedMime, self::DANGEROUS_MIMES, true)) {
                return sprintf('Blocked attachment "%s" due to dangerous executable content type (%s).', $filename, $detectedMime);
            }
            return null;
        }

        if ($this->attachmentMode === 'denylist' || $this->attachmentMode === 'allow_safe') {
            if ($ext !== '' && in_array($ext, $this->deniedExtensions, true)) {
                return sprintf('Blocked attachment "%s" by mail policy (denied extension ".%s").', $filename, $ext);
            }
            if (in_array($detectedMime, self::DANGEROUS_MIMES, true)) {
                return sprintf('Blocked attachment "%s" due to dangerous executable content type (%s).', $filename, $detectedMime);
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function extractSender(mixed $header): array
    {
        if ($header instanceof AddressHeader) {
            $addresses = $header->getAddresses();
            if ($addresses !== []) {
                $first = $addresses[0];
                $email = mb_substr($this->cleanUtf8(strtolower(trim($first->getEmail()))), 0, 320);
                $name = mb_substr($this->cleanUtf8(trim((string) $first->getName())), 0, 255);
                return [$email, $name];
            }
            $raw = $this->cleanUtf8(trim((string) $header->getValue()));
            return [mb_substr($raw, 0, 320), ''];
        }

        return ['', ''];
    }

    private function formatAddressHeader(mixed $header): ?string
    {
        if (!$header instanceof AddressHeader) {
            return null;
        }
        $items = [];
        foreach ($header->getAddresses() as $addr) {
            $email = $this->cleanUtf8(trim($addr->getEmail()));
            $name = $this->cleanUtf8(trim((string) $addr->getName()));
            if ($email === '') {
                continue;
            }
            $items[] = $name !== '' ? sprintf('%s <%s>', $name, $email) : $email;
        }

        if ($items === []) {
            $raw = $this->cleanUtf8(trim((string) $header->getValue()));
            return $raw !== '' ? $raw : null;
        }

        return implode(', ', $items);
    }

    private function extractRawHeaderBlock(string $rawEml): string
    {
        $pos = strpos($rawEml, "\r\n\r\n");
        if ($pos === false) {
            $pos = strpos($rawEml, "\n\n");
        }
        $block = $pos !== false ? substr($rawEml, 0, $pos) : substr($rawEml, 0, 32768);
        $block = mb_strcut($block, 0, 65536, 'UTF-8');

        return $this->cleanUtf8($block);
    }

    private function buildSnippet(?string $textBody, ?string $htmlBody): string
    {
        $source = $textBody;
        if ($source === null || trim($source) === '') {
            $source = $htmlBody !== null ? html_entity_decode(strip_tags($htmlBody), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        }

        $collapsed = trim(preg_replace('/\s+/u', ' ', $source) ?? '');
        return mb_substr($collapsed, 0, 240);
    }

    private function sanitizeFilename(?string $rawName, string $fallbackMime, int $index): string
    {
        $name = $this->cleanUtf8((string) ($rawName ?? ''));
        $name = str_replace("\0", '', $name);
        $name = basename(str_replace('\\', '/', $name));
        $name = str_replace(['..', '/', '\\'], '_', $name);
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';
        $name = trim($name, ". \t");

        if ($name === '' || $name === '.' || $name === '..') {
            $ext = match (strtolower(explode(';', $fallbackMime)[0])) {
                'image/png' => 'png',
                'image/jpeg' => 'jpg',
                'image/gif' => 'gif',
                'image/webp' => 'webp',
                'application/pdf' => 'pdf',
                'text/plain' => 'txt',
                default => 'bin',
            };
            return sprintf('attachment-%d.%s', $index, $ext);
        }

        if (mb_strlen($name) > 180) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $stem = pathinfo($name, PATHINFO_FILENAME);
            $suffix = $ext !== '' ? '.' . mb_substr($ext, 0, 16) : '';
            $name = mb_substr($stem, 0, 180 - mb_strlen($suffix)) . $suffix;
        }

        return $name;
    }

    private function readBoundedStream(\Psr\Http\Message\StreamInterface $stream, int $maxBytes): string
    {
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $buffer = '';
        while (!$stream->eof() && strlen($buffer) < $maxBytes) {
            $chunk = $stream->read(min(65536, $maxBytes - strlen($buffer)));
            if ($chunk === '') {
                break;
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    private function computeDepth(IMimePart $part, int $currentDepth): int
    {
        if ($currentDepth > $this->maxMimeDepth + 1) {
            return $currentDepth;
        }
        $max = $currentDepth;
        foreach ($part->getChildParts() as $child) {
            $max = max($max, $this->computeDepth($child, $currentDepth + 1));
        }
        return $max;
    }

    private function getPartDepth(IMessagePart $part): int
    {
        $depth = 1;
        $cursor = $part->getParent();
        while ($cursor !== null && $depth <= $this->maxMimeDepth + 2) {
            $depth++;
            $cursor = $cursor->getParent();
        }
        return $depth;
    }

    private function cleanUtf8(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $value = str_replace("\0", '', $value);
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }
        $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
        return $converted !== false ? $converted : mb_convert_encoding($value, 'UTF-8', 'UTF-8');
    }
}
