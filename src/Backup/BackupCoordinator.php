<?php

declare(strict_types=1);

namespace LunvexMail\Backup;

use DateTimeImmutable;
use DateTimeZone;
use LunvexMail\Admin\AuditLogService;
use LunvexMail\Admin\EventLogger;
use LunvexMail\Admin\PolicyService;
use LunvexMail\Config\AppConfig;
use LunvexMail\Storage\FileStorage;
use LunvexMail\Storage\FilesystemProbeInterface;
use LunvexMail\Storage\NativeFilesystemProbe;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Coordinates local & encrypted remote backups, atomic background worker jobs,
 * integrity verification, retention protecting the last verified backup, and dry-run/verified restores.
 */
final class BackupCoordinator
{
    public const JOB_BACKUP_RUN = 'backup_run';
    public const JOB_RETRY_UPLOAD = 'backup_retry_upload';
    public const JOB_VERIFY_BACKUP = 'backup_verify';
    public const JOB_TEST_DESTINATION = 'backup_test_destination';
    public const JOB_RESTORE_DRY_RUN = 'backup_restore_dry_run';
    public const JOB_RESTORE_APPLY = 'backup_restore_apply';

    public const CATEGORY_SCHEDULED_DAILY = 'scheduled_daily';
    public const CATEGORY_SCHEDULED_WEEKLY = 'scheduled_weekly';
    public const CATEGORY_MANUAL_FULL = 'manual_full';
    public const CATEGORY_MANUAL_ESSENTIAL = 'manual_essential';
    public const CATEGORY_LEGACY_UNKNOWN = 'legacy_unknown';

    public const SCHEDULED_MAX_ATTEMPTS_PER_DAY = 2;
    public const SCHEDULED_RETRY_COOLDOWN_SECONDS = 900;

    /** @var null|(\Closure(): int) */
    private ?\Closure $clock;

    /**
     * @param null|callable(): int $clock
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly AppConfig $config,
        private readonly FileStorage $storage,
        private readonly PolicyService $policyService,
        private readonly BackupService $backupService,
        private readonly ?RcloneTransportInterface $rclone = null,
        private readonly ?EventLogger $events = null,
        private readonly ?AuditLogService $audit = null,
        private readonly FilesystemProbeInterface $probe = new NativeFilesystemProbe(),
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : null;
    }

    /**
     * Enqueues a manual or scheduled backup run without spawning external processes from PHP-FPM.
     *
     * @return array{backupId: int, backupUid: string, jobId: int}
     */
    public function enqueueBackup(
        ?int $ownerId,
        string $mode = BackupService::MODE_ESSENTIAL,
        string $triggerType = 'manual',
        string $scheduleTier = 'manual',
        ?bool $overrideUploadRemote = null,
        string $clientIp = '0.0.0.0',
    ): array {
        if (!in_array($mode, [BackupService::MODE_ESSENTIAL, BackupService::MODE_FULL], true)) {
            throw new RuntimeException('Invalid backup mode.');
        }

        $pol = $this->policyService->getEffectivePolicy()['backups'];
        $nowUnix = $this->nowUnix();
        $createdAtUtc = gmdate('Y-m-d H:i:s', $nowUnix);
        $backupUid = sprintf('%s-%s-%s', gmdate('Ymd\THis\Z', $nowUnix), $mode, bin2hex(random_bytes(4)));
        $uploadRemote = $overrideUploadRemote ?? (bool) $pol['remoteEnabled'];

        $this->pdo->beginTransaction();
        try {
            $insRun = $this->pdo->prepare(
                'INSERT INTO backup_runs (
                    backup_uid, trigger_type, mode, schedule_tier, local_status, remote_status, verify_status,
                    remote_destination_id, created_at
                 ) VALUES (
                    :uid, :trig, :mode, :tier, :lstat, :rstat, \'pending\', :rdest, :created_utc
                 )'
            );
            $insRun->execute([
                'uid' => $backupUid,
                'trig' => $triggerType,
                'mode' => $mode,
                'tier' => $scheduleTier,
                'lstat' => $pol['localEnabled'] ? 'pending' : 'none',
                'rstat' => $uploadRemote ? 'pending' : 'none',
                'rdest' => $uploadRemote ? 'gdrive_crypt' : null,
                'created_utc' => $createdAtUtc,
            ]);
            $backupId = (int) $this->pdo->lastInsertId();

            $jobId = $this->insertJob(
                self::JOB_BACKUP_RUN,
                [
                    'backupId' => $backupId,
                    'backupUid' => $backupUid,
                    'mode' => $mode,
                    'uploadRemote' => $uploadRemote,
                    'keepLocalCopy' => (bool) $pol['localEnabled'],
                ],
                $ownerId,
                max(1, (int) $pol['uploadRetries'] + 1)
            );

            $this->audit?->record($ownerId, 'backup.enqueue', 'backup_run', $backupUid, null, ['mode' => $mode, 'trigger' => $triggerType, 'uploadRemote' => $uploadRemote], $clientIp);
            $this->pdo->commit();

            return ['backupId' => $backupId, 'backupUid' => $backupUid, 'jobId' => $jobId];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function enqueueJob(string $jobType, array $payload, ?int $ownerId, int $maxAttempts = 2): int
    {
        $this->pdo->beginTransaction();
        try {
            $id = $this->insertJob($jobType, $payload, $ownerId, $maxAttempts);
            $this->pdo->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Checks schedule due in configured owner timezone and enqueues due scheduled backups / bounded retries.
     * Prevents both silently skipping today's schedule after a transient failure and infinite retry loops.
     */
    public function scheduleTick(): array
    {
        $pol = $this->policyService->getEffectivePolicy()['backups'];
        $enqueued = [];
        $status = 'idle';

        if (!empty($pol['scheduleEnabled'])) {
            $tz = new DateTimeZone((string) $pol['timezone']);
            $nowUtc = (new DateTimeImmutable('@' . $this->nowUnix()))->setTimezone(new DateTimeZone('UTC'));
            $localNow = $nowUtc->setTimezone($tz);
            $localHour = (int) $localNow->format('G');
            $localDow = (int) $localNow->format('w');

            if ($localHour >= (int) $pol['dailyHour']) {
                $isWeekly = ($localDow === (int) $pol['weeklyDay']);
                $tier = $isWeekly ? 'weekly' : 'daily';
                $mode = $isWeekly ? (string) $pol['weeklyMode'] : (string) $pol['dailyMode'];

                // Evaluate all scheduled runs in today's local window (UTC bounds)
                $utcTz = new DateTimeZone('UTC');
                $localDayStartUtc = $localNow->setTime(0, 0, 0)->setTimezone($utcTz)->format('Y-m-d H:i:s');
                $localDayEndUtc = $localNow->setTime(23, 59, 59)->setTimezone($utcTz)->format('Y-m-d H:i:s');
                $chk = $this->pdo->prepare(
                    'SELECT id, local_status, remote_status, verify_status, created_at, completed_at
                     FROM backup_runs
                     WHERE trigger_type = \'scheduled\' AND created_at >= :start_utc AND created_at <= :end_utc
                     ORDER BY id DESC'
                );
                $chk->execute(['start_utc' => $localDayStartUtc, 'end_utc' => $localDayEndUtc]);
                $todayRuns = $chk->fetchAll();

                $alreadyCovered = false;
                foreach ($todayRuns as $r) {
                    $ls = (string) ($r['local_status'] ?? '');
                    $rs = (string) ($r['remote_status'] ?? '');
                    $vs = (string) ($r['verify_status'] ?? '');
                    $archiveCreated = ($vs === 'passed')
                        && ($ls === 'verified' || in_array($rs, ['verified', 'uploaded', 'pending', 'uploading', 'failed'], true));
                    if (in_array($ls, ['pending', 'running'], true) || $archiveCreated) {
                        $alreadyCovered = true;
                        break;
                    }
                }

                if ($alreadyCovered) {
                    $status = 'already_covered';
                } elseif ($todayRuns === []) {
                    $enqueued[] = $this->enqueueBackup(null, $mode, 'scheduled', $tier);
                    $status = 'enqueued';
                } elseif (count($todayRuns) >= self::SCHEDULED_MAX_ATTEMPTS_PER_DAY) {
                    $status = 'retry_exhausted';
                } else {
                    $latest = $todayRuns[0];
                    $refTsRaw = (string) ($latest['completed_at'] ?? $latest['created_at'] ?? '');
                    $refTs = $refTsRaw !== '' ? strtotime($refTsRaw . ' UTC') : false;
                    $elapsed = $refTs !== false ? ($this->nowUnix() - $refTs) : self::SCHEDULED_RETRY_COOLDOWN_SECONDS;
                    if ($elapsed < self::SCHEDULED_RETRY_COOLDOWN_SECONDS) {
                        $status = 'cooldown_active';
                    } else {
                        $enqueued[] = $this->enqueueBackup(null, $mode, 'scheduled', $tier);
                        $status = 'retried';
                        $this->events?->log(
                            EventLogger::CHANNEL_BACKUP,
                            EventLogger::SEVERITY_WARNING,
                            'BACKUP_SCHEDULED_RETRY',
                            sprintf('Retrying failed scheduled %s (%s) backup after cooldown.', $tier, $mode),
                            ['attempt' => count($todayRuns) + 1, 'maxAttempts' => self::SCHEDULED_MAX_ATTEMPTS_PER_DAY]
                        );
                    }
                }
            }
        }

        return ['enqueuedScheduled' => $enqueued, 'status' => $status];
    }

    /**
     * Claims and executes up to $maxJobs queued jobs atomically under a MariaDB worker lock.
     *
     * @return list<array<string, mixed>>
     */
    public function processPendingJobs(int $maxJobs = 10): array
    {
        $lock = (int) $this->pdo->query("SELECT GET_LOCK('lunvex_backup_worker', 2)")->fetchColumn();
        if ($lock !== 1) {
            return [];
        }

        $processed = [];
        try {
            $this->saveSnapshotJson('backup_destination_local', [
                'writable' => is_dir($this->config->backupsPath) && is_writable($this->config->backupsPath),
                'checkedAtUtc' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
            for ($i = 0; $i < $maxJobs; $i++) {
                $job = $this->claimNextJob();
                if ($job === null) {
                    break;
                }
                $processed[] = $this->executeJob($job);
            }
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('lunvex_backup_worker')");
        }

        return $processed;
    }

    /**
     * @return array<string, mixed>
     */
    public function getUiSummary(int $limit = 30): array
    {
        $pol = $this->policyService->getEffectivePolicy()['backups'];
        $plan = $this->planRetention($pol);
        $anchors = $plan['anchors'] ?? [];
        $localGoodId = $anchors['localLastGoodId'] ?? null;
        $localFullId = $anchors['localLastFullId'] ?? null;
        $remoteGoodId = $anchors['remoteLastGoodId'] ?? null;
        $remoteFullId = $anchors['remoteLastFullId'] ?? null;

        $runs = $this->pdo->query(
            sprintf('SELECT * FROM backup_runs ORDER BY created_at DESC, id DESC LIMIT %d', max(1, min(100, $limit)))
        )->fetchAll();

        $formattedRuns = [];
        foreach ($runs as $row) {
            $runId = (int) $row['id'];
            $counts = is_string($row['counts_json']) ? json_decode($row['counts_json'], true) : null;
            $localPath = is_string($row['local_rel_path']) ? $this->resolveSafeLocalArchive($row['local_rel_path']) : null;
            $isLocalGood = $localGoodId === $runId;
            $isLocalFull = $localFullId === $runId;
            $isRemoteGood = $remoteGoodId === $runId;
            $isRemoteFull = $remoteFullId === $runId;
            $formattedRuns[] = [
                'id' => $runId,
                'backupUid' => (string) $row['backup_uid'],
                'triggerType' => (string) $row['trigger_type'],
                'mode' => (string) $row['mode'],
                'scheduleTier' => (string) $row['schedule_tier'],
                'category' => $this->classifyRunCategory($row),
                'localStatus' => (string) $row['local_status'],
                'remoteStatus' => (string) $row['remote_status'],
                'verifyStatus' => (string) $row['verify_status'],
                'downloadAvailable' => $localPath !== null && is_file($localPath),
                'remoteObjectName' => $row['remote_object_name'] !== null ? (string) $row['remote_object_name'] : null,
                'archiveBytes' => (int) $row['archive_bytes'],
                'archiveSha256' => $row['archive_sha256'] !== null ? (string) $row['archive_sha256'] : null,
                'counts' => is_array($counts) ? $counts : null,
                'lastError' => $row['last_error'] !== null ? (string) $row['last_error'] : null,
                'isProtectedLastGood' => $isLocalGood || $isLocalFull || $isRemoteGood || $isRemoteFull || (int) $row['is_protected_last_good'] === 1,
                'isProtectedLocalLastGood' => $isLocalGood,
                'isProtectedLocalLastFull' => $isLocalFull,
                'isProtectedRemoteLastGood' => $isRemoteGood,
                'isProtectedRemoteLastFull' => $isRemoteFull,
                'verifiedAtUtc' => $row['verified_at'] !== null ? str_replace(' ', 'T', (string) $row['verified_at']) . 'Z' : null,
                'createdAtUtc' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
                'completedAtUtc' => $row['completed_at'] !== null ? str_replace(' ', 'T', (string) $row['completed_at']) . 'Z' : null,
            ];
        }

        $jobs = $this->pdo->query(
            'SELECT id, job_type, status, error_message, result_json, attempts, max_attempts, created_at, started_at, finished_at
             FROM admin_jobs
             ORDER BY id DESC LIMIT 15'
        )->fetchAll();

        $formattedJobs = [];
        foreach ($jobs as $j) {
            $resJson = is_string($j['result_json']) ? json_decode($j['result_json'], true) : null;
            $formattedJobs[] = [
                'id' => (int) $j['id'],
                'jobType' => (string) $j['job_type'],
                'status' => (string) $j['status'],
                'errorMessage' => $j['error_message'] !== null ? (string) $j['error_message'] : null,
                'result' => is_array($resJson) ? $resJson : null,
                'attempts' => (int) $j['attempts'],
                'maxAttempts' => (int) $j['max_attempts'],
                'createdAtUtc' => str_replace(' ', 'T', (string) $j['created_at']) . 'Z',
                'finishedAtUtc' => $j['finished_at'] !== null ? str_replace(' ', 'T', (string) $j['finished_at']) . 'Z' : null,
            ];
        }

        $destStatus = $this->loadDestinationStatus();
        $localFree = $this->probe->getFreeSpace($this->config->backupsPath);
        $localTotal = $this->probe->getTotalSpace($this->config->backupsPath);

        $backupsPath = $this->config->backupsPath;
        $localConfigured = is_dir($backupsPath);
        $localReadable = $localConfigured && is_readable($backupsPath);
        $localWritableDirect = $localConfigured && is_writable($backupsPath);
        $localWorkerProbe = $this->loadSnapshotJson('backup_destination_local');
        $hasVerifiedLocalRun = false;
        foreach ($formattedRuns as $r) {
            if ($r['localStatus'] === 'verified') {
                $hasVerifiedLocalRun = true;
                break;
            }
        }
        $workerReportedWritable = is_array($localWorkerProbe) && array_key_exists('writable', $localWorkerProbe)
            ? (bool) $localWorkerProbe['writable']
            : null;
        $localWritable = $localWritableDirect || $workerReportedWritable === true || ($workerReportedWritable === null && $hasVerifiedLocalRun);
        $localStatus = ($localReadable && ($localWritable || $workerReportedWritable === null))
            ? 'connected'
            : 'unavailable';

        return [
            'runs' => $formattedRuns,
            'jobs' => $formattedJobs,
            'destinations' => [
                'local' => [
                    'configured' => $localConfigured,
                    'writable' => $localWritable,
                    'status' => $localStatus,
                    'path' => $backupsPath,
                    'freeBytes' => $localFree,
                    'totalBytes' => $localTotal,
                ],
                'gdrive_crypt' => $destStatus,
            ],
        ];
    }

    public function resolveSafeLocalArchive(?string $relPath): ?string
    {
        if ($relPath === null || $relPath === '') {
            return null;
        }
        if (preg_match('#^local/[a-zA-Z0-9._-]{6,100}\.tar\.gz$#', $relPath) !== 1 || str_contains($relPath, '..')) {
            return null;
        }
        return rtrim($this->config->backupsPath, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
    }

    public function findRunById(int $backupId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM backup_runs WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $backupId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function insertJob(string $jobType, array $payload, ?int $ownerId, int $maxAttempts): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO admin_jobs (job_type, status, payload_json, requested_by_owner_id, attempts, max_attempts, next_attempt_at, created_at)
             VALUES (:type, \'queued\', :payload, :owner_id, 0, :max_attempts, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
        );
        $stmt->execute([
            'type' => $jobType,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'owner_id' => $ownerId,
            'max_attempts' => max(1, $maxAttempts),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function claimNextJob(): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->query(
                'SELECT * FROM admin_jobs
                 WHERE status = \'queued\' AND next_attempt_at <= UTC_TIMESTAMP()
                 ORDER BY id ASC
                 LIMIT 1
                 FOR UPDATE'
            );
            $job = $stmt !== false ? $stmt->fetch() : false;
            if (!is_array($job)) {
                $this->pdo->commit();
                return null;
            }

            $upd = $this->pdo->prepare(
                'UPDATE admin_jobs
                 SET status = \'running\', attempts = attempts + 1, started_at = UTC_TIMESTAMP(), locked_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 900 SECOND)
                 WHERE id = :id'
            );
            $upd->execute(['id' => (int) $job['id']]);
            $this->pdo->commit();

            $job['attempts'] = (int) $job['attempts'] + 1;
            return $job;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function executeJob(array $job): array
    {
        $jobId = (int) $job['id'];
        $jobType = (string) $job['job_type'];
        $payload = json_decode((string) ($job['payload_json'] ?? '{}'), true);
        if (!is_array($payload)) {
            $payload = [];
        }

        try {
            $result = match ($jobType) {
                self::JOB_TEST_DESTINATION => $this->runTestDestinationJob(),
                self::JOB_BACKUP_RUN => $this->runCreateAndUploadJob($payload),
                self::JOB_RETRY_UPLOAD => $this->runRetryUploadJob($payload),
                self::JOB_VERIFY_BACKUP => $this->runVerifyJob($payload),
                self::JOB_RESTORE_DRY_RUN => $this->runRestoreDryRunJob($payload),
                self::JOB_RESTORE_APPLY => $this->runRestoreApplyJob($payload),
                default => throw new RuntimeException('Unknown worker job type: ' . $jobType),
            };

            $upd = $this->pdo->prepare(
                'UPDATE admin_jobs SET status = \'succeeded\', result_json = :res, error_message = NULL, finished_at = UTC_TIMESTAMP() WHERE id = :id'
            );
            $upd->execute([
                'res' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'id' => $jobId,
            ]);

            return ['jobId' => $jobId, 'jobType' => $jobType, 'status' => 'succeeded', 'result' => $result];
        } catch (Throwable $e) {
            $errMsg = mb_substr($e->getMessage(), 0, 500);
            $attempts = (int) $job['attempts'];
            $maxAttempts = (int) $job['max_attempts'];
            $canRetry = ($jobType === self::JOB_RETRY_UPLOAD) && $attempts < $maxAttempts;

            $upd = $this->pdo->prepare(
                'UPDATE admin_jobs
                 SET status = :st,
                     error_message = :err,
                     next_attempt_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL :delay SECOND),
                     finished_at = CASE WHEN :finished = 1 THEN UTC_TIMESTAMP() ELSE NULL END
                 WHERE id = :id'
            );
            $upd->execute([
                'st' => $canRetry ? 'queued' : 'failed',
                'err' => $errMsg,
                'delay' => min(900, 60 * $attempts),
                'finished' => $canRetry ? 0 : 1,
                'id' => $jobId,
            ]);

            $this->events?->log(EventLogger::CHANNEL_BACKUP, EventLogger::SEVERITY_ERROR, 'BACKUP_JOB_FAILED', $errMsg, ['jobId' => $jobId, 'jobType' => $jobType]);
            return ['jobId' => $jobId, 'jobType' => $jobType, 'status' => $canRetry ? 'requeued' : 'failed', 'error' => $errMsg];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runTestDestinationJob(): array
    {
        $res = $this->rclone !== null
            ? $this->rclone->testDestination()
            : [
                'ok' => false,
                'status' => 'not_configured',
                'remoteName' => null,
                'quotaTotalBytes' => null,
                'quotaUsedBytes' => null,
                'quotaFreeBytes' => null,
                'error' => 'rclone transport is unavailable.',
            ];
        $res['checkedAtUtc'] = gmdate('Y-m-d\TH:i:s\Z');
        $this->saveDestinationStatus($res);

        $this->events?->log(
            EventLogger::CHANNEL_BACKUP,
            $res['ok'] ? EventLogger::SEVERITY_INFO : EventLogger::SEVERITY_WARNING,
            $res['ok'] ? 'BACKUP_REMOTE_CONNECTED' : 'BACKUP_REMOTE_UNAVAILABLE',
            $res['ok'] ? 'Google Drive encrypted backup destination verified.' : (string) ($res['error'] ?? 'Remote check failed.'),
            ['status' => $res['status']]
        );

        return $res;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function runCreateAndUploadJob(array $payload): array
    {
        $backupId = (int) ($payload['backupId'] ?? 0);
        $backupUid = (string) ($payload['backupUid'] ?? '');
        $mode = (string) ($payload['mode'] ?? BackupService::MODE_ESSENTIAL);
        $uploadRemote = (bool) ($payload['uploadRemote'] ?? false);
        $keepLocalCopy = array_key_exists('keepLocalCopy', $payload) ? (bool) $payload['keepLocalCopy'] : true;
        $pol = $this->policyService->getEffectivePolicy();
        $reserveBytes = (int) $pol['storage']['diskReserveBytes'];
        $backupsPol = $pol['backups'];

        $this->pdo->prepare('UPDATE backup_runs SET local_status = \'running\' WHERE id = :id')->execute(['id' => $backupId]);

        $freeSpace = $this->probe->getFreeSpace($this->config->backupsPath);
        if ($freeSpace !== null && $freeSpace < $reserveBytes) {
            $err = sprintf('Insufficient disk space in %s preserving OS reserve (%d free < %d reserve).', $this->config->backupsPath, $freeSpace, $reserveBytes);
            $this->pdo->prepare('UPDATE backup_runs SET local_status = \'failed\', verify_status = \'failed\', last_error = :err, completed_at = UTC_TIMESTAMP() WHERE id = :id')
                ->execute(['err' => $err, 'id' => $backupId]);
            throw new RuntimeException($err);
        }

        // 1. Build and verify local archive cleanly BEFORE attempting remote upload
        try {
            $packed = $this->backupService->createVerifiedArchive($this->config->backupsPath, $backupUid, $mode);
        } catch (Throwable $e) {
            $this->pdo->prepare('UPDATE backup_runs SET local_status = \'failed\', verify_status = \'failed\', last_error = :err, completed_at = UTC_TIMESTAMP() WHERE id = :id')
                ->execute(['err' => mb_substr($e->getMessage(), 0, 500), 'id' => $backupId]);
            throw $e;
        }
        $localStatus = $keepLocalCopy ? 'verified' : 'none';

        $this->pdo->prepare(
            'UPDATE backup_runs
             SET local_status = :lstat,
                 verify_status = \'passed\',
                 local_rel_path = :rel,
                 archive_bytes = :bytes,
                 archive_sha256 = :sha,
                 counts_json = :counts,
                 verified_at = UTC_TIMESTAMP()
             WHERE id = :id'
        )->execute([
            'lstat' => $localStatus,
            'rel' => $keepLocalCopy ? $packed['relPath'] : null,
            'bytes' => $packed['archiveBytes'],
            'sha' => $packed['archiveSha256'],
            'counts' => json_encode($packed['counts'], JSON_THROW_ON_ERROR),
            'id' => $backupId,
        ]);

        // 2. Remote encrypted upload (isolated failure handling: NEVER harms local verified archive!)
        $remoteStatus = 'none';
        $remoteObj = null;
        $lastErr = null;
        if ($uploadRemote) {
            $this->pdo->prepare('UPDATE backup_runs SET remote_status = \'uploading\' WHERE id = :id')->execute(['id' => $backupId]);
            $up = $this->rclone !== null
                ? $this->rclone->uploadVerifiedArchive($packed['archivePath'], $packed['archiveSha256'], $backupUid, (bool) $backupsPol['verifyAfterUpload'])
                : ['ok' => false, 'remoteObjectName' => null, 'verified' => false, 'error' => 'rclone transport unavailable'];

            if ($up['ok']) {
                $remoteStatus = $up['verified'] ? 'verified' : 'uploaded';
                $remoteObj = $up['remoteObjectName'];
            } else {
                $remoteStatus = 'failed';
                $lastErr = (string) ($up['error'] ?? 'Remote upload failed');
                $this->events?->log(EventLogger::CHANNEL_BACKUP, EventLogger::SEVERITY_WARNING, 'BACKUP_REMOTE_UPLOAD_FAILED', $lastErr, ['backupUid' => $backupUid]);
                if ((int) $backupsPol['uploadRetries'] > 0 && $keepLocalCopy) {
                    $this->enqueueJob(self::JOB_RETRY_UPLOAD, ['backupId' => $backupId], null, (int) $backupsPol['uploadRetries']);
                }
            }
        }

        if (!$keepLocalCopy && is_file($packed['archivePath'])) {
            if ($up['ok'] ?? false) {
                @unlink($packed['archivePath']);
                @unlink($packed['archivePath'] . '.sha256');
            } else {
                // Never delete the only local copy if remote upload failed!
                $localStatus = 'verified';
                $this->pdo->prepare('UPDATE backup_runs SET local_status = \'verified\', local_rel_path = :rel WHERE id = :id')
                    ->execute(['rel' => $packed['relPath'], 'id' => $backupId]);
            }
        }

        $this->pdo->prepare(
            'UPDATE backup_runs
             SET remote_status = :rstat,
                 remote_object_name = :robj,
                 last_error = :err,
                 completed_at = UTC_TIMESTAMP()
             WHERE id = :id'
        )->execute([
            'rstat' => $remoteStatus,
            'robj' => $remoteObj,
            'err' => $lastErr,
            'id' => $backupId,
        ]);

        // 3. Refresh last-good protections & apply configured retention
        $this->applyRetention($backupsPol);

        $this->events?->log(
            EventLogger::CHANNEL_BACKUP,
            $lastErr === null ? EventLogger::SEVERITY_INFO : EventLogger::SEVERITY_WARNING,
            'BACKUP_COMPLETED',
            sprintf('Backup %s (%s) completed. Local=%s Remote=%s', $backupUid, $mode, $localStatus, $remoteStatus),
            ['backupUid' => $backupUid, 'archiveBytes' => $packed['archiveBytes']]
        );

        return [
            'backupUid' => $backupUid,
            'localStatus' => $localStatus,
            'remoteStatus' => $remoteStatus,
            'archiveBytes' => $packed['archiveBytes'],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function runRetryUploadJob(array $payload): array
    {
        $backupId = (int) ($payload['backupId'] ?? 0);
        $run = $this->findRunById($backupId);
        if ($run === null) {
            throw new RuntimeException('Backup run not found for retry upload.');
        }

        $archivePath = $this->resolveSafeLocalArchive($run['local_rel_path'] !== null ? (string) $run['local_rel_path'] : null);
        if ($archivePath === null || !is_file($archivePath)) {
            throw new RuntimeException('Local backup archive missing on disk for remote retry.');
        }

        $pol = $this->policyService->getEffectivePolicy()['backups'];
        $this->pdo->prepare('UPDATE backup_runs SET remote_status = \'uploading\' WHERE id = :id')->execute(['id' => $backupId]);

        $up = $this->rclone !== null
            ? $this->rclone->uploadVerifiedArchive($archivePath, (string) $run['archive_sha256'], (string) $run['backup_uid'], (bool) $pol['verifyAfterUpload'])
            : ['ok' => false, 'remoteObjectName' => null, 'verified' => false, 'error' => 'rclone unavailable'];

        if (!$up['ok']) {
            $err = (string) ($up['error'] ?? 'Remote upload retry failed');
            $this->pdo->prepare('UPDATE backup_runs SET remote_status = \'failed\', last_error = :err WHERE id = :id')
                ->execute(['err' => $err, 'id' => $backupId]);
            throw new RuntimeException($err);
        }

        $remoteStatus = $up['verified'] ? 'verified' : 'uploaded';
        $this->pdo->prepare('UPDATE backup_runs SET remote_status = :rs, remote_object_name = :ro, last_error = NULL WHERE id = :id')
            ->execute(['rs' => $remoteStatus, 'ro' => $up['remoteObjectName'], 'id' => $backupId]);
        $this->applyRetention($pol);

        return ['backupUid' => (string) $run['backup_uid'], 'remoteStatus' => $remoteStatus];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    /**
     * Resolves an existing local archive or fetches and SHA-verifies the remote archive into a temporary file.
     *
     * @param array<string, mixed> $run
     * @return array{path: string, tempDownload: ?string}
     */
    private function acquireArchiveSource(array $run, string $tempPrefix): array
    {
        $localArchive = $this->resolveSafeLocalArchive($run['local_rel_path'] !== null ? (string) $run['local_rel_path'] : null);
        if ($localArchive !== null && is_file($localArchive)) {
            return ['path' => $localArchive, 'tempDownload' => null];
        }

        if (!empty($run['remote_object_name']) && $this->rclone !== null) {
            $tempDownload = sys_get_temp_dir() . '/' . $tempPrefix . bin2hex(random_bytes(5)) . '.tar.gz';
            $dl = $this->rclone->downloadAndVerify((string) $run['remote_object_name'], (string) $run['archive_sha256'], $tempDownload);
            if (!$dl['ok']) {
                if (is_file($tempDownload)) {
                    @unlink($tempDownload);
                }
                throw new RuntimeException((string) ($dl['error'] ?? 'Remote archive download failed.'));
            }
            return ['path' => $tempDownload, 'tempDownload' => $tempDownload];
        }

        throw new RuntimeException('Neither local archive nor verified remote object exists for this backup run.');
    }

    private function runVerifyJob(array $payload): array
    {
        $backupId = (int) ($payload['backupId'] ?? 0);
        $run = $this->findRunById($backupId);
        if ($run === null) {
            throw new RuntimeException('Backup run not found.');
        }

        $tempDownload = null;
        try {
            $src = $this->acquireArchiveSource($run, 'lunvex_ver_');
            $targetToVerify = $src['path'];
            $tempDownload = $src['tempDownload'];

            $actualArchiveSha = (string) hash_file('sha256', $targetToVerify);
            if (!empty($run['archive_sha256']) && !hash_equals((string) $run['archive_sha256'], $actualArchiveSha)) {
                throw new RuntimeException('Archive SHA-256 verification failed.');
            }

            $preview = $this->backupService->inspectArchive($targetToVerify, true);
            if (!($preview['completenessVerified'] ?? false)) {
                $warnings = $preview['warnings'] ?? ['Backup archive failed completeness validation.'];
                throw new RuntimeException('Archive integrity checksum matched, but completeness verification failed: ' . implode('; ', $warnings));
            }

            $updSql = 'UPDATE backup_runs SET verify_status = \'passed\', verified_at = UTC_TIMESTAMP(), last_error = NULL';
            if ($tempDownload !== null && in_array((string) $run['remote_status'], ['uploaded', 'failed', 'verified'], true)) {
                $updSql .= ', remote_status = \'verified\'';
            }
            $updSql .= ' WHERE id = :id';
            $this->pdo->prepare($updSql)->execute(['id' => $backupId]);

            $this->events?->log(EventLogger::CHANNEL_BACKUP, EventLogger::SEVERITY_INFO, 'BACKUP_VERIFIED', 'Backup integrity & completeness verification passed for ' . $run['backup_uid']);
            return [
                'backupUid' => (string) $run['backup_uid'],
                'verified' => true,
                'bytesIntegrityVerified' => true,
                'completenessVerified' => true,
                'restoreDrillTested' => false,
                'preview' => $preview,
            ];
        } catch (Throwable $e) {
            $this->pdo->prepare('UPDATE backup_runs SET verify_status = \'failed\', last_error = :err WHERE id = :id')
                ->execute(['err' => mb_substr($e->getMessage(), 0, 500), 'id' => $backupId]);
            throw $e;
        } finally {
            if ($tempDownload !== null && is_file($tempDownload)) {
                @unlink($tempDownload);
            }
        }
    }

    /**
     * Validates archive byte integrity and manifest completeness cleanly without claiming live DB restore execution.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function runRestoreDryRunJob(array $payload): array
    {
        $backupId = (int) ($payload['backupId'] ?? 0);
        $run = $this->findRunById($backupId);
        if ($run === null) {
            throw new RuntimeException('Backup run not found.');
        }

        $tempDownload = null;
        try {
            $src = $this->acquireArchiveSource($run, 'lunvex_dry_');
            $targetToInspect = $src['path'];
            $tempDownload = $src['tempDownload'];

            $actualArchiveSha = (string) hash_file('sha256', $targetToInspect);
            if (!empty($run['archive_sha256']) && !hash_equals((string) $run['archive_sha256'], $actualArchiveSha)) {
                throw new RuntimeException('Archive SHA-256 verification failed.');
            }

            $preview = $this->backupService->inspectArchive($targetToInspect, true);
            $complete = (bool) ($preview['completenessVerified'] ?? false);
            if (!$complete) {
                $warnMsg = implode('; ', $preview['warnings'] ?? ['Incomplete or legacy backup archive.']);
                $this->pdo->prepare('UPDATE backup_runs SET verify_status = \'failed\', last_error = :err WHERE id = :id')
                    ->execute(['err' => mb_substr($warnMsg, 0, 500), 'id' => $backupId]);
            } else {
                $updSql = 'UPDATE backup_runs SET verify_status = \'passed\', verified_at = COALESCE(verified_at, UTC_TIMESTAMP()), last_error = NULL';
                if ($tempDownload !== null && in_array((string) $run['remote_status'], ['uploaded', 'failed', 'verified'], true)) {
                    $updSql .= ', remote_status = \'verified\'';
                }
                $updSql .= ' WHERE id = :id';
                $this->pdo->prepare($updSql)->execute(['id' => $backupId]);
            }

            return [
                'backupUid' => (string) $run['backup_uid'],
                'dryRun' => true,
                'bytesIntegrityVerified' => true,
                'completenessVerified' => $complete,
                'legacyFormat' => (bool) ($preview['legacyFormat'] ?? false),
                'missingTables' => $preview['missingTables'] ?? [],
                'legacyUnverifiedTables' => $preview['legacyUnverifiedTables'] ?? [],
                'warnings' => $preview['warnings'] ?? [],
                'counts' => $preview['counts'] ?? [],
                'restoreDrillTested' => false,
                'restoreDrillNote' => 'Dry-run checks archive SHA-256 and manifest completeness; run bin/restore.php into an isolated test DB for full restore drill verification.',
            ];
        } catch (Throwable $e) {
            $this->pdo->prepare('UPDATE backup_runs SET verify_status = \'failed\', last_error = :err WHERE id = :id')
                ->execute(['err' => mb_substr($e->getMessage(), 0, 500), 'id' => $backupId]);
            throw $e;
        } finally {
            if ($tempDownload !== null && is_file($tempDownload)) {
                @unlink($tempDownload);
            }
        }
    }

    /**
     * Resolves explicit integrity verification state ('pending' | 'passed' | 'failed') for Restore / Preview.
     * Only considers explicit verify or restore-dry-run jobs so unopened archives show 'pending' instead of 'unknown'.
     *
     * @param array<string, mixed> $run
     * @return array{status: string, checkedAtUtc: ?string, error: ?string}
     */
    public function getLatestIntegrityCheckForRun(array $run): array
    {
        $backupId = (int) ($run['id'] ?? 0);
        $latestJob = null;

        try {
            $stmt = $this->pdo->prepare(
                'SELECT id, job_type, status, payload_json, result_json, error_message, finished_at
                 FROM admin_jobs
                 WHERE job_type IN (:t1, :t2) AND status IN (\'succeeded\', \'failed\')
                 ORDER BY id DESC
                 LIMIT 100'
            );
            $stmt->execute([
                't1' => self::JOB_VERIFY_BACKUP,
                't2' => self::JOB_RESTORE_DRY_RUN,
            ]);
            foreach ($stmt->fetchAll() as $job) {
                $payload = is_string($job['payload_json'] ?? null) ? json_decode($job['payload_json'], true) : null;
                if (is_array($payload) && (int) ($payload['backupId'] ?? 0) === $backupId) {
                    $latestJob = $job;
                    break;
                }
            }
        } catch (Throwable) {
            $latestJob = null;
        }

        $verifyStatus = (string) ($run['verify_status'] ?? 'pending');
        if ($verifyStatus === 'failed' || ($latestJob !== null && (string) ($latestJob['status'] ?? '') === 'failed')) {
            $err = null;
            if ($latestJob !== null && is_string($latestJob['error_message'] ?? null) && trim($latestJob['error_message']) !== '') {
                $err = (string) $latestJob['error_message'];
            } elseif (is_string($run['last_error'] ?? null) && trim($run['last_error']) !== '') {
                $err = (string) $run['last_error'];
            }
            $checkedAt = $latestJob !== null && $latestJob['finished_at'] !== null
                ? str_replace(' ', 'T', (string) $latestJob['finished_at']) . 'Z'
                : null;
            return [
                'status' => 'failed',
                'checkedAtUtc' => $checkedAt,
                'error' => $err,
            ];
        }

        if ($verifyStatus === 'passed' && $latestJob !== null && (string) ($latestJob['status'] ?? '') === 'succeeded') {
            $res = is_string($latestJob['result_json'] ?? null) ? json_decode($latestJob['result_json'], true) : null;
            $bytesOk = is_array($res) && !empty($res['bytesIntegrityVerified']);
            if ($bytesOk) {
                $checkedAt = $latestJob['finished_at'] !== null
                    ? str_replace(' ', 'T', (string) $latestJob['finished_at']) . 'Z'
                    : ($run['verified_at'] !== null ? str_replace(' ', 'T', (string) $run['verified_at']) . 'Z' : null);
                return [
                    'status' => 'passed',
                    'checkedAtUtc' => $checkedAt,
                    'error' => null,
                ];
            }
        }

        return [
            'status' => 'pending',
            'checkedAtUtc' => null,
            'error' => null,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function runRestoreApplyJob(array $payload): array
    {
        $backupId = (int) ($payload['backupId'] ?? 0);
        $wipe = (bool) ($payload['wipe'] ?? false);
        $allowIncomplete = (bool) ($payload['allowIncomplete'] ?? false);
        $overwritePolicies = (bool) ($payload['overwritePolicies'] ?? false);
        $run = $this->findRunById($backupId);
        if ($run === null) {
            throw new RuntimeException('Backup run not found.');
        }

        $localArchive = $this->resolveSafeLocalArchive($run['local_rel_path'] !== null ? (string) $run['local_rel_path'] : null);
        if (!$this->isStorageWritableForRestore()) {
            $hintTarget = $localArchive ?? $this->config->backupsPath . '/local/' . (string) $run['backup_uid'] . '.tar.gz';
            throw new RuntimeException(
                'Isolated backup worker cannot overwrite live mail storage under ReadOnlyPaths. '
                . 'Run verified restore in maintenance mode as user lunvex/root: php bin/restore.php --from=' . $hintTarget . ($wipe ? ' --wipe' : '')
            );
        }
        $tempDownload = null;
        try {
            $src = $this->acquireArchiveSource($run, 'lunvex_res_');
            $source = $src['path'];
            $tempDownload = $src['tempDownload'];

            $restored = $this->backupService->restoreBackup($source, $wipe, [
                'allowIncomplete' => $allowIncomplete,
                'preserveExistingPolicies' => !$overwritePolicies,
            ]);
            $this->events?->log(EventLogger::CHANNEL_BACKUP, EventLogger::SEVERITY_WARNING, 'BACKUP_RESTORED', 'Restored backup ' . $run['backup_uid'], $restored);
            return ['backupUid' => (string) $run['backup_uid'], 'restored' => $restored];
        } finally {
            if ($tempDownload !== null && is_file($tempDownload)) {
                @unlink($tempDownload);
            }
        }
    }

    /**
     * Classifies a backup_runs row into one of the four independent retention categories or 'legacy_unknown'.
     *
     * @param array<string, mixed> $row
     */
    public function classifyRunCategory(array $row): string
    {
        $trigger = (string) ($row['trigger_type'] ?? '');
        $tier = (string) ($row['schedule_tier'] ?? '');
        $mode = (string) ($row['mode'] ?? '');

        if (!in_array($mode, [BackupService::MODE_ESSENTIAL, BackupService::MODE_FULL], true)) {
            return self::CATEGORY_LEGACY_UNKNOWN;
        }

        if ($trigger === 'scheduled') {
            return match ($tier) {
                'weekly' => self::CATEGORY_SCHEDULED_WEEKLY,
                'daily' => self::CATEGORY_SCHEDULED_DAILY,
                default => self::CATEGORY_LEGACY_UNKNOWN,
            };
        }

        if ($trigger === 'manual' && $tier === 'manual') {
            return $mode === BackupService::MODE_FULL
                ? self::CATEGORY_MANUAL_FULL
                : self::CATEGORY_MANUAL_ESSENTIAL;
        }

        return self::CATEGORY_LEGACY_UNKNOWN;
    }

    /**
     * Pure non-mutating retention planner shared identically by dry-run previews and applyRetention().
     *
     * @param array<string, mixed> $pol
     * @return array<string, mixed>
     */
    public function dryRunRetention(array $pol, bool $allowPruneLegacy = false): array
    {
        $plan = $this->planRetention($pol, $allowPruneLegacy);
        unset(
            $plan['rowsById'],
            $plan['localKeepIds'],
            $plan['localPruneIds'],
            $plan['remoteKeepIds'],
            $plan['remotePruneIds']
        );
        return $plan;
    }

    /**
     * Computes exact Keep/Prune decisions across all 4 categories independently for Local and Cloud.
     *
     * @param array<string, mixed> $pol
     * @return array<string, mixed>
     */
    public function planRetention(array $pol, bool $allowPruneLegacy = false): array
    {
        $rows = $this->pdo->query('SELECT * FROM backup_runs ORDER BY created_at DESC, id DESC')->fetchAll();
        $tz = new DateTimeZone((string) ($pol['timezone'] ?? 'UTC'));

        $localPlan = $this->planSideRetention(
            $rows,
            'local',
            max(1, (int) ($pol['localKeepDaily'] ?? 7)),
            max(0, (int) ($pol['localKeepWeekly'] ?? 4)),
            max(0, (int) ($pol['localKeepManualFull'] ?? 3)),
            max(0, (int) ($pol['localKeepManualEssential'] ?? 1)),
            $tz,
            $allowPruneLegacy
        );

        $remotePlan = $this->planSideRetention(
            $rows,
            'remote',
            max(1, (int) ($pol['remoteKeepDaily'] ?? 30)),
            max(0, (int) ($pol['remoteKeepWeekly'] ?? 12)),
            max(0, (int) ($pol['remoteKeepManualFull'] ?? 10)),
            max(0, (int) ($pol['remoteKeepManualEssential'] ?? 3)),
            $tz,
            $allowPruneLegacy
        );

        return [
            'dryRun' => true,
            'evaluatedAtUtc' => gmdate('Y-m-d\TH:i:s\Z', $this->nowUnix()),
            'allowPruneLegacy' => $allowPruneLegacy,
            'timezone' => $tz->getName(),
            'policy' => [
                'localKeepDaily' => max(1, (int) ($pol['localKeepDaily'] ?? 7)),
                'localKeepWeekly' => max(0, (int) ($pol['localKeepWeekly'] ?? 4)),
                'localKeepManualFull' => max(0, (int) ($pol['localKeepManualFull'] ?? 3)),
                'localKeepManualEssential' => max(0, (int) ($pol['localKeepManualEssential'] ?? 1)),
                'remoteKeepDaily' => max(1, (int) ($pol['remoteKeepDaily'] ?? 30)),
                'remoteKeepWeekly' => max(0, (int) ($pol['remoteKeepWeekly'] ?? 12)),
                'remoteKeepManualFull' => max(0, (int) ($pol['remoteKeepManualFull'] ?? 10)),
                'remoteKeepManualEssential' => max(0, (int) ($pol['remoteKeepManualEssential'] ?? 3)),
            ],
            'anchors' => [
                'localLastGoodId' => $localPlan['lastGoodId'],
                'localLastFullId' => $localPlan['lastFullId'],
                'remoteLastGoodId' => $remotePlan['lastGoodId'],
                'remoteLastFullId' => $remotePlan['lastFullId'],
            ],
            'summary' => [
                'totalRuns' => count($rows),
                'localKeepCount' => count($localPlan['keep']),
                'localPruneCount' => count($localPlan['prune']),
                'remoteKeepCount' => count($remotePlan['keep']),
                'remotePruneCount' => count($remotePlan['prune']),
                'legacyPreservedCount' => $localPlan['legacyPreservedCount'] + $remotePlan['legacyPreservedCount'],
            ],
            'local' => [
                'keep' => $localPlan['keep'],
                'prune' => $localPlan['prune'],
            ],
            'remote' => [
                'keep' => $remotePlan['keep'],
                'prune' => $remotePlan['prune'],
            ],
            'localKeepIds' => $localPlan['keepIds'],
            'localPruneIds' => $localPlan['pruneIds'],
            'remoteKeepIds' => $remotePlan['keepIds'],
            'remotePruneIds' => $remotePlan['pruneIds'],
            'rowsById' => $this->indexRowsById($rows),
        ];
    }

    /**
     * Retains 4 independent backup categories while ALWAYS protecting the latest verified backup and latest verified
     * Full backup separately for Local and Cloud, preserving archives awaiting upload, and protecting legacy records.
     *
     * @param array<string, mixed> $pol
     */
    public function applyRetention(array $pol, bool $allowPruneLegacy = false): array
    {
        $plan = $this->planRetention($pol, $allowPruneLegacy);
        $anchors = $plan['anchors'];
        $protectedIds = array_values(array_unique(array_filter([
            $anchors['localLastGoodId'],
            $anchors['localLastFullId'],
            $anchors['remoteLastGoodId'],
            $anchors['remoteLastFullId'],
        ])));

        $this->pdo->exec('UPDATE backup_runs SET is_protected_last_good = 0');
        if ($protectedIds !== []) {
            $ph = implode(',', array_fill(0, count($protectedIds), '?'));
            $this->pdo->prepare("UPDATE backup_runs SET is_protected_last_good = 1 WHERE id IN ({$ph})")->execute($protectedIds);
        }

        $rowsById = $plan['rowsById'];
        $prunedLocal = 0;
        foreach ($plan['localPruneIds'] as $id) {
            $row = $rowsById[$id] ?? null;
            if ($row === null || $row['local_status'] !== 'verified') {
                continue;
            }
            $path = $this->resolveSafeLocalArchive($row['local_rel_path'] !== null ? (string) $row['local_rel_path'] : null);
            if ($path !== null && is_file($path)) {
                @unlink($path);
                @unlink($path . '.sha256');
            }
            $this->pdo->prepare('UPDATE backup_runs SET local_status = \'pruned\', local_rel_path = NULL WHERE id = :id')->execute(['id' => $id]);
            $prunedLocal++;
        }

        $prunedRemote = 0;
        foreach ($plan['remotePruneIds'] as $id) {
            $row = $rowsById[$id] ?? null;
            if (
                $row === null
                || !in_array((string) $row['remote_status'], ['verified', 'uploaded'], true)
                || empty($row['remote_object_name'])
                || $this->rclone === null
            ) {
                continue;
            }
            if ($this->rclone->deleteRemoteObject((string) $row['remote_object_name'])) {
                $this->pdo->prepare('UPDATE backup_runs SET remote_status = \'pruned\' WHERE id = :id')->execute(['id' => $id]);
                $prunedRemote++;
            }
        }

        return [
            'prunedLocal' => $prunedLocal,
            'prunedRemote' => $prunedRemote,
            'summary' => $plan['summary'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rowsDesc
     * @return array<string, mixed>
     */
    private function planSideRetention(
        array $rowsDesc,
        string $side,
        int $keepDaily,
        int $keepWeekly,
        int $keepManualFull,
        int $keepManualEssential,
        DateTimeZone $tz,
        bool $allowPruneLegacy,
    ): array {
        $present = [];
        foreach ($rowsDesc as $row) {
            $isPresent = $side === 'local'
                ? ((string) ($row['local_status'] ?? '') === 'verified')
                : in_array((string) ($row['remote_status'] ?? ''), ['verified', 'uploaded'], true);
            if ($isPresent) {
                $present[] = $row;
            }
        }

        // Parse timestamps once and classify strictly
        $meta = [];
        foreach ($present as $row) {
            $id = (int) $row['id'];
            $cat = $this->classifyRunCategory($row);
            $vs = (string) ($row['verify_status'] ?? 'pending');
            $createdRaw = trim((string) ($row['created_at'] ?? ''));
            try {
                $dtUtc = new DateTimeImmutable($createdRaw !== '' ? $createdRaw : 'now', new DateTimeZone('UTC'));
            } catch (Throwable) {
                $dtUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            }
            $localDt = $dtUtc->setTimezone($tz);
            $meta[$id] = [
                'row' => $row,
                'category' => $cat,
                'verified' => ($vs === 'passed'),
                'classified' => ($cat !== self::CATEGORY_LEGACY_UNKNOWN),
                'dayKey' => $localDt->format('Y-m-d'),
                'weekKey' => $localDt->format('o-\WW'),
                'epoch' => $dtUtc->getTimestamp(),
            ];
        }

        // Order descending by actual timestamp then ID DESC for deterministic protection/slot selection
        usort($present, static function (array $a, array $b) use ($meta): int {
            $ma = $meta[(int) $a['id']];
            $mb = $meta[(int) $b['id']];
            if ($ma['epoch'] !== $mb['epoch']) {
                return $mb['epoch'] <=> $ma['epoch'];
            }
            return (int) $b['id'] <=> (int) $a['id'];
        });

        // Anchors: newest verified + newest verified Full (verified & classified preferred; unverified never displace!)
        $lastGoodId = null;
        $lastFullId = null;
        foreach ($present as $row) {
            $id = (int) $row['id'];
            $m = $meta[$id];
            if (!$m['verified'] || !$m['classified']) {
                continue;
            }
            if ($lastGoodId === null) {
                $lastGoodId = $id;
            }
            if ($lastFullId === null && (string) ($row['mode'] ?? '') === BackupService::MODE_FULL) {
                $lastFullId = $id;
            }
        }
        // Fallback if only legacy verified archives exist
        if ($lastGoodId === null || $lastFullId === null) {
            foreach ($present as $row) {
                $id = (int) $row['id'];
                if (!$meta[$id]['verified']) {
                    continue;
                }
                if ($lastGoodId === null) {
                    $lastGoodId = $id;
                }
                if ($lastFullId === null && (string) ($row['mode'] ?? '') === BackupService::MODE_FULL) {
                    $lastFullId = $id;
                }
            }
        }

        $slotReasons = []; // id => list<string>

        // 1. Scheduled Weekly slots (exclusively verified scheduled_weekly runs, 1 per ISO week)
        if ($keepWeekly > 0) {
            $weeklyWinners = []; // weekKey => id
            foreach ($present as $row) {
                $id = (int) $row['id'];
                $m = $meta[$id];
                if (!$m['verified'] || $m['category'] !== self::CATEGORY_SCHEDULED_WEEKLY) {
                    continue;
                }
                $wk = $m['weekKey'];
                if (!isset($weeklyWinners[$wk])) {
                    $weeklyWinners[$wk] = $id;
                } else {
                    $prevRow = $meta[$weeklyWinners[$wk]]['row'];
                    if ((string) ($prevRow['mode'] ?? '') !== BackupService::MODE_FULL && (string) ($row['mode'] ?? '') === BackupService::MODE_FULL) {
                        $weeklyWinners[$wk] = $id;
                    }
                }
            }
            $slotIdx = 0;
            foreach ($weeklyWinners as $winId) {
                $slotIdx++;
                if ($slotIdx > $keepWeekly) {
                    break;
                }
                $slotReasons[$winId][] = sprintf('weekly_slot_%d_of_%d', $slotIdx, $keepWeekly);
            }
        }

        // 2. Scheduled Daily slots (1 scheduled run per dayKey; weekly preferred over daily on same day)
        $dailyWinners = []; // dayKey => id
        foreach ($present as $row) {
            $id = (int) $row['id'];
            $m = $meta[$id];
            if (!$m['verified'] || !in_array($m['category'], [self::CATEGORY_SCHEDULED_DAILY, self::CATEGORY_SCHEDULED_WEEKLY], true)) {
                continue;
            }
            $dk = $m['dayKey'];
            if (!isset($dailyWinners[$dk])) {
                $dailyWinners[$dk] = $id;
            } else {
                $prevMeta = $meta[$dailyWinners[$dk]];
                $prevIsWeekly = $prevMeta['category'] === self::CATEGORY_SCHEDULED_WEEKLY;
                $currIsWeekly = $m['category'] === self::CATEGORY_SCHEDULED_WEEKLY;
                if (!$prevIsWeekly && $currIsWeekly) {
                    $dailyWinners[$dk] = $id;
                }
            }
        }
        $dailyIdx = 0;
        foreach ($dailyWinners as $winId) {
            $dailyIdx++;
            if ($dailyIdx > $keepDaily) {
                break;
            }
            $slotReasons[$winId][] = sprintf('daily_slot_%d_of_%d', $dailyIdx, $keepDaily);
        }

        // 3. Manual Full slots (independent per-run count; multiple manual full backups same day preserved)
        if ($keepManualFull > 0) {
            $mfIdx = 0;
            foreach ($present as $row) {
                $id = (int) $row['id'];
                $m = $meta[$id];
                if (!$m['verified'] || $m['category'] !== self::CATEGORY_MANUAL_FULL) {
                    continue;
                }
                $mfIdx++;
                if ($mfIdx > $keepManualFull) {
                    break;
                }
                $slotReasons[$id][] = sprintf('manual_full_slot_%d_of_%d', $mfIdx, $keepManualFull);
            }
        }

        // 4. Manual Essential slots (independent per-run count)
        if ($keepManualEssential > 0) {
            $meIdx = 0;
            foreach ($present as $row) {
                $id = (int) $row['id'];
                $m = $meta[$id];
                if (!$m['verified'] || $m['category'] !== self::CATEGORY_MANUAL_ESSENTIAL) {
                    continue;
                }
                $meIdx++;
                if ($meIdx > $keepManualEssential) {
                    break;
                }
                $slotReasons[$id][] = sprintf('manual_essential_slot_%d_of_%d', $meIdx, $keepManualEssential);
            }
        }

        $keepList = [];
        $pruneList = [];
        $keepIds = [];
        $pruneIds = [];
        $legacyPreservedCount = 0;

        foreach ($present as $row) {
            $id = (int) $row['id'];
            $m = $meta[$id];
            $reasons = [];

            if ($lastGoodId === $id) {
                $reasons[] = 'protected_last_good_' . $side;
            }
            if ($lastFullId === $id) {
                $reasons[] = 'protected_last_full_' . $side;
            }
            foreach ($slotReasons[$id] ?? [] as $sr) {
                $reasons[] = $sr;
            }
            if ($side === 'local' && in_array((string) ($row['remote_status'] ?? ''), ['pending', 'uploading', 'failed'], true)) {
                $reasons[] = 'awaiting_remote_upload';
            }

            $action = 'keep';
            if ($reasons === []) {
                if (!$m['classified']) {
                    if ($allowPruneLegacy) {
                        $action = 'prune';
                        $reasons[] = 'legacy_unclassified_explicit_prune';
                    } else {
                        $action = 'keep';
                        $reasons[] = 'legacy_unclassified_preserved';
                        $legacyPreservedCount++;
                    }
                } elseif (!$m['verified']) {
                    if ($allowPruneLegacy) {
                        $action = 'prune';
                        $reasons[] = 'unverified_explicit_prune';
                    } else {
                        $action = 'keep';
                        $reasons[] = 'unverified_or_failed_preserved';
                        $legacyPreservedCount++;
                    }
                } else {
                    $action = 'prune';
                    $reasons[] = 'exceeds_' . $m['category'] . '_retention';
                }
            }

            $item = [
                'id' => $id,
                'backupUid' => (string) $row['backup_uid'],
                'createdAtUtc' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
                'triggerType' => (string) $row['trigger_type'],
                'scheduleTier' => (string) $row['schedule_tier'],
                'mode' => (string) $row['mode'],
                'category' => $m['category'],
                'localStatus' => (string) $row['local_status'],
                'remoteStatus' => (string) $row['remote_status'],
                'verifyStatus' => (string) $row['verify_status'],
                'archiveBytes' => (int) ($row['archive_bytes'] ?? 0),
                'action' => $action,
                'reasons' => $reasons,
            ];

            if ($action === 'keep') {
                $keepList[] = $item;
                $keepIds[] = $id;
            } else {
                $pruneList[] = $item;
                $pruneIds[] = $id;
            }
        }

        return [
            'lastGoodId' => $lastGoodId,
            'lastFullId' => $lastFullId,
            'keep' => $keepList,
            'prune' => $pruneList,
            'keepIds' => $keepIds,
            'pruneIds' => $pruneIds,
            'legacyPreservedCount' => $legacyPreservedCount,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function indexRowsById(array $rows): array
    {
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
        }
        return $byId;
    }

    private function nowUnix(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    /**
     * @return array<string, mixed>
     */
    private function loadDestinationStatus(): array
    {
        $configured = $this->rclone !== null
            ? $this->rclone->isConfigured()
            : ($this->config->rcloneRemote !== null && $this->config->rcloneRemote !== '');

        if (!$configured) {
            return [
                'configured' => false,
                'status' => 'not_configured',
                'remoteName' => null,
                'quotaTotalBytes' => null,
                'quotaUsedBytes' => null,
                'quotaFreeBytes' => null,
                'checkedAtUtc' => null,
                'error' => null,
            ];
        }

        $decoded = $this->loadSnapshotJson('backup_destination_gdrive');
        if (is_array($decoded)) {
            $decoded['configured'] = true;
            return $decoded;
        }

        return [
            'configured' => true,
            'status' => 'configured_untested',
            'remoteName' => $this->config->rcloneRemote !== null ? explode(':', $this->config->rcloneRemote, 2)[0] . ':' : 'gdrive-crypt:',
            'quotaTotalBytes' => null,
            'quotaUsedBytes' => null,
            'quotaFreeBytes' => null,
            'checkedAtUtc' => null,
            'error' => null,
        ];
    }

    /**
     * @param array<string, mixed> $status
     */
    private function saveDestinationStatus(array $status): void
    {
        $this->saveSnapshotJson('backup_destination_gdrive', $status);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadSnapshotJson(string $snapshotKey): ?array
    {
        try {
            $stmt = $this->pdo->prepare('SELECT payload_json FROM collector_snapshots WHERE snapshot_key = :k LIMIT 1');
            $stmt->execute(['k' => $snapshotKey]);
            $raw = $stmt->fetchColumn();
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        } catch (Throwable) {
            // Fall through cleanly
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function saveSnapshotJson(string $snapshotKey, array $payload): void
    {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO collector_snapshots (snapshot_key, payload_json, collected_at)
                 VALUES (:k, :json, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), collected_at = UTC_TIMESTAMP()'
            );
            $stmt->execute([
                'k' => $snapshotKey,
                'json' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        } catch (Throwable) {
            // Best-effort worker destination telemetry
        }
    }

    public function isStorageWritableForRestore(): bool
    {
        return is_dir($this->config->storagePath) && is_writable($this->config->storagePath);
    }
}
