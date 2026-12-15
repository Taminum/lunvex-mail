<?php

declare(strict_types=1);

namespace LunvexMail\Admin;

use LunvexMail\Config\AppConfig;
use LunvexMail\Config\AppVersion;
use LunvexMail\Mail\RspamdAdapterInterface;
use PDO;

/**
 * Restricted non-root collector gathering observable service health, Postfix queue summary,
 * Postfix message_size_limit, DB sizes, and runtime versions into collector_snapshots.
 * Reports 'unknown' honestly whenever a metric or systemd unit cannot be observed.
 */
final class SystemCollectorService
{
    /** @var null|(\Closure(list<string>): array{exitCode: int, stdout: string, stderr: string}) */
    private ?\Closure $commandRunner;
    /** @var null|(\Closure(): ?bool) */
    private ?\Closure $smtpProbe;
    /** @var null|(\Closure(string): ?bool) */
    private ?\Closure $httpProbe;
    /** @var null|(\Closure(): int) */
    private ?\Closure $clock;

    /**
     * @param null|callable(list<string>): array{exitCode: int, stdout: string, stderr: string} $commandRunner
     * @param null|callable(): ?bool $smtpProbe
     * @param null|callable(): int $clock
     * @param null|callable(string): ?bool $httpProbe
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly AppConfig $config,
        private readonly string $projectRoot,
        private readonly ?RspamdAdapterInterface $rspamd = null,
        ?callable $commandRunner = null,
        private readonly ?string $runtimeMajorMinor = null,
        ?callable $smtpProbe = null,
        ?callable $clock = null,
        ?callable $httpProbe = null,
    ) {
        $this->commandRunner = $commandRunner !== null ? \Closure::fromCallable($commandRunner) : null;
        $this->smtpProbe = $smtpProbe !== null ? \Closure::fromCallable($smtpProbe) : null;
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : null;
        $this->httpProbe = $httpProbe !== null ? \Closure::fromCallable($httpProbe) : null;
    }

    public function resolvePhpFpmUnit(): string
    {
        if ($this->config->phpFpmService !== null && $this->config->phpFpmService !== '') {
            return $this->config->phpFpmService;
        }
        $ver = $this->runtimeMajorMinor ?? (PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);
        if (preg_match('/^\d+\.\d+$/', $ver) === 1) {
            return 'php' . $ver . '-fpm.service';
        }
        return 'php-fpm.service';
    }

    /**
     * @return array<string, string>
     */
    public function getAllowlistedUnits(): array
    {
        return [
            'nginx' => 'nginx.service',
            'phpFpm' => $this->resolvePhpFpmUnit(),
            'postfix' => 'postfix@-.service',
            'mariadb' => 'mariadb.service',
            'cleanupTimer' => 'lunvex-cleanup.timer',
            'backupWorkerTimer' => 'lunvex-backup-worker.timer',
            'queueProbeTimer' => 'lunvex-queue-probe.timer',
            'rspamd' => 'rspamd.service',
        ];
    }

    /**
     * Collects telemetry from safe read-only CLI probes and persists snapshot.
     *
     * @return array<string, mixed>
     */
    public function collectAndSave(): array
    {
        $postfixLimit = $this->readPostfixMessageSizeLimit();
        $queue = $this->readPostfixQueueSummary();
        $serviceProbe = $this->config->runtimeMode === 'docker'
            ? $this->probeDockerServiceDetails($queue)
            : $this->probeServiceDetails();
        $tlsProbe = $this->probeTlsState();
        $gitCommit = $this->readGitCommitShort();
        $phpFpmUnit = $this->config->runtimeMode === 'docker'
            ? ('php ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ' container')
            : $this->resolvePhpFpmUnit();

        $payload = [
            'version' => AppVersion::VERSION,
            'runtimeMode' => $this->config->runtimeMode,
            'gitCommit' => $gitCommit,
            'phpVersion' => PHP_VERSION,
            'phpFpmUnit' => $phpFpmUnit,
            'systemdAvailable' => $serviceProbe['systemdAvailable'],
            'postfixUnit' => $serviceProbe['postfixUnit'],
            'postfixSubState' => $serviceProbe['postfixSubState'],
            'smtpPort25Listening' => $serviceProbe['smtpPort25Listening'],
            'dbVersion' => $this->readDbVersion(),
            'postfixMessageSizeLimitBytes' => $postfixLimit,
            'postfixQueue' => $queue,
            'services' => $serviceProbe['services'],
            'tls' => $tlsProbe,
            'collectedAtUtc' => gmdate('Y-m-d\TH:i:s\Z', $this->nowUnix()),
        ];

        $stmt = $this->pdo->prepare(
            'INSERT INTO collector_snapshots (snapshot_key, payload_json, collected_at)
             VALUES (\'host_status\', :json, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), collected_at = UTC_TIMESTAMP()'
        );
        $stmt->execute(['json' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

        return $payload;
    }

    /**
     * Reads latest host telemetry + live DB metrics cleanly inside PHP-FPM without spawning any commands.
     *
     * @return array<string, mixed>
     */
    public function getSystemSummary(): array
    {
        $host = null;
        $collectedAtUtc = null;
        try {
            $stmt = $this->pdo->prepare('SELECT payload_json, collected_at FROM collector_snapshots WHERE snapshot_key = :k LIMIT 1');
            $stmt->execute(['k' => 'host_status']);
            $row = $stmt->fetch();
            if (is_array($row)) {
                $decoded = json_decode((string) $row['payload_json'], true);
                if (is_array($decoded)) {
                    $host = $decoded;
                    $collectedAtUtc = (string) ($decoded['collectedAtUtc'] ?? (str_replace(' ', 'T', (string) $row['collected_at']) . 'Z'));
                }
            }
        } catch (\Throwable) {
            // Fall through cleanly
        }

        $now = $this->nowUnix();
        $collectedTs = $collectedAtUtc !== null ? strtotime($collectedAtUtc) : false;
        $collectorAvailable = $host !== null;
        $collectorAgeSeconds = ($collectorAvailable && $collectedTs !== false) ? max(0, $now - $collectedTs) : null;
        $collectorStale = $collectorAvailable && ($collectorTsInvalid = ($collectedTs === false) || ($collectorAgeSeconds ?? 0) > $this->config->telemetryStaleSeconds);
        unset($collectorTsInvalid);
        $runtimeMode = (string) ($host['runtimeMode'] ?? $this->config->runtimeMode);
        $systemdAvailable = $collectorAvailable
            ? (array_key_exists('systemdAvailable', $host) ? (bool) $host['systemdAvailable'] : ($runtimeMode !== 'docker'))
            : false;

        $dbSizeBytes = $this->queryDatabaseSizeBytes();
        $dbVersion = $this->readDbVersion();

        $services = $host['services'] ?? [
            'mariadb' => $dbVersion !== null ? 'active' : 'unavailable',
            'nginx' => 'unknown',
            'phpFpm' => 'active', // Serving the current request
            'postfix' => 'unknown',
            'cleanupTimer' => 'unknown',
            'backupWorkerTimer' => 'unknown',
            'queueProbeTimer' => 'unknown',
            'rspamd' => $this->rspamd !== null ? $this->rspamd->probeHealth()['status'] : 'not_configured',
        ];
        if (is_array($services) && !array_key_exists('queueProbeTimer', $services)) {
            $services['queueProbeTimer'] = 'unknown';
        }
        if ($dbVersion === null) {
            $services['mariadb'] = 'unavailable';
        }

        // Read fresher atomic queue-probe JSON if available on host (zero subprocess spawning!)
        $liveQueueProbe = $this->readPostfixQueueProbeFile();
        $queue = $liveQueueProbe ?? ($host['postfixQueue'] ?? [
            'count' => null,
            'oldestAgeSeconds' => null,
            'status' => 'unknown',
            'source' => 'unavailable',
            'collectedAtUtc' => null,
            'error' => null,
        ]);

        $dockerHasUnknown = $runtimeMode === 'docker' && in_array('unknown', array_values(array_intersect_key(
            is_array($services) ? $services : [],
            array_flip(['mariadb', 'nginx', 'phpFpm', 'postfix', 'cleanupTimer', 'backupWorkerTimer', 'queueProbeTimer'])
        )), true);
        $telemetryStatus = !$collectorAvailable
            ? 'unavailable'
            : ($collectorStale
                ? 'stale'
                : ($runtimeMode === 'docker'
                    ? ($dockerHasUnknown ? 'partial' : 'healthy')
                    : ($systemdAvailable ? 'healthy' : 'partial')));

        return [
            'version' => AppVersion::VERSION,
            'runtimeMode' => $runtimeMode,
            'gitCommit' => $host['gitCommit'] ?? $this->readGitCommitShort(),
            'phpVersion' => PHP_VERSION,
            'phpFpmUnit' => $host['phpFpmUnit'] ?? ($runtimeMode === 'docker' ? ('php ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ' container') : $this->resolvePhpFpmUnit()),
            'systemdAvailable' => $systemdAvailable,
            'postfixUnit' => $host['postfixUnit'] ?? ($runtimeMode === 'docker' ? 'postfix (container)' : 'postfix@-.service'),
            'postfixSubState' => $host['postfixSubState'] ?? null,
            'smtpPort25Listening' => $host['smtpPort25Listening'] ?? null,
            'dbVersion' => $dbVersion,
            'dbSizeBytes' => $dbSizeBytes,
            'collectorAvailable' => $collectorAvailable,
            'collectorStale' => $collectorStale,
            'collectorAgeSeconds' => $collectorAgeSeconds,
            'telemetryStatus' => $telemetryStatus,
            'collectedAtUtc' => $collectedAtUtc,
            'postfixMessageSizeLimitBytes' => $host['postfixMessageSizeLimitBytes'] ?? $this->config->postfixMessageSizeLimitBytes,
            'postfixQueue' => $queue,
            'services' => $services,
            'tls' => $host['tls'] ?? $this->probeTlsState(),
            'paths' => [
                'storagePath' => $this->config->storagePath,
                'backupsPath' => $this->config->backupsPath,
                'logPath' => $this->config->logPath,
                'rcloneConfigured' => $this->config->rcloneRemote !== null,
                'rspamdConfigured' => $this->config->rspamdUrl !== null,
            ],
        ];
    }

    /**
     * Canonical health & active warning evaluator shared across Overview and System telemetry endpoints.
     * Distinguishes telemetry unavailability (or non-systemd container hosts) from stopped mandatory services
     * and optional unconfigured integrations (rclone, rspamd). Missing/stale telemetry never reports Healthy.
     *
     * @param array<string, mixed>      $sysSummary
     * @param array<string, mixed>      $policy
     * @param array<string, mixed>|null $storageMetrics
     * @param array<string, mixed>|null $lastBackup
     * @return array{healthStatus: string, healthDetail: string, warnings: list<string>, warningItems: list<array<string, mixed>>}
     */
    public function buildHealthAssessment(
        array $sysSummary,
        array $policy,
        ?array $storageMetrics = null,
        ?array $lastBackup = null,
    ): array {
        $warnings = [];
        $warningItems = [];
        $severityRank = 0; // 0=healthy, 1=warning, 2=critical
        $hasTelemetryGap = false;
        $hasServiceIssue = false;

        $addWarning = static function (string $code, string $sev, string $message, array $meta = [], bool $isTelemetryGap = false) use (&$warnings, &$warningItems, &$severityRank, &$hasTelemetryGap, &$hasServiceIssue): void {
            $warnings[] = $message;
            $warningItems[] = ['code' => $code, 'severity' => $sev, 'message' => $message, 'meta' => $meta];
            $rank = $sev === 'critical' ? 2 : 1;
            if ($rank > $severityRank) {
                $severityRank = $rank;
            }
            if ($isTelemetryGap) {
                $hasTelemetryGap = true;
            } else {
                $hasServiceIssue = true;
            }
        };

        if ($storageMetrics !== null) {
            if (($storageMetrics['quotaStatus'] ?? '') === 'exceeded') {
                $addWarning('STORAGE_QUOTA_EXCEEDED', 'critical', 'Storage quota exceeded: new incoming mail is deferred via EX_TEMPFAIL.');
            } elseif (in_array((string) ($storageMetrics['quotaStatus'] ?? ''), ['warning', 'critical'], true)) {
                $pct = (float) ($storageMetrics['usagePercent'] ?? 0);
                $addWarning('STORAGE_QUOTA_HIGH', 'warning', sprintf('Storage usage at %.1f%% of effective quota.', $pct), ['usagePercent' => $pct]);
            }
        }

        if (!empty($policy['constraints']['requiresServerConfiguration'])) {
            $addWarning('POSTFIX_LIMIT_MISMATCH', 'warning', 'App max message size exceeds host Postfix message_size_limit (Requires server configuration).');
        }

        if ($lastBackup !== null) {
            if (($lastBackup['remoteStatus'] ?? '') === 'failed') {
                $addWarning('BACKUP_REMOTE_FAILED', 'warning', 'Last backup remote upload failed (local verified copy remains intact).');
            }
            if (($lastBackup['verifyStatus'] ?? '') === 'failed') {
                $addWarning('BACKUP_VERIFY_FAILED', 'warning', 'Latest backup integrity/completeness verification failed.');
            }
        }

        $isDocker = (($sysSummary['runtimeMode'] ?? 'native') === 'docker');
        $collectorAvailable = !empty($sysSummary['collectorAvailable']);
        $collectorStale = !empty($sysSummary['collectorStale']);
        $systemdAvailable = array_key_exists('systemdAvailable', $sysSummary)
            ? (bool) $sysSummary['systemdAvailable']
            : true;

        if (!$collectorAvailable) {
            $addWarning('TELEMETRY_UNAVAILABLE', 'warning', 'Host telemetry snapshot unavailable; run lunvex-collector.timer to verify live services.', [], true);
        } elseif ($collectorStale) {
            $addWarning('TELEMETRY_STALE', 'warning', 'Host telemetry snapshot is stale (scheduler or collector may be stopped or delayed).', [], true);
        } elseif (!$isDocker && !$systemdAvailable) {
            $addWarning('SYSTEMD_UNAVAILABLE', 'warning', 'Systemd service telemetry is unavailable in this environment (non-systemd container or restricted host); live DB and SMTP checks remain active.', [], true);
        }

        $services = is_array($sysSummary['services'] ?? null) ? $sysSummary['services'] : [];
        $serviceLabels = [
            'nginx' => 'Nginx',
            'phpFpm' => 'PHP-FPM',
            'postfix' => 'Postfix',
            'mariadb' => 'MariaDB',
            'cleanupTimer' => 'Cleanup timer',
            'backupWorkerTimer' => 'Backup worker timer',
            'queueProbeTimer' => 'Queue probe timer',
            'rspamd' => 'Rspamd',
        ];
        $coreMandatory = ['mariadb', 'nginx', 'phpFpm', 'postfix'];
        $timerMandatory = ['cleanupTimer', 'backupWorkerTimer', 'queueProbeTimer'];
        foreach ($coreMandatory as $svcKey) {
            $st = (string) ($services[$svcKey] ?? 'unknown');
            $svcLabel = $serviceLabels[$svcKey] ?? $svcKey;
            if (in_array($st, ['inactive', 'failed', 'unavailable', 'deactivating', 'degraded'], true)) {
                $addWarning('SERVICE_DOWN', 'critical', sprintf('Core service %s is %s.', $svcLabel, $st), ['service' => $svcKey, 'status' => $st]);
            } elseif ($st === 'unknown' && $collectorAvailable && ($systemdAvailable || $isDocker)) {
                $addWarning('SERVICE_UNKNOWN', 'warning', sprintf('Telemetry for core service %s is unavailable.', $svcLabel), ['service' => $svcKey, 'status' => $st], true);
            }
        }
        if (($sysSummary['smtpPort25Listening'] ?? null) === false && ($services['postfix'] ?? '') !== 'degraded' && !in_array((string) ($services['postfix'] ?? ''), ['unavailable', 'inactive', 'failed'], true)) {
            $addWarning('SMTP_DOWN', 'critical', 'Local SMTP :25 listener is unreachable.', ['port' => 25]);
        }
        foreach ($timerMandatory as $timerKey) {
            $st = (string) ($services[$timerKey] ?? 'unknown');
            $timerLabel = $serviceLabels[$timerKey] ?? $timerKey;
            if (in_array($st, ['inactive', 'failed', 'unavailable', 'deactivating', 'degraded'], true)) {
                $addWarning('TIMER_INACTIVE', 'warning', sprintf('Scheduled timer %s is %s.', $timerLabel, $st), ['service' => $timerKey, 'status' => $st]);
            } elseif ($isDocker && $st === 'stale') {
                $addWarning('TIMER_STALE', 'warning', sprintf('Container job %s heartbeat is stale.', $timerLabel), ['service' => $timerKey, 'status' => $st], true);
            } elseif ($isDocker && $st === 'pending' && $timerKey !== 'queueProbeTimer') {
                $addWarning('TIMER_PENDING', 'warning', sprintf('Container job %s is pending initial heartbeat.', $timerLabel), ['service' => $timerKey, 'status' => $st], true);
            } elseif ($st === 'unknown' && $collectorAvailable && ($systemdAvailable || $isDocker)) {
                $addWarning('TIMER_UNKNOWN', 'warning', sprintf('Telemetry for scheduled timer %s is unavailable.', $timerLabel), ['service' => $timerKey, 'status' => $st], true);
            }
        }

        $tls = is_array($sysSummary['tls'] ?? null) ? $sysSummary['tls'] : null;
        if ($tls !== null && ($tls['mode'] ?? '') === 'certbot') {
            $tlsStatus = (string) ($tls['status'] ?? 'unknown');
            if ($tlsStatus === 'expired') {
                $addWarning('TLS_CERT_EXPIRED', 'critical', 'TLS certificate has expired.', $tls);
            } elseif ($tlsStatus === 'error') {
                $addWarning('TLS_CERT_ERROR', 'critical', (string) ($tls['error'] ?? 'TLS certificate validation error.'), $tls);
            } elseif ($tlsStatus === 'missing') {
                $addWarning('TLS_CERT_MISSING', 'warning', 'TLS certificate has not been issued yet; HTTPS web access remains gated.', $tls);
            } elseif ($tlsStatus === 'expiring') {
                $addWarning('TLS_CERT_EXPIRING', 'warning', sprintf('TLS certificate expires in %d days.', (int) ($tls['daysRemaining'] ?? 0)), $tls);
            }
        }

        $queue = is_array($sysSummary['postfixQueue'] ?? null) ? $sysSummary['postfixQueue'] : [];
        $qStatus = (string) ($queue['status'] ?? 'unknown');
        if ($qStatus === 'pending') {
            $addWarning('QUEUE_TELEMETRY_PENDING', 'warning', 'Postfix queue telemetry is pending initial lunvex-queue-probe run.', ['status' => $qStatus], true);
        } elseif (in_array($qStatus, ['error', 'stale', 'unknown'], true)) {
            $qDetail = is_string($queue['error'] ?? null) && $queue['error'] !== '' ? ' (' . $queue['error'] . ')' : '';
            $addWarning('QUEUE_TELEMETRY_' . strtoupper($qStatus), 'warning', sprintf('Postfix queue telemetry is %s%s.', $qStatus, $qDetail), ['status' => $qStatus], true);
        } elseif ($qStatus === 'queued') {
            $qCount = (int) ($queue['count'] ?? 0);
            $qAge = (int) ($queue['oldestAgeSeconds'] ?? 0);
            if ($qCount >= 50 || $qAge >= 1800) {
                $addWarning('QUEUE_BACKLOG', 'warning', sprintf('Postfix mail queue backlog detected (%d queued, oldest %ds).', $qCount, $qAge), ['count' => $qCount, 'oldestAgeSeconds' => $qAge]);
            }
        }

        // Optional integration: Rspamd is alarmed ONLY when explicitly enabled/configured
        $rspamdNeeded = !empty($policy['spam']['rspamdEnabled']) || !empty($sysSummary['paths']['rspamdConfigured']);
        if ($rspamdNeeded) {
            $rState = (string) ($services['rspamd'] ?? 'not_configured');
            if (in_array($rState, ['degraded', 'unavailable', 'failed', 'inactive', 'unknown'], true)) {
                $addWarning('RSPAMD_DEGRADED', 'warning', sprintf('Configured Rspamd integration is %s.', $rState), ['status' => $rState]);
            }
        }

        $healthStatus = match ($severityRank) {
            2 => 'critical',
            1 => 'warning',
            default => 'healthy',
        };
        $healthDetail = match (true) {
            $severityRank === 2 => 'critical',
            $severityRank === 1 && !$collectorAvailable => 'telemetry_unavailable',
            $severityRank === 1 && $hasTelemetryGap && !$hasServiceIssue => 'partial_telemetry',
            $severityRank === 1 => 'degraded',
            default => 'healthy',
        };

        return [
            'healthStatus' => $healthStatus,
            'healthDetail' => $healthDetail,
            'warnings' => $warnings,
            'warningItems' => $warningItems,
        ];
    }

    private function readPostfixMessageSizeLimit(): ?int
    {
        $res = $this->runSafeCommand(['postconf', '-h', 'message_size_limit']);
        if ($res['exitCode'] === 0 && ctype_digit(trim($res['stdout']))) {
            $val = (int) trim($res['stdout']);
            return $val > 0 ? $val : null;
        }
        return $this->config->postfixMessageSizeLimitBytes;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readPostfixQueueProbeFile(): ?array
    {
        $path = $this->config->postfixQueueProbePath;
        if ($path === '' || !is_file($path)) {
            return null;
        }
        if (!is_readable($path)) {
            return [
                'count' => null,
                'oldestAgeSeconds' => null,
                'status' => 'error',
                'source' => 'queue_probe',
                'collectedAtUtc' => null,
                'error' => 'Queue probe output file is not readable.',
            ];
        }

        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return [
                'count' => null,
                'oldestAgeSeconds' => null,
                'status' => 'error',
                'source' => 'queue_probe',
                'collectedAtUtc' => null,
                'error' => 'Invalid queue probe JSON payload.',
            ];
        }

        $collectedAtUtc = is_string($decoded['collectedAtUtc'] ?? null) ? (string) $decoded['collectedAtUtc'] : null;
        $ts = $collectedAtUtc !== null ? strtotime($collectedAtUtc) : false;
        $now = $this->nowUnix();
        $isStale = $ts === false || ($now - $ts) > $this->config->telemetryStaleSeconds;

        $count = isset($decoded['count']) && is_int($decoded['count']) && $decoded['count'] >= 0 ? (int) $decoded['count'] : null;
        $oldestAge = isset($decoded['oldestAgeSeconds']) && is_int($decoded['oldestAgeSeconds']) && $decoded['oldestAgeSeconds'] >= 0
            ? (int) $decoded['oldestAgeSeconds']
            : null;
        $rawStatus = (string) ($decoded['status'] ?? 'error');

        if ($rawStatus === 'error') {
            return [
                'count' => null,
                'oldestAgeSeconds' => null,
                'status' => $isStale ? 'stale' : 'error',
                'source' => 'queue_probe',
                'collectedAtUtc' => $collectedAtUtc,
                'error' => is_string($decoded['error'] ?? null) ? (string) $decoded['error'] : 'Postfix queue probe failed.',
            ];
        }

        if ($isStale) {
            return [
                'count' => $count,
                'oldestAgeSeconds' => $oldestAge,
                'status' => 'stale',
                'source' => 'queue_probe',
                'collectedAtUtc' => $collectedAtUtc,
                'error' => 'Postfix queue probe telemetry is stale.',
            ];
        }

        if ($count === null) {
            return [
                'count' => null,
                'oldestAgeSeconds' => null,
                'status' => 'error',
                'source' => 'queue_probe',
                'collectedAtUtc' => $collectedAtUtc,
                'error' => 'Queue probe output is missing integer count.',
            ];
        }

        return [
            'count' => $count,
            'oldestAgeSeconds' => $oldestAge,
            'status' => $count > 0 ? 'queued' : 'empty',
            'source' => 'queue_probe',
            'collectedAtUtc' => $collectedAtUtc,
            'error' => null,
        ];
    }

    /**
     * Reads Postfix queue summary strictly from the unprivileged queue-probe snapshot JSON.
     * Never spawns `postqueue` directly from unprivileged collector/web processes; returns honest
     * 'pending' telemetry state when lunvex-queue-probe has not yet generated the initial file.
     *
     * @return array<string, mixed>
     */
    private function readPostfixQueueSummary(): array
    {
        $fromProbe = $this->readPostfixQueueProbeFile();
        if ($fromProbe !== null) {
            return $fromProbe;
        }

        if ($this->config->postfixQueueProbePath === '') {
            return [
                'count' => null,
                'oldestAgeSeconds' => null,
                'status' => 'unknown',
                'source' => 'unavailable',
                'collectedAtUtc' => null,
                'error' => 'POSTFIX_QUEUE_PROBE_PATH is not configured.',
            ];
        }

        return [
            'count' => null,
            'oldestAgeSeconds' => null,
            'status' => 'pending',
            'source' => 'queue_probe_pending',
            'collectedAtUtc' => null,
            'error' => null,
        ];
    }

    /**
     * @return array{services: array<string, string>, postfixUnit: string, postfixSubState: ?string, smtpPort25Listening: ?bool, systemdAvailable: bool}
     */
    private function probeServiceDetails(): array
    {
        $states = [];
        $hasSystemctl = ($this->commandRunner !== null || is_dir('/run/systemd/system'))
            && $this->runSafeCommand(['systemctl', '--version'])['exitCode'] === 0;
        $postfixUnit = 'postfix@-.service';
        $postfixSubState = null;
        $smtpListening = $this->probeLocalSmtpPort25IfAvailable();

        foreach ($this->getAllowlistedUnits() as $key => $unit) {
            if ($key === 'mariadb') {
                $states[$key] = $this->readDbVersion() !== null ? 'active' : 'unavailable';
                continue;
            }
            if ($key === 'rspamd') {
                $states[$key] = $this->rspamd !== null ? $this->rspamd->probeHealth()['status'] : 'not_configured';
                continue;
            }
            if ($key === 'postfix') {
                $pf = $this->probePostfixUnit($hasSystemctl, $smtpListening);
                $states[$key] = $pf['status'];
                $postfixUnit = $pf['unit'];
                $postfixSubState = $pf['subState'];
                continue;
            }
            if (!$hasSystemctl) {
                $states[$key] = 'unknown';
                continue;
            }
            $res = $this->runSafeCommand(['systemctl', 'is-active', $unit]);
            $out = strtolower(trim($res['stdout']));
            if ($res['exitCode'] === 0 && $out === 'active') {
                $states[$key] = 'active';
            } elseif (in_array($out, ['inactive', 'failed', 'deactivating'], true)) {
                $states[$key] = $out;
            } else {
                $states[$key] = 'unknown';
            }
        }

        return [
            'services' => $states,
            'postfixUnit' => $postfixUnit,
            'postfixSubState' => $postfixSubState,
            'smtpPort25Listening' => $smtpListening,
            'systemdAvailable' => $hasSystemctl,
        ];
    }

    /**
     * Checks both postfix@-.service and postfix.service with SubState & optional local SMTP :25 verification
     * without raising false errors on an absent alternative unit template.
     *
     * @return array{status: string, unit: string, subState: ?string}
     */
    private function probePostfixUnit(bool $hasSystemctl, ?bool $smtpListening): array
    {
        if (!$hasSystemctl) {
            return ['status' => 'unknown', 'unit' => 'postfix@-.service', 'subState' => null];
        }

        $fallbackCandidate = null;
        foreach (['postfix@-.service', 'postfix.service'] as $unit) {
            $res = $this->runSafeCommand(['systemctl', 'is-active', $unit]);
            $activeOut = strtolower(trim($res['stdout']));

            $showRes = $this->runSafeCommand(['systemctl', 'show', $unit, '--property=LoadState,ActiveState,SubState', '--no-pager']);
            $loadState = null;
            $subState = null;
            if ($showRes['exitCode'] === 0) {
                foreach (preg_split('/\R+/', trim($showRes['stdout'])) ?: [] as $line) {
                    if (str_starts_with($line, 'LoadState=')) {
                        $loadState = strtolower(trim(substr($line, strlen('LoadState='))));
                    } elseif (str_starts_with($line, 'SubState=')) {
                        $subState = strtolower(trim(substr($line, strlen('SubState='))));
                    }
                }
            }

            if ($loadState === 'not-found') {
                continue;
            }

            if ($res['exitCode'] === 0 && $activeOut === 'active') {
                // On Ubuntu, postfix.service is an 'exited' wrapper even if postfix@-.service crashed
                if ($unit === 'postfix.service' && $subState === 'exited' && $smtpListening === false) {
                    $fallbackCandidate ??= ['status' => 'degraded', 'unit' => $unit, 'subState' => $subState];
                    continue;
                }
                if ($smtpListening === false && $subState !== null) {
                    return ['status' => 'degraded', 'unit' => $unit, 'subState' => $subState];
                }
                return ['status' => 'active', 'unit' => $unit, 'subState' => $subState];
            }

            if (in_array($activeOut, ['inactive', 'failed', 'deactivating'], true)) {
                $fallbackCandidate ??= ['status' => $activeOut, 'unit' => $unit, 'subState' => $subState];
            }
        }

        return $fallbackCandidate ?? ['status' => 'unknown', 'unit' => 'postfix@-.service', 'subState' => null];
    }

    /**
     * Collects live container health without systemd or Docker socket access.
     *
     * @param array<string, mixed> $queue
     * @return array{services: array<string, string>, postfixUnit: string, postfixSubState: ?string, smtpPort25Listening: ?bool, systemdAvailable: bool}
     */
    private function probeDockerServiceDetails(array $queue): array
    {
        $smtpListening = $this->probeLocalSmtpPort25IfAvailable();
        $nginxOk = $this->probeHttpEndpoint($this->config->webProbeUrl);
        $fpmOk = $this->probeHttpEndpoint($this->config->fpmProbeUrl);

        $qStatus = (string) ($queue['status'] ?? 'unknown');
        $queueTimerStatus = match ($qStatus) {
            'empty', 'queued' => 'active',
            'pending' => 'pending',
            'stale' => 'stale',
            'error' => 'degraded',
            default => 'unknown',
        };

        $states = [
            'mariadb' => $this->readDbVersion() !== null ? 'active' : 'unavailable',
            'nginx' => $nginxOk === true ? 'active' : ($nginxOk === false ? 'unavailable' : 'unknown'),
            'phpFpm' => $fpmOk === true ? 'active' : ($fpmOk === false ? 'unavailable' : 'unknown'),
            'postfix' => $smtpListening === true ? 'active' : ($smtpListening === false ? 'unavailable' : 'unknown'),
            'cleanupTimer' => $this->probeHeartbeatStatus($this->config->schedulerHeartbeatPath),
            'backupWorkerTimer' => $this->probeHeartbeatStatus($this->config->workerHeartbeatPath),
            'queueProbeTimer' => $queueTimerStatus,
            'rspamd' => $this->rspamd !== null ? $this->rspamd->probeHealth()['status'] : 'not_configured',
        ];

        return [
            'services' => $states,
            'postfixUnit' => 'postfix (container)',
            'postfixSubState' => $smtpListening === true ? 'smtp:25' : ($smtpListening === false ? 'unreachable' : null),
            'smtpPort25Listening' => $smtpListening,
            'systemdAvailable' => false,
        ];
    }

    private function probeHeartbeatStatus(string $path): string
    {
        if (trim($path) === '' || !is_file($path)) {
            return 'pending';
        }
        if (!is_readable($path)) {
            return 'unavailable';
        }
        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return 'degraded';
        }
        $tsStr = is_string($decoded['collectedAtUtc'] ?? null) ? (string) $decoded['collectedAtUtc'] : null;
        $ts = $tsStr !== null ? strtotime($tsStr) : false;
        if ($ts === false) {
            return 'degraded';
        }
        if (($this->nowUnix() - $ts) > $this->config->telemetryStaleSeconds) {
            return 'stale';
        }
        return 'active';
    }

    private function probeHttpEndpoint(?string $url): ?bool
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        if ($this->httpProbe !== null) {
            $res = ($this->httpProbe)($url);
            return is_bool($res) ? $res : null;
        }
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !isset($parts['host'])) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
        $host = (string) $parts['host'];
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $path = (string) ($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        if (isset($parts['query']) && $parts['query'] !== '') {
            $path .= '?' . $parts['query'];
        }
        $transport = ($scheme === 'https' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);
        $fp = @stream_socket_client($transport, $errno, $errstr, 2.0, STREAM_CLIENT_CONNECT, $ctx);
        if (!is_resource($fp)) {
            return false;
        }
        stream_set_timeout($fp, 2);
        $hostHeader = isset($parts['port']) ? ($host . ':' . $port) : $host;
        @fwrite($fp, "GET {$path} HTTP/1.0\r\nHost: {$hostHeader}\r\nConnection: close\r\n\r\n");
        $statusLine = (string) @fgets($fp, 256);
        @fclose($fp);
        return preg_match('/^HTTP\/\S+\s+2\d\d\b/', $statusLine) === 1;
    }

    /**
     * @return array{mode: string, status: string, expiresAtUtc: ?string, daysRemaining: ?int, error: ?string}
     */
    private function probeTlsState(): array
    {
        $mode = $this->config->tlsMode;
        if ($mode === 'disabled' || $mode === 'external_proxy') {
            return ['mode' => $mode, 'status' => $mode, 'expiresAtUtc' => null, 'daysRemaining' => null, 'error' => null];
        }

        $certPaths = array_values(array_filter([$this->config->tlsCertPath, $this->config->tlsMailCertPath], static fn (?string $p): bool => $p !== null && trim($p) !== ''));
        if ($mode !== 'certbot' && $certPaths === []) {
            return ['mode' => $mode, 'status' => 'not_configured', 'expiresAtUtc' => null, 'daysRemaining' => null, 'error' => null];
        }
        if ($certPaths === []) {
            return ['mode' => $mode, 'status' => 'missing', 'expiresAtUtc' => null, 'daysRemaining' => null, 'error' => 'TLS_CERT_PATH is not configured.'];
        }

        $earliestExpiry = null;
        foreach ($certPaths as $path) {
            if (!is_file($path) || !is_readable($path)) {
                return ['mode' => $mode, 'status' => 'missing', 'expiresAtUtc' => null, 'daysRemaining' => null, 'error' => sprintf('TLS certificate file "%s" not found.', basename($path))];
            }
            $pem = @file_get_contents($path);
            $parsed = is_string($pem) ? @openssl_x509_parse($pem) : false;
            if (!is_array($parsed) || !isset($parsed['validTo_time_t']) || !is_numeric($parsed['validTo_time_t'])) {
                return ['mode' => $mode, 'status' => 'error', 'expiresAtUtc' => null, 'daysRemaining' => null, 'error' => sprintf('Failed to parse X.509 certificate "%s".', basename($path))];
            }
            $validTo = (int) $parsed['validTo_time_t'];
            if ($earliestExpiry === null || $validTo < $earliestExpiry) {
                $earliestExpiry = $validTo;
            }
        }

        $now = $this->nowUnix();
        $daysRemaining = (int) floor(($earliestExpiry - $now) / 86400);
        $expiresAtUtc = gmdate('Y-m-d\TH:i:s\Z', $earliestExpiry);
        if ($earliestExpiry <= $now) {
            return ['mode' => $mode, 'status' => 'expired', 'expiresAtUtc' => $expiresAtUtc, 'daysRemaining' => $daysRemaining, 'error' => 'TLS certificate is expired.'];
        }
        if ($daysRemaining <= 14) {
            return ['mode' => $mode, 'status' => 'expiring', 'expiresAtUtc' => $expiresAtUtc, 'daysRemaining' => $daysRemaining, 'error' => null];
        }
        return ['mode' => $mode, 'status' => 'valid', 'expiresAtUtc' => $expiresAtUtc, 'daysRemaining' => $daysRemaining, 'error' => null];
    }

    private function probeLocalSmtpPort25IfAvailable(): ?bool
    {
        if ($this->smtpProbe !== null) {
            $res = ($this->smtpProbe)();
            return is_bool($res) ? $res : null;
        }
        // Keep pure commandRunner unit mocks deterministic unless running live host collection
        if ($this->commandRunner !== null) {
            return null;
        }
        $errno = 0;
        $errstr = '';
        $target = sprintf('tcp://%s:%d', $this->config->smtpProbeHost, $this->config->smtpProbePort);
        $sock = @stream_socket_client($target, $errno, $errstr, 1.5);
        if (!is_resource($sock)) {
            return false;
        }
        try {
            stream_set_timeout($sock, 1);
            $banner = (string) @fgets($sock, 256);
            @fwrite($sock, "QUIT\r\n");
            return str_starts_with($banner, '220');
        } finally {
            @fclose($sock);
        }
    }

    private function nowUnix(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    private function readDbVersion(): ?string
    {
        try {
            $v = $this->pdo->query('SELECT VERSION()')->fetchColumn();
            return is_string($v) && $v !== '' ? $v : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function queryDatabaseSizeBytes(): ?int
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT COALESCE(SUM(data_length + index_length), 0)
                 FROM information_schema.TABLES
                 WHERE table_schema = :db'
            );
            $stmt->execute(['db' => $this->config->dbName]);
            $bytes = $stmt->fetchColumn();
            return is_numeric($bytes) ? max(0, (int) $bytes) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function readGitCommitShort(): ?string
    {
        $headFile = $this->projectRoot . '/.git/HEAD';
        if (is_file($headFile)) {
            $res = $this->runSafeCommand(['git', '-C', $this->projectRoot, 'rev-parse', '--short', 'HEAD']);
            if ($res['exitCode'] === 0 && preg_match('/^[a-f0-9]{6,16}$/', trim($res['stdout'])) === 1) {
                return trim($res['stdout']);
            }
        }
        $metaFile = $this->projectRoot . '/RELEASE_COMMIT';
        if (is_file($metaFile)) {
            $txt = trim((string) @file_get_contents($metaFile));
            if ($txt !== '') {
                return mb_substr($txt, 0, 16);
            }
        }
        return null;
    }

    /**
     * @param list<string> $cmd
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runSafeCommand(array $cmd): array
    {
        if ($this->commandRunner !== null) {
            return ($this->commandRunner)($cmd);
        }
        if (!function_exists('proc_open')) {
            return ['exitCode' => 127, 'stdout' => '', 'stderr' => 'proc_open disabled'];
        }
        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return ['exitCode' => 127, 'stdout' => '', 'stderr' => 'spawn failed'];
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        return ['exitCode' => (int) $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
