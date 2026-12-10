# Lunvex Mail Companion

Manifest V3 browser extension for Firefox (primary, >= 128.0) and Chromium (>= 116).

## Capabilities

- **PKCE device pairing:** Authorizes via your already signed-in Lunvex Mail session (`#pair?code=...`); browser extension never handles passwords or server secrets.
- **Address generation & switcher:** Create custom or random addresses across permitted domains, choose TTL preset and collection, copy with one click.
- **Latest OTP & recent mail preview:** View and copy verification codes without altering message unread state, inspect recent messages, and jump straight to `#mail?msg=<id>` in the full Lunvex Mail UI.
- **Minimal context-menu fill:** Fill an active text/email field on demand (`activeTab` + `scripting` only), confirming before overwriting non-empty values and copying cleanly if focus or navigation changes.
- **Themes & Languages:** Dark / Light / System themes matching Carbon Industrial, EN / RU localization, and UI scale `90%` / `100%` / `110%`.

## Targets & Scripts

```bash
npm install
npm run icons
npm test
npm run build
npm run lint:firefox
```

Build outputs under `extension/dist/`:
- `firefox-prod` (`https://temp.lunvex.uk`)
- `firefox-dev` (`http://temp.example.test`, local test host)
- `chromium-prod` (`https://temp.lunvex.uk`)
- `chromium-dev` (`http://temp.example.test`, local test host)
- `chromium-cws` (Chrome Web Store Unlisted package)

Release bundles are written to `dist/extensions/` and `public/downloads/extensions/`.
