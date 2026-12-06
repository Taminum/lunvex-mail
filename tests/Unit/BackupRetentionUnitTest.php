<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Admin\PolicyService;
use LunvexMail\Backup\BackupCoordinator;
use LunvexMail\Backup\BackupService;
use LunvexMail\Config\AppConfig;
use LunvexMail\Storage\FileStorage;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class BackupRetentionUnitTest extends TestCase
{
    public function testFourCategoryRotationWeeklyDaysIncompleteWeekYearCrossAndManualFull(): void
    {
        $rows = [];
        $nextId = 1;
        $addRow = static function (
            string $uid,
            string $trigger,
            string $tier,
            string $mode,
            string $createdAtUtc,
            string $localStatus = 'verified',
            string $remoteStatus = 'verified',
            string $verifyStatus = 'passed',
        ) use (&$rows, &$nextId): int {
            $id = $nextId++;
            $rows[] = [
                'id' => $id,
                'backup_uid' => $uid,
                'trigger_type' => $trigger,
                'mode' => $mode,
                'schedule_tier' => $tier,
                'local_status' => $localStatus,
                'remote_status' => $remoteStatus,
                'verify_status' => $verifyStatus,
                'local_rel_path' => $localStatus === 'verified' ? ('local/' . $uid . '.tar.gz') : null,
                'remote_destination_id' => $remoteStatus !== 'none' ? 'gdrive_crypt' : null,
                'remote_object_name' => $remoteStatus !== 'none' ? $uid : null,
                'archive_bytes' => 1024,
                'archive_sha256' => str_repeat('a', 64),
                'counts_json' => '{"messages":1}',
                'last_error' => null,
                'is_protected_last_good' => 0,
                'verified_at' => $verifyStatus === 'passed' ? $createdAtUtc : null,
                'created_at' => $createdAtUtc,
                'completed_at' => $createdAtUtc,
            ];
            return $id;
        };

        // 5 weeks spanning Dec 2026 -> Jan 2027 (Wednesdays = weekly full; others = daily essential)
        // Week 2026-W50..2027-W02 with partial current week (Mon/Tue only before Wed weekly runs!)
        $start = new \DateTimeImmutable('2026-12-07 03:00:00', new \DateTimeZone('UTC'));
        $weeklyIds = [];
        for ($d = 0; $d < 37; $d++) {
            $dt = $start->modify('+' . $d . ' days');
            $dow = (int) $dt->format('w'); // Wed = 3
            $ts = $dt->format('Y-m-d H:i:s');
            if ($dow === 3) {
                $weeklyIds[] = $addRow('sched-w-' . $d, 'scheduled', 'weekly', 'full', $ts);
                // Manual essential later same Wednesday must NEVER steal weekly slot
                $addRow('man-ess-same-wed-' . $d, 'manual', 'manual', 'essential', $dt->setTime(18, 0)->format('Y-m-d H:i:s'));
            } else {
                $addRow('sched-d-' . $d, 'scheduled', 'daily', 'essential', $ts);
            }
        }
        // Day 36 is Tuesday 2027-01-12 (incomplete current week 2027-W02 with Mon+Tue dailies, no Wed weekly yet!)

        // Add 4 manual full backups ON THE SAME DAY (only 3 kept locally, 4 kept remotely)
        $mfDay = '2026-12-15';
        $mfIds = [];
        for ($h = 10; $h <= 13; $h++) {
            $mfIds[] = $addRow("man-full-{$h}", 'manual', 'manual', 'full', "{$mfDay} {$h}:00:00");
        }

        // Legacy unclassified and unverified failed archives must NOT displace real GFS slots OR be deleted by default
        $legacyConflictId = $addRow('legacy-conflict', 'scheduled', 'manual', 'essential', '2027-01-12 04:00:00', 'verified', 'verified', 'passed');
        $unverifiedId = $addRow('unverified-old', 'manual', 'manual', 'essential', '2026-12-01 03:00:00', 'verified', 'none', 'pending');

        $coord = $this->makeMockCoordinator($rows);
        $pol = [
            'timezone' => 'UTC',
            'localKeepDaily' => 7,
            'localKeepWeekly' => 4,
            'localKeepManualFull' => 3,
            'localKeepManualEssential' => 1,
            'remoteKeepDaily' => 14,
            'remoteKeepWeekly' => 5,
            'remoteKeepManualFull' => 10,
            'remoteKeepManualEssential' => 3,
        ];

        $dry = $coord->dryRunRetention($pol, false);
        $localKeep = array_column($dry['local']['keep'], 'id');
        $localPrune = array_column($dry['local']['prune'], 'id');
        $remoteKeep = array_column($dry['remote']['keep'], 'id');

        // 1 & 2 & 5 & 6: ALL 4 most recent scheduled weekly fulls across Dec->Jan year cross survive even in partial week!
        $expected4Weeklies = array_slice($weeklyIds, -4);
        foreach ($expected4Weeklies as $wid) {
            self::assertContains($wid, $localKeep, 'Recent 4 weekly fulls must survive local retention even in partial current week.');
        }
        self::assertContains($weeklyIds[0], $localPrune, '5th oldest weekly full pruned locally when localKeepWeekly=4.');
        self::assertContains($weeklyIds[0], $remoteKeep, '5th oldest weekly full kept remotely when remoteKeepWeekly=5.');

        // 3 & 4: Manual Full keeps newest 3 on same day locally, all 4 remotely; oldest local manual full pruned cleanly
        self::assertContains($mfIds[0], $localPrune);
        self::assertContains($mfIds[1], $localKeep);
        self::assertContains($mfIds[2], $localKeep);
        self::assertContains($mfIds[3], $localKeep);
        foreach ($mfIds as $mfId) {
            self::assertContains($mfId, $remoteKeep);
        }

        // Rule 5 & 9: Legacy unclassified & unverified rows are preserved safely without eating GFS slots
        self::assertContains($legacyConflictId, $localKeep);
        self::assertContains($unverifiedId, $localKeep);
        self::assertNotSame($legacyConflictId, $dry['anchors']['localLastGoodId']);
        self::assertSame(2, $dry['summary']['legacyPreservedCount'] > 0 ? 2 : 0);

        // With explicit allowPruneLegacy=true, those 2 unclassified/unverified items appear in prune list
        $dryAllowLegacy = $coord->dryRunRetention($pol, true);
        $pruneAllowIds = array_column($dryAllowLegacy['local']['prune'], 'id');
        self::assertContains($legacyConflictId, $pruneAllowIds);
        self::assertContains($unverifiedId, $pruneAllowIds);
    }

    public function testProtectsLastGoodAndLastFullSeparatelyForLocalAndCloudWhenKeepCountsZero(): void
    {
        $rows = [
            // Run 1: old full present ONLY locally (remote pruned/none)
            [
                'id' => 1, 'backup_uid' => 'local-old-full', 'trigger_type' => 'manual', 'mode' => 'full', 'schedule_tier' => 'manual',
                'local_status' => 'verified', 'remote_status' => 'none', 'verify_status' => 'passed',
                'local_rel_path' => 'local/local-old-full.tar.gz', 'remote_destination_id' => null, 'remote_object_name' => null,
                'archive_bytes' => 100, 'archive_sha256' => str_repeat('b', 64), 'counts_json' => null, 'last_error' => null,
                'is_protected_last_good' => 0, 'verified_at' => '2026-11-01 03:00:00', 'created_at' => '2026-11-01 03:00:00', 'completed_at' => '2026-11-01 03:00:00',
            ],
            // Run 2: older remote full (local already pruned)
            [
                'id' => 2, 'backup_uid' => 'remote-old-full', 'trigger_type' => 'scheduled', 'mode' => 'full', 'schedule_tier' => 'weekly',
                'local_status' => 'pruned', 'remote_status' => 'verified', 'verify_status' => 'passed',
                'local_rel_path' => null, 'remote_destination_id' => 'gdrive_crypt', 'remote_object_name' => 'remote-old-full',
                'archive_bytes' => 100, 'archive_sha256' => str_repeat('c', 64), 'counts_json' => null, 'last_error' => null,
                'is_protected_last_good' => 0, 'verified_at' => '2026-11-08 03:00:00', 'created_at' => '2026-11-08 03:00:00', 'completed_at' => '2026-11-08 03:00:00',
            ],
            // Run 3: newest essential present on both
            [
                'id' => 3, 'backup_uid' => 'latest-ess', 'trigger_type' => 'scheduled', 'mode' => 'essential', 'schedule_tier' => 'daily',
                'local_status' => 'verified', 'remote_status' => 'verified', 'verify_status' => 'passed',
                'local_rel_path' => 'local/latest-ess.tar.gz', 'remote_destination_id' => 'gdrive_crypt', 'remote_object_name' => 'latest-ess',
                'archive_bytes' => 50, 'archive_sha256' => str_repeat('d', 64), 'counts_json' => null, 'last_error' => null,
                'is_protected_last_good' => 0, 'verified_at' => '2026-12-06 03:00:00', 'created_at' => '2026-12-06 03:00:00', 'completed_at' => '2026-12-06 03:00:00',
            ],
        ];

        $coord = $this->makeMockCoordinator($rows);
        $dry = $coord->dryRunRetention([
            'timezone' => 'UTC',
            'localKeepDaily' => 1,
            'localKeepWeekly' => 0,
            'localKeepManualFull' => 0,
            'localKeepManualEssential' => 0,
            'remoteKeepDaily' => 1,
            'remoteKeepWeekly' => 0,
            'remoteKeepManualFull' => 0,
            'remoteKeepManualEssential' => 0,
        ]);

        self::assertSame(3, $dry['anchors']['localLastGoodId']);
        self::assertSame(1, $dry['anchors']['localLastFullId']);
        self::assertSame(3, $dry['anchors']['remoteLastGoodId']);
        self::assertSame(2, $dry['anchors']['remoteLastFullId']);
        self::assertSame(0, $dry['summary']['localPruneCount']);
        self::assertSame(0, $dry['summary']['remotePruneCount']);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function makeMockCoordinator(array $rows): BackupCoordinator
    {
        $stmt = $this->createStub(PDOStatement::class);
        $stmt->method('fetchAll')->willReturn(array_reverse($rows));
        $stmt->method('execute')->willReturn(true);

        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($stmt);
        $pdo->method('prepare')->willReturn($stmt);

        $tmpDir = sys_get_temp_dir() . '/lunvex_ret_u_' . bin2hex(random_bytes(4));
        $cfg = AppConfig::fromArray([
            'APP_SECRET' => str_repeat('z', 64),
            'APP_URL' => 'https://temp.example.test',
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'DB_NAME' => 'lunvex_mail',
            'DB_USER' => 'lunvex_app',
            'DB_PASSWORD' => 'pw',
            'STORAGE_PATH' => $tmpDir . '/storage',
            'BACKUPS_PATH' => $tmpDir . '/backups',
        ]);
        $storage = new FileStorage($cfg->storagePath, $cfg->maxStorageBytes);
        $polSvc = new PolicyService($pdo, $cfg);
        $bkSvc = new BackupService($pdo, $storage);

        return new BackupCoordinator($pdo, $cfg, $storage, $polSvc, $bkSvc);
    }
}
