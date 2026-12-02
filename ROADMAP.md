# Roadmap

**Lunvex Mail** is developed in structured milestones. First priority is a clean, reliable, independent `v1.0.0` release with full functional parity, strict receive-only security, and validated migration support before adding post-release enhancements.

## Milestone 1 — Core Foundation & Visual Direction (`v0.1.0`) — Completed
- Clean repository structure on `main`, architecture & database documentation, dependency/license inventory (`MIT` / `BSD-2-Clause` / `BSD-3-Clause`).
- Visual prototype (`1920x1080` & `390x844`, light/dark) verified in Firefox and approved.
- Initial MariaDB schema (`001_initial_schema.sql`), configuration loader, TTL presets (`never -> NULL`), and domain/address validation.

## Milestone 2 — Backend Engine & Mail Pipeline (`v0.5.0`) — Implemented
- Single-owner authentication (`Argon2id`/`bcrypt`), persistent login rate limiting, hardened sessions, CSRF verification, and CLI owner management (`bin/owner.php`).
- Address lifecycle (`AddressRepository`), tombstone protection, unified & per-address paginated inbox queries, search, and all 5 category filters.
- MIME ingestion adapter (`zbateson/mail-mime-parser`), allowlist HTML sanitizer (`symfony/html-sanitizer`), RU/EN OTP extraction, local rule-based classifier, atomic file staging + DB transaction, deduplication, and `bin/ingest.php` for Postfix `pipe`.
- Retention cleanup CLI (`bin/cleanup.php`), consistent essential/full backup & restore (`bin/backup.php`, `bin/restore.php`), and validated neutral migration importer (`bin/import.php`, `lunvex-export-v1`).

## Milestone 3 — Web Application, PWA, Deployment & Acceptance (`v1.0.0-rc.1`) — Ready for Cutover
- Modular dark-first web UI with neutral dark graphite palette, soft reading canvas for HTML emails, Light & System themes, and EN/RU i18n dictionaries.
- Compact settings/account popover, resizable pane width persistence, unambiguous OTP-to-message/address binding, command palette (`Ctrl/Cmd+K`), and Firefox-first behavior.
- Safe static-shell PWA manifest & service worker excluding all private API/mail payloads from Cache Storage.
- Parameterized Linux deployment templates (`deploy/`), preflight check (`bin/preflight.php`), release packager (`deploy/scripts/package-rc.sh`), CI workflow (`.github/workflows/ci.yml`), handoff guide ([DEPLOY_HANDOFF.md](DEPLOY_HANDOFF.md)), and full acceptance verification documented in [docs/acceptance.md](docs/acceptance.md).

## Post-1.0 Roadmap

| Stage | Focus |
| --- | --- |
| **Integration** | Address notes and tags, bulk actions, scoped REST API tokens for external clients, signed webhooks with SSRF protection |
| **Companion** | Dedicated Firefox extension for one-click address creation in email inputs, popup OTP copy, and site binding with minimal permissions |
| **Mobility** | Web Push notifications (with explicit opt-in), Passkeys (WebAuthn), active session/device management, mobile PWA refinements |
| **Expansion** | Full multi-domain management UI, flexible retention rules per address/category, local delivery diagnostics/stats, extended backup targets |

## Explicit Non-Goals
- Public user registration or multi-tenant SaaS hosting.
- Paid tiers, billing, or advertising.
- Outbound email sending, SMTP relay, or reply/forward workflows.
- External LLM/AI APIs or mandatory cloud dependencies.
