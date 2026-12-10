// Privileged extension storage helper. Content scripts do NOT have storage permission or access.

const KEYS = Object.freeze({
    CREDS: 'lunvex_creds',
    PAIRING: 'lunvex_pairing',
    PREFS: 'lunvex_prefs',
    SYNC: 'lunvex_sync',
    CACHE: 'lunvex_ui_cache',
    EPOCH: 'lunvex_session_epoch',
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
    sessionEpoch: 0,
    syncStatus: 'idle', // 'idle' | 'syncing' | 'ready' | 'error'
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

    enqueue(fn) {
        const next = this.lockPromise.then(fn, fn);
        this.lockPromise = next.catch(() => {});
        return next;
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

    async getSessionEpoch() {
        const raw = await this.get(KEYS.EPOCH, 0);
        return Number.isFinite(Number(raw)) ? Number(raw) : 0;
    }

    async getCredentials() {
        return this.get(KEYS.CREDS, null);
    }

    async setCredentials(creds) {
        return this.enqueue(async () => {
            const curEpoch = await this.getSessionEpoch();
            const nextEpoch = curEpoch + 1;
            const storedCreds = { ...creds, sessionEpoch: nextEpoch };
            const curPrefs = await this.getPrefs();
            await this.api.storage.local.set({
                [KEYS.EPOCH]: nextEpoch,
                [KEYS.CREDS]: storedCreds,
                [KEYS.SYNC]: {
                    ...DEFAULT_SYNC,
                    sessionEpoch: nextEpoch,
                    syncStatus: 'syncing',
                },
                [KEYS.PREFS]: {
                    ...curPrefs,
                    currentAddressId: null,
                },
            });
            await this.remove([KEYS.CACHE]);
            return storedCreds;
        });
    }

    async updateRefreshedCredentials(creds, expectedEpoch = null) {
        return this.enqueue(async () => {
            const curEpoch = await this.getSessionEpoch();
            if (expectedEpoch !== null && curEpoch !== expectedEpoch) {
                return null;
            }
            const existing = await this.getCredentials();
            if (!existing) {
                return null;
            }
            const nextCreds = { ...creds, sessionEpoch: curEpoch };
            await this.set(KEYS.CREDS, nextCreds);
            return nextCreds;
        });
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
        return this.enqueue(async () => {
            const current = await this.getPrefs();
            const next = { ...current, ...patch };
            await this.set(KEYS.PREFS, next);
            return next;
        });
    }

    async getSync() {
        const saved = await this.get(KEYS.SYNC, {});
        return { ...DEFAULT_SYNC, ...(saved && typeof saved === 'object' ? saved : {}) };
    }

    async updateSync(patch, expectedEpoch = null) {
        return this.enqueue(async () => {
            const curEpoch = await this.getSessionEpoch();
            if (expectedEpoch !== null && curEpoch !== expectedEpoch) {
                return null;
            }
            const current = await this.getSync();
            const next = { ...current, ...patch, sessionEpoch: curEpoch };
            if (Array.isArray(next.seenEventIds) && next.seenEventIds.length > 200) {
                next.seenEventIds = next.seenEventIds.slice(-200);
            }
            await this.set(KEYS.SYNC, next);
            return next;
        });
    }

    async getCache() {
        return this.get(KEYS.CACHE, null);
    }

    async setCache(cache, expectedEpoch = null) {
        return this.enqueue(async () => {
            const curEpoch = await this.getSessionEpoch();
            if (expectedEpoch !== null && curEpoch !== expectedEpoch) {
                return false;
            }
            await this.set(KEYS.CACHE, cache);
            return true;
        });
    }

    async clearPrivateSession({ expectedEpoch = null, errorCode = null } = {}) {
        return this.enqueue(async () => {
            const curEpoch = await this.getSessionEpoch();
            if (expectedEpoch !== null && curEpoch !== expectedEpoch) {
                return false;
            }
            const nextEpoch = curEpoch + 1;
            const curPrefs = await this.getPrefs();
            await this.remove([KEYS.CREDS, KEYS.PAIRING, KEYS.CACHE]);
            await this.api.storage.local.set({
                [KEYS.EPOCH]: nextEpoch,
                [KEYS.SYNC]: {
                    ...DEFAULT_SYNC,
                    sessionEpoch: nextEpoch,
                    syncStatus: errorCode ? 'error' : 'idle',
                    lastErrorCode: errorCode,
                },
                [KEYS.PREFS]: {
                    ...curPrefs,
                    currentAddressId: null,
                },
            });
            return true;
        });
    }
}

export { KEYS };
