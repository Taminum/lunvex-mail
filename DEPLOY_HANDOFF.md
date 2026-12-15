# Lunvex Mail — VPS Clean Installation & Switchover Handoff

> **Recommended One-Command Docker Install (`v1.4.2+`):** For containerized deployments on Ubuntu `24.04`/`26.04 LTS` (`amd64`), use [install.sh](install.sh) and [docs/docker-operations.md](docs/docker-operations.md). Follow the manual runbook below only if you intentionally run Lunvex Mail directly on host systemd/Postfix/Nginx/PHP-FPM without Docker.

This document is prepared for a dedicated deployment session operating directly on the target Linux VPS. **Legacy data migration is cancelled by owner decision; perform a clean installation of the independent Lunvex Mail codebase on the VPS.**

> **Critical Safety Rules**
> 1. **Full cold snapshot first:** Before replacing or modifying any live services, create a cold backup of existing `/etc/nginx`, `/etc/postfix`, `/etc/php`, `/etc/letsencrypt`, and any prior database/storage outside `/opt/lunvex-mail`.
> 2. **Zero dropped incoming mail during Postfix switchover:** When replacing the legacy mail transport on the live host, keep Postfix port `25` queuing cleanly (`soft_bounce = yes` / temporary queue hold) until `postfix check`, MariaDB schema/view setup, and `lunvex_pipe` verification succeed.
> 3. **Preserve unrelated services:** If the VPS hosts other websites in Nginx or unrelated domains in Postfix/MariaDB, preserve them completely untouched; apply only Lunvex Mail-specific vhost, pool, and domain entries.
> 4. **Strict codebase independence:** Do NOT reuse or copy legacy PHP files, assets, or SQL schemas into `/opt/lunvex-mail/app`. Provision a fresh `lunvex_mail` database via `bin/migrate.php` and a fresh owner account via `bin/owner.php`.

---

## 1. Source Acquisition & Production Install Layout

Deploy from the private repository (`main` / `v1.0.0-rc.1`) or the verified `lunvex-mail-*.tar.gz` release archive built via `./deploy/scripts/package-rc.sh`.

Production directories should stay free of dev/test trees (`tests/`, `docker/`, `.github/`, `prototype/`, `.env`) and dev Composer packages:

```bash
# Option A: unpack verified deployment archive
sha256sum -c lunvex-mail-v1.0.0-rc.1.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.0.0-rc.1.tar.gz -C /opt/lunvex-mail/releases
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.0.0-rc.1 /opt/lunvex-mail/app

# Or Option B: clone clean branch into /opt/lunvex-mail/app (keep .git inaccessible from Nginx public/ root)
cd /opt/lunvex-mail/app
sudo composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
```

---

## 2. System Requirements & Locked Dependencies

### OS & Runtime Stack
- **Linux:** Ubuntu 24.04 LTS (systemd)
- **PHP:** **8.3+** (`^8.3`, verified on **PHP 8.3.6** and **PHP 8.5.13**)
  - Required extensions: `pdo`, `pdo_mysql`, `mbstring`, `fileinfo`, `json`, `xml`, `dom`, `openssl`
  - Recommended extensions: `intl`, `iconv` (`symfony/polyfill-iconv` included)
- **Database:** MariaDB **10.11+** / 11.x (`InnoDB`, `utf8mb4_unicode_ci`, strict UTC timestamps)
- **Web / MTA / TLS:** Nginx, PHP-FPM, Postfix with `postfix-mysql`, Composer 2, Certbot (`python3-certbot-nginx`)
- **Not required in production:** Node.js, Redis, Docker

Install any missing system packages on Ubuntu 24.04 (without breaking pinned/existing ones):

```bash
sudo apt update
sudo apt install -y nginx php-fpm php-cli php-mysql php-mbstring php-xml php-intl \
  mariadb-server postfix postfix-mysql composer certbot python3-certbot-nginx
```

### Locked PHP Runtime Packages (`composer.lock`)
- `zbateson/mail-mime-parser` `4.0.9` (`BSD-2-Clause`)
- `symfony/html-sanitizer` `v7.4.25` (`MIT`)
- Plus transitive dependencies locked in `composer.lock` (see [docs/dependencies.md](docs/dependencies.md) and [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md)).

---

## 3. Baseline Server Audit (Read-Only Before Any Changes)

Capture the existing host configuration before making edits:

```bash
php -v
php -m
systemctl list-units --type=service --state=running | grep -E 'nginx|php|mariadb|mysql|postfix'
sudo nginx -T > /tmp/audit-nginx-before.txt
sudo postconf -n > /tmp/audit-postconf-before.txt
sudo mariadb -e "SELECT VERSION(), @@time_zone, @@system_time_zone; SHOW DATABASES;"
```

Verify:
1. Installed PHP minor version (`/etc/php/8.3/fpm/` vs `/etc/php/8.5/fpm/`).
2. Existing Nginx `default_server` and unrelated websites (`example.test` root vs `<MAIL_WEB_HOST>`).
3. Existing Postfix domains (`mydestination`, `virtual_alias_domains`, `virtual_mailbox_domains`). If unrelated domains exist, **merge** Lunvex settings rather than replacing non-Lunvex domain maps.
4. Existing TLS certificates under `/etc/letsencrypt/live/` for `<MAIL_WEB_HOST>` and `<MAIL_MX_HOST>`.

---

## 4. Cold Backup Before Touching Production

Archive current host service configs and prior DB/files outside `/opt/lunvex-mail` before switching anything:

```bash
STAMP=$(date -u +%Y%m%d-%H%M%S)
SNAP="/var/backups/pre-lunvex-v1-install-${STAMP}"
sudo mkdir -p "${SNAP}" && sudo chmod 0700 "${SNAP}"

sudo mariadb-dump --all-databases --single-transaction --routines --triggers --events > "${SNAP}/mariadb-all.sql"
sudo tar -czf "${SNAP}/etc-services.tar.gz" /etc/nginx /etc/postfix /etc/php /etc/systemd/system /etc/letsencrypt
sha256sum "${SNAP}/"* > "${SNAP}/SHA256SUMS"
```

---

## 5. Filesystem Paths, Ownership & Permissions

Create unprivileged user `lunvex` and isolate private data outside Nginx's `public/` root:

```bash
sudo useradd --system --home-dir /var/lib/lunvex-mail --shell /usr/sbin/nologin lunvex || true
sudo mkdir -p /etc/lunvex-mail /var/lib/lunvex-mail/storage /var/lib/lunvex-mail/sessions /var/log/lunvex-mail /var/backups/lunvex-mail
sudo chown -R root:lunvex /opt/lunvex-mail/app
sudo chmod 0755 /opt/lunvex-mail /opt/lunvex-mail/app /opt/lunvex-mail/app/public
sudo chmod -R a+rX /opt/lunvex-mail/app/public
sudo chown root:lunvex /etc/lunvex-mail && sudo chmod 0750 /etc/lunvex-mail
sudo chown -R lunvex:lunvex /var/lib/lunvex-mail /var/log/lunvex-mail /var/backups/lunvex-mail
sudo chmod 0750 /var/lib/lunvex-mail /var/lib/lunvex-mail/storage /var/backups/lunvex-mail /var/log/lunvex-mail
sudo chmod 0700 /var/lib/lunvex-mail/sessions
```

| Path | Owner : Group | Mode | Purpose & Isolation Note |
| --- | --- | --- | --- |
| `/opt/lunvex-mail/app` | `root:lunvex` | `0755` | Application tree (`public/` readable by Nginx `www-data`; internal dirs blocked by Nginx) |
| `/opt/lunvex-mail/app/public` | `root:lunvex` | `0755` (`0644` files) | Only Nginx `root` (`index.php`, `api.php`, `assets/`, `manifest.webmanifest`, `sw.js`) |
| `/etc/lunvex-mail/.env` | `root:lunvex` | `0640` | Runtime configuration & secrets; unreadable by `www-data` or unrelated sites |
| `/var/lib/lunvex-mail/storage` | `lunvex:lunvex` | `0750` | Private storage for `staging/`, `eml/`, and `attachments/` outside webroot |
| `/var/lib/lunvex-mail/sessions` | `lunvex:lunvex` | `0700` | Dedicated PHP session directory isolated inside `lunvex-mail` FPM pool `open_basedir` |
| `/var/backups/lunvex-mail` | `lunvex:lunvex` | `0750` | Lunvex backups (`--mode=essential` / `--mode=full`) |
| `/var/log/lunvex-mail` | `lunvex:lunvex` | `0750` | PHP-FPM pool error log (`php-fpm.log`) managed via logrotate |
| `/etc/postfix/lunvex-mysql-recipients.cf` | `root:postfix` | `0640` | Read-only MariaDB recipient lookup credentials for Postfix |

---

## 6. Configuration Parameters & Database Provisioning

### 6.1. Environment File (`/etc/lunvex-mail/.env`)

Copy `/opt/lunvex-mail/app/.env.example` to `/etc/lunvex-mail/.env` (`0640 root:lunvex`) and fill production values. Every key below is strictly validated by `LunvexMail\Config\AppConfig`:

| Key | Production Value | Validation / Notes |
| --- | --- | --- |
| `APP_ENV` | `production` | Runtime environment label |
| `APP_DEBUG` | `false` | Never enable `true` in production |
| `APP_URL` | `https://<MAIL_WEB_HOST>` | Base public URL (no trailing slash) |
| `APP_TIMEZONE` | `UTC` | Keep strict `UTC` |
| `APP_SECRET` | `$(openssl rand -hex 32)` | Required >= 32 chars; `replace-with-*` placeholder rejected |
| `MAIL_PRIMARY_DOMAIN` | `<PRIMARY_DOMAIN>` | Receiving domain (normalized lowercase) |
| `MAIL_HOST` | `<MAIL_MX_HOST>` | MX hostname |
| `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_CHARSET` | `127.0.0.1` / `3306` / `lunvex_mail` / `utf8mb4` | Fresh MariaDB database bound to `127.0.0.1` |
| `DB_USER` / `DB_PASSWORD` | `lunvex_app` / unique secret | Used by PHP-FPM web/API and CLI (`migrate`, `owner`, `cleanup`, `backup`, `restore`) |
| `INGEST_DB_USER` / `INGEST_DB_PASSWORD` | `lunvex_ingest` / unique secret | Least-privilege account used by `bin/ingest.php` |
| `STORAGE_PATH` | `/var/lib/lunvex-mail/storage` | Outside `public/` |
| `BACKUPS_PATH` | `/var/backups/lunvex-mail` | Default backup base |
| `LOG_PATH` | `/var/log/lunvex-mail` | Log directory |
| `MAX_MESSAGE_BYTES` | `10485760` | 10 MiB; **must match Postfix `message_size_limit`** |
| `MAX_ATTACHMENT_BYTES` | `2097152` | 2 MiB per attachment |
| `MAX_ATTACHMENTS_PER_MESSAGE` | `20` | MIME safety bound |
| `MAX_MIME_PARTS` / `MAX_MIME_DEPTH` | `100` / `12` | Protection against MIME bombs |
| `MAX_STORAGE_BYTES` | `5368709120` | 5 GiB soft quota (`EX_TEMPFAIL` returned cleanly if exceeded) |
| `STORE_RAW_EML` | `true` | Persist original `.eml` for download and audit |
| `DEFAULT_TTL_PRESET` | `24h` | `10m` / `1h` / `24h` / `7d` / `never` |
| `ALLOW_RANDOM_ADDRESS_GENERATION` | `true` | Enables quick random aliases |
| `LOGIN_MAX_ATTEMPTS` / `LOGIN_LOCKOUT_SECONDS` | `5` / `900` | Persistent DB login lockout |
| `SESSION_NAME` | `lunvex_sid` | Cookie name |
| `SESSION_TTL_SECONDS` | `86400` | Session idle/lifetime window |
| `SESSION_COOKIE_SECURE` | `true` | Require HTTPS |
| `SESSION_COOKIE_SAMESITE` | `Lax` | `Lax` or `Strict` |

Both PHP-FPM (`fastcgi_param LUNVEX_ENV_FILE /etc/lunvex-mail/.env`) and Postfix/systemd (`LUNVEX_ENV_FILE=/etc/lunvex-mail/.env`) pass this path explicitly.

### 6.2. Clean MariaDB Provisioning, Schema Migration & Owner Creation

1. Apply database & user grants from `deploy/mariadb/grants.sql.template` with unique passwords (`lunvex_app` gets temporary DDL + runtime CRUD privileges, `lunvex_ingest` gets scoped mail-write grants). Note: grant `lunvex_postfix` on `v_active_postfix_recipients` *after* step 2 creates the tables/view.
2. Run migrations and initialize the single owner account:
   ```bash
   sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
   sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/owner.php --username=<owner>
   ```
3. Now grant `SELECT ON lunvex_mail.v_active_postfix_recipients TO 'lunvex_postfix'@'127.0.0.1'; FLUSH PRIVILEGES;`.
4. Optionally revoke `CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW` from `lunvex_app` after migrations finish, retaining `SELECT, INSERT, UPDATE, DELETE`.
5. Run read-only compatibility & DB readiness check:
   ```bash
   sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest --json
   ```
   Confirm `"ok": true`, zero missing schema objects, zero errors, and `"visibleDomains": 1`.

*(Note: `bin/import.php` and `docs/migration-format.md` remain available for future `lunvex-export-v1` portability, but are NOT needed or executed for this clean installation.)*

---

## 7. Service Templates & Controlled Cutover Sequence

| Component | Template in Repo | Host Destination & Notes |
| --- | --- | --- |
| PHP-FPM Pool | `deploy/php-fpm/lunvex-mail.conf.template` | `/etc/php/<PHP_VER>/fpm/pool.d/lunvex-mail.conf` (`/run/php/lunvex-mail-fpm.sock`, `user = lunvex`, `disable_functions` disables `mail()`, `open_basedir` confines paths) |
| Default Nginx Catch-all | `deploy/nginx/00-default.conf.template` | Only add if host lacks a `default_server`; drops unknown `Host` requests (`444` / `ssl_reject_handshake on`) |
| Lunvex Nginx Vhost | `deploy/nginx/lunvex-mail.conf.template` | `/etc/nginx/sites-available/lunvex-mail.conf`; replace `temp.example.test` and Let's Encrypt cert paths; keeps `fastcgi_hide_header` deduplication |
| Postfix SQL Lookup | `deploy/postfix/mysql-recipients.cf.template` | `/etc/postfix/lunvex-mysql-recipients.cf` (`0640 root:postfix`), set `lunvex_postfix` password |
| Postfix Service Aliases | `deploy/postfix/local-aliases.template` | `/etc/postfix/lunvex-local-aliases` -> set real domain & run `sudo postmap /etc/postfix/lunvex-local-aliases` |
| Postfix Main/Master | `deploy/postfix/main.cf.snippet`, `master.cf.snippet` | Merge into `/etc/postfix/main.cf` & `/etc/postfix/master.cf` (`lunvex_pipe_destination_recipient_limit = 1`, `default_transport = error:...`, `relay_transport = error:...`, `message_size_limit = 10485760`) |
| Cleanup Timer | `deploy/systemd/lunvex-cleanup.{service,timer}` | `/etc/systemd/system/lunvex-cleanup.{service,timer}` (runs every 60s under `lunvex` with `flock`) |
| Logrotate | `deploy/logrotate/lunvex-mail` | `/etc/logrotate.d/lunvex-mail` |

### Clean Switchover Steps
1. If live services currently listen on `<MAIL_WEB_HOST>` / `:25`, temporarily set `sudo postconf -e "soft_bounce = yes"` and stop legacy web/FPM handlers cleanly so in-flight SMTP isn't rejected erroneously mid-edit.
2. Disable/remove legacy Nginx vhost symlink for `<MAIL_WEB_HOST>` (preserving unrelated sites!), enable `lunvex-mail.conf`, obtain/verify Certbot certificates (`certbot --nginx -d <MAIL_WEB_HOST>` and `<MAIL_MX_HOST>` cert if needed), and validate:
   ```bash
   sudo php-fpm<PHP_VER> -t
   sudo nginx -t
   sudo postfix check
   ```
3. Deactivate any temporary `soft_bounce`: `sudo postconf -e "soft_bounce = no"` and start/reload services:
   ```bash
   sudo systemctl daemon-reload
   sudo systemctl restart php<PHP_VER>-fpm nginx postfix
   sudo systemctl enable --now lunvex-cleanup.timer
   sudo postqueue -f
   ```
4. Check `postqueue -p`, `journalctl -u postfix -u lunvex-cleanup -n 50`, and `/var/log/lunvex-mail/php-fpm.log`.

---

## 8. Post-Install Verification Checklist

```bash
# 1. Preflight & DB health
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest

# 2. Create a temporary test address in the web UI first, then test Postfix SQL lookup:
sudo postmap -q <TEST_ACTIVE_ADDRESS> mysql:/etc/postfix/lunvex-mysql-recipients.cf     # Expect match (exit 0)
sudo postmap -q nonexistent-probe@<PRIMARY_DOMAIN> mysql:/etc/postfix/lunvex-mysql-recipients.cf  # Expect empty (exit 1)

# 3. HTTP security & isolation checks
curl -fsSI https://<MAIL_WEB_HOST>/ | grep -iE 'strict-transport-security|x-frame-options|x-content-type-options|content-security-policy'
curl -s -o /dev/null -w "%{http_code}\n" https://<MAIL_WEB_HOST>/.env                # Expect 404
curl -s -o /dev/null -w "%{http_code}\n" https://<MAIL_WEB_HOST>/src/Bootstrap.php   # Expect 404
curl -s -o /dev/null -w "%{http_code}\n" https://<MAIL_WEB_HOST>/api/addresses       # Expect 401
```

Manual live checks in Firefox:
1. Log in at `https://<MAIL_WEB_HOST>/` (verify dark theme + EN default, RU toggle persistence).
2. Create temporary (`10m` / `1h`) and permanent (`never`) addresses. Send external test mail from outside providers (e.g. Gmail/Yandex), verify live polling, OTP binding card, sandboxed HTML preview, blocked remote trackers, attachment download (`nosniff`), and automatic expiry via `lunvex-cleanup.timer`.
3. Verify receive-only policy: unknown/paused/expired local addresses return `550`, external relay returns `550`/`554`, and outbound sending stays disabled (`default_transport = error:` and FPM `disable_functions = mail`).

---

## 9. Routine Backups, Restore & Safe Rollback

> **CLI Note:** In `bin/backup.php`, `--output=<dir>` is **required** and `--mode=<essential|full>` **must use `=`**.

- **Essential backup** (owner, domains, addresses, tombstones, settings, and pinned archive + `.eml`/attachments):
  ```bash
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
    php /opt/lunvex-mail/app/bin/backup.php --mode=essential --output=/var/backups/lunvex-mail/essential-$(date -u +%Y%m%d-%H%M)
  ```
- **Full snapshot** (also includes transient unpinned temporary messages):
  ```bash
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
    php /opt/lunvex-mail/app/bin/backup.php --mode=full --output=/var/backups/lunvex-mail/full-$(date -u +%Y%m%d-%H%M)
  ```
- **Verified restore:**
  ```bash
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
    php /opt/lunvex-mail/app/bin/restore.php --from=/var/backups/lunvex-mail/<backup-dir> --wipe
  ```

### Safe Rollback Procedure (If Ever Needed Post-Switchover)
1. Hold Postfix delivery first (`sudo postconf -e "soft_bounce = yes"` + pause transport) and stop the `lunvex-mail` FPM pool so no live mail is dropped.
2. Take a full Lunvex snapshot (`bin/backup.php --mode=full --output=/var/backups/lunvex-mail/rollback-$(date -u +%Y%m%d-%H%M%S)`) and copy `/var/spool/postfix` so any post-install received mail is preserved.
3. Restore the pre-install configs from `${SNAP}/etc-services.tar.gz` (and DB from `${SNAP}/mariadb-all.sql` if restoring legacy state), re-enable delivery, and reload `nginx`, `php-fpm`, and `postfix`.
