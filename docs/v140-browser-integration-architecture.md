# Lunvex Mail v1.4.0 (`Browser Integration`) — Architecture & Security Specification

**Base Branch:** `feat/v1.4.0-browser-integration` (branched from `main` @ `461419dd0228b0a81a64bfd0ff9f454c8d2b2f32`, tag `v1.3.0`)  
**Scope:** Versioned external API (`/api/v1/*`), web pairing & credential management in Settings, migration `007`, and **Lunvex Mail Companion** (`extension/`, WebExtensions MV3 for Firefox first and Chromium).

---

## 1. Local Toolchain & Browser Targets Verified

| Component | Observed Version / Details | Role |
|---|---|---|
| **Firefox Desktop** | `162.0` (`C:\Program Files\Mozilla Firefox\firefox.exe`) | Priority Companion target (`gecko.id = companion@lunvex.uk`, MV3, `strict_min_version = 128.0`, AMO unlisted `.xpi` + `updates.json`) |
| **Google Chrome** | `158.0.8127.37` | Chromium MV3 target (Load unpacked ZIP + CWS Unlisted preparation) |
| **Microsoft Edge** | `158.0.4370.61` | Secondary Chromium MV3 verification target (`edge://extensions/`) |
| **Node.js / npm** | `v24.22.1` / `11.8.0` | Reproducible extension bundler (`extension/scripts/build.mjs`), Unit suite, pinned `web-ext` lint/sign |
| **Server Stack** | PHP `8.3.6` / `8.5.13`, MariaDB `10.11.20` / `11.8.10` | No Node.js or Redis required on production VPS |

**Browser API Differences Handled Explicitly:**
- Firefox uses `background.scripts` (`type: module`), `browser_specific_settings.gecko` (`id`, `strict_min_version`, `update_url`, `data_collection_permissions`), and native `browser.*` promises + `webextension` polyfill semantics where `chrome.*` callbacks/promises align.
- Chromium uses `background.service_worker` (`type: module`) which suspends after ~30s of inactivity: zero runtime state is held in memory globals; all polling cursors, backoff, lock timestamps, and cached UI summaries persist in `storage.local` / `storage.session`, scheduled strictly with `alarms`.
- Firefox supports `browser.storage.local.setAccessLevel`? Only `chrome.storage.local.setAccessLevel({ accessLevel: 'TRUSTED_CONTEXTS' })` exists on Chromium 102+, so background scripts call `setAccessLevel` defensively behind feature detection and content scripts never receive `storage` permission or credentials.
- Unpacked Chrome builds cannot use self-hosted CRX auto-update URLs in consumer Windows/macOS Chrome without policy enrollment; Settings shows an explicit manual Developer mode / `chrome://extensions/` guide + optional verified CWS Unlisted link only when configured.

---

## 2. Threat Model & Trust Boundaries

1. **Stolen Bearer / Device Credential:** Opaque 256-bit random tokens (`bin2hex(random_bytes(32))` prefixed `lvx_acc_` / `lvx_ref_` / `lvx_pat_`); server stores only SHA-256 hashes (`hash('sha256', ...)`). Short `15m` access TTL limits exposure; `Cache-Control: no-store` prevents proxy/browser disk caching; query-string tokens are rejected with `401`.
2. **Refresh Token Replay & Race Conditions:** `refreshDeviceToken()` runs under `SELECT ... FOR UPDATE` inside a MariaDB transaction. Each successful rotation stores the previous hash (`refresh_prev_hash`), issues a fresh pair (`refresh_token_hash`), and increments `refresh_generation`. Presenting `refresh_prev_hash` triggers immediate **device revocation** (`revoked_reason = 'refresh_replay_detected'`) and logs a high-severity `SECURITY` event. Companion serializes refresh calls via an in-extension storage/lock queue.
3. **Web Page / XSS Attempting Extension Access:** Extension manifest sets **no** `externally_connectable` and uses a point host permission only to its configured Lunvex origin (`https://temp.lunvex.uk/*` for prod, explicit origin in dev builds). `runtime.onMessage` rejects any sender whose `id !== runtime.id`. Web pages cannot change API origin, read extension storage, or discover installation status.
4. **Device Pairing Phishing / Code Hijacking / CSRF:** Pairing generates an 8-character `user_code` (`10m` expiry) + 256-bit `code_verifier` held only inside Extension background storage (`code_challenge = sha256(verifier)`). The browser opens `https://<host>/#pair?code=XXXX-XXXX` without verifier or tokens. Approval requires an authenticated Lunvex session and explicit `POST /api/integrations/pair/approve` with valid `X-CSRF-Token` (zero GET auto-approval). Exchange requires matching `flowToken` + `code_verifier` and atomically transitions `approved -> consumed`.
5. **Cross-User IDOR & Privilege Escalation:** `/api/v1/*` never accepts user/owner IDs from query/body (`ownerId` comes solely from validated bearer token + `owners.status = 'active'` + `auth_epoch`). Admin endpoints reject bearer credentials completely. Domain ACLs (`owner_domain_permissions`), per-user quotas, `Owner` vs `user` caps, and `mail_addresses` / `address_collections` ownership are re-checked on every API request.
6. **Content Injection / Sensitive Page Data Leakage:** Context-menu actions execute minimal one-shot `fill.js` via `activeTab` + `scripting.executeScript` strictly on user gesture. `fill.js` checks that target `activeElement` identity/origin/field didn't change across async hops, never reads passwords, cookies, or sibling fields, refuses silent overwrite of non-empty fields, and never transmits page URLs to Lunvex Mail.
7. **Backup Restore Reviving Stale/Revoked Tokens:** `api_pairing_flows`, `api_devices`, `api_tokens`, `api_idempotency_keys`, and `api_rate_limits` are excluded from portable backup manifests (`EXCLUDED_TABLES_POLICY`). During `BackupService::restore()`, any present `api_*` tables are wiped and `auth_epoch` is bumped for all restored accounts so clients must cleanly re-pair after DR.

---

## 3. Integration Scopes & Access Matrix

| Scope | Allowed Operations | Excluded by Design |
|---|---|---|
| `profile:read` | `GET /api/v1/me` (username, role, effective quotas/address cap, allowed domains summary, preferences, min API version) | Password hashes, other accounts, system policy internals |
| `addresses:read` | `GET /api/v1/domains`, `GET /api/v1/collections`, `GET /api/v1/addresses` | Other users' domains/collections/addresses, admin domain CRUD |
| `addresses:create` | `POST /api/v1/addresses` (`Idempotency-Key` supported, delegates to `DomainService` + `AddressRepository` + `StorageQuotaService`) | Creating on unpermitted/paused/pending domains, exceeding caps/quotas |
| `messages:read` | `GET /api/v1/messages` (metadata only, spam excluded by default, optional `addressId` / `unreadOnly` / `cursor`) | HTML/plain body, `.eml`, attachments, spam quarantine by default, delete/mark-read |
| `codes:read` | `GET /api/v1/codes` (latest OTP codes, recipient address, `receivedAtUtc`, `messageId`, web route `/#mail?msg=<id>`) | Modifying `is_read`, HTML body, claiming OTP validity lifetime |
| `events:read` | `GET /api/v1/events` (HMAC-bound cursor `(ownerId, lastMsgId)`, baseline mode on first connect, non-spam deltas + unread count) | Message bodies, spam/deleted events, historical flood on first connect |
| *(Any valid device bearer)* | `POST /api/v1/devices/revoke-self` | Revoking other devices or PATs |

**Account State Rules:**
- **Active Owner / Active User:** Identical Integration API access scoped strictly to their own addresses, collections, messages, OTPs, permitted active domains, and effective quota (`user` receives no `/api/admin/*` routes).
- **User with 0 active permitted domains:** `GET /api/v1/domains` returns `[]` (`canCreate: false`); `POST /api/v1/addresses` returns `403 NO_ALLOWED_DOMAINS`; reading existing messages/codes/profile still works cleanly.
- **Suspended User (`owners.status = 'paused'`) / Password Reset / Session Revoke:** Immediately blocked (`403 AUTH_ACCOUNT_PAUSED` or `401 TOKEN_REVOKED`) on all bearer calls, pairing approve/poll, and refresh; in-flight creations run transactionally against `owners.status` and domain status inside `AddressRepository::create`.

---

## 4. Credential Lifecycle & Database Schema (`007_v140_browser_integration.sql`)

- **Device Access Token (`lvx_acc_`):** `15` minutes (`900s`), `Authorization: Bearer` only.
- **Device Refresh Token (`lvx_ref_`):** `30` days inactivity (`refresh_expires_at` extended on atomic rotation), `90` days hard cap (`absolute_expires_at` fixed at initial pairing). Invalidated immediately on `revoke-self`, web Settings revoke, Admin revoke user integrations, `auth_epoch` bump (password reset / revoke other sessions), or refresh replay.
- **Personal Access Token (`lvx_pat_`):** Created in Settings (requires recent reauth or password confirmation, scopes default unchecked, non-empty subset of `ApiScopes::ALL`), expiry `1..90` days (default `30` days), shown plaintext **once**, prefix `12` chars stored (`lvx_pat_...`), bound to `auth_epoch`. Not used by Companion.
- **Idempotency Keys (`api_idempotency_keys`):** Scoped to `(owner_id, operation, idempotency_key_hash)`, TTL `24h`. Same body hash replays cached `201/200`; mismatched body hash returns `409 IDEMPOTENCY_CONFLICT`.
- **Database Isolation:** Migration `007` is strictly additive (`CREATE TABLE IF NOT EXISTS`). `lunvex_ingest` and `lunvex_postfix` receive **zero** new table privileges.

---

## 5. Distribution & Artifacts Policy

- **Nginx Read-Only Artifacts:** Static routes under `/downloads/extensions/` serve `.xpi` (`application/x-xpinstall`), `.zip` (`application/zip`), and `updates.json` (`application/json`) with `autoindex off`, PHP execution blocked, immutable caching on versioned assets, and `no-cache` / revalidation on `updates.json` and `catalog.json`.
- **Service Worker (`public/sw.js`):** Explicitly ignores `/downloads/` and `/api/` paths (shell assets only), never caching private API data or extension updates as HTML.
- **Production Origin Safety:** Extension production builds lock to `https://temp.lunvex.uk` (dev builds explicitly labeled `Lunvex Mail Companion (Dev)` targeting `http://temp.example.test`). AMO API secrets in `C:\Users\user\Documents\.cortex-amo.env` are read strictly in local process memory during `web-ext sign` and never enter git, extension packages, tarballs, logs, or VPS.
