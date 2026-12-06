# Lunvex Mail `v1.1.0-rc.4` — VPS Upgrade & Rollback Handoff (`v1.1.0-rc.3` -> `v1.1.0-rc.4`)

This handoff guides an existing **`v1.1.0-rc.3`** (or earlier `v1.1.0-rc.2` / `v1.0.0`) production VPS installation through upgrading cleanly to **`v1.1.0-rc.4`**, which closes Issues `#1`, `#2`, and `#3` prior to final `v1.1.0` promotion.

> **Do NOT deploy `v1.1.0-rc.1`**. **`v1.1.0-rc.4`** requires **NO database schema changes** relative to `rc.2`/`rc.3` (migrations stay at `001..004`, so no temporary `lunvex_app` DDL grants are needed when upgrading from `rc.3` or `rc.2`). Existing `system_policies` backup JSON upgrades seamlessly with defaults (`localKeepManualFull = 3`, `remoteKeepManualFull = 10`, `localKeepManualEssential = 1`, `remoteKeepManualEssential = 3`).
>
> *(If upgrading directly from `v1.0.0`, apply migrations `002..004` under temporary `lunvex_app` DDL grants, `REVOKE` DDL afterwards, and issue `lunvex_ingest` grants per `v1.1.0-rc.3` Section 4.3 / [docs/deployment.md](docs/deployment.md).)*

---

## 1. Mandatory Pre-Upgrade Snapshot

Verify the active release symlink and create a pre-upgrade backup under `lunvex-backup`:

```bash
readlink -f /opt/lunvex-mail/app

sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/backup.php --mode=full \
  --output=/var/backups/lunvex-mail/local/pre-v110-rc4-$(date -u +%Y%m%d-%H%M%S)
```

---

## 2. Maintenance Window: Pause Writers Before Switching Code

Stop incoming delivery, cleanup, backup worker, collector, queue-probe, and PHP-FPM cleanly during symlink cutover:

```bash
sudo systemctl stop postfix
sudo systemctl stop lunvex-cleanup.timer lunvex-cleanup.service
sudo systemctl stop lunvex-backup-worker.timer lunvex-backup-worker.service 2>/dev/null || true
sudo systemctl stop lunvex-collector.timer lunvex-collector.service 2>/dev/null || true
sudo systemctl stop lunvex-queue-probe.timer lunvex-queue-probe.service 2>/dev/null || true
sudo systemctl stop php8.3-fpm   # or php8.5-fpm if using PHP 8.5
```

---

## 3. Unpack `v1.1.0-rc.4` & Verify Dependencies

```bash
sha256sum -c lunvex-mail-v1.1.0-rc.4.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.1.0-rc.4.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.4
sudo composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.4
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.4 /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.4/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.4/public
```

Ensure `rclone.conf` and `/var/backups/lunvex-mail` POSIX isolation stays intact (`0700`/`0600` `lunvex-backup:lunvex-backup` for `/etc/lunvex-mail/rclone`, `2750 lunvex-backup:lunvex` for `/var/backups/lunvex-mail` and `local/`, `0700 lunvex-backup:lunvex-backup` for `staging/`).

---

## 4. Switch Symlink, Check Migrations & **Mandatory Retention Dry-Run Preview**

```bash
# 1. Switch release symlink
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.4 /opt/lunvex-mail/app

# 2. Confirm DB migrations & storage POSIX permissions (rc.3 -> rc.4 expects appliedMigrations: [])
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/storage-permissions.php --check --group=lunvex --json

# 3. Verify preflight checks cleanly before resuming services
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest --json
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-worker --json
```

### Mandatory Pre-Rotation Dry-Run Inspection (Issue `#1` Gate)

**BEFORE starting `lunvex-backup-worker.timer` or executing any live rotation**, inspect the exact list of archives that `v1.1.0-rc.4` will keep or prune across **Local** and **Cloud** (`rclone`):

```bash
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/worker.php --retention-dry-run
```

Verify in the JSON output:
- Every existing scheduled **Weekly** copy within `localKeepWeekly` / `remoteKeepWeekly` is in `keep` (`weekly_slot_*`), never displaced by `Daily` or `Manual Essential`.
- Existing manual **Full** and manual **Essential** runs match `localKeepManualFull` (`3`) / `remoteKeepManualFull` (`10`) and `localKeepManualEssential` (`1`) / `remoteKeepManualEssential` (`3`).
- Both latest verified copy (`protected_last_good_*`) and latest verified `Full` copy (`protected_last_full_*`) remain protected independently for Local and Cloud.
- Any legacy/unclassified or unverified archive shows in `keep` (`legacy_unclassified_preserved` / `unverified_or_failed_preserved`) and is NOT pruned automatically.

If any archive should be kept longer, adjust retention limits before enabling `lunvex-backup-worker.timer`!

---

## 5. Update Hardened Systemd Units & Resume Services (Includes `#2` Boot Ordering Fix)

`v1.1.0-rc.4` updates `lunvex-collector.service`, `lunvex-collector.timer` (`OnBootSec=40s`, `After=lunvex-queue-probe.service`), and `lunvex-queue-probe.timer` (`OnBootSec=20s`, `AccuracySec=5s`) while preserving strict least-privilege isolation (`lunvex` never calls `postqueue` or joins `postdrop`):

```bash
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-cleanup.* /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-backup-worker.* /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-collector.* /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-queue-probe.* /etc/systemd/system/

sudo systemctl daemon-reload
sudo php-fpm8.3 -t && sudo nginx -t
sudo systemctl start php8.3-fpm
sudo systemctl reload nginx
sudo systemctl start postfix
sudo postqueue -f

sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
sudo systemctl start lunvex-queue-probe.service
sudo systemctl start lunvex-collector.service
```

---

## 6. Post-Upgrade Acceptance Checklist (`v1.1.0-rc.4`)

1. **Cold-start / P2 check:**
   - Remove `/run/lunvex-mail/postfix-queue.json` temporarily or reboot test host -> run `sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/collector.php` -> confirm JSON reports `postfixQueue.status = "pending"`, `error = null`, zero `Permission denied` errors.
   - Start `lunvex-queue-probe.service` then `lunvex-collector.service` -> confirm recovery to `status = "empty"` (`queued` if active queue).
2. **Backup retention & UI check (`#1`):**
   - Hard-reload web UI (`Ctrl+Shift+R`) -> confirm `v1.1.0-rc.4` and Service Worker `lunvex-shell-v1.1.0-rc.4`.
   - Open **Administration -> Backups** -> confirm category chips (`Daily`, `Weekly`, `Manual Full`, `Manual Essential`), four configurable manual retention fields, separate **Local** vs **Cloud** protection badges where states differ, and interactive **Preview rotation (dry-run)**.
3. **Restore / Preview modal check (`#3`):**
   - Open **Restore / Preview** on a backup not yet explicitly checked -> confirm neutral **`Pending dry-run`** / **`Ожидает проверки`** badge (NOT `Unknown`).
   - Run **Verify & Dry-Run Restore** -> reopen modal -> confirm **`Verified`** / **`Проверено`** (`is-ok`).
4. **Systemd check:** `sudo systemctl status nginx php8.3-fpm mariadb postfix lunvex-queue-probe.timer lunvex-collector.timer lunvex-backup-worker.timer lunvex-cleanup.timer`.

---

## 7. Safe Rollback (`v1.1.0-rc.4` -> `v1.1.0-rc.3`)

Schema `001..004` is unchanged; rolling back to `v1.1.0-rc.3` preserves all data cleanly:

```bash
sudo systemctl stop postfix lunvex-queue-probe.timer lunvex-collector.timer lunvex-backup-worker.timer lunvex-cleanup.timer php8.3-fpm
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.3 /opt/lunvex-mail/app
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-collector.* /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-queue-probe.* /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl start php8.3-fpm postfix
sudo systemctl reload nginx
sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
```
