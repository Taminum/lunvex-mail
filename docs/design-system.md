# Lunvex Mail — Carbon Industrial Design System (`v1.4.0`)

**Lunvex Mail v1.4.0** builds on the approved **Relay Flow 11** / **Carbon Industrial** visual system (`public/assets/css/app.css`, `public/assets/js/ui.js`, `public/assets/js/app.js`, `public/assets/js/admin.js`, `public/assets/js/admin-domains-users.js`, and the **Lunvex Mail Companion** popup under `extension/src/popup/`), adding an independent two-zone `#settings/<tab>` workspace consolidated into 4 cohesive sections (`General`, `Account & security`, `Browser integration`, `API tokens` with `min(72rem, 100%)` content framing), compact `#mobileNavMenuBtn` + `#mobileNavPopover` navigation for mobile and high-scale (`125%`/`150%`) top bars, a tabbed non-clipping Admin security modal (`Password`, `Active sessions`, `Devices & API tokens`), collapsible extension metadata details, and scale-responsive `rem` typography with theme-matched native scrollbars across both web and extension surfaces without build steps in production.

## 1. Color & Surface Hierarchy

### Dark Theme (`data-theme="dark"`, Default)
- **Surfaces:** `#0C0D0E` (`--bg`, Carbon canvas), `#17191B` (`--surface`, Rail / Cards / Reader), `#242729` (`--raised`, elevated controls), `#1E2124` (`--hover`), `#282C30` (`--selected-surface`).
- **Dividers & Hairlines:** `#2C3033` (`--edge`), `#34383B` (`--edge-strong`, active pane separators), `rgba(255, 255, 255, 0.04)` (`--panel-highlight` top highlight).
- **Text:** `#E3E6E4` (`--text`), `#C2C8C5` (`--text-soft`), `#969D9F` (`--muted`).
- **Signature Brand Accent (`Acid Lime`):** `#C4E86B` (`--accent`), `#D5F18B` (`--accent-hover`), `#0C0D0E` (`--accent-ink` high-contrast foreground on primary lime buttons), `rgba(196, 232, 107, 0.14)` (`--accent-bg`).
- **Semantic Status:** `--success` `#5AD18D`, `--warning` `#EDBF66`, `--danger` `#ED9292`.

### Light Theme (`data-theme="light"` & `system`)
- **Surfaces:** `#F1F3F1` (`--bg`), `#FFFFFF` (`--surface`), `#E4E8E5` (`--raised`), `#ECEFED` (`--hover`).
- **Dividers:** `#D0D6D2` (`--edge`), `#BAC2BD` (`--edge-strong`).
- **Text:** `#121514` (`--text`), `#343B38` (`--text-soft`), `#555E5A` (`--muted`).
- **Accent & CTAs:** `#456619` (`--accent` text/active state contrast), while primary lime CTAs explicitly keep black text (`#0C0D0E`) on `#C4E86B` (`--cta-bg` / `--cta-ink`) for crisp WCAG contrast.
- **Anti-Flash Boot (`public/index.php`):** `<meta name="color-scheme" content="light dark">` and initial owner settings hydrate `data-theme`, `data-ui-scale`, and `data-density` on `<html>` server-side before first paint.

## 2. Typography, Scaling & Density

- **Font Stack:** `Inter, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif` (`--font-sans`) and `ui-monospace, "Cascadia Mono", "SFMono-Regular", Consolas, monospace` (`--font-mono`) for addresses, TTL badges, OTP codes, and log hashes.
- **Independent Scale (`data-ui-scale`):** `90`, `100`, `110`, `125`, `150` drive `html { font-size: calc(100% * var(--ui-scale, 1)); }` (`rem`-based shell + non-original message `srcdoc` frame) alongside `<meta name="text-scale" content="scale">`.
- **Density (`data-density`):** `comfortable` (default) and `compact` adjust `--control-h` (`2.45rem` vs `2.15rem`), row padding, and inbox card compaction independently of font scale.
- **Input Specificity Hygiene:** Base control styling uses `:where(input:not([type="checkbox"]):not([type="radio"]), select, textarea)` (`(0,0,0)` specificity) so composite wrappers (`.name-field`, `.search`, `.side-search`) own their borders and `:focus-within` rings cleanly.

## 3. Component & Layout Architecture

- **Brand Identity:** Monogram `LV` SVG (`#C4E86B`) paired with clean `1px` top navigation (`Mail`, `Addresses`, `Administration`), live `Listening for mail` status indicator, Command Palette (`Ctrl/Cmd+K`), and `Settings`.
- **Three-Pane Mail Shell:**
  - Collapsible & resizable **Addresses / Collections Rail** (`#addressSidebar`, persisted `sidebarOpen` and `sidebarWidth` `180–420px` + keyboard `ArrowLeft`/`ArrowRight` on `#sidebarResizer`).
  - Inline **Address Bar** (`.addressbar`): active address picker popover + Copy + single-line Quick Create (`.name-field`, TTL `<select>`, Collection `<select>`, randomizer, Create & Copy, inline validation & clipboard fallback notice).
  - **Inbox List** (`#messageList`): `All / Codes / Unread / Pinned / Spam` tabs, recipient badges (`Personal · domain`), date dividers (`TODAY` / `PREVIOUS`), one-click inline OTP copy (`isRead` unchanged until opened), and pagination.
  - **Closed-by-Default Reader** (`#reader`): opens strictly on explicit message selection, resizable `30%–70%` (`readerShare`), unified `View` dropdown (`Formatted HTML`, `Reader mode`, `Plain text`, `Original HTML`), `Compact` / `Full width` toggle, isolated `<iframe sandbox="">`, safe **Links in message** card (`extractSafeMessageLinks()`), attachment downloads, and collapsible sandbox & SMTP notices.
  - **Full-Width Settings Workspace (`#settingsSection`):** `.shell.is-settings-view` hides the mail rail/resizer (`Mail` state and active reader stay intact when returning) and expands `#settingsSection` as a two-zone `.settings-shell` with a 4-section `.settings-sidebar` rail (`#settings/general`, `#settings/account`, `#settings/integration`, `#settings/tokens`), bounded `min(72rem, 100%)` content framing, 2-column `#settings/general` layout collapsing cleanly at narrow widths/high scale, compact `#mobileNavMenuBtn` + `#mobileNavPopover` top bar adaptation (`<= 680px`, `<= 780px` at `125%`, `<= 960px` at `150%`), and mobile/compact slide-over drawer with `Escape` focus return.
  - **Full-Width Administration Shell (`#admin-workspace`):** `.shell.is-admin-view` hides the mail rail/resizer so `#admin-workspace` expands edge-to-edge as a two-zone `.admin-shell` featuring dedicated 10-section `.admin-sidebar` navigation (*Overview*, *Users*, *Domains*, *Storage*, *Backups*, *Mail policy*, *Anti-spam*, *Retention*, *System*, *Logs & Security*), `< 960px` slide-over drawer, and `@container (max-inline-size: 680px)` responsive stacked table cards on narrow mobile viewports (`360px`/`390px`), alongside a fixed-header, sticky 3-tab (`.security-tabs`), internally scrollable `.dialog-scroll-body`, fixed-footer `userSecurityDialog` modal (*Password*, *Active sessions*, *Devices & API tokens*) that clears sensitive password inputs on tab transitions and close.
  - **Sidebar Pointer Drag & Drop:** Address rows provide explicit `.side-drag-handle` grips with pointer-events drag state (5px threshold, `450ms` collapsed folder hover auto-expand, `rAF` edge scroll on `#sideTree`, `Escape` cancel, Toast `.toast-action-btn` **Undo** with rapid-move sequence guard, and accessible `…` menu fallback).
  - **Shared Primitives & Deferred Validation:** `<dialog>` native modals (`folderDialog`, `deleteCollectionDialog`, `ttlDialog`, `deleteAddressDialog`, `passwordDialog`, `cmdDialog`, `backupRestoreDialog`, `userModalDialog`, `userSecurityDialog`, `domainFormDialog`, `domainDnsDialog`, `domainDepsDialog`), ARIA `menu`/`menuitemradio` popovers, and `:user-invalid` / `[aria-invalid="true"]` post-interaction error states (`aria-describedby` linked hints + error containers).

## 4. Responsive & Accessibility Rules

- **Desktop (`> 1050px`):** Side-by-side resizable rail, inbox, and reader; container queries (`@container`) adapt `.address-tool` (`<= 1120px`), compact `.mail-meta` (`<= 700px`), and full-width reader takeover (`<= 620px`) smoothly as panes narrow.
- **Tablet & Narrow Windows (`<= 960px` / `<= 760px`):** Sidebar becomes an overlay drawer (`role="dialog"`, `inert` background workspace, Escape/backdrop close) without overwriting persisted desktop widths/shares.
- **Mobile (`<= 760px` / `390px`):** Stacked list -> full-height reader (`header` nav compresses cleanly, `.addressbar` hides while `.workspace.reading` is active on mobile), `>= 44px` key targets, `overflow-wrap: anywhere` / `.mail-table-scroll` preventing outer horizontal scroll across EN and RU locales.
