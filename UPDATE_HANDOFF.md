# Lunvex Mail `v1.0.0-rc.2` — Routine VPS Upgrade & Rollback Handoff

This guide covers upgrading an existing clean **`v1.0.0-rc.1`** VPS deployment to **`v1.0.0-rc.2`** while preserving all live addresses, emails, pinned archive data, settings, `.env`, Nginx, Postfix, and TLS configuration.

> **Compatibility Summary (`rc.1` -> `rc.2`)**
> - **Database schema:** No SQL schema migration changes (`app_settings` stores the new `reader_width` preference automatically; existing `rc.1` rows default safely to `'compact'` while retaining `locale`, `theme`, `default_ttl`, `sound_enabled`, and `desktop_notifications`).
> - **Environment & system configs:** No changes required to `/etc/lunvex-mail/.env`, `/etc/nginx/`, `/etc/postfix/`, `/etc/php/*/fpm/pool.d/`, or `lunvex-cleanup.*`.
> - **Unrelated services:** Leave non-Lunvex websites and host configuration untouched.

---

## 1. What Changed in `v1.0.0-rc.2`

1. **Theme-adapted Dark Message Body:** HTML emails rendered in Dark theme now default to a neutral `#14161a` panel canvas with accessible text contrast and light-to-dark inline container adaptation (never inverting images or modifying stored message data).
2. **Per-Message `Original look` Toggle:** Toolbar toggle (`eye` icon) lets the owner view original sender HTML colors/backgrounds on demand inside `<iframe sandbox="" referrerpolicy="no-referrer">` while keeping server sanitization, restrictive CSP, and remote tracker blocking fully enabled.
3. **Natural Compact Short-Message Sizing:** Eliminated the fixed `420px` / `280px` artificial box for short HTML emails (`estimateHtmlFrameHeight` + vertical resize handle) while preserving opaque `sandbox=""`.
4. **Full-Card `Compact` / `Full width` Toggle (`Maximize2` / `Minimize2`):** Expands the entire message card (toolbar, header, technical SMTP details, notices, OTP card, attachments, and body), respects sidebar splitter widths, forces full available width on mobile (`<= 900px`), preserves selection and scroll position (including during background polling), and persists `reader_width` across messages, reloads, and re-logins (`app_settings` + `localStorage`).
5. **Service Worker Cache Bump:** `public/sw.js` bumps `SHELL_CACHE` to `lunvex-shell-v1.0.0-rc.2` so browsers automatically drop cached `rc.1` static assets.

---

## 2. Mandatory Pre-Upgrade Backup

Capture a full verified snapshot before touching `/opt/lunvex-mail/app` and keep the previous release directory intact for instant symlink rollback:

```bash
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/backup.php --mode=full --output=/var/backups/lunvex-mail/pre-rc2-$(date -u +%Y%m%d-%H%M%S)
```

Also verify the current symlink target so you can revert instantaneously if needed:

```bash
readlink -f /opt/lunvex-mail/app
```

---

## 3. Deploying `v1.0.0-rc.2`

Verify checksum and unpack alongside the existing release without overwriting `.env` or `/var/lib/lunvex-mail`:

```bash
sha256sum -c lunvex-mail-v1.0.0-rc.2.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.0.0-rc.2.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.0.0-rc.2
sudo composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

# Ensure permissions stay compatible with both Nginx (www-data) and Lunvex (lunvex)
sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.0.0-rc.2
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.0.0-rc.2 /opt/lunvex-mail/releases/lunvex-mail-v1.0.0-rc.2/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.0.0-rc.2/public

# Atomic symlink switch + reload PHP-FPM OPcache cleanly
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.0.0-rc.2 /opt/lunvex-mail/app
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
sudo systemctl reload php8.3-fpm   # adjust to php8.5-fpm if using PHP 8.5
```

*(If your VPS deployed via `git clone` directly in `/opt/lunvex-mail/app` instead of `/opt/lunvex-mail/releases`, run `git fetch --tags origin && git checkout v1.0.0-rc.2 && composer install --no-dev --optimize-autoloader --no-interaction`, confirm `public/` permissions and `chmod`, run `bin/migrate.php`, and reload `php*-fpm`.)*

---

## 4. Post-Upgrade Verification

```bash
# 1. Read-only compatibility, schema, ingest, and invariant verification
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest --json

# 2. Confirm active processes and queued delivery remain clean
sudo systemctl status nginx php8.3-fpm mariadb postfix lunvex-cleanup.timer
postqueue -p
```

Browser checks (Firefox desktop & mobile):
1. Reload `https://<MAIL_WEB_HOST>/` (confirm existing login session, existing addresses, messages, pinned mail, and saved `locale`/`theme` remain untouched; `data-reader-width` defaults to `compact`).
2. Open a short HTML email and a rich marketing/notification email in Dark theme:
   - Short HTML message uses a seamless dark neutral background without a white canvas or a tall empty box.
   - Clicking **Original look** displays original sender styles while remote trackers/images remain blocked (`0` external requests).
3. Toggle **Compact** <-> **Full width** (`Maximize2` / `Minimize2`):
   - Entire card (toolbar, header, metadata, technical details, attachments, body) expands smoothly with no horizontal overflow across splitter resizes and reloads/re-logins.
4. Open an email on narrow mobile viewport (`<= 900px`): full available width applies automatically without resetting desktop preference.

---

## 5. Fast Safe Rollback (Preserving Post-Upgrade Mail)

Switching releases does NOT alter existing mail/database schemas (`app_settings` only stores optional `reader_width` key which `rc.1` ignores safely if present):

1. Switch the symlink back to `v1.0.0-rc.1` and reload PHP-FPM:
   ```bash
   sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.0.0-rc.1 /opt/lunvex-mail/app
   sudo systemctl reload php8.3-fpm
   ```
2. Do **NOT** blindly wipe MariaDB with an older backup if new mail arrived after upgrading (`rc.1` works safely with all messages and addresses stored during `rc.2`). Restore the `pre-rc2-*` backup via `bin/restore.php --from=... --wipe` **only** if database corruption occurred, after first exporting/preserving any post-upgrade incoming messages.
