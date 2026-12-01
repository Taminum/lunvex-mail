# Production Cutover & Rollback Plan

This checklist governs switching an existing production mail host to the independent **Lunvex Mail** codebase without dropping in-flight SMTP messages or losing existing mailboxes and pinned mail.

## 1. Pre-Cutover Verification (Isolated Environment)

1. Generate a `lunvex-export-v1` bundle from the legacy database via a separate legacy exporter tool (not stored in this repository).
2. Run dry-run validation against an isolated MariaDB test database:
   ```bash
   LUNVEX_ENV_FILE=/etc/lunvex-mail/.env php bin/import.php /path/to/export-bundle --dry-run
   ```
3. Execute the import into the staging database and verify counts, `expires_at IS NULL` preservation for `never` addresses, UTC timestamps, `address_tombstones`, pinned archive records, and attachment SHA-256 digests.

## 2. Maintenance Window & Queue Preservation

1. **Preserve legacy snapshot:** stop the legacy web interface/API or place Nginx in a maintenance `503` state so no new addresses or pin changes occur during final export.
2. **Temporarily defer incoming SMTP cleanly:** set Postfix `soft_bounce = yes` (or pause local delivery transport / `defer_transports = lunvex_pipe`) while keeping SMTP port `25` listening, or queue incoming mail cleanly in Postfix `deferred` queue instead of rejecting valid active recipients during the short switch window. Never confirm `EX_OK` before durable storage commit.
3. Take a full consistent snapshot of the legacy database and storage directory and run the final delta export into `lunvex-export-v1`.
4. Import the final bundle into the target `lunvex_mail` database via `bin/import.php` and verify counts and `0` errors.
5. Switch `/etc/postfix/` (`main.cf`, `master.cf`, `lunvex-mysql-recipients.cf`), `/etc/php/*/fpm/pool.d/`, `/etc/nginx/sites-enabled/`, and `lunvex-cleanup.timer` to the new Lunvex Mail installation (`nginx -t`, `postfix check`).
6. Remove `soft_bounce` / `defer_transports`, reload Nginx/PHP-FPM/Postfix, and flush queued messages (`postqueue -f`).

## 3. Post-Cutover Smoke Checks

1. Verify owner login, CSRF, address creation/copy, `never` TTL persistence, and attachment downloads.
2. Send external test emails from two independent mail providers to active addresses and verify automatic appearance, OTP extraction, HTML sandbox isolation, and rejection of unknown/paused/expired recipients before `DATA`.
3. Verify outbound sending/relay remains blocked in UI, API, PHP-FPM (`disable_functions = mail`), and Postfix.

## 4. Rollback Strategy (Preserving Newly Received Mail)

If a critical defect is discovered after cutover:

1. **Do not blindly overwrite the host with the pre-cutover snapshot** if new mail or new addresses were created after switchover.
2. First place incoming delivery in temporary defer (`defer_transports` / `soft_bounce = yes`), snapshot `lunvex_mail` (`bin/backup.php --mode=full`) and the Postfix queue (`/var/spool/postfix`), and preserve all newly arrived messages and raw `.eml` files.
3. Restore the previous service configs and DB backup only after exporting any post-cutover messages/addresses so nothing received during live operation is discarded.
