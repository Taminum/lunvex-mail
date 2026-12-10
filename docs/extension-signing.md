# Browser Extension Signing & Distribution Guide

## 1. Security Rules for Signing Credentials

- Store Mozilla Add-ons (AMO) JWT credentials strictly outside the repository on an encrypted/local workstation (for example `C:\Users\user\Documents\.cortex-amo.env` on Windows).
- Supported formats in `.cortex-amo.env`:
  1. Standard `KEY=VALUE` lines (`WEB_EXT_API_KEY=...`, `WEB_EXT_API_SECRET=...`), or
  2. Two bare credential lines matching issuer (`user:<id>:<suffix>`) and hex secret (`48–128` hex chars).
- Never commit, print, log, or upload AMO credentials to GitHub or production servers.

## 2. Local Unlisted Firefox Signing Flow

From Windows PowerShell (in repository root):

```powershell
cd extension
npm install
npm test
cd ..
powershell -ExecutionPolicy Bypass -File extension/scripts/sign-firefox.ps1
```

What `sign-firefox.ps1` does:
1. Generates PNG icons (`scripts/generate-icons.mjs`) and builds deterministic targets (`scripts/build.mjs`), dynamically scanning `public/downloads/extensions/lunvex-mail-companion-firefox-v*.xpi` to preserve all prior signed versions (such as `v1.0.0` and `v1.0.1`) alongside the current build (`v1.0.2`) inside `updates.json`.
2. Runs `web-ext lint --self-hosted --source-dir dist/firefox-prod` (`0` errors, `0` notices, `0` warnings).
   - **Minimum Firefox Version Rationale (`128.0 -> 140.0` Desktop / `142.0` Android):** `web-ext lint` `10.9.0` (Mozilla AMO validator rule) requires `gecko.strict_min_version >= "140.0"` and `gecko_android.strict_min_version >= "142.0"` whenever `browser_specific_settings.gecko.data_collection_permissions: { required: ["none"] }` is declared in `manifest.json`. Keeping `"140.0"` / `"142.0"` consistent across `extension/manifests/firefox.json`, `catalog.json`, `updates.json`, Web UI, and docs prevents AMO validator warnings/compatibility mismatches (while historical `v1.0.0` keeps `"128.0"` in `updates.json`).
3. Reads `.cortex-amo.env` strictly into child-process `WEB_EXT_API_KEY` / `WEB_EXT_API_SECRET` variables.
4. Submits `web-ext sign --channel=unlisted --source-dir dist/firefox-prod --artifacts-dir artifacts/firefox-signed`.
5. Copies signed `.xpi` to:
   - `dist/extensions/lunvex-mail-companion-firefox-v<version>.xpi` (+ `.sha256`)
   - `public/downloads/extensions/lunvex-mail-companion-firefox-v<version>.xpi` (+ compatibility copy `public/downloads/extensions/lunvex-mail-companion-firefox.xpi`)
6. Updates `public/downloads/extensions/catalog.json` (`signingStatus: "signed"`, `sha256`, `minBrowserVersion: "140.0"`, `downloadUrl` -> immutable versioned `.xpi`) and `public/downloads/extensions/updates.json` (preserving prior `1.0.0` & `1.0.1` entries alongside latest `1.0.2` `update_link` + `update_hash: "sha256:..."`).
7. Clears in-memory environment variables in `finally`.

## 3. Manual & Direct Install on Release Browsers

- **Firefox Release (`140.0+` / Android `142.0+`):** Open Settings -> Browser integration in Lunvex Mail (`#settings/integration`) and click **Install for Firefox** (a direct non-`download` `<a href="/downloads/extensions/lunvex-mail-companion-firefox-v1.0.2.xpi">` link served as `application/x-xpinstall` over HTTPS without `Content-Disposition: attachment`) to invoke Firefox's native installation prompt. A secondary **Download XPI** button (`download` attribute) lets users install manually via `about:addons` -> *Install Add-on From File*. Self-hosted automatic background updates use the 3-entry `updates.json`.
- **Chromium / Chrome / Edge (`116+`):** Enable Developer Mode in `chrome://extensions` (or `edge://extensions`), extract `lunvex-mail-companion-chromium.zip`, and click **Load unpacked** pointing to the extracted folder (`manifest.json` at root).
