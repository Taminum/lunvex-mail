# Security Policy

## Supported Scope

Security fixes target the current `main` branch and the `1.4.x` release line.

## Reporting a Vulnerability

Please **do not** report security vulnerabilities through public GitHub issues, pull requests, or public discussions.

To report a security issue privately:
1. Open the repository's **Security** tab and submit a **Private vulnerability report** (GitHub Security Advisories), or contact the maintainer through an established private channel if Private Vulnerability Reporting is unavailable on your mirror/fork.
2. Include a clear description of the issue, affected component (e.g., `bin/ingest.php`, HTML sanitizer, auth/CSRF, Postfix/Nginx templates, `extension/`), reproduction steps using synthetic data, and impact assessment. Please do not include real credentials, private emails, or unredacted server configuration files.

## Security Design Principles

- **Receive-only & strict multi-user isolation:** no public registration, no outbound mail sending, no administrator impersonation or access to other users' addresses/messages/attachments, strict `owner_id` ownership checks (`404` cross-owner blocking, `403 ADMIN_REQUIRED` on `/api/admin/*` for regular users), and least-privilege Postfix ingest isolation (`v_ingest_account_state` excluding password hashes).
- **Trusted routing boundary:** delivery routes strictly by the Postfix SMTP envelope recipient, never by untrusted `To`/`Cc`/`Delivered-To` headers.
- **Defense in depth for HTML emails:** server-side allowlist sanitization plus opaque sandboxed `iframe` (`sandbox` without `allow-scripts` or `allow-same-origin`), strict CSP, disabled remote resource loading by default (with neutral blocked placeholders and suppressed `1x1` tracking pixels), per-request nonce-protected `importmap`, and `Content-Disposition: attachment` + `X-Content-Type-Options: nosniff` for downloads.
- **Least-privilege operations & backup encryption:** PHP-FPM never invokes arbitrary shells, `systemctl`, `postconf`, or `rclone`, and never reads Google Drive OAuth tokens or `rclone crypt` passwords (isolated under `/etc/lunvex-mail/rclone/rclone.conf` owned `0700`/`0600` by dedicated `lunvex-backup` without shared group access for PHP-FPM). Destructive restores, manual cleanup runs, and secondary session revocation require fresh owner password reauthentication.
- **No secrets in repository or logs:** credentials, session tokens, email bodies, and OTP codes are excluded from Git, `.env.example`, `admin_audit_logs`, and `system_events` via automated redaction.
- **Anti-spam integrity:** header `From` allowlist matches never bypass authentication checks and record `authBypassPrevented` flags; quarantine is the default disposition instead of silent message drops unless SMTP-boundary rejection is explicitly opted in.
- **Scoped Integration API & Browser Companion (`v1.4.x`):** `/api/v1/*` accepts `Authorization: Bearer` headers only (`401 TOKEN_IN_QUERY_FORBIDDEN` for URL tokens), hashes all device access/refresh tokens, PAT secrets, and pairing verifiers with SHA-256 at rest, rotates refresh tokens atomically with replay auto-revocation, gates PAT creation and admin revocation behind password reauthentication, enforces strict account/domain/scope isolation (`Cache-Control: no-store`), excludes `api_*` credential/flow tables from backups while invalidating external tokens via `auth_epoch` increment on restore, and keeps the MV3 extension free of `<all_urls>`, `cookies`, `history`, web password handling, and third-party network calls. Static extension packages under `/downloads/extensions/` are served read-only (`autoindex off`, `nosniff`, zero PHP execution).
- **Containerized Isolation (`v1.4.2+`):** Docker deployments split `web` (`lunvex-mail-web`), PHP-FPM/ingest/scheduler/backup-worker (`lunvex-mail`), and receive-only Postfix (`lunvex-mail-postfix`) across `internal: true` networks (`frontend_net`, `db_net`, `ingest_net`, `rspamd_net`) with zero `docker.sock` access, zero `privileged` containers, file-backed Docker `secrets:` never exposed in container `ENV` or CLI arguments, ephemeral locked `lunvex_migrator` DDL privileges revoked on `EXIT`, `rclone.conf` mounted solely inside `backup-worker`, internal RFC 2033 LMTP ingest (`ingest:2424`) unreachable from `web`, fail-closed pre-TLS `acme-bootstrap` HTTP `503` until certificates exist, and SHA-256 verifying tarball extraction in `install.sh`.
