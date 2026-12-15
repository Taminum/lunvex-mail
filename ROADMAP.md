# Lunvex Mail — Product Roadmap

**Status:** **`v1.4.2`** (**Maintenance & Real-world Usage**). Core development milestones (`v1.0.0` through `v1.4.0`), public-release portability (`v1.4.1`), and one-command Docker distribution (`v1.4.2`) are complete; ongoing work focuses on reliability, security, and maintenance.
**Product:** Independent, self-hosted, single-owner, receive-only multi-domain email address manager.  
**Repository:** `Taminum/lunvex-mail` (`main` default branch; MIT license `Copyright (c) 2026 Taminum`).

---

## 1. Product Principles

- Keep **Lunvex Mail** strictly independent from legacy codebases and assets; preserve the clean repository and commit history.
- Single owner, no public registration, no outgoing SMTP sending/relaying, no paid tiers, no mandatory third-party cloud dependencies.
- English (`en`) is the default UI language; Russian (`ru`) is fully supported via dedicated i18n dictionaries. Neutral dark graphite is the default theme; light and system modes remain available.
- Desktop-first, compact, responsive three-pane email client with clean mobile workflow; avoid decorative dashboard clutter.
- Routine application administration belongs in the web UI without SSH, while host provisioning, disk expansion, OAuth authorization, and privileged service configuration remain deployment responsibilities.
- Preserve security boundaries at all times: `sandbox=""` HTML isolation without `allow-same-origin` or `allow-scripts`, restrictive CSP, remote resource blocking by default, private storage outside webroot, CSRF, least privilege, receive-only SMTP, and protection of pinned mail.
- All displayed settings, quotas, statuses, and counters must reflect real persisted configuration and measured state.
- Preserve existing user data, mail, pins, and settings seamlessly across future upgrades (`v1.0.0-rc.1` -> `v1.0.0-rc.2` -> `v1.0.0` -> `v1.1.0+`).

---

## 2. Roadmap Overview

| Version | Milestone | Main Deliverables |
| --- | --- | --- |
| `v0.1.0` | Core Foundation & Prototype | Clean `main` repo, MIT license adoption plan, PostgreSQL/MariaDB schema, core config/TTL domain logic, SVG brand mark & verified desktop/mobile prototype (**Completed**) |
| `v0.5.0` | Backend Engine & Mail Pipeline | Owner auth & persistent rate limiting, address/tombstone repos, MIME parser (`zbateson/mail-mime-parser`), HTML allowlist sanitizer (`symfony/html-sanitizer`), RU/EN OTP extraction, local classifier, Postfix `pipe` ingest, retention & backup/import CLIs (**Completed**) |
| `v1.0.0-rc.1` | Full Web App & Deployment Kit | Dark-first EN/RU web UI, safe static-shell PWA, Linux/Postfix/Nginx/PHP-FPM templates, preflight checker, clean-install VPS handoff, CI, PHP 8.3/8.5 + Firefox E2E verification (**Completed**) |
| `v1.0.0-rc.2` | Reader Dark Mode & Layout Patch | Theme-adapted dark HTML email body, per-message `Original` look toggle with full tracker blocking intact, compact short-message sizing (no artificial min-height), non-resetting polling, full-card **Compact / Full width** reading pane toggle (`Maximize2`/`Minimize2`), seamless upgrade preserving `rc.1` data/settings (**Completed**) |
| `v1.0.0` | Foundation / Production Acceptance | Stable production baseline promoted from `v1.0.0-rc.2` after live VPS exploitation acceptance (`v1.0.0` tagged on private repo; public publication & `LICENSE` holder held) (**Completed**) |
| `v1.1.0` | Administration & Usability | Reader Mode, working Interface scale (`90%–150%`) & Density, unified View menu, per-message height & Reset, Web Administration console, unified runtime policy, dynamic storage quota (`KiB`/`MiB`/`GiB`), Backup v3 completeness & encrypted Google Drive backups (`rclone crypt`), 4-category GFS/manual backup retention + dry-run (`#1`), POSIX storage/queue probes (`bin/storage-permissions.php`, `lunvex-queue-probe`, cold-start `Pending telemetry` `#2`), `Pending dry-run` preview (`#3`), MariaDB `ER_CHECKREAD (1020)` concurrent delivery hardening, anti-spam/quarantine & optional Rspamd, retention policy, operational visibility & UTC logs (**Completed**) |
| `v1.2.0` | Design & Identity | Relay Flow 11 / Carbon Industrial design system, tokens (`#0C0D0E`/`#17191B`/`#C4E86B`), collapsible/resizable panes & mobile UX, real DB-backed Address Collections + Backup v4, adapted Addresses/Settings/Admin/Login (**Completed**) |
| `v1.3.0` | Domains & Users | Multi-domain receiving (`v_active_postfix_domains`, DNS diagnostics, IDN, safe archive), RBAC user accounts (`owner` / `user`), strict data isolation & domain ACLs, per-user/global dual storage quotas, full-width 2-zone Admin sidebar & responsive tables, pointer DnD + Undo, Backup Manifest v5 (**Completed**) |
| `v1.4.0` | Browser Integration | Scoped `/api/v1/*` REST API (PKCE device pairing, rotating refresh tokens with replay protection, PATs, idempotency, cursor pagination), Firefox-first **Lunvex Mail Companion** (`Firefox 140.0+` / `Android 142.0+` AMO unlisted `.xpi` + direct HTTPS prompt + `updates.json`, Chromium ZIP & CWS Unlisted bundle, responsive `125%`/`150%` popup + native theme scrollbars), independent 4-tab `#settings/<tab>` shell, compact mobile/150% global nav popover, tabbed non-clipping Admin security modal, immediate epoch-isolated reconnect sync & human-readable scopes (**Completed**) |
| `v1.4.1` | Public Release & Portability | Parameterized Companion build/signing (`LUNVEX_ORIGIN`, `LUNVEX_EXTENSION_ID`, `COMPANION_EXTENSION_ID`, `--dev-only`, neutral `not_built` UI state), clean self-contained release archive without prebuilt binaries, finalized MIT notice, EN/RU docs, issue templates, and security/provenance verification (**Completed**) |
| `v1.4.2` | One-Command Install & Docker Distribution | Three hardened `linux/amd64` GHCR images (`lunvex-mail`, `lunvex-mail-web`, `lunvex-mail-postfix`), isolated Compose networks (`frontend_net`/`db_net`/`ingest_net`/`egress_net`), RFC 2033 LMTP ingest daemon (`bin/lmtp-ingest.php`), ephemeral locked `lunvex_migrator`, primary Ubuntu VPS + Linux `--demo` installer (`install.sh` + `lunvex-mail` CLI), additional Windows Docker Desktop local `--demo` option (`install.ps1` + `lunvex-mail.ps1`), automated GHCR + Trivy + SBOM/SLSA release workflow, and permanent **Release Distribution Standard** (**Completed — Maintenance Mode**) |
| *Backlog* | Deferred Optional Ideas | Optional enhancements held indefinitely unless real-world usage requires them: optional CWS Unlisted catalog link, multi-server/multi-account Companion switching, enhanced PWA install/offline refinements (existing static-shell `sw.js` remains intact), privacy-preserving Web Push, Passkeys/WebAuthn, additional S3/SFTP/WebDAV backup targets (**Deferred — Inactive**) |

Versions describe release goals rather than fixed calendar dates. The `v1.0.x` reader & layout improvements ship immediately before/alongside `v1.0.0` acceptance rather than waiting for all `v1.1.0` administration modules.

---

## 3. Completed Baseline — `v1.0.0-rc.2` & `v1.0.0`

- **Theme-adapted dark email body:** Replace the light `#e5e8ee` default iframe canvas in dark mode with a dark neutral reading surface (`#14161a`), legible text, accessible link colors, and smart contrast adaptation for dark inline sender colors without blindly inverting images or mutating stored HTML.
- **Per-message Original look toggle:** Add a toolbar toggle on HTML messages to switch between Theme-adapted view (default) and Original look (sender styling & embedded safe CID images preserved on clean paper surface) while keeping server HTML sanitization, `sandbox=""`, `no-referrer`, and external image/tracker blocking completely active.
- **Natural short-message sizing:** Eliminate the fixed `420px` / `280px` artificial minimum height rectangle on short HTML emails while keeping `<iframe sandbox="">` free of `allow-same-origin` or `allow-scripts`; support safe compact heuristic sizing plus optional vertical resize without nested scroll traps or horizontal overflow.
- **Reading Pane Layout (`Compact` / `Full width`):**
  - Add a **Compact** vs **Full width** toggle button in the message toolbar using Lucide `Maximize2` / `Minimize2` icons.
  - `Compact`: centered bounded card (`max-width: 780px`) with comfortable reading measure.
  - `Full width`: spans the entire right reading pane width (including toolbar, header/subject/metadata, technical SMTP details, notices, OTP card, attachment chips, and message body) with compact outer padding and zero horizontal overflow, respecting user-resized sidebar widths.
  - Force full available width cleanly on mobile (`<= 900px`) without overwriting desktop preference.
  - Persist selection per-owner in `app_settings` (`reader_width`) + `localStorage` across messages, reloads, and re-logins while defaulting safely on upgrades from `v1.0.0-rc.1`.
  - Toggle cleanly without resetting the active message selection or scroll position; also prevent background 6-second polling from resetting the reader DOM/scroll when message state has not changed.
  - Full EN/RU localization and cache-busted service worker shell (`sw.js`).

---

## 4. `v1.0.0` — Production Acceptance & Baseline Sign-Off (Completed)

- Owner verified `v1.0.0-rc.2` in live VPS production exploitation and approved closing `v1.0.0` cleanly on `main`.
- Preserved immutable tags `v1.0.0-rc.1` and `v1.0.0-rc.2`; `LICENSE` copyright holder notice and public GitHub publication remain intentionally held pending separate sign-off.

---

## 5. `v1.1.0` — Administration & Usability (Completed)

### 5.1. P0/P1 — Reader Experience, OTP/Classifier Accuracy, i18n & Migration Fixes *(Implemented in `v1.1.0-rc.1`)*
*(Building upon `v1.0.0-rc.2` dark reader, Original look toggle, Compact/Full width layout, and non-resetting poll handling)*
- Added **Font size** (`Small`/`Default`/`Large`) and **Density** (`Compact`/`Comfortable`) preferences persisted per owner (`app_settings` + `localStorage`).
- Persisted manual vertical frame height per message (bounded `<= 100`-ID `localStorage` LRU storing dimensions only, cleared on logout/message delete) with accessible **Reset height** control and responsive viewport clamping.
- Added clean normalized **Reader Mode** built safely from server-sanitized HTML for messy newsletters/editorial emails while keeping `sandbox=""` isolation intact.
- Scoped wide table horizontal scrolling (`.mail-table-scroll`) inside the email container without breaking short headings word-by-word or causing outer horizontal page scroll; added neutral placeholders for blocked remote images while hiding `1x1` tracking pixels without relaxing tracker protection.
- Fixed OTP extraction & classification edge cases (`"Use code 619402 to sign in"`, trailing periods, cross-tag HTML breaks, subject OTPs vs bare numeric IDs/contracts like `"test 5654161"` and `"Account & sign-up"` false positives on commercial agreements).
- Bound date/time formatting explicitly to active `locale` (`en-US` / `ru-RU`) without browser-locale mixing, enforced per-request nonce `importmap` + deterministic `AppVersion::assetVersion()` cache-busting & clean Service Worker updates (`lunvex-shell-v1.1.0-rc.1`), and updated `Migrator` so routine `bin/migrate.php` runs succeed under CRUD-only DB grants when zero migrations are pending.

### 5.2. P0 — Administration Foundation & Dynamic Storage Quota *(Implemented in `v1.1.0-rc.1`)*
- Add a dedicated **Administration** workspace section in the owner menu (separate from personal preferences) with navigation tabs: *Overview*, *Storage*, *Backups*, *Mail policy*, *Anti-spam*, *Retention*, *System*, *Logs/Security*.
- **Overview:** Actual counts of aliases and messages, used mail storage, host filesystem capacity/free space, last backup/cleanup outcome, SMTP queue summary, and observable service health (display *Unknown/Unavailable* honestly when a metric cannot be observed).
- Persist runtime-editable operational policy in validated DB settings backed by `.env` initial defaults and hard safety ceilings, ensuring web/API, Postfix ingest, cleanup, and backup share one effective policy across upgrades and restarts.
- Configurable application storage quota from the web UI (presets and custom limits), showing logical mail quota (`raw EML`, attachments, staging) alongside filesystem capacity, warning thresholds, and reserved OS buffer; prevent setting quota below active usage, never auto-delete existing mail on limit adjustments, enforce atomic concurrency-safe quota accounting during ingest, and align SMTP size bounds cleanly with Postfix `message_size_limit` (accounting for MIME/base64 overhead and separating live-applied rules from privileged service changes).
- Audit log administrative changes (timestamp, actor, non-secret before/after values) with CSRF and password reauthentication for destructive operations.

### 5.3. P0 — Backups (Local & Mandatory Encrypted Google Drive) *(Implemented in `v1.1.0-rc.1`, Hardened in `v1.1.0-rc.2`)*
- Extended native `BackupService` / CLI (supporting `essential` and `full` modes, manifest + SHA-256 `.tar.gz` bundles, optional `system_policies`/`spam_*` restore, and verified dry-run/wipe recovery) while keeping standalone offline operation.
- Integrated `rclone` with an encrypted `crypt` remote targeting a dedicated folder (`Lunvex-Mail/backups`), isolating OAuth tokens and encryption keys under dedicated worker ownership (`/etc/lunvex-mail/rclone/rclone.conf`, `0700`/`0600` `lunvex-backup:lunvex-backup`) outside PHP-FPM (`lunvex`) POSIX permissions while supporting atomic OAuth token refreshes.
- Implemented least-privilege worker execution under `lunvex-backup` (`bin/worker.php`, `lunvex-backup-worker.{service,timer}`, `ReadOnlyPaths` over storage), strict verify-before-upload semantics, non-destructive remote failure handling, concurrent lock/retry handling, group-aligned `0640` `lunvex` archive streaming downloads, and reauthenticated Restore modal UI.

### 5.4. P1 — Mail Policy, Anti-Spam & Quarantine *(Implemented in `v1.1.0-rc.1`)*
- Added `Spam` quarantine folder, manual `Mark as spam` / `Not spam` overrides preserved across rescans, configurable quarantine retention, and OTP/pinned mail safety.
- Added normalized allowlist/blocklist (`envelope_sender` vs `from_header`, explicit subdomains, anti-auth-bypass flagging), deterministic priority rules, synthetic dry-run tester, attachment policy modes/extensions, and bounded hourly rate limiting.
- Added optional Redis-free local HTTP **Rspamd** integration (`RspamdAdapter`, `RSPAMD_URL`) with real SPF/DKIM/DMARC telemetry, clear degraded fallback state, and opt-in high-score SMTP rejection disabled by default.

### 5.5. P1 — Retention & Address Policy *(Implemented in `v1.1.0-rc.1`)*
- Added runtime policy controls for default TTL, enabled presets, random address local-part length, max active addresses, and extra reserved names while keeping `expires_at IS NULL` for `never`.
- Separated alias lifetime from message retention (expired address unpinned retention, deleted address archive retention, spam quarantine retention), strictly protecting pinned archive mail (`bin/cleanup.php`) with UI preview & reauthenticated manual execution.

### 5.6. P1 — Operational Visibility & Security *(Implemented in `v1.1.0-rc.1`)*
- Added **System** panel backed by non-root `bin/collector.php` / `lunvex-collector.{service,timer}` displaying deployed version/commit, DB size/version, Postfix `message_size_limit` & queue summary, and service statuses (`active`/`unknown`/`not_configured`/`unavailable`).
- Added **Logs & Security** panel with redacted paginated/filterable System Events & Admin Audit diffs plus owner password-reauthenticated revocation of all other active sessions (`auth_epoch`).

### 5.7. Release Gates & Polish (`v1.1.0-rc.2` -> `v1.1.0-rc.3`)
- Forward-only migrations (`002`, `003`, `004`) preserving all `v1.0.0` aliases, messages, pins, and settings; paused maintenance-window ordering, mandatory post-migration `REVOKE` of temporary `lunvex_app` DDL grants, non-destructive rollback quota reconciliation (`bin/quota-reconcile.php`), explicit timer transitions, cleanup of temporary permission workarounds, and PHP 8.3–8.5 `PHP_FPM_SERVICE` support documented in [UPDATE_HANDOFF.md](UPDATE_HANDOFF.md).
- **`v1.1.0-rc.3` production hardening & UI refinement:** Manifest v3 backup completeness verification blocking incomplete `--wipe` restores and documenting exclusion of `system_events`/`admin_audit_logs`; deterministic `2750`/`0640` POSIX storage permissions under Postfix `umask 0077` plus `bin/storage-permissions.php`; isolated `postfix:lunvex` `lunvex-queue-probe.{service,timer}` and honest telemetry distinction (`telemetry_unavailable`/`partial_telemetry` vs stopped core services vs unconfigured integrations); full UI/Admin/mobile polish (`Interface scale`, compact Category filter & single-row reader toolbar, noticeable `Full width` vs `Compact` toggle, unified `View` menu, collapsible sandbox bar, human-readable backup schedules/durations, consistent `KiB`/`MiB`/`GiB` units, true `UTC` log timestamps, and graphite+teal control styling).
- Verified across PHP 8.5.13 Unit (`34/34`), PHP 8.3.6 Unit+Integration (`43/43` with MariaDB 10.11), `v1.1.0-rc.2 -> v1.1.0-rc.3` upgrade/rollback/re-upgrade drill, backup v3 restore drill, POSIX `umask 0077` & `rclone.conf` isolation, `lunvex-queue-probe`, and Playwright Firefox E2E (`1920x1080`, `1440x900`, `1024x768`, `390x844`, Dark/Light, EN/RU, `100%/125%/150%`).
- **VPS production acceptance completed (`v1.1.0-rc.3`):** Live VPS deployment, mail ingest, admin console, backup workflows, and hardened timers verified in production exploitation; no functional feature expansion is active prior to `v1.2.0 Design & Identity`.

### 5.8. Post-Acceptance Maintenance Release (`v1.1.0-rc.4` — Resolves `#1`, `#2`, `#3`)
- **P1 ([#1](https://github.com/Taminum/lunvex-mail/issues/1)) — Resolved:** Split retention into 4 independent categories (**Scheduled Daily**, **Scheduled Weekly**, **Manual Full**, **Manual Essential**), added configurable manual limits (`localKeepManualFull = 3`, `remoteKeepManualFull = 10`, `localKeepManualEssential = 1`, `remoteKeepManualEssential = 3`), enforced separate Local vs. Cloud protection for newest verified & newest verified `Full` snapshots, protected unclassified/legacy and unverified archives by default, hardened `scheduleTick()` with cooldown + daily attempt caps after transient failures, added `bin/worker.php --retention-dry-run` + Backups UI category/protection badges & dry-run preview, and verified across all 7 weekdays, year boundaries, partial weeks, same-day manual runs, outage/retry, and policy edits (`46` PHPUnit tests / `1465` assertions).
- **P2 ([#2](https://github.com/Taminum/lunvex-mail/issues/2)) — Resolved:** Removed direct `postqueue` calls from unprivileged `collector`, surfaced neutral `Pending telemetry` (`Ожидание телеметрии`) on cold boot before the initial probe run, and updated `lunvex-queue-probe.timer` / `lunvex-collector.{service,timer}` boot ordering without expanding `lunvex` privileges.
- **P3 ([#3](https://github.com/Taminum/lunvex-mail/issues/3)) — Resolved:** Updated `Restore / Preview` (`GET /api/admin/backups/{id}/preview` + modal UI) to distinguish `Pending dry-run` (`Ожидает проверки`) from `Verified` and `Verification failed` instead of showing `Unknown`.
- **Production acceptance & stable promotion (`v1.1.0`):** Live VPS acceptance of `v1.1.0-rc.4` completed cleanly (`#1`–`#3` verified), MariaDB `11.8.6` `ER_CHECKREAD (1020)` concurrent delivery retry + canonical counter serialization verified across 2/10/50-message bursts, and stable **`v1.1.0`** promoted and tagged prior to **`v1.2.0 — Design & Identity`** (implementation held until visual concepts are approved).

---

## 6. `v1.2.0` — Design & Identity (`Completed`)

Implemented and accepted the **Relay Flow 11** interface and **Carbon Industrial + Acid Lime (`#C4E86B`)** design system directly in the production PHP/MariaDB/vanilla-JS application ([docs/design-system.md](docs/design-system.md)), preserving 100% of `v1.1.0` security boundaries, MariaDB concurrency hardening, backup/retention policies, and telemetry:
- **Design System & Shell:** Unified dark (`#0C0D0E`/`#17191B`) & neutral light (`#F1F3F1`/`#FFFFFF`) tokens, `LV` SVG mark, independent `Interface scale` (`90%–150%`) and `Density` (`Comfortable`/`Compact`), EN/RU localization, `<meta name="color-scheme">` anti-flash hydration, collapsible/resizable sidebar rail & closed-by-default reader pane, inline quick address bar & searchable picker, safe extracted message links block, and dedicated **Addresses** + consolidated **Settings** + adapted **Administration** & **Login** views across desktop (`1920x1080`, `1440x900`, `1024x768`), tablet (`768x1024`), and mobile (`390x844`).
- **Address Collections (`005_v120_collections_and_ui_prefs.sql`):** Single optional collection per address (`Uncategorized` = `NULL`), one-time seeded defaults (`Personal`, `Temporary`, `Work` never recreated after deletion), `Auto collection` (`never` -> `Personal`, finite -> `Temporary`), non-destructive upgrades (`existing -> Uncategorized`), rollback-compatible schema, and **Backup Manifest v4** with legacy `v2`/`v3` protection (`--allow-incomplete` preserving target collections), plus isolated environment restore verification covering collections, incoming SMTP mail, and binary attachments.

### Cosmetic Backlog (Deferred from `v1.2.0`)
- ~~Singular/plural English grammar refinement on the `Addresses` summary header (`1 address` vs `1 addresses` in `addresses.summaryTotal`).~~ *(Resolved in `v1.3.0-rc.2` via `addresses.summaryTotalOne`)*
- Optional scroll-indicator hint on the horizontal `390px` Administration tab bar when scrolling past `Mail policy`.
- Optional fine-tuning of bold Cyrillic heading tracking across Windows/Linux fallback sans-serif fonts.

---

## 7. Post-`v1.2.0` Milestones & Maintenance Backlog (`v1.3.0` – `v1.4.1`)

- **`v1.3.0` Domains & Users *(Completed & Promoted to Stable on `main`)*:** Multi-domain receiving (`v_active_postfix_domains`, `v_active_postfix_recipients`, live MX/A/AAAA DNS diagnostics, Punycode IDN, dependency check & safe archive), Owner-managed isolated user accounts (`owner` / `user` RBAC, `owner_domain_permissions`, per-user + global quotas, no impersonation/reading other accounts' mail), dedicated full-width Administration sidebar navigation + responsive stacked table cards, sidebar pointer Drag & Drop with Toast Undo, Backup Manifest `v5`, and production acceptance approved via `v1.3.0-rc.2`.
- **`v1.4.0` Browser Integration *(Completed & Promoted to Stable on `main`)*:** Scoped `/api/v1/*` REST API ([docs/openapi-v1.yaml](docs/openapi-v1.yaml), migration `007_v140_browser_integration.sql`), PKCE device pairing (`#pair?code=...`), rotating `15m`/`30d`–`90d` tokens with atomic single-use refresh + replay auto-revocation, reauth-gated PATs (`lvx_pat_*`), `#mail?msg=<id>` deep-links, consolidated 4-section `#settings/<tab>` workspace hiding the mail rail (`general`, `account`, `integration`, `tokens` with legacy hash redirects), compact `#mobileNavMenuBtn` / `#mobileNavPopover` navigation, tabbed non-clipping Admin User Security modal, direct Firefox install (`#extFirefoxInstallBtn` without `download`) + collapsible details & manual `.xpi` fallback, epoch-isolated **Companion `v1.0.2`**, and verified production upgrade acceptance (`v1.4.0-rc.1 -> v1.4.0-rc.3` -> `v1.4.0`, 8/8 regular desktop Firefox manual scenarios passed).
- **`v1.4.1` Public Release Preparation & Extension Portability *(Completed)*:** Finalized `MIT` notice (`Copyright (c) 2026 Taminum`), removed hardcoded instance origins/IDs/workstation paths from `HEAD`, enforced validated `LUNVEX_ORIGIN` & `LUNVEX_EXTENSION_ID` build parameters + `COMPANION_EXTENSION_ID` runtime config + clean `not_built` UI state, shipped clean open-source tarball without prebuilt extension binaries, refreshed EN/RU documentation and synthetic screenshots, and transitioned the repository to **Maintenance & Real-world Usage**.
- **Companion Maintenance Backlog *(Observed in `v1.0.3` / `v1.4.1` Gate G2 acceptance; deferred — non-blocking if not reproduced in continued manual verification)*:**
  - **1. Intermittent narrow vertical strip in Firefox popup (`extension/src/popup/popup.html`, `popup.css`, `popup.js`, `background.js`):**
    - *Root-cause candidates:* `#popupRoot` starts empty until asynchronous `popup:getState` IPC completes; `popup.css` combines `width: clamp(404px, 29.5rem, 480px)` with `max-width: 100vw`, `height: auto`, and `min-height: 0` (so Firefox's popup auto-sizer can lock a narrow initial viewport before content mounts); `loadState()` lacks `try/catch`/retry for Firefox MV3 Event Page cold wake-up and renders nothing if `popup:getState` fails or returns non-`ok`; and `popup:getState` awaits network `checkPairingStep()` when pairing is active before returning initial state.
    - *Planned remediation:* Render an immediate sized placeholder/error fallback in `popup.js` with explicit popup minimum width/height guards in `popup.css`, add background wake-up retry on `popup:getState`, and decouple UI hydration from network polling.
  - **2. `Connect extension` generic `Request failed.` failure & missing `host_permissions` UX (`extension/src/popup/popup.js`, `background.js`, `shared/api.js`):**
    - *Root-cause candidates:* Observed after an initial reinstall (`Request failed.`); resolved after a full uninstall + clean reinstall (exact cause of the initial failure unrecoverable post-reinstall). Code inspection confirmed `#connectBtn` (`popup.js`) unconditionally displays `errors.GENERIC` (`Request failed.`) while `case 'popup:pairStart'` (`background.js`) lacks error handling and falls through to outer `errorCode: 'GENERIC'`, masking `NETWORK_ERROR`, `RATE_LIMITED`, and `HTTP_*` codes. Additionally, the extension does not check `api.permissions.contains({ origins })` or interactively invoke `api.permissions.request({ origins })`, even though Firefox MV3 retains old `host_permissions` (without auto-granting a new server origin) across updates or profile-preserving reinstalls.
    - *Planned remediation:* Propagate structured error codes/diagnostics from `popup:pairStart` and network failures instead of `Request failed.`, check `host_permissions` on startup and connect, and provide an interactive permission-grant flow for `EXT_CONFIG.origin`.
  - *Required verification matrix for the future fix:* Test cold browser startup, repeated popup opens/closes, clean install, origin-changing upgrade, and reconnect in GUI desktop Firefox before packaging any future Companion patch release.
- **Deferred Optional Backlog *(Inactive — Real-World Need Only)*:**
  - *Browser ecosystem:* optional Chrome Web Store Unlisted store activation (`cwsPublished: true`), multi-server / multi-account Companion switching, and Firefox Android Companion refinements.
  - *PWA & Web Push:* enhanced offline install prompts and opt-in privacy-preserving Web Push notifications (existing static-shell PWA `public/sw.js` that never caches private API/email data remains intact).
  - *Security & storage extras:* Passkeys/WebAuthn alongside password authentication, expanded session/device revocation tooling, and extra remote backup targets (S3-compatible, SFTP, WebDAV).

---

## 8. Development & Deployment Workflow

- **Development session (repository owner):** Owns application code, DB migrations, automated tests, docs (`README`, `ROADMAP`, `CHANGELOG`, `SECURITY`, third-party notices), checksummed release archives, upgrade/rollback handoffs, and private `origin/main` commits/tags. Never pushes real server credentials/domains or modifies live production without explicit authorization.
- **Deployment session (VPS operations):** Owns live host configuration, TLS, DNS, Postfix/Nginx/PHP-FPM/MariaDB integration, Google Drive `rclone` authorization, backups, upgrades, monitoring, and rollback. Uses immutable release artifacts (`vX.Y.Z-rc.N`) and reports bugs cleanly back to development rather than hot-patching production directly.
- **Release discipline & Release Distribution Standard:** Local tests & E2E -> clean commit & annotated tag + `.tar.gz`/`.sha256` + prebuilt GHCR images (`linux/amd64`, Trivy, SBOM/SLSA, `compose.release-lock.yml`) + verified `install.sh` Quick Start -> external verification when applicable -> stable tag when approved. Never silently move a previously pushed/published Git tag (see [docs/release-checklist.md](docs/release-checklist.md)).

---

## 9. Explicit Non-Goals & Deferred Boundaries

- Outbound email sending, SMTP relay, reply/forward workflows, public registration, multi-tenant mailboxes, paid tiers, or external LLM/AI dependencies.
- Resizing physical VPS disks or cloud allocations from the web UI.
- Rewriting the MIME parser/email stack or granting arbitrary server shell/service control to web processes.
- Performing real production deployments or Google Drive OAuth exchanges inside local development runs without explicit owner authorization.
