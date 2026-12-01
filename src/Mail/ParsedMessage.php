<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

/**
 * Immutable parsed email metadata, bodies, warnings, and attachments.
 */
final readonly class ParsedMessage
{
    /**
     * @param list<ParsedAttachment> $attachments
     * @param list<string>           $attachmentWarnings
     */
    public function __construct(
        public ?string $messageIdHeader,
        public string $senderAddress,
        public string $senderName,
        public ?string $headerTo,
        public ?string $headerCc,
        public string $subject,
        public string $snippet,
        public ?string $textBody,
        public ?string $rawHtmlBody,
        public string $rawHeaders,
        public ?string $sentAtUtc,
        public array $attachments,
        public array $attachmentWarnings,
    ) {
    }
}
