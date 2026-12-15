# Lunvex Mail `v1.4.2` — Upgrade & Rollback Guide

This guide covers upgrading both **Docker Compose deployments** (recommended default) and **native Ubuntu deployments** (`v1.4.0` / `v1.4.1` -> `v1.4.2`, or `v1.3.0` -> `v1.4.2`) cleanly with zero dropped mail and verified rollback.

## Docker Compose Upgrade (`v1.4.2+`)

1. Run an automated snapshot + pull + isolated `lunvex_migrator` migration + restart + health verification:
   ```bash
   lunvex-mail update --tag 1.4.2
   ```
   (Saves `.rollback-state`, creates a pre-update MariaDB snapshot in `<stack_dir>/pre-update-dumps/`, runs `migrate` under temporary DDL privileges with `EXIT` trap lock/revoke, restarts containers, and executes `lunvex-mail doctor`.)
2. To revert image tags/lockfiles if needed (note schema caveats if future migrations change tables):
   ```bash
   lunvex-mail rollback
   ```

---

## Native Linux Upgrade (`v1.4.1` -> `v1.4.2`)

> **Schema, Nginx & Extension Summary (`v1.4.2`):**
> - **Migration `007_v140_browser_integration.sql`:** Already applied on all `v1.4.0` / `v1.4.1` deployments (`appliedMigrations: []`). Only upgrades coming from `v1.3.0` need temporary DDL privileges to create the 5 additive `api_*` tables.
> - **Database Privileges (`v1.4.1` -> `v1.4.2`):** Zero DDL changes; keep `lunvex_app` strictly CRUD-only (`SELECT, INSERT, UPDATE, DELETE`) without granting DDL permissions.
> - **Ingest & Postfix Roles Unchanged:** `lunvex_ingest` and `lunvex_postfix` require no new grants and no native Postfix configuration changes (`bin/lmtp-ingest.php` is used by the Docker stack while native installs keep `bin/ingest.php` pipe).
> - **Nginx `/downloads/extensions/` Location:** Verify the read-only `location ^~ /downloads/extensions/` block from [deploy/nginx/lunvex-mail.conf.template](deploy/nginx/lunvex-mail.conf.template) is present (`autoindex off`, `application/x-xpinstall xpi`, `application/zip zip`, `application/json json`, `X-Content-Type-Options "nosniff" always`, `Cache-Control "no-cache"`, `try_files $uri =404`, and zero `Content-Disposition: attachment` on `.xpi`).
> - **Public Archive vs. Self-Built Companion Artifacts:** The public `lunvex-mail-v1.4.2.tar.gz` release archive ships clean server + extension source code without prebuilt `.xpi`/`.zip` binaries. After unpacking `v1.4.2`, copy your existing/newly built `public/downloads/extensions/*` artifacts (`.xpi`, `.zip`, `catalog.json`, `updates.json`) into the new release's `public/downloads/extensions/` directory if you distribute Companion from your server.

---

## 1. Mandatory Pre-Upgrade Full Backup

Verify your active release symlink and create a verified full snapshot under `lunvex-backup`:

```bash
readlink -f /opt/lunvex-mail/app

PRE_DIR="/var/backups/lunvex-mail/local/pre-v141-$(date -u +%Y%m%d-%H%M%S)"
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

## 3. Unpack `v1.4.1`, Install Dependencies & Carry Over Extension Deliverables

```bash
sha256sum -c lunvex-mail-v1.4.1.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.4.1.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.4.1
sudo COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

# Optional: if your existing deployment serves prebuilt Companion artifacts, carry them over
# or extract your instance-specific extension overlay into public/downloads/extensions/
if ls /opt/lunvex-mail/app/public/downloads/extensions/*.{xpi,zip,json} >/dev/null 2>&1; then
  sudo cp -a /opt/lunvex-mail/app/public/downloads/extensions/*.{xpi,zip,json} \
    /opt/lunvex-mail/releases/lunvex-mail-v1.4.1/public/downloads/extensions/ 2>/dev/null || true
fi

sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.4.1
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.4.1 /opt/lunvex-mail/releases/lunvex-mail-v1.4.1/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.4.1/public
```

Keep existing `/etc/lunvex-mail/rclone` (`0700`/`0600` `lunvex-backup:lunvex-backup`), `/etc/lunvex-mail/.env`, and `/var/backups/lunvex-mail` (`2750` `lunvex-backup:lunvex`) untouched.

---

## 4. Switch Symlink & Verify Migrations

- **Fast-path (`v1.4.0*` -> `v1.4.1`):** zero DB DDL required; run `bin/migrate.php` under CRUD-only `lunvex_app` (`appliedMigrations: []`).
- **Only when upgrading from `v1.3.0`:** grant temporary DDL (`CREATE, ALTER, INDEX, REFERENCES`) strictly during `bin/migrate.php` and `REVOKE` immediately afterward.

```bash
# Switch release symlink and verify migrations
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.4.1 /opt/lunvex-mail/app
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php

# Confirm lunvex_app runtime grants remain CRUD-only
sudo mariadb -e "SHOW GRANTS FOR 'lunvex_app'@'127.0.0.1';"
```

---

## 5. Storage, Quota Reconciliation & Preflight Checks

```bash
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/storage-permissions.php --check --group=lunvex --json

sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/quota-reconcile.php --json

sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest --json
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-worker --json
```

---

## 6. Resume Services & Verify Endpoints

```bash
sudo php-fpm8.5 -t && sudo nginx -t   # use php-fpm8.3 -t if running PHP 8.3
sudo systemctl start php8.5-fpm
sudo systemctl reload nginx
sudo systemctl start postfix
sudo postqueue -f

sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
sudo systemctl start lunvex-queue-probe.service lunvex-collector.service

# Smoke-check your instance (replace mail.example.com with your APP_URL host)
curl -fsSI https://mail.example.com/
curl -fsSS https://mail.example.com/sw.js | grep -F 'lunvex-shell-v1.4.2'
curl -o /dev/null -s -w "%{http_code}\n" https://mail.example.com/downloads/extensions/        # expect 404
curl -o /dev/null -s -w "%{http_code}\n" https://mail.example.com/downloads/extensions/test.php  # expect 404
```

---

## 7. Safe Rollback

Because `v1.4.0` and `v1.4.1` share the identical database schema (`007_v140_browser_integration.sql`), rolling back to the previous release directory preserves all accounts, domains, addresses, messages, PATs, and paired devices:

```bash
sudo systemctl stop postfix lunvex-queue-probe.timer lunvex-collector.timer lunvex-backup-worker.timer lunvex-cleanup.timer php8.5-fpm
sudo ln -sfn /opt/lunvex-mail/releases/<previous-release-dir> /opt/lunvex-mail/app
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/quota-reconcile.php --json
sudo systemctl start php8.5-fpm postfix
sudo systemctl reload nginx
sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
```
