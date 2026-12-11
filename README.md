# Lunvex Mail

Self-hosted, Owner-managed, multi-domain, multi-user receive-only email address manager for custom domains.

## Overview

**Lunvex Mail** provides a clean unified web interface and direct Postfix mail-delivery pipeline for managing both disposable (TTL-bound) and permanent (`never`) email addresses across multiple receiving domains and isolated user accounts:

- **Owner & isolated user accounts (receive-only):** Administrator (`owner`) provisions isolated private user accounts (`role = 'user'`) with explicit allowed-domain ACLs (`owner_domain_permissions`), optional per-user storage quotas (`quota_bytes`) alongside global quotas (`owner_storage_usage_counters` + `storage_usage_counters`), and per-user active address caps. Public self-signup, paid tiers, reading other users' mailboxes, and outbound SMTP sending/relaying are excluded by design across the UI, API, PHP-FPM (`disable_functions = mail`), and Postfix.
- **Multi-domain Postfix routing & DNS diagnostics:** Manage primary and secondary receiving domains (`pending_dns`, `active`, `paused`, `archived`, IDN Punycode normalization) with live DNS checks (`MX` / `A` / optional `AAAA`, SPF/DMARC setup copy boxes), non-destructive dependency inspection and safe archiving, SQL `v_active_postfix_domains` + `v_active_postfix_recipients` enforcement at `RCPT TO`, and `EX_TEMPFAIL` on transient DB errors.
- **Equal support for temporary and permanent addresses:** Create random or manual addresses on permitted active domains bound to optional site labels with TTL presets (`10m`, `1h`, `24h`, `7d`, `never`). Permanent addresses strictly store `expires_at IS NULL`.
- **Direct Postfix pipe delivery:** Incoming mail flows `Postfix :25 -> pipe -> PHP CLI (bin/ingest.php) -> MariaDB + private storage` using the trusted SMTP envelope recipient (`recipient_limit = 1`), checking domain status, account status, domain ACL, and both global + per-user quotas via least-privilege SQL (`v_ingest_account_state`, zero access to password hashes).
- **Untrusted MIME & HTML safety:** Uses `zbateson/mail-mime-parser` with strict part/depth/size limits and `symfony/html-sanitizer` allowlist sanitization. HTML bodies render inside an isolated `<iframe sandbox="" referrerpolicy="no-referrer">` with restrictive CSP, a collapsible blocked-resources notice (`1x1` tracking pixels suppressed), safe horizontal scroll wrappers for wide data tables, extracted **Links in message** verification cards with no-referrer opens, a unified `View` menu (`Formatted HTML`, `Reader mode`, `Plain text`, and `Original HTML` when HTML exists), `Compact` / `Full width` card width toggle, and optional persisted frame height with viewport clamping and reset control.
- **Address collections & pointer Drag & Drop UX:** Supports per-account optional **Address Collections** (max `1` collection per address or `Uncategorized`, one-time seeded defaults `Personal`/`Temporary`/`Work` that never respawn if deleted, and `Auto collection` routing), inline quick address creation with per-user domain switcher and inbox domain filter, dedicated pointer-events **Drag & Drop** (drag handle grip, collapsed folder hover auto-expand, edge auto-scroll, `Escape` cancel, Toast **Undo** + accessible row menu), collapsible/resizable sidebar rail and closed-by-default resizable reader pane, plus dedicated **Addresses** and **Settings** views.
- **OTP extraction & anti-spam quarantine:** Context-aware English/Russian verification code extraction with one-click inbox copy (without prematurely marking mail read), deterministic category classification (`otp`, `account`, `orders`, `notifications`, `other`), orthogonal `Spam` quarantine folder with manual overrides, normalized allow/block lists, ordered rules, attachment/rate policies, and optional Redis-free local **Rspamd** integration.
- **Full-width Administration workspace & encrypted backups:** Owner-only `#admin/*` 2-zone workspace with collapsible desktop/mobile section navigation (*Overview*, *Users*, *Domains*, *Storage*, *Backups*, *Mail policy*, *Anti-spam*, *Retention*, *System*, *Logs & Security*), verified **manifest v5** `.tar.gz` + encrypted Google Drive (`rclone crypt`) backups processed cleanly via isolated background workers (`bin/worker.php`, `bin/collector.php`, `bin/cleanup.php`, `bin/storage-permissions.php`), preserving backward-safe `--allow-incomplete` upgrade restores from `v2`–`v4`.
- **Carbon Industrial UI & localization:** Neutral Carbon dark theme (`#0C0D0E` / `#17191B` with Acid Lime `#C4E86B` accent by default, plus Light and System modes) defined in [docs/design-system.md](docs/design-system.md), owner-persisted **Interface scale** (`90%`–`150%`) independent of **Density** (`Compact`/`Comfortable`), English (`en`) default with strict locale timestamps (`en`/`ru`), keyboard command palette (`Ctrl/Cmd+K`), persisted resizable desktop panes, streamlined mobile drawer/list/reader workflow, and versioned static-shell PWA support without caching private email payloads.
- **Versioned Integration API & Browser Companion (`v1.4.0`):** Scoped `/api/v1/*` REST API ([docs/openapi-v1.yaml](docs/openapi-v1.yaml)) backed by PKCE device pairing (`#pair?code=...`), rotating `15m` / `30d`–`90d` opaque SHA-256-hashed tokens, single-use replay detection, reauth-gated Personal API Tokens (`lvx_pat_*`), cursor pagination, atomic idempotency, independent `#settings/<tab>` 4-section workspace (*General*, *Account & security*, *Browser integration*, *API tokens*) with compact mobile/high-scale navigation, and direct installation from **Settings -> Browser integration** for **Lunvex Mail Companion** `v1.0.2` (AMO unlisted-signed Firefox `.xpi` for `Firefox 140.0+` / `Android 142.0+` without forced `download` + secondary XPI download & 3-entry `updates.json`, alongside Chromium developer ZIP / Chrome Web Store Unlisted package, served strictly read-only via Nginx `/downloads/extensions/`).

## Screenshots (Dark Theme, Synthetic Data)

| Desktop Inbox & Reader (Dark EN) | Administration Console (Dark EN) | Mobile Reader (Dark) |
| --- | --- | --- |
| ![Desktop Dark EN](docs/screenshots/desktop-dark-en.png) | ![Administration Console Dark](docs/screenshots/admin-overview-dark.png) | ![Mobile Dark](docs/screenshots/mobile-dark-reader.png) |

## Requirements

- **Linux host** (tested on Ubuntu 24.04 LTS)
- **PHP 8.3+** (verified on **PHP 8.3** and **PHP 8.5**) with `pdo_mysql`, `mbstring`, `fileinfo`, `xml`, `intl`, `json`
- **MariaDB 10.11+ / 11.x**
- **Nginx + PHP-FPM**
- **Postfix** with `postfix-mysql`
- **Composer 2** (build/install time only; no Node.js or Redis required in production)

## Quick Start & Installation

See [docs/deployment.md](docs/deployment.md) for full step-by-step installation instructions, including:
- Least-privilege MariaDB database and user provisioning (`lunvex_app`, `lunvex_ingest`, `lunvex_postfix`)
- Required DNS records (`A` for `mail` and `temp`, `MX`, `TXT` SPF `v=spf1 -all`, `_dmarc` `v=DMARC1; p=reject`)
- Parameterized Nginx, PHP-FPM, Postfix, systemd timer, and logrotate templates under `deploy/`
- Initial migration (`bin/migrate.php`) and owner account creation (`bin/owner.php`)

For local development and verification, a self-contained Docker test stack is available under [docker/compose.test.yml](docker/compose.test.yml).

## Operations, Upgrade, Backup & Migration

- **Operations & Queue Diagnostics:** [docs/operations.md](docs/operations.md) (service control, Postfix lookup & queue inspection, adding independent sites alongside Lunvex Mail in Nginx)
- **Backup & Restore:** `bin/backup.php --mode=essential` preserves owner credentials, domains, addresses, tombstones, settings, and pinned archive messages/files (excluding transient unpinned temporary mail). `--mode=full` captures all currently existing mail. Restore via `bin/restore.php` with SHA-256 checksum verification.
- **Migration Format & Cutover:** [docs/migration-format.md](docs/migration-format.md) and [docs/migration-cutover.md](docs/migration-cutover.md) (`bin/import.php --dry-run` for `lunvex-export-v1` bundles).

## Limitations & Security Boundaries

- **Receive-only:** Outbound email sending and SMTP relay are intentionally unsupported.
- **Notifications:** Live in-app updates, sound alerts, and browser Desktop Notifications operate while the application tab/PWA is open; background push when the browser is completely closed (Web Push) is scheduled for a future release in [ROADMAP.md](ROADMAP.md).
- **Offline cache:** The PWA service worker caches only static UI shell assets; API endpoints, message HTML, OTP codes, `.eml` files, and attachments are never stored in Cache Storage, `localStorage`, or `IndexedDB`.

## Documentation Index

- [Architecture Specification](docs/architecture.md)
- [Carbon Industrial Design System](docs/design-system.md)
- [Database Schema & Roles](docs/database.md)
- [HTTP API Reference](docs/api.md)
- [Integration REST API v1 OpenAPI Specification](docs/openapi-v1.yaml)
- [Browser Integration Architecture (`v1.4.0`)](docs/v140-browser-integration-architecture.md)
- [Extension Signing & Distribution Guide](docs/extension-signing.md)
- [Lunvex Mail Companion Privacy Policy](extension/PRIVACY.md)
- [Deployment Guide](docs/deployment.md)
- [Operations & Administration](docs/operations.md)
- [Migration Format (`lunvex-export-v1`)](docs/migration-format.md)
- [Production Cutover & Rollback Plan](docs/migration-cutover.md)
- [VPS Deployment & Cutover Handoff](DEPLOY_HANDOFF.md)
- **Upgrade Guide (`v1.4.0-rc.1` -> `v1.4.0-rc.3` -> `v1.4.0` / `v1.3.0` -> `v1.4.0`):** [UPDATE_HANDOFF.md](UPDATE_HANDOFF.md) (plus initial setup in [DEPLOY_HANDOFF.md](DEPLOY_HANDOFF.md))
- [Encrypted Google Drive Backups (`rclone crypt`) & DR](docs/backups-rclone.md)
- [Dependencies & Licenses](docs/dependencies.md)
- [Acceptance Verification Report](docs/acceptance.md)
- [Changelog](CHANGELOG.md)
- [Roadmap](ROADMAP.md)
- [Security Policy](SECURITY.md)

## License

Original source code in this repository is licensed under the **MIT License** ([LICENSE](LICENSE)); final copyright holder attribution will be confirmed prior to public repository publication. Third-party package and icon licenses are documented in [docs/dependencies.md](docs/dependencies.md) and [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
