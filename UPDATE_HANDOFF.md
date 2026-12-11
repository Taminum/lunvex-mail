# Lunvex Mail `v1.4.0` Stable — Production Upgrade & Rollback Handoff (`v1.4.0-rc.3` / `v1.3.0` -> `v1.4.0`)

This handoff guides promoting the active production host from **`v1.4.0-rc.3`** -> **`v1.4.0` Stable** (zero-DDL fast path, completing the actual production path **`v1.4.0-rc.1` -> `v1.4.0-rc.3` -> `v1.4.0`**) or upgrading an earlier **`v1.3.0`** / **`v1.4.0-rc.2`** host cleanly.

> **Schema, Nginx & Security Summary (`v1.4.0` Stable):**
> - **Migration `007_v140_browser_integration.sql` (unchanged since `v1.4.0-rc.1`):** Applies 5 normalized integration tables (`api_pairing_flows`, `api_devices`, `api_tokens`, `api_idempotency_keys`, `api_rate_limits`) without modifying existing `v1.3.0` tables/views. **Upgrading from `v1.4.0-rc.1` / `v1.4.0-rc.2` / `v1.4.0-rc.3` -> `v1.4.0` introduces zero DB DDL (`appliedMigrations: []`)** and needs no temporary DDL `GRANT`s; all active users, domains, addresses, messages, collections, settings, PATs, and paired Companion devices remain intact.
> - **Temporary DDL Privileges (only when coming from `v1.3.0`):** Grant `CREATE, ALTER, INDEX, REFERENCES` on `lunvex_mail.*` to `lunvex_app` strictly during `bin/migrate.php` and **REVOKE immediately afterwards** (`SHOW GRANTS` must confirm CRUD-only `SELECT, INSERT, UPDATE, DELETE` runtime access). Do **not** alter `lunvex_app` grants when coming from `v1.4.0-rc.*`.
> - **Ingest & Postfix Roles Unchanged:** `lunvex_ingest` and `lunvex_postfix` require **no new grants** and **no Postfix config changes**.
> - **Nginx `/downloads/extensions/` Location (already active on `v1.4.0-rc.1`/`rc.3` VPS):** Ensure the read-only `location ^~ /downloads/extensions/` block from [deploy/nginx/lunvex-mail.conf.template](deploy/nginx/lunvex-mail.conf.template) is present before `location = /` (`autoindex off`, MIME `application/x-xpinstall xpi`, `application/zip zip`, `application/json json`, `X-Content-Type-Options "nosniff" always`, `Cache-Control "no-cache"`, `try_files $uri =404`, and zero `Content-Disposition: attachment` on `.xpi` responses).
> - **Backup Manifest `v5` Safety:** Integration tables (`api_*`) remain excluded from backups (`EXCLUDED_TABLES_POLICY`) and wiped on restore alongside an `owner_auth_epoch_*` increment.
> - **Companion `v1.0.2` Artifacts Preserved Identically:** `lunvex-mail-v1.4.0.tar.gz` bundles the exact unchanged **Companion `v1.0.2`** deliverables already verified in production (`lunvex-mail-companion-firefox-v1.0.2.xpi` `42973` B SHA-256 `a0adc538564da9326ac98a1f42e7bbf7db6f42d12cc638f18f97dec0277c0d64`, `firefox.xpi`, preserved `v1.0.1.xpi` & `v1.0.0.xpi`, `lunvex-mail-companion-chromium.zip` `32155` B SHA-256 `84b0619d16aeaae19ec3749223c78fbd9401ea229ef4cc91d8192a32848c062a`, `catalog.json`, and 3-entry `updates.json`).

---

## 1. Mandatory Pre-Upgrade Snapshot

Verify the active release symlink (`/opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.3` on production) and create a pre-upgrade full backup under `lunvex-backup`:

```bash
readlink -f /opt/lunvex-mail/app

PRE_DIR="/var/backups/lunvex-mail/local/pre-v140-stable-$(date -u +%Y%m%d-%H%M%S)"
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/backup.php --mode=full --output="$PRE_DIR"

sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/restore.php --from="$PRE_DIR" --dry-run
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

## 3. Unpack `v1.4.0` & Verify Dependencies / Permissions

```bash
sha256sum -c lunvex-mail-v1.4.0.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.4.0.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.4.0
sudo COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.4.0
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.4.0 /opt/lunvex-mail/releases/lunvex-mail-v1.4.0/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.4.0/public
```

Verify extension deliverables exist and are world-readable under `public/downloads/extensions/`:

```bash
ls -la /opt/lunvex-mail/releases/lunvex-mail-v1.4.0/public/downloads/extensions/
# Expected (7 files, identical to v1.4.0-rc.3):
#   catalog.json
#   updates.json
#   lunvex-mail-companion-firefox-v1.0.2.xpi
#   lunvex-mail-companion-firefox-v1.0.1.xpi
#   lunvex-mail-companion-firefox-v1.0.0.xpi
#   lunvex-mail-companion-firefox.xpi
#   lunvex-mail-companion-chromium.zip
```

Keep existing `/opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.3` (rollback target), `/etc/lunvex-mail/rclone` (`0700`/`0600` `lunvex-backup:lunvex-backup`), and `/var/backups/lunvex-mail` (`2750` `lunvex-backup:lunvex`) untouched.

---

## 4. Switch Symlink & Verify Zero Pending Migrations (`v1.4.0-rc.3` -> `v1.4.0`)

- **Fast-path (`v1.4.0-rc.1` / `v1.4.0-rc.2` / `v1.4.0-rc.3` -> `v1.4.0`, `007` already applied):** zero DB DDL required; switch the symlink and run `bin/migrate.php` under unchanged CRUD-only `lunvex_app` (`appliedMigrations: []`).
- **Only if upgrading directly from `v1.3.0`:** grant temporary DDL (`CREATE, ALTER, INDEX, REFERENCES`) strictly for migration `007` and revoke immediately afterward:

```bash
# 1. ONLY when coming from v1.3.0 (SKIP when coming from v1.4.0-rc.1 / rc.2 / rc.3):
# sudo mariadb -e "GRANT CREATE, ALTER, INDEX, REFERENCES ON lunvex_mail.* TO 'lunvex_app'@'127.0.0.1'; FLUSH PRIVILEGES;"

# 2. Switch release symlink and verify zero pending migrations
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.4.0 /opt/lunvex-mail/app
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php

# 3. Confirm lunvex_app runtime grants stay strictly CRUD-only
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

## 8. Post-Upgrade Live HTTPS Smoke Checklist (`v1.4.0` Stable)

1. Hard-reload web UI (`Ctrl+Shift+R`) -> verify UI reports **`v1.4.0`**, Service Worker cache **`lunvex-shell-v1.4.0`**, and all existing Owner/User mailboxes, domains, collections, addresses, messages, PATs, and Companion devices remain intact.
2. Open **Settings -> Browser integration** (`#settings/integration`): confirm **Firefox (Primary)** still serves **Companion `v1.0.2`** (`Signed XPI (AMO Unlisted)`, `Firefox 140.0+`, SHA-256 `a0adc538564da9326ac98a1f42e7bbf7db6f42d12cc638f18f97dec0277c0d64`) and **Chromium ZIP** serves `84b0619d16aeaae19ec3749223c78fbd9401ea229ef4cc91d8192a32848c062a`, with already-paired Companion `v1.0.2` profiles syncing without re-pairing.
3. Verify `/sw.js` serves `lunvex-shell-v1.4.0` and run a quick `curl -fsSI https://temp.lunvex.uk/downloads/extensions/lunvex-mail-companion-firefox-v1.0.2.xpi` confirming `application/x-xpinstall` and zero `Content-Disposition: attachment`.

---

## 9. Safe Rollback (`v1.4.0` -> `v1.4.0-rc.3` / `v1.4.0-rc.1` or `v1.3.0`)

Because migration `007` adds only the isolated `api_*` tables without changing any schema between `v1.4.0-rc.1`, `v1.4.0-rc.2`, `v1.4.0-rc.3`, and `v1.4.0` Stable, rolling back to `v1.4.0-rc.3` (zero DB or extension change) or earlier `v1.4.0-rc.1` / `v1.3.0` is fully non-destructive for all users, domains, collections, addresses, and messages:

```bash
sudo systemctl stop postfix lunvex-queue-probe.timer lunvex-collector.timer lunvex-backup-worker.timer lunvex-cleanup.timer php8.5-fpm
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.4.0-rc.3 /opt/lunvex-mail/app
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/quota-reconcile.php --json
sudo systemctl start php8.5-fpm postfix
sudo systemctl reload nginx
sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
```

> **Compatibility note:** Between `v1.4.0-rc.3` and `v1.4.0` Stable there are zero API contract, schema, UI layout, or Companion `v1.0.2` binary differences; paired browsers stay seamlessly connected across forward promotion and rollback.
