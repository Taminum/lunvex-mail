# Chrome Web Store Unlisted Preparation

This repository prepares clean Chromium & Chrome Web Store packages without publishing or calling store APIs automatically.

## Package Artifact

Built by `extension/scripts/build.mjs`:
- Staging folder: `extension/dist/chromium-cws/`
- Uploadable archive: `dist/extensions/lunvex-mail-companion-chromium-cws-v<version>.zip` (+ `.sha256`)

## Store Listing Metadata

- **Name:** `Lunvex Mail Companion`
- **Short summary:** Create aliases, copy verification codes, and monitor your private Lunvex Mail inbox.
- **Category:** Productivity
- **Visibility:** Unlisted (for private distribution alongside manual ZIP installation in Settings -> Browser integration)
- **Single purpose:** Manage addresses, verification codes, and unread alerts for a user's authenticated Lunvex Mail mailbox.

## Permission Justifications

- `storage`: Persist encrypted/scoped API bearer credentials (separate from web cookies) and popup theme/language/scale preferences in extension-only storage.
- `alarms`: Periodically check `/api/v1/events` for unread mailbox updates and refresh notification badges while the popup is closed.
- `contextMenus`: Provide explicit right-click menu actions on editable email inputs (`Use current address`, `Generate new address & fill`, `Copy current address`).
- `activeTab` & `scripting`: Inject minimal target validation/insertion script only after user click/shortcut, avoiding permanent broad host permissions across websites.
- `notifications` *(optional)*: Display desktop alerts for newly arrived messages only if the user toggles notifications on.
- `host_permissions` (`<LUNVEX_ORIGIN>/*`, e.g. `https://mail.example.com/*`): Restrict API requests strictly to the operator's self-hosted Lunvex Mail server.

## Catalog Activation After Unlisted Publication

Once approved on Chrome Web Store Unlisted, set `"cwsPublished": true` and `"cwsUrl": "https://chromewebstore.google.com/detail/..."` in `public/downloads/extensions/catalog.json` while keeping `zipUrl` available as fallback.
