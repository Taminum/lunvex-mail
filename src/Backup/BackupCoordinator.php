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
    ) {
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
        $backupUid = sprintf('%s-%s-%s', gmdate('Ymd\THis\Z'), $mode, bin2hex(random_bytes(4)));
        $uploadRemote = $overrideUploadRemote ?? (bool) $pol['remoteEnabled'];

        $this->pdo->beginTransaction();
        try {
            $insRun = $this->pdo->prepare(
                'INSERT INTO backup_runs (
                    backup_uid, trigger_type, mode, schedule_tier, local_status, remote_status, verify_status,
                    remote_destination_id, created_at
                 ) VALUES (
                    :uid, :trig, :mode, :tier, :lstat, :rstat, \'pending\', :rdest, UTC_TIMESTAMP()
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
     * Checks schedule due in configured owner timezone and enqueues due scheduled backups / retries.
     */
    public function scheduleTick(): array
    {
        $pol = $this->policyService->getEffectivePolicy()['backups'];
        $enqueued = [];

        if (!empty($pol['scheduleEnabled'])) {
            $tz = new DateTimeZone((string) $pol['timezone']);
            $localNow = new DateTimeImmutable('now', $tz);
            $localHour = (int) $localNow->format('G');
            $localDow = (int) $localNow->format('w');

            if ($localHour >= (int) $pol['dailyHour']) {
                $isWeekly = ($localDow === (int) $pol['weeklyDay']);
                $tier = $isWeekly ? 'weekly' : 'daily';
                $mode = $isWeekly ? (string) $pol['weeklyMode'] : (string) $pol['dailyMode'];

                // Check if any scheduled run already created today in owner's local timezone
                $localDayStartUtc = $localNow->setTime(0, 0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $chk = $this->pdo->prepare(
                    'SELECT COUNT(*) FROM backup_runs WHERE trigger_type = \'scheduled\' AND created_at >= :start_utc'
                );
                $chk->execute(['start_utc' => $localDayStartUtc]);
                if ((int) $chk->fetchColumn() === 0) {
                    $enqueued[] = $this->enqueueBackup(null, $mode, 'scheduled', $tier);
                }
            }
        }

        return ['enqueuedScheduled' => $enqueued];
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
        $runs = $this->pdo->query(
            sprintf('SELECT * FROM backup_runs ORDER BY id DESC LIMIT %d', max(1, min(100, $limit)))
        )->fetchAll();

        $formattedRuns = [];
        foreach ($runs as $row) {
            $counts = is_string($row['counts_json']) ? json_decode($row['counts_json'], true) : null;
            $localPath = is_string($row['local_rel_path']) ? $this->resolveSafeLocalArchive($row['local_rel_path']) : null;
            $formattedRuns[] = [
                'id' => (int) $row['id'],
                'backupUid' => (string) $row['backup_uid'],
                'triggerType' => (string) $row['trigger_type'],
                'mode' => (string) $row['mode'],
                'scheduleTier' => (string) $row['schedule_tier'],
                'localStatus' => (string) $row['local_status'],
                'remoteStatus' => (string) $row['remote_status'],
                'verifyStatus' => (string) $row['verify_status'],
                'downloadAvailable' => $localPath !== null && is_file($localPath),
                'remoteObjectName' => $row['remote_object_name'] !== null ? (string) $row['remote_object_name'] : null,
                'archiveBytes' => (int) $row['archive_bytes'],
                'archiveSha256' => $row['archive_sha256'] !== null ? (string) $row['archive_sha256'] : null,
                'counts' => is_array($counts) ? $counts : null,
                'lastError' => $row['last_error'] !== null ? (string) $row['last_error'] : null,
                'isProtectedLastGood' => (int) $row['is_protected_last_good'] === 1,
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
        } finally {
            if ($tempDownload !== null && is_file($tempDownload)) {
                @unlink($tempDownload);
            }
        }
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
     * Retains daily/weekly GFS slots while ALWAYS protecting the latest verified local and latest verified remote backup,
     * as well as any local copy still awaiting a pending/failed remote upload.
     *
     * @param array<string, mixed> $pol
     */
    public function applyRetention(array $pol): array
    {
        $rows = $this->pdo->query('SELECT * FROM backup_runs ORDER BY id DESC')->fetchAll();
        $tz = new DateTimeZone((string) ($pol['timezone'] ?? 'UTC'));

        $latestVerifiedLocalId = null;
        $latestVerifiedRemoteId = null;
        foreach ($rows as $row) {
            if ($latestVerifiedLocalId === null && $row['local_status'] === 'verified') {
                $latestVerifiedLocalId = (int) $row['id'];
            }
            if ($latestVerifiedRemoteId === null && in_array((string) $row['remote_status'], ['verified', 'uploaded'], true)) {
                $latestVerifiedRemoteId = (int) $row['id'];
            }
        }

        $this->pdo->exec('UPDATE backup_runs SET is_protected_last_good = 0');
        $protectedIds = array_values(array_unique(array_filter([$latestVerifiedLocalId, $latestVerifiedRemoteId])));
        if ($protectedIds !== []) {
            $ph = implode(',', array_fill(0, count($protectedIds), '?'));
            $this->pdo->prepare("UPDATE backup_runs SET is_protected_last_good = 1 WHERE id IN ({$ph})")->execute($protectedIds);
        }

        $localKeepIds = $this->selectGfsKeepIds(
            array_filter($rows, static fn (array $r): bool => $r['local_status'] === 'verified'),
            (int) ($pol['localKeepDaily'] ?? 7),
            (int) ($pol['localKeepWeekly'] ?? 4),
            $tz,
            $latestVerifiedLocalId
        );
        $remoteKeepIds = $this->selectGfsKeepIds(
            array_filter($rows, static fn (array $r): bool => in_array((string) $r['remote_status'], ['verified', 'uploaded'], true)),
            (int) ($pol['remoteKeepDaily'] ?? 30),
            (int) ($pol['remoteKeepWeekly'] ?? 12),
            $tz,
            $latestVerifiedRemoteId
        );

        $prunedLocal = 0;
        $prunedRemote = 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $awaitingRemoteUpload = in_array((string) $row['remote_status'], ['pending', 'uploading', 'failed'], true);
            if ($row['local_status'] === 'verified' && !isset($localKeepIds[$id]) && !$awaitingRemoteUpload) {
                $path = $this->resolveSafeLocalArchive($row['local_rel_path'] !== null ? (string) $row['local_rel_path'] : null);
                if ($path !== null && is_file($path)) {
                    @unlink($path);
                    @unlink($path . '.sha256');
                }
                $this->pdo->prepare('UPDATE backup_runs SET local_status = \'pruned\', local_rel_path = NULL WHERE id = :id')->execute(['id' => $id]);
                $prunedLocal++;
            }

            if (in_array((string) $row['remote_status'], ['verified', 'uploaded'], true) && !isset($remoteKeepIds[$id]) && !empty($row['remote_object_name']) && $this->rclone !== null) {
                if ($this->rclone->deleteRemoteObject((string) $row['remote_object_name'])) {
                    $this->pdo->prepare('UPDATE backup_runs SET remote_status = \'pruned\' WHERE id = :id')->execute(['id' => $id]);
                    $prunedRemote++;
                }
            }
        }

        return ['prunedLocal' => $prunedLocal, 'prunedRemote' => $prunedRemote];
    }

    /**
     * @param array<int, array<string, mixed>> $candidatesSortedDesc
     * @return array<int, true>
     */
    private function selectGfsKeepIds(
        array $candidatesSortedDesc,
        int $keepDaily,
        int $keepWeekly,
        DateTimeZone $tz,
        ?int $alwaysProtectId,
    ): array {
        $keep = [];
        if ($alwaysProtectId !== null) {
            $keep[$alwaysProtectId] = true;
        }

        $dailyDays = [];
        $weeklyBuckets = [];
        foreach ($candidatesSortedDesc as $row) {
            $id = (int) $row['id'];
            $dt = new DateTimeImmutable((string) $row['created_at'] . ' UTC');
            $localDt = $dt->setTimezone($tz);
            $dayKey = $localDt->format('Y-m-d');
            $weekKey = $localDt->format('o-\WW');

            if (!isset($dailyDays[$dayKey]) && count($dailyDays) < max(1, $keepDaily)) {
                $dailyDays[$dayKey] = true;
                $keep[$id] = true;
            }
            if ($keepWeekly > 0 && !isset($weeklyBuckets[$weekKey]) && count($weeklyBuckets) < $keepWeekly) {
                $weeklyBuckets[$weekKey] = true;
                $keep[$id] = true;
            }
        }

        return $keep;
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
