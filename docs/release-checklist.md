# Public Release Checklist

Complete these items before publishing the `lunvex-mail` repository to GitHub or tagging final `v1.0.0` (currently staged as `v1.0.0-rc.1` for isolated VPS validation and cutover per [DEPLOY_HANDOFF.md](../DEPLOY_HANDOFF.md)):

1. **Confirm License Copyright Holder:** Replace `[Copyright holder name to be finalized prior to public release]` in [LICENSE](../LICENSE) with the agreed copyright notice.
2. **Secret & Provenance Audit:**
   - Verify `git log --all` contains no `.env`, passwords, hashes, private TLS keys, real domains, or real emails.
   - Verify all third-party libraries and static icons remain documented in [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md) and [docs/dependencies.md](dependencies.md).
3. **Fresh Verification:**
   - Run PHP syntax lint (`php -l`) and `vendor/bin/phpunit` on PHP 8.3 and PHP 8.5.
   - Verify `docker/compose.test.yml` clean boot and Playwright Firefox E2E pass.
4. **Tag & Remote Setup (Only After Owner Approval):**
   ```bash
   git tag -a v1.0.0 -m "Lunvex Mail v1.0.0"
   git remote add origin <your-github-repo-url>
   git push -u origin main --tags
   ```
