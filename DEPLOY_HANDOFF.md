# Lunvex Mail `v1.0.0-rc.1` — VPS Deployment & Cutover Handoff

This document is prepared for a dedicated deployment session operating directly on the target Linux VPS where the existing legacy mail web application, Postfix, Nginx, PHP-FPM, and MariaDB instance are already running.

> **Critical Safety Rules**
> 1. **Zero data loss:** Never overwrite or drop the legacy database, legacy storage, `/etc/postfix`, `/etc/nginx`, or TLS certificates until a full verified backup is stored off to an isolated backup directory AND post-cutover verification succeeds.
> 2. **Zero dropped incoming mail:** Always keep Postfix accepting SMTP port `25` safely or holding messages in its `deferred` queue (`soft_bounce = yes` / transport defer) during the maintenance window — never confirm `EX_OK` (`0`) before durable DB + disk commit.
> 3. **Preserve unrelated services:** If the VPS hosts other websites in Nginx or unrelated domains in Postfix/MariaDB, preserve them untouched; merge only Lunvex Mail-specific virtual hosts, pools, and domain mappings.
> 4. **Strict codebase independence:** Do NOT copy legacy PHP code, legacy assets, or legacy HTML templates into `/opt/lunvex-mail/app`. Legacy data enters solely via the validated neutral bundle format `lunvex-export-v1`.

---

## 1. Release Candidate Artifact & Local Verification

- **Git release tag:** `v1.0.0-rc.1`
- **Release bundle archive (generated locally into `dist/`, excluded from Git):**
  - `lunvex-mail-v1.0.0-rc.1.tar.gz`
  - `lunvex-mail-v1.0.0-rc.1.tar.gz.sha256`
- Production bundle excludes `tests/`, `docker/`, `.github/`, `prototype/`, `.git/`, `.env`, and dev-only Composer dependencies (`phpunit/*`).

Before extracting on the target VPS, verify integrity and unpack to `/opt/lunvex-mail/app` (or a versioned directory `/opt/lunvex-mail/releases/v1.0.0-rc.1` symlinked to `/opt/lunvex-mail/app`):

```bash
sha256sum -c lunvex-mail-v1.0.0-rc.1.tar.gz.sha256
sudo mkdir -p /opt/lunvex-mail/releases
sudo tar -xzf lunvex-mail-v1.0.0-rc.1.tar.gz -C /opt/lunvex-mail/releases
sudo ln -sfn /opt/lunvex-mail/releases/lunvex-mail-v1.0.0-rc.1 /opt/lunvex-mail/app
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

Install missing system packages on Ubuntu 24.04 (skip packages already present with pinned versions):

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

Capture the current host state before designing the cutover diff:

```bash
php -v
php -m
systemctl list-units --type=service --state=running | grep -E 'nginx|php|mariadb|mysql|postfix'
sudo nginx -T > /tmp/audit-nginx-before.txt
sudo postconf -n > /tmp/audit-postconf-before.txt
sudo mariadb -e "SELECT VERSION(), @@time_zone, @@system_time_zone; SHOW DATABASES;"
```

Check especially:
1. Which PHP minor version is installed (`/etc/php/8.3/fpm/` vs `/etc/php/8.5/fpm/`).
2. Whether `/etc/nginx/sites-enabled/` already contains an `00-default` catch-all block or unrelated domains (`example.test` root website vs `temp.example.test` mail web UI).
3. Whether Postfix currently handles any non-Lunvex domains (`mydestination`, `virtual_alias_domains`, `virtual_mailbox_domains`). If other domains exist on Postfix, **merge** Lunvex settings instead of blindly replacing `virtual_mailbox_domains` or `mydestination`.
4. Exact existing SSL certificate paths under `/etc/letsencrypt/live/...` for both the web UI host (`<MAIL_WEB_HOST>`) and MX mail host (`<MAIL_HOST>`).

---

## 4. Filesystem Paths, Ownership & Permissions

Create an isolated system user `lunvex` and separate private runtime data cleanly from the webroot (`/opt/lunvex-mail/app/public`):

```bash
sudo useradd --system --home-dir /var/lib/lunvex-mail --shell /usr/sbin/nologin lunvex || true
sudo mkdir -p /etc/lunvex-mail /var/lib/lunvex-mail/storage /var/lib/lunvex-mail/sessions /var/log/lunvex-mail /var/backups/lunvex-mail
sudo chown -R root:lunvex /opt/lunvex-mail/releases/lunvex-mail-v1.0.0-rc.1
sudo chmod 0755 /opt/lunvex-mail /opt/lunvex-mail/releases /opt/lunvex-mail/app /opt/lunvex-mail/app/public
sudo chmod -R a+rX /opt/lunvex-mail/app/public
sudo chmod 0750 /etc/lunvex-mail
sudo chown root:lunvex /etc/lunvex-mail
sudo chown -R lunvex:lunvex /var/lib/lunvex-mail /var/log/lunvex-mail /var/backups/lunvex-mail
sudo chmod 0750 /var/lib/lunvex-mail /var/lib/lunvex-mail/storage /var/backups/lunvex-mail /var/log/lunvex-mail
sudo chmod 0700 /var/lib/lunvex-mail/sessions
```

| Path | Owner : Group | Mode | Purpose & Isolation Note |
| --- | --- | --- | --- |
| `/opt/lunvex-mail/app` | `root:lunvex` | `0755` | Application tree (`public/` readable by Nginx `www-data`; internal `src/`, `bin/`, `vendor/`, `migrations/` blocked by Nginx) |
| `/opt/lunvex-mail/app/public` | `root:lunvex` | `0755` (`0644` files) | Only Nginx `root`; exposes `index.php`, `api.php`, `assets/`, `manifest.webmanifest`, `sw.js` |
| `/etc/lunvex-mail/.env` | `root:lunvex` | `0640` | Runtime configuration & secrets; unreadable by `www-data` or other sites |
| `/var/lib/lunvex-mail/storage` | `lunvex:lunvex` | `0750` | Private storage for `staging/`, `eml/`, and `attachments/` outside webroot |
| `/var/lib/lunvex-mail/sessions` | `lunvex:lunvex` | `0700` | Dedicated PHP session directory isolated inside `lunvex-mail` FPM pool `open_basedir` |
| `/var/backups/lunvex-mail` | `lunvex:lunvex` | `0750` | Lunvex backup bundles (`--mode=essential` / `--mode=full`) |
| `/var/log/lunvex-mail` | `lunvex:lunvex` | `0750` | PHP-FPM pool error log (`php-fpm.log`) rotated via logrotate |
| `/etc/postfix/lunvex-mysql-recipients.cf` | `root:postfix` | `0640` | Read-only MariaDB recipient lookup credentials for Postfix |

---

## 5. Configuration Parameters & Service Templates

### 5.1. Environment File (`/etc/lunvex-mail/.env`)

Copy `/opt/lunvex-mail/app/.env.example` to `/etc/lunvex-mail/.env` (`0640 root:lunvex`) and set real values. All keys below are parsed and strictly validated by `LunvexMail\Config\AppConfig`:

| Key | Example / Recommended Production Value | Validation / Notes |
| --- | --- | --- |
| `APP_ENV` | `production` | Runtime environment label |
| `APP_DEBUG` | `false` | Never enable `true` in production |
| `APP_URL` | `https://<MAIL_WEB_HOST>` | Base public URL (no trailing slash) |
| `APP_TIMEZONE` | `UTC` | Keep strict `UTC` across DB and app |
| `APP_SECRET` | `$(openssl rand -hex 32)` | Required; minimum 32 chars, placeholder `replace-with-*` is rejected |
| `MAIL_PRIMARY_DOMAIN` | `<PRIMARY_DOMAIN>` | Normalized domain for mailbox creation (e.g. `example.test`) |
| `MAIL_HOST` | `<MAIL_MX_HOST>` | MX hostname (e.g. `mail.example.test`) |
| `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_CHARSET` | `127.0.0.1` / `3306` / `lunvex_mail` / `utf8mb4` | Target MariaDB instance bound to loopback |
| `DB_USER` / `DB_PASSWORD` | `lunvex_app` / unique secret | Used by PHP-FPM web/API and CLI tools (`migrate`, `owner`, `cleanup`, `backup`, `restore`, `import`) |
| `INGEST_DB_USER` / `INGEST_DB_PASSWORD` | `lunvex_ingest` / unique secret | Least-privilege account used by `bin/ingest.php` |
| `STORAGE_PATH` | `/var/lib/lunvex-mail/storage` | Must be outside `public/` |
| `BACKUPS_PATH` | `/var/backups/lunvex-mail` | Default base directory |
| `LOG_PATH` | `/var/log/lunvex-mail` | Application log directory |
| `MAX_MESSAGE_BYTES` | `10485760` | 10 MiB; **must match Postfix `message_size_limit`** |
| `MAX_ATTACHMENT_BYTES` | `2097152` | 2 MiB per attachment |
| `MAX_ATTACHMENTS_PER_MESSAGE` | `20` | MIME safety bound |
| `MAX_MIME_PARTS` / `MAX_MIME_DEPTH` | `100` / `12` | Protection against MIME bombs |
| `MAX_STORAGE_BYTES` | `5368709120` | 5 GiB soft quota (`EX_TEMPFAIL` returned cleanly if exceeded) |
| `STORE_RAW_EML` | `true` | Persist original `.eml` for `.eml` download and audit |
| `DEFAULT_TTL_PRESET` | `24h` | One of `10m`, `1h`, `24h`, `7d`, `never` |
| `ALLOW_RANDOM_ADDRESS_GENERATION` | `true` | Enables quick random aliases |
| `LOGIN_MAX_ATTEMPTS` / `LOGIN_LOCKOUT_SECONDS` | `5` / `900` | Persistent DB login lockout (`auth_rate_limits`) |
| `SESSION_NAME` | `lunvex_sid` | Cookie name |
| `SESSION_TTL_SECONDS` | `86400` | Session idle/lifetime window |
| `SESSION_COOKIE_SECURE` | `true` | Require HTTPS in production |
| `SESSION_COOKIE_SAMESITE` | `Lax` | `Lax` or `Strict` |

Note: both PHP-FPM (`fastcgi_param LUNVEX_ENV_FILE /etc/lunvex-mail/.env`) and Postfix/systemd (`LUNVEX_ENV_FILE=/etc/lunvex-mail/.env`) pass this exact path so `.env` never lives inside the web directory.

### 5.2. MariaDB Provisioning (`deploy/mariadb/grants.sql.template`)

Provision database `lunvex_mail` and the three least-privilege accounts:
1. Create database & `lunvex_app` first with runtime CRUD + initial migration DDL (`CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW`), plus `lunvex_ingest`.
2. Run initial schema migrations before granting `v_active_postfix_recipients` to `lunvex_postfix`:
   ```bash
   sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
   ```
3. Grant `SELECT ON lunvex_mail.v_active_postfix_recipients TO 'lunvex_postfix'@'127.0.0.1'` (otherwise `ERROR 1146` occurs if run before `001_initial_schema.sql`).
4. Optionally revoke `CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW` from `lunvex_app` after migrations finish, retaining `SELECT, INSERT, UPDATE, DELETE`.

### 5.3. PHP-FPM, Nginx, Postfix, Systemd, Logrotate Templates

| Component | Template in Repo | Target Host Destination & Adjustments Needed |
| --- | --- | --- |
| PHP-FPM Pool | `deploy/php-fpm/lunvex-mail.conf.template` | `/etc/php/<PHP_VER>/fpm/pool.d/lunvex-mail.conf` (verify socket `/run/php/lunvex-mail-fpm.sock`, `user = lunvex`, `disable_functions` disables `mail()`, `open_basedir` confines to `/opt/lunvex-mail/app:/etc/lunvex-mail:/var/lib/lunvex-mail:/tmp`) |
| Default Nginx Catch-all | `deploy/nginx/00-default.conf.template` | Check if host already has a `default_server` on `80`/`443` before adding; drops unknown `Host` requests with `444` / `ssl_reject_handshake on` |
| Lunvex Nginx Vhost | `deploy/nginx/lunvex-mail.conf.template` | `/etc/nginx/sites-available/lunvex-mail.conf`; replace `temp.example.test` and Let's Encrypt certificate paths; keeps `location = /`, `location = /api`, `location ^~ /api/`, `location / { return 404; }`, `fastcgi_hide_header` security header deduplication |
| Postfix SQL Lookup | `deploy/postfix/mysql-recipients.cf.template` | `/etc/postfix/lunvex-mysql-recipients.cf` (`0640 root:postfix`), set `lunvex_postfix` password |
| Postfix Service Aliases | `deploy/postfix/local-aliases.template` | `/etc/postfix/lunvex-local-aliases` -> replace domain & compile with `sudo postmap /etc/postfix/lunvex-local-aliases` |
| Postfix Main/Master | `deploy/postfix/main.cf.snippet`, `master.cf.snippet` | Merge carefully into `/etc/postfix/main.cf` & `/etc/postfix/master.cf` (`lunvex_pipe_destination_recipient_limit = 1`, `default_transport = error:...`, `relay_transport = error:...`, `message_size_limit = 10485760`, STARTTLS cert paths) |
| Cleanup Timer | `deploy/systemd/lunvex-cleanup.{service,timer}` | `/etc/systemd/system/lunvex-cleanup.{service,timer}` (runs every 60s under `lunvex` with `flock` locking) |
| Logrotate | `deploy/logrotate/lunvex-mail` | `/etc/logrotate.d/lunvex-mail` |

---

## 6. Exporting Legacy Data & Validating Import (`lunvex-export-v1`)

To preserve independence between codebases, run a **temporary read-only exporter script locally on the VPS** tailored to the legacy schema (do NOT store that legacy script inside `/opt/lunvex-mail/app` or commit it to the repository).

### 6.1. Target Export Layout & JSON Contract

Produce an output directory (e.g. `/var/backups/legacy-export-staging/` or `/var/backups/legacy-export-final/` with mode `0750`):

```text
export-bundle/
  bundle.json
  files/
    eml/...
    attachments/...
```

Fields expected by `LunvexMail\Migration\ImportService`:
- `format`: must be `"lunvex-export-v1"`.
- `exportedAtUtc`: ISO-8601 UTC string (e.g. `"2026-12-02T01:00:00Z"`).
- `owner` (optional if provisioned via `bin/owner.php` beforehand):
  - `{ "username": "<existing_username>", "passwordHash": "<existing_$argon2id$_or_$2y$_hash>" }`
  - Note: if an owner already exists in `lunvex_mail.owners`, `bin/import.php` uses that owner cleanly. `ImportService` verifies PHP `password_verify()`-compatible hashes (`$argon2id$...` or `$2y$...`); if the legacy system used an incompatible scheme, omit `passwordHash` and set the password cleanly via `bin/owner.php --username=<owner>`.
- `domains`: array of `{ "domain": "<domain>", "isActive": true, "isPrimary": true }`.
- `addresses`: array of objects:
  - `fullAddress`, `domain`, `localPart`
  - `siteDomain` (`string|null`)
  - `ttlPreset`: strictly one of `"10m" | "1h" | "24h" | "7d" | "never"`
  - `status`: `"active" | "paused" | "deleted"`
  - `createdAtUtc` (`string`, UTC), `pausedAtUtc` (`string|null`), `deletedAtUtc` (`string|null`)
  - `expiresAtUtc` (`string|null`): **must be strictly `null` when `ttlPreset === "never"`**.
- `tombstones`: array of `{ "fullAddress", "domain", "reason": "issued|expired|deleted|reserved", "recordedAtUtc" }`.
- `messages`: array of objects:
  - `externalKey` (`string`, deterministic stable ID across exports so repeated runs deduplicate via `sha256("import|" + externalKey)`)
  - `recipientAddress` (must exist in `addresses` or target `mail_addresses`)
  - `envelopeSender`, `senderAddress`, `senderName`, `headerTo`, `headerCc`, `messageIdHeader`
  - `subject`, `textBody`, `rawHtmlBody`, `rawHeaders`
  - `rawEmlRelPath` (`string|null`, relative under `files/`), `rawEmlSha256` (`string|null`, lowercase hex)
  - `otpCode`, `otpContext`, `category` (`"otp"|"account"|"orders"|"notifications"|"other"`), `isRead`, `isPinned`
  - `sentAtUtc` (`string|null`), `receivedAtUtc` (`string`, UTC)
  - `attachments`: array of `{ "filename", "mimeType", "sizeBytes", "sha256", "contentId", "isInline", "relPath" }` (`relPath` strictly relative inside `files/`, no `..`).
- **Settings note:** UI preferences (`theme`, `locale`, `defaultTtl`, `soundEnabled`, `desktopNotifications` in `app_settings`) are not part of `lunvex-export-v1`; new installs default to `dark`, `en`, `24h` and can be adjusted in the Settings menu after login.

### 6.2. Pre-Cutover Compatibility & Dry-Run Verification (Non-Destructive)

Stage against a fresh/test `lunvex_mail` database BEFORE touching live Nginx/Postfix routing:

```bash
# 1. Verify PHP extensions, .env validity, storage/backup/log dirs, and MariaDB schema + ingest user
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest

# 2. Dry-run import validates JSON schema, UTC timestamps, paths, and SHA-256 digests without writing DB/storage
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/import.php /var/backups/legacy-export-staging --dry-run

# 3. Execute real import into clean staging/target lunvex_mail DB
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/import.php /var/backups/legacy-export-staging

# 4. Re-run import on same bundle to verify idempotency (messagesCreated=0, errors=[])
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/import.php /var/backups/legacy-export-staging

# 5. Reconcile counts and confirm zero broken 'never' TTL rows (neverWithoutNullExpiresAt === 0)
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest
```

Check `addressesTotal`, `addressesPermanent`, `activePostfixViewRows`, `tombstones`, `messagesTotal`, `messagesPinned`, `attachmentsTotal`, and `invariants.neverWithoutNullExpiresAt === 0` against the legacy database totals.

---

## 7. Mandatory Backups & Native Backup/Restore Commands

### 7.1. Cold Pre-Cutover Snapshot (Before Modifying Live Services)

Create `/var/backups/pre-lunvex-v1-cutover` (`0700 root:root`) and archive everything untouched first:

```bash
STAMP=$(date -u +%Y%m%d-%H%M%S)
SNAP="/var/backups/pre-lunvex-v1-cutover-${STAMP}"
sudo mkdir -p "${SNAP}" && sudo chmod 0700 "${SNAP}"

# Dump all databases cleanly in one consistent snapshot
sudo mariadb-dump --all-databases --single-transaction --routines --triggers --events > "${SNAP}/mariadb-all.sql"

# Archive live service configs and legacy application directory/storage
sudo tar -czf "${SNAP}/etc-services.tar.gz" /etc/nginx /etc/postfix /etc/php /etc/systemd/system /etc/letsencrypt
sudo tar -czf "${SNAP}/legacy-app-data.tar.gz" <LEGACY_APP_AND_STORAGE_PATHS>
sha256sum "${SNAP}/"* > "${SNAP}/SHA256SUMS"
```

### 7.2. Ongoing Lunvex Backup & Verified Restore CLI

> **Note on PHP `getopt` syntax:** `--output=<dir>` is **required** (`bin/backup.php`), and `--mode=<essential|full>` **must use `=`** (not space).

- **Essential backup** (owner, domains, addresses, tombstones, settings, and pinned archive messages + `.eml`/attachments; omits unpinned temporary mail):
  ```bash
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
    php /opt/lunvex-mail/app/bin/backup.php --mode=essential --output=/var/backups/lunvex-mail/essential-$(date -u +%Y%m%d-%H%M)
  ```
- **Full snapshot** (also includes current transient unpinned messages):
  ```bash
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
    php /opt/lunvex-mail/app/bin/backup.php --mode=full --output=/var/backups/lunvex-mail/full-$(date -u +%Y%m%d-%H%M)
  ```
- **Restore (SHA-256 verified before touching DB/storage):**
  ```bash
  sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
    php /opt/lunvex-mail/app/bin/restore.php --from=/var/backups/lunvex-mail/<backup-dir> --wipe
  ```

---

## 8. Controlled Maintenance Cutover Procedure

Perform during a brief planned maintenance window:

1. **Freeze legacy web writes:** Stop legacy web access (set Nginx maintenance `503` on `<MAIL_WEB_HOST>` or stop legacy FPM pool) so no new addresses or pin changes occur after final export.
2. **Hold incoming SMTP safely in Postfix queue (never drop mail):**
   ```bash
   sudo postconf -e "soft_bounce = yes"
   # If legacy transport already pipes to legacy script, temporarily defer local/virtual delivery:
   sudo postconf -e "defer_transports = virtual local"
   sudo systemctl reload postfix
   ```
   Incoming external SMTP sessions remain accepted/safely queued or soft-deferred rather than bounced (`4xx`).
3. **Final backup & final delta export:** Take pre-cutover snapshot (Section 7.1), export final `lunvex-export-v1` bundle, verify with `--dry-run`, import into `lunvex_mail`, and verify counts via `bin/preflight.php --verify-db --verify-ingest`.
   - If the owner password hash was not imported or needs updating, run:
     ```bash
     sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/owner.php --username=<owner>
     ```
4. **Install new service configurations:**
   - Install PHP-FPM pool `/etc/php/<PHP_VER>/fpm/pool.d/lunvex-mail.conf` and run `sudo php-fpm<PHP_VER> -t`.
   - Install Nginx virtual host `/etc/nginx/sites-available/lunvex-mail.conf` (and verify catch-all / TLS certs + unrelated vhosts), run `sudo nginx -t`.
   - Install `/etc/postfix/lunvex-mysql-recipients.cf`, `/etc/postfix/lunvex-local-aliases` (+ `postmap`), and updated `/etc/postfix/main.cf` & `/etc/postfix/master.cf`; run `sudo postfix check`.
   - Install `/etc/systemd/system/lunvex-cleanup.{service,timer}` and `/etc/logrotate.d/lunvex-mail`; run `sudo systemctl daemon-reload`.
5. **Switch & un-defer:**
   ```bash
   sudo postconf -e "soft_bounce = no"
   sudo postconf -# defer_transports   # or restore clean empty defer_transports
   sudo systemctl reload php<PHP_VER>-fpm nginx
   sudo systemctl restart postfix
   sudo systemctl enable --now lunvex-cleanup.timer
   sudo postqueue -f
   ```
6. **Monitor queue & logs immediately:**
   ```bash
   postqueue -p
   sudo journalctl -u postfix -u lunvex-cleanup -n 80 --no-pager
   sudo tail -n 50 /var/log/lunvex-mail/php-fpm.log
   ```

---

## 9. Post-Cutover Verification Checklist

Run every verification command before signing off cutover:

```bash
# 1. Preflight & DB invariants
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-db --verify-ingest

# 2. Postfix recipient lookup map (replace with one real active address and one non-existent address)
sudo postmap -q <ACTIVE_ADDRESS> mysql:/etc/postfix/lunvex-mysql-recipients.cf     # Expect: <ACTIVE_ADDRESS> (exit 0)
sudo postmap -q nonexistent-probe@<PRIMARY_DOMAIN> mysql:/etc/postfix/lunvex-mysql-recipients.cf  # Expect: empty (exit 1)

# 3. Direct pipe smoke check (optional test against a temporary address, or inspect live mail)
sudo systemctl status nginx php<PHP_VER>-fpm mariadb postfix lunvex-cleanup.timer

# 4. Web isolation & HTTP security checks (replace <MAIL_WEB_HOST>)
curl -fsSI https://<MAIL_WEB_HOST>/ | grep -iE 'strict-transport-security|x-frame-options|x-content-type-options|content-security-policy'
curl -s -o /dev/null -w "%{http_code}\n" https://<MAIL_WEB_HOST>/.env                # Expect 404
curl -s -o /dev/null -w "%{http_code}\n" https://<MAIL_WEB_HOST>/src/Bootstrap.php   # Expect 404
curl -s -o /dev/null -w "%{http_code}\n" https://<MAIL_WEB_HOST>/api/addresses       # Expect 401
```

Manual live functional checks:
1. Open `https://<MAIL_WEB_HOST>/` in **Firefox**: verify default dark theme, sign in as owner, confirm migrated addresses, `never` addresses, pinned archive messages, and attachments open cleanly.
2. Create a temporary test address (`10m` or `1h`), send real external emails from independent providers (e.g., Gmail/Yandex) to verify live delivery, OTP extraction, HTML sandbox isolation (`remoteResourcesBlocked`), attachment download (`Content-Disposition: attachment` + `X-Content-Type-Options: nosniff`), and auto-expiration via `lunvex-cleanup.timer`.
3. Verify receive-only boundary: test SMTP RCPT rejection for unknown/paused/expired local addresses (`550`), external relay denial (`550`/`554`), and confirm outbound mail (`mail()` in PHP-FPM and `default_transport = error:` in Postfix) stays blocked.
4. Check firewall rules: inbound TCP `25`, `80`, `443` open; MariaDB `3306` bound strictly to `127.0.0.1`; outbound TCP `25` blocked if host firewall allows.

---

## 10. Safe Rollback Procedure (Preserving Post-Cutover Mail)

If a critical production regression requires reverting after live traffic has resumed:

1. **Do NOT blindly overwrite the database or `/var/spool/postfix` with the pre-cutover backup**, or any new addresses created and emails received after cutover will be destroyed.
2. **Place Postfix in safe queue hold & stop live web writes first:**
   ```bash
   sudo postconf -e "soft_bounce = yes"
   sudo postconf -e "defer_transports = lunvex_pipe virtual local"
   sudo systemctl reload postfix
   # Place Nginx virtual host in temporary 503 maintenance or stop php-fpm pool lunvex-mail
   ```
3. **Preserve all post-cutover data & queued messages:**
   ```bash
   sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env \
     php /opt/lunvex-mail/app/bin/backup.php --mode=full --output=/var/backups/lunvex-mail/rollback-capture-$(date -u +%Y%m%d-%H%M%S)
   sudo cp -a /var/spool/postfix "/var/backups/postfix-spool-rollback-$(date -u +%Y%m%d-%H%M%S)"
   ```
4. **Restore legacy configs & services** from `${SNAP}/etc-services.tar.gz` and `${SNAP}/mariadb-all.sql` (ONLY after capturing the full rollback snapshot above), clear `defer_transports` / `soft_bounce = no`, reload `nginx`/`php-fpm`/`postfix`, and import/reconcile any newly received messages from `/var/backups/lunvex-mail/rollback-capture-*` into the restored environment.
