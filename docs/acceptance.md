# Acceptance Verification Report

This report records the verification results for **Lunvex Mail** against the independent technical specification prior to production cutover or public repository publication.

## Environment Tested

- **OS / Services:** Isolated Docker test host (`docker/compose.test.yml`) running **Ubuntu 24.04 LTS**, **Nginx**, **PHP-FPM 8.3.6**, **Postfix** (`postfix-mysql` + `pipe` transport), and **MariaDB 10.11**.
- **PHP Matrix:** Full PHPUnit Unit + Integration suite executed on **PHP 8.3.6**, plus PHPUnit Unit suite executed on **PHP 8.5.13**.
- **Browser Engine:** Playwright **Firefox** (`1920x1080`, `1440x900`, `1280x800`, `1024x768`, and `390x844` mobile) with zero `pageerror` and zero `console.error` failures during end-to-end runs.

## Automated Test Results

| Suite / Check | Environment | Result |
| --- | --- | --- |
| Full PHPUnit (`Unit` + `Integration`) | PHP 8.3.6 + MariaDB 10.11 | `OK (25 tests, 147 assertions)` |
| Unit PHPUnit (`--testsuite Unit`) | PHP 8.5.13 | `OK (24 tests, 100 assertions)` |
| Postfix transient failure queue retry (`EX_TEMPFAIL` -> `postqueue -f`) | Ubuntu 24.04 + Postfix + MariaDB 10.11 | Deferred in mail queue, then delivered cleanly (`messages=1`) once DB permission was restored |
| Live Preflight (`bin/preflight.php --verify-db --verify-ingest`) | Ubuntu 24.04 + MariaDB 10.11 (`lunvex` user) | `ok: true`, `errors: []`, `neverWithoutNullExpiresAt: 0`, `visibleDomains: 1` |
| Nginx, Postfix SMTP & Playwright Firefox E2E (`run_acceptance.py`) | Docker test host + Firefox headless | Passed cleanly (Nginx isolation, SMTP rejections, live BCC/CID/XSS/Cyrillic mail, dark-adapted HTML reader, `Original look` toggle, compact short-message sizing, full-card `Compact`/`Full width` toggle & re-login persistence, PWA cache, i18n, responsive screenshots, lifecycle & negative UI checks) |

## Verification Matrix (TZ Section 10)

### 1. Codebase Independence & Licensing
- Repository initialized from scratch on `main` with no imported source files, assets, or Git history from Metora TempMail or prior Lunvex Mail implementations.
- First-party source code is licensed under MIT (`LICENSE` retains a placeholder copyright holder line until finalized prior to public release); `composer validate --strict` passes.
- All runtime and development dependencies are locked in `composer.lock` and inventoried in [dependencies.md](dependencies.md) and [../THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md). Brand mark (`lunvex-mark.svg`) is an original project SVG; UI sprite icons (`icons-sprite.svg`) originate from `lucide-static` v1.85.0.

### 2. TTL & Address Lifecycle
- Unit tests (`TtlPresetTest`, `AddressValidatorTest`) verify lowercase normalization, reserved-name rejection, `site_domain` normalization, finite UTC expiration presets (`10m`, `1h`, `24h`, `7d`), and strict `expires_at = NULL` for `never`.
- Integration tests (`DatabaseWorkflowTest`) verify `never <-> finite` TTL transitions, active lookup visibility in `v_active_postfix_recipients`, pause and expiry delivery rejection (`STATUS_REJECTED_RECIPIENT`), expired unpinned cleanup vs. pinned message preservation, and permanent address non-expiration.
- Browser E2E verifies manual `never` creation (`alpha-perm@example.test`), quick random creation, reserved local-part rejection (`postmaster`), and address deletion preserving pinned messages in `All Inbox`.

### 3. SMTP / MIME Ingestion & Queue Resilience
- Live Postfix SMTP (`127.0.0.1:12525`) rejects unknown local recipients and external relay attempts (`victim@gmail.com`) with `550`/`554` at `RCPT TO`.
- Single multi-recipient SMTP transaction delivers a BCC Cyrillic email (where `Header To` differs from the SMTP envelope) to two active local addresses independently, creating separate recipient-bound database rows while deduplicating identical retries and allowing distinct bodies that reuse a `Message-ID`.
- `MimeParserAdapterTest` verifies legacy charsets (`KOI8-R`), sanitized filenames against traversal, warning generation for oversized attachments, SVG exclusion from `is_safe_inline_image`, and inline `cid:` detection inside `multipart/related` even when generators emit `Content-Disposition: attachment`.
- `EX_TEMPFAIL` test revokes `INSERT` privilege on `lunvex_ingest`, confirms Postfix retains the message in `postqueue -p`, restores privileges, runs `postqueue -f`, and confirms `messages=1` delivery.

### 4. Security Boundaries
- Unauthenticated requests to `/api/addresses`, `/api/messages`, `/api/attachments/1`, and `/api/messages/1/eml` return HTTP `401`.
- Requests to `/.env`, `/.git/HEAD`, `/src/Bootstrap.php`, `/bin/ingest.php`, `/migrations/001_initial_schema.sql`, `/composer.json`, and `/random.php` return `403`/`404`.
- Multi-vhost test confirms an independent Nginx site (`site2.example.test`) operates cleanly alongside Lunvex Mail while unknown `Host` headers (`rogue.invalid`) are dropped by the `default_server` block.
- `HtmlSanitizerServiceTest`, `SecurityAndSanitizerEdgeTest`, `FileStorageTest`, and Firefox E2E confirm `<script>`, forms, remote images (`https://tracker.invalid/pixel.gif`), and unsafe CSS/URL schemes are stripped, HTML bodies render inside `<iframe sandbox="" referrerpolicy="no-referrer">`, inline `cid:` PNG images hydrate via authenticated `data:` fetch with zero outbound network requests, and attachment downloads enforce `Content-Disposition: attachment` and single-header `X-Content-Type-Options: nosniff`.
- Authentication checks verify persistent rate limiting (`AUTH_RATE_LIMITED`) and UI error display on invalid credentials.

### 5. UX, Localization, Theme & Responsiveness
- First load defaults to neutral dark graphite theme (`data-theme="dark"`) and English (`lang="en"`).
- Default dark reader renders HTML bodies seamlessly on neutral `#14161a` (zero `#e5e8ee` glare) with compact short-message height (`< 150px` for short OTP emails, no artificial `280px`/`420px` floor); `Original look` per-message toggle restores sender colors on a `#ffffff` sheet while keeping `sandbox=""`, `<script>` stripping, and zero external requests verified intact.
- Reading Pane Layout toggle (`Maximize2` / `Minimize2`) switches the entire message card (header, toolbar, technical details, notices, OTP card, attachments, body) between `Compact` and `Full width`, preserves selection and scroll position, and persists across messages, page reloads, and fresh-context re-logins (`app_settings.reader_width`, defaulting safely to `'compact'` for `rc.1` upgrades).
- Switching to Russian (`ru`), persistence across full page reload, all 5 categories + `all`, command palette (`Ctrl+K` / `Esc`), persisted desktop splitter widths (`localStorage`), collapsed/expanded technical SMTP details, explicit OTP-to-recipient/message binding, Light theme switching, and clean logout verified in Firefox.
- Visual screenshots inspected on `1920x1080` (EN Compact, EN Full width, RU Full width dark), `1440x900` dark, and `390x844` dark mobile (Addresses, Inbox, full-width Reader) with zero horizontal overflow at `1920x1080`, `1440x900`, `1024x768`, and `390x844`. Verified screenshots are stored under [screenshots/](screenshots/).

### 6. PWA & Offline Behavior
- `navigator.onLine` / `offline` simulation in Firefox shows the status banner (`#status-banner`) while offline and restores online status cleanly upon reconnection.
- Cache Storage inspection confirms neither `/api/*` endpoints nor `/` or `/index.php` HTML roots are cached by `public/sw.js`.

### 7. Backup, Restore & Neutral Migration (`lunvex-export-v1`)
- `DatabaseWorkflowTest` exercises `BackupService` (`MODE_ESSENTIAL` excluding expired unpinned mail) and clean-DB `restoreBackup()`.
- `ImportService` dry-run, real import (domains, addresses, tombstones, messages, SHA-256 attachment verification), and idempotent repeat run are verified in `DatabaseWorkflowTest`.

## Pending Live-Host Verification & Pre-Publication Items

The following items depend on the owner-approved production VPS cutover window or public release sign-off and remain intentionally unexecuted against production infrastructure:

1. **External public SMTP reception & TLS/DNS:** Live delivery from public providers (e.g., Gmail/Yandex), real MX/SPF/DMARC DNS propagation, and Certbot / Let's Encrypt HTTPS certificate provisioning on the production host (covered in [deployment.md](deployment.md) and [migration-cutover.md](migration-cutover.md)).
2. **Production migration bundle:** Executing the legacy export -> `bin/import.php --dry-run` -> live cutover against real production mailboxes once maintenance window and migration sign-off are granted.
3. **Copyright holder & GitHub publication:** Confirming copyright attribution in [../LICENSE](../LICENSE) and creating/pushing to the target GitHub repository.
4. **Platform-specific PWA install prompt:** Desktop Firefox does not expose a native Chromium-style `beforeinstallprompt` standalone installer; static-shell caching and standalone manifest fields are implemented and documented.
