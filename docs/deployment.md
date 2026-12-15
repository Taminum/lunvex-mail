# Deployment Guide (Linux / Ubuntu 24.04 LTS)

> **Recommended Default (`v1.4.2+`):** Most operators should use the one-command Docker installation (`curl -fsSL https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2/install.sh | sudo bash`) documented in [README.md](../README.md) and [docs/docker-operations.md](docker-operations.md). The steps below remain fully supported for native non-containerized Ubuntu installations.

Lunvex Mail is designed to run cleanly alongside other websites on a standard Linux VPS using Nginx, PHP-FPM, MariaDB, and Postfix without requiring Docker, Redis, or Node.js in production.

## 1. System Packages & User Isolation

Install baseline packages on Ubuntu 24.04 LTS (PHP 8.3+ or PHP 8.5 via distribution/Ondrej packages):

```bash
sudo apt update
sudo apt install -y nginx php-fpm php-cli php-mysql php-mbstring php-xml php-intl \
  mariadb-server postfix postfix-mysql composer certbot python3-certbot-nginx
```

Create dedicated unprivileged system users (`lunvex` for web/Postfix ingest/cleanup/collector and `lunvex-backup` for the isolated backup/rclone worker) and directories outside the webroot:

```bash
sudo useradd --system --home-dir /var/lib/lunvex-mail --shell /usr/sbin/nologin lunvex
sudo useradd --system --home-dir /var/backups/lunvex-mail --shell /usr/sbin/nologin lunvex-backup
sudo usermod -aG lunvex lunvex-backup
sudo mkdir -p /opt/lunvex-mail/app /etc/lunvex-mail/rclone /var/lib/lunvex-mail/storage /var/lib/lunvex-mail/sessions /var/log/lunvex-mail /var/backups/lunvex-mail/local /var/backups/lunvex-mail/staging
sudo chown -R lunvex:lunvex /var/lib/lunvex-mail /var/log/lunvex-mail
sudo chown -R lunvex-backup:lunvex /var/backups/lunvex-mail
sudo chown -R lunvex-backup:lunvex-backup /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone
sudo chmod 0750 /var/lib/lunvex-mail /var/lib/lunvex-mail/storage
sudo chmod 2750 /var/backups/lunvex-mail /var/backups/lunvex-mail/local
sudo chmod 0700 /var/lib/lunvex-mail/sessions /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone
```

## 2. Application Code & Dependencies

Deploy application files to `/opt/lunvex-mail/app` and install production dependencies:

```bash
cd /opt/lunvex-mail/app
composer install --no-dev --optimize-autoloader --no-interaction
```

Copy `.env.example` to `/etc/lunvex-mail/.env`, generate strong random credentials and `APP_SECRET` (`openssl rand -hex 32`), and restrict permissions:

```bash
sudo cp /opt/lunvex-mail/app/.env.example /etc/lunvex-mail/.env
sudo chown root:lunvex /etc/lunvex-mail/.env
sudo chmod 0640 /etc/lunvex-mail/.env
```

## 3. MariaDB Provisioning & Migrations

1. Create the `lunvex_mail` database and `lunvex_app` user (`GRANT SELECT, INSERT, UPDATE, DELETE` runtime, plus temporary DDL privileges strictly during initial schema setup/migrations), bind MariaDB strictly to `127.0.0.1`, and run migrations first so all tables and SQL views (`v_active_postfix_domains`, `v_active_postfix_recipients`, `v_ingest_account_state`) exist before revoking temporary DDL:
   ```bash
   sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
   sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/owner.php --username=owner
   ```
2. Apply the least-privilege table/view grants for `lunvex_ingest` and `lunvex_postfix` using `deploy/mariadb/grants.sql.template` with unique passwords.

## 4. DNS Records (Receive-Only)

Configure DNS for your domain (replace `example.test` and `203.0.113.10` with your domain and VPS IPv4):

| Type | Name | Value | Priority |
| --- | --- | --- | --- |
| `A` | `mail` | `203.0.113.10` | — |
| `A` | `temp` | `203.0.113.10` | — |
| `MX` | `@` | `mail.example.test.` | `10` |
| `TXT` | `@` | `v=spf1 -all` | — |
| `TXT` | `_dmarc` | `v=DMARC1; p=reject` | — |

The root domain `@` (`example.test`) remains free for any separate website hosted on the same Nginx instance.

## 5. PHP-FPM, Nginx & TLS

1. Copy `deploy/php-fpm/lunvex-mail.conf.template` to `/etc/php/8.3/fpm/pool.d/lunvex-mail.conf` (adjust PHP version path if using PHP 8.5). Note `disable_functions` disables PHP `mail()`.
2. Copy `deploy/nginx/00-default.conf.template` and `deploy/nginx/lunvex-mail.conf.template` into `/etc/nginx/sites-available/`, customize server names, enable them in `sites-enabled/`, verify `sudo nginx -t`, and obtain TLS certificates with `certbot --nginx -d temp.example.test`.
3. Obtain a TLS certificate for `mail.example.test` (using Certbot webroot/standalone) if enabling inbound STARTTLS on Postfix.

## 6. Postfix Receive-Only Pipe Configuration

1. Install `deploy/postfix/mysql-domains.cf.template` as `/etc/postfix/lunvex-mysql-domains.cf` (`0640 root:postfix`) and `deploy/postfix/mysql-recipients.cf.template` as `/etc/postfix/lunvex-mysql-recipients.cf` (`0640 root:postfix`) with `lunvex_postfix` read-only credentials.
2. Install `deploy/postfix/local-aliases.template` as `/etc/postfix/lunvex-local-aliases` and compile with `sudo postmap /etc/postfix/lunvex-local-aliases`.
3. Merge `deploy/postfix/main.cf.snippet` (including `virtual_mailbox_domains = mysql:/etc/postfix/lunvex-mysql-domains.cf` and `virtual_mailbox_maps = mysql:/etc/postfix/lunvex-mysql-recipients.cf`) into `/etc/postfix/main.cf` and `deploy/postfix/master.cf.snippet` into `/etc/postfix/master.cf`.
4. Ensure inbound TCP `25`, `80`, `443`, and your SSH port are open in the host firewall, and block outbound TCP `25` at the firewall level as defense-in-depth alongside Postfix `default_transport = error:...`.
5. Restart services: `sudo systemctl restart php8.3-fpm nginx postfix` (adjust PHP version path if using PHP 8.5).

## 7. Scheduled Cleanup, Collector, Queue Probe, Backup Worker, Logs & Restore

Enable the systemd timers and logrotate rules (`lunvex-backup-worker.service` runs strictly as `lunvex-backup`, `lunvex-queue-probe.service` runs as `postfix:lunvex` with `SupplementaryGroups=postdrop` and `NoNewPrivileges=true` to publish aggregate queue counts without giving PHP-FPM `sudo`, and `lunvex-cleanup` + `lunvex-collector` run as `lunvex`):

```bash
sudo cp deploy/systemd/lunvex-cleanup.* /etc/systemd/system/
sudo cp deploy/systemd/lunvex-backup-worker.* /etc/systemd/system/
sudo cp deploy/systemd/lunvex-collector.* /etc/systemd/system/
sudo cp deploy/systemd/lunvex-queue-probe.* /etc/systemd/system/
sudo cp deploy/logrotate/lunvex-mail /etc/logrotate.d/lunvex-mail
sudo systemctl daemon-reload
sudo systemctl enable --now lunvex-cleanup.timer lunvex-backup-worker.timer lunvex-collector.timer lunvex-queue-probe.timer
```

Ensure committed storage files remain `2750` (directories) / `0640` (files) group-readable by `lunvex-backup` (`staging/` strictly `0700 lunvex:lunvex`):
```bash
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/storage-permissions.php --apply --group=lunvex --json
```

### Backups & Retention Composition
- **Essential backup (`bin/backup.php --mode=essential`, default):** preserves `owners`, `mail_domains`, `owner_domain_permissions`, `address_collections`, addresses, tombstones, settings, `system_policies`, anti-spam lists/rules, and **pinned archive messages + attachments/EMLs** under manifest **v5**. Transient unpinned temporary mail and volatile `system_events` / `admin_audit_logs` are intentionally excluded.
- **Full snapshot (`bin/backup.php --mode=full`):** includes currently existing unpinned messages in addition to essential data for short-lived maintenance or migration cutovers (excluding diagnostic/audit logs, which rotate separately).
- Store backups off-host with restricted permissions (`2750` `lunvex-backup:lunvex` locally + `0700`/`0600` `lunvex-backup:lunvex-backup` encrypted `rclone crypt`), and verify restore periodically into an isolated test database using `bin/restore.php --from=<dir>`.

## 8. Upgrading Without Data Loss

1. Take an essential or full backup before upgrading, then enter a maintenance window (`systemctl stop postfix lunvex-cleanup.timer` + worker services) to prevent concurrent writes during DDL migrations.
2. Deploy the release directory, run `composer install --no-dev --optimize-autoloader --no-interaction`, update `.env` and SQL grants (`lunvex_ingest` + temporary DDL on `lunvex_app`), and run `bin/migrate.php`.
3. Immediately **revoke temporary DDL privileges** from `lunvex_app`, switch `/opt/lunvex-mail/app`, reload PHP-FPM (`systemctl reload php8.3-fpm` or `php8.5-fpm`), re-enable systemd timers, and resume Postfix. See [UPDATE_HANDOFF.md](../UPDATE_HANDOFF.md) for the exact step-by-step maintenance and rollback playbook.
