# Lunvex Mail `v1.4.0-rc.3` — VPS Upgrade & Rollback Handoff (`v1.3.0` / `v1.4.0-rc.2` -> `v1.4.0-rc.3`)

This handoff guides either a **`v1.3.0`** -> **`v1.4.0-rc.3`** upgrade or an in-place **`v1.4.0-rc.1` / `v1.4.0-rc.2` -> `v1.4.0-rc.3`** fast-path update.

> **Schema, Nginx & Security Summary (`v1.4.0-rc.3`):**
> - **Migration `007_v140_browser_integration.sql` (unchanged from `v1.4.0-rc.1` / `v1.4.0-rc.2`):** When upgrading from `v1.3.0`, applies 5 normalized integration tables (`api_pairing_flows`, `api_devices`, `api_tokens`, `api_idempotency_keys`, `api_rate_limits`) without modifying existing `v1.3.0` tables/views. **Upgrading from `v1.4.0-rc.1` or `v1.4.0-rc.2` -> `v1.4.0-rc.3` introduces zero DB DDL (`appliedMigrations: []`)** and needs no temporary DDL `GRANT`s; active `rc.1`/`rc.2` users, messages, Companion devices, and PATs remain intact.
> - **Temporary DDL Privileges (only when coming from `v1.3.0`):** Grant `CREATE, ALTER, INDEX, REFERENCES` on `lunvex_mail.*` to `lunvex_app` strictly during `bin/migrate.php` and **REVOKE immediately afterwards** (`SHOW GRANTS` must confirm CRUD-only `SELECT, INSERT, UPDATE, DELETE` runtime access).
> - **Ingest & Postfix Roles Unchanged:** `lunvex_ingest` and `lunvex_postfix` require **no new grants** and **no Postfix config changes**.
> - **Nginx `/downloads/extensions/` Location:** Ensure the read-only `location ^~ /downloads/extensions/` block from [deploy/nginx/lunvex-mail.conf.template](deploy/nginx/lunvex-mail.conf.template) is present before `location = /` (`autoindex off`, MIME `application/x-xpinstall xpi`, `application/zip zip`, `application/json json`, `X-Content-Type-Options "nosniff" always`, `Cache-Control "no-cache"`, `try_files $uri =404`, and zero `Content-Disposition: attachment` on `.xpi` responses).
> - **Backup Manifest `v5` Safety:** Integration tables (`api_*`) remain excluded from backups (`EXCLUDED_TABLES_POLICY`) and wiped on restore alongside an `owner_auth_epoch_*` increment.
> - **Side-by-Side Extension Downloads Bundled Inside Tarball:** `lunvex-mail-v1.4.0-rc.3.tar.gz` ships pre-built **Companion `v1.0.2`** (`lunvex-mail-companion-firefox-v1.0.2.xpi` AMO unlisted-signed for `Firefox 140.0+` / `Android 142.0+`, compatibility copy `lunvex-mail-companion-firefox.xpi`, preserved `lunvex-mail-companion-firefox-v1.0.0.xpi` & `lunvex-mail-companion-firefox-v1.0.1.xpi` for existing browser installs, `lunvex-mail-companion-chromium.zip`, `catalog.json`, and 3-entry `updates.json`). No Node.js runtime or Mozilla AMO secret is ever needed on the VPS.

---

## 1. Mandatory Pre-Upgrade Snapshot

Verify the active release symlink and create a pre-upgrade full backup under `lunvex-backup`:

```bash
readlink -f /opt/lunvex-mail/app

sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/backup.php --mode=full \
  --output=/var/backups/lunvex-mail/local/pre-v140-$(date -u +%Y%m%d-%H%M%S)
```

---

## 2. Maintenance Window: Pause Writers Before Switching Code

```bash
sudo systemctl stop postfix
sudo systemctl stop lunvex-cleanup.timer lunvex-cleanup.service
sudo systemctl stop lunvex-backup-worker.timer lunvex-backup-worker.service 2>/dev/null || true
sudo systemctl stop lunvex-collector.timer lunvex-collector.service 2>/dev/null || true
sudo systemctl stop lunvex-queue-probe.timer lunvex-queue-probe.service 2>/dev/null || true
sudo systemctl stop php8.5-fpm   # or php8.3-fpm if running PHP 8.3
```

---

## 3. Unpack `v1.4.0-rc.3` & Verify Dependencies / Permissions

```bash
sha256sum -c lunvex-mail-v1.4.0-rc.3.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.4.0-rc.3.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.3
sudo composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.3
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.3 /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.3/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.3/public
```

Verify extension deliverables exist and are world-readable under `public/downloads/extensions/`:

```bash
ls -la /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.3/public/downloads/extensions/
# Expected (7 files):
#   catalog.json
#   updates.json
#   lunvex-mail-companion-firefox-v1.0.2.xpi
#   lunvex-mail-companion-firefox-v1.0.1.xpi
#   lunvex-mail-companion-firefox-v1.0.0.xpi
#   lunvex-mail-companion-firefox.xpi
#   lunvex-mail-companion-chromium.zip
```

Keep existing `/etc/lunvex-mail/rclone` (`0700`/`0600` `lunvex-backup:lunvex-backup`) and `/var/backups/lunvex-mail` (`2750` `lunvex-backup:lunvex`) untouched.

---

## 4. Switch Symlink, Verify Migration `007`, and Revoke Temporary DDL

- **Fast-path (`v1.4.0-rc.1` / `v1.4.0-rc.2` -> `v1.4.0-rc.3`, `007` already applied):** zero DB DDL required; switch the symlink and run `bin/migrate.php` under CRUD-only `lunvex_app` (`appliedMigrations: []`).
- **If upgrading from `v1.3.0`:** grant temporary DDL strictly for migration `007` and revoke immediately afterward:

```bash
# 1. Only when coming from v1.3.0 (skip when coming from v1.4.0-rc.1 or v1.4.0-rc.2):
sudo mariadb -e "GRANT CREATE, ALTER, INDEX, REFERENCES ON lunvex_mail.* TO 'lunvex_app'@'127.0.0.1'; FLUSH PRIVILEGES;"

# 2. Switch release symlink and apply/verify migration 007_v140_browser_integration
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.3 /opt/lunvex-mail/app
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php

# 3. Ensure temporary DDL privileges are revoked (keep CRUD only)
sudo mariadb -e "REVOKE CREATE, ALTER, INDEX, REFERENCES ON lunvex_mail.* FROM 'lunvex_app'@'127.0.0.1'; FLUSH PRIVILEGES;" 2>/dev/null || true
sudo mariadb -e "SHOW GRANTS FOR 'lunvex_app'@'127.0.0.1';"
```

---

## 5. Update Nginx Config for `/downloads/extensions/`

Add the read-only extension distribution location to `/etc/nginx/sites-available/lunvex-mail.conf` right before `location = /` (matching [deploy/nginx/lunvex-mail.conf.template](deploy/nginx/lunvex-mail.conf.template)):

```nginx
    location ^~ /downloads/extensions/ {
        autoindex off;
        types {
            application/x-xpinstall xpi;
            application/zip zip;
            application/json json;
        }
        default_type application/octet-stream;
        add_header Cache-Control "no-cache";
        add_header X-Content-Type-Options "nosniff" always;
        add_header X-Frame-Options "DENY" always;
        add_header Referrer-Policy "no-referrer" always;
        add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
        try_files $uri =404;
    }
```

Ensure the Nginx site config continues forwarding the `Authorization` header (standard in FastCGI `HTTP_AUTHORIZATION`) cleanly to `/api.php` (`location ^~ /api/`). Test and keep existing security blocks intact.

---

## 6. Storage, Quota Reconciliation & Preflight Checks

```bash
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/storage-permissions.php --check --group=lunvex --json

sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/quota-reconcile.php --json

sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest --json
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-worker --json
```

---

## 7. Resume Services & Verify Endpoints

```bash
sudo php-fpm8.5 -t && sudo nginx -t   # use php-fpm8.3 -t if running PHP 8.3
sudo systemctl start php8.5-fpm
sudo systemctl reload nginx
sudo systemctl start postfix
sudo postqueue -f

sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
sudo systemctl start lunvex-queue-probe.service
sudo systemctl start lunvex-collector.service

# Smoke-check read-only extension distribution headers & 3-entry updates.json
curl -fsSI https://temp.lunvex.uk/downloads/extensions/lunvex-mail-companion-firefox-v1.0.2.xpi
curl -fsSI https://temp.lunvex.uk/downloads/extensions/lunvex-mail-companion-firefox-v1.0.1.xpi
curl -fsSI https://temp.lunvex.uk/downloads/extensions/lunvex-mail-companion-firefox-v1.0.0.xpi
curl -fsSI https://temp.lunvex.uk/downloads/extensions/catalog.json
curl -fsSS https://temp.lunvex.uk/downloads/extensions/updates.json
curl -o /dev/null -s -w "%{http_code}\n" https://temp.lunvex.uk/downloads/extensions/        # expect 404
curl -o /dev/null -s -w "%{http_code}\n" https://temp.lunvex.uk/downloads/extensions/test.php  # expect 404
```

---

## 8. Post-Upgrade Live HTTPS Acceptance Checklist (`v1.4.0-rc.3`)

1. Hard-reload web UI (`Ctrl+Shift+R`) -> verify `v1.4.0-rc.3`, Service Worker **`lunvex-shell-v1.4.0-rc.3`**, and preserved existing Owner/User mailboxes, domains, collections, messages, PATs, and Companion devices.
2. Open **Settings** (`#settings/general`) -> confirm mail left sidebar stays hidden inside Settings, inspect the 2-column *Appearance* + *Mail & notifications* layout, switch cleanly across all 4 tabs (`General`, `Account & security`, `Browser integration`, `API tokens`), verify legacy routes (`#settings/appearance`, `#settings/extensions`, `#settings/devices`) redirect seamlessly, and click **Back to Mail** confirming active mailbox/reader state remains intact. Verify compact `#mobileNavMenuBtn` popover navigation at `360px` / `390px` and `150%` scale.
3. Open **Settings -> Browser integration** (`#settings/integration`):
   - Confirm **Firefox (Primary)** shows **`v1.0.2`**, **`Signed XPI (AMO Unlisted)`**, `Firefox 140.0+`, and matching SHA-256 (`a0adc538564da9326ac98a1f42e7bbf7db6f42d12cc638f18f97dec0277c0d64`) inside **Release details**, directly above **Connected browser extensions**.
   - **Live Auto-Update check (`v1.0.0` / `v1.0.1 -> v1.0.2`):** In a regular Firefox Release profile with Companion `v1.0.0` or `v1.0.1` installed, open `about:addons` -> gear menu -> **Check for Updates** and confirm Firefox discovers and upgrades seamlessly to **`v1.0.2`** via `updates.json`.
   - **Direct HTTPS Install check:** In a clean regular Firefox Release profile, click **Install for Firefox** (`href="/downloads/extensions/lunvex-mail-companion-firefox-v1.0.2.xpi"`, without `download`) and confirm Firefox triggers its native add-on installation prompt over HTTPS instead of only saving a file; also confirm **Download XPI** works as manual fallback.
   - Verify Companion `v1.0.2` popup at `125%` / `150%` EN & RU (Dark and Light themes): non-truncated header, clickable gear button, full domain strings in stacked selectors, themed scrollbars, and immediate reconnect sync across repeated revoke -> reconnect cycles.
4. Verify Chromium manual ZIP download (`Download Chromium ZIP`, SHA-256 `84b0619d16aeaae19ec3749223c78fbd9401ea229ef4cc91d8192a32848c062a`), unpacked load/reload in `chrome://extensions`, and PAT creation + `Authorization: Bearer` check.
5. Verify **Administration -> Users -> Security & sessions** displays a fixed header, 3 tabs (*Password*, *Active sessions*, *Devices & API tokens*), internally scrolling body, fixed *Close* footer, wiped password inputs on tab switches, and immediate counter refresh.

---

## 9. Safe Rollback (`v1.4.0-rc.3` -> `v1.4.0-rc.2` / `v1.4.0-rc.1` or `v1.3.0`)

Because migration `007` adds only the isolated `api_*` tables without changing any schema between `v1.4.0-rc.1`, `v1.4.0-rc.2`, and `v1.4.0-rc.3`, rolling back to `v1.4.0-rc.2` / `v1.4.0-rc.1` (zero DB change) or back to `v1.3.0` is fully non-destructive for all users, domains, collections, addresses, and messages:

```bash
sudo systemctl stop postfix lunvex-queue-probe.timer lunvex-collector.timer lunvex-backup-worker.timer lunvex-cleanup.timer php8.5-fpm
# Target v1.4.0-rc.2 (or v1.4.0-rc.1 / v1.3.0)
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.2 /opt/lunvex-mail/app
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/quota-reconcile.php --json
sudo systemctl start php8.5-fpm postfix
sudo systemctl reload nginx
sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
```

> **Note on already-updated Companion `v1.0.2` browsers during rollback:** Browser Firefox profiles that already auto-updated to Companion `v1.0.2` stay compatible with `/api/v1/*` on `v1.4.0-rc.2` and `v1.4.0-rc.1` (no breaking API contract changes); rolling back the web release only rolls back web UI polish and reverts `/downloads/extensions/` to the prior Companion version.
