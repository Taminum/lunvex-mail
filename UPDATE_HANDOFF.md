# Lunvex Mail `v1.1.0` — VPS Upgrade & Rollback Handoff (`v1.1.0-rc.4` / `rc.3` / `rc.2` / `v1.0.0` -> `v1.1.0`)

This handoff guides an existing **`v1.1.0-rc.4`** (or earlier `rc.3` / `rc.2` / `v1.0.0`) production VPS installation through upgrading cleanly to the stable **`v1.1.0`** release, which builds upon the production-accepted `rc.4` baseline with MariaDB `11.8.6` `ER_CHECKREAD (1020)` concurrent SMTP delivery retry hardening.

> **Do NOT deploy `v1.1.0-rc.1`**. **`v1.1.0`** requires **NO database schema changes** relative to `rc.2`/`rc.3`/`rc.4` (migrations stay at `001..004`, so no temporary `lunvex_app` DDL grants are needed when upgrading from `rc.2`–`rc.4`). Existing `system_policies` backup JSON preserves all settings seamlessly (`localKeepManualFull = 3`, `remoteKeepManualFull = 10`, `localKeepManualEssential = 1`, `remoteKeepManualEssential = 3`).
>
> *(If upgrading directly from `v1.0.0`, apply migrations `002..004` under temporary `lunvex_app` DDL grants, `REVOKE` DDL afterwards, and issue `lunvex_ingest` grants per `v1.1.0-rc.3` Section 4.3 / [docs/deployment.md](docs/deployment.md).)*

---

## 1. Mandatory Pre-Upgrade Snapshot

Verify the active release symlink and create a pre-upgrade backup under `lunvex-backup`:

```bash
readlink -f /opt/lunvex-mail/app

sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/backup.php --mode=full \
  --output=/var/backups/lunvex-mail/local/pre-v110-$(date -u +%Y%m%d-%H%M%S)
```

---

## 2. Maintenance Window: Pause Writers Before Switching Code

Stop incoming delivery, cleanup, backup worker, collector, queue-probe, and PHP-FPM cleanly during symlink cutover (wait for any active `lunvex-backup-worker.service` run to finish):

```bash
sudo systemctl stop postfix
sudo systemctl stop lunvex-cleanup.timer lunvex-cleanup.service
sudo systemctl stop lunvex-backup-worker.timer lunvex-backup-worker.service 2>/dev/null || true
sudo systemctl stop lunvex-collector.timer lunvex-collector.service 2>/dev/null || true
sudo systemctl stop lunvex-queue-probe.timer lunvex-queue-probe.service 2>/dev/null || true
sudo systemctl stop php8.3-fpm   # or php8.5-fpm if using PHP 8.5
```

---

## 3. Unpack `v1.1.0` & Verify Dependencies

```bash
sha256sum -c lunvex-mail-v1.1.0.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.1.0.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.1.0
sudo composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.1.0
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.1.0 /opt/lunvex-mail/releases/lunvex-mail-v1.1.0/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.1.0/public
```

Ensure `rclone.conf` and `/var/backups/lunvex-mail` POSIX isolation stays intact (`0700`/`0600` `lunvex-backup:lunvex-backup` for `/etc/lunvex-mail/rclone`, `2750 lunvex-backup:lunvex` for `/var/backups/lunvex-mail` and `local/`, `0700 lunvex-backup:lunvex-backup` for `staging/`).

---

## 4. Switch Symlink, Check Migrations & Mandatory Retention Dry-Run Preview

```bash
# 1. Switch release symlink
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.1.0 /opt/lunvex-mail/app

# 2. Confirm DB migrations & storage POSIX permissions (rc.2..rc.4 -> v1.1.0 expects appliedMigrations: [])
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/storage-permissions.php --check --group=lunvex --json

# 3. Verify preflight checks cleanly before resuming services
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest --json
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-worker --json
```

### Retention Dry-Run Inspection (Safe Gate Before Resuming `lunvex-backup-worker.timer`)

**BEFORE starting `lunvex-backup-worker.timer`**, inspect the retention plan across **Local** and **Cloud** (`rclone`):

```bash
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/worker.php --retention-dry-run
```

---

## 5. Sync Hardened Systemd Units & Resume Services

When upgrading from `rc.3` (or ensuring units match `v1.1.0`), sync the systemd definitions (`lunvex-collector.{service,timer}`, `lunvex-queue-probe.{service,timer}`, `lunvex-cleanup.*`, `lunvex-backup-worker.*`), reload systemd, and bring services back online:

```bash
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-cleanup.* /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-backup-worker.* /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-collector.* /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-queue-probe.* /etc/systemd/system/

sudo systemctl daemon-reload
sudo php-fpm8.3 -t && sudo nginx -t   # use php-fpm8.5 -t if using PHP 8.5
sudo systemctl start php8.3-fpm
sudo systemctl reload nginx
sudo systemctl start postfix
sudo postqueue -f

sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
sudo systemctl start lunvex-queue-probe.service
sudo systemctl start lunvex-collector.service
```

---

## 6. Post-Upgrade Verification Checklist (`v1.1.0`)

1. Hard-reload web UI (`Ctrl+Shift+R`) -> confirm `v1.1.0` and Service Worker `lunvex-shell-v1.1.0`.
2. Confirm `MariaDB` CRUD-only privileges (`SHOW GRANTS FOR 'lunvex_app'@'127.0.0.1'`), `storage-permissions.php --check --group=lunvex`, and active timers (`nginx`, `php*-fpm`, `mariadb`, `postfix`, `lunvex-queue-probe.timer`, `lunvex-collector.timer`, `lunvex-backup-worker.timer`, `lunvex-cleanup.timer`).
3. Confirm **Administration -> Overview / System / Backups**: active telemetry, `Pending dry-run` -> `Verified` restore preview flow, and clean concurrent mail delivery.

---

## 7. Safe Rollback (`v1.1.0` -> `v1.1.0-rc.4`)

Schema `001..004` is unchanged; rolling back to `v1.1.0-rc.4` preserves all data cleanly:

```bash
sudo systemctl stop postfix lunvex-queue-probe.timer lunvex-collector.timer lunvex-backup-worker.timer lunvex-cleanup.timer php8.3-fpm
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.4 /opt/lunvex-mail/app
sudo systemctl start php8.3-fpm postfix
sudo systemctl reload nginx
sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
```
