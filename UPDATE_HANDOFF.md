# Lunvex Mail `v1.3.0-rc.1` — VPS Upgrade & Rollback Handoff (`v1.2.0` -> `v1.3.0-rc.1`)

This handoff guides an existing **`v1.2.0`** production VPS installation through upgrading cleanly to **`v1.3.0-rc.1` (`Domains & Users`)**.

> **Schema, Postfix & Privilege Summary:**
> - **Migration `006_v130_domains_and_users.sql`:** Extends `owners` (`role`, `status`, `quota_bytes`, `max_active_addresses`, `last_login_at`, `paused_at`, `archived_at`), `mail_domains` (`status`, `is_default`, `display_name`, DNS audit columns, `deactivated_at`, `archived_at`, `updated_at`), creates `owner_domain_permissions` and `owner_storage_usage_counters`, adds `owner_id` to `storage_reservations`, creates `v_active_postfix_domains` + `v_ingest_account_state`, and updates `v_active_postfix_recipients`.
> - **Temporary DDL Privileges:** Grant `CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW` on `lunvex_mail.*` to `lunvex_app` strictly during `bin/migrate.php` and **REVOKE them immediately afterwards** (`SHOW GRANTS` must confirm CRUD-only runtime access).
> - **Postfix & MariaDB View Grants:** Adds `/etc/postfix/lunvex-mysql-domains.cf` (`virtual_mailbox_domains = mysql:/etc/postfix/lunvex-mysql-domains.cf`) and grants read-only access on `owner_domain_permissions`, `owner_storage_usage_counters`, `v_ingest_account_state` (`lunvex_ingest`) and `v_active_postfix_domains` (`lunvex_postfix`).
> - **Backup Manifest `v5`:** Backups advance to `manifestVersion = 5`; pre-`v5` (`v2`–`v4`) archives remain safely restorable with `--allow-incomplete` without overwriting existing collections or domain/user policies.

---

## 1. Mandatory Pre-Upgrade Snapshot

Verify the active release symlink and create a pre-upgrade `v1.2.0` full backup under `lunvex-backup`:

```bash
readlink -f /opt/lunvex-mail/app

sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
  php /opt/lunvex-mail/app/bin/backup.php --mode=full \
  --output=/var/backups/lunvex-mail/local/pre-v130-rc1-$(date -u +%Y%m%d-%H%M%S)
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

## 3. Unpack `v1.3.0-rc.1` & Verify Dependencies

```bash
sha256sum -c lunvex-mail-v1.3.0-rc.1.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.3.0-rc.1.tar.gz -C /opt/lunvex-mail/releases

cd /opt/lunvex-mail/releases/lunvex-mail-v1.3.0-rc.1
sudo composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev

sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.3.0-rc.1
sudo chmod 0755 /opt/lunvex-mail/releases/lunvex-mail-v1.3.0-rc.1 /opt/lunvex-mail/releases/lunvex-mail-v1.3.0-rc.1/public
sudo chmod -R a+rX /opt/lunvex-mail/releases/lunvex-mail-v1.3.0-rc.1/public
```

Ensure `rclone.conf` and `/var/backups/lunvex-mail` POSIX isolation stays intact (`0700`/`0600` `lunvex-backup:lunvex-backup` for `/etc/lunvex-mail/rclone`, `2750 lunvex-backup:lunvex` for `/var/backups/lunvex-mail` and `local/`, `0700 lunvex-backup:lunvex-backup` for `staging/`).

Confirm `/etc/lunvex-mail/.env` defines your real MX hostname:
- `MAIL_HOST=mail.example.test`
- Optional: `MAIL_HOST_IPV6_ENABLED=false` (set `true` only if SMTP/MX intentionally publishes IPv6 `AAAA`).

---

## 4. Switch Symlink, Run Migration `006`, Update Grants & Revoke DDL

```bash
# 1. Grant temporary DDL for migration 006
sudo mariadb -e "GRANT CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW ON lunvex_mail.* TO 'lunvex_app'@'127.0.0.1'; FLUSH PRIVILEGES;"

# 2. Switch release symlink and apply migration 006
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.3.0-rc.1 /opt/lunvex-mail/app
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php

# 3. IMMEDIATELY revoke temporary DDL privileges (keep CRUD only)
sudo mariadb -e "REVOKE CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW ON lunvex_mail.* FROM 'lunvex_app'@'127.0.0.1'; FLUSH PRIVILEGES;"
sudo mariadb -e "SHOW GRANTS FOR 'lunvex_app'@'127.0.0.1';"

# 4. Grant new v1.3.0 least-privilege views/tables to lunvex_ingest and lunvex_postfix
sudo mariadb -e "
GRANT SELECT ON lunvex_mail.owner_domain_permissions TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT ON lunvex_mail.v_ingest_account_state TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON lunvex_mail.owner_storage_usage_counters TO 'lunvex_ingest'@'127.0.0.1';
GRANT SELECT ON lunvex_mail.v_active_postfix_domains TO 'lunvex_postfix'@'127.0.0.1';
FLUSH PRIVILEGES;
"
```

Verify least-privilege grants cleanly:
```bash
sudo mariadb -e "SHOW GRANTS FOR 'lunvex_ingest'@'127.0.0.1'; SHOW GRANTS FOR 'lunvex_postfix'@'127.0.0.1';"
```

---

## 5. Configure Multi-Domain Postfix Lookup (`lunvex-mysql-domains.cf`)

1. Copy `/opt/lunvex-mail/app/deploy/postfix/mysql-domains.cf.template` to `/etc/postfix/lunvex-mysql-domains.cf` (using the same `lunvex_postfix` credentials as `/etc/postfix/lunvex-mysql-recipients.cf`):
   ```bash
   sudo cp /opt/lunvex-mail/app/deploy/postfix/mysql-domains.cf.template /etc/postfix/lunvex-mysql-domains.cf
   # Fill password in /etc/postfix/lunvex-mysql-domains.cf
   sudo chown root:postfix /etc/postfix/lunvex-mysql-domains.cf
   sudo chmod 0640 /etc/postfix/lunvex-mysql-domains.cf
   ```
2. Update `/etc/postfix/main.cf` so virtual mailbox domains resolve dynamically from MariaDB:
   ```ini
   virtual_mailbox_domains = mysql:/etc/postfix/lunvex-mysql-domains.cf
   virtual_mailbox_maps = mysql:/etc/postfix/lunvex-mysql-recipients.cf
   ```
3. Keep `mydestination = localhost` and `virtual_transport = lunvex_pipe:`.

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

## 7. Resume Services & Create Manifest v5 Baseline Backup

```bash
sudo php-fpm8.5 -t && sudo nginx -t   # use php-fpm8.3 -t if running PHP 8.3
sudo systemctl start php8.5-fpm
sudo systemctl reload nginx
sudo systemctl start postfix
sudo postmap -q example.test mysql:/etc/postfix/lunvex-mysql-domains.cf
sudo postqueue -f

sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
sudo systemctl start lunvex-queue-probe.service
sudo systemctl start lunvex-collector.service

# Create a fresh manifest v5 full backup after cutover
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/worker.php --run-now --mode=full
```

---

## 8. Post-Upgrade Acceptance Checklist (`v1.3.0-rc.1`)

1. Hard-reload web UI (`Ctrl+Shift+R`) -> verify `v1.3.0-rc.1`, Service Worker **`lunvex-shell-v1.3.0-rc.1`**, full-width 2-zone **Administration** sidebar (*Overview*, *Users*, *Domains*, ...), and preserved existing Owner account/addresses/collections/messages.
2. Check **Administration -> Domains** (`example.test` marked `Active`, `Primary`, `Default`), optionally test **DNS & setup**, add secondary domains, and test `pending_dns` vs `active` `RCPT TO` routing via Postfix.
3. Check **Administration -> Users**: create a regular `user` account with scoped domain permissions and verify isolated Inbox, `403` on `/api/admin/*`, and dual quota enforcement.
4. Confirm `SHOW GRANTS FOR 'lunvex_app'@'127.0.0.1'` shows CRUD-only runtime privileges (`SELECT, INSERT, UPDATE, DELETE`).

---

## 9. Rollback & Point of No Return (`v1.3.0-rc.1` -> `v1.2.0`)

### Safe Immediate Pre-Expansion Rollback (Before Multi-User / Multi-Domain Use)
Migration `006` only adds new columns/tables/views without deleting `v1.2.0` columns. **Immediately after upgrade**, while only the original single Owner account and primary domain are active:

```bash
sudo systemctl stop postfix lunvex-queue-probe.timer lunvex-collector.timer lunvex-backup-worker.timer lunvex-cleanup.timer php8.5-fpm
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.2.0 /opt/lunvex-mail/app
# In /etc/postfix/main.cf restore single-domain virtual_mailbox_domains if desired:
#   virtual_mailbox_domains = example.test
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/quota-reconcile.php --json
sudo systemctl start php8.5-fpm postfix
sudo systemctl reload nginx
sudo systemctl enable --now lunvex-queue-probe.timer lunvex-collector.timer lunvex-cleanup.timer lunvex-backup-worker.timer
```

### Point of No Return (Once Secondary Users, Domain ACLs, or Secondary Active Domains Exist)
Once regular user accounts (`role = 'user'`), `owner_domain_permissions`, or active secondary domains are in production use, `v1.2.0` cannot manage multiple users, route secondary Postfix domains, or enforce domain ACLs cleanly. Rolling back after that point requires **full Disaster Recovery restoration** of the pre-upgrade `v1.2.0` snapshot (`/var/backups/lunvex-mail/local/pre-v130-rc1-*.tar.gz`) into a clean database during a maintenance window.
