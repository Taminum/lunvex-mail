import assert from 'node:assert/strict';
import test from 'node:test';

import { ApiClientError, LunvexApiClient, sha256Hex } from '../src/shared/api.js';
import { EXT_CONFIG } from '../src/shared/config.js';
import { ExtensionStorage } from '../src/shared/storage.js';

function makeMockBrowserApi() {
    const store = {};
    let accessLevelSet = null;
    return {
        _store: store,
        _accessLevel: () => accessLevelSet,
        storage: {
            local: {
                async setAccessLevel(opts) {
                    accessLevelSet = opts?.accessLevel || null;
                },
                async get(key) {
                    if (typeof key === 'string') {
                        return Object.prototype.hasOwnProperty.call(store, key) ? { [key]: store[key] } : {};
                    }
                    return { ...store };
                },
                async set(obj) {
                    Object.assign(store, obj);
                },
                async remove(keys) {
                    const list = Array.isArray(keys) ? keys : [keys];
                    for (const k of list) {
                        delete store[k];
                    }
                },
            },
        },
    };
}

function makeJsonResponse(status, body, headers = {}) {
    return {
        ok: status >= 200 && status < 300,
        status,
        statusText: `HTTP ${status}`,
        headers: {
            get(name) {
                const lower = String(name).toLowerCase();
                for (const [k, v] of Object.entries(headers)) {
                    if (k.toLowerCase() === lower) return String(v);
                }
                return null;
            },
        },
        async json() {
            return body;
        },
    };
}

test('ExtensionStorage hardens access level and clears private session without wiping prefs', async () => {
    const mockApi = makeMockBrowserApi();
    const storage = new ExtensionStorage(mockApi);

    await storage.hardenAccessLevel();
    assert.equal(mockApi._accessLevel(), 'TRUSTED_CONTEXTS');

    await storage.updatePrefs({ theme: 'light', locale: 'ru' });
    await storage.setCredentials({ accessToken: 'acc_1', refreshToken: 'ref_1' });
    await storage.setPairing({ flowToken: 'ft_1', userCode: 'ABCD-EFGH' });
    await storage.updateSync({ eventCursor: 'cur_1', unreadCount: 3 });

    await storage.clearPrivateSession();

    assert.equal(await storage.getCredentials(), null);
    assert.equal(await storage.getPairing(), null);
    const sync = await storage.getSync();
    assert.equal(sync.eventCursor, null);
    assert.equal(sync.unreadCount, 0);

    const prefs = await storage.getPrefs();
    assert.equal(prefs.theme, 'light');
    assert.equal(prefs.locale, 'ru');
});

test('LunvexApiClient single-flights concurrent token refreshes and retries once on TOKEN_EXPIRED', async () => {
    const mockApi = makeMockBrowserApi();
    const storage = new ExtensionStorage(mockApi);
    await storage.setCredentials({
        accessToken: 'acc_old',
        refreshToken: 'ref_1',
        accessExpiresAtMs: Date.now() + 600_000,
        deviceId: 7,
        username: 'alice',
        role: 'user',
        scopes: EXT_CONFIG.scopes,
    });

    let refreshCalls = 0;
    const seenUrls = [];
    const client = new LunvexApiClient({
        origin: 'https://temp.lunvex.uk',
        storage,
        config: EXT_CONFIG,
        fetchImpl: async (url, opts) => {
            seenUrls.push({ url, auth: opts?.headers?.Authorization || null });
            if (url.endsWith('/api/v1/auth/refresh')) {
                refreshCalls += 1;
                await new Promise((r) => setTimeout(r, 15));
                return makeJsonResponse(200, {
                    accessToken: 'acc_new',
                    refreshToken: 'ref_2',
                    expiresInSeconds: 900,
                    scopes: EXT_CONFIG.scopes,
                });
            }
            if (opts?.headers?.Authorization === 'Bearer acc_old') {
                return makeJsonResponse(401, { error: { code: 'TOKEN_EXPIRED', message: 'Expired' } });
            }
            if (opts?.headers?.Authorization === 'Bearer acc_new') {
                return makeJsonResponse(200, { ok: true, url });
            }
            return makeJsonResponse(401, { error: { code: 'TOKEN_INVALID', message: 'Bad' } });
        },
    });

    const results = await Promise.all([
        client.getMe(),
        client.getDomains(),
        client.getCodes(),
    ]);

    assert.equal(results.length, 3);
    assert.equal(refreshCalls, 1);
    for (const req of seenUrls) {
        assert.ok(!req.url.includes('token='), 'Bearer tokens must never be sent in query parameters');
    }
    const updatedCreds = await storage.getCredentials();
    assert.equal(updatedCreds.accessToken, 'acc_new');
    assert.equal(updatedCreds.refreshToken, 'ref_2');
});

test('LunvexApiClient parses Retry-After on 429 and wipes credentials on TOKEN_REVOKED', async () => {
    const mockApi = makeMockBrowserApi();
    const storage = new ExtensionStorage(mockApi);
    await storage.setCredentials({
        accessToken: 'acc_live',
        refreshToken: 'ref_live',
        accessExpiresAtMs: Date.now() + 600_000,
        scopes: EXT_CONFIG.scopes,
    });

    let mode = 'rate_limit';
    const client = new LunvexApiClient({
        origin: 'https://temp.lunvex.uk',
        storage,
        config: EXT_CONFIG,
        fetchImpl: async () => {
            if (mode === 'rate_limit') {
                return makeJsonResponse(429, { error: { code: 'RATE_LIMITED', message: 'Slow down' } }, { 'Retry-After': '42' });
            }
            return makeJsonResponse(401, { error: { code: 'TOKEN_REVOKED', message: 'Revoked' } });
        },
    });

    await assert.rejects(
        () => client.getEvents(),
        (err) => err instanceof ApiClientError && err.status === 429 && err.code === 'RATE_LIMITED' && err.retryAfterSeconds === 42
    );
    assert.notEqual(await storage.getCredentials(), null);

    mode = 'revoked';
    await assert.rejects(
        () => client.getMe(),
        (err) => err instanceof ApiClientError && err.status === 401 && err.code === 'TOKEN_REVOKED'
    );
    assert.equal(await storage.getCredentials(), null);
});

test('sha256Hex produces standard 64-char hex digest for PKCE challenge', async () => {
    const hash = await sha256Hex('lunvex-test-verifier');
    assert.match(hash, /^[0-9a-f]{64}$/);
});
