// Privileged background/test HTTP client for Lunvex Mail /api/v1/*
// Enforces Authorization: Bearer headers only, single-flight refresh, Retry-After handling, and no query tokens.

export class ApiClientError extends Error {
    constructor(code, message, status = 0, retryAfterSeconds = 0) {
        super(message);
        this.code = code;
        this.status = status;
        this.retryAfterSeconds = retryAfterSeconds;
    }
}

export function generateRandomHex(byteLen = 32, cryptoObj = globalThis.crypto) {
    const bytes = new Uint8Array(byteLen);
    cryptoObj.getRandomValues(bytes);
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

export async function sha256Hex(text, cryptoObj = globalThis.crypto) {
    const data = new TextEncoder().encode(text);
    const digest = await cryptoObj.subtle.digest('SHA-256', data);
    return Array.from(new Uint8Array(digest), (b) => b.toString(16).padStart(2, '0')).join('');
}

export class LunvexApiClient {
    constructor({ origin, storage, fetchImpl = globalThis.fetch.bind(globalThis), config }) {
        this.origin = String(origin).replace(/\/+$/, '');
        this.storage = storage;
        this.fetchImpl = fetchImpl;
        this.config = config;
        this.activeRefreshPromise = null;
    }

    async rawRequest(method, path, { body = null, bearer = null, idempotencyKey = null } = {}) {
        const headers = {
            Accept: 'application/json',
        };
        if (bearer) {
            headers.Authorization = `Bearer ${bearer}`;
        }
        if (idempotencyKey) {
            headers['Idempotency-Key'] = idempotencyKey;
        }
        const opts = {
            method,
            headers,
            cache: 'no-store',
        };
        if (body !== null) {
            headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body);
        }

        let res;
        try {
            res = await this.fetchImpl(`${this.origin}${path}`, opts);
        } catch {
            throw new ApiClientError('NETWORK_ERROR', 'Unable to reach Lunvex Mail server.', 0, 0);
        }

        let payload = null;
        try {
            payload = await res.json();
        } catch {
            payload = null;
        }

        if (!res.ok) {
            const code = payload?.error?.code || `HTTP_${res.status}`;
            const message = payload?.error?.message || res.statusText || 'Request failed';
            const retryHeader = Number(res.headers?.get?.('Retry-After') || payload?.retryAfterSeconds || 0);
            throw new ApiClientError(code, message, res.status, Number.isFinite(retryHeader) ? retryHeader : 0);
        }

        return payload;
    }

    async startPairing() {
        const codeVerifier = generateRandomHex(32);
        const codeChallenge = await sha256Hex(codeVerifier);
        const data = await this.rawRequest('POST', '/api/v1/auth/pair/start', {
            body: {
                clientName: this.config.clientName,
                browserFamily: this.config.browserFamily,
                clientVersion: this.config.clientVersion,
                codeChallenge,
                scopes: this.config.scopes,
            },
        });
        const pairing = {
            flowToken: data.flowToken,
            userCode: data.userCode,
            codeVerifier,
            verificationHash: data.verificationHash || `#pair?code=${encodeURIComponent(data.userCode)}`,
            expiresAtMs: Date.now() + Number(data.expiresInSeconds || 600) * 1000,
        };
        await this.storage.setPairing(pairing);
        return pairing;
    }

    async pollPairing(pairing) {
        const res = await this.rawRequest('POST', '/api/v1/auth/pair/poll', {
            body: {
                flowToken: pairing.flowToken,
                codeVerifier: pairing.codeVerifier,
            },
        });
        if (res.status === 'approved') {
            const creds = {
                accessToken: res.accessToken,
                refreshToken: res.refreshToken,
                accessExpiresAtMs: Date.now() + Number(res.expiresInSeconds || 900) * 1000,
                refreshExpiresAtMs: res.refreshExpiresAtUtc ? Date.parse(res.refreshExpiresAtUtc) : null,
                absoluteExpiresAtMs: res.absoluteExpiresAtUtc ? Date.parse(res.absoluteExpiresAtUtc) : null,
                deviceId: res.device?.id || null,
                username: res.device?.username || '',
                role: res.device?.role || 'user',
                scopes: Array.isArray(res.scopes) ? res.scopes : [],
            };
            const savedCreds = await this.storage.setCredentials(creds);
            await this.storage.clearPairing();
            return { status: 'approved', creds: savedCreds };
        }
        return { status: res.status || 'pending' };
    }

    /**
     * Serializes refresh calls across concurrent callers to guarantee single-use rotation safety
     * and session-epoch isolation across revoke/reconnect cycles.
     */
    async refreshTokenSerialized(expectedRefreshToken = null, expectedEpoch = null) {
        if (this.activeRefreshPromise && (expectedEpoch === null || this.activeRefreshEpoch === expectedEpoch)) {
            return this.activeRefreshPromise;
        }
        const refreshTask = (async () => {
            const creds = await this.storage.getCredentials();
            if (!creds?.refreshToken) {
                throw new ApiClientError('AUTH_REQUIRED', 'Extension is not connected.', 401);
            }
            if (expectedEpoch !== null && creds.sessionEpoch !== expectedEpoch) {
                throw new ApiClientError('SESSION_SUPERSEDED', 'Active session changed.', 401);
            }
            if (expectedRefreshToken && creds.refreshToken !== expectedRefreshToken) {
                return creds;
            }
            try {
                const res = await this.rawRequest('POST', '/api/v1/auth/refresh', {
                    body: { refreshToken: creds.refreshToken },
                });
                const next = {
                    ...creds,
                    accessToken: res.accessToken,
                    refreshToken: res.refreshToken,
                    accessExpiresAtMs: Date.now() + Number(res.expiresInSeconds || 900) * 1000,
                    refreshExpiresAtMs: res.refreshExpiresAtUtc ? Date.parse(res.refreshExpiresAtUtc) : creds.refreshExpiresAtMs,
                    absoluteExpiresAtMs: res.absoluteExpiresAtUtc ? Date.parse(res.absoluteExpiresAtUtc) : creds.absoluteExpiresAtMs,
                    scopes: Array.isArray(res.scopes) ? res.scopes : creds.scopes,
                };
                const saved = await this.storage.updateRefreshedCredentials(next, creds.sessionEpoch ?? null);
                if (!saved) {
                    throw new ApiClientError('SESSION_SUPERSEDED', 'Session changed during token refresh.', 401);
                }
                return saved;
            } catch (err) {
                if (
                    err instanceof ApiClientError &&
                    ['TOKEN_INVALID', 'TOKEN_REVOKED', 'TOKEN_EXPIRED', 'REFRESH_REPLAY_DETECTED', 'AUTH_ACCOUNT_PAUSED'].includes(err.code)
                ) {
                    await this.storage.clearPrivateSession({
                        expectedEpoch: creds.sessionEpoch ?? null,
                        errorCode: err.code,
                    });
                }
                throw err;
            }
        })();

        this.activeRefreshEpoch = expectedEpoch;
        this.activeRefreshPromise = refreshTask;

        try {
            return await refreshTask;
        } finally {
            if (this.activeRefreshPromise === refreshTask) {
                this.activeRefreshPromise = null;
                this.activeRefreshEpoch = null;
            }
        }
    }

    async authorizedRequest(method, path, { body = null, idempotencyKey = null } = {}) {
        let creds = await this.storage.getCredentials();
        if (!creds?.accessToken) {
            throw new ApiClientError('AUTH_REQUIRED', 'Extension is not connected.', 401);
        }
        const reqEpoch = creds.sessionEpoch ?? null;

        // Proactively refresh within 30s of access token expiration
        if (creds.accessExpiresAtMs && Date.now() >= creds.accessExpiresAtMs - 30000) {
            creds = await this.refreshTokenSerialized(creds.refreshToken, reqEpoch);
        }

        try {
            return await this.rawRequest(method, path, {
                body,
                bearer: creds.accessToken,
                idempotencyKey,
            });
        } catch (err) {
            if (err instanceof ApiClientError && err.status === 401 && err.code === 'TOKEN_EXPIRED') {
                const refreshed = await this.refreshTokenSerialized(creds.refreshToken, reqEpoch);
                return await this.rawRequest(method, path, {
                    body,
                    bearer: refreshed.accessToken,
                    idempotencyKey,
                });
            }
            if (err instanceof ApiClientError && ['TOKEN_REVOKED', 'TOKEN_INVALID', 'REFRESH_REPLAY_DETECTED', 'AUTH_ACCOUNT_PAUSED'].includes(err.code)) {
                await this.storage.clearPrivateSession({
                    expectedEpoch: reqEpoch,
                    errorCode: err.code,
                });
            }
            throw err;
        }
    }

    async getMe() {
        return this.authorizedRequest('GET', '/api/v1/me');
    }

    async getDomains() {
        return this.authorizedRequest('GET', '/api/v1/domains');
    }

    async getCollections() {
        return this.authorizedRequest('GET', '/api/v1/collections');
    }

    async getAddresses(query = '') {
        const suffix = query ? `?q=${encodeURIComponent(query)}&limit=50` : '?limit=50';
        return this.authorizedRequest('GET', `/api/v1/addresses${suffix}`);
    }

    async createAddress(payload, idempotencyKey) {
        return this.authorizedRequest('POST', '/api/v1/addresses', { body: payload, idempotencyKey });
    }

    async getMessages(params = {}) {
        const qs = new URLSearchParams();
        if (params.addressId) qs.set('addressId', String(params.addressId));
        if (params.unreadOnly) qs.set('unreadOnly', '1');
        qs.set('limit', String(params.limit || 15));
        return this.authorizedRequest('GET', `/api/v1/messages?${qs.toString()}`);
    }

    async getCodes(params = {}) {
        const qs = new URLSearchParams();
        if (params.addressId) qs.set('addressId', String(params.addressId));
        qs.set('limit', String(params.limit || 6));
        return this.authorizedRequest('GET', `/api/v1/codes?${qs.toString()}`);
    }

    async getEvents(since = null) {
        const qs = new URLSearchParams();
        if (since) qs.set('since', since);
        qs.set('limit', '25');
        return this.authorizedRequest('GET', `/api/v1/events?${qs.toString()}`);
    }

    async revokeSelf() {
        const cur = await this.storage.getCredentials();
        const epoch = cur?.sessionEpoch ?? null;
        try {
            await this.authorizedRequest('POST', '/api/v1/devices/revoke-self', { body: {} });
        } finally {
            await this.storage.clearPrivateSession({ expectedEpoch: epoch, errorCode: null });
        }
    }
}
