<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

use Throwable;

/**
 * Hardened RFC 2033 LMTP protocol session handler for Postfix -> Ingest isolation.
 * Guarantees dot-unstuffing only at line boundaries, strict <CRLF>.<CRLF> termination,
 * bounded memory reads, zero commits on truncated connections, and idempotent per-recipient replies.
 */
final class LmtpSessionHandler
{
    private const MAX_LINE_BYTES = 65536;
    private const MAX_COMMAND_BYTES = 4096;
    private const MAX_RECIPIENTS = 50;
    private const MAX_ERRORS = 10;

    /** @var \Closure(string, string, string): array{status: string, messageId: int|null, reason: string} */
    private readonly \Closure $deliverFn;

    /** @var null|(\Closure(): int) */
    private readonly ?\Closure $maxBytesProvider;

    /** @var null|(\Closure(string): void) */
    private readonly ?\Closure $logger;

    /**
     * @param callable(string, string, string): array{status: string, messageId: int|null, reason: string} $deliverFn
     * @param null|callable(): int $maxBytesProvider
     * @param null|callable(string): void $logger
     */
    public function __construct(
        callable $deliverFn,
        private readonly int $defaultMaxMessageBytes = 10_485_760,
        private readonly string $serverHostname = 'lunvex-ingest',
        ?callable $maxBytesProvider = null,
        ?callable $logger = null,
    ) {
        $this->deliverFn = \Closure::fromCallable($deliverFn);
        $this->maxBytesProvider = $maxBytesProvider !== null ? \Closure::fromCallable($maxBytesProvider) : null;
        $this->logger = $logger !== null ? \Closure::fromCallable($logger) : null;
    }

    /**
     * Processes one LMTP client stream until QUIT, client disconnect, timeout, or error limit.
     *
     * @param resource $in
     * @param resource $out
     */
    public function handle($in, $out): void
    {
        $maxBytes = $this->currentMaxMessageBytes();
        $this->writeLine($out, sprintf('220 %s Lunvex LMTP service ready', $this->serverHostname));

        $greeted = false;
        $sender = null;
        /** @var list<string> $recipients */
        $recipients = [];
        $errorCount = 0;

        while (!feof($in)) {
            $rawCmd = $this->readLine($in, self::MAX_COMMAND_BYTES, $timedOut, $tooLong);
            if ($timedOut) {
                $this->writeLine($out, '421 4.4.2 Connection timed out waiting for command');
                return;
            }
            if ($rawCmd === null) {
                return;
            }
            if ($tooLong) {
                $errorCount++;
                $this->writeLine($out, '500 5.5.2 Command line too long');
                if ($errorCount >= self::MAX_ERRORS) {
                    $this->writeLine($out, '421 4.7.0 Too many protocol errors');
                    return;
                }
                continue;
            }

            $line = rtrim($rawCmd, "\r\n");
            if ($line === '') {
                continue;
            }

            $upper = strtoupper($line);
            $verb = strtoupper(strtok($line, " \t") ?: '');

            if ($verb === 'QUIT') {
                $this->writeLine($out, sprintf('221 2.0.0 %s closing connection', $this->serverHostname));
                return;
            }

            if ($verb === 'NOOP') {
                $this->writeLine($out, '250 2.0.0 Ok');
                continue;
            }

            if ($verb === 'RSET') {
                $sender = null;
                $recipients = [];
                $this->writeLine($out, '250 2.0.0 Ok');
                continue;
            }

            if ($verb === 'LHLO') {
                $arg = trim(substr($line, 4));
                if ($arg === '') {
                    $errorCount++;
                    $this->writeLine($out, '501 5.5.4 Syntax: LHLO hostname');
                } else {
                    $greeted = true;
                    $sender = null;
                    $recipients = [];
                    $maxBytes = $this->currentMaxMessageBytes();
                    $this->writeLine($out, sprintf('250-%s', $this->serverHostname));
                    $this->writeLine($out, '250-8BITMIME');
                    $this->writeLine($out, '250-PIPELINING');
                    $this->writeLine($out, '250-ENHANCEDSTATUSCODES');
                    $this->writeLine($out, sprintf('250 SIZE %d', $maxBytes));
                }
            } elseif ($verb === 'EHLO' || $verb === 'HELO') {
                $errorCount++;
                $this->writeLine($out, '500 5.5.1 Unknown command (LMTP requires LHLO)');
            } elseif (str_starts_with($upper, 'MAIL FROM:')) {
                if (!$greeted) {
                    $errorCount++;
                    $this->writeLine($out, '503 5.5.1 Send LHLO first');
                } elseif ($sender !== null) {
                    $errorCount++;
                    $this->writeLine($out, '503 5.5.1 Nested MAIL command');
                } else {
                    $parsedMail = $this->parseAddressCommand(substr($line, 10), true);
                    if ($parsedMail === null) {
                        $errorCount++;
                        $this->writeLine($out, '501 5.5.4 Syntax: MAIL FROM:<address>');
                    } else {
                        $maxBytes = $this->currentMaxMessageBytes();
                        $declaredSize = $parsedMail['size'];
                        if ($declaredSize !== null && $declaredSize > $maxBytes) {
                            $this->writeLine($out, sprintf('552 5.3.4 Message size exceeds fixed maximum message size (%d bytes)', $maxBytes));
                        } else {
                            $sender = $parsedMail['address'];
                            $recipients = [];
                            $this->writeLine($out, '250 2.1.0 Ok');
                        }
                    }
                }
            } elseif (str_starts_with($upper, 'RCPT TO:')) {
                if (!$greeted || $sender === null) {
                    $errorCount++;
                    $this->writeLine($out, '503 5.5.1 Need MAIL FROM first');
                } elseif (count($recipients) >= self::MAX_RECIPIENTS) {
                    $errorCount++;
                    $this->writeLine($out, '452 4.5.3 Too many recipients');
                } else {
                    $parsedRcpt = $this->parseAddressCommand(substr($line, 8), false);
                    if ($parsedRcpt === null || $parsedRcpt['address'] === '') {
                        $errorCount++;
                        $this->writeLine($out, '501 5.1.3 Syntax: RCPT TO:<address>');
                    } else {
                        $recipients[] = $parsedRcpt['address'];
                        $this->writeLine($out, '250 2.1.5 Ok');
                    }
                }
            } elseif ($verb === 'DATA' && trim(substr($line, 4)) === '') {
                if (!$greeted || $sender === null || $recipients === []) {
                    $errorCount++;
                    $this->writeLine($out, '503 5.5.1 Need MAIL FROM and RCPT TO before DATA');
                } else {
                    $this->writeLine($out, '354 Start mail input; end with <CRLF>.<CRLF>');
                    $maxBytes = $this->currentMaxMessageBytes();
                    $dataResult = $this->readDataBlock($in, $maxBytes);
                    if ($dataResult['timedOut']) {
                        $this->writeLine($out, '421 4.4.2 Read timeout during message data');
                        return;
                    }
                    if (!$dataResult['terminated']) {
                        // Incomplete stream (client dropped connection before <CRLF>.<CRLF>): abort without committing.
                        $this->log('LMTP DATA aborted before end-of-data marker.');
                        return;
                    }

                    $txRecipients = $recipients;
                    $txSender = $sender;
                    $sender = null;
                    $recipients = [];

                    if ($dataResult['oversized']) {
                        foreach ($txRecipients as $_) {
                            $this->writeLine($out, sprintf('552 5.3.4 Message size exceeds fixed maximum message size (%d bytes)', $maxBytes));
                        }
                    } elseif ($dataResult['rawEml'] === '') {
                        foreach ($txRecipients as $_) {
                            $this->writeLine($out, '550 5.6.0 Empty message payload');
                        }
                    } else {
                        foreach ($txRecipients as $rcpt) {
                            $this->deliverForRecipient($out, $rcpt, $txSender, $dataResult['rawEml']);
                        }
                    }
                    continue;
                }
            } else {
                $errorCount++;
                $this->writeLine($out, '502 5.5.2 Command not recognized or not implemented');
            }

            if ($errorCount >= self::MAX_ERRORS) {
                $this->writeLine($out, '421 4.7.0 Too many protocol errors');
                return;
            }
        }
    }

    private function deliverForRecipient($out, string $recipient, string $sender, string $rawEml): void
    {
        try {
            $result = ($this->deliverFn)($recipient, $sender, $rawEml);
            $status = (string) ($result['status'] ?? '');
            $reason = $this->sanitizeReplyText((string) ($result['reason'] ?? ''));

            switch ($status) {
                case DeliveryService::STATUS_DELIVERED:
                case DeliveryService::STATUS_DUPLICATE:
                    $this->writeLine($out, sprintf('250 2.0.0 Ok (%s)', $status));
                    return;

                case DeliveryService::STATUS_REJECTED_RECIPIENT:
                case DeliveryService::STATUS_REJECTED_INVALID:
                    $this->writeLine($out, '550 5.1.1 ' . ($reason !== '' ? $reason : 'Recipient rejected'));
                    return;

                case DeliveryService::STATUS_REJECTED_SPAM:
                    $this->writeLine($out, '550 5.7.1 ' . ($reason !== '' ? $reason : 'Message rejected by spam policy'));
                    return;

                case DeliveryService::STATUS_QUOTA_EXCEEDED:
                    $this->writeLine($out, '451 4.3.0 ' . ($reason !== '' ? $reason : 'Temporary storage or quota limit; deferred'));
                    return;

                default:
                    $this->writeLine($out, '451 4.3.0 Temporary delivery error');
                    return;
            }
        } catch (Throwable $e) {
            $this->log(sprintf('[lunvex-lmtp] TEMPFAIL recipient=%s err=%s', strtolower($recipient), $e->getMessage()));
            $this->writeLine($out, '451 4.3.0 Temporary local delivery failure');
        }
    }

    /**
     * Reads raw DATA stream until lone "." line, performing RFC 5321 dot-unstuffing strictly at line boundaries.
     *
     * @param resource $in
     * @return array{terminated: bool, timedOut: bool, oversized: bool, rawEml: string}
     */
    private function readDataBlock($in, int $maxBytes): array
    {
        $rawCeiling = ($maxBytes * 2) + 65536;
        $rawReadTotal = 0;
        $buffer = '';
        $oversized = false;
        $atLineStart = true;

        while (!feof($in)) {
            $chunk = @fgets($in, self::MAX_LINE_BYTES);
            $meta = stream_get_meta_data($in);
            if (!empty($meta['timed_out'])) {
                return ['terminated' => false, 'timedOut' => true, 'oversized' => $oversized, 'rawEml' => ''];
            }
            if ($chunk === false) {
                return ['terminated' => false, 'timedOut' => false, 'oversized' => $oversized, 'rawEml' => ''];
            }

            $rawReadTotal += strlen($chunk);
            if ($rawReadTotal > $rawCeiling) {
                return ['terminated' => false, 'timedOut' => false, 'oversized' => true, 'rawEml' => ''];
            }

            $endsWithNewline = str_ends_with($chunk, "\n");
            if ($atLineStart && ($chunk === ".\r\n" || $chunk === ".\n" || $chunk === '.')) {
                return [
                    'terminated' => true,
                    'timedOut' => false,
                    'oversized' => $oversized,
                    'rawEml' => $oversized ? '' : $buffer,
                ];
            }

            if ($atLineStart && str_starts_with($chunk, '..')) {
                $chunk = substr($chunk, 1);
            }

            $atLineStart = $endsWithNewline;

            if (!$oversized) {
                if ((strlen($buffer) + strlen($chunk)) > $maxBytes) {
                    $oversized = true;
                    $buffer = '';
                } else {
                    $buffer .= $chunk;
                }
            }
        }

        return ['terminated' => false, 'timedOut' => false, 'oversized' => $oversized, 'rawEml' => ''];
    }

    /**
     * Reads one command line up to $maxLen bytes without unbounded memory growth.
     *
     * @param resource $in
     */
    private function readLine($in, int $maxLen, ?bool &$timedOut = false, ?bool &$tooLong = false): ?string
    {
        $timedOut = false;
        $tooLong = false;
        $chunk = @fgets($in, $maxLen + 1);
        $meta = stream_get_meta_data($in);
        if (!empty($meta['timed_out'])) {
            $timedOut = true;
            return null;
        }
        if ($chunk === false) {
            return null;
        }
        if (strlen($chunk) >= $maxLen && !str_ends_with($chunk, "\n")) {
            $tooLong = true;
            while (!feof($in)) {
                $drain = @fgets($in, self::MAX_LINE_BYTES);
                $drainMeta = stream_get_meta_data($in);
                if (!empty($drainMeta['timed_out'])) {
                    $timedOut = true;
                    return null;
                }
                if ($drain === false || str_ends_with($drain, "\n")) {
                    break;
                }
            }
            return '';
        }
        return $chunk;
    }

    /**
     * @return array{address: string, size: ?int}|null
     */
    private function parseAddressCommand(string $rest, bool $allowEmpty): ?array
    {
        $trimmed = trim($rest);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, '<')) {
            $closePos = strpos($trimmed, '>');
            if ($closePos === false) {
                return null;
            }
            $address = trim(substr($trimmed, 1, $closePos - 1));
            $paramsRaw = trim(substr($trimmed, $closePos + 1));
        } else {
            $parts = preg_split('/\s+/', $trimmed, 2) ?: [];
            $address = trim((string) ($parts[0] ?? ''));
            $paramsRaw = trim((string) ($parts[1] ?? ''));
        }

        if ($address === '' && !$allowEmpty) {
            return null;
        }

        $declaredSize = null;
        if ($paramsRaw !== '') {
            foreach (preg_split('/\s+/', $paramsRaw) ?: [] as $param) {
                if (preg_match('/^SIZE=(\d+)$/i', $param, $m) === 1) {
                    $declaredSize = (int) $m[1];
                }
            }
        }

        return ['address' => $address, 'size' => $declaredSize];
    }

    private function currentMaxMessageBytes(): int
    {
        if ($this->maxBytesProvider !== null) {
            try {
                $val = ($this->maxBytesProvider)();
                if ($val > 0) {
                    return $val;
                }
            } catch (Throwable) {
                // Keep configured fallback if DB is temporarily down so LHLO/SIZE still responds cleanly
            }
        }
        return max(1024, $this->defaultMaxMessageBytes);
    }

    private function sanitizeReplyText(string $text): string
    {
        $clean = preg_replace('/[\r\n\x00-\x1f]+/', ' ', $text) ?? '';
        return mb_substr(trim($clean), 0, 200);
    }

    /**
     * @param resource $out
     */
    private function writeLine($out, string $line): void
    {
        @fwrite($out, $line . "\r\n");
        @fflush($out);
    }

    private function log(string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($message);
        }
    }
}
