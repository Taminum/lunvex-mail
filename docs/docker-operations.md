# Lunvex Mail — Docker Operations & Architecture Guide

Lunvex Mail (`v1.4.2+`) distributes prebuilt multi-container images via **GitHub Container Registry (GHCR)** for **`linux/amd64`**:

- `ghcr.io/taminum/lunvex-mail` — PHP 8.5 FPM application, internal LMTP ingest daemon (`bin/lmtp-ingest.php`), scheduler (`cleanup.php` + `collector.php`), isolated `backup-worker` (`rclone crypt`), ephemeral `migrate`, and `--demo` seeder.
- `ghcr.io/taminum/lunvex-mail-web` — Nginx static assets + FastCGI proxy + pre-TLS fail-closed ACME bootstrap.
- `ghcr.io/taminum/lunvex-mail-postfix` — Receive-only Postfix (`postfix-mysql`) forwarding inbound mail exclusively over internal LMTP (`ingest:2424`), plus non-privileged `queue-probe.php` telemetry.

Separate upstream pinned images: `mariadb:11.8`, `certbot/certbot`, and optional `rspamd/rspamd`.

---

## 1. Security & Network Isolation

Containers are isolated across explicit Docker bridge networks and unprivileged POSIX IDs:

| Network | `internal` | Attached Services | Purpose |
| --- | --- | --- | --- |
| `public_net` | No | `web`, `postfix` | Host ports `80`/`443` and `25` only |
| `egress_net` | No | `backup-worker`, `certbot` | Outbound access for `rclone` cloud backups & ACME HTTP-01 |
| `frontend_net` | **Yes** | `web`, `app`, `scheduler` | Nginx <-> PHP-FPM (`9000`) & `/_internal/fpm-ping` |
| `db_net` | **Yes** | `db`, `app`, `ingest`, `postfix`, `scheduler`, `backup-worker`, `migrate`, `demo-seed` | MariaDB (`3306`) & container-internal `postfix:25` probe |
| `ingest_net` | **Yes** | `postfix`, `ingest`, `demo-seed` | Internal LMTP transport (`ingest:2424`) unreachable from `web` |
| `rspamd_net` | **Yes** | `rspamd`, `ingest`, `app`, `scheduler` | Optional Redis-free HTTP scanning (`rspamd:11333`) |

Key isolation guarantees:
- **Zero `docker.sock` mounting and zero `privileged: true`.**
- **Host secrets stay on disk (`0700` dir, `0600` files) under `./secrets/`** and are mounted read-only under `/run/secrets/*` (never baked into image layers or container `ENV`). Root entrypoint stages container-local copies for `lunvex` (`1001`) under `/run/lunvex-secrets` (`0440 root:lunvex`) without exposing secrets across roles.
- **Database RBAC:** `migrate` runs under an ephemeral **`lunvex_migrator`** role with an `EXIT`/`INT`/`TERM` trap that rebinds SQL views cleanly to `lunvex_app`, revokes all privileges, and locks `lunvex_migrator` even if a migration aborts. Runtime `lunvex_app` holds strictly `SELECT, INSERT, UPDATE, DELETE`.
- **Cloud Backup Credentials:** `lunvex_rclone` (`rclone.conf`) is mounted **only** in `backup-worker` (`lunvex-backup` UID `1002`), never in `app`, `web`, or `ingest`.

---

## 2. TLS Lifecycle (`certbot`, `external_proxy`, `disabled`)

- **`certbot` (default VPS mode):** Until `/etc/letsencrypt/live/<web_host>/fullchain.pem` exists, `web` boots into **`acme-bootstrap`** fail-closed mode: `/.well-known/acme-challenge/` serves `certbot`'s challenge files while all other HTTP paths return **`503 Service Unavailable`** instead of exposing plain HTTP auth/mail traffic. A SHA-256 certificate watcher inside `web` and `postfix` automatically hot-reloads Nginx (`production-https`) and Postfix once Certbot issues or renews certificates, without restarting containers or touching `docker.sock`.
- **`external_proxy`:** Binds Nginx HTTP only to `127.0.0.1:${LUNVEX_PROXY_PORT:-8080}` (`compose.external-proxy.yml`). Point your host Nginx/Caddy/Traefik upstream to `http://127.0.0.1:8080` with `X-Forwarded-For` and `Host` headers preserved, while keeping container `postfix` on host port `25`.
- **`disabled` (`--demo`):** Binds Web UI strictly to `127.0.0.1:18088`, disables host port `25` binding, sets `SESSION_COOKIE_SECURE=false`, and seeds synthetic OTP test messages.

---

## 3. CLI Operations (`lunvex-mail`)

`install.sh` installs `/usr/local/bin/lunvex-mail` (or `~/.local/bin/lunvex-mail` for non-root `--demo`):

```bash
lunvex-mail status                  # Containers, URL, mode, and version
lunvex-mail logs -f [service]       # Tail container logs (app, web, postfix, ingest, backup-worker, certbot)
lunvex-mail doctor                  # Host ports/DNS + preflight (--verify-db & --verify-worker) + TLS check
lunvex-mail tls status              # Inspect certificate subject, SANs, expiry, or PENDING_TLS state
lunvex-mail tls issue               # Issue initial Certbot certificate (or renew existing certs)
lunvex-mail owner <username>        # Create admin user or reset password interactively
lunvex-mail backup --mode=full      # Trigger immediate coordinated backup (--mode=essential|full)
lunvex-mail backup --test-remote    # Verify cloud rclone remote
lunvex-mail restore --from=... --dry-run
lunvex-mail restore --from=... --wipe --yes
lunvex-mail update [--tag 1.4.2]    # Run full backup + DB snapshot, pull images, migrate, verify doctor
lunvex-mail rollback [--restore-db] # Revert to tag & digest lockfile saved before last update
lunvex-mail uninstall               # Stop containers cleanly (ALL data volumes & secrets preserved)
lunvex-mail uninstall --purge --yes # Permanently remove this stack's containers and named volumes
```

---

## 4. Named Volumes & Backup Portability

| Volume | Contents |
| --- | --- |
| `mariadb_data` | MariaDB tables, domains, users, addresses, metadata, policies |
| `lunvex_storage` | Stored `.eml` payloads and extracted attachments |
| `lunvex_backups` | Local verified backups (`local/`) & encrypted upload staging |
| `lunvex_rclone` | Optional `rclone.conf` (`0600 lunvex-backup`) for off-host cloud sync |
| `lunvex_certs` / `lunvex_acme` | Let's Encrypt certs & HTTP-01 webroot challenges |
| `lunvex_extensions` | Optional operator-built `.xpi`/`.zip`/`catalog.json`/`updates.json` |
| `postfix_queue` / `lunvex_sessions` / `lunvex_runtime` | Postfix spool, PHP sessions, probe/heartbeat JSON files |

### Configuring Encrypted Cloud Backups (`rclone`)
Copy your tested `rclone.conf` into the `lunvex_rclone` volume and set `RCLONE_REMOTE` / `RCLONE_CONFIG=/etc/lunvex-mail/rclone/rclone.conf` in `<stack_dir>/.env`, then restart `backup-worker`, `app`, and `scheduler`:

```bash
docker compose --env-file /opt/lunvex-mail/stack/.env -f /opt/lunvex-mail/stack/compose.yml \
  run --rm -T --no-deps --entrypoint sh backup-worker -c 'cat > /etc/lunvex-mail/rclone/rclone.conf' < ./rclone.conf
lunvex-mail restart backup-worker app scheduler
lunvex-mail backup --test-remote
```

### Migrating or Restoring to a New Host
1. Install Lunvex Mail on the target VPS via `install.sh`.
2. Transfer a verified local backup directory/archive (or pull from your encrypted `rclone` remote) into `lunvex_backups` / `/var/backups/lunvex-mail/local/`.
3. Verify and restore with `lunvex-mail restore --from=/var/backups/lunvex-mail/local/<archive> --dry-run` followed by `--wipe` when restoring onto a clean target host.

---

## 5. Firewall & UFW Caveat

Docker manipulates Linux `iptables`/`nftables` `FORWARD` chains directly for published ports (`25`, `80`, `443`). On Ubuntu servers with UFW enabled:
- Allow inbound TCP `25`, `80`, and `443` in UFW (`ufw allow 25,80,443/tcp`).
- Remember that blocking a published container port from external traffic requires either binding to `127.0.0.1` (`--external-proxy` / `--demo`) or filtering in the **`DOCKER-USER`** chain — standard UFW `INPUT` rules alone do not block traffic forwarded into bridged Docker containers.

---

## 6. Pinning Immutable Image Digests (`compose.release-lock.yml`)

Every tagged release publishes exact `sha256` manifest digests in GitHub Release assets (`docker-digests.txt` and `compose.release-lock.yml`). Place `compose.release-lock.yml` inside `<stack_dir>/` (or generate one with `deploy/scripts/pin-compose-digests.sh`) and `lunvex-mail` automatically overlays exact digest pins instead of relying solely on mutable `:tag` lookups.

---

## 7. Native Windows Docker Desktop Demo (`install.ps1` & `lunvex-mail.cmd`)

For Windows 10/11 `x64` users who already run **Docker Desktop** (in **Linux containers** mode), Lunvex Mail provides a native PowerShell installer (`install.ps1`) and CLI wrapper (`deploy/bin/lunvex-mail.ps1` + `lunvex-mail.cmd`) targeting Docker Desktop directly via `docker.exe` without launching a separate WSL distro or secondary Docker Engine.

- **Supported Windows Scope:** Local `--demo` evaluation only (`http://127.0.0.1:18088`). Standalone production VPS, inbound SMTP port `25`, and Certbot ACME remain **Linux-only** (`Ubuntu 24.04 / 26.04 LTS amd64`).
- **PowerShell Compatibility:** Verified on **Windows PowerShell 5.1** and compatible with **PowerShell 7+**. Does not change global Execution Policy, does not call `wsl.exe`, and pins `desktop-linux` via `--context` on every invocation without altering your active `docker context`.
- **Default Paths & Security:** Stack files and secrets live in `%LOCALAPPDATA%\LunvexMail\demo` with strict NTFS ACLs (current user + `SYSTEM` only). Inside Linux containers, `/run/secrets/*` are staged cleanly to `/run/lunvex-secrets/*` (`0440 root:lunvex`) without world-readable modes or root web workers.

### Quick Start & Inspect-First Verification (Windows)

```powershell
# Direct one-liner (defaults to http://127.0.0.1:18088)
irm https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2/install.ps1 | iex

# With custom options without opening browser automatically:
& ([scriptblock]::Create((irm https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2/install.ps1))) -Port 18089 -NoBrowser

# Or inspect locally before running:
Invoke-WebRequest -Uri https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2/install.ps1 -OutFile install.ps1
Get-Content .\install.ps1 | more
powershell -NoProfile -ExecutionPolicy Bypass -File .\install.ps1
```

### Windows CLI Operations (`lunvex-mail.cmd`)

The installer places `lunvex-mail.cmd` + `lunvex-mail.ps1` in `%LOCALAPPDATA%\LunvexMail\bin` and registers it in your user `PATH`:

```powershell
lunvex-mail status
lunvex-mail doctor
lunvex-mail logs -f web
lunvex-mail backup -Mode full
lunvex-mail restore --from=/var/backups/lunvex-mail/local/<archive>.tar.gz --dry-run
lunvex-mail restore --from=/var/backups/lunvex-mail/local/<archive>.tar.gz --wipe -Yes
lunvex-mail update -Tag 1.4.2
lunvex-mail rollback [-RestoreDb] [-Yes]
lunvex-mail uninstall            # Stops containers; preserves data volumes and secrets
lunvex-mail uninstall -Purge     # Confirms and deletes ONLY this demo stack & its volumes
```

### Windows Troubleshooting
- **Docker Desktop not running / Windows containers active:** Start Docker Desktop, wait for `Engine running`, and ensure the tray menu is in **Linux containers** mode.
- **Port conflict (`18088` busy):** `install.ps1` detects active listeners, does not terminate other apps, and prints the next free port (`-Port 18089`).

---

## 8. Removing a Legacy Ubuntu WSL Demo & Safely Compacting `ext4.vhdx`

If you previously tested an older `install.sh --demo` inside a separate Ubuntu WSL distro (`docker.io` / separate Engine) and now use Windows Docker Desktop (`install.ps1`), your old Ubuntu containers remain untouched in that WSL Engine. To reclaim space **without deleting unrelated projects or Docker Desktop volumes**:

1. **Remove ONLY the old `lunvex-mail-demo` stack inside Ubuntu WSL** (skip this if your Ubuntu WSL Engine has nothing important or stop after inspecting `docker ps -a`):
   ```bash
   # Inside Ubuntu WSL terminal (if lunvex-mail CLI is installed):
   lunvex-mail uninstall --purge --yes
   # Or manually targeting ONLY the lunvex-mail-demo project:
   docker compose -p lunvex-mail-demo down -v --remove-orphans
   docker ps -a   # verify your other WSL containers remain untouched
   ```
2. **Optional — Compact WSL2 `ext4.vhdx` disk image cleanly:**
   - First close all Ubuntu WSL shells and run `wsl --shutdown` in elevated PowerShell.
   - Check which distro owns the VHDX under `%LOCALAPPDATA%\Packages\CanonicalGroupLimited...\LocalState\ext4.vhdx` (back it up first if it holds irreplaceable data).
   - Compact safely (Windows Pro/Enterprise Hyper-V cmdlet, or `diskpart` on Home editions):
     ```powershell
     # Run as Administrator AFTER `wsl --shutdown`:
     Optimize-VHD -Path "$env:LOCALAPPDATA\Packages\CanonicalGroupLimited.Ubuntu24.04LTS_*\LocalState\ext4.vhdx" -Mode Full
     ```
     Or via `diskpart`: `select vdisk file="<full_path_to_ext4.vhdx>"`, `attach vdisk readonly`, `compact vdisk`, `detach vdisk`. Do **not** shrink `docker_data.vhdx` while Docker Desktop is running (`Quit Docker Desktop` first if compacting Docker Desktop storage).
