/* Lunvex Mail Service Worker — Static Application Shell Only */

const SHELL_CACHE = 'lunvex-shell-v1.4.2-rc.5';

const ALLOWED_SHELL_ASSETS = new Set([
    '/assets/css/app.css',
    '/assets/js/app.js',
    '/assets/js/admin.js',
    '/assets/js/admin-domains-users.js',
    '/assets/js/api.js',
    '/assets/js/i18n.js',
    '/assets/js/notifications.js',
    '/assets/js/state.js',
    '/assets/js/ui.js',
    '/assets/i18n/en.js',
    '/assets/i18n/ru.js',
    '/assets/icons/lunvex-mark.svg',
    '/assets/icons/icons-sprite.svg',
    '/assets/icons/icon-192.png',
    '/assets/icons/icon-512.png',
    '/manifest.webmanifest',
]);

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(SHELL_CACHE)
            .then((cache) => cache.addAll([...ALLOWED_SHELL_ASSETS]))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(
                    keys.filter((k) => k !== SHELL_CACHE).map((k) => caches.delete(k))
                )
            )
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET' || req.mode === 'navigate') {
        return;
    }

    const url = new URL(req.url);
    if (url.origin !== self.location.origin) {
        return;
    }

    // Never cache API calls, HTML entrypoints, attachments, raw EMLs, or redirects.
    if (!ALLOWED_SHELL_ASSETS.has(url.pathname)) {
        return;
    }

    event.respondWith(
        caches.match(req).then((cached) => {
            const networkFetch = fetch(req)
                .then((res) => {
                    if (res.ok && res.type === 'basic' && !res.redirected) {
                        const copy = res.clone();
                        caches.open(SHELL_CACHE).then((cache) => cache.put(req, copy));
                    }
                    return res;
                })
                .catch(() => cached);

            return cached || networkFetch;
        })
    );
});
