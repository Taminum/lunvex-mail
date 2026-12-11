# Lunvex Mail

**English** | [Русский](README.ru.md)

Self-hosted, owner-managed, **receive-only** multi-domain and multi-user email address manager for custom domains, built with **PHP 8.3/8.5**, **MariaDB 10.11+/11.x**, **Nginx**, **Postfix**, vanilla ES modules, and an optional MV3 browser companion.

> **Status:** **Maintenance & Real-world Usage** (`v1.4.1`). Core milestones (`v1.0.0`–`v1.4.1`) are complete; active development is focused on reliability, security fixes, and real-world self-hosted upkeep.

---

## Why Lunvex Mail

- **Private Aliases Without Outbound Risk:** Create disposable TTL-bound (`10m`, `1h`, `24h`, `7d`) or permanent (`never`) addresses across one or multiple custom domains. Outbound SMTP sending and relaying are disabled across the web UI, API, PHP-FPM, and Postfix by design.
- **Direct Postfix Delivery Pipeline:** Incoming mail flows `Postfix :25 -> pipe -> PHP CLI (bin/ingest.php) -> MariaDB + private storage` using least-privilege SQL views (`v_active_postfix_domains`, `v_active_postfix_recipients`, `v_ingest_account_state`).
- **Untrusted HTML & Tracker Isolation:** Server-side MIME parsing (`zbateson/mail-mime-parser`) and allowlist HTML sanitization (`symfony/html-sanitizer`) render inside `<iframe sandbox="" referrerpolicy="no-referrer">` with strict CSP, tracking-pixel suppression, extracted safe links, Reader Mode, and explicit `View -> Original HTML`.
- **Instant OTP Detection & Smart Collections:** English and Russian verification-code extraction with unread-preserving copy, automatic categories, user collections with Drag & Drop + Undo, and optional Rspamd / rule-based quarantine (`Spam`).
- **Multi-User & Multi-Domain Isolation:** Owner provisions isolated user accounts (`role = 'user'`) with explicit domain ACLs (`owner_domain_permissions`), per-user and global storage quotas, DNS diagnostics (`MX` / `A` / `AAAA` / SPF / DMARC), and a full-width `#admin/*` console.
- **Verified & Encrypted Backups:** Local manifest-v5 `.tar.gz` backups with SHA-256 verification, GFS/manual retention + dry-run preview, and worker-isolated `rclone crypt` cloud sync (e.g., encrypted Google Drive).
- **Scoped REST API v1 & Browser Companion:** PKCE-paired MV3 extension (`Firefox 140+` & `Chromium 116+`) and Personal API Tokens (`lvx_pat_*`) built cleanly for **your own** origin (`LUNVEX_ORIGIN`, `LUNVEX_EXTENSION_ID`).
- **Carbon Industrial UI & Safe PWA:** Dark-first interface (`#0C0D0E` / `#17191B` / `#C4E86B` Acid Lime) with Light/System themes, `90%–150%` UI scaling, full **English / Russian** localization, and a static-shell Service Worker (`sw.js`) that never caches API or email data.

---

## Screenshots (Dark Theme, Synthetic Data)

| Desktop Inbox & Reader (EN) | Desktop Inbox (RU) | Mobile Reader (Dark) |
| --- | --- | --- |
| ![Desktop Dark EN](docs/screenshots/desktop-dark-en.png) | ![Desktop Dark RU](docs/screenshots/desktop-dark-ru.png) | ![Mobile Dark Reader](docs/screenshots/mobile-dark-reader.png) |

| Administration Console | Settings -> Browser Integration | Browser Companion Popup |
| --- | --- | --- |
| ![Admin Overview Dark](docs/screenshots/admin-overview-dark.png) | ![Settings Browser Integration Dark](docs/screenshots/settings-integration-dark.png) | ![Companion Popup Dark](docs/screenshots/companion-popup-dark.png) |

---

## Requirements

- **Linux host** (tested on Ubuntu 24.04 LTS)
- **PHP 8.3+** (verified on **PHP 8.3** and **PHP 8.5**) with `pdo_mysql`, `mbstring`, `fileinfo`, `xml`, `intl`, `json`
- **MariaDB 10.11+** or **11.x** (tested on **10.11.20** and **11.8.10**)
- **Nginx + PHP-FPM** and **Postfix** (`postfix-mysql`)
- **Composer 2** (install/upgrade time only; production runtime uses zero Node.js build steps)
- *Optional:* **Node.js 20+** (only if building your own **Lunvex Mail Companion** packages from `extension/`), **rclone** (encrypted off-site backups), **Rspamd** (local anti-spam scoring)

---

## Quick Start

### 1. Local Evaluation (Docker Compose Test Stack)

Try the full stack locally (`Nginx + PHP-FPM + Postfix :12525 + MariaDB`) using synthetic `.example.test` domains:

```bash
composer install
docker compose -f docker/compose.test.yml up -d --build
```

Then open `http://127.0.0.1:18080` in your browser (test owner credentials are configured in [docker/compose.test.yml](docker/compose.test.yml)).

### 2. Production VPS Installation

For hardened production installation (least-privilege MariaDB users, Nginx/PHP-FPM/Postfix templates, systemd workers/timers, TLS via Certbot, `bin/migrate.php`, `bin/owner.php`, and `bin/preflight.php`), follow **[docs/deployment.md](docs/deployment.md)** and **[DEPLOY_HANDOFF.md](DEPLOY_HANDOFF.md)**.

---

## Browser Companion (`extension/`)

Public releases ship clean source code under [extension/](extension/) **without** prebuilt `.xpi`/`.zip` packages or hardcoded third-party domains. If you do not build extension packages for your server, **Settings -> Browser integration** cleanly displays `Not built on this server` with zero broken downloads.

To build **Lunvex Mail Companion** strictly pinned to **your own** HTTPS instance:

```bash
cd extension
npm ci
npm test

# Production build pinned to your server origin and Firefox add-on ID
LUNVEX_ORIGIN=https://mail.yourdomain.example \
LUNVEX_EXTENSION_ID=companion@mail.yourdomain.example \
node scripts/build.mjs
```

- `node scripts/build.mjs --dev-only` builds local dev bundles without writing server release artifacts.
- See [extension/README.md](extension/README.md), [docs/extension-signing.md](docs/extension-signing.md) (Mozilla AMO Unlisted signing via `sign-firefox.ps1`), [extension/CHROMEWEBSTORE.md](extension/CHROMEWEBSTORE.md), and [extension/PRIVACY.md](extension/PRIVACY.md) for packaging, self-hosted `updates.json`, and permission details.

---

## Security & Scope Boundaries

- **Receive-only:** Outbound SMTP sending, relay, replies, forwarding, and public self-registration do not exist.
- **Notifications:** Real-time polling, sound alerts, and browser Desktop Notifications run while the app tab or Companion alarm poll is active; background Web Push when closed is deferred in [ROADMAP.md](ROADMAP.md).
- **Offline Storage Hygiene:** Service Worker (`public/sw.js`) caches only versioned UI shell assets (`/assets/*`, icons, manifest); `/api/*`, emails, OTP codes, `.eml` files, and attachments are strictly excluded from Cache Storage, `localStorage`, and `IndexedDB`.

---

## Documentation Index

| Area | Document |
| --- | --- |
| Architecture & Design | [Architecture](docs/architecture.md) · [Design System](docs/design-system.md) · [Database Schema & Roles](docs/database.md) |
| API & Browser Extension | [Web HTTP API](docs/api.md) · [OpenAPI v1](docs/openapi-v1.yaml) · [Browser Integration Spec](docs/v140-browser-integration-architecture.md) · [Extension Guide](extension/README.md) · [Extension Signing](docs/extension-signing.md) · [Extension Privacy](extension/PRIVACY.md) |
| Deployment & Operations | [Deployment Guide](docs/deployment.md) · [Operations](docs/operations.md) · [Deploy Handoff](DEPLOY_HANDOFF.md) · [Upgrade Guide](UPDATE_HANDOFF.md) |
| Backups & Migration | [Encrypted rclone Backups](docs/backups-rclone.md) · [Migration Format](docs/migration-format.md) · [Cutover & Rollback](docs/migration-cutover.md) |
| Verification & Governance | [Acceptance Report](docs/acceptance.md) · [Release Checklist](docs/release-checklist.md) · [Changelog](CHANGELOG.md) · [Roadmap](ROADMAP.md) · [Contributing](CONTRIBUTING.md) · [Security Policy](SECURITY.md) · [Dependencies](docs/dependencies.md) · [Third-Party Notices](THIRD_PARTY_NOTICES.md) |

---

## License

Original source code is licensed under the **[MIT License](LICENSE)** (`Copyright (c) 2026 Taminum`). Third-party packages and static icon attributions are listed in [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) and [docs/dependencies.md](docs/dependencies.md).
