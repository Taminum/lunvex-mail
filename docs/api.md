# HTTP API Reference

All API routes are served through `public/api.php`. Responses use `application/json; charset=utf-8` with `Cache-Control: no-store`.

Every private endpoint requires an authenticated owner session cookie (`lunvex_sid`). All mutating endpoints (`POST`, `PATCH`, `DELETE`) require the `X-CSRF-Token` header returned by `/api/session` or `/api/login`.

## Session & Account

| Method | Path | Auth / CSRF | Purpose |
| --- | --- | --- | --- |
| `GET` | `/api/session` | Public | Returns `{ authenticated, loginCsrf }` or authenticated owner state, CSRF token, settings, and `collections` |
| `POST` | `/api/login` | `loginCsrf` | Authenticates the single owner with rate-limiting (`429` on lockout) and returns `collections` + `settings` |
| `POST` | `/api/logout` | Session + CSRF | Destroys the server session and clears session cookie |
| `PATCH` | `/api/settings` | Session + CSRF | Updates `locale` (`en`/`ru`), `theme` (`dark`/`light`/`system`), `defaultTtl`, `uiScale`, `density`, `readerWidth`, `sidebarOpen`, `sidebarWidth`, `readerShare`, `soundEnabled`, `desktopNotifications` |
| `POST` | `/api/password` | Session + CSRF | Changes owner password and rotates session/CSRF token |
| `GET` | `/api/system/status` | Session | Returns storage usage/quota, address counts, pinned count, and last received timestamp |

## Addresses & Collections

| Method | Path | Auth / CSRF | Purpose |
| --- | --- | --- | --- |
| `GET` | `/api/collections` | Session | Lists owner collections with address counts (one-time default seed on first visit) |
| `POST` | `/api/collections` | Session + CSRF | Creates a named collection (`409 COLLECTION_CONFLICT` on case-insensitive duplicates) |
| `PATCH` | `/api/collections/{id}` | Session + CSRF | Renames an owned collection |
| `DELETE` | `/api/collections/{id}` | Session + CSRF | Deletes an owned collection while preserving addresses safely as `Uncategorized` (`collectionId = null`) |
| `GET` | `/api/addresses` | Session | Lists active, paused, expired, and archive-holding deleted addresses with collection and unread/pinned counts |
| `POST` | `/api/addresses` | Session + CSRF | Creates a random or manual address (`ttlPreset`: `10m`, `1h`, `24h`, `7d`, `never`; optional `siteDomain`, `collectionId`: `auto` \| numeric \| `none`) |
| `PATCH` | `/api/addresses/{id}/ttl` | Session + CSRF | Updates TTL preset (`never` sets `expires_at = NULL` explicitly) |
| `PATCH` | `/api/addresses/{id}/collection` | Session + CSRF | Moves an address to a collection (`collectionId`) or `Uncategorized` (`null`) |
| `PATCH` | `/api/addresses/{id}/pause` | Session + CSRF | Pauses or resumes mail acceptance (`{ paused: bool }`) |
| `DELETE` | `/api/addresses/{id}` | Session + CSRF | Marks address deleted, updates tombstone, removes unpinned mail, preserves pinned mail |

## Messages & Attachments

| Method | Path | Auth / CSRF | Purpose |
| --- | --- | --- | --- |
| `GET` | `/api/messages` | Session | Paginated inbox query (`address_id`, `collection_id`, `uncategorized`, `codes`, `category`, `unread`, `pinned`, `attachments`, `spam`, `sort`, `q`, `page`, `per_page`) + scope totals & bound `latestOtp` without mutating `is_read` |
| `GET` | `/api/messages/{id}` | Session | Returns sanitized HTML, plain text, attachments metadata, attachment warnings, and SMTP technical headers |
| `POST` | `/api/messages/{id}/read` | Session + CSRF | Explicitly marks a message read or unread (`{ isRead: bool }`) |
| `POST` | `/api/messages/{id}/pin` | Session + CSRF | Pins or unpins a message (`{ isPinned: bool }`), returning cleanup warning if unpinned on expired/deleted address |
| `DELETE` | `/api/messages/{id}` | Session + CSRF | Permanently deletes a message and its private storage files |
| `GET` | `/api/attachments/{id}` | Session | Downloads attachment with `Content-Disposition: attachment` and `nosniff` (`?inline=1` allowed strictly for verified safe raster inline images `png/jpeg/gif/webp`) |
| `GET` | `/api/messages/{id}/eml` | Session | Downloads original `.eml` message as `message/rfc822` attachment |

## Deliberately Omitted Endpoints
Public registration, password-reset-by-email, outbound email sending, scheduling, and web-based setup routes do not exist.
