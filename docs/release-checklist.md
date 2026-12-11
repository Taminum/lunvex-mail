# Public Release Checklist

**Lunvex Mail `v1.4.1`** (**Public Release Preparation**, bundled with self-buildable **Companion `v1.0.3`** source under `extension/`) completes clean open-source packaging on `main` while public repository visibility, public `v1.4.1` release publication, and any operator-specific deployment or Mozilla AMO signing remain explicitly gated on owner sign-off:

1. **License & Attribution:** [LICENSE](../LICENSE) specifies `MIT`, `Copyright (c) 2026 Taminum`; [extension/package.json](../extension/package.json) declares `MIT`; third-party notices and static icon attributions remain up to date in [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md) and [docs/dependencies.md](dependencies.md).
2. **Secret, Domain & Artifact Audit:**
   - Gitleaks (`git` history + working tree + extracted release tarball) confirms zero leaked secrets, `.env` files, AMO credentials, or private keys.
   - `HEAD` contains zero workstation paths, private VPS IPs, production URLs, or prebuilt `.xpi`/`.zip`/`catalog.json`/`updates.json` packages (with `public/downloads/extensions/.gitkeep` only).
   - `dist/lunvex-mail-v1.4.1.tar.gz` includes `extension/` source cleanly without `node_modules`, `extension/dist`, `tests/`, `docker/`, `vendor/`, or `public/downloads/extensions/*.{xpi,zip,json}`.
3. **Fresh Verification (`v1.4.1`):**
   - Run `composer validate --strict`, PHP syntax lint (`php -l`), `vendor/bin/phpunit` across PHP `8.3`/`8.5` × MariaDB `10.11`/`11.8`, Web JS `node --check` + EN/RU parity, `cd extension && npm test`, and custom-origin `build.mjs` + `web-ext lint --self-hosted`.
   - Verify `docker/compose.test.yml` boot, Postfix delivery, clean `not_built` UI fallback, custom-origin `--load-extension` E2E, `v1.4.0 -> v1.4.1` upgrade/rollback drill, and synthetic `docs/screenshots/*.png`.
4. **Public Visibility & Release Publication (Only After Owner Gate Sign-Off):**
   ```bash
   git push origin main refs/tags/v1.4.1
   # Toggle GitHub repository visibility to Public and publish GitHub Release only after explicit owner sign-off
   ```
