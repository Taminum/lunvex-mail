# Lunvex Mail Companion

Manifest V3 browser extension (`v1.0.3`) for Firefox (`>= 140.0` desktop / `>= 142.0` Android, built with AMO `data_collection_permissions: ["none"]`) and Chromium (`>= 116`).

## Security & Portability Model

By design, **Lunvex Mail Companion never requests `<all_urls>`**. Instead, every build binds `host_permissions`, `EXT_CONFIG.origin`, Firefox add-on ID (`LUNVEX_EXTENSION_ID`), and `update_url` strictly to your own self-hosted HTTPS Lunvex Mail instance configured at build time.

There is **no** universal prebuilt `.xpi` or `.zip` for third-party servers: each self-hosted operator builds (and signs for their own AMO add-on ID) from these sources.

## Capabilities

- **PKCE device pairing & epoch-isolated sync:** Authorizes via your signed-in Lunvex Mail session (`#pair?code=...`) with `lunvex_session_epoch` isolation and bounded reconnect retries; never handles passwords or server secrets.
- **Address generation & switcher:** Create custom or random aliases across permitted domains, select TTL and collection, and copy with one click.
- **Latest OTP & unread preview:** View and copy verification codes without mutating `isRead` status, inspect recent messages, and jump straight to `#mail?msg=<id>`.
- **On-demand context-menu fill:** Fills an active input strictly on user invocation (`activeTab` + `scripting`), confirming before overwriting non-empty fields.
- **Carbon Industrial UI:** Dark, Light, and System themes, EN/RU localization, `90%`–`150%` UI scaling, theme-matched scrollbars, and responsive zoomed popups.

## Building for Your Self-Hosted Instance

```bash
cd extension
npm ci
npm run icons
npm test

LUNVEX_ORIGIN="https://mail.example.com" \
LUNVEX_EXTENSION_ID="companion@mail.example.com" \
  npm run build

npm run lint:firefox
```

Outputs are generated under `extension/dist/`, `dist/extensions/`, and (when built for your server) `public/downloads/extensions/`. See [../docs/extension-signing.md](../docs/extension-signing.md) for Firefox AMO unlisted signing, `updates.json`, and Chromium instructions.
