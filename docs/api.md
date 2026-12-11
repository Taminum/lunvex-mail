# HTTP API Reference

All API routes are served through `public/api.php`. Responses use `application/json; charset=utf-8` with `Cache-Control: no-store`.

Every private endpoint requires an authenticated account session cookie (`lunvex_sid`). All mutating endpoints (`POST`, `PATCH`, `DELETE`) require the `X-CSRF-Token` header returned by `/api/session` or `/api/login`. `/api/admin/*` endpoints strictly require `role = 'owner'` (`403 ADMIN_REQUIRED` for regular users), while destructive admin actions enforce recent password reauthentication (`POST /api/admin/reauth` or inline `password`). Regular user resources enforce strict `owner_id` isolation (`404` on cross-owner IDs).

## Session & Account

| Method | Path | Auth / CSRF | Purpose |
| --- | --- | --- | --- |
| `GET` | `/api/session` | Public | Returns `{ authenticated, loginCsrf }` or signed-in account state (`role`, `csrfToken`, selectable `domains`, `filterDomains`, `limits`, `settings`, `collections`) |
| `POST` | `/api/login` | `loginCsrf` | Authenticates active `owner` or `user` with rate-limiting (`429` lockout, `403 AUTH_ACCOUNT_PAUSED` when suspended) and returns account state |
| `POST` | `/api/logout` | Session + CSRF | Destroys the server session and clears session cookie |
| `PATCH` | `/api/settings` | Session + CSRF | Updates `locale`, `theme`, `defaultTtl`, `defaultDomain` (validated against permitted active domains), `uiScale`, `density`, `readerWidth`, `sidebarOpen`, `sidebarWidth`, `readerShare`, `soundEnabled`, `desktopNotifications` |
| `POST` | `/api/password` | Session + CSRF | Changes the caller's own password, updates `password_changed_at`, and rotates session/CSRF token |
| `GET` | `/api/system/status` | Session | Returns account-scoped storage usage & quota (tightest of personal quota vs global quota), global ceiling info, address counts, pinned count, and last received timestamp |

## Addresses & Collections

| Method | Path | Auth / CSRF | Purpose |
| --- | --- | --- | --- |
| `GET` | `/api/collections` | Session | Lists account-owned collections with address counts (one-time default seed on first visit) |
| `POST` | `/api/collections` | Session + CSRF | Creates a named collection (`409 COLLECTION_CONFLICT` on case-insensitive duplicates) |
| `PATCH` | `/api/collections/{id}` | Session + CSRF | Renames an owned collection |
| `DELETE` | `/api/collections/{id}` | Session + CSRF | Deletes an owned collection while preserving addresses safely as `Uncategorized` (`collectionId = null`) |
| `GET` | `/api/addresses` | Session | Lists active, paused, expired, and archive-holding deleted addresses owned by the caller, plus `domains`, `filterDomains`, `limits`, and `collections` |
| `POST` | `/api/addresses` | Session + CSRF | Creates a random or manual address on an authorized active domain (`domain`, `ttlPreset`: `10m`, `1h`, `24h`, `7d`, `never`; optional `siteDomain`, `collectionId`: `auto` \| numeric \| `none`) |
| `PATCH` | `/api/addresses/{id}/ttl` | Session + CSRF | Updates TTL preset (`never` sets `expires_at = NULL` explicitly) |
| `PATCH` | `/api/addresses/{id}/collection` | Session + CSRF | Moves an address to a collection (`collectionId`) or `Uncategorized` (`null`) |
| `PATCH` | `/api/addresses/{id}/pause` | Session + CSRF | Pauses or resumes mail acceptance (`{ paused: bool }`) |
| `DELETE` | `/api/addresses/{id}` | Session + CSRF | Marks address deleted, updates tombstone, removes unpinned mail, preserves pinned mail |

## Messages & Attachments

| Method | Path | Auth / CSRF | Purpose |
| --- | --- | --- | --- |
| `GET` | `/api/messages` | Session | Paginated owner-scoped inbox query (`address_id`, `collection_id`, `uncategorized`, `domain`, `codes`, `category`, `unread`, `pinned`, `attachments`, `spam`, `sort`, `q`, `page`, `per_page`) + scope totals & bound `latestOtp` without mutating `is_read` |
| `GET` | `/api/messages/{id}` | Session | Returns sanitized HTML, plain text, attachments metadata, attachment warnings, and SMTP technical headers |
| `POST` | `/api/messages/{id}/read` | Session + CSRF | Explicitly marks a message read or unread (`{ isRead: bool }`) |
| `POST` | `/api/messages/{id}/pin` | Session + CSRF | Pins or unpins a message (`{ isPinned: bool }`), returning cleanup warning if unpinned on expired/deleted address |
| `DELETE` | `/api/messages/{id}` | Session + CSRF | Permanently deletes a message and its private storage files |
| `GET` | `/api/attachments/{id}` | Session | Downloads attachment (`404` if not owner) with `Content-Disposition: attachment` and `nosniff` (`?inline=1` strictly for verified safe raster inline images) |
| `GET` | `/api/messages/{id}/eml` | Session | Downloads original `.eml` message (`404` if not owner) as `message/rfc822` attachment |

## Browser Integration Web Session Endpoints (`/api/integrations/*`)

Signed-in web session endpoints used by `#settings/integration`, `#settings/tokens`, and `#pair?code=...` (all mutating routes require `X-CSRF-Token`):

| Method | Path | Auth / CSRF | Purpose |
| --- | --- | --- | --- |
| `GET` | `/api/integrations/extensions` | Session | Returns extension distribution metadata (`catalog.json` when built, or neutral `signingStatus: "not_built"` with `companionVersion: "1.0.3"`, `minBrowserVersion: "140.0"`, `null` package URLs, and optional `COMPANION_EXTENSION_ID`) |
| `GET` | `/api/integrations/pair/{code}` | Session | Inspects a pending `XXXX-YYYY` browser pairing code and requested scopes (`404` / `409` / `410` on missing/processed/expired) |
| `POST` | `/api/integrations/pair/approve` | Session + CSRF | Approves a pending browser pairing code for the authenticated caller |
| `POST` | `/api/integrations/pair/deny` | Session + CSRF | Denies a pending browser pairing code |
| `GET` | `/api/integrations/devices` | Session | Lists connected browser Companion devices owned by the caller |
| `DELETE` | `/api/integrations/devices/{id}` | Session + CSRF | Immediately revokes a connected browser Companion device (refresh + active access tokens) |
| `GET` | `/api/integrations/tokens` | Session | Lists caller's Personal API Tokens (`lvx_pat_*`), available scopes (`ApiScopes::ALL`), and expiry bounds |
| `POST` | `/api/integrations/tokens` | Session + CSRF + Reauth | Creates a scoped Personal API Token (`expiresDays` 1–90, plaintext revealed once; returns `403 REAUTH_REQUIRED` without recent password confirmation) |
| `DELETE` | `/api/integrations/tokens/{id}` | Session + CSRF | Immediately revokes an owned Personal API Token |

> **Versioned Extension & Automation API (`/api/v1/*`):** Scoped bearer endpoints (`POST /api/v1/auth/pair/start`, `POST /api/v1/auth/pair/poll`, `POST /api/v1/auth/refresh`, `POST /api/v1/devices/revoke-self`, `GET /api/v1/me`, `GET /api/v1/collections`, `GET/POST /api/v1/addresses`, `GET /api/v1/messages`, `GET /api/v1/codes`, `GET /api/v1/events`) exclude cookies/CSRF strictly and are specified in [openapi-v1.yaml](openapi-v1.yaml) (documented alongside [v140-browser-integration-architecture.md](v140-browser-integration-architecture.md)).

## Owner Administration (`/api/admin/*`, `role = 'owner'` Only)

- **Users:** `GET /api/admin/users`, `POST /api/admin/users`, `PATCH /api/admin/users/{id}`, `POST /api/admin/users/{id}/reset-password` (reauth), `POST /api/admin/users/{id}/revoke-sessions` (reauth), `GET /api/admin/users/{id}/integrations` (device/PAT counts), `POST /api/admin/users/{id}/revoke-integrations` (reauth).
- **Domains:** `GET /api/admin/domains`, `POST /api/admin/domains`, `PATCH /api/admin/domains/{id}`, `POST /api/admin/domains/{id}/check-dns`, `GET /api/admin/domains/{id}/dependencies`, `POST /api/admin/domains/{id}/archive` (reauth), `DELETE /api/admin/domains/{id}` (reauth, `DOMAIN_HAS_DEPENDENCIES` protection).
- **Platform Operations:** `/api/admin/overview`, `/api/admin/storage/*`, `/api/admin/policy/{storage|mail|backups|spam|retention}`, `/api/admin/backups/*`, `/api/admin/antispam/*`, `/api/admin/retention/*`, `/api/admin/system`, `/api/admin/logs`, `/api/admin/security/revoke-sessions` (reauth), `/api/admin/reauth`.

## Deliberately Omitted Endpoints
Public registration, password-reset-by-email, outbound email sending, Owner impersonation or reading other users' mailboxes, scheduling, and web-based setup routes do not exist.
