# Encrypted Google Drive Backups (`rclone` + `crypt`) & Disaster Recovery

Lunvex Mail uses native database snapshots (`REPEATABLE READ`) paired with private mail files (`manifest.json` + SHA-256 checksums -> `.tar.gz`), uploaded by the isolated background worker (`bin/worker.php`) to an encrypted **`rclone` `crypt` remote** targeting a dedicated Google Drive folder (`Lunvex-Mail/backups`).

**Security & Integrity Guarantees:**
- **No Web Access to Secrets:** `php-fpm` (`lunvex`) never reads `/etc/lunvex-mail/rclone/rclone.conf` (`0700` dir and `0600` file owned exclusively by `lunvex-backup:lunvex-backup`, without `lunvex` group membership), holds no Google OAuth tokens, and never invokes `rclone` directly. Only `/api/admin/*` job rows are queued into MariaDB.
- **Content + Filename Encryption:** `rclone crypt` encrypts both archive contents and filenames before leaving the VPS.
- **Manifest v5 Completeness Verification:** Backups enforce `manifestVersion = 5` covering all required durable tables (`owners`, `mail_domains`, `owner_domain_permissions`, `address_collections`, `mail_addresses`, `address_tombstones`, `app_settings`, `system_policies`, `spam_rules`, `spam_list_entries`, `messages`, `message_attachments`) and recompute both `storage_usage_counters` and per-user `owner_storage_usage_counters` on restore. SHA-256 verification (`bytesIntegrityVerified`) stays separated from schema completeness (`completenessVerified`) and isolated DB restore drills (`restoreDrillTested`). Legacy `v2`–`v4` or incomplete archives are never marked `Verified`, are refused by `--wipe` by default unless explicitly confirmed (`--allow-incomplete`), preserve existing target `address_collections`, `system_policies`, `spam_rules`, and `spam_list_entries` unless overridden (`--overwrite-policies-from-incomplete`), and restore pre-`v1.3.0` owner entities safely without breaking multi-domain defaults.
- **Audit & Security Logs Exclusion Policy:** Volatile diagnostic/audit tables (`system_events`, `admin_audit_logs`) are intentionally **excluded** from regular `essential` and `full` archives so high-volume logs rotate independently without bloating backups or blocking recovery. Retain historical logs separately at OS/DB layer if compliance requires it.
- **No Destructive `sync`:** Immutable per-backup folders (`<backup_uid>/...`) are uploaded via `copyto` + verified before publishing `<backup_uid>.verified.json` last. Failed remote uploads never touch or invalidate valid local backups.
- **Independent 4-Category GFS/Manual Retention & Dual-Anchor Protection:** Retention separates **Scheduled Daily**, **Scheduled Weekly**, **Manual Full**, and **Manual Essential** pools independently across Local (`localKeepDaily`/`localKeepWeekly`/`localKeepManualFull`/`localKeepManualEssential`) and Cloud (`remoteKeepDaily`/`remoteKeepWeekly`/`remoteKeepManualFull`/`remoteKeepManualEssential`), always preserves both the newest verified copy AND newest verified `Full` copy separately for Local and Cloud, protects local archives awaiting pending/failed uploads, preserves unclassified/legacy archives by default, and supports safe read-only preview via `bin/worker.php --retention-dry-run`.

---

## 1. Install `rclone` and Authorize Google Drive OAuth

Install `rclone` from the official package or Debian/Ubuntu repository:

```bash
sudo apt-get update && sudo apt-get install -y rclone
```

Authorize a Google Drive base remote (`gdrive-base`) and wrap it in an encrypted `crypt` remote (`gdrive-crypt`) into the dedicated worker-owned directory `/etc/lunvex-mail/rclone/rclone.conf`:

```bash
sudo mkdir -p /etc/lunvex-mail/rclone
sudo rclone config --config /etc/lunvex-mail/rclone/rclone.conf
```

Recommended remotes inside `/etc/lunvex-mail/rclone/rclone.conf`:
1. **`gdrive-base`** (`type = drive`, `scope = drive.file` or `drive`, restricted to folder `Lunvex-Mail` if desired).
2. **`gdrive-crypt`** (`type = crypt`, `remote = gdrive-base:Lunvex-Mail/backups`, `filename_encryption = standard`, `directory_name_encryption = true`, strong generated `password` and `password2` salt).

> **CRITICAL:** Save your `rclone` `password`, `password2` salt, and client credentials in an offline password manager **outside the VPS**. Without those two `crypt` passwords, encrypted backups on Google Drive cannot be decrypted during disaster recovery.

Set least-privilege permissions so only `root` writes and the `lunvex` worker reads:

```bash
sudo chown -R lunvex-backup:lunvex-backup /etc/lunvex-mail/rclone
sudo chmod 0700 /etc/lunvex-mail/rclone
sudo chmod 0600 /etc/lunvex-mail/rclone/rclone.conf
```
*(Keeping `rclone.conf` inside a dedicated `0700 lunvex-backup:lunvex-backup` directory lets `rclone` atomically refresh OAuth tokens via `temp + rename` while ensuring PHP-FPM `lunvex` has zero filesystem access, even indirectly.)*

Configure `.env` (`/etc/lunvex-mail/.env`, keeping secrets out of Git and webroot):

```ini
RCLONE_REMOTE=gdrive-crypt:Lunvex-Mail/backups
RCLONE_CONFIG=/etc/lunvex-mail/rclone/rclone.conf
```

---

## 2. Enable the Systemd Backup Worker & Verify Destination

Install the worker service and timer:

```bash
sudo useradd --system --home-dir /var/backups/lunvex-mail --shell /usr/sbin/nologin lunvex-backup
sudo usermod -aG lunvex lunvex-backup
sudo mkdir -p /var/backups/lunvex-mail/local /var/backups/lunvex-mail/staging
sudo chown -R lunvex-backup:lunvex /var/backups/lunvex-mail
sudo chown -R lunvex-backup:lunvex-backup /var/backups/lunvex-mail/staging
sudo chmod 2750 /var/backups/lunvex-mail /var/backups/lunvex-mail/local
sudo chmod 0700 /var/backups/lunvex-mail/staging

sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-backup-worker.service /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-backup-worker.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now lunvex-backup-worker.timer

sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/preflight.php --verify-worker --json
```

Run an immediate destination probe as the unprivileged `lunvex` user:

```bash
sudo -u lunvex-backup LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/worker.php --test-remote
```

Or click **Test Google Drive** in **Administration -> Backups**.

---

## 3. Disaster Recovery on a Fresh Host

1. Install MariaDB, PHP 8.3+, `rclone`, and restore `/etc/lunvex-mail/rclone/rclone.conf` under `lunvex-backup:lunvex-backup` (`0700` dir, `0600` file; or recreate `gdrive-crypt` using your backed-up `password` + `password2`).
2. List verified remote archives:
   ```bash
   sudo -u lunvex-backup rclone lsjson --config /etc/lunvex-mail/rclone/rclone.conf gdrive-crypt:Lunvex-Mail/backups
   ```
3. Download and verify the archive SHA-256:
   ```bash
   sudo -u lunvex-backup rclone copyto --config /etc/lunvex-mail/rclone/rclone.conf \
     gdrive-crypt:Lunvex-Mail/backups/<backup_uid>/<backup_uid>.tar.gz \
     /var/backups/lunvex-mail/local/<backup_uid>.tar.gz
   sudo -u lunvex-backup rclone copyto --config /etc/lunvex-mail/rclone/rclone.conf \
     gdrive-crypt:Lunvex-Mail/backups/<backup_uid>/<backup_uid>.tar.gz.sha256 \
     /var/backups/lunvex-mail/local/<backup_uid>.tar.gz.sha256
   (cd /var/backups/lunvex-mail/local && sha256sum -c <backup_uid>.tar.gz.sha256)
   ```
4. Apply migrations onto the clean target DB and restore (running `bin/restore.php` as `root` or `lunvex` in maintenance mode, then fixing ownership):
   ```bash
   sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
   sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/restore.php \
     --from=/var/backups/lunvex-mail/local/<backup_uid>.tar.gz --wipe
   ```
5. Run `bin/preflight.php --verify-db --verify-ingest` (as `lunvex`) and `bin/preflight.php --verify-worker` (as `lunvex-backup`), and smoke-test sign-in before re-enabling external mail delivery.
