# Lunvex Mail

Self-hosted, single-owner, receive-only personal email address manager for custom domains.

## Overview

**Lunvex Mail** provides a clean unified web interface and direct Postfix mail-delivery pipeline for managing both disposable (TTL-bound) and permanent (`never`) email addresses on your own domain:

- **Single owner, receive-only:** One owner account managed via CLI (`bin/owner.php`). Public registration, paid tiers, and outbound SMTP sending/relaying are excluded by design and enforced across the UI, API, PHP-FPM pool (`disable_functions = mail`), and Postfix.
- **Equal support for temporary and permanent addresses:** Create random or manual addresses bound to optional site labels with TTL presets (`10m`, `1h`, `24h`, `7d`, `never`). Permanent addresses strictly store `expires_at IS NULL`.
- **Direct Postfix pipe delivery:** Incoming mail flows `Postfix :25 -> pipe -> PHP CLI (bin/ingest.php) -> MariaDB + private storage` using the trusted SMTP envelope recipient (`recipient_limit = 1`), with read-only SQL recipient lookup (`v_active_postfix_recipients`) rejecting unknown, paused, or expired addresses at `RCPT TO` and returning `EX_TEMPFAIL` on transient errors.
- **Untrusted MIME & HTML safety:** Uses `zbateson/mail-mime-parser` with strict part/depth/size limits and `symfony/html-sanitizer` allowlist sanitization. HTML bodies render inside an isolated `<iframe sandbox="" referrerpolicy="no-referrer">` with restrictive CSP, a collapsible blocked-resources notice (`1x1` tracking pixels suppressed), safe horizontal scroll wrappers for wide data tables, extracted **Links in message** verification cards with no-referrer opens, a unified `View` menu (`Formatted HTML`, `Reader mode`, `Plain text`, and `Original HTML` when HTML exists), `Compact` / `Full width` card width toggle, and optional persisted frame height with viewport clamping and reset control.
- **Address collections & workspace UX:** Supports optional owner-managed **Address Collections** (max `1` collection per address or `Uncategorized`, one-time seeded defaults `Personal`/`Temporary`/`Work` that never respawn if deleted, and `Auto collection` routing permanent vs finite addresses), inline quick address creation and selection bar, collapsible/resizable sidebar rail and closed-by-default resizable reader pane, plus dedicated **Addresses** and **Settings** views.
- **OTP extraction & anti-spam quarantine:** Context-aware English/Russian verification code extraction with one-click inbox copy (without prematurely marking mail read), deterministic category classification (`otp`, `account`, `orders`, `notifications`, `other`), orthogonal `Spam` quarantine folder with manual overrides, normalized allow/block lists, ordered rules, attachment/rate policies, and optional Redis-free local **Rspamd** integration.
- **Built-in Administration console & encrypted backups:** Dedicated `#admin/*` workspace (*Overview*, *Storage*, *Backups*, *Mail policy*, *Anti-spam*, *Retention*, *System*, *Logs & Security*) managing dynamic `KiB`/`MiB`/`GiB` storage quotas, Postfix limit alignment, retention rules, collector/queue-probe telemetry (`lunvex-queue-probe`), UTC system events & audit logs, secondary session revocation, and verified **manifest v4** `.tar.gz` + encrypted Google Drive (`rclone crypt`) backups processed cleanly via isolated background workers (`bin/worker.php`, `bin/collector.php`, `bin/cleanup.php`, `bin/storage-permissions.php`).
- **Carbon Industrial UI & localization:** Neutral Carbon dark theme (`#0C0D0E` / `#17191B` with Acid Lime `#C4E86B` accent by default, plus Light and System modes) defined in [docs/design-system.md](docs/design-system.md), owner-persisted **Interface scale** (`90%`–`150%`) independent of **Density** (`Compact`/`Comfortable`), English (`en`) default with strict locale timestamps (`en`/`ru`), keyboard command palette (`Ctrl/Cmd+K`), persisted resizable desktop panes, streamlined mobile drawer/list/reader workflow, and versioned static-shell PWA support without caching private email payloads.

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
- [Deployment Guide](docs/deployment.md)
- [Operations & Administration](docs/operations.md)
- [Migration Format (`lunvex-export-v1`)](docs/migration-format.md)
- [Production Cutover & Rollback Plan](docs/migration-cutover.md)
- [VPS Deployment & Cutover Handoff](DEPLOY_HANDOFF.md)
- [Routine VPS Upgrade Guide (`v1.1.0` / `v1.2.0-rc.1` -> `v1.2.0`)](UPDATE_HANDOFF.md)
- [Encrypted Google Drive Backups (`rclone crypt`) & DR](docs/backups-rclone.md)
- [Dependencies & Licenses](docs/dependencies.md)
- [Acceptance Verification Report](docs/acceptance.md)
- [Changelog](CHANGELOG.md)
- [Roadmap](ROADMAP.md)
- [Security Policy](SECURITY.md)

## License

Original source code in this repository is licensed under the **MIT License** ([LICENSE](LICENSE)); final copyright holder attribution will be confirmed prior to public repository publication. Third-party package and icon licenses are documented in [docs/dependencies.md](docs/dependencies.md) and [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
