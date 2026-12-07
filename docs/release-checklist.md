# Public Release Checklist

Private production baseline **`v1.1.0`** (Administration & Usability) is active on `main`, and release candidate **`v1.2.0-rc.1`** (**Design & Identity**, Relay Flow 11 + Carbon Industrial + Address Collections) is tagged on branch `feat/v1.2.0-design-identity` awaiting live VPS acceptance before promotion to stable `v1.2.0`. Complete these remaining items before making the `lunvex-mail` GitHub repository public or publishing a public GitHub Release:

1. **Confirm License Copyright Holder:** Replace `[Copyright holder name to be finalized prior to public release]` in [LICENSE](../LICENSE) with the agreed copyright notice.
2. **Secret & Provenance Audit:**
   - Verify `git log --all` contains no `.env`, passwords, hashes, private TLS keys, real domains, or real emails.
   - Verify all third-party libraries and static icons remain documented in [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md) and [docs/dependencies.md](dependencies.md).
3. **Fresh Verification:**
   - Run PHP syntax lint (`php -l`) and `vendor/bin/phpunit` on PHP 8.3 and PHP 8.5.
   - Verify `docker/compose.test.yml` clean boot and Playwright Firefox E2E pass.
4. **Public Tag / GitHub Publication (Only After Owner Approval):**
   ```bash
   git push origin main --tags
   # Switch repository visibility / publish GitHub Release only after explicit owner sign-off
   ```
