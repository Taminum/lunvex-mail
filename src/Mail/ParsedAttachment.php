<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

/**
 * Immutable parsed attachment payload extracted from an incoming MIME message.
 */
final readonly class ParsedAttachment
{
    public function __construct(
        public string $originalFilename,
        public string $mimeType,
        public int $sizeBytes,
        public string $sha256,
        public ?string $contentId,
        public bool $isInline,
        public bool $isSafeInlineImage,
        public string $bytes,
    ) {
    }
}
