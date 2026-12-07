# Lunvex Mail `v1.2.0` — VPS Upgrade & Rollback Handoff (`v1.2.0-rc.1` / `v1.1.0` -> `v1.2.0`)

This handoff guides an existing **`v1.2.0-rc.1`** or **`v1.1.0`** production VPS installation through upgrading cleanly to the stable **`v1.2.0` (`Design & Identity`)** release.

> **Schema & Grants Summary:**
> - **Upgrading from `v1.2.0-rc.1` -> `v1.2.0`:** Schema `001..005` is unchanged (`appliedMigrations: []`). Temporary `lunvex_app` DDL grants are **NOT** required; existing collections, UI layout preferences, and `manifestVersion = 4` backups remain intact.
> - **Upgrading from `v1.1.0` -> `v1.2.0`:** Applies non-destructive additive migration **`005_v120_collections_and_ui_prefs.sql`** (`address_collections` table + nullable `mail_addresses.collection_id`) and moves backups to **`manifestVersion = 4`**. Grant temporary DDL privileges on `lunvex_app` **strictly for `bin/migrate.php` and REVOKE them immediately afterwards**. Pre-existing addresses default safely to `Uncategorized` (`NULL`); existing owner preferences (`theme`, `locale`, `uiScale`, `density`, `readerWidth`, `defaultTtl`) are preserved; older `v3`/`v2` archives become legacy/incomplete for `address_collections` (blocked from `--wipe` without `--allow-incomplete`).

---

## 1. Mandatory Pre-Upgrade Snapshot

Verify the active release symlink and create a pre-upgrade backup under `lunvex-backup`:

```bash
readlink -f /opt/lunvex-mail/app

sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/backup.php --mode=full \
  --output=/var/backups/lunvex-mail/local/pre-v120-stable-$(date -u +%Y%m%d-%H%M%S)
```

---

## 2. Maintenance Window: Pause Writers Before Switching Code

Stop incoming delivery, cleanup, backup worker, collector, queue-probe, and PHP-FPM cleanly during cutover (wait for any active `lunvex-backup-worker.service` run to finish):

```bash
sudo systemctl stop postfix
sudo systemctl stop lunvex-cleanup.timer lunvex-cleanup.service
sudo systemctl stop lunvex-backup-worker.timer lunvex-backup-worker.service 2>/dev/null || true
sudo systemctl stop lunvex-collector.timer lunvex-collector.service 2>/dev/null || true
sudo systemctl stop lunvex-queue-probe.timer lunvex-queue-probe.service 2>/dev/null || true
sudo systemctl stop php8.5-fpm   # or php8.3-fpm if running PHP 8.3
```

---

## 3. Unpack `v1.2.0` & Verify Dependencies

```bash
sha256sum -c lunvex-mail-v1.2.0.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.2.0.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.2.0
sudo composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.2.0
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.2.0 /opt/lunvex-mail/releases/lunvex-mail-v1.2.0/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.2.0/public
```

Ensure `rclone.conf` and `/var/backups/lunvex-mail` POSIX isolation stays intact (`0700`/`0600` `lunvex-backup:lunvex-backup` for `/etc/lunvex-mail/rclone`, `2750 lunvex-backup:lunvex` for `/var/backups/lunvex-mail` and `local/`, `0700 lunvex-backup:lunvex-backup` for `staging/`). No `.env` edits or `lunvex_ingest`/`lunvex_postfix` grant changes are required relative to `v1.1.0` or `v1.2.0-rc.1`.

---

## 4. Switch Symlink, Run Migrations & Verify Preflight

### Option A — Upgrading from `v1.2.0-rc.1` (No Schema Changes)

```bash
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.2.0 /opt/lunvex-mail/app

# Expect appliedMigrations: []
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
```

### Option B — Upgrading Directly from `v1.1.0` (Applies Migration `005`)

```bash
# 1. Grant temporary DDL for migration 005
sudo mariadb -e "GRANT CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW ON lunvex_mail.* TO 'lunvex_app'@'127.0.0.1'; FLUSH PRIVILEGES;"

# 2. Switch release symlink and apply migration 005
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.2.0 /opt/lunvex-mail/app
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php

# 3. IMMEDIATELY revoke temporary DDL privileges (keep only SELECT, INSERT, UPDATE, DELETE)
sudo mariadb -e "REVOKE CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW ON lunvex_mail.* FROM 'lunvex_app'@'127.0.0.1'; FLUSH PRIVILEGES;"
sudo mariadb -e "SHOW GRANTS FOR 'lunvex_app'@'127.0.0.1';"
```

### Common Storage, Preflight & Retention Dry-Run Gate

```bash
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/storage-permissions.php --check --group=lunvex --json

sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest --json
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-worker --json

# Dry-run backup retention inspection prior to starting worker timer
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/worker.php --retention-dry-run
```

---

## 5. Resume Services & Refresh Baseline Manifest v4 Backup

```bash
sudo php-fpm8.5 -t && sudo nginx -t   # use php-fpm8.3 -t if running PHP 8.3
sudo systemctl start php8.5-fpm
sudo systemctl reload nginx
sudo systemctl start postfix
sudo postqueue -f

sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
sudo systemctl start lunvex-queue-probe.service
sudo systemctl start lunvex-collector.service

# Create a fresh manifest v4 full backup after cutover
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/worker.php --run-now --mode=full
```

---

## 6. Post-Upgrade Acceptance Checklist (`v1.2.0`)

1. Hard-reload web UI (`Ctrl+Shift+R`) -> verify `v1.2.0`, Service Worker **`lunvex-shell-v1.2.0`**, Carbon Industrial `#0C0D0E`/`#C4E86B` UI, and preserved preferences.
2. Verify external SMTP delivery, inline OTP copy, closed-by-default resizable reader, collections behavior, `Addresses` / `Settings` / `Administration` tabs, Backup v4 `Restore / Preview`, and active telemetry.
3. Confirm CRUD-only MariaDB privileges (`SHOW GRANTS FOR 'lunvex_app'@'127.0.0.1'`) and `posixIsolated: true` on `rclone.conf`.

---

## 7. Non-Destructive Rollback (`v1.2.0` -> `v1.2.0-rc.1` or `v1.1.0`)

Schema `005` is additive and rollback-compatible (`v1.1.0` ignores `address_collections` and `collection_id` cleanly without dropping data):

```bash
sudo systemctl stop postfix lunvex-queue-probe.timer lunvex-collector.timer lunvex-backup-worker.timer lunvex-cleanup.timer php8.5-fpm
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.2.0-rc.1 /opt/lunvex-mail/app   # or lunvex-mail-v1.1.0
sudo systemctl start php8.5-fpm postfix
sudo systemctl reload nginx
sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
```
