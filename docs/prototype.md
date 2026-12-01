# Visual Prototype (`prototype/`)

The `prototype/` directory holds a standalone interactive visual prototype of **Lunvex Mail** populated solely with synthetic `example.test` data. It exists for design sign-off before implementing the production web interface in `public/`.

## Visual Direction

- **Restrained teal & neutral ink surfaces:** calm editorial mail client styling with `#0F766E` / `#2DD4BF` accents, crisp `1px` dividers, and zero decorative glow, gradients, glassmorphism, or emoji UI controls.
- **Desktop (`1920×1080`, `1440×900`):** three-pane layout (Addresses rail, Message list, Message reader) with adjustable splitters and `max-width: 68ch` reading measure.
- **Mobile (`390×844`):** discrete 3-screen navigation (`Addresses -> Inbox -> Reader`) backed by History API `Back` support, `>= 44px` touch targets, and inline OTP copy directly inside the opened message.
- **HTML & OTP safety:** preview body runs inside an isolated `<iframe sandbox="" referrerpolicy="no-referrer">` with strict CSP (`default-src 'none'; img-src data:; style-src 'unsafe-inline'`) and remote resource notice.
- **Keyboard workflow:** `Ctrl/Cmd+K` command palette, `/` search focus, `N` new address, `C` copy active address, `ArrowUp`/`ArrowDown` message navigation, `Esc` close/blur.

## Local Preview

Serve `prototype/` over HTTP (or open `prototype/index.html` directly in Firefox):

```bash
php -S 127.0.0.1:8765 -t prototype
```

Optional query parameters for quick inspection:
- `?theme=light` or `?theme=dark`
- `?view=addresses`, `?view=inbox`, or `?view=reader` (on mobile viewports)
