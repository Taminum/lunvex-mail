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

    /**
     * @param null|callable(list<string>): array{exitCode: int, stdout: string, stderr: string} $commandRunner
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly AppConfig $config,
        private readonly string $projectRoot,
        private readonly ?RspamdAdapterInterface $rspamd = null,
        ?callable $commandRunner = null,
        private readonly ?string $runtimeMajorMinor = null,
    ) {
        $this->commandRunner = $commandRunner !== null ? \Closure::fromCallable($commandRunner) : null;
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
        $services = $this->probeServiceStates();
        $gitCommit = $this->readGitCommitShort();
        $phpFpmUnit = $this->resolvePhpFpmUnit();

        $payload = [
            'version' => AppVersion::VERSION,
            'gitCommit' => $gitCommit,
            'phpVersion' => PHP_VERSION,
            'phpFpmUnit' => $phpFpmUnit,
            'dbVersion' => $this->readDbVersion(),
            'postfixMessageSizeLimitBytes' => $postfixLimit,
            'postfixQueue' => $queue,
            'services' => $services,
            'collectedAtUtc' => gmdate('Y-m-d\TH:i:s\Z'),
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
                    $collectedAtUtc = str_replace(' ', 'T', (string) $row['collected_at']) . 'Z';
                }
            }
        } catch (\Throwable) {
            // Fall through cleanly
        }

        $dbSizeBytes = $this->queryDatabaseSizeBytes();
        $dbVersion = $this->readDbVersion();

        return [
            'version' => AppVersion::VERSION,
            'gitCommit' => $host['gitCommit'] ?? $this->readGitCommitShort(),
            'phpVersion' => PHP_VERSION,
            'phpFpmUnit' => $host['phpFpmUnit'] ?? $this->resolvePhpFpmUnit(),
            'dbVersion' => $dbVersion,
            'dbSizeBytes' => $dbSizeBytes,
            'collectorAvailable' => $host !== null,
            'collectedAtUtc' => $collectedAtUtc,
            'postfixMessageSizeLimitBytes' => $host['postfixMessageSizeLimitBytes'] ?? $this->config->postfixMessageSizeLimitBytes,
            'postfixQueue' => $host['postfixQueue'] ?? ['count' => null, 'oldestAgeSeconds' => null, 'status' => 'unknown'],
            'services' => $host['services'] ?? [
                'mariadb' => $dbVersion !== null ? 'active' : 'unavailable',
                'nginx' => 'unknown',
                'phpFpm' => 'active', // Serving the current request
                'postfix' => 'unknown',
                'cleanupTimer' => 'unknown',
                'backupWorkerTimer' => 'unknown',
                'rspamd' => $this->rspamd !== null ? $this->rspamd->probeHealth()['status'] : 'not_configured',
            ],
            'paths' => [
                'storagePath' => $this->config->storagePath,
                'backupsPath' => $this->config->backupsPath,
                'logPath' => $this->config->logPath,
                'rcloneConfigured' => $this->config->rcloneRemote !== null,
                'rspamdConfigured' => $this->config->rspamdUrl !== null,
            ],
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
     * @return array{count: int|null, oldestAgeSeconds: int|null, status: string}
     */
    private function readPostfixQueueSummary(): array
    {
        $res = $this->runSafeCommand(['postqueue', '-j']);
        if ($res['exitCode'] !== 0) {
            return ['count' => null, 'oldestAgeSeconds' => null, 'status' => 'unknown'];
        }

        $trimmed = trim($res['stdout']);
        if ($trimmed === '') {
            return ['count' => 0, 'oldestAgeSeconds' => null, 'status' => 'empty'];
        }

        $count = 0;
        $oldestArrival = null;
        foreach (preg_split('/\R+/', $trimmed) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $obj = json_decode($line, true);
            if (!is_array($obj)) {
                continue;
            }
            $count++;
            if (isset($obj['arrival_time']) && is_numeric($obj['arrival_time'])) {
                $ts = (int) $obj['arrival_time'];
                if ($oldestArrival === null || $ts < $oldestArrival) {
                    $oldestArrival = $ts;
                }
            }
        }

        $age = $oldestArrival !== null ? max(0, time() - $oldestArrival) : null;
        return ['count' => $count, 'oldestAgeSeconds' => $age, 'status' => $count > 0 ? 'queued' : 'empty'];
    }

    /**
     * @return array<string, string>
     */
    private function probeServiceStates(): array
    {
        $states = [];
        $hasSystemctl = $this->runSafeCommand(['systemctl', '--version'])['exitCode'] === 0;

        foreach ($this->getAllowlistedUnits() as $key => $unit) {
            if ($key === 'mariadb') {
                $states[$key] = $this->readDbVersion() !== null ? 'active' : 'unavailable';
                continue;
            }
            if ($key === 'rspamd') {
                $states[$key] = $this->rspamd !== null ? $this->rspamd->probeHealth()['status'] : 'not_configured';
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

        return $states;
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
