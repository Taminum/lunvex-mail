<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Mail\DeliveryService;
use LunvexMail\Mail\LmtpSessionHandler;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LmtpSessionHandlerUnitTest extends TestCase
{
    /**
     * @param callable(string, string, string): array{status: string, messageId: int|null, reason: string} $deliverFn
     * @return list<string>
     */
    private function runTranscript(string $input, callable $deliverFn, int $maxBytes = 1048576): array
    {
        $in = fopen('php://temp', 'r+');
        $out = fopen('php://temp', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);

        fwrite($in, $input);
        rewind($in);

        $handler = new LmtpSessionHandler($deliverFn, $maxBytes, 'ingest.test');
        $handler->handle($in, $out);

        rewind($out);
        $rawOut = stream_get_contents($out);
        fclose($in);
        fclose($out);

        $lines = preg_split('/\r\n/', rtrim((string) $rawOut, "\r\n")) ?: [];
        return array_values(array_filter($lines, static fn (string $l): bool => $l !== ''));
    }

    public function testLhloRejectsEhloAndPreservesDotStuffingAcrossLongLines(): void
    {
        $delivered = [];
        $longPrefix = str_repeat('A', 65540);
        // Line starting with '..dot' must unstuff to '.dot'; chunk >64KB with a dot at chunk boundary must remain intact.
        $transcript = implode("\r\n", [
            'EHLO mail.example.test',
            'LHLO mail.example.test',
            'MAIL FROM:<> SIZE=120',
            'RCPT TO:<user1@example.test>',
            'RCPT TO:<bad@example.test>',
            'RCPT TO:<dup@example.test>',
            'RCPT TO:<tempfail@example.test>',
            'RCPT TO:<spam@example.test>',
            'DATA',
            'Subject: LMTP dot test',
            '',
            '..leading dot line',
            '...',
            $longPrefix . '.keepdot',
            '.',
            'QUIT',
            '',
        ]);

        $replies = $this->runTranscript($transcript, static function (string $rcpt, string $sender, string $rawEml) use (&$delivered): array {
            $delivered[] = ['rcpt' => $rcpt, 'sender' => $sender, 'rawEml' => $rawEml];
            return match ($rcpt) {
                'user1@example.test' => ['status' => DeliveryService::STATUS_DELIVERED, 'messageId' => 11, 'reason' => 'ok'],
                'bad@example.test' => ['status' => DeliveryService::STATUS_REJECTED_RECIPIENT, 'messageId' => null, 'reason' => 'Unknown user'],
                'dup@example.test' => ['status' => DeliveryService::STATUS_DUPLICATE, 'messageId' => 11, 'reason' => 'Duplicate delivery'],
                'tempfail@example.test' => ['status' => DeliveryService::STATUS_QUOTA_EXCEEDED, 'messageId' => null, 'reason' => 'Quota exceeded'],
                'spam@example.test' => ['status' => DeliveryService::STATUS_REJECTED_SPAM, 'messageId' => null, 'reason' => 'Blocked rule'],
                default => ['status' => DeliveryService::STATUS_REJECTED_INVALID, 'messageId' => null, 'reason' => 'Invalid'],
            };
        });

        self::assertSame('220 ingest.test Lunvex LMTP service ready', $replies[0]);
        self::assertStringStartsWith('500 5.5.1', $replies[1]); // EHLO rejected
        self::assertSame('250-ingest.test', $replies[2]);
        self::assertStringStartsWith('250 SIZE ', $replies[6]);
        self::assertSame('250 2.1.0 Ok', $replies[7]); // MAIL FROM:<>
        self::assertCount(5, $delivered);

        $expectedBody = "Subject: LMTP dot test\r\n\r\n.leading dot line\r\n..\r\n" . $longPrefix . ".keepdot\r\n";
        self::assertSame($expectedBody, $delivered[0]['rawEml']);
        self::assertSame('', $delivered[0]['sender']);

        // Exact RFC 2033 per-recipient ordering after DATA
        $dataResults = array_slice($replies, 14, 5);
        self::assertStringStartsWith('250 2.0.0 Ok (delivered)', $dataResults[0]);
        self::assertStringStartsWith('550 5.1.1 Unknown user', $dataResults[1]);
        self::assertStringStartsWith('250 2.0.0 Ok (duplicate)', $dataResults[2]);
        self::assertStringStartsWith('451 4.3.0 Quota exceeded', $dataResults[3]);
        self::assertStringStartsWith('550 5.7.1 Blocked rule', $dataResults[4]);
        self::assertSame('221 2.0.0 ingest.test closing connection', $replies[19]);
    }

    public function testAbortedDataStreamBeforeDotTerminatorNeverCommits(): void
    {
        $calls = 0;
        $truncated = implode("\r\n", [
            'LHLO mail.example.test',
            'MAIL FROM:<sender@example.test>',
            'RCPT TO:<user@example.test>',
            'DATA',
            'Subject: Truncated',
            '',
            'partial body without terminator',
        ]);

        $replies = $this->runTranscript($truncated, static function () use (&$calls): array {
            $calls++;
            return ['status' => DeliveryService::STATUS_DELIVERED, 'messageId' => 1, 'reason' => 'ok'];
        });

        self::assertSame(0, $calls);
        self::assertSame('354 Start mail input; end with <CRLF>.<CRLF>', $replies[count($replies) - 1]);
    }

    public function testOversizedDeclaredAndActualPayloadsReturn552WithoutCommit(): void
    {
        $calls = 0;
        $payload = str_repeat('X', 3000);
        $transcript = implode("\r\n", [
            'LHLO mail.example.test',
            'MAIL FROM:<sender@example.test> SIZE=5000',
            'RSET',
            'MAIL FROM:<sender@example.test>',
            'RCPT TO:<user@example.test>',
            'DATA',
            'Subject: Huge',
            '',
            $payload,
            '.',
            'QUIT',
            '',
        ]);

        $replies = $this->runTranscript($transcript, static function () use (&$calls): array {
            $calls++;
            return ['status' => DeliveryService::STATUS_DELIVERED, 'messageId' => 1, 'reason' => 'ok'];
        }, 2048);

        self::assertSame(0, $calls);
        self::assertStringStartsWith('552 5.3.4', $replies[6]);  // MAIL FROM SIZE=5000 rejected
        self::assertStringStartsWith('552 5.3.4', $replies[11]); // DATA > 2048 rejected
        self::assertSame('221 2.0.0 ingest.test closing connection', $replies[12]);
    }

    public function testDeliverExceptionMapsTo451TempFailAndRsetResetsEnvelope(): void
    {
        $transcript = implode("\r\n", [
            'LHLO mail.example.test',
            'MAIL FROM:<a@example.test>',
            'RCPT TO:<b@example.test>',
            'RSET',
            'RCPT TO:<c@example.test>',
            'MAIL FROM:<d@example.test>',
            'RCPT TO:<crash@example.test>',
            'DATA',
            'Subject: Crash',
            '',
            'hi',
            '.',
            'QUIT',
            '',
        ]);

        $replies = $this->runTranscript($transcript, static function (): array {
            throw new RuntimeException('MariaDB connection lost');
        });

        self::assertSame('250 2.0.0 Ok', $replies[8]); // RSET
        self::assertStringStartsWith('503 5.5.1', $replies[9]); // RCPT before MAIL after RSET
        self::assertStringStartsWith('451 4.3.0 Temporary local delivery failure', $replies[13]);
        self::assertSame('221 2.0.0 ingest.test closing connection', $replies[14]);
    }
}
