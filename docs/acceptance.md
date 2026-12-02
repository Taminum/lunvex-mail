# Acceptance Verification Report

This report records automated and browser verification results for **Lunvex Mail**, covering the accepted `v1.0.0` baseline and the **`v1.1.0-rc.2`** release candidate.

## Environment Tested (`v1.1.0-rc.2`)

- **OS / Services:** Isolated Docker test host (`docker/compose.test.yml`) running **Ubuntu 24.04 LTS**, **Nginx**, **PHP-FPM 8.3.6**, **Postfix** (`postfix-mysql` + `pipe` transport), **MariaDB 10.11**, and unprivileged system accounts **`lunvex`** (web/ingest/cleanup/collector) and **`lunvex-backup`** (`Group=lunvex-backup`, `SupplementaryGroups=lunvex`).
- **PHP Matrix:** Full PHPUnit `Unit` + `Integration` suite executed on **PHP 8.3.6**, plus PHPUnit `Unit` suite executed on **PHP 8.5.13**.
- **Browser Engine:** Playwright **Firefox** headless (`1920x1080`, `1440x900`, `1280x800`, `1024x768`, and `390x844` mobile) verifying `0` `pageerror`, `0` `console.error`, and `0` external outbound requests.

## Automated Test Results (`v1.1.0-rc.2`)

| Suite / Check | Environment | Result |
| --- | --- | --- |
| Composer validation (`composer validate --strict`) | `composer:2` | `./composer.json is valid`; `--no-dev` platform check green |
| PHP syntax lint (`php -l`) across `src`, `bin`, `public`, `tests` | PHP 8.3.6 CLI | Clean (`0` errors) |
| Full PHPUnit (`Unit` + `Integration`) | PHP 8.3.6 + MariaDB 10.11 | `OK (40 tests, 312 assertions)` |
| Unit PHPUnit (`--testsuite Unit`) | PHP 8.5.13 CLI | `OK (32 tests, 148 assertions)` |
| OS POSIX Isolation & Atomic OAuth Rewrite Drill | Ubuntu 24.04 (`lunvex` vs `lunvex-backup`) | Confirmed `lunvex` not in `lunvex-backup`; `cat` & `fopen()` on `/etc/lunvex-mail/rclone/rclone.conf` (`0700`/`0600`) denied for `lunvex`; `lunvex-backup` atomic `mktemp + chmod 0600 + mv` rewrite passed; `worker.php --run-now --mode=essential` archive readable by `lunvex` (`0640`), `staging/` (`0700`) blocked, `backups/` (`2750`) non-writable for `lunvex` |
| Systemd Unit & Timer Hardening Check | `deploy/systemd/*.service` | Confirmed `User=lunvex-backup`, `Group=lunvex-backup`, `SupplementaryGroups=lunvex`, `UMask=0027`, `ReadOnlyPaths=/var/lib/lunvex-mail /opt/lunvex-mail/app`, `ReadWritePaths=/var/backups/lunvex-mail /etc/lunvex-mail/rclone`; `lunvex-collector.service` `User=lunvex` with `ReadOnlyPaths=/etc/postfix /etc/lunvex-mail` |
| Upgrade, Mandatory `REVOKE` DDL & Rollback Drill | MariaDB 10.11 (`lunvex_drill` from `v1.0.0` `001`) | Applied `002..004`; revoked `CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW` from `lunvex_app`; verified CRUD-only `bin/migrate.php` (`appliedMigrations: []`); simulated `v1.0.0` rollback delivery + delete + hanging reservation; ran `bin/quota-reconcile.php --purge-all-reservations --json` -> `ok: true`, `deletedMessages: 0`, `reconciledCommittedBytes: 102`, `clearedReservations: 1`, `activeReservationsRemaining: 0` |
| Host Collector PHP 8.3 & PHP 8.5 Support | `bin/collector.php` + PHPUnit | Auto-detected `php8.3-fpm.service` when unset and honored `PHP_FPM_SERVICE=php8.5-fpm.service` |
| Live Preflight Split (`--verify-db --verify-ingest` vs `--verify-worker`) | `lunvex` & `lunvex-backup` | Both `lunvex` (`--verify-db --verify-ingest`) and `lunvex-backup` (`--verify-worker`) passed `ok: true` under `2750`/`0700`/`0600` POSIX separation |
| Postfix transient failure retry (`EX_TEMPFAIL`) | Ubuntu 24.04 + `bin/ingest.php` | Missing `.env` / DB boundary exits with `75` (`EX_TEMPFAIL`) |
| Nginx, Postfix SMTP & Firefox E2E (`run_stage_f_e2e.py` + `verify_rc2_overview.py`) | Docker test host + Firefox headless | Passed with `0` console/page errors: Nginx isolation, SMTP rejections, importmap nonce + `?v=` asset cache-busting, OTP `739104`/`619402`, balanced 2-column `Overview` (`582px` + `582px`), `System` showing `php8.3-fpm.service`, `Backups` `Connected` local store + isolated `/etc/lunvex-mail/rclone/rclone.conf` notice, and HTTP `200` gzip archive download via PHP-FPM |

## Verification Highlights

### 1. Codebase Independence & Licensing
- Repository remains strictly clean-room under MIT (`LICENSE` preserves the pre-publication copyright placeholder pending final confirmation before any public release); all runtime/dev dependencies stay locked in `composer.lock` and listed in [dependencies.md](dependencies.md) and [../THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md).

### 2. Upgrade Continuity, Maintenance Window & Worker Isolation
- Forward-only SQL migrations `002_v110_policy_and_quota.sql`, `003_v110_backups_and_jobs.sql`, and `004_v110_antispam_and_telemetry.sql` preserve all `v1.0.0` owners, `never` aliases (`expires_at IS NULL`), pinned mail, and owner settings.
- [../UPDATE_HANDOFF.md](../UPDATE_HANDOFF.md) mandates pausing `postfix`, `lunvex-cleanup.timer`, and `php*-fpm` during upgrades, running `bin/migrate.php`, immediately revoking temporary DDL privileges from `lunvex_app`, granting new table rights to `lunvex_ingest`, switching systemd timers cleanly, and running `bin/quota-reconcile.php --purge-all-reservations --json` if re-upgrading after a `v1.0.0` rollback.
- `php-fpm` (`lunvex`) remains isolated from shell invocation, systemd control, and Google Drive `rclone.conf` credentials (`/etc/lunvex-mail/rclone/rclone.conf` owned `0700`/`0600` by `lunvex-backup:lunvex-backup`, without shared group access). Backup archives written by `lunvex-backup` into `local/` align group ownership (`lunvex`, `0640`) for authorized owner downloads while `NativeFilesystemProbe::getDirectorySizeBytes()` skips `0700` `staging/` safely via `CATCH_GET_CHILD`.

### 3. Concurrent Ingest & Storage Quota Integrity
- `StorageQuotaService` and `DeliveryService` enforce canonical InnoDB locking order (`storage_usage_counters(id=1)` before `storage_reservations`) plus bounded retry on `40001`/`1213`/`1205`, validated across multi-email concurrent Postfix SMTP deliveries with `0` deadlocks and `0` leftover queue entries.
- `StorageQuotaService::reconcileQuotaState()` (invoked via `bin/quota-reconcile.php` and `POST /api/admin/storage/recalculate`) reconciles `committed_bytes` against disk usage and clears stale reservations without deleting messages, attachments, or address records.

### 4. Visual Inspection (`v1.1.0-rc.2`, Dark Theme)
- Visually inspected fresh rendered Firefox screenshots (`stagef_admin_overview_dark.png`, `rc2_admin_overview_dark.png`, `stagef_admin_backups_dark.png`, `stagef_admin_system_dark.png`), confirming `Effective mail limits` and `Service & queue health` sit side-by-side (`582px` each) on `#admin/overview`, `v1.1.0-rc.2` + `php8.3-fpm.service` appear on `#admin/system`, and `Local directory archive store` shows `Connected` on `#admin/backups`. Updated [screenshots/admin-overview-dark.png](screenshots/admin-overview-dark.png).

## Pending Pre-Publication / Live VPS Acceptance Gates (`v1.1.0`)

- **Live VPS `v1.0.0 -> v1.1.0-rc.2` upgrade & external SMTP verification:** Execute the maintenance-window upgrade steps in [../UPDATE_HANDOFF.md](../UPDATE_HANDOFF.md), confirm `lunvex` cannot read `/etc/lunvex-mail/rclone/rclone.conf`, verify external provider delivery and Spam quarantine behavior, and confirm systemd timers.
- **Isolated Google Drive (`rclone crypt`) recovery drill:** Provision `/etc/lunvex-mail/rclone/rclone.conf` (`0700`/`0600` `lunvex-backup:lunvex-backup`) per [backups-rclone.md](backups-rclone.md), verify encrypted upload/download/decrypt/checksum restoration in isolation, and store `crypt` keys offline before promoting stable `v1.1.0`.
- **Public publication hold:** Updating [../LICENSE](../LICENSE) copyright attribution, creating public GitHub Releases, and changing the private `lunvex-mail` GitHub repository visibility remain intentionally deferred pending explicit owner sign-off.
