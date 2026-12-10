# Public Release Checklist

Private release candidate **`v1.4.0-rc.3`** (**Browser Integration — Final Polish**, branch `feat/v1.4.0-browser-integration`, Companion `v1.0.2`, built on verified `v1.3.0` stable `main`) is ready for VPS deployment and live HTTPS Firefox install / `v1.0.0` & `v1.0.1 -> v1.0.2` auto-update acceptance while public repository visibility, `LICENSE` copyright holder notice, public AMO/CWS listings, and public GitHub Releases remain held pending explicit owner sign-off. Complete these remaining items before making the `lunvex-mail` GitHub repository public or publishing a public GitHub Release:

1. **Confirm License Copyright Holder:** Replace `[Copyright holder name to be finalized prior to public release]` in [LICENSE](../LICENSE) with the agreed copyright notice.
2. **Secret & Provenance Audit:**
   - Verify `git log --all` contains no `.env`, AMO JWT credentials, passwords, hashes, private TLS keys, real domains, or real emails (and confirm `*.xpi` / `*.zip` release binaries stay outside tracked Git).
   - Verify all third-party libraries and static icons remain documented in [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md) and [docs/dependencies.md](dependencies.md).
3. **Fresh Verification:**
   - Run PHP syntax lint (`php -l`), `vendor/bin/phpunit` on PHP 8.3 and PHP 8.5, and extension unit tests (`cd extension && npm test`).
   - Verify `docker/compose.test.yml` clean boot, Nginx `/downloads/extensions/` headers, Playwright Firefox Web UI + real Chromium `--load-extension` E2E pass.
4. **Public Tag / GitHub Publication (Only After Owner Approval):**
   ```bash
   git push origin main --tags
   # Switch repository visibility / publish GitHub Release only after explicit owner sign-off
   ```
