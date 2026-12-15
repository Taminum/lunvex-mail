# Contributing to Lunvex Mail

Thank you for your interest in **Lunvex Mail**! Contributions that improve reliability, security, documentation, localization, or self-hosted usability are welcome.

> **Security issues:** Never open a public GitHub issue for security vulnerabilities. Follow [SECURITY.md](SECURITY.md) instead.

## Project Scope & Design Principles

Before proposing features or large refactors, keep these architectural boundaries in mind:

- **Receive-only by design:** Outbound SMTP sending, relaying, and reply/forward workflows are intentionally excluded.
- **Self-hosted & self-contained:** No paid cloud SaaS dependencies, tracking, external fonts/CDNs, or Node.js build requirements in server production.
- **Least-privilege isolation:** Respect existing POSIX user separation (`lunvex` vs `lunvex-backup` vs `postfix`), SQL view restrictions (`v_ingest_account_state`, `v_active_postfix_*`), and zero-origin `<iframe sandbox="">` email rendering.
- **Carbon Industrial identity & localization:** Preserve EN (`en`) and RU (`ru`) dictionary parity, Dark (`#0C0D0E`/`#17191B`/`#C4E86B`) and Light themes, `90%–150%` UI scaling, and accessible keyboard navigation.

## Local Development Setup

### Prerequisites
- PHP `8.3+` (tested on `8.3` and `8.5`) with `pdo_mysql`, `mbstring`, `fileinfo`, `xml`, `intl`, `json`
- Composer 2
- MariaDB `10.11+` or `11.x` (or Docker / Docker Compose)
- Node.js `20+` (for syntax checks and **Lunvex Mail Companion** tests/builds under `extension/`)

### Running Verification Checks

1. **Composer & PHP syntax lint:**
   ```bash
   composer validate --strict
   find src bin public tests -name '*.php' -print0 | xargs -0 -n1 php -l
   ```

2. **Unit & Integration suites (PHPUnit):**
   ```bash
   composer install
   vendor/bin/phpunit --testsuite Unit
   # With MariaDB running (see .github/workflows/ci.yml or docker/compose.test.yml):
   LUNVEX_TEST_DB_HOST=127.0.0.1 LUNVEX_TEST_DB_NAME=lunvex_test \
     LUNVEX_TEST_DB_USER=lunvex_app LUNVEX_TEST_DB_PASSWORD=test-app-password \
     vendor/bin/phpunit
   ```

3. **Web JS syntax & i18n parity check:**
   ```bash
   node --check public/sw.js
   for f in public/assets/js/*.js public/assets/i18n/*.js; do node --check "$f"; done
   ```
   When adding or renaming keys in `public/assets/i18n/en.js`, update `public/assets/i18n/ru.js` identically.

4. **Browser Companion checks (`extension/`):**
   ```bash
   cd extension
   npm test
   node scripts/build.mjs --dev-only
   ```
   For production Companion builds targeting your own server:
   ```bash
   LUNVEX_ORIGIN=https://mail.example.invalid \
   LUNVEX_EXTENSION_ID=companion@mail.example.invalid \
   node scripts/build.mjs
   ```

5. **Docker distribution smoke & installer checks:**
   ```bash
   ./install.sh --dry-run --non-interactive --web-host mail.example.test --domain example.test --mail-host mx.example.test
   docker compose -f docker/compose.test.yml up -d --build
   ```
   See [docs/release-checklist.md](docs/release-checklist.md) for the permanent **Release Distribution Standard** governing every tagged release.

## Pull Request Checklist

- [ ] Changes stay focused and preserve existing public contracts, SQL migrations, and security invariants.
- [ ] New server behavior includes PHPUnit Unit or Integration test coverage; extension changes include `node:test` coverage.
- [ ] All UI text keeps exact EN/RU key parity (both web app and Companion extension).
- [ ] Synthetic `.example.test` / `.invalid` fixtures only — never commit real domains, emails, `.env` secrets, server IPs, API tokens, local filesystem paths, or prebuilt `.xpi`/`.zip` extension packages under `public/downloads/extensions/`.
- [ ] Documentation (`README.md`, `README.ru.md`, `docs/`) is updated if configuration, CLI flags, API endpoints, or deployment templates change.

## License

By contributing, you agree that your contributions will be licensed under the [MIT License](LICENSE).
