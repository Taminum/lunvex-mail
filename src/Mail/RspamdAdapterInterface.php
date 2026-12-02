<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

/**
 * Optional SMTP-boundary Rspamd inspection contract.
 * Never depends on Redis or trusts incoming untrusted X-Spam-* headers.
 */
interface RspamdAdapterInterface
{
    public function isConfigured(): bool;

    /**
     * Checks health/availability without throwing.
     *
     * @return array{configured: bool, status: string, version: string|null, error: string|null}
     */
    public function probeHealth(): array;

    /**
     * Scans raw message bytes via local Rspamd HTTP checkv2 when configured.
     *
     * @return array{
     *   status: string,
     *   score: float|null,
     *   threshold: float|null,
     *   action: string|null,
     *   symbols: list<string>,
     *   authResults: array{spf: string|null, dkim: string|null, dmarc: string|null, trustedSource: string}|null,
     *   error: string|null
     * }
     */
    public function scanMessage(string $rawEml, string $envelopeSender, string $envelopeRecipient): array;
}
