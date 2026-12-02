# Lunvex Mail `v1.1.0-rc.1` — VPS Upgrade & Rollback Handoff (`v1.0.0` / `v1.0.0-rc.2` -> `v1.1.0-rc.1`)

This handoff guides an existing clean **`v1.0.0`** (or **`v1.0.0-rc.2`**) production VPS installation through upgrading to **`v1.1.0-rc.1`** while preserving all active/permanent mail addresses, messages, attachments, pinned archive data, tombstones, settings, TLS certificates, Postfix configuration, and co-hosted websites.

> **Key Operational Changes (`v1.0.0` -> `v1.1.0-rc.1`)**
> 1. **Database Migrations (`002`, `003`, `004`):** Adds `system_policies`, `storage_usage_counters`, `storage_reservations`, `admin_audit_logs`, `system_events`, `collector_snapshots`, `backup_runs`, `admin_jobs`, `spam_list_entries`, `spam_rules`, and `messages` anti-spam/auth columns while backfilling `storage_usage_counters` from existing mail.
> 2. **Mandatory MariaDB Grant Additions (`lunvex_ingest` + DDL window for `002..004`):** `lunvex_ingest` MUST be granted access to the new policy, quota, event, and anti-spam tables **before** incoming mail is resumed, otherwise `bin/ingest.php` returns `EX_TEMPFAIL` (deferring safely in Postfix).
> 3. **PHP-FPM `open_basedir` Addition:** Add `:/var/backups/lunvex-mail` so authorized owner backup downloads (`/api/admin/backups/{id}/download`) and disk space checks can read backup archives cleanly (PHP-FPM still has **zero** access to `/etc/lunvex-mail/rclone.conf`, shell execution, or root privileges).
> 4. **New `.env` Keys & Optional Workers:** Configure `/etc/lunvex-mail/.env` ceilings/paths and install `lunvex-backup-worker.timer` + `lunvex-collector.timer` (`User=lunvex`). Existing `lunvex-cleanup.timer` picks up separated retention cohorts automatically via `bin/cleanup.php`.

---

## 1. Mandatory Pre-Upgrade Backup & State Check

Capture a full verified pre-upgrade backup and record the current release symlink (or Git commit) before making any changes:

```bash
readlink -f /opt/lunvex-mail/app

sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/backup.php --mode=full --output=/var/backups/lunvex-mail/pre-v110-rc1-$(date -u +%Y%m%d-%H%M%S)
```

Also export any custom `lunvex_app` grants if DDL privileges were previously revoked after `v1.0.0` installation (`bin/migrate.php` requires DDL privileges specifically when applying `002`, `003`, and `004`; routine post-migration runs of `bin/migrate.php` once up-to-date succeed with CRUD-only `SELECT, INSERT, UPDATE, DELETE` grants).

---

## 2. Unpack Release Archive & Prepare Permissions

Verify SHA-256 and install dependencies into a sibling release directory:

```bash
sha256sum -c lunvex-mail-v1.1.0-rc.1.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.1.0-rc.1.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.1
sudo composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

sudo mkdir -p /var/backups/lunvex-mail
sudo chown -R lunvex:lunvex /var/backups/lunvex-mail
sudo chmod 0750 /var/backups/lunvex-mail

sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.1
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.1 /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.1/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.1/public
```

*(If operating via Git checkout in `/opt/lunvex-mail/app`, fetch tags and check out `v1.1.0-rc.1`, run `composer install --no-dev --optimize-autoloader --no-interaction`, and verify `public/` permissions and `chmod`.)*

---

## 3. Update `.env`, MariaDB Grants, and PHP-FPM Pool Config

### 3.1. Append New Configuration Keys to `/etc/lunvex-mail/.env`

Keep existing `APP_SECRET`, DB passwords, `MAIL_PRIMARY_DOMAIN`, and `MAIL_HOST` intact. Add the `v1.1.0` keys (adjusting `POSTFIX_MESSAGE_SIZE_LIMIT` to match `postconf -h message_size_limit`):

```ini
BACKUPS_PATH=/var/backups/lunvex-mail
STORAGE_QUOTA_CEILING_BYTES=0
DISK_RESERVE_BYTES=1073741824
DISK_RESERVE_MIN_BYTES=134217728
MAIL_MAX_MESSAGE_CEILING_BYTES=104857600
STORE_RAW_EML=true

# Optional integrations (keep disabled/commented until provisioned on the host)
# POSTFIX_MESSAGE_SIZE_LIMIT=10485760
# RCLONE_REMOTE=gdrive-crypt:Lunvex-Mail/backups
# RCLONE_CONFIG=/etc/lunvex-mail/rclone.conf
# RSPAMD_URL=http://127.0.0.1:11333
```

### 3.2. Update MariaDB Grants (`lunvex_ingest` + Migration Window)

Run as MariaDB `root` (match host `'127.0.0.1'` or `'localhost'` used by your deployment):

```sql
-- New required grants for Postfix pipe delivery (bin/ingest.php):
GRANT SELECT, INSERT ON lunvex_mail.messages TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT ON lunvex_mail.system_policies TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON lunvex_mail.storage_usage_counters TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON lunvex_mail.storage_reservations TO 'lunvex_ingest'@'127.0.0.1';
GRANT INSERT ON lunvex_mail.system_events TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT ON lunvex_mail.spam_list_entries TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT, UPDATE ON lunvex_mail.spam_rules TO 'lunvex_ingest'@'127.0.0.1';

-- Temporary DDL grants for applying migrations 002..004 via bin/migrate.php
-- (safe to revoke CREATE/ALTER/INDEX/DROP afterwards; routine bin/migrate.php runs cleanly with CRUD-only grants):
GRANT CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW ON lunvex_mail.* TO 'lunvex_app'@'127.0.0.1';
FLUSH PRIVILEGES;
```

### 3.3. Update PHP-FPM `open_basedir`

Edit `/etc/php/8.3/fpm/pool.d/lunvex-mail.conf` (or PHP 8.5 equivalent) so `php_admin_value[open_basedir]` includes `:/var/backups/lunvex-mail` alongside `/opt/lunvex-mail:/var/lib/lunvex-mail:/var/log/lunvex-mail:/etc/lunvex-mail:/tmp`:

```ini
php_admin_value[open_basedir] = /opt/lunvex-mail:/var/lib/lunvex-mail:/var/backups/lunvex-mail:/var/log/lunvex-mail:/etc/lunvex-mail:/tmp
```

*(Never add `/etc/lunvex-mail/rclone.conf` exception or relax `disable_functions`; `php-fpm` remains isolated from `exec`/`shell_exec`/`proc_open`.)*

---

## 4. Atomic Cutover, DB Migration & Systemd Timers

Briefly pause SMTP delivery (or leave active if `EX_TEMPFAIL` queuing during the 2-second switch is acceptable):

```bash
# Switch symlink and run forward-only migrations (002, 003, 004)
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.1.0-rc.1 /opt/lunvex-mail/app
# (Or, if deployed directly via Git checkout: cd /opt/lunvex-mail/app && git fetch --tags origin && git checkout v1.1.0-rc.1 && composer install --no-dev --optimize-autoloader --no-interaction)
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php

# Reload PHP-FPM cleanly (clears OPcache and picks up open_basedir change)
sudo systemctl reload php8.3-fpm   # or php8.5-fpm

# Install and start background backup worker + non-root system telemetry collector timers
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-backup-worker.service /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-backup-worker.timer /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-collector.service /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-collector.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now lunvex-backup-worker.timer lunvex-collector.timer

# Collect initial host telemetry immediately (non-root lunvex user)
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/collector.php --json
```

*(Optional hardening: once `bin/migrate.php` reports `002`, `003`, `004` applied, you may revoke `CREATE, ALTER, INDEX, REFERENCES` from `'lunvex_app'@'127.0.0.1'` — subsequent `bin/migrate.php` invocations will continue succeeding cleanly with CRUD-only grants when no new `.sql` files are pending.)*

---

## 5. Encrypted Google Drive (`rclone crypt`) & Optional Rspamd Setup

1. Follow [docs/backups-rclone.md](docs/backups-rclone.md) to configure `/etc/lunvex-mail/rclone.conf` (`gdrive-base` + `gdrive-crypt`, permissions `root:lunvex 0640`), set `RCLONE_REMOTE` / `RCLONE_CONFIG` in `.env`, **store `crypt` password + `password2` salt offline outside the VPS**, test via `Administration -> Backups -> Test Google Drive`, and run a full isolated download/decrypt/checksum verification drill before closing `v1.1.0`.
2. **Optional Rspamd (Redis-free local HTTP boundary):** Only enable `RSPAMD_URL=http://127.0.0.1:11333` in `.env` after installing `rspamd` locally on loopback and verifying trusted auth headers. Start with quarantine mode enabled and `optInSmtpReject` **disabled** until real OTP/registration messages from major providers are confirmed free of false positives.

---

## 6. Post-Upgrade Verification Checklist

```bash
# 1. Preflight check (DB schema, grants, writable paths, ingest DB role)
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest --json

# 2. Verify routine CRUD-only migrate.php completes cleanly & backup worker runs
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/worker.php --run-now --mode=essential

# 3. Verify all services, timers, and Postfix queue
sudo systemctl status nginx php8.3-fpm mariadb postfix lunvex-cleanup.timer lunvex-backup-worker.timer lunvex-collector.timer
postqueue -p
```

Live acceptance checks in browser & external MX:
1. Hard-reload `https://<MAIL_WEB_HOST>/` (confirm versioned asset URLs `?v=...`, updated `lunvex-shell-v1.1.0-rc.1` service worker, existing addresses/pinned mail/settings preserved, and strict locale timestamps).
2. Send a real external email from an outside mail provider -> verify live delivery, OTP extraction, and `Administration -> System` / `Overview` telemetry.
3. Verify `Administration -> Storage` updates sidebar quota live, `Administration -> Backups` lists and downloads verified `.tar.gz` bundles, and `Reader mode` + custom frame height + `Reset height` + `Font size` + `Density` operate smoothly on desktop and mobile (`<= 900px`).

---

## 7. Safe Rollback Procedure (Preserving Post-Upgrade Mail)

Because migrations `002`, `003`, and `004` are **additive** (`messages` and `mail_addresses` core columns and storage keys remain 100% compatible with `v1.0.0`), rolling back application code preserves all messages received after the upgrade:

1. Switch the symlink back to the previous release path recorded by `readlink -f /opt/lunvex-mail/app` in Step 1 (e.g. `v1.0.0` or `v1.0.0-rc.2`) and reload PHP-FPM:
   ```bash
   sudo ln -sfn /opt/lunvex-mail/releases/<previous-v1.0.0-release> /opt/lunvex-mail/app
   sudo systemctl reload php8.3-fpm
   ```
   *(For Git-based checkouts, run `git checkout <previous-v1.0.0-tag-or-commit> && composer install --no-dev --optimize-autoloader --no-interaction` before reloading PHP-FPM.)*
2. Optionally stop the new `v1.1.0` timers if desired:
   ```bash
   sudo systemctl disable --now lunvex-backup-worker.timer lunvex-collector.timer
   ```
3. **Never** run `--wipe` restore from the `pre-v110-rc1` snapshot unless catastrophic DB corruption occurred — if a full schema wipe restore is genuinely required, first export or back up any post-upgrade incoming messages/addresses via `bin/backup.php` before invoking `bin/restore.php`.
