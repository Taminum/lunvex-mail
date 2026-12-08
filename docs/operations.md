# Operations & Administration Guide

## 1. Service Control (Linux / systemd)

```bash
sudo systemctl status nginx php8.3-fpm mariadb postfix lunvex-cleanup.timer lunvex-backup-worker.timer lunvex-collector.timer lunvex-queue-probe.timer
sudo systemctl reload nginx php8.3-fpm
sudo systemctl restart postfix
```
*(Replace `php8.3-fpm` with `php8.5-fpm` when running on PHP 8.5, and set `PHP_FPM_SERVICE` in `.env` if needed.)*

To trigger cleanup manually (safe under `flock` concurrency protection):

```bash
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/cleanup.php
```

## 2. Account Management & Password Reset

Public registration and email password reset are intentionally absent. Manage the root Owner account via CLI, and manage regular `user` accounts (creation, domain ACLs, per-user limits, password resets, suspension, session revocation) via **Administration -> Users**:

```bash
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/owner.php --username=owner
```

Resetting any account's password via CLI (`owner`), Admin modal (`user`), or personal settings rotates `password_changed_at` and bumps `auth_epoch`, invalidating older web sessions immediately.

## 3. Diagnosing Mail Delivery & Postfix Queue

1. **Test SQL domain and recipient lookups directly:**
   ```bash
   sudo postmap -q example.test mysql:/etc/postfix/lunvex-mysql-domains.cf
   sudo postmap -q test@example.test mysql:/etc/postfix/lunvex-mysql-recipients.cf
   ```
   Active domains and active, non-expired, permitted recipient addresses return themselves; `pending_dns`/paused/archived domains, unpermitted user addresses, suspended users, paused/expired addresses, or unknown recipients return empty output (exit `1`).

2. **Inspect Postfix queue & logs:**
   ```bash
   postqueue -p
   sudo journalctl -u postfix -n 100 --no-pager
   ```
   Transient storage or database failures cause `bin/ingest.php` to exit with `75` (`EX_TEMPFAIL`), leaving the message safely in Postfix's `deferred` queue until retry or `sudo postqueue -f`.

3. **Verify Nginx & PHP-FPM syntax before reloads:**
   ```bash
   sudo nginx -t && sudo php-fpm8.3 -t
   ```

## 4. Backup & Restore

- **Essential backup** (owner, domains, addresses, tombstones, settings, and pinned messages + files; excludes temporary unpinned mail):
  ```bash
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/backup.php --mode=essential --output=/var/backups/lunvex-mail/daily-$(date -u +%Y%m%d)
  ```
- **Full snapshot** (includes currently existing unpinned temporary messages):
  ```bash
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/backup.php --mode=full --output=/var/backups/lunvex-mail/full-$(date -u +%Y%m%d-%H%M)
  ```
- **Audit/repair POSIX storage permissions (`2750`/`0640` committed, `0700` staging):**
  ```bash
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/storage-permissions.php --check --group=lunvex --json
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/storage-permissions.php --apply --group=lunvex --json
  ```
- **Restore into an isolated/clean database** (manifest v5 + SHA-256 verified; inspect first with `--dry-run`; legacy `v2`–`v4` bundles require `--allow-incomplete` for `--wipe`):
  ```bash
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/restore.php --from=/var/backups/lunvex-mail/local/<backup_uid>.tar.gz --dry-run
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/restore.php --from=/var/backups/lunvex-mail/local/<backup_uid>.tar.gz
  ```

## 5. Hosting Additional Websites on the Same Nginx Server

Lunvex Mail binds strictly to its own `server_name` virtual host (`temp.example.test`) and leaves the root domain (`example.test`) and unknown hosts isolated. To host another site or reverse proxy on the same server:

1. Add a new file in `/etc/nginx/sites-available/another-site.conf` with its own `server_name`, `root` or `proxy_pass http://127.0.0.1:PORT`, logs, and Certbot TLS certificate.
2. Enable it in `/etc/nginx/sites-enabled/`, run `sudo nginx -t`, and `sudo systemctl reload nginx`.
3. Do not share the `lunvex` system user, `/var/lib/lunvex-mail`, or the `lunvex-mail` PHP-FPM pool with unrelated applications.
