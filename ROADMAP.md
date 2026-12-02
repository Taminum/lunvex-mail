# Lunvex Mail — Product Roadmap

**Status:** `v1.0.0` stable baseline accepted and closed (`v1.0.0-rc.2` verified in production exploitation); **`v1.1.0 — Administration & Usability`** is now the active development milestone.  
**Product:** Independent, self-hosted, single-owner, receive-only personal email address manager.  
**Repository:** Private GitHub repository (`main` default branch; public release, `LICENSE` copyright holder notice, and public GitHub Releases held pending explicit owner sign-off).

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
| `v1.1.0` | Administration & Usability | Reader Mode, per-message height & Reset, wide-table/tracker UX, font/density prefs, explicit locale timestamps, OTP/classifier fixes, asset versioning, CRUD-only `bin/migrate.php`, web Administration console, unified runtime policy, dynamic storage quota, local & encrypted Google Drive backups (`rclone` + `crypt`), anti-spam/quarantine & optional Rspamd, retention policy, operational visibility & logs (**In Progress — Active Target**) |
| `v1.2.0` | Integration | Address notes/tags, site filters, bulk actions with preview, versioned REST API with scoped revocable tokens, SSRF-safe signed webhooks |
| `v1.3.0` | Companion (Firefox First) | Native Firefox WebExtension for alias generation/selection, OTP copy, recent inbox popup, minimal permissions |
| `v1.4.0` | Mobility & Security | Enhanced PWA install/offline shell UX, opt-in privacy-preserving Web Push, Passkeys/WebAuthn, active session/device management |
| `v1.5.0` | Expansion | Multiple owned mail domains, primary domain switching, per-domain policies & usage stats, guided DNS/MX verification, additional backup targets (S3/SFTP/WebDAV) |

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

## 5. `v1.1.0` — Administration & Usability (Active Target)

### 5.1. P0/P1 — Reader Experience, OTP/Classifier Accuracy, i18n & Migration Fixes
*(Building upon `v1.0.0-rc.2` dark reader, Original look toggle, Compact/Full width layout, and non-resetting poll handling)*
- Add **Font size** (`Small`/`Default`/`Large`) and **Density** (`Compact`/`Comfortable`) preferences persisted per owner (`app_settings` + `localStorage`).
- Persist manual vertical frame height per message (bounded storage, cleared on logout/message delete) with accessible **Reset height** control and responsive viewport clamping.
- Add clean normalized **Reader Mode** built safely from server-sanitized HTML for messy newsletters/editorial emails while keeping `sandbox=""` isolation intact.
- Scope wide table horizontal scrolling inside the email container without breaking short headings word-by-word or causing outer horizontal page scroll; show neutral placeholders for blocked remote images/pixels without relaxing tracker protection.
- Fix OTP extraction & classification edge cases (including `"Use code 619402 to sign in"` / subject OTPs vs bare numeric IDs/contracts like `"test 5654161"` and `"Account & sign-up"` false positives).
- Bind date/time formatting explicitly to active `locale` (`en` / `ru`) without browser-locale mixing, enforce asset cache-busting & clean Service Worker updates on upgrades, and allow routine `bin/migrate.php` runs under CRUD-only DB grants when zero migrations are pending.

### 5.2. P0 — Administration Foundation & Dynamic Storage Quota
- Add a dedicated **Administration** workspace section in the owner menu (separate from personal preferences) with navigation tabs: *Overview*, *Storage*, *Backups*, *Mail policy*, *Anti-spam*, *Retention*, *System*, *Logs/Security*.
- **Overview:** Actual counts of aliases and messages, used mail storage, host filesystem capacity/free space, last backup/cleanup outcome, SMTP queue summary, and observable service health (display *Unknown/Unavailable* honestly when a metric cannot be observed).
- Persist runtime-editable operational policy in validated DB settings backed by `.env` initial defaults and hard safety ceilings, ensuring web/API, Postfix ingest, cleanup, and backup share one effective policy across upgrades and restarts.
- Configurable application storage quota from the web UI (presets and custom limits), showing logical mail quota (`raw EML`, attachments, staging) alongside filesystem capacity, warning thresholds, and reserved OS buffer; prevent setting quota below active usage, never auto-delete existing mail on limit adjustments, enforce atomic concurrency-safe quota accounting during ingest, and align SMTP size bounds cleanly with Postfix `message_size_limit` (accounting for MIME/base64 overhead and separating live-applied rules from privileged service changes).
- Audit log administrative changes (timestamp, actor, non-secret before/after values) with CSRF and password reauthentication for destructive operations.

### 5.3. P0 — Backups (Local & Mandatory Encrypted Google Drive)
- Extend native `BackupService` / CLI (supporting essential & full modes, integrity manifests, and verified restore) while preserving full standalone operation when offline or without cloud credentials.
- Use `rclone` with an encrypted `crypt` remote targeting a dedicated folder (e.g. `Lunvex-Mail/backups`), encrypting file contents and filenames; keep OAuth/rclone config/encryption keys strictly outside webroot and never commit or log tokens.
- Run scheduled/triggered backup & upload jobs under a dedicated least-privilege worker/systemd service (`php-fpm` never gets root or raw OAuth secret access). Complete and verify local backup integrity before remote upload; never let failed cloud uploads corrupt or remove valid local backups; serialize concurrent runs with bounded backoff retries.
- **Administration -> Backups UI:** Configure Local and Google Drive destinations, view connection/quota status when measurable, manage schedule/retention/retries (suggested configurable defaults: daily essential, weekly full; 7 daily / 4 weekly local if disk allows; 30 daily / 12 weekly remote, always protecting the last verified backup), trigger manual backups/retries/verifications, inspect history, download authorized backups, preview restore impact, and run isolated download/decrypt/checksum-verified recovery drills requiring reauthentication.

### 5.4. P1 — Mail Policy, Anti-Spam & Quarantine
- Add `Spam` folder/category, manual mark spam/not-spam, quarantine review, and configurable spam retention; default to quarantine rather than silent discard, and protect OTP/registration mail and pinned messages from auto-deletion.
- Sender/domain allowlists/blocklists and rule matching on sender/subject/content with deterministic precedence, preview, and reason display (matching `From` allowlists never bypasses authentication).
- Attachment type/policy restrictions and bounded rate limiting for abusive sources/recipients, keeping internal classification distinct from SMTP boundary enforcement.
- Optional local **Rspamd** integration at the SMTP boundary with trusted server headers only, real SPF/DKIM/DMARC telemetry, clear degraded state if Rspamd is unavailable, initial score/tag/quarantine rollout, and real-provider OTP false-positive testing before enabling opt-in SMTP rejection/greylisting.

### 5.5. P1 — Retention & Address Policy
- Configurable default TTL, enabled presets, permanent alias rules, optional active address limits, random local-part length, and reserved names; preserve `expires_at IS NULL` for `never` and tombstone protections.
- Separate alias lifetime from message retention; explicitly model expired/deleted alias retention while strictly protecting pinned archive mail and previewing destructive policy impacts.

### 5.6. P1 — Operational Visibility & Security
- **System panel:** Deployed commit/version, storage/DB metrics, cleanup/backup recency, Postfix queue summary, and observable service status (Postfix, MariaDB, PHP-FPM, Nginx, optional Rspamd) collected via restricted non-root collector; never expose arbitrary shell/sudo/config editors in the browser.
- **Logs panel:** Bounded, paginated, searchable ingest/delivery/cleanup/backup errors, failed logins, and admin audit events with strict secret/body/OTP redaction.
- Support revoking secondary owner sessions where safe, plus reauthentication for restores and sensitive policy changes.

### 5.7. Release Gates (`v1.1.0`)
- Forward-only backward-compatible DB migrations preserving all existing aliases, messages, pins, and settings; pre-upgrade backup and tested rollback.
- Full PHP 8.3/8.5 automated unit/integration/E2E coverage (policy enforcement, CSRF/reauth, quota concurrency, backup worker, spam rules, dark/light reader security across desktop/mobile Firefox with zero console errors or cached mail in SW).
- Real external SMTP verification and isolated Google Drive recovery drill prior to closing `v1.1.0` (mark outstanding gates explicitly if Drive OAuth isn't yet provisioned).

---

## 6. Post-`v1.1.0` Roadmap (`v1.2.0` – `v1.5.0`)

- **`v1.2.0` Integration:** Address notes/tags, site associations, richer search/filters, bulk pause/delete/TTL actions with pinned-mail protection, versioned REST API with hashed scoped revocable tokens & rate limits, and SSRF-protected signed webhooks (body/OTP excluded unless explicitly scoped).
- **`v1.3.0` Companion (Firefox First):** Native Firefox WebExtension backed by `v1.2` scoped API tokens — one-click alias creation/insertion in email inputs, popup OTP copy & inbox preview, site binding, minimal permissions, no password storage or auto-submission of verification codes.
- **`v1.4.0` Mobility & Security:** PWA install/offline-shell refinements, opt-in privacy-preserving Web Push without paid push services, Passkeys/WebAuthn with safe recovery alongside password login, and full session/device management.
- **`v1.5.0` Expansion:** Multiple owned mail domains, primary domain management, per-domain policies and usage stats, guided DNS/MX validation helpers, and evaluation of additional backup transports (S3-compatible, SFTP, WebDAV).

---

## 7. Development & Deployment Workflow

- **Development session (repository owner):** Owns application code, DB migrations, automated tests, docs (`README`, `ROADMAP`, `CHANGELOG`, `SECURITY`, third-party notices), checksummed release archives, upgrade/rollback handoffs, and private `origin/main` commits/tags. Never pushes real server credentials/domains or modifies live production without explicit authorization.
- **Deployment session (VPS operations):** Owns live host configuration, TLS, DNS, Postfix/Nginx/PHP-FPM/MariaDB integration, Google Drive `rclone` authorization, backups, upgrades, monitoring, and rollback. Uses immutable release artifacts (`vX.Y.Z-rc.N`) and reports bugs cleanly back to development rather than hot-patching production directly.
- **Release discipline:** Local tests & E2E -> clean commit & annotated tag on private GitHub + `.tar.gz`/`.sha256` + `UPDATE_HANDOFF.md` -> VPS backup & upgrade -> live external verification -> stable tag when approved. Never silently move a previously pushed/published Git tag.

---

## 8. Explicit Non-Goals & Deferred Boundaries

- Outbound email sending, SMTP relay, reply/forward workflows, public registration, multi-tenant mailboxes, paid tiers, or external LLM/AI dependencies.
- Resizing physical VPS disks or cloud allocations from the web UI.
- Rewriting the MIME parser/email stack or granting arbitrary server shell/service control to web processes.
- Performing real production deployments or Google Drive OAuth exchanges inside local development runs without explicit owner authorization.
