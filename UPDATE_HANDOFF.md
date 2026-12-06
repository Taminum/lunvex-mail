# Lunvex Mail `v1.1.0-rc.3` — VPS Upgrade & Rollback Handoff (`v1.1.0-rc.2` / `v1.0.0` -> `v1.1.0-rc.3`)

This handoff guides an existing clean **`v1.1.0-rc.2`** (or **`v1.0.0`**) production VPS installation through upgrading to **`v1.1.0-rc.3`** while preserving all active/permanent mail addresses, messages, attachments, pinned archive data, tombstones, settings, policies, anti-spam rules, TLS certificates, Postfix configuration, and co-hosted websites.

> **Do NOT deploy `v1.1.0-rc.1`**. **`v1.1.0-rc.3`** supersedes `rc.2` cleanly with backup completeness v3, deterministic POSIX storage permissions under Postfix `umask 0077` (`bin/storage-permissions.php`), unprivileged Postfix queue monitoring (`lunvex-queue-probe.{service,timer}`), honest telemetry distinction, and UI/Admin/mobile refinements.
>
> **Upgrading from `v1.1.0-rc.2` -> `v1.1.0-rc.3` requires NO schema changes** (migrations stay at `001..004`, so no temporary `lunvex_app` DDL grants are needed when coming from `rc.2`). Upgrading directly from `v1.0.0` follows the Section 4.3 maintenance-window DDL grant + mandatory `REVOKE` step.

---

## 1. Mandatory Pre-Upgrade Snapshot & Temporary Wrapper Audit

Inspect the current release symlink, list any temporary hotfix scripts/wrappers introduced during prior triage, and create a pre-upgrade local backup:

```bash
readlink -f /opt/lunvex-mail/app

# Verify backup cleanly under dedicated worker user
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/backup.php --mode=full \
  --output=/var/backups/lunvex-mail/local/pre-v110-rc3-$(date -u +%Y%m%d-%H%M%S)
```

> **Audit & Security Logs Exclusion Policy:** Regular `essential` and `full` Lunvex Mail backups archive application configuration (`app_settings`, `system_policies`), `owners`, `mail_domains`, `mail_addresses`, `address_tombstones`, messages/attachments, and anti-spam rules/lists. High-volume diagnostic and audit tables (`system_events`, `admin_audit_logs`) are intentionally **excluded** from application archive bundles so operational logs can rotate independently without inflating backups or stalling disaster recovery. If your host compliance requires immutable archival of historical security/audit rows, schedule separate `mysqldump` or `journalctl` / logrotate retention for `/var/log/lunvex-mail` outside application backups.

---

## 2. Maintenance Window: Pause Concurrent Writers & Remove Temporary Workarounds

Stop incoming delivery, cleanup, backup worker, collector, and PHP-FPM briefly before switching code and normalizing POSIX storage permissions:

```bash
sudo systemctl stop postfix
sudo systemctl stop lunvex-cleanup.timer lunvex-cleanup.service
sudo systemctl stop lunvex-backup-worker.timer lunvex-backup-worker.service 2>/dev/null || true
sudo systemctl stop lunvex-collector.timer lunvex-collector.service 2>/dev/null || true
sudo systemctl stop php8.3-fpm   # or php8.5-fpm if using PHP 8.5
```

If any temporary umask/chmod wrapper script or `master.cf` workaround (for example a temporary `chmod`/`chgrp` wrapper around `bin/ingest.php`) was placed on the VPS during `rc.2` triage:
1. Restore `/etc/postfix/master.cf` to invoke `/usr/bin/php /opt/lunvex-mail/app/bin/ingest.php` directly as `user=lunvex` cleanly.
2. Remove the temporary wrapper script once verified. (`FileStorage` in `v1.1.0-rc.3` sets `2750`/`0640` explicitly at runtime regardless of Postfix's `umask 0077`!)

---

## 3. Unpack `v1.1.0-rc.3`, Install Dependencies & Verify Isolation

```bash
sha256sum -c lunvex-mail-v1.1.0-rc.3.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.1.0-rc.3.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.3
sudo composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.3
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.3 /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.3/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.3/public
```

Verify/ensure OS user isolation (required both for `rc.2 -> rc.3` verification and fresh `v1.0.0 -> rc.3` upgrades):

```bash
# Ensure lunvex-backup exists and belongs to supplementary group lunvex (NEVER add lunvex to lunvex-backup!)
sudo useradd --system --home-dir /var/backups/lunvex-mail --shell /usr/sbin/nologin lunvex-backup 2>/dev/null || true
sudo usermod -aG lunvex lunvex-backup

sudo mkdir -p /var/backups/lunvex-mail/local /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone
sudo chown -R lunvex-backup:lunvex /var/backups/lunvex-mail
sudo chown -R lunvex-backup:lunvex-backup /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone
sudo chmod 2750 /var/backups/lunvex-mail /var/backups/lunvex-mail/local
sudo chmod 0700 /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone
sudo chmod 0600 /etc/lunvex-mail/rclone/rclone.conf 2>/dev/null || true
```

---

## 4. Environment Configuration & Schema Migration

### 4.1. Check `/etc/lunvex-mail/.env`

Keep `APP_SECRET`, DB credentials, `MAIL_PRIMARY_DOMAIN`, and `MAIL_HOST` intact. Ensure `v1.1.0-rc.3` settings include:

```ini
BACKUP_GROUP=lunvex
POSTFIX_QUEUE_PROBE_PATH=/run/lunvex-mail/postfix-queue.json
TELEMETRY_STALE_SECONDS=300
# PHP_FPM_SERVICE=php8.3-fpm.service
# POSTFIX_MESSAGE_SIZE_LIMIT=10485760
# RCLONE_REMOTE=gdrive-crypt:Lunvex-Mail/backups
# RCLONE_CONFIG=/etc/lunvex-mail/rclone/rclone.conf
# RSPAMD_URL=http://127.0.0.1:11333
```

### 4.2. Switch Symlink & Apply Storage Permissions Repair

```bash
# Switch release symlink
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.3 /opt/lunvex-mail/app

# Audit and repair any pre-existing storage permission drift under STORAGE_PATH (keeps staging/ 0700, sets eml/attachments 2750/0640)
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/storage-permissions.php --apply --group=lunvex --json
```

### 4.3. Database Migration (`rc.2 -> rc.3` vs `v1.0.0 -> rc.3`)

- **From `v1.1.0-rc.2`:** No new SQL migrations exist beyond `004`. Verify cleanly under regular CRUD grants (`appliedMigrations: []`):
  ```bash
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
  ```
- **From `v1.0.0` (skipped `rc.2`):**
  1. Ensure PHP-FPM `open_basedir` includes `:/var/backups/lunvex-mail` (`deploy/php-fpm/lunvex-mail.conf.template`).
  2. Temporarily grant DDL on `lunvex_mail.*` to `lunvex_app`, run `bin/migrate.php`, then **MANDATORILY `REVOKE` DDL from `lunvex_app` and `GRANT` `lunvex_ingest` rights on `002..004` tables**:
     ```sql
     GRANT CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW ON lunvex_mail.* TO 'lunvex_app'@'127.0.0.1';
     FLUSH PRIVILEGES;
     ```
     ```bash
     sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
     ```
     ```sql
     REVOKE CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW ON lunvex_mail.* FROM 'lunvex_app'@'127.0.0.1';
     GRANT SELECT, INSERT ON lunvex_mail.messages TO 'lunvex_ingest'@'127.0.0.1';
     GRANT SELECT ON lunvex_mail.system_policies TO 'lunvex_ingest'@'127.0.0.1';
     GRANT SELECT, INSERT, UPDATE, DELETE ON lunvex_mail.storage_usage_counters TO 'lunvex_ingest'@'127.0.0.1';
     GRANT SELECT, INSERT, UPDATE, DELETE ON lunvex_mail.storage_reservations TO 'lunvex_ingest'@'127.0.0.1';
     GRANT INSERT ON lunvex_mail.system_events TO 'lunvex_ingest'@'127.0.0.1';
     GRANT SELECT ON lunvex_mail.spam_list_entries TO 'lunvex_ingest'@'127.0.0.1';
     GRANT SELECT, UPDATE ON lunvex_mail.spam_rules TO 'lunvex_ingest'@'127.0.0.1';
     FLUSH PRIVILEGES;
     ```

Verify web/ingest readiness before bringing services back online:

```bash
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest --json
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-worker --json
```

*(Only if re-upgrading after an earlier rollback to `v1.0.0`, also run `bin/quota-reconcile.php --purge-all-reservations --json` before starting Postfix.)*

---

## 5. Install Hardened Systemd Units (Including `lunvex-queue-probe`) & Resume Services

`v1.1.0-rc.3` adds `lunvex-queue-probe.{service,timer}` (`User=postfix`, `Group=lunvex`, `SupplementaryGroups=postdrop`, `NoNewPrivileges=true`) and updates `lunvex-collector.service` with `-/run/lunvex-mail` read-only access:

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

sudo systemctl enable --now lunvex-cleanup.timer lunvex-backup-worker.timer lunvex-collector.timer lunvex-queue-probe.timer

# Seed immediate queue + host telemetry snapshots so Administration -> System reports fresh live data at once
sudo systemctl start lunvex-queue-probe.service
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/collector.php --json
```

---

## 6. Post-Upgrade Verification Checklist (`rc.3`)

```bash
# 1. Confirm queue probe JSON exists, is readable by lunvex, and does not grant PHP-FPM any sudo/shell powers
ls -la /run/lunvex-mail/postfix-queue.json
sudo -u lunvex cat /run/lunvex-mail/postfix-queue.json

# 2. Confirm staging remains private (0700) and committed mail remains 2750/0640 zero-drift
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/storage-permissions.php --check --group=lunvex --json

# 3. Create a fresh v3 essential backup under lunvex-backup and verify manifest completeness
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/worker.php --run-now --mode=essential

# 4. Confirm active timers and Postfix unit (check actual systemd output on VPS!)
sudo systemctl status nginx php8.3-fpm mariadb postfix lunvex-queue-probe.timer lunvex-collector.timer lunvex-backup-worker.timer lunvex-cleanup.timer
postqueue -p
```

Browser checks (`https://<MAIL_WEB_HOST>/`):
1. Hard-reload (`Ctrl+Shift+R`) -> confirm `v1.1.0-rc.3` asset version cache-busting, `lunvex-shell-v1.1.0-rc.3` service worker, dark graphite theme, single-row reader toolbar with `…` secondary menu, `View` dropdown, compact Category filter dropdown, and working `Interface scale` (`90%–150%`).
2. Check **Administration -> Overview** and **System** -> confirm active systemd services/timers, `Postfix` queue status (`Empty`, `Oldest queued age: Not applicable` when `0`), and zero false `Unknown` warnings when collector + queue-probe timers are active.
3. Check **Administration -> Backups** -> newly created `rc.3` snapshots show `Completeness: Complete (v3)` (`completenessVerified: true`), while older pre-`v3` snapshots are never mislabeled `Verified` and stay blocked from default `--wipe`.
4. Send a real external email from an external domain -> confirm immediate SMTP delivery (`0640` file permissions), UI display, OTP extraction, and attachment download.

---

## 7. Safe Rollback Procedure (`v1.1.0-rc.3` -> `v1.1.0-rc.2` or `v1.0.0`)

Because `v1.1.0-rc.3` introduces zero breaking DB changes (`001..004` schema unchanged), rolling back to **`v1.1.0-rc.2`** (or `v1.0.0`) preserves all mailboxes, mail files, pins, policies, and anti-spam rules:

```bash
# 1. Pause Postfix and timers briefly during symlink switch
sudo systemctl stop postfix lunvex-queue-probe.timer lunvex-collector.timer lunvex-backup-worker.timer lunvex-cleanup.timer
sudo systemctl stop php8.3-fpm

# 2. Switch release symlink back to previous v1.1.0-rc.2 (or v1.0.0) release directory
sudo ln -sfn /opt/lunvex-mail/releases/<previous-release> /opt/lunvex-mail/app

# 3. If rolling back to v1.1.0-rc.2: re-sync units from rc.2 & start services
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-collector.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl start php8.3-fpm
sudo systemctl reload nginx
sudo systemctl enable --now lunvex-cleanup.timer lunvex-backup-worker.timer lunvex-collector.timer
sudo systemctl start postfix
```

*(If rolling back all the way to `v1.0.0`, also disable `lunvex-backup-worker.timer`/`lunvex-collector.timer` and re-run `quota-reconcile.php --purge-all-reservations --json` when later re-upgrading to `v1.1.0`.)*
