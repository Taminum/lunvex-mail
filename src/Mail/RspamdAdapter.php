<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

use LunvexMail\Config\AppConfig;

/**
 * HTTP REST adapter to a local Rspamd daemon (typically http://127.0.0.1:11333).
 * Degrades cleanly if Rspamd is absent or unreachable; extracts real SPF/DKIM/DMARC symbols when returned.
 */
final class RspamdAdapter implements RspamdAdapterInterface
{
    public function __construct(private readonly AppConfig $config)
    {
    }

    public function isConfigured(): bool
    {
        return $this->config->rspamdUrl !== null && $this->config->rspamdUrl !== '';
    }

    public function probeHealth(): array
    {
        if (!$this->isConfigured()) {
            return [
                'configured' => false,
                'status' => 'not_configured',
                'version' => null,
                'error' => null,
            ];
        }

        $base = rtrim((string) $this->config->rspamdUrl, '/');
        $res = $this->httpRequest('GET', $base . '/ping', null, []);
        if (!$res['ok']) {
            return [
                'configured' => true,
                'status' => 'degraded',
                'version' => null,
                'error' => $res['error'] ?? 'Rspamd ping failed.',
            ];
        }

        return [
            'configured' => true,
            'status' => str_contains(strtolower($res['body']), 'pong') ? 'connected' : 'degraded',
            'version' => null,
            'error' => null,
        ];
    }

    public function scanMessage(string $rawEml, string $envelopeSender, string $envelopeRecipient): array
    {
        if (!$this->isConfigured()) {
            return [
                'status' => 'not_configured',
                'score' => null,
                'threshold' => null,
                'action' => null,
                'symbols' => [],
                'authResults' => null,
                'error' => null,
            ];
        }

        $base = rtrim((string) $this->config->rspamdUrl, '/');
        $headers = [
            'Content-Type: message/rfc822',
            'Rcpt: ' . str_replace(["\r", "\n"], '', $envelopeRecipient),
        ];
        if ($envelopeSender !== '') {
            $headers[] = 'From: ' . str_replace(["\r", "\n"], '', $envelopeSender);
        }

        $res = $this->httpRequest('POST', $base . '/checkv2', $rawEml, $headers);
        if (!$res['ok']) {
            return [
                'status' => 'degraded',
                'score' => null,
                'threshold' => null,
                'action' => null,
                'symbols' => [],
                'authResults' => null,
                'error' => $res['error'] ?? 'Rspamd checkv2 failed.',
            ];
        }

        $data = json_decode($res['body'], true);
        if (!is_array($data)) {
            return [
                'status' => 'degraded',
                'score' => null,
                'threshold' => null,
                'action' => null,
                'symbols' => [],
                'authResults' => null,
                'error' => 'Invalid JSON returned by Rspamd.',
            ];
        }

        $score = isset($data['score']) && is_numeric($data['score']) ? round((float) $data['score'], 2) : null;
        $threshold = isset($data['required_score']) && is_numeric($data['required_score']) ? round((float) $data['required_score'], 2) : null;
        $action = isset($data['action']) && is_string($data['action']) ? strtolower($data['action']) : null;
        $symbolKeys = isset($data['symbols']) && is_array($data['symbols']) ? array_values(array_map('strval', array_keys($data['symbols']))) : [];

        return [
            'status' => 'ok',
            'score' => $score,
            'threshold' => $threshold,
            'action' => $action,
            'symbols' => array_slice($symbolKeys, 0, 20),
            'authResults' => $this->extractAuthTelemetryFromSymbols($symbolKeys),
            'error' => null,
        ];
    }

    /**
     * @param list<string> $symbols
     * @return array{spf: string|null, dkim: string|null, dmarc: string|null, trustedSource: string}|null
     */
    private function extractAuthTelemetryFromSymbols(array $symbols): ?array
    {
        $set = array_flip(array_map('strtoupper', $symbols));

        $spf = isset($set['R_SPF_ALLOW']) ? 'pass'
            : (isset($set['R_SPF_FAIL']) ? 'fail'
            : (isset($set['R_SPF_SOFTFAIL']) ? 'softfail'
            : (isset($set['R_SPF_NEUTRAL']) ? 'neutral' : null)));

        $dkim = isset($set['R_DKIM_ALLOW']) ? 'pass'
            : (isset($set['R_DKIM_REJECT']) || isset($set['R_DKIM_FAIL']) ? 'fail'
            : (isset($set['R_DKIM_NA']) ? 'none' : null));

        $dmarc = isset($set['DMARC_POLICY_ALLOW']) ? 'pass'
            : (isset($set['DMARC_POLICY_REJECT']) || isset($set['DMARC_POLICY_QUARANTINE']) ? 'fail'
            : (isset($set['DMARC_NA']) ? 'none' : null));

        if ($spf === null && $dkim === null && $dmarc === null) {
            return null;
        }

        return [
            'spf' => $spf,
            'dkim' => $dkim,
            'dmarc' => $dmarc,
            'trustedSource' => 'rspamd_milter',
        ];
    }

    /**
     * @param list<string> $headers
     * @return array{ok: bool, body: string, error: string|null}
     */
    private function httpRequest(string $method, string $url, ?string $payload, array $headers): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return ['ok' => false, 'body' => '', 'error' => 'Invalid Rspamd URL.'];
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return ['ok' => false, 'body' => '', 'error' => 'Unsupported Rspamd URL scheme.'];
        }
        $host = (string) $parts['host'];
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $path = (string) ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        $transport = ($scheme === 'https' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($transport, $errno, $errstr, 1.5);
        if (!is_resource($fp)) {
            return ['ok' => false, 'body' => '', 'error' => sprintf('Connection failed: %s (%d)', $errstr ?: 'unreachable', $errno)];
        }

        stream_set_timeout($fp, 2);
        $body = $payload ?? '';
        $hdrLines = [
            "{$method} {$path} HTTP/1.1",
            "Host: {$host}:{$port}",
            'Connection: close',
        ];
        if ($payload !== null) {
            $hdrLines[] = 'Content-Length: ' . strlen($body);
        }
        foreach ($headers as $h) {
            $hdrLines[] = $h;
        }

        $rawReq = implode("\r\n", $hdrLines) . "\r\n\r\n" . $body;
        fwrite($fp, $rawReq);
        $rawResp = (string) stream_get_contents($fp);
        fclose($fp);

        $split = strpos($rawResp, "\r\n\r\n");
        if ($split === false) {
            return ['ok' => false, 'body' => '', 'error' => 'Malformed response from Rspamd.'];
        }

        $head = substr($rawResp, 0, $split);
        $respBody = substr($rawResp, $split + 4);
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $head, $m) !== 1 || (int) $m[1] >= 400) {
            return ['ok' => false, 'body' => $respBody, 'error' => 'Rspamd returned non-success HTTP status.'];
        }

        return ['ok' => true, 'body' => $respBody, 'error' => null];
    }
}
