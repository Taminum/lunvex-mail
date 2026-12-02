# Changelog

All notable changes to **Lunvex Mail** will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project aims to adhere to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

- Pending live VPS acceptance for `v1.1.0-rc.2` (maintenance-window upgrade/rollback verification, real external SMTP test, and isolated Google Drive `rclone crypt` recovery drill).

## [1.1.0-rc.2] - 2026-12-02

### Security & Hardening
- **Dedicated `lunvex-backup` OS User & POSIX `rclone.conf` Isolation:** Separated `lunvex-backup-worker.service` onto its own unprivileged system user `lunvex-backup` (`Group=lunvex-backup`, `SupplementaryGroups=lunvex`), moving `rclone.conf` to `/etc/lunvex-mail/rclone/rclone.conf` (`0700` dir / `0600` file owned exclusively by `lunvex-backup:lunvex-backup`). PHP-FPM (`lunvex`) has zero group/filesystem access to OAuth tokens or `rclone crypt` keys while `rclone` can atomically refresh tokens (`temp + rename`) inside `/etc/lunvex-mail/rclone`. Local `/var/backups/lunvex-mail` uses `2750 lunvex-backup:lunvex`, `staging/` uses `0700 lunvex-backup:lunvex-backup`, `.tar.gz`/`.sha256` use `0640` for PHP-FPM streaming downloads, and `lunvex-backup-worker.service` enforces `ReadOnlyPaths=/var/lib/lunvex-mail /opt/lunvex-mail/app`.
- **Mandatory Maintenance Window & Post-Migration DDL Revocation:** Updated [UPDATE_HANDOFF.md](UPDATE_HANDOFF.md), [docs/deployment.md](docs/deployment.md), and [deploy/mariadb/grants.sql.template](deploy/mariadb/grants.sql.template) to enforce stopping `postfix`, `lunvex-cleanup.timer`, and worker timers during upgrades, issuing `lunvex_ingest` grants prior to cutover, and **explicitly revoking temporary DDL privileges (`REVOKE CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW`)** from `lunvex_app` immediately after `bin/migrate.php`.

### Added
- **Non-Destructive Quota & Reservation Reconciler (`bin/quota-reconcile.php`):** Added dedicated CLI tool and `StorageQuotaService::reconcileQuotaState()` (also wired into `POST /api/admin/storage/recalculate`) to recalculate `storage_usage_counters.committed_bytes` against disk usage and clear expired or hanging `storage_reservations` (`--purge-all-reservations`) after a temporary rollback to `v1.0.0` without deleting any messages, addresses, or attachments.
- **Worker Preflight Mode (`bin/preflight.php --verify-worker`):** Split web/ingest preflight checks (treating `/var/backups/lunvex-mail` as read-only under `lunvex`) from `--verify-worker` checks run as `lunvex-backup` (verifying writable `backupsPath` + `0700`/`0600` atomic `rclone` directory isolation), and added `spam_list_entries` / `spam_rules` checks to `--verify-ingest`.
- **Configurable PHP-FPM Unit (`PHP_FPM_SERVICE`):** Added validated `AppConfig::normalizePhpFpmService()` and `SystemCollectorService` auto-detection (`PHP_MAJOR_VERSION.PHP_MINOR_VERSION`) supporting PHP 8.3 through PHP 8.5 (`php8.3-fpm.service` .. `php8.5-fpm.service`) cleanly in `Administration -> System` and `Overview`, removing the hardcoded `php8.3-fpm.service` unit name.

### Changed & Fixed
- **Balanced `Administration -> Overview` Layout:** Updated `renderOverviewTab` in `public/assets/js/admin.js` and `public/assets/css/app.css` to pair `Effective mail limits` (50%) side-by-side with `Service & queue health` (50%), eliminating the empty column beside effective limits.
- **Collector Least-Privilege & Service Split:** Restricted `lunvex-collector.service` `ReadOnlyPaths` to `/etc/postfix /etc/lunvex-mail`, removed collector telemetry execution from `bin/worker.php`, guarded `BackupCoordinator::runRestoreApplyJob()` against read-only storage under `lunvex-backup`, aligned `BackupService::createVerifiedArchive()` archive/SHA-256 group ownership (`chgrp` to `local/` `lunvex` group), added `RecursiveIteratorIterator::CATCH_GET_CHILD` in `NativeFilesystemProbe::getDirectorySizeBytes()` so PHP-FPM ignores isolated `0700` `staging/`, recorded worker local destination health (`backup_destination_local`) for `Administration -> Backups`, documented explicit timer transitions in both upgrade and rollback procedures, and bumped `public/sw.js` `SHELL_CACHE` to `lunvex-shell-v1.1.0-rc.2`.

## [1.1.0-rc.1] - 2026-12-02

### Added
- **Administration Workspace (`#admin/*`):** Dedicated multi-tab owner console (`Overview`, `Storage`, `Backups`, `Mail policy`, `Anti-spam`, `Retention`, `System`, `Logs & Security`) separated from personal settings with reauthentication (`POST /api/admin/reauth`) for destructive operations and full EN/RU localization.
- **Unified Runtime Policy & Audit Trail:** Database-backed `system_policies` (`PolicyService`, migration `002_v110_policy_and_quota.sql`) unified across web API, Postfix ingest, cleanup, and backup workers, backed by `.env` safety ceilings (`STORAGE_QUOTA_CEILING_BYTES`, `DISK_RESERVE_MIN_BYTES`, `MAIL_MAX_MESSAGE_CEILING_BYTES`), non-secret `admin_audit_logs`, and redacted `system_events`.
- **Dynamic Storage Quota & Atomic Reservations:** Configurable application storage limit, warning/critical thresholds, OS reserve floor, same/separate filesystem detection (`NativeFilesystemProbe` / `StorageMetricsService`), live sidebar quota sync, raw `.eml` storage toggle, Postfix `message_size_limit` alignment indicator (`Requires server configuration` warning when mismatched), and deadlock-free MariaDB capacity reservations (`StorageQuotaService`).
- **Local & Encrypted Google Drive Backups:** Extended `BackupService` with verified `.tar.gz` + `.sha256` bundles and optional `system_policies` / anti-spam restoration; added `BackupCoordinator`, `RcloneTransport`, `bin/worker.php`, `lunvex-backup-worker.{service,timer}`, authorized streaming backup downloads (`/api/admin/backups/{id}/download`), isolated dry-run restore preview modal, and [docs/backups-rclone.md](docs/backups-rclone.md). Remote upload failures never delete or invalidate verified local snapshots.
- **Anti-Spam Quarantine & Optional Rspamd:** Added migration `004_v110_antispam_and_telemetry.sql`, orthogonal `Spam` sidebar folder, manual `Mark as spam` / `Not spam` overrides preserved across rescans, normalized allowlist/blocklist (`envelope_sender` vs `from_header`, explicit subdomains, anti-bypass flags), deterministic ordered rules, synthetic dry-run tester, confirmed rescan, attachment mode/extension controls, hourly rate limiting, and optional Redis-free local `RspamdAdapter` integration with degraded fallback.
- **Retention & Address Policy:** Configurable default/enabled TTL presets, optional max active addresses, random local-part length, custom reserved local-parts, and separated unpinned expired/deleted/spam retention windows (`RetentionService`, `bin/cleanup.php`) strictly protecting pinned archive mail.
- **Operational Visibility & Security Controls:** Added non-root host collector (`SystemCollectorService`, `bin/collector.php`, `lunvex-collector.{service,timer}`) reporting service states (`active`/`unknown`/`not_configured`/`degraded`), DB engine/size, and Postfix queue health; paginated filterable System Events and Audit Logs viewer; and owner `auth_epoch` revocation (`POST /api/admin/security/revoke-sessions`) preserving the active session while invalidating all older sessions.
- **Reader Experience & Personalization:** Added **Reader Mode** toggle (`#reader-clean-btn`), owner-persisted **Font size** (`small` / `default` / `large`) and **Density** (`compact` / `comfortable`) in `app_settings`, bounded per-message vertical height persistence (`<= 100` numeric IDs, zero content stored) with viewport clamping and **Reset height** control, neutral blocked external image placeholders with suppressed `1x1` tracking pixels, and `.mail-table-scroll` wrapping for wide HTML tables without horizontal page overflow.

### Fixed & Hardened
- Fixed `OtpExtractor` and `DeliveryService` block-tag stripping so `"Use code 619402 to sign in"`, sentence-ending codes (`998877.`), HTML heading breaks, and subject OTPs extract reliably while ignoring bare numeric contract IDs (`5654161`), order numbers, dates, and postal codes.
- Tightened `MessageClassifier` so commercial/legal agreements containing words like `bank account` or `ключевые условия` no longer misclassify into `Account`.
- Bound UI and Admin timestamps explicitly to active locale (`en-US` / `ru-RU`), eliminating mixed OS-locale date strings.
- Added per-request CSP nonce-protected `<script type="importmap">`, deterministic `AppVersion::assetVersion()` cache-busting, and `public/sw.js` update (`lunvex-shell-v1.1.0-rc.1`) ensuring zero stale ES module/CSS caching across upgrades.
- Updated `Migrator::ensureMigrationsTable()` so routine runs of `bin/migrate.php` when zero migrations are pending succeed without DDL under CRUD-only `lunvex_app` grants.
- Serialized canonical InnoDB lock ordering (`storage_usage_counters(id=1)` before `storage_reservations`) and added bounded deadlock retry (`40001`/`1213`/`1205`) across `StorageQuotaService` and `DeliveryService` during concurrent Postfix delivery bursts.

## [1.0.0] - 2026-12-02

### Promoted to Stable Baseline
- Promoted **`v1.0.0-rc.2`** as the stable **`v1.0.0`** baseline following owner production acceptance on the target VPS (zero breaking changes relative to `v1.0.0-rc.2`).
- Preserves the independent clean-room PHP 8.3+/MariaDB/Nginx/Postfix implementation, neutral dark-first EN/RU web UI, dark-adapted sandboxed email reader with `Original look` and full-card `Compact`/`Full width` layout toggles, hardened sessions/CSRF, persistent rate limiting, native local backup/restore (`bin/backup.php`, `bin/restore.php`), neutral migration importer (`bin/import.php`), and upgrade continuity (`v1.0.0-rc.1` -> `v1.0.0-rc.2` -> `v1.0.0`).
- Kept GitHub repository private (`main`) with public release and `LICENSE` copyright holder finalization held until explicit owner publication sign-off.

## [1.0.0-rc.2] - 2026-12-02

### Added
- **Reading Pane Layout (`Compact` / `Full width`):** Added desktop toolbar toggle with Lucide `Maximize2` / `Minimize2` icons in `public/assets/icons/icons-sprite.svg` and command palette action, expanding the entire message card (toolbar, header, technical SMTP details, notices, OTP card, attachments, body) across the right pane while respecting side-pane splitter widths and defaulting mobile viewports (`<= 900px`) to full width.
- **Per-Message `Original look` Toggle:** Added toolbar button (`eye` icon) on HTML emails to toggle sender styling on a clean paper canvas on demand without relaxing server sanitization, opaque `<iframe sandbox="">`, restrictive CSP, or remote tracker blocking.
- **Persistent Settings & i18n:** Persisted `readerWidth` (`compact` / `full`) per owner in `app_settings` (`OwnerAuthService`, backward-compatible default `'compact'` when absent in `rc.1`) and `localStorage` across messages, page reloads, and re-logins, with full EN/RU translations.
- **Upgrade Handoff & Roadmap Alignment:** Merged complete multi-milestone `ROADMAP.md` (`v1.0.0` through `v1.5.0`) removing draft `Lunvex_Mail_ROADMAP.md`, and added `UPDATE_HANDOFF.md` for routine `rc.1 -> rc.2` server upgrades.

### Changed
- **Dark-Adapted Email Body:** Updated `buildSandboxedSrcdoc()` and `adaptHtmlForDarkTheme()` in `public/assets/js/ui.js` so dark theme renders HTML emails seamlessly on `#14161a` with contrast-adapted dark inline text and light containers instead of `#e5e8ee` white glare, without inverting images or modifying stored HTML.
- **Hardened `.gitignore` & VPS Handoff:** Extended `.gitignore` for `.env.*` variants, private keys/certificates, archives, and database/log artifacts, updated `DEPLOY_HANDOFF.md` for clean VPS installation, and bumped `SHELL_CACHE` in `public/sw.js` to `lunvex-shell-v1.0.0-rc.2` to cleanly evict cached `rc.1` assets.

### Fixed
- Removed artificial `420px` / `280px` minimum `iframe` height rectangle on short HTML emails using compact inert DOM height estimation (`estimateHtmlFrameHeight`) paired with vertical container resizing (`resize: vertical`).
- Eliminated background 6-second polling `iframe` recreation and scroll jumps when the displayed message has not changed, preserved scroll position during width toggling, and serialized concurrent `PATCH /api/settings` calls in `app.js` to prevent rapid-toggle races.

## [1.0.0-rc.1] - 2026-12-02

### Added
- **Release Candidate & VPS Deployment Kit:** Added read-only preflight checker (`bin/preflight.php`), release packaging script (`deploy/scripts/package-rc.sh`), DBA migration-privilege clarifications in `deploy/mariadb/grants.sql.template`, and comprehensive VPS handoff guide (`DEPLOY_HANDOFF.md`).
- **Repository & Licensing:** Initialized clean Git repository on `main`, adopted MIT License (`LICENSE`, `composer.json`), and documented third-party licenses in `THIRD_PARTY_NOTICES.md` and `docs/dependencies.md`.
- **Database & Configuration:** Added `migrations/001_initial_schema.sql` (strict UTC timestamps, `expires_at IS NULL` for `never`, `address_tombstones`, deduplication constraint `(address_id, delivery_fingerprint)`, and read-only `v_active_postfix_recipients` view), `AppConfig`, `Connection`, and idempotent `Migrator`.
- **Mail Core & Security:** Implemented `MimeParserAdapter` (`zbateson/mail-mime-parser`, including `multipart/related` inline `cid:` resolution regardless of fallback `Content-Disposition`), `HtmlSanitizerService` (`symfony/html-sanitizer` allowlist, remote resource blocking, safe CSS & `cid:` filtering), `OtpExtractor` (context-aware RU/EN extraction), `MessageClassifier`, `FileStorage` (atomic staging + path traversal protection), `DeliveryService`, and `RetentionService`.
- **Auth, Repositories, API & CLI:** Implemented `OwnerAuthService` (Argon2id/bcrypt, persistent login rate limiting, hardened sessions, CSRF), `AddressRepository`, `MessageRepository`, `BackupService` (`essential` and `full` modes), `ImportService` (`lunvex-export-v1` with `--dry-run` and SHA-256 verification), `ApiRouter`, `public/index.php` (hardened CSP with `script-src 'self'` and `style-src` alignment for sandboxed email sheets), `public/api.php`, and CLI commands (`bin/migrate.php`, `bin/owner.php`, `bin/ingest.php`, `bin/cleanup.php`, `bin/backup.php`, `bin/restore.php`, `bin/import.php`).
- **Web UI & PWA:** Built dark-first neutral graphite UI (`public/assets/css/app.css`) with Light/System themes, EN/RU localization (`public/assets/i18n/`), all 5 category filters, compact settings & account menu, persisted splitter widths, unambiguous OTP binding, sandboxed HTML iframe with safe inline CID hydration, command palette (`Ctrl/Cmd+K`), mobile 3-screen History navigation, and static-shell PWA service worker (`public/sw.js`).
- **Deployment, Documentation & Testing:** Added parameterized production templates (`deploy/`, including `fastcgi_hide_header` deduplication in Nginx), CI workflow (`.github/workflows/ci.yml`), Docker test host (`docker/`), PHPUnit unit/integration suites verified on PHP 8.3.6 and PHP 8.5.13, Postfix/Nginx/Playwright Firefox acceptance suite, and [docs/acceptance.md](docs/acceptance.md) with dark-theme screenshots (`docs/screenshots/`).
