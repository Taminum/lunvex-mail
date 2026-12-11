# Browser Extension Signing & Distribution Guide

Lunvex Mail Companion binds `host_permissions`, `EXT_CONFIG.origin`, and `update_url` strictly to one HTTPS server origin configured at build time (`LUNVEX_ORIGIN`). Because `<all_urls>` is intentionally omitted, **each self-hosted operator must build—and for Firefox Release, sign under their own Mozilla Add-ons (AMO) extension ID—their own packages**.

## 1. Required Build Parameters

For any production target (`firefox-prod`, `chromium-prod`, `chromium-cws`), both environment variables are required and validated:

- `LUNVEX_ORIGIN`: strict `https://` origin of your Lunvex Mail web UI (no userinfo, path, query, or fragment; e.g. `https://mail.example.com`). Plain `http://` is permitted **only** when running isolated dev/test targets (`--dev-only`).
- `LUNVEX_EXTENSION_ID`: unique Firefox add-on ID owned by your AMO account (e.g. `companion@your-domain.example` or `{uuid}`). Placeholder values (`companion@mail.example.com`) and third-party IDs are rejected for distribution builds unless you explicitly own the ID on AMO.

Optional:
- `LUNVEX_UPDATE_URL`: override for `browser_specific_settings.gecko.update_url` (defaults to `<LUNVEX_ORIGIN>/downloads/extensions/updates.json`).
- `AMO_ENV_FILE`: local path to your Mozilla AMO API JWT credentials file outside the repository.

## 2. Security Rules for Signing Credentials

- Store Mozilla Add-ons (AMO) JWT credentials strictly outside the repository and webroot with restrictive permissions (`0600` on Linux or equivalent local file ACLs on Windows).
- Supported formats in the file pointed to by `AMO_ENV_FILE`:
  1. Standard `KEY=VALUE` lines (`WEB_EXT_API_KEY=...`, `WEB_EXT_API_SECRET=...`), or
  2. Two bare credential lines matching issuer (`user:<id>:<suffix>`) and hex secret (`32–256` hex chars).
- Never commit, print, log, or upload AMO credentials to GitHub or production servers.

## 3. Reproducible Build & Unsigned Targets (Node.js)

From the repository root (Node.js `22+`/`24+` build workstation — **not** needed on your production VPS):

```bash
cd extension
npm ci
npm run icons
npm test

LUNVEX_ORIGIN="https://mail.example.com" \
LUNVEX_EXTENSION_ID="companion@your-domain.example" \
  node scripts/build.mjs

npm run lint:firefox
```

By default, running `node scripts/build.mjs` without `--production` (or without explicit `LUNVEX_ORIGIN` + `LUNVEX_EXTENSION_ID`) validates development targets cleanly or prints explicit instructions without silently shipping another server's origin. Passing valid `LUNVEX_ORIGIN` and `LUNVEX_EXTENSION_ID` generates:
- `dist/extensions/lunvex-mail-companion-chromium-v<version>.zip` (+ `.sha256`) and `public/downloads/extensions/lunvex-mail-companion-chromium.zip`
- `dist/extensions/lunvex-mail-companion-chromium-cws-v<version>.zip` (+ `.sha256`)
- `dist/extensions/lunvex-mail-companion-firefox-unsigned-v<version>.zip` (+ `.sha256`)
- `public/downloads/extensions/catalog.json` (with `signingStatus: "pending"` until signed `.xpi` is placed) and `updates.json`

## 4. Local Unlisted Firefox Signing Flow (`sign-firefox.ps1`)

Standard Firefox Release requires Mozilla-signed `.xpi` packages. Any user can sign for their own unique `LUNVEX_EXTENSION_ID` via Mozilla AMO Unlisted distribution:

```powershell
$env:AMO_ENV_FILE = "D:\secrets\amo-jwt.env"
$env:LUNVEX_ORIGIN = "https://mail.example.com"
$env:LUNVEX_EXTENSION_ID = "companion@your-domain.example"

powershell -ExecutionPolicy Bypass -File extension/scripts/sign-firefox.ps1
```

What `sign-firefox.ps1` does:
1. Validates `$EnvFile` (`AMO_ENV_FILE`), `LUNVEX_ORIGIN`, and `LUNVEX_EXTENSION_ID`.
2. Generates PNG icons and runs `scripts/build.mjs`, scanning any prior `lunvex-mail-companion-firefox-v*.xpi` files in `dist/extensions/` / `public/downloads/extensions/` so historical versions stay reachable in `updates.json`.
3. Runs `web-ext lint --self-hosted --source-dir dist/firefox-prod` (`0` errors, `0` warnings — requiring `gecko.strict_min_version >= "140.0"` Desktop and `gecko_android.strict_min_version >= "142.0"` Android when `data_collection_permissions: { required: ["none"] }` is set).
4. Loads `AMO_ENV_FILE` strictly into child-process `WEB_EXT_API_KEY` / `WEB_EXT_API_SECRET` variables and submits `web-ext sign --channel=unlisted`.
5. Copies the signed `.xpi` and writes SHA-256 checksums, updated `catalog.json` (`signingStatus: "signed"`), and updated `updates.json` for your instance.
6. Clears in-memory JWT credentials in `finally`.

## 5. Publishing to Your Server & Browser Installation

Upload your generated `public/downloads/extensions/*` files (`catalog.json`, `updates.json`, signed `.xpi`, Chromium `.zip`) to `/opt/lunvex-mail/app/public/downloads/extensions/` (world-readable `a+r`) and set `COMPANION_EXTENSION_ID` in `/etc/lunvex-mail/.env` if desired. Keep Nginx configured per [../deploy/nginx/lunvex-mail.conf.template](../deploy/nginx/lunvex-mail.conf.template) (`application/x-xpinstall xpi`, `nosniff`, `autoindex off`, no `Content-Disposition: attachment` on `.xpi`).

If `public/downloads/extensions/` contains no built artifacts (for example, right after deploying only the public source tarball), Lunvex Mail operates normally and **Settings -> Browser integration** clearly indicates that extension bundles have not been published on the server yet.

- **Firefox (`140.0+`):** Open **Settings -> Browser integration** (`#settings/integration`) -> **Install for Firefox** to invoke Firefox's HTTPS add-on prompt, or **Download XPI** -> `about:addons` -> *Install Add-on From File*. Self-hosted updates poll your `updates.json`.
- **Chromium / Chrome / Edge (`116+`):** Chromium desktop extensions built outside the Chrome Web Store do **not** self-update automatically; enable Developer mode in `chrome://extensions`, extract `lunvex-mail-companion-chromium.zip`, click **Load unpacked**, and repeat with **Reload** on upgrades. Chrome Web Store Unlisted publication (`cwsUrl`) requires manual submission under your developer account.
