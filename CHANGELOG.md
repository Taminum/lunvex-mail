# Changelog

All notable changes to **Lunvex Mail** will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project aims to adhere to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed
- Hardened `.gitignore` rules for `.env.*` variants, private keys/certificates, archives, and database/log artifacts.
- Updated `DEPLOY_HANDOFF.md` for a clean VPS installation workflow (legacy migration skipped by owner decision).

## [1.0.0-rc.1] - 2026-12-02

### Added
- **Release Candidate & VPS Deployment Kit:** Added read-only preflight checker (`bin/preflight.php`), release packaging script (`deploy/scripts/package-rc.sh`), DBA migration-privilege clarifications in `deploy/mariadb/grants.sql.template`, and comprehensive VPS handoff guide (`DEPLOY_HANDOFF.md`).
- **Repository & Licensing:** Initialized clean Git repository on `main`, adopted MIT License (`LICENSE`, `composer.json`), and documented third-party licenses in `THIRD_PARTY_NOTICES.md` and `docs/dependencies.md`.
- **Database & Configuration:** Added `migrations/001_initial_schema.sql` (strict UTC timestamps, `expires_at IS NULL` for `never`, `address_tombstones`, deduplication constraint `(address_id, delivery_fingerprint)`, and read-only `v_active_postfix_recipients` view), `AppConfig`, `Connection`, and idempotent `Migrator`.
- **Mail Core & Security:** Implemented `MimeParserAdapter` (`zbateson/mail-mime-parser`, including `multipart/related` inline `cid:` resolution regardless of fallback `Content-Disposition`), `HtmlSanitizerService` (`symfony/html-sanitizer` allowlist, remote resource blocking, safe CSS & `cid:` filtering), `OtpExtractor` (context-aware RU/EN extraction), `MessageClassifier`, `FileStorage` (atomic staging + path traversal protection), `DeliveryService`, and `RetentionService`.
- **Auth, Repositories, API & CLI:** Implemented `OwnerAuthService` (Argon2id/bcrypt, persistent login rate limiting, hardened sessions, CSRF), `AddressRepository`, `MessageRepository`, `BackupService` (`essential` and `full` modes), `ImportService` (`lunvex-export-v1` with `--dry-run` and SHA-256 verification), `ApiRouter`, `public/index.php` (hardened CSP with `script-src 'self'` and `style-src` alignment for sandboxed email sheets), `public/api.php`, and CLI commands (`bin/migrate.php`, `bin/owner.php`, `bin/ingest.php`, `bin/cleanup.php`, `bin/backup.php`, `bin/restore.php`, `bin/import.php`).
- **Web UI & PWA:** Built dark-first neutral graphite UI (`public/assets/css/app.css`) with Light/System themes, EN/RU localization (`public/assets/i18n/`), all 5 category filters, compact settings & account menu, persisted splitter widths, unambiguous OTP binding, sandboxed HTML iframe with safe inline CID hydration, command palette (`Ctrl/Cmd+K`), mobile 3-screen History navigation, and static-shell PWA service worker (`public/sw.js`).
- **Deployment, Documentation & Testing:** Added parameterized production templates (`deploy/`, including `fastcgi_hide_header` deduplication in Nginx), CI workflow (`.github/workflows/ci.yml`), Docker test host (`docker/`), PHPUnit unit/integration suites verified on PHP 8.3.6 and PHP 8.5.13, Postfix/Nginx/Playwright Firefox acceptance suite, and [docs/acceptance.md](docs/acceptance.md) with dark-theme screenshots (`docs/screenshots/`).
