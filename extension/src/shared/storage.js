// Privileged extension storage helper. Content scripts do NOT have storage permission or access.

const KEYS = Object.freeze({
    CREDS: 'lunvex_creds',
    PAIRING: 'lunvex_pairing',
    PREFS: 'lunvex_prefs',
    SYNC: 'lunvex_sync',
    CACHE: 'lunvex_ui_cache',
});

export function getBrowserApi() {
    if (typeof globalThis.browser !== 'undefined' && globalThis.browser?.runtime) {
        return globalThis.browser;
    }
    return globalThis.chrome;
}

export const DEFAULT_PREFS = Object.freeze({
    theme: 'dark',
    locale: 'en',
    uiScale: '100',
    currentAddressId: null,
    notificationsEnabled: false,
    notificationPreviewEnabled: false,
    filterCurrentOnly: false,
});

export const DEFAULT_SYNC = Object.freeze({
    eventCursor: null,
    seenEventIds: [],
    backoffStep: 0,
    nextAllowedPollAtMs: 0,
    lastErrorCode: null,
    lastPollAtMs: 0,
    unreadCount: 0,
});

export class ExtensionStorage {
    constructor(api = getBrowserApi()) {
        this.api = api;
        this.lockPromise = Promise.resolve();
    }

    async hardenAccessLevel() {
        try {
            if (typeof this.api?.storage?.local?.setAccessLevel === 'function') {
                await this.api.storage.local.setAccessLevel({ accessLevel: 'TRUSTED_CONTEXTS' });
            }
        } catch {
            // Firefox/older runtimes already block untrusted content scripts without storage permission
        }
    }

    async get(key, fallback = null) {
        const res = await this.api.storage.local.get(key);
        return res && Object.prototype.hasOwnProperty.call(res, key) ? res[key] : fallback;
    }

    async set(key, val) {
        await this.api.storage.local.set({ [key]: val });
    }

    async remove(keys) {
        await this.api.storage.local.remove(keys);
    }

    async getCredentials() {
        return this.get(KEYS.CREDS, null);
    }

    async setCredentials(creds) {
        await this.set(KEYS.CREDS, creds);
    }

    async getPairing() {
        return this.get(KEYS.PAIRING, null);
    }

    async setPairing(pairing) {
        await this.set(KEYS.PAIRING, pairing);
    }

    async clearPairing() {
        await this.remove([KEYS.PAIRING]);
    }

    async getPrefs() {
        const saved = await this.get(KEYS.PREFS, {});
        return { ...DEFAULT_PREFS, ...(saved && typeof saved === 'object' ? saved : {}) };
    }

    async updatePrefs(patch) {
        const current = await this.getPrefs();
        const next = { ...current, ...patch };
        await this.set(KEYS.PREFS, next);
        return next;
    }

    async getSync() {
        const saved = await this.get(KEYS.SYNC, {});
        return { ...DEFAULT_SYNC, ...(saved && typeof saved === 'object' ? saved : {}) };
    }

    async updateSync(patch) {
        const current = await this.getSync();
        const next = { ...current, ...patch };
        if (Array.isArray(next.seenEventIds) && next.seenEventIds.length > 200) {
            next.seenEventIds = next.seenEventIds.slice(-200);
        }
        await this.set(KEYS.SYNC, next);
        return next;
    }

    async getCache() {
        return this.get(KEYS.CACHE, null);
    }

    async setCache(cache) {
        await this.set(KEYS.CACHE, cache);
    }

    async clearPrivateSession() {
        await this.remove([KEYS.CREDS, KEYS.PAIRING, KEYS.SYNC, KEYS.CACHE]);
        await this.updatePrefs({ currentAddressId: null });
    }
}

export { KEYS };
