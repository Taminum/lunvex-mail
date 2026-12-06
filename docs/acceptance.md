# Acceptance Verification Report

This report records automated, regression, and browser verification results for **Lunvex Mail**, covering the accepted `v1.0.0` baseline and the **`v1.1.0-rc.3`** release candidate.

## Environment Tested (`v1.1.0-rc.3`)

- **OS / Services:** Isolated Docker test host (`docker/compose.test.yml`) running **Ubuntu 24.04 LTS**, **Nginx**, **PHP-FPM 8.3.6**, **Postfix** (`postfix-mysql` + `pipe` transport), **MariaDB 10.11**, and unprivileged system accounts **`lunvex`** (web/ingest/cleanup/collector), **`lunvex-backup`** (`Group=lunvex-backup`, `SupplementaryGroups=lunvex`), and **`postfix`** (`Group=lunvex`, `SupplementaryGroups=postdrop`).
- **PHP Matrix:** Full PHPUnit `Unit` + `Integration` suite executed on **PHP 8.3.6** against live MariaDB 10.11, plus static `php -l` and PHPUnit `Unit` suite executed on **PHP 8.5.13**.
- **Browser Engine:** Playwright **Firefox** headless across **`1920x1080`**, **`1440x900`**, **`1024x768`**, and **`390x844`** mobile, covering **Dark** & **Light** themes, **English** & **Russian** locales, **Interface scale `100%` / `125%` / `150%`**, **Density `Compact` / `Comfortable`**, and **all 8 Administration tabs** with **`0` `pageerror`**, **`0` `console.error`**, **`0` horizontal overflows**, and **`0` external outbound requests**.

## Automated Test & Regression Results (`v1.1.0-rc.3`)

| Suite / Check | Environment | Result |
| --- | --- | --- |
| Composer validation (`composer validate --strict`) | `composer:2` | `./composer.json is valid` |
| PHP syntax lint (`php -l`) across `bin`, `src`, `tests` | PHP 8.5.13 & PHP 8.3.6 CLI | Clean (`0` errors on both runtimes; CRLF count `0`) |
| Unit PHPUnit (`--testsuite Unit`) | PHP 8.5.13 CLI | `OK (34 tests, 194 assertions)` |
| Full PHPUnit (`Unit` + `Integration`) | PHP 8.3.6 + MariaDB 10.11 (`lunvex_test`) | `OK (43 tests, 419 assertions)` (`0` skipped) |
| Upgrade, Rollback & Re-Upgrade Drill (`rc.2 -> rc.3 -> rc.2 -> rc.3`) | Container + MariaDB 10.11 (`lunvex_upg`) | Migrated fresh `v1.1.0-rc.2` state (`001..004`), preserved permanent alias `keep@example.test`, pinned & unpinned mail, `256 MiB` storage policy, and custom spam rule (`BlockMeRegress`) across upgrade, rollback compatibility check, and idempotent re-upgrade (`appliedMigrations: []`, preflight worker `ok: true`) |
| Backup v3 Completeness & Wipe Restore Drill | `lunvex-backup` CLI (`bin/backup.php --mode=full --verify` + `bin/restore.php`) | Verified `manifestVersion = 3` + `completenessVerified: true` + `bytesIntegrityVerified: true`; confirmed simulated incomplete/legacy `v2` archive blocked on `--dry-run` (exit `>0`) and `--wipe` without `--allow-incomplete`; wiped DB/storage and executed full `--wipe` restore verifying addresses, pinned mail, custom policy (`268435456` bytes), and `BlockMeRegress` spam rule restored intact |
| POSIX Storage Permissions & `umask 0077` Ingest Drill | Ubuntu 24.04 (`lunvex`, `lunvex-backup`, `www-data`) | `umask 0077` `bin/ingest.php` produced `2750` nested dirs & `0640` files; `lunvex-backup` read committed EMLs cleanly while `staging/` (`0700`) blocked both `lunvex-backup` and `www-data`; `bin/storage-permissions.php --check` caught deliberate `0644` drift and `--apply --group=lunvex` repaired back to `0640`/`2750` |
| `rclone.conf` Isolation Drill | `lunvex-backup` (`0700`/`0600`) vs `www-data` | Confirmed `www-data` read denied; `bin/preflight.php --verify-worker --json` passed `posixIsolated: true` on `0600` and failed on insecure `0640` |
| Hardened `lunvex-queue-probe` Probe Drill | `postfix:lunvex` + `postdrop` + `PR_SET_NO_NEW_PRIVS` | Confirmed Postfix UP -> `status: empty, count: 0` (exit `0`); Postfix STOPPED -> `status: error, count: null` (exit `1` + sanitized JSON error); Postfix restarted -> `status: empty, count: 0` |
| SMTP Re-Delivery Deduplication & Pinned Retention | Live Postfix `:25` + `bin/ingest.php` + `RetentionService` | Re-delivery with identical `<Message-ID>` deduplicated cleanly (`1` stored row); expired-address cleanup removed unpinned mail while keeping `Retention Pinned Check` (`is_pinned = 1`) untouched |
| Playwright Firefox E2E & Visual Matrix (`run_rc3_e2e.py`) | Docker test host + Firefox headless | Passed cleanly (`0` console/page errors, `0` overflows): Category `<select>` & search filtering; plain-text email hiding `Original HTML`; `Formatted HTML` / `Reader mode` / `Plain text` / `Original HTML` with blocked trackers + `sandbox=""`; single-row reader toolbar & `…` secondary menu; collapsible sandbox notice; OTP copy; attachment download (`%PDF-1.4`) & `.eml` download; verified `Full width` card expansion on `1440x900` (`full_w > compact_w + 80`); `100% -> 125% -> 150%` independent scale persistence + readable/copyable long addresses; all 8 Admin tabs (`Partial telemetry` distinction without 6 fake service errors, `KiB`/`MiB`/`GiB`, `Not applicable` empty queue age, `24 hours`/`1 minute`, `YYYY-MM-DD HH:MM:SS UTC` timestamps, backup weekday/hour selects, `.tar.gz` backup download, `Permanent` TTL pills); RU localization; Light & Dark themes; mobile `390x844` |

## Verification Highlights (`v1.1.0-rc.3`)

### 1. Backup Completeness, Restore Safety & Log Exclusion
- Backup bundles use manifest **v3** (`REQUIRED_DURABLE_TABLES` checked via `information_schema.TABLES`). Incomplete or legacy archives never falsely receive `verify_status = 'passed'` and refuse `--wipe` destruction by default unless explicitly confirmed (`--allow-incomplete`).
- Existing `system_policies`, `spam_rules`, and `spam_list_entries` are preserved across restores from incomplete archives unless `--overwrite-policies-from-incomplete` is explicitly passed.
- Audit and diagnostic log tables (`system_events`, `admin_audit_logs`) are explicitly excluded from application backups by policy so log growth cannot bloat or block mail recovery.

### 2. POSIX Boundary Integrity & Zero-`sudo` Monitoring
- `FileStorage` explicitly enforces `0750` root, `0700` `staging/`, and `2750`/`0640` on committed `eml/` and `attachments/` trees across every nested date directory regardless of Postfix `umask 0077`, backed by `bin/storage-permissions.php`.
- `SystemCollectorService` distinguishes non-systemd/unavailable telemetry (`partial_telemetry` / `telemetry_unavailable`), actual stopped mandatory services (`critical`), and unconfigured optional integrations (`Not configured`) without granting PHP-FPM `sudo` or command execution.

### 3. Visual Inspection (`v1.1.0-rc.3`, Dark & Light, Desktop & Mobile)
- Visually inspected rendered Playwright screenshots covering inbox (`rc3_01`), open email (`rc3_02`), `View` dropdown (`rc3_02b`), `Full width` (`rc3_02c`), `…` secondary menu (`rc3_02d`), `Original HTML` (`rc3_reader_original`), `Settings` (`rc3_03`), `150%` scale (`rc3_scale_150`), all 8 Administration tabs (`rc3_04_admin_1..8`), mobile `390x844` (`rc3_05_mobile_*`), and Light theme (`rc3_06_light_*`). Updated showcase captures in [screenshots/](screenshots/).

## Pending Pre-Publication / Live VPS Acceptance Gates (`v1.1.0`)

- **Live VPS `v1.1.0-rc.2 -> v1.1.0-rc.3` upgrade & production checks:** Execute the maintenance-window cutover in [../UPDATE_HANDOFF.md](../UPDATE_HANDOFF.md), clean up any temporary `rc.2` triage wrappers, verify actual live systemd units & timers on the VPS (`lunvex-queue-probe.timer`, `lunvex-collector.timer`, `lunvex-backup-worker.timer`, `lunvex-cleanup.timer`), verify real external SMTP delivery and POSIX `2750`/`0640` permissions, and test backup archive downloads + `rclone crypt` restoration before promoting stable `v1.1.0`.
- **Public publication hold:** Updating [../LICENSE](../LICENSE) copyright attribution, creating public GitHub Releases, and changing the private `lunvex-mail` GitHub repository visibility remain intentionally deferred pending explicit owner sign-off.
