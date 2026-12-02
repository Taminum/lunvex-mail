# Changelog

All notable changes to **Lunvex Mail** will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project aims to adhere to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Planned (`v1.1.0`)
- Implementation in progress for `v1.1.0 — Administration & Usability` (Administration panel, unified runtime policy, dynamic storage quota, local & `rclone` encrypted Google Drive backups, anti-spam/quarantine & optional Rspamd adapter, retention policy, operational visibility & logs, Reader Mode + typography/density preferences, OTP/classifier refinements, explicit locale timestamps, asset versioning, and CRUD-only `bin/migrate.php`).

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
