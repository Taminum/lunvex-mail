# Acceptance Verification Report

This report records automated and browser verification results for **Lunvex Mail**, covering both the accepted `v1.0.0` baseline and the **`v1.1.0-rc.1`** release candidate.

## Environment Tested (`v1.1.0-rc.1`)

- **OS / Services:** Isolated Docker test host (`docker/compose.test.yml`) running **Ubuntu 24.04 LTS**, **Nginx**, **PHP-FPM 8.3.6**, **Postfix** (`postfix-mysql` + `pipe` transport), and **MariaDB 10.11**.
- **PHP Matrix:** Full PHPUnit `Unit` + `Integration` suite executed on **PHP 8.3.6**, plus PHPUnit `Unit` suite executed on **PHP 8.5.13**.
- **Browser Engine:** Playwright **Firefox** headless (`1920x1080`, `1440x900`, `1280x800`, `1024x768`, and `390x844` mobile) verifying `0` `pageerror`, `0` `console.error`, and `0` external outbound requests.

## Automated Test Results (`v1.1.0-rc.1`)

| Suite / Check | Environment | Result |
| --- | --- | --- |
| Composer validation (`composer validate --strict`) | `composer:2` | `./composer.json is valid` |
| PHP syntax lint (`php -l`) across `src`, `bin`, `public`, `tests` | PHP 8.3.6 CLI | Clean (`0` errors) |
| Full PHPUnit (`Unit` + `Integration`) | PHP 8.3.6 + MariaDB 10.11 | `OK (33 tests, 262 assertions)` |
| Unit PHPUnit (`--testsuite Unit`) | PHP 8.5.13 CLI | `OK (27 tests, 127 assertions)` |
| Baseline Upgrade Simulation (`v1.0.0` `001` -> `002..004`) | MariaDB 10.11 (`lunvex_upgrade`) | Applied `3` migrations; preserved `owner`, permanent (`never`) alias, pinned mail, `app_settings` (`locale=ru`, `reader_width=full`), and backfilled `storage_usage_counters` |
| CRUD-only Routine Migration (`bin/migrate.php`) | MariaDB 10.11 (`SELECT, INSERT, UPDATE, DELETE` only) | Exited `0` with `"appliedMigrations": []` |
| Non-root Telemetry & Backup Worker (`collector.php`, `worker.php`) | `lunvex` unprivileged user | Collector saved telemetry JSON; Essential `.tar.gz` + `.sha256` backup succeeded (`status: "succeeded"`) |
| Postfix transient failure retry (`EX_TEMPFAIL` -> `postqueue -f`) | Ubuntu 24.04 + Postfix + MariaDB 10.11 | Deferred while `INSERT` revoked, then delivered cleanly (`messages=1`) upon grant restore |
| Live Preflight (`bin/preflight.php --verify-db --verify-ingest --json`) | Ubuntu 24.04 + MariaDB 10.11 | `ok: true`, `errors: []`, `migrations: 4`, `visibleDomains: 1` |
| Nginx, Postfix SMTP & Firefox E2E (`run_stage_f_e2e.py`) | Docker test host + Firefox headless | Passed cleanly (Nginx isolation, SMTP rejections, importmap nonce + `?v=` asset cache-busting, OTP `739104`/`619402` extraction, commercial agreement -> `Other`, Spam rule quarantine & rescue, Reader mode, persisted custom height + Reset, Font size & Density persistence, strict EN/RU date formatting, wide table scroll without outer overflow, Admin console tabs & live rail quota sync) |

## Verification Highlights

### 1. Codebase Independence & Licensing
- Repository remains strictly clean-room under MIT (`LICENSE` preserves the pre-publication copyright placeholder pending final confirmation before any public release); all runtime/dev dependencies stay locked in `composer.lock` and listed in [dependencies.md](dependencies.md) and [../THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md).

### 2. Upgrade Continuity, CRUD Safety & Least-Privilege Operations
- Forward-only SQL migrations `002_v110_policy_and_quota.sql`, `003_v110_backups_and_jobs.sql`, and `004_v110_antispam_and_telemetry.sql` preserve all `v1.0.0` owners, `never` aliases (`expires_at IS NULL`), pinned mail, and owner settings.
- `Migrator::ensureMigrationsTable()` probes `schema_migrations` read-only first, allowing routine post-upgrade `bin/migrate.php` executions under strict `SELECT, INSERT, UPDATE, DELETE` DB privileges when zero migrations remain pending.
- `php-fpm` remains isolated from shell invocation, systemd control, and Google Drive `rclone.conf` credentials; backups and host metrics run asynchronously under unprivileged `lunvex` worker timers (`bin/worker.php`, `bin/collector.php`, `bin/cleanup.php`).

### 3. Concurrent Ingest & Storage Quota Integrity
- `StorageQuotaService` and `DeliveryService` enforce canonical InnoDB locking order (`storage_usage_counters(id=1)` before `storage_reservations`) plus bounded retry on `40001`/`1213`/`1205`, validated across multi-email concurrent Postfix SMTP deliveries with `0` deadlocks and `0` leftover queue entries.
- Dynamic storage quota updates in Administration sync live into the rail storage footer and prevent lowering quotas below current usage or exceeding OS disk reserve bounds.

### 4. Reader Experience, OTP Extraction & Security
- `<iframe sandbox="" referrerpolicy="no-referrer">` isolation, strict CSP, server HTML sanitization, nonce-protected `<script type="importmap">`, and non-caching PWA shell (`lunvex-shell-v1.1.0-rc.1`) keep zero outbound tracking requests and zero cached API/HTML/message data.
- `1x1` remote tracking pixels are suppressed without broken boxes, meaningful blocked images render neutral alt placeholders, wide multi-column HTML tables wrap cleanly inside `.mail-table-scroll` (verified `0` horizontal page overflow on desktop and `390x844` mobile), `Reader mode` normalizes editorial clutter safely, and per-message heights persist boundedly (`<= 100` numeric IDs, cleared on delete/logout) with `Reset height`.
- `OtpExtractor` extracts `619402` from `"RC2 Dark Theme Short HTML — 619402"` (`<h2>Security Code</h2><p>Use code 619402 to sign in.</p>`) and trailing-dot codes (`998877.`), while `MessageClassifier` classifies commercial/contract mail (`vendor account` / `test 5654161`) as `Other` with zero false-positive OTP triggers.

### 5. Visual Inspection (Dark Theme, Synthetic Data)
- Visually inspected rendered Firefox screenshots (`1920x1080` Inbox/Reader, Reader Mode, Administration *Overview* / *Storage* / *Backups* / *Anti-spam* / *System* / *Logs & Security*, `1440x900` dark, `1920x1080` RU dark, and `390x844` mobile Addresses/Inbox/Reader) stored in [screenshots/](screenshots/).

## Pending Pre-Publication / Live VPS Acceptance Gates (`v1.1.0`)

- **Live external VPS SMTP verification & `v1.1.0-rc.1` server soak:** Verify external provider email delivery, Spam quarantine behavior, and Postfix alignment on the target VPS using [../UPDATE_HANDOFF.md](../UPDATE_HANDOFF.md).
- **Isolated Google Drive (`rclone crypt`) recovery drill:** Provision `/etc/lunvex-mail/rclone.conf` on the VPS per [backups-rclone.md](backups-rclone.md), verify encrypted upload/download/decrypt/checksum restoration in isolation, and back up `crypt` keys offline before closing stable `v1.1.0`.
- **Public publication hold:** Updating [../LICENSE](../LICENSE) copyright attribution, creating public GitHub Releases, and changing the private `lunvex-mail` GitHub repository visibility remain intentionally deferred pending explicit owner sign-off.
