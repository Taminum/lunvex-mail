<?php

declare(strict_types=1);

namespace LunvexMail\Domain;

use LunvexMail\Address\AddressValidator;
use LunvexMail\Config\AppConfig;
use PDO;

/**
 * Performs bounded, rate-limited, read-only MX/A/AAAA DNS diagnostics for mail domains.
 * Diagnostic results never modify operational mail_domains.status automatically.
 */
final class DnsDiagnosticService
{
    public const DEFAULT_COOLDOWN_SECONDS = 5;

    /** @var null|(\Closure(): int) */
    private ?\Closure $clock;

    /**
     * @param null|callable(): int $clock
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly AppConfig $config,
        private readonly DnsResolverInterface $resolver = new NativeDnsResolver(),
        private readonly int $cooldownSeconds = self::DEFAULT_COOLDOWN_SECONDS,
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : null;
    }

    /**
     * Runs live MX / A / AAAA checks for a domain record and persists a bounded snapshot.
     *
     * @return array<string, mixed>
     */
    public function checkDomain(int $domainId, bool $bypassRateLimit = false): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, domain, dns_last_checked_at, dns_last_status, dns_last_summary_json
             FROM mail_domains WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $domainId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new \RuntimeException('DOMAIN_NOT_FOUND');
        }

        $domain = (string) $row['domain'];
        $nowUnix = $this->nowUnix();

        if (!$bypassRateLimit && $this->cooldownSeconds > 0 && !empty($row['dns_last_checked_at'])) {
            $lastTs = strtotime((string) $row['dns_last_checked_at'] . ' UTC');
            if ($lastTs !== false && ($nowUnix - $lastTs) < $this->cooldownSeconds) {
                $existing = is_string($row['dns_last_summary_json'] ?? null)
                    ? json_decode((string) $row['dns_last_summary_json'], true)
                    : null;
                if (is_array($existing)) {
                    $existing['rateLimited'] = true;
                    $existing['retryAfterSeconds'] = max(1, $this->cooldownSeconds - ($nowUnix - $lastTs));
                    return $existing;
                }
            }
        }

        $report = $this->evaluateDnsRecords($domain, $nowUnix);
        $report['rateLimited'] = false;
        $report['retryAfterSeconds'] = 0;

        $encoded = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $checkedAtSql = gmdate('Y-m-d H:i:s', $nowUnix);
        $upd = $this->pdo->prepare(
            'UPDATE mail_domains
             SET dns_last_checked_at = :checked_at,
                 dns_last_status = :status,
                 dns_last_summary_json = :summary
             WHERE id = :id'
        );
        $upd->execute([
            'checked_at' => $checkedAtSql,
            'status' => $report['status'],
            'summary' => $encoded,
            'id' => $domainId,
        ]);

        return $report;
    }

    /**
     * Evaluates DNS MX records for $domain against configured mailHost ($this->config->mailHost)
     * plus A/AAAA records of mailHost without falsely recommending AAAA when IPv6 SMTP is disabled.
     *
     * @return array<string, mixed>
     */
    public function evaluateDnsRecords(string $domain, ?int $nowUnix = null): array
    {
        $nowUnix ??= $this->nowUnix();
        $expectedHost = AddressValidator::normalizeDomain($this->config->mailHost);
        $ipv6Enabled = $this->config->mailHostIpv6Enabled;

        $mxRaw = [];
        $aRaw = [];
        $aaaaRaw = [];
        $lookupError = null;

        try {
            $mxRaw = $this->resolver->queryRecords($domain, DNS_MX);
            $aRaw = $this->resolver->queryRecords($expectedHost, DNS_A);
            $aaaaRaw = $this->resolver->queryRecords($expectedHost, DNS_AAAA);
        } catch (\Throwable $e) {
            $lookupError = $e->getMessage();
        }

        $mxRecords = [];
        foreach ($mxRaw as $r) {
            if (!is_array($r) || empty($r['target'])) {
                continue;
            }
            $target = rtrim(strtolower(trim((string) $r['target'])), '.');
            $pri = isset($r['pri']) ? (int) $r['pri'] : 0;
            $mxRecords[] = ['priority' => $pri, 'target' => $target];
        }
        usort($mxRecords, static fn (array $a, array $b): int => $a['priority'] <=> $b['priority']);

        $aIps = [];
        foreach ($aRaw as $r) {
            if (is_array($r) && !empty($r['ip'])) {
                $aIps[] = (string) $r['ip'];
            }
        }
        $aaaaIps = [];
        foreach ($aaaaRaw as $r) {
            if (is_array($r) && !empty($r['ipv6'])) {
                $aaaaIps[] = (string) $r['ipv6'];
            }
        }

        $warnings = [];
        $errors = [];
        $checks = [];

        if ($lookupError !== null) {
            $errors[] = 'DNS query failed: ' . $lookupError;
            $checks[] = ['type' => 'DNS_RESOLVER', 'status' => 'error', 'detail' => $lookupError];
        }

        if ($mxRecords === []) {
            $errors[] = sprintf('No MX records published for %s. Add MX priority 10 -> %s.', $domain, $expectedHost);
            $checks[] = ['type' => 'MX', 'status' => 'error', 'detail' => 'No MX records found'];
        } else {
            $bestPri = $mxRecords[0]['priority'];
            $matching = array_values(array_filter($mxRecords, static fn (array $m): bool => $m['target'] === $expectedHost));
            $competingHigherOrEqual = array_values(array_filter(
                $mxRecords,
                static fn (array $m): bool => $m['target'] !== $expectedHost && $m['priority'] <= ($matching[0]['priority'] ?? PHP_INT_MAX)
            ));

            if ($matching === []) {
                $errors[] = sprintf('MX does not point to %s (found: %s).', $expectedHost, implode(', ', array_column($mxRecords, 'target')));
                $checks[] = ['type' => 'MX', 'status' => 'error', 'detail' => 'Target mismatch'];
            } elseif ($competingHigherOrEqual !== []) {
                $warnings[] = sprintf(
                    'Found other MX record(s) with equal or higher priority than %s (pri %d vs best %d); mail may route elsewhere.',
                    $expectedHost,
                    $matching[0]['priority'],
                    $bestPri
                );
                $checks[] = ['type' => 'MX', 'status' => 'warning', 'detail' => 'Equal/higher priority non-Lunvex MX detected'];
            } else {
                $checks[] = ['type' => 'MX', 'status' => 'ok', 'detail' => sprintf('MX pri %d -> %s', $matching[0]['priority'], $expectedHost)];
            }
        }

        if ($aIps === []) {
            $errors[] = sprintf('Mail host %s has no IPv4 A record.', $expectedHost);
            $checks[] = ['type' => 'A', 'status' => 'error', 'detail' => 'No A record on ' . $expectedHost];
        } else {
            $checks[] = ['type' => 'A', 'status' => 'ok', 'detail' => implode(', ', $aIps)];
        }

        if ($ipv6Enabled) {
            if ($aaaaIps === []) {
                $warnings[] = sprintf('IPv6 SMTP is enabled, but %s has no AAAA record.', $expectedHost);
                $checks[] = ['type' => 'AAAA', 'status' => 'warning', 'detail' => 'Missing AAAA record on ' . $expectedHost];
            } else {
                $checks[] = ['type' => 'AAAA', 'status' => 'ok', 'detail' => implode(', ', $aaaaIps)];
            }
        } else {
            if ($aaaaIps !== []) {
                $warnings[] = sprintf(
                    'Mail host %s publishes AAAA (%s) while IPv6 SMTP is disabled in configuration; senders may fail over IPv6.',
                    $expectedHost,
                    implode(', ', $aaaaIps)
                );
                $checks[] = ['type' => 'AAAA', 'status' => 'warning', 'detail' => 'Unexpected AAAA without IPv6 SMTP'];
            } else {
                $checks[] = ['type' => 'AAAA', 'status' => 'info', 'detail' => 'IPv6 SMTP disabled; AAAA not required'];
            }
        }

        $overall = 'ok';
        if ($errors !== []) {
            $overall = 'error';
        } elseif ($warnings !== []) {
            $overall = 'warning';
        }

        return [
            'domain' => $domain,
            'unicodeDomain' => AddressValidator::domainToDisplayUnicode($domain),
            'expectedMailHost' => $expectedHost,
            'ipv6Enabled' => $ipv6Enabled,
            'status' => $overall,
            'checkedAtUtc' => gmdate('Y-m-d\TH:i:s\Z', $nowUnix),
            'mxRecords' => $mxRecords,
            'mailHostA' => $aIps,
            'mailHostAAAA' => $aaaaIps,
            'warnings' => $warnings,
            'errors' => $errors,
            'checks' => $checks,
            'instructions' => [
                'mxRecord' => [
                    'type' => 'MX',
                    'name' => $domain,
                    'priority' => 10,
                    'target' => $expectedHost,
                ],
                'mailHostARecord' => [
                    'type' => 'A',
                    'name' => $expectedHost,
                    'observedIps' => $aIps,
                ],
                'ipv6Recommended' => $ipv6Enabled,
            ],
        ];
    }

    private function nowUnix(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
