# Lunvex Mail `v1.2.0-rc.1` — VPS Upgrade & Rollback Handoff (`v1.1.0` -> `v1.2.0-rc.1`)

This handoff guides an existing **`v1.1.0`** (or `v1.1.0-rc.4`) production VPS installation through upgrading cleanly to **`v1.2.0-rc.1` (`Design & Identity` — Relay Flow 11 + Carbon Industrial + Address Collections)**.

> **Important Schema & Backup Note:** `v1.2.0-rc.1` introduces non-destructive additive migration **`005_v120_collections_and_ui_prefs.sql`** (`address_collections` table + nullable `mail_addresses.collection_id`) and upgrades backup bundles to **`manifestVersion = 4`**. Temporary DDL grants on `lunvex_app` are required **only during `bin/migrate.php`** and **MUST be revoked immediately afterwards**. Pre-`v1.2.0` addresses default safely to `Uncategorized` (`NULL`), existing owner preferences (`theme`, `locale`, `uiScale`, `density`, `readerWidth`, `defaultTtl`) remain intact, and older `v3`/`v2` backup archives are marked legacy/incomplete for `address_collections` (blocked from `--wipe` without `--allow-incomplete`).

---

## 1. Mandatory Pre-Upgrade Snapshot

Verify the active release symlink and create a pre-upgrade `v1.1.0` backup under `lunvex-backup`:

```bash
readlink -f /opt/lunvex-mail/app

sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/backup.php --mode=full \
  --output=/var/backups/lunvex-mail/local/pre-v120-$(date -u +%Y%m%d-%H%M%S)
```

---

## 2. Maintenance Window: Pause Writers Before Switching Code

Stop incoming delivery, cleanup, backup worker, collector, queue-probe, and PHP-FPM cleanly before granting temporary DDL and switching symlinks (wait for any active `lunvex-backup-worker.service` run to finish):

```bash
sudo systemctl stop postfix
sudo systemctl stop lunvex-cleanup.timer lunvex-cleanup.service
sudo systemctl stop lunvex-backup-worker.timer lunvex-backup-worker.service 2>/dev/null || true
sudo systemctl stop lunvex-collector.timer lunvex-collector.service 2>/dev/null || true
sudo systemctl stop lunvex-queue-probe.timer lunvex-queue-probe.service 2>/dev/null || true
sudo systemctl stop php8.5-fpm   # or php8.3-fpm if running PHP 8.3
```

---

## 3. Unpack `v1.2.0-rc.1` & Verify Dependencies

```bash
sha256sum -c lunvex-mail-v1.2.0-rc.1.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.2.0-rc.1.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.2.0-rc.1
sudo composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.2.0-rc.1
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.2.0-rc.1 /opt/lunvex-mail/releases/lunvex-mail-v1.2.0-rc.1/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.2.0-rc.1/public
```

Ensure `rclone.conf` and `/var/backups/lunvex-mail` POSIX isolation stays intact (`0700`/`0600` `lunvex-backup:lunvex-backup` for `/etc/lunvex-mail/rclone`, `2750 lunvex-backup:lunvex` for `/var/backups/lunvex-mail` and `local/`, `0700 lunvex-backup:lunvex-backup` for `staging/`). No `.env` edits or `lunvex_ingest`/`lunvex_postfix` grant changes are required relative to `v1.1.0`.

---

## 4. Temporary DDL Grants, Switch Symlink, Migrate (`005`) & Revoke DDL

Grant temporary DDL privileges to `lunvex_app` for `005_v120_collections_and_ui_prefs.sql`, switch `/opt/lunvex-mail/app`, apply migrations, and **immediately revoke** DDL privileges:

```bash
# 1. Grant temporary DDL for migration 005
sudo mariadb -e "GRANT CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW ON lunvex_mail.* TO 'lunvex_app'@'127.0.0.1'; FLUSH PRIVILEGES;"

# 2. Switch release symlink
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.2.0-rc.1 /opt/lunvex-mail/app

# 3. Run migration (expects appliedMigrations: ["005_v120_collections_and_ui_prefs"])
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php

# 4. IMMEDIATELY revoke temporary DDL privileges (keep only SELECT, INSERT, UPDATE, DELETE)
sudo mariadb -e "REVOKE CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW ON lunvex_mail.* FROM 'lunvex_app'@'127.0.0.1'; FLUSH PRIVILEGES;"
sudo mariadb -e "SHOW GRANTS FOR 'lunvex_app'@'127.0.0.1';"
```

Verify permissions and preflight checks cleanly before resuming services:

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

# Recommended: create a fresh manifest v4 full backup covering address_collections
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/worker.php --run-now --mode=full
```

---

## 6. Post-Upgrade Acceptance Checklist (`v1.2.0-rc.1`)

1. Hard-reload web UI (`Ctrl+Shift+R`) -> verify Carbon Industrial `#0C0D0E`/`#C4E86B` UI, `v1.2.0-rc.1`, Service Worker **`lunvex-shell-v1.2.0-rc.1`**, and preserved pre-upgrade theme/locale/scale/mail.
2. Confirm existing `v1.1.0` addresses appear safely under `Uncategorized` (`NULL`) while `Personal`, `Temporary`, and `Work` seed once on first sign-in and never respawn if deleted.
3. Verify external live email delivery (`Postfix :25` + `Rspamd` if enabled), inline OTP copy without marking read, reader closed-by-default & resizable splitters persisting across reloads, `Addresses` / `Settings` / all 8 `Administration` tabs, `Restore / Preview` & dry-run rotation, and `lunvex-collector` / `lunvex-queue-probe` telemetry.
4. Confirm CRUD-only MariaDB privileges (`SHOW GRANTS FOR 'lunvex_app'@'127.0.0.1'`) and `posixIsolated: true` on `rclone.conf`.

---

## 7. Non-Destructive Rollback (`v1.2.0-rc.1` -> `v1.1.0`)

Migration `005` is additive and rollback-compatible: `v1.1.0` continues reading `mail_addresses` normally while leaving `address_collections` and `mail_addresses.collection_id` intact on disk without dropping data (no `DROP TABLE` or `DROP COLUMN` needed):

```bash
sudo systemctl stop postfix lunvex-queue-probe.timer lunvex-collector.timer lunvex-backup-worker.timer lunvex-cleanup.timer php8.5-fpm
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.1.0 /opt/lunvex-mail/app
sudo systemctl start php8.5-fpm postfix
sudo systemctl reload nginx
sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
```
