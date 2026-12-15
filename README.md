# Lunvex Mail

**English** | [Русский](README.ru.md)

> **Self-hosted email address manager for custom domains.** Temporary and permanent inboxes, instant OTP codes, and browser integration.

Lunvex Mail is an owner-managed, **receive-only** mail portal for creating disposable or permanent email aliases across your own domains. Incoming mail arrives directly through Postfix, opens safely with external trackers blocked, and works across isolated user accounts, encrypted backups, and the optional **Lunvex Mail Companion** browser extension.

> **Status:** **Maintenance & Real-world Usage** (`v1.4.2`). Core feature development is complete; v1.4.2 introduces one-command Docker deployment on Ubuntu VPS (`install.sh`) with prebuilt GHCR images, plus an isolated local `--demo` mode (including an optional Windows Docker Desktop demo via `install.ps1`).

![Lunvex Mail Desktop Inbox and Reader](docs/screenshots/desktop-dark-en.png)

---

## Quick Start

### Option A — Production VPS Setup (`Ubuntu 24.04 / 26.04 LTS`, `amd64`) — Recommended

Primary one-command installation using prebuilt GHCR containers (`Nginx + PHP-FPM + Postfix + Internal LMTP + MariaDB + Certbot`):

```bash
curl -fsSL https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2/install.sh | sudo bash
```

### Option B — Local Evaluation Demo (`http://127.0.0.1:18088`)

Zero domain, DNS, SMTP port `25`, or TLS setup (pre-seeded with synthetic OTP messages):

- **Linux / Ubuntu WSL2 (`amd64`):**
  ```bash
  curl -fsSL https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2/install.sh | bash -s -- --demo
  ```
- **Windows 10/11 `x64` (Additional local demo option via PowerShell + existing Docker Desktop in Linux containers mode):**
  ```powershell
  irm https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2/install.ps1 | iex
  ```

At completion, the installer prints `http://127.0.0.1:18088` and generated login credentials. Manage or remove anytime with `lunvex-mail status` and `lunvex-mail uninstall --purge` (Linux) / `lunvex-mail uninstall -Purge` (Windows).

Prefer inspecting before running? Download `install.sh` (Linux) or `install.ps1` (Windows) first — see **[docs/docker-operations.md](docs/docker-operations.md)** for full flags, Windows CLI syntax, encrypted Google Drive backups, UFW firewall notes, digest pinning, and troubleshooting.

### Option C — Manual Native Linux Installation

For operators deploying directly on systemd without Docker, see **[docs/deployment.md](docs/deployment.md)** and **[DEPLOY_HANDOFF.md](DEPLOY_HANDOFF.md)**.

---

## Key Features

- **Temporary & Permanent Aliases:** Issue time-limited (`10m`, `1h`, `24h`, `7d`) or permanent (`never`) addresses across one or multiple custom domains.
- **Receive-Only Security Model:** Outbound SMTP sending, relaying, replies, forwarding, and public self-registration are disabled across the web UI, API, and Postfix.
- **Tracker-Free HTML Viewing:** Incoming emails are sanitized server-side and isolated without scripts or remote pixel requests, with Reader Mode and explicit per-message `Original HTML` support.
- **Instant OTP Extraction & Organization:** Automatic English and Russian verification-code detection without marking messages as read, user collections with Drag & Drop + Undo, and optional Rspamd / rule-based spam quarantine.
- **Isolated Users & Domain ACLs:** Owner-provisioned accounts with per-domain permissions, per-user and global storage quotas, DNS diagnostics, and an Administration console.
- **Verified & Encrypted Backups:** Integrity-checked local `.tar.gz` backups with configurable retention and optional encrypted cloud sync (`rclone`).
- **Browser Companion & API:** Scoped REST API v1 (PKCE device pairing + PATs) for **Lunvex Mail Companion** (`Firefox 140+` & `Chromium 116+`), pinned exclusively to **your own** domain, alongside EN/RU UI, Dark/Light/System themes, and a static-shell PWA.

<details>
<summary>More screenshots (Russian UI, Mobile, Administration, Browser Integration, Companion)</summary>

| Desktop Inbox (RU) | Mobile Reader |
| --- | --- |
| ![Desktop Dark RU](docs/screenshots/desktop-dark-ru.png) | ![Mobile Dark Reader](docs/screenshots/mobile-dark-reader.png) |

| Administration Console | Settings -> Browser Integration | Companion Popup |
| --- | --- | --- |
| ![Admin Overview Dark](docs/screenshots/admin-overview-dark.png) | ![Settings Browser Integration Dark](docs/screenshots/settings-integration-dark.png) | ![Companion Popup Dark](docs/screenshots/companion-popup-dark.png) |

</details>

---

## Browser Companion (`extension/`)

Public source releases under [extension/](extension/) ship **without** prebuilt `.xpi`/`.zip` binaries or hardcoded server domains. Until you build packages for your own server, **Settings -> Browser integration** shows a neutral `Not built on this server` state.

Build **Lunvex Mail Companion** pinned to **your own** HTTPS instance:

```bash
cd extension
npm ci
npm test

LUNVEX_ORIGIN=https://mail.yourdomain.example \
LUNVEX_EXTENSION_ID=companion@mail.yourdomain.example \
node scripts/build.mjs
```

- Use `node scripts/build.mjs --dev-only` for local dev bundles without modifying `public/downloads/extensions/`.
- See [extension/README.md](extension/README.md), [docs/extension-signing.md](docs/extension-signing.md), [extension/CHROMEWEBSTORE.md](extension/CHROMEWEBSTORE.md), and [extension/PRIVACY.md](extension/PRIVACY.md) for Firefox AMO Unlisted signing, self-hosted `updates.json`, and permissions details.

---

## Requirements

- **Recommended Primary (Docker):** Docker Engine + Docker Compose v2 on `Ubuntu 24.04 / 26.04 LTS` (`linux/amd64`) via [install.sh](install.sh); **Windows 10/11 `x64` + Docker Desktop** (Linux containers) is supported as an additional local `--demo` option via [install.ps1](install.ps1)
- **Native Alternative:** Linux (`Ubuntu 24.04 / 26.04 LTS`), **PHP 8.3+** (`pdo_mysql`, `mbstring`, `fileinfo`, `xml`, `intl`, `json`; verified on PHP 8.3 & 8.5), **MariaDB 10.11+ / 11.x**, **Nginx + PHP-FPM**, **Postfix** (`postfix-mysql`), **Composer 2**
- *Optional:* **Node.js 20+** (only for building Companion), **rclone** (encrypted remote backups), **Rspamd**

---

## Scope & Limitations

- **Receive-only:** No outgoing mail, relay, replies, forwarding, or open user signups.
- **No background Web Push when closed:** Live updates and Desktop Alerts work while the web tab or Companion background alarm is running; offline Web Push is deferred in [ROADMAP.md](ROADMAP.md).
- **Offline cache hygiene:** The static-shell Service Worker (`public/sw.js`) caches only UI shell assets and never stores `/api/*`, messages, `.eml` files, OTP codes, or attachments.

---

## Documentation

| Area | Documents |
| --- | --- |
| Architecture & Design | [Architecture](docs/architecture.md) · [Design System](docs/design-system.md) · [Database Schema & Roles](docs/database.md) |
| API & Extension | [Web HTTP API](docs/api.md) · [OpenAPI v1](docs/openapi-v1.yaml) · [Browser Integration Spec](docs/v140-browser-integration-architecture.md) · [Extension Guide](extension/README.md) · [Signing](docs/extension-signing.md) · [Privacy](extension/PRIVACY.md) |
| Deployment & Ops | [Docker Operations](docs/docker-operations.md) · [Native Deployment](docs/deployment.md) · [Operations](docs/operations.md) · [Deploy Handoff](DEPLOY_HANDOFF.md) · [Upgrade Guide](UPDATE_HANDOFF.md) |
| Backups & Migration | [Encrypted Backups](docs/backups-rclone.md) · [Migration Format](docs/migration-format.md) · [Cutover & Rollback](docs/migration-cutover.md) |
| Governance | [Acceptance Report](docs/acceptance.md) · [Release Checklist](docs/release-checklist.md) · [Changelog](CHANGELOG.md) · [Roadmap](ROADMAP.md) · [Contributing](CONTRIBUTING.md) · [Security Policy](SECURITY.md) · [Dependencies](docs/dependencies.md) · [Third-Party Notices](THIRD_PARTY_NOTICES.md) |

---

## License

Licensed under the **[MIT License](LICENSE)** (`Copyright (c) 2026 Taminum`). Third-party package notices are listed in [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) and [docs/dependencies.md](docs/dependencies.md).
