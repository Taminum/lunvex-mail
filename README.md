# Lunvex Mail

Self-hosted, single-owner, receive-only personal email address manager for custom domains.

> **Status:** Active early development (repository scaffold, architecture, database schema, and visual prototype).

## Overview

**Lunvex Mail** lets a single owner manage both disposable (TTL-bound) and permanent personal addresses under a custom domain from one unified interface:

- **Single owner, many addresses** — one owner account managed via CLI setup/password tools; no public registration, no subscriptions, no outbound SMTP/sending.
- **Equal support for temporary and permanent addresses** — TTL presets (`10m`, `1h`, `24h`, `7d`, `never` stored strictly as `expires_at IS NULL`), pause/resume, explicit renewal, and tombstone protection so expired or deleted addresses are never reissued randomly.
- **Direct Postfix pipe delivery** — receives mail via SMTP envelope recipient (`Postfix -> pipe -> PHP CLI ingest`) without Dovecot/IMAP polling, rejecting unknown, paused, or expired addresses at `RCPT TO` and using `EX_TEMPFAIL` on transient storage/DB failures.
- **Untrusted MIME & HTML safety** — built on mature MIME parsing and allowlist HTML sanitization, rendered inside an opaque sandboxed `iframe` with strict CSP, blocked remote resources by default, and authenticated attachment downloads (`Content-Disposition: attachment` + `nosniff`).
- **OTP extraction & local classification** — extracts verification codes (RU/EN context-aware) and classifies messages locally without external APIs or LLMs.
- **Firefox-first & PWA shell** — responsive three-pane desktop layout, three-screen mobile workflow, keyboard command palette, and safe static-shell PWA caching without caching private email data.

## Technology Stack

- **Backend:** PHP 8.5 target (minimum supported version: PHP 8.3+, verified across 8.3 and 8.5), Composer
- **Database:** MariaDB 10.11+ / 11.x
- **Mail Transfer & Web:** Postfix (`pipe` transport + SQL/map recipient lookup), Nginx, PHP-FPM
- **Frontend:** Modular HTML, CSS, and vanilla ES Modules (no mandatory Node.js runtime in production)

## Repository Layout

```text
lunvex-mail/
  public/          # Webroot: entrypoints, static assets, PWA shell
  src/             # Modular PHP application code
  bin/             # CLI tools: ingest, cleanup, owner setup, backup, restore, import
  migrations/      # Idempotent SQL schema migrations
  tests/           # PHPUnit unit/integration tests and synthetic EML fixtures
  deploy/          # Parameterized Nginx, Postfix, PHP-FPM, systemd templates
  docs/            # Architecture, API, dependencies, installation, migration
  prototype/       # Standalone interactive visual prototype (dev/review only)
```

## Documentation

- [Architecture Specification](docs/architecture.md)
- [Dependencies & Licenses](docs/dependencies.md)
- [Changelog](CHANGELOG.md)
- [Roadmap](ROADMAP.md)
- [Security Policy](SECURITY.md)

## License

License selection is pending final owner confirmation (recommended: MIT). Third-party package and icon licenses are tracked in [docs/dependencies.md](docs/dependencies.md) and [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
