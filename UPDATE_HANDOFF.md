# Lunvex Mail `v1.1.0-rc.2` — VPS Upgrade & Rollback Handoff (`v1.0.0` / `v1.0.0-rc.2` -> `v1.1.0-rc.2`)

This handoff guides an existing clean **`v1.0.0`** (or **`v1.0.0-rc.2`**) production VPS installation through upgrading to **`v1.1.0-rc.2`** while preserving all active/permanent mail addresses, messages, attachments, pinned archive data, tombstones, settings, TLS certificates, Postfix configuration, and co-hosted websites.

> **Do NOT deploy `v1.1.0-rc.1`**. This **`v1.1.0-rc.2`** release incorporates all security, isolation, maintenance-window, systemd-timer, PHP 8.3–8.5, and quota-reconciliation fixes.
>
> **Summary of Critical Changes (`v1.0.0` -> `v1.1.0-rc.2`)**
> 1. **Explicit Maintenance Window & Ordering:** Stop `postfix`, `lunvex-cleanup.timer`, and `php*-fpm` before schema changes, grant temporary DDL privileges on `lunvex_mail.*` to `lunvex_app`, switch the release symlink and run `bin/migrate.php` (creating `002..004` tables), then **MANDATORILY `REVOKE` DDL from `lunvex_app` and `GRANT` `lunvex_ingest` table rights on the newly created `002..004` tables** before running `preflight --verify-ingest` and resuming `postfix`.
> 2. **Dedicated Unprivileged `lunvex-backup` OS User & POSIX Isolation:** `lunvex-backup-worker.service` now runs strictly as `lunvex-backup` (`Group=lunvex-backup`, `SupplementaryGroups=lunvex`). `/etc/lunvex-mail/rclone/` (`0700`) and `/etc/lunvex-mail/rclone/rclone.conf` (`0600`) belong exclusively to `lunvex-backup:lunvex-backup`, allowing atomic OAuth token refresh (`temp + rename`) while guaranteeing PHP-FPM (`lunvex`) has zero POSIX access (no shared `lunvex-backup` group on `lunvex`).
> 3. **Non-Destructive Re-Upgrade Quota Reconciler (`bin/quota-reconcile.php`):** If you ever roll back to `v1.0.0` and later re-upgrade to `v1.1.0-rc.2` after mail arrived or was deleted on `v1.0.0`, run `bin/quota-reconcile.php --purge-all-reservations --json` in the maintenance window to resync counters and clear stale reservations with zero message deletion.
> 4. **PHP 8.3–8.5 Monitoring:** `SystemCollectorService` automatically detects `php<MAJOR>.<MINOR>-fpm.service` or uses `PHP_FPM_SERVICE` in `.env` (no hardcoded `php8.3-fpm.service`).

---

## 1. Mandatory Pre-Upgrade Backup & State Check

Capture a full verified pre-upgrade backup and record the current release symlink (or Git commit) before entering maintenance:

```bash
readlink -f /opt/lunvex-mail/app

sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/backup.php --mode=full --output=/var/backups/lunvex-mail/pre-v110-rc2-$(date -u +%Y%m%d-%H%M%S)
```

Verify the backup directory exists and contains `manifest.json` + `.sha256` before proceeding.

---

## 2. Maintenance Window: Pause Concurrent Writers

To eliminate concurrent writes to MariaDB and `/var/lib/lunvex-mail/storage` during schema migration, OS permission transitions, and code cutover, stop incoming mail delivery, cleanup jobs, and workers before touching releases or database grants:

```bash
# 1. Pause cleanup timer/service and incoming Postfix delivery cleanly
#    (Remote senders receive 4xx / deferred retry naturally during the brief maintenance window.)
sudo systemctl stop lunvex-cleanup.timer lunvex-cleanup.service
sudo systemctl stop postfix

# 2. If upgrading from an earlier test RC, also ensure v1.1 worker/collector timers are stopped
sudo systemctl stop lunvex-backup-worker.timer lunvex-backup-worker.service 2>/dev/null || true
sudo systemctl stop lunvex-collector.timer lunvex-collector.service 2>/dev/null || true

# 3. Stop PHP-FPM during schema migration + symlink cutover so v1.0.0 and v1.1.0 code never mix
#    (Replace php8.3-fpm with php8.5-fpm if running on PHP 8.5.)
sudo systemctl stop php8.3-fpm
```

---

## 3. Unpack Release, Create `lunvex-backup`, & Isolate Permissions

Verify SHA-256 and install dependencies into a sibling release directory:

```bash
sha256sum -c lunvex-mail-v1.1.0-rc.2.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.1.0-rc.2.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.2
sudo composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.2
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.2 /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.2/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.2/public
```

Create the dedicated unprivileged `lunvex-backup` user and harden backup / rclone directories:

```bash
# Worker reads .env (0640 root:lunvex) and storage (ReadOnlyPaths in systemd) via supplementary group lunvex.
# NEVER add user 'lunvex' to group 'lunvex-backup'!
sudo useradd --system --home-dir /var/backups/lunvex-mail --shell /usr/sbin/nologin lunvex-backup 2>/dev/null || true
sudo usermod -aG lunvex lunvex-backup

sudo mkdir -p /var/backups/lunvex-mail/local /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone

# Shared read-only group access (setgid 2750) for PHP-FPM archive downloads; private 0700 staging & rclone secrets
sudo chown -R lunvex-backup:lunvex /var/backups/lunvex-mail
sudo chown -R lunvex-backup:lunvex-backup /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone
sudo chmod 2750 /var/backups/lunvex-mail /var/backups/lunvex-mail/local
sudo chmod 0700 /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone

# Normalize pre-existing backup subdirectories/archives so PHP-FPM (group lunvex) can read them cleanly
sudo find /var/backups/lunvex-mail -maxdepth 2 -type d -not -path '/var/backups/lunvex-mail/staging*' -exec chmod 2750 {} +
sudo find /var/backups/lunvex-mail/local -type f -exec chmod 0640 {} + 2>/dev/null || true
```

*(Confirm `id -nG lunvex` does **not** include `lunvex-backup`.)*

---

## 4. Update `.env`, PHP-FPM Pool, and Pre-Cutover MariaDB Grants

### 4.1. Update `/etc/lunvex-mail/.env`

Keep `APP_SECRET`, DB credentials, `MAIL_PRIMARY_DOMAIN`, and `MAIL_HOST` intact. Add/update the `v1.1.0` keys (note the updated `RCLONE_CONFIG` path and optional `PHP_FPM_SERVICE`):

```ini
BACKUPS_PATH=/var/backups/lunvex-mail
STORAGE_QUOTA_CEILING_BYTES=0
DISK_RESERVE_BYTES=1073741824
DISK_RESERVE_MIN_BYTES=134217728
MAIL_MAX_MESSAGE_CEILING_BYTES=104857600
STORE_RAW_EML=true

# Optional integrations (leave disabled/commented until provisioned)
# PHP_FPM_SERVICE=php8.3-fpm.service
# POSTFIX_MESSAGE_SIZE_LIMIT=10485760
# RCLONE_REMOTE=gdrive-crypt:Lunvex-Mail/backups
# RCLONE_CONFIG=/etc/lunvex-mail/rclone/rclone.conf
# RSPAMD_URL=http://127.0.0.1:11333
```

*(Ensure `/etc/lunvex-mail/.env` remains `0640 root:lunvex`, never world-readable and never group `lunvex-backup`.)*

### 4.2. Update PHP-FPM `open_basedir`

Edit `/etc/php/8.3/fpm/pool.d/lunvex-mail.conf` (or `/etc/php/8.5/fpm/pool.d/lunvex-mail.conf`) so `php_admin_value[open_basedir]` includes `:/var/backups/lunvex-mail`:

```ini
php_admin_value[open_basedir] = /opt/lunvex-mail:/var/lib/lunvex-mail:/var/backups/lunvex-mail:/var/log/lunvex-mail:/etc/lunvex-mail:/tmp
```

*(Keep `disable_functions` intact; `php-fpm` stays blocked from `exec`/`shell_exec`/`proc_open`/`mail`, and `/etc/lunvex-mail/rclone` is POSIX-blocked `0700 lunvex-backup:lunvex-backup`.)*

### 4.3. Enable Temporary `lunvex_app` DDL Window (BEFORE Migration)

While `postfix`, cleanup, and PHP-FPM remain paused, grant `lunvex_app` temporary DDL privileges (table-level grants for `lunvex_ingest` follow immediately after `bin/migrate.php` creates the new tables so MariaDB does not reject grants on missing tables with `ERROR 1146`):

```sql
GRANT CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW ON lunvex_mail.* TO 'lunvex_app'@'127.0.0.1';
FLUSH PRIVILEGES;
```

---

## 5. Cutover, DB Migration, Mandatory DDL `REVOKE`, `lunvex_ingest` Grants & Systemd Timers

Run these commands inside the paused maintenance window:

```bash
# 1. Switch release symlink
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.2 /opt/lunvex-mail/app

# 2. Apply additive migrations (002, 003, 004)
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
```

**MANDATORY:** Immediately revoke the temporary DDL privileges from `lunvex_app`, grant `lunvex_ingest` table privileges on the newly created `002..004` tables (match host `'127.0.0.1'` or `'localhost'`), verify `SHOW GRANTS`, and re-run `bin/migrate.php` to confirm clean zero-DDL operation:

```bash
sudo mariadb <<'SQL'
REVOKE CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW ON lunvex_mail.* FROM 'lunvex_app'@'127.0.0.1';

GRANT SELECT, INSERT ON lunvex_mail.messages TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT ON lunvex_mail.system_policies TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON lunvex_mail.storage_usage_counters TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON lunvex_mail.storage_reservations TO 'lunvex_ingest'@'127.0.0.1';
GRANT INSERT ON lunvex_mail.system_events TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT ON lunvex_mail.spam_list_entries TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT, UPDATE ON lunvex_mail.spam_rules TO 'lunvex_ingest'@'127.0.0.1';

FLUSH PRIVILEGES;
SHOW GRANTS FOR 'lunvex_app'@'127.0.0.1';
SHOW GRANTS FOR 'lunvex_ingest'@'127.0.0.1';
SQL

# Must succeed with CRUD-only grants now that 002..004 are applied:
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php

# Verify DB schema + ingest grants BEFORE resuming Postfix:
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest --json
```

**Only if re-upgrading back to `v1.1.0-rc.2` after a previous rollback to `v1.0.0`** (where mail arrived or was deleted under `v1.0.0` without updating `v1.1` quota counters), run the non-destructive quota reconciler before starting Postfix:

```bash
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/quota-reconcile.php --purge-all-reservations --json
```

Install all updated systemd units (`lunvex-cleanup`, `lunvex-backup-worker` running as `lunvex-backup`, and `lunvex-collector`), validate syntax, then bring up PHP-FPM, timers, and Postfix:

```bash
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-cleanup.service /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-cleanup.timer /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-backup-worker.service /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-backup-worker.timer /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-collector.service /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-collector.timer /etc/systemd/system/

sudo systemctl daemon-reload

# Start PHP-FPM (php8.3-fpm or php8.5-fpm) and Nginx check
sudo php-fpm8.3 -t && sudo nginx -t
sudo systemctl start php8.3-fpm
sudo systemctl reload nginx

# Enable and start all three timers explicitly
sudo systemctl enable --now lunvex-cleanup.timer lunvex-backup-worker.timer lunvex-collector.timer

# Populate initial host telemetry as unprivileged 'lunvex'
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/collector.php --json

# Resume Postfix inbound delivery
sudo systemctl start postfix
sudo postqueue -f
```

---

## 6. Encrypted Google Drive (`rclone crypt`) & Optional Rspamd Setup

1. Follow [docs/backups-rclone.md](docs/backups-rclone.md) to configure `/etc/lunvex-mail/rclone/rclone.conf` (`gdrive-base` + `gdrive-crypt`), enforce `chown -R lunvex-backup:lunvex-backup /etc/lunvex-mail/rclone && chmod 0700 /etc/lunvex-mail/rclone && chmod 0600 /etc/lunvex-mail/rclone/rclone.conf`, set `RCLONE_REMOTE` and `RCLONE_CONFIG=/etc/lunvex-mail/rclone/rclone.conf` in `.env`, **store `crypt` password + `password2` salt offline outside the VPS**, and verify:
   ```bash
   # MUST fail with Permission denied under PHP-FPM user 'lunvex':
   sudo -u lunvex cat /etc/lunvex-mail/rclone/rclone.conf

   # MUST pass under isolated worker user 'lunvex-backup':
   sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-worker --json
   sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/worker.php --test-remote
   ```
   Then run an isolated download/decrypt/checksum verification drill before promoting `v1.1.0` stable.
2. **Optional Rspamd (Redis-free local HTTP boundary):** Enable `RSPAMD_URL=http://127.0.0.1:11333` in `.env` only after configuring local Rspamd and verifying trusted auth headers, starting with quarantine mode enabled and `optInSmtpReject` disabled.

---

## 7. Post-Upgrade Verification Checklist

```bash
# 1. Web/Ingest preflight as 'lunvex' (confirms DB schema, CRUD+ingest roles, storage/logs writable, backups readable)
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest --json

# 2. Worker preflight & essential snapshot as 'lunvex-backup'
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/preflight.php --verify-worker --json

sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/worker.php --run-now --mode=essential

# 3. Verify all services, timers, and Postfix queue
sudo systemctl status nginx php8.3-fpm mariadb postfix lunvex-cleanup.timer lunvex-backup-worker.timer lunvex-collector.timer
postqueue -p
```

Live browser & external MX checks:
1. Hard-reload `https://<MAIL_WEB_HOST>/` (confirm `v1.1.0-rc.2` cache-busting `?v=...` URLs, `lunvex-shell-v1.1.0-rc.2` service worker, existing addresses/pinned mail preserved, strict locale timestamps).
2. Inspect **Administration -> Overview** (confirm balanced 2-column layout with `Effective mail limits` beside `Service & queue health`, reporting your exact active `php8.3-fpm.service` / `php8.5-fpm.service` unit).
3. Send a real external email from an outside mail provider -> verify live delivery, OTP extraction, and `Administration -> Storage` / `Backups` download as owner.

---

## 8. Safe Rollback Procedure (`v1.1.0-rc.2` -> `v1.0.0`) & Re-Upgrade Path

Because migrations `002..004` are **additive**, rolling back application code preserves all addresses, pinned archives, and incoming messages received after the upgrade:

```bash
# 1. Disable and stop all v1.1.0 workers/timers plus pause cleanup/Postfix briefly
sudo systemctl disable --now lunvex-backup-worker.timer lunvex-collector.timer
sudo systemctl stop lunvex-backup-worker.service lunvex-collector.service 2>/dev/null || true
sudo systemctl stop lunvex-cleanup.timer lunvex-cleanup.service postfix php8.3-fpm

# 2. Switch symlink back to the previous v1.0.0 release recorded in Step 1
sudo ln -sfn /opt/lunvex-mail/releases/<previous-v1.0.0-release> /opt/lunvex-mail/app

# 3. Restore v1.0.0 cleanup unit if needed and allow lunvex manual backups under v1.0.0
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-cleanup.* /etc/systemd/system/
sudo systemctl daemon-reload
sudo chown -R lunvex:lunvex /var/backups/lunvex-mail

# 4. Restart v1.0.0 services cleanly
sudo systemctl start php8.3-fpm
sudo systemctl enable --now lunvex-cleanup.timer
sudo systemctl start postfix
```

**CRITICAL — When Later Re-Upgrading Back to `v1.1.0-rc.2`:**
Because `v1.0.0` ignores `storage_usage_counters` and `storage_reservations` when receiving or deleting mail, those counters drift while rolled back to `v1.0.0`. During the subsequent re-upgrade maintenance window (with `postfix` and `lunvex-cleanup.timer` stopped, right after switching `/opt/lunvex-mail/app` back to `v1.1.0-rc.2`), run:

```bash
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/quota-reconcile.php --purge-all-reservations --json
```

This recalculates `committed_bytes` from actual files on disk and clears hanging reservations with **zero** message/attachment deletions (`deletedMessages: 0`), before re-enabling `lunvex-backup-worker.timer`, `lunvex-collector.timer`, and `postfix`.

**Never** run `bin/restore.php --wipe` from a pre-upgrade archive unless catastrophic DB corruption occurred.
