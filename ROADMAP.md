# Roadmap

**Lunvex Mail** is developed in focused milestones. First priority is a clean, reliable, independent `v1.0.0` release with full functional parity and safe migration support before adding post-release enhancements.

## Milestone 1 — Core Foundation & Visual Direction (`v0.1.0`)
- Clean repository structure, architecture spec, dependency/license inventory.
- Interactive visual prototype (`1920x1080` desktop & `390x844` mobile, light & dark themes) for design sign-off.
- Initial MariaDB schema, configuration loader, TTL presets (`never` -> `NULL`), and domain/address validation.

## Milestone 2 — Backend Engine & Mail Pipeline (`v0.5.0`)
- Single-owner authentication, hardened sessions, rate limiting, CSRF protection, and owner CLI management (`bin/owner.php`).
- Address lifecycle, tombstone protection, unified/per-address inbox queries, search, filters, and pagination.
- MIME ingestion adapter (`zbateson/mail-mime-parser`), HTML sanitization (`symfony/html-sanitizer`), OTP extraction (RU/EN), local rule-based categorization, atomic file staging + DB transaction, deduplication, and `bin/ingest.php` for Postfix `pipe`.
- Retention cleanup CLI (`bin/cleanup.php`), backup/restore tools, and migration importer with dry-run & checksum verification.

## Milestone 3 — Web Application, PWA & Acceptance (`v1.0.0`)
- Modular web UI implementing approved Lunvex Mail design system, command palette, keyboard shortcuts, live polling/SSE updates, and Firefox-first behavior.
- Safe PWA shell (manifest, custom icons, strict non-private Cache Storage service worker).
- Parameterized production templates for Nginx, PHP-FPM, Postfix, and systemd (`deploy/`).
- Full test suite (unit, Postfix/MIME integration, Playwright Firefox E2E across `1920x1080`, `1440x900`, `1024x768`, `390x844`).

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
