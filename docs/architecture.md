# Lunvex Mail — Architecture Specification

## 1. System Overview

Lunvex Mail is an Owner-managed, multi-domain, multi-user receive-only mail address manager designed to run on a standard Linux host (Ubuntu 24.04 LTS+) with Nginx, PHP-FPM, MariaDB, and Postfix without requiring Node.js, Redis, or external queue brokers in production.

### Mail Delivery Flow

```text
Internet SMTP (:25)
  |
  v
Postfix (verify active domain & active recipient via SQL maps)
  |  v_active_postfix_domains + v_active_postfix_recipients
  |  reject pending_dns/paused/archived domains and unknown/paused/expired/unpermitted recipients at RCPT TO
  v
Postfix local pipe transport (*_destination_recipient_limit = 1)
  |  passes normalized SMTP envelope recipient + raw RFC 5322 stream on STDIN
  v
bin/ingest.php (PHP CLI, unprivileged app user, lunvex_ingest DB role)
  |-- re-checks domain status, account status, domain ACL, and both global + per-user quotas
  |-- parses MIME safely (zbateson/mail-mime-parser) with strict part/depth/size limits
  |-- extracts RU/EN OTP & assigns local heuristic category
  |-- sanitizes HTML (symfony/html-sanitizer allowlist + remote resource blocking)
  |-- writes raw EML & attachments to staging dir -> atomic promote to random keys before DB commit (with rollback cleanup on error)
  `-- returns EX_OK (0) only after durable persistence; EX_TEMPFAIL (75) on transient error
```

### Web & API Flow

```text
Browser (Firefox-first / PWA shell)
  |  HTTPS
  v
Nginx (virtual host only; blocks internal dirs; executes only public/ entrypoints)
  |  FastCGI unix socket (dedicated PHP-FPM pool, mail() disabled)
  v
public/index.php & public/api.php
  |-- Auth (owner / user RBAC) / Session / CSRF / Owner Reauth middleware
  |-- Scoped Address & TTL management (UTC storage, explicit NULL for 'never')
  |-- Owner-isolated & domain-filtered Inbox queries with pagination
  |-- Safe HTML view + authenticated ownership-enforced attachment/EML download
  `-- MariaDB + private storage outside webroot
```

## 2. Directory Structure

- `public/` — sole HTTP document root (`index.php`, `api.php`, `manifest.webmanifest`, `sw.js`, `assets/`).
- `src/` — PSR-4 `LunvexMail\` modules:
  - `Config/` — typed environment, version (`AppVersion`), and limits configuration loader.
  - `Database/` — PDO MariaDB connector & idempotent migration runner (`Migrator`).
  - `Auth/` — `OwnerAuthService` (authentication, session/CSRF/epoch hardening) and `UserService` (RBAC accounts, domain permissions, per-user limits).
  - `Domain/` — `DomainService` (multi-domain lifecycle, IDN Punycode, safe archive/dependency inspection) and `DnsDiagnosticService` (live `MX`/`A`/`AAAA` diagnostics).
  - `Address/` — TTL presets, local-part/IDN/domain validation (`AddressValidator`), collection repository, and tombstone-aware address repository.
  - `Admin/` — runtime policies, audit log, system events, telemetry collector, backup coordinator.
  - `Mail/` — MIME parser adapter, HTML sanitizer, OTP extractor, local classifier, spam filter & Rspamd adapter, delivery & retention services.
  - `Storage/` — safe atomic file staging, path-traversal-proof key layout, dual global/per-owner quota accounting, orphan cleanup.
  - `Backup/` — Manifest `v5` native database + storage backup/restore engine.
  - `Http/` — JSON response helpers, RBAC & owner-isolation enforcement, API controllers (`ApiRouter`).
  - `Migration/` — neutral import format validator & idempotent importer (`dry-run` capable).
- `bin/` — CLI commands:
  - `ingest.php` — Postfix pipe receiver.
  - `cleanup.php` — idempotent expiration, orphan-file cleanup, and tombstone maintenance.
  - `owner.php` — owner provisioning and password reset/change CLI.
  - `backup.php` / `restore.php` — consistent DB + storage backup/restore.
  - `import.php` — migration importer from neutral export bundle.
- `migrations/` — sequential idempotent SQL migrations tracked in `schema_migrations`.
- `deploy/` — parameterized Nginx, PHP-FPM, Postfix, systemd timer/service, and logrotate templates.
- `tests/` — PHPUnit unit/integration tests and synthetic EML fixtures.

## 3. Core Invariants

1. **TTL & `never` Semantics:** Finite presets (`10m`, `1h`, `24h`, `7d`) store UTC `expires_at` timestamps; `never` strictly stores `expires_at IS NULL`. Unknown preset identifiers fail validation explicitly. Status (`active`, `paused`, `deleted`) is separate from TTL expiration.
2. **Tombstone Protection:** Deleted addresses and expired historical addresses remain recorded in `address_tombstones` (or soft-tombstone rows) so the random generator never re-issues a previously used address.
3. **Envelope-Authoritative Routing:** Mail routing uses exclusively the SMTP envelope recipient provided by Postfix (`recipient_limit = 1`). Headers such as `To`, `Cc`, `Bcc`, or `Delivered-To` are metadata only.
4. **Deduplication:** Delivery uniqueness combines `(address_id, delivery_fingerprint)` where the fingerprint hashes stable message/envelope attributes rather than trusting raw `Message-ID` alone across different recipients or messages.
5. **Pinned Message Preservation:** Pinned (`is_pinned = 1`) messages and their attachments survive address TTL expiration and routine cleanup until explicitly deleted by the owner.
6. **PWA Cache Isolation:** Service worker caches only explicit static shell assets (`public/assets/*`, manifest). API responses, HTML bodies, OTP payloads, attachments, `.eml` files, and auth endpoints are strictly `network-only` (`Cache-Control: no-store`).
