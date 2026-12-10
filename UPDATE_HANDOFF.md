# Lunvex Mail `v1.4.0-rc.1` — VPS Upgrade & Rollback Handoff (`v1.3.0` -> `v1.4.0-rc.1`)

This handoff guides an existing **`v1.3.0`** (`Domains & Users`) production VPS installation through upgrading cleanly to **`v1.4.0-rc.1` (`Browser Integration`)**.

> **Schema, Nginx & Security Summary (`v1.4.0-rc.1`):**
> - **Migration `007_v140_browser_integration.sql`:** Adds 5 normalized integration tables (`api_pairing_flows`, `api_devices`, `api_tokens`, `api_idempotency_keys`, `api_rate_limits`). **Does not modify any existing `v1.3.0` tables, columns, or views.**
> - **Temporary DDL Privileges:** Grant `CREATE, ALTER, INDEX, REFERENCES` on `lunvex_mail.*` to `lunvex_app` strictly during `bin/migrate.php` and **REVOKE immediately afterwards** (`SHOW GRANTS` must confirm CRUD-only `SELECT, INSERT, UPDATE, DELETE` runtime access).
> - **Ingest & Postfix Roles Unchanged:** `lunvex_ingest` and `lunvex_postfix` require **no new grants** and **no Postfix config changes** for `v1.4.0-rc.1`.
> - **Nginx `/downloads/extensions/` Location:** Add the read-only `location ^~ /downloads/extensions/` block from [deploy/nginx/lunvex-mail.conf.template](deploy/nginx/lunvex-mail.conf.template) before `location = /` (`autoindex off`, MIME `application/x-xpinstall xpi`, `application/zip zip`, `application/json json`, `X-Content-Type-Options "nosniff" always`, `Cache-Control "no-cache"`, `try_files $uri =404`).
> - **Backup Manifest `v5` Safety:** Integration tables (`api_*`) are intentionally excluded from backups (`EXCLUDED_TABLES_POLICY`) and wiped on restore alongside an `owner_auth_epoch_*` increment so old external tokens never survive across restores.
> - **Extension Downloads Bundled Inside Tarball:** `lunvex-mail-v1.4.0-rc.1.tar.gz` ships pre-built `public/downloads/extensions/lunvex-mail-companion-firefox.xpi` (AMO unlisted-signed), `lunvex-mail-companion-chromium.zip`, `catalog.json`, and `updates.json`. No Node.js runtime or Mozilla AMO secret is ever needed on the VPS.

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

## 3. Unpack `v1.4.0-rc.1` & Verify Dependencies / Permissions

```bash
sha256sum -c lunvex-mail-v1.4.0-rc.1.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.4.0-rc.1.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.1
sudo composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.1
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.1 /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.1/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.1/public
```

Verify extension deliverables exist and are world-readable under `public/downloads/extensions/`:

```bash
ls -la /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.1/public/downloads/extensions/
# Expected:
#   catalog.json
#   updates.json
#   lunvex-mail-companion-firefox.xpi
#   lunvex-mail-companion-chromium.zip
```

Keep existing `/etc/lunvex-mail/rclone` (`0700`/`0600` `lunvex-backup:lunvex-backup`) and `/var/backups/lunvex-mail` (`2750` `lunvex-backup:lunvex`) untouched.

---

## 4. Switch Symlink, Run Migration `007`, and Revoke Temporary DDL

```bash
# 1. Grant temporary DDL for migration 007
sudo mariadb -e "GRANT CREATE, ALTER, INDEX, REFERENCES ON lunvex_mail.* TO 'lunvex_app'@'127.0.0.1'; FLUSH PRIVILEGES;"

# 2. Switch release symlink and apply migration 007_v140_browser_integration
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.1 /opt/lunvex-mail/app
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php

# 3. IMMEDIATELY revoke temporary DDL privileges (keep CRUD only)
sudo mariadb -e "REVOKE CREATE, ALTER, INDEX, REFERENCES ON lunvex_mail.* FROM 'lunvex_app'@'127.0.0.1'; FLUSH PRIVILEGES;"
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

# Smoke-check read-only extension distribution headers
curl -fsSI https://temp.lunvex.uk/downloads/extensions/lunvex-mail-companion-firefox.xpi
curl -fsSI https://temp.lunvex.uk/downloads/extensions/catalog.json
curl -o /dev/null -s -w "%{http_code}\n" https://temp.lunvex.uk/downloads/extensions/        # expect 404
curl -o /dev/null -s -w "%{http_code}\n" https://temp.lunvex.uk/downloads/extensions/test.php  # expect 404
```

---

## 8. Post-Upgrade Acceptance Checklist (`v1.4.0-rc.1`)

1. Hard-reload web UI (`Ctrl+Shift+R`) -> verify `v1.4.0-rc.1`, Service Worker **`lunvex-shell-v1.4.0-rc.1`**, and preserved existing Owner/User mailboxes, domains, collections, and messages.
2. Open **Settings -> Browser extensions**:
   - Confirm **Firefox (Primary)** shows **`Signed XPI (AMO Unlisted)`** with matching SHA-256 (`a6d7695f604c46f34ac68a7b4cc2d65f48bcb9767997ff2bfff3b593556943a7`).
   - Install **Lunvex Mail Companion** directly in Firefox Release (`128+`) from **Install for Firefox** (`/downloads/extensions/lunvex-mail-companion-firefox.xpi`).
   - Click **Connect extension**, approve on `#pair?code=...`, verify address creation/copy, OTP copy without altering unread state, desktop notification (optional toggle), and right-click context fill on a login/signup email input.
3. Verify Chromium manual ZIP download (`Download Chromium ZIP`, SHA-256 `bf2dc79025073ad289341ca961a1054d4bde2e87d5cb4386ee23ba3be78abd2d`), unpacked load in `chrome://extensions`, and PAT creation + `Authorization: Bearer` check.
4. Verify **API & connected devices** (revoke device / PAT) and **Administration -> Users -> Reset password / Security -> Revoke devices & tokens**.

---

## 9. Safe Rollback (`v1.4.0-rc.1` -> `v1.3.0`)

Because migration `007` adds only the isolated `api_*` tables without altering any `v1.3.0` table, rolling back from `v1.4.0-rc.1` back to `v1.3.0` is fully non-destructive for all users, domains, collections, addresses, and messages (only browser companion pairing/PAT functionality stops):

```bash
sudo systemctl stop postfix lunvex-queue-probe.timer lunvex-collector.timer lunvex-backup-worker.timer lunvex-cleanup.timer php8.5-fpm
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.3.0 /opt/lunvex-mail/app
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/quota-reconcile.php --json
sudo systemctl start php8.5-fpm postfix
sudo systemctl reload nginx
sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
```
