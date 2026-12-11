# Privacy Policy — Lunvex Mail Companion

- **Host access:** Communicates exclusively with your self-hosted Lunvex Mail origin configured at build time (`LUNVEX_ORIGIN`, e.g. `https://mail.example.com`; test hosts only in isolated dev builds).
- **Minimal permissions:** Uses `storage`, `alarms`, `contextMenus`, `activeTab`, and `scripting`, plus optional `notifications` only if enabled by the user. Never requests `<all_urls>`, `cookies`, `history`, or `webRequest`.
- **No browsing telemetry:** Never sends visited page URLs, form contents, passwords, cookies, or unrelated DOM fields to Lunvex Mail or any third party.
- **On-demand page interaction:** Only accesses the currently focused editable field after explicit user invocation via context menu or keyboard command (`_execute_action` / `copy-current-address`).
- **Token handling:** Stores opaque access/refresh tokens strictly in extension private storage (`TRUSTED_CONTEXTS`), sends bearer credentials only in `Authorization` headers, and revokes/wipes them on disconnect or server revocation.
- **Firefox AMO declaration:** `browser_specific_settings.gecko.data_collection_permissions.required` is `["none"]`.
