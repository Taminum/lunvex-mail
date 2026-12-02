# Encrypted Google Drive Backups (`rclone` + `crypt`) & Disaster Recovery

Lunvex Mail uses native database snapshots (`REPEATABLE READ`) paired with private mail files (`manifest.json` + SHA-256 checksums -> `.tar.gz`), uploaded by the isolated background worker (`bin/worker.php`) to an encrypted **`rclone` `crypt` remote** targeting a dedicated Google Drive folder (`Lunvex-Mail/backups`).

**Security Guarantees:**
- **No Web Access to Secrets:** `php-fpm` never reads `/etc/lunvex-mail/rclone.conf`, holds no Google OAuth tokens, and never invokes `rclone` directly. Only `/api/admin/*` job rows are queued into MariaDB.
- **Content + Filename Encryption:** `rclone crypt` encrypts both archive contents and filenames before leaving the VPS.
- **No Destructive `sync`:** Immutable per-backup folders (`<backup_uid>/...`) are uploaded via `copyto` + verified before publishing `<backup_uid>.verified.json` last. Failed remote uploads never touch or invalidate valid local backups.
- **Last-Good Protection:** Retention always preserves at least the newest verified local and newest verified remote backup regardless of count settings.

---

## 1. Install `rclone` and Authorize Google Drive OAuth

Install `rclone` from the official package or Debian/Ubuntu repository:

```bash
sudo apt-get update && sudo apt-get install -y rclone
```

Authorize a Google Drive base remote (`gdrive-base`) and wrap it in an encrypted `crypt` remote (`gdrive-crypt`) in a temporary root/admin config, then move it to `/etc/lunvex-mail/rclone.conf`:

```bash
sudo rclone config --config /etc/lunvex-mail/rclone.conf
```

Recommended remotes inside `/etc/lunvex-mail/rclone.conf`:
1. **`gdrive-base`** (`type = drive`, `scope = drive.file` or `drive`, restricted to folder `Lunvex-Mail` if desired).
2. **`gdrive-crypt`** (`type = crypt`, `remote = gdrive-base:Lunvex-Mail/backups`, `filename_encryption = standard`, `directory_name_encryption = true`, strong generated `password` and `password2` salt).

> **CRITICAL:** Save your `rclone` `password`, `password2` salt, and client credentials in an offline password manager **outside the VPS**. Without those two `crypt` passwords, encrypted backups on Google Drive cannot be decrypted during disaster recovery.

Set least-privilege permissions so only `root` writes and the `lunvex` worker reads:

```bash
sudo chown root:lunvex /etc/lunvex-mail/rclone.conf
sudo chmod 0640 /etc/lunvex-mail/rclone.conf
```

Configure `.env` (`/etc/lunvex-mail/.env`, keeping secrets out of Git and webroot):

```ini
RCLONE_REMOTE=gdrive-crypt:Lunvex-Mail/backups
RCLONE_CONFIG=/etc/lunvex-mail/rclone.conf
```

---

## 2. Enable the Systemd Backup Worker & Verify Destination

Install the worker service and timer:

```bash
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-backup-worker.service /etc/systemd/system/
sudo cp /opt/lunvex-mail/app/deploy/systemd/lunvex-backup-worker.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now lunvex-backup-worker.timer
```

Run an immediate destination probe as the unprivileged `lunvex` user:

```bash
sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/worker.php --test-remote
```

Or click **Test Google Drive** in **Administration -> Backups**.

---

## 3. Disaster Recovery on a Fresh Host

1. Install MariaDB, PHP 8.3+, `rclone`, and restore `/etc/lunvex-mail/rclone.conf` (or recreate `gdrive-crypt` using your backed-up `password` + `password2`).
2. List verified remote archives:
   ```bash
   rclone lsjson --config /etc/lunvex-mail/rclone.conf gdrive-crypt:Lunvex-Mail/backups
   ```
3. Download and verify the archive SHA-256:
   ```bash
   rclone copyto --config /etc/lunvex-mail/rclone.conf \
     gdrive-crypt:Lunvex-Mail/backups/<backup_uid>/<backup_uid>.tar.gz \
     /var/backups/lunvex-mail/<backup_uid>.tar.gz
   rclone copyto --config /etc/lunvex-mail/rclone.conf \
     gdrive-crypt:Lunvex-Mail/backups/<backup_uid>/<backup_uid>.tar.gz.sha256 \
     /var/backups/lunvex-mail/<backup_uid>.tar.gz.sha256
   (cd /var/backups/lunvex-mail && sha256sum -c <backup_uid>.tar.gz.sha256)
   ```
4. Apply migrations onto the clean target DB and restore:
   ```bash
   sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/migrate.php
   sudo -u lunvex LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php /opt/lunvex-mail/app/bin/restore.php \
     --from=/var/backups/lunvex-mail/<backup_uid>.tar.gz --wipe
   ```
5. Run `bin/preflight.php --verify-db --verify-ingest` and smoke-test sign-in before re-enabling external mail delivery.
