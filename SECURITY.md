# Security Policy

## Supported Scope

Security fixes target the current `main` development branch and supported `1.x` releases once published.

## Reporting a Vulnerability

Please **do not** report security vulnerabilities through public GitHub issues, pull requests, or public discussions.

Once the public repository is hosted on GitHub:
1. Open the repository's **Security** tab and submit a **Private vulnerability report** (GitHub Security Advisories).
2. Include a clear description of the issue, affected component (e.g., `bin/ingest.php`, HTML sanitizer, auth/CSRF, Nginx/Postfix template), reproduction steps using synthetic data, and impact assessment.

## Security Design Principles

- **Receive-only & single-owner:** no public registration, no outbound mail sending, and strict isolation of `mail_addresses` and `messages` behind authenticated owner sessions.
- **Trusted routing boundary:** delivery routes strictly by the Postfix SMTP envelope recipient, never by untrusted `To`/`Cc`/`Delivered-To` headers.
- **Defense in depth for HTML emails:** server-side allowlist sanitization plus opaque sandboxed `iframe` (`sandbox` without `allow-scripts` or `allow-same-origin`), strict CSP, disabled remote resource loading by default, and `Content-Disposition: attachment` + `X-Content-Type-Options: nosniff` for downloads.
- **No secrets in repository or logs:** credentials, session tokens, email bodies, and OTP codes are excluded from Git, `.env.example`, and operational logs.
