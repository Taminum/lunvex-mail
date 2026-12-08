# Acceptance Verification Report

This report records automated, regression, isolated DR, and browser verification results for **Lunvex Mail**, covering the release candidate **`v1.3.0-rc.1` (`Domains & Users`)** on branch `feat/v1.3.0-domains-users` alongside the prior stable **`v1.2.0`**, **`v1.1.0`**, and **`v1.0.0`** baselines.

## Environment Tested (`v1.3.0-rc.1`)

- **Containerized Database Matrix:** Official **MariaDB 11.8.10** (Ubuntu 24.04) and **MariaDB 10.11.20** (Ubuntu 22.04) running real migrations (`001..006`), least-privilege grants (`lunvex_app`, `lunvex_ingest`, `lunvex_postfix`), concurrent ingest, and quota reconciliation.
- **PHP Matrix:** Static `php -l`, `composer validate --strict`, and `--testsuite Unit` on **PHP 8.5.13**, plus static `php -l` and full PHPUnit (`Unit` + `Integration`) on **PHP 8.3.6** against both **MariaDB 10.11.20** and **MariaDB 11.8.10**.
- **Live Stack & SMTP / DR Drill (`verify_v130_stack.py`):** Docker app stack (`Nginx` + `PHP 8.3-FPM` + `Postfix` `:25` with ephemeral STARTTLS cert + `MariaDB 10.11.20`) verifying opportunistic TLS `STARTTLS`, `5xx` `RCPT TO` rejections (`pending_dns` domain, unknown/paused recipients), multi-domain BCC delivery (`sales@example.test`, `sales@alt.example.test`) + PDF attachment SHA-256 check, Spam rule quarantine (`?spam=1`), simulated DB-outage Postfix deferral (`451 4.3.0`) + post-restart recovery (`250`), cross-account `403`/`404` isolation, and isolated Backup Manifest **v5** `--dry-run` / `--wipe` restoration (`owners=3`, `perms=2`, bit-identical attachment SHA-256).
- **Browser & Responsive Matrix (`run_v130_e2e.py`):** **Playwright Firefox headless** and **Chromium headless** verifying `0` console/page errors and `0` horizontal overflows across `2560x1440`, `1920x1080`, `1440x900`, `1280x800`, `1024x768`, `390x844`, and `360x800`, Dark/Light themes, EN/RU locales, `100%/125%/150%` scales, `Compact`/`Comfortable` density, all 10 Admin sidebar sections & mobile drawer, Cyrillic IDN `пример.рф` (`xn--e1afmkfd.xn--p1ai`), DNS diagnostics modal (`IPv4-only SMTP`), deferred form validation (`aria-invalid="true"`), `105` seeded addresses, pointer DnD (collapsed folder auto-expand, `rAF` edge scroll, `Escape` cancel, Toast **Undo**, `500` drop rollback), multi-user RBAC & zero-domain guard (`alice_e2e`, `charlie_empty`).
- **Simulated Scope:** In containerized local checks, host `systemd` unit telemetry remains `Partial telemetry` (no `/run/systemd/system`), `DnsDiagnosticService` unit tests mock DNS resolution via `DnsResolverInterface`, and Google Drive backup transport uses isolated mocked `RcloneTransportInterface` while POSIX directory boundaries remain strictly active. Live VPS deployment acceptance of `v1.3.0-rc.1` stays pending until owner testing on target hardware.

## Automated Test & Regression Results (`v1.3.0-rc.1`)

| Suite / Check | Environment | Result |
| --- | --- | --- |
| Composer validation & JS syntax / i18n parity | `composer` & Node.js `v24.22.1` | `./composer.json is valid`; `node --check` clean on `public/assets/**/*.js` and `public/sw.js` |
| PHP syntax lint (`php -l`) across `bin`, `public`, `src`, `tests` | PHP 8.5.13 & PHP 8.3.6 CLI | Clean (`PHP85_LINT_OK`, `PHP83_LINT_OK`, `0` errors) |
| Unit PHPUnit (`--testsuite Unit`) | PHP 8.5.13 CLI | `OK (50 tests, 322 assertions)` (includes IDN Bootstring unit checks and pure-PHP `DnsDiagnosticServiceUnitTest` alongside `ConcurrencyRetryTest` and `BackupRetentionUnitTest`) |
| Full PHPUnit (`Unit` + `Integration`) | PHP 8.3.6 + MariaDB 10.11.20 (`lunvex_test`) | `OK (66 tests, 1928 assertions)` (`0` skipped; includes `MultiDomainUsersIsolationTest`, upgraded `CollectionsAndUiPrefsWorkflowTest`, and `DatabaseWorkflowTest` covering v4 legacy blocking + Manifest v5 recovery) |
| Full PHPUnit (`Unit` + `Integration`) | PHP 8.3.6 + MariaDB 11.8.10 (`lunvex_test`) | `OK (66 tests, 1928 assertions)` (`0` skipped) |
| Least-Privilege Grants, Preflight & Quota Reconcile | MariaDB `10.11.20` (`lunvex_crud`, `lunvex_ingest`, `lunvex_postfix`) | `MIGRATE_CRUD_OK`, `INGEST_GRANTS_OK` (`v_ingest_account_state`: `id, role, status, quota_bytes`), `POSTFIX_MAP_GRANTS_OK`, `preflight.php --verify-db --verify-ingest --json` (`ok: true`, `migrations: 6`), `quota-reconcile.php --json` (`ok: true`) |
| Live Postfix / RBAC / Isolated Backup v5 Drill (`verify_v130_stack.py`) | Docker Postfix `:25` + Nginx + PHP 8.3-FPM + MariaDB `10.11.20` | `STARTTLS` handshake passed, `pending_dns`/unknown/paused `5xx`, BCC + PDF + GTUBE quarantine delivered, DB outage `451 4.3.0` deferral & `250` recovery passed, Bob `403`/`404` isolation verified, `ISOLATED_V5_RESTORE_OK` (`owners=3 perms=2`, SHA-256 bit-identical) |
| Browser E2E & Visual Matrix (`run_v130_e2e.py`) | Firefox + Chromium headless + Postfix | Passed cleanly (`0` console/page errors, `0` overflows) across `2560x1440`..`360x800`, 10 Admin sidebar tabs + mobile drawer + stacked user cards, IDN Punycode/DNS modal, `105` seeded addresses + pointer DnD/Undo/edge scroll, multi-domain filtering, and multi-user RBAC isolation (`v130_01`..`v130_08` visually inspected) |

## Prior Baseline Automated Results (`v1.2.0`)

- **Containerized Database Matrix:** Official **MariaDB 11.8.10** (Ubuntu 24.04) and **MariaDB 10.11.20** (Ubuntu 22.04) running real concurrent `bin/ingest.php` bursts alongside `lunvex_test` and `lunvex_upg`.
- **PHP Matrix:** Static `php -l` and full PHPUnit (`Unit` + `Integration`) on **PHP 8.3.6** against both **MariaDB 10.11.20** and **MariaDB 11.8.10**, plus static `php -l`, strict `composer validate`, and `--testsuite Unit` on **PHP 8.5.13**.
- **External SMTP & Isolated Backup v4 Recovery Drill (`verify_smtp_and_isolated_v4_restore.py`):** Docker `Postfix :25 -> bin/ingest.php` verified from an external SMTP peer (`mx.external-sender.org`) for boundary `5xx` `RCPT TO` rejection on unknown and paused recipients plus real multipart MIME delivery (HTML + OTP `739104` + binary PDF attachment) into custom non-empty collection `ExternalOps`, followed by full `worker.php` Manifest v4 backup creation (`lunvex-backup`) and isolated restoration into an independent target database (`lunvex_iso_restore` under CRUD-only runtime grants after initial DDL revocation) and fresh `/tmp/v120_iso_env/storage` directory with byte-identical PDF SHA-256 verification.
- **Browser & Responsive Matrix (`run_e2e_v120.ps1` / `run_v120_e2e.py`):** Docker app stack (`Nginx` + `PHP-FPM` + `Postfix` SMTP `:25` + `MariaDB 10.11`) driven by **Playwright Firefox headless** (full interactive journey + visual screenshot matrix `v120_01`..`v120_14` across `1920x1080`, `1440x900`, `1024x768`, `768x1024`, `390x844`; `90%/100%/110%/125%/150%` UI scales; `Compact`/`Comfortable` density; `Dark`/`Light`/`System` themes; `EN`/`RU`) plus **Chromium headless** (`1440x900` + `390x844`) with `0` console/page errors and `0` horizontal overflows.
- **Owner VPS Acceptance & Simulated Scope:** Owner completed live VPS production acceptance of `v1.2.0-rc.1`; in containerized local CI/Docker checks, host `systemd` unit inspection remains `Partial telemetry` (no `/run/systemd/system`) and automated unit/integration backup transport tests mock Google Drive OAuth via `RcloneTransportInterface` while keeping POSIX `lunvex-backup` directory/permission boundaries strictly active.

## Automated Test & Regression Results (`v1.2.0`)

| Suite / Check | Environment | Result |
| --- | --- | --- |
| Composer & JS syntax validation | `composer:2` & Node.js | `./composer.json is valid`; `node --check` passed on all `public/**/*.js` (`0` errors) |
| PHP syntax lint (`php -l`) across `bin`, `public`, `src`, `tests` | PHP 8.5.13 & PHP 8.3.6 CLI | Clean (`0` errors on both runtimes) |
| Unit PHPUnit (`--testsuite Unit`) | PHP 8.5.13 CLI | `OK (47 tests, 295 assertions)` (includes `CollectionValidationUnitTest` verifying name normalization, control-char rejection, and v4 manifest ordering alongside `ConcurrencyRetryTest`, `BackupRetentionUnitTest`, and collector cold-start unit tests) |
| Full PHPUnit (`Unit` + `Integration`) | PHP 8.3.6 + MariaDB 10.11.20 (`lunvex_test`) | `OK (59 tests, 1779 assertions)` (`0` skipped; includes `CollectionsAndUiPrefsWorkflowTest` covering one-time defaults, `Auto collection`, non-respawn deletes, UI layout persistence, v4 backup/restore & v3 legacy blocking, plus full `DatabaseWorkflowTest`) |
| Full PHPUnit + Concurrency Suite | PHP 8.3.6 + MariaDB 11.8.10 (`lunvex_test`) | `OK (59 tests, 1779 assertions)` (`0` skipped; verifies `ER_CHECKREAD (1020)` retry, `2`/`10`/`50`-process ingest bursts, duplicate races, and 4-category backup rotation) |
| External SMTP + Isolated Backup v4 Recovery Drill | Postfix `:25` + `MariaDB 10.11.20` (`lunvex_iso_restore`) + `/tmp/v120_iso_env/storage` | Unknown & paused recipients rejected `5xx` at `RCPT TO`; external multipart email + OTP `739104` + PDF (`sha256: c100d08567acd968...`) delivered into `ExternalOps` and downloaded `200 OK` (`nosniff`); `worker.php --mode=full` built v4 archive (`3478` B, SHA-256 `OK`); `restore.php --dry-run` & `--wipe` restored `4` collections, `2` addresses, `1` message, `1` attachment, `2` disk files (`storage-permissions.php` `0` drift, `preflight --verify-db` `ok: true`, PDF SHA-256 matched bit-for-bit inside isolated storage) |
| Upgrade / Rollback / Re-Upgrade & v4 Backup Drill (`v1.1.0 -> v1.2.0 -> v1.1.0 -> v1.2.0`) | Container + MariaDB 10.11.20 (`lunvex_upg`) | Stage A applied `001..004` (`v1.1.0`), ingested mail & set `light`/`ru`/`110%`; Stage B applied `005_v120_collections_and_ui_prefs`, preserved settings & mapped legacy address to `Uncategorized`, passed `--verify-db` & `--verify-worker` (`posixIsolated: true`); Stage C rolled back cleanly to `v1.1.0` without dropping collections and delivered live mail; Stage D re-upgraded idempotently (`appliedMigrations: []`), preserved custom collection `Servers`, created v4 full verified archive (`completenessVerified: true`), and restored cleanly (`REUPGRADE_AND_V4_RESTORE_OK`) |
| Browser E2E & Visual Matrix (`run_v120_e2e.py`) | Firefox + Chromium headless + Postfix | Passed cleanly (`0` errors, `0` overflows) on `v1.2.0` UI across all desktop/tablet/mobile viewports, themes, locales, scales, density modes, splitter persistence, collections CRUD, queue-probe cold-start recovery, and Backup Restore Preview |

## Prior Baseline Automated Results (`v1.1.0`)

- **Containerized Database Matrix:** Official **MariaDB 11.8.6** (matching production VPS InnoDB behavior) and **MariaDB 10.11** (CI target), verified against real parallel `bin/ingest.php` processes.
- **PHP Matrix:** Full PHPUnit `Unit` + `Integration` suite executed on **PHP 8.3.6** against both **MariaDB 11.8.6** and **MariaDB 10.11**, plus static `php -l` and PHPUnit `Unit` suite executed on **PHP 8.5.13**.
- **Production Baseline & Browser Matrix (`v1.1.0-rc.4`):** Live Ubuntu 24.04 VPS (`PHP 8.5.4`, `MariaDB 11.8.6`, Nginx, Postfix, Rspamd 3.8.1, Google Drive `rclone crypt`) and Chromium/Firefox headless across desktop & mobile (`390x844`) with `0` console/page errors and `0` unexpected `>= 400` responses prior to final `1020` concurrency hardening promotion.

| Suite / Check | Environment | Result |
| --- | --- | --- |
| Composer validation (`composer validate --strict`) | `composer:2` | `./composer.json is valid` |
| PHP syntax lint (`php -l`) across `bin`, `src`, `public`, `tests` | PHP 8.5.13 & PHP 8.3.6 CLI | Clean (`0` errors on both runtimes) |
| Unit PHPUnit (`--testsuite Unit`) | PHP 8.5.13 CLI | `OK (44 tests, 282 assertions)` (includes `ConcurrencyRetryTest` covering native MariaDB `1020`/`1213`/`1205`/`40001`, rollback & retry, nested tx boundaries, non-transient fail-fast, and retry exhaustion cleanup) |
| Full PHPUnit (`Unit` + `Integration`) | PHP 8.3.6 + MariaDB 11.8.6 (`lunvex_test`) | `OK (55 tests, 1702 assertions)` (`0` skipped; includes `testConcurrentIngestWavesDeduplicationAndExTempfail` running parallel `bin/ingest.php` bursts of `2`, `10`, and `50` messages with attachments, `10`-way duplicate races, and lock/quota `EX_TEMPFAIL=75` recovery) |
| Integration PHPUnit (`--testsuite Integration`) | PHP 8.3.6 + MariaDB 10.11 (`lunvex_test`) | `OK (11 tests, 1418 assertions)` (`0` skipped) |

## Environment Tested (`v1.1.0-rc.4`)

## Automated Test & Regression Results (`v1.1.0-rc.4`)

| Suite / Check | Environment | Result |
| --- | --- | --- |
| Composer validation (`composer validate --strict`) | `composer:2` | `./composer.json is valid` |
| PHP syntax lint (`php -l`) across `bin`, `src`, `tests` | PHP 8.5.13 & PHP 8.3.6 CLI | Clean (`0` errors on both runtimes) |
| Unit PHPUnit (`--testsuite Unit`) | PHP 8.5.13 CLI | `OK (36 tests, 231 assertions)` (includes `BackupRetentionUnitTest` + `WorkerIsolationAndCollectorUnitTest` cold-start `P2` cases) |
| Full PHPUnit (`Unit` + `Integration`) | PHP 8.3.6 + MariaDB 10.11 (`lunvex_test`) | `OK (46 tests, 1465 assertions)` (`0` skipped; covers 4-category GFS/manual retention across all 7 `weeklyDay` settings, year crossings, partial weeks, same-day manual runs, independent Local/Cloud limits, upload outage/retry, dual `last_good` + `last_full` anchors, legacy preservation, failed scheduled retries with cooldown/cap, `--retention-dry-run` parity, and `P3` preview states) |
| Upgrade & Retention Dry-Run Drill (`rc.3 -> rc.4`) | Container + MariaDB 10.11 (`lunvex_upg`) | Migrated live `rc.3` state (`appliedMigrations: []`), verified backward-compatible manual retention defaults (`3`/`10`/`1`/`3`), passed `bin/storage-permissions.php`, passed `preflight.php --verify-worker` (`posixIsolated: true`), and verified `bin/worker.php --retention-dry-run` JSON planning (`RETENTION_DRY_RUN_CLI_OK`) |
| Cold-Start Collector / Queue Probe Drill (`#2`) | `lunvex` + `postfix:lunvex` + `PR_SET_NO_NEW_PRIVS` | Removed `/run/lunvex-mail` -> `bin/collector.php` reported `postfixQueue.status: pending`, `error: null` without running `postqueue` (`P2_COLD_START_PENDING_OK`); executed `bin/queue-probe.php` + Postfix UP/STOPPED/UP -> recovered to `empty` (`0` queued, `error: null`, `P2_RECOVERY_OK`) |
| Playwright Firefox E2E (`run_rc4_e2e.py`) | Docker test host + Firefox headless | Passed cleanly (`0` console/page errors, `0` overflows): cold-start `Pending telemetry` / `Ожидание телеметрии` -> live probe recovery; Backups category chips, separate Local/Cloud protection badges, 4 manual retention settings save (`0` input safety), **Preview rotation (dry-run)** UI; **Restore / Preview** `Pending dry-run` / `Ожидает проверки` -> dry-run execution -> `Verified`; mobile `390x844` |

## Prior Baseline Automated Results (`v1.1.0-rc.3`)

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

## Release Candidate Baseline Status (`v1.3.0-rc.1`)

- **Domains & Users milestone (`v1.3.0-rc.1`) ready for VPS review on `feat/v1.3.0-domains-users`:** Stable `v1.2.0` remains untouched on `main` pending live owner acceptance of `v1.3.0-rc.1`; upgrade and pre/post-expansion rollback instructions are documented in [../UPDATE_HANDOFF.md](../UPDATE_HANDOFF.md).
- **Public publication hold:** Updating [../LICENSE](../LICENSE) copyright attribution, creating public GitHub Releases, and changing the private `lunvex-mail` GitHub repository visibility remain intentionally deferred pending explicit owner sign-off.
