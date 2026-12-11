import { EXT_CONFIG } from '../shared/config.js';
import { ApiClientError, LunvexApiClient, generateRandomHex } from '../shared/api.js';
import { tr } from '../shared/i18n.js';
import { ExtensionStorage, getBrowserApi } from '../shared/storage.js';
import { applyCapturedFill, captureEditableTarget, copyOnlyInTab } from '../content/fill.js';

const api = getBrowserApi();
const storage = new ExtensionStorage(api);
const client = new LunvexApiClient({
    origin: EXT_CONFIG.origin,
    storage,
    config: EXT_CONFIG,
});

const ALARM_POLL = 'lunvex_poll_events';
const ALARM_PAIR = 'lunvex_pair_poll';

const MENU_IDS = Object.freeze({
    USE_CURRENT: 'lunvex-use-current',
    GENERATE_FILL: 'lunvex-generate-fill',
    COPY_CURRENT: 'lunvex-copy-current',
});

let activeRefreshPromise = null;
let activeRefreshEpoch = null;
let activeEventPollPromise = null;
let activePairPollPromise = null;

const FATAL_AUTH_CODES = new Set([
    'TOKEN_REVOKED',
    'TOKEN_INVALID',
    'REFRESH_REPLAY_DETECTED',
    'AUTH_ACCOUNT_PAUSED',
    'AUTH_REQUIRED',
]);

function classifyApiErrorCode(err) {
    if (err instanceof ApiClientError) {
        if (err.status === 403 || err.code === 'INSUFFICIENT_SCOPE') return 'INSUFFICIENT_SCOPE';
        if (err.status === 429 || err.code === 'RATE_LIMITED') return 'RATE_LIMITED';
        if (err.status >= 500) return 'SERVER_ERROR';
        return err.code || 'GENERIC';
    }
    return 'NETWORK_ERROR';
}

async function ensureMenus() {
    if (!api?.contextMenus) return;
    const prefs = await storage.getPrefs();
    const locale = prefs.locale;
    try {
        await api.contextMenus.removeAll();
    } catch {
        // Ignore if empty
    }
    api.contextMenus.create({
        id: MENU_IDS.USE_CURRENT,
        title: `Lunvex Mail → ${tr(locale, 'ctxUseCurrent')}`,
        contexts: ['editable'],
    });
    api.contextMenus.create({
        id: MENU_IDS.GENERATE_FILL,
        title: `Lunvex Mail → ${tr(locale, 'ctxGenerateFill')}`,
        contexts: ['editable'],
    });
    api.contextMenus.create({
        id: MENU_IDS.COPY_CURRENT,
        title: `Lunvex Mail → ${tr(locale, 'ctxCopyCurrent')}`,
        contexts: ['editable'],
    });
}

async function updateBadge(unreadCount) {
    if (!api?.action) return;
    const n = Math.max(0, Number(unreadCount) || 0);
    const text = n > 99 ? '99+' : (n > 0 ? String(n) : '');
    await api.action.setBadgeText({ text });
    if (text !== '' && typeof api.action.setBadgeBackgroundColor === 'function') {
        await api.action.setBadgeBackgroundColor({ color: '#C4E86B' });
    }
    if (text !== '' && typeof api.action.setBadgeTextColor === 'function') {
        await api.action.setBadgeTextColor({ color: '#0C0D0E' });
    }
}

async function clearBadge() {
    if (!api?.action) return;
    await api.action.setBadgeText({ text: '' });
}

async function ensurePollAlarm() {
    if (!api?.alarms) return;
    const existing = await api.alarms.get(ALARM_POLL);
    if (!existing) {
        api.alarms.create(ALARM_POLL, { delayInMinutes: 1, periodInMinutes: 1 });
    }
}

async function notifyUiUpdated(type = 'state:updated') {
    try {
        await api.runtime.sendMessage({ type });
    } catch {
        // Popup is closed; normal in MV3
    }
}

async function safeNotify({ title, message, messageId = null }) {
    if (!api?.notifications) return;
    try {
        const hasPerm = await api.permissions.contains({ permissions: ['notifications'] });
        if (!hasPerm) return;
        const notifId = messageId ? `lunvex_msg_${messageId}` : `lunvex_info_${Date.now()}`;
        await api.notifications.create(notifId, {
            type: 'basic',
            iconUrl: api.runtime.getURL('src/icons/icon-128.png'),
            title,
            message,
        });
    } catch {
        // Ignore notification errors cleanly
    }
}

async function resolveSelectedActiveAddress() {
    const cache = await storage.getCache();
    const prefs = await storage.getPrefs();
    const addresses = Array.isArray(cache?.addresses) ? cache.addresses : [];
    const active = addresses.filter((a) => a.effectiveState === 'active');
    if (prefs.currentAddressId) {
        const matched = active.find((a) => Number(a.id) === Number(prefs.currentAddressId));
        if (matched) return matched;
    }
    return active[0] || null;
}

export async function refreshFullWorkspaceData({ forcePoll = false, expectedEpoch = null } = {}) {
    const creds = await storage.getCredentials();
    if (!creds?.accessToken) {
        if (expectedEpoch === null) {
            await clearBadge();
        }
        return { authenticated: false };
    }

    const runEpoch = Number(creds.sessionEpoch || 0);
    if (expectedEpoch !== null && runEpoch !== Number(expectedEpoch)) {
        return { authenticated: false, superseded: true };
    }

    if (activeRefreshPromise && activeRefreshEpoch === runEpoch) {
        return activeRefreshPromise;
    }

    const refreshTask = (async () => {
        try {
            const existingCache = await storage.getCache();
            if (!existingCache) {
                await storage.updateSync({ syncStatus: 'syncing', lastErrorCode: null }, runEpoch);
            }

            const prefs = await storage.getPrefs();
            const [me, domainsRes, collectionsRes, addressesRes] = await Promise.all([
                client.getMe(),
                client.getDomains(),
                client.getCollections(),
                client.getAddresses(''),
            ]);

            if ((await storage.getSessionEpoch()) !== runEpoch) {
                return { authenticated: false, superseded: true };
            }

            const addresses = Array.isArray(addressesRes?.addresses) ? addressesRes.addresses : [];
            let selectedAddrId = prefs.currentAddressId;
            const activeAddrs = addresses.filter((a) => a.effectiveState === 'active');
            if (selectedAddrId && !addresses.some((a) => Number(a.id) === Number(selectedAddrId))) {
                selectedAddrId = activeAddrs[0]?.id ?? null;
                await storage.updatePrefs({ currentAddressId: selectedAddrId });
            } else if (!selectedAddrId && activeAddrs[0]) {
                selectedAddrId = activeAddrs[0].id;
                await storage.updatePrefs({ currentAddressId: selectedAddrId });
            }

            const filterAddrId = prefs.filterCurrentOnly && selectedAddrId ? Number(selectedAddrId) : null;
            const [msgRes, codesRes] = await Promise.all([
                client.getMessages({ addressId: filterAddrId, limit: 15 }),
                client.getCodes({ addressId: filterAddrId, limit: 8 }),
            ]);

            const nextCache = {
                updatedAtMs: Date.now(),
                me,
                domains: Array.isArray(domainsRes?.domains) ? domainsRes.domains : [],
                canCreate: Boolean(domainsRes?.canCreate),
                collections: Array.isArray(collectionsRes?.collections) ? collectionsRes.collections : [],
                virtualUncategorized: collectionsRes?.virtualUncategorized || null,
                addresses,
                messages: Array.isArray(msgRes?.messages) ? msgRes.messages : [],
                unreadTotal: Number(msgRes?.unreadTotal || 0),
                codes: Array.isArray(codesRes?.codes) ? codesRes.codes : [],
            };

            const cacheWritten = await storage.setCache(nextCache, runEpoch);
            if (!cacheWritten) {
                return { authenticated: false, superseded: true };
            }

            await storage.updateSync(
                {
                    syncStatus: 'ready',
                    lastErrorCode: null,
                    backoffStep: 0,
                    nextAllowedPollAtMs: 0,
                    unreadCount: nextCache.unreadTotal,
                },
                runEpoch
            );
            await updateBadge(nextCache.unreadTotal);

            if (forcePoll) {
                await pollIncrementalEvents({ suppressNotifications: true }).catch(() => {});
            }

            await ensurePollAlarm();
            await notifyUiUpdated('state:updated');
            return { authenticated: true, cache: nextCache };
        } catch (err) {
            const code = classifyApiErrorCode(err);
            const curEpoch = await storage.getSessionEpoch();
            if (curEpoch !== runEpoch || code === 'SESSION_SUPERSEDED') {
                return { authenticated: false, superseded: true };
            }
            if (FATAL_AUTH_CODES.has(code)) {
                await clearBadge();
                if (api?.alarms) await api.alarms.clear(ALARM_POLL);
            } else {
                await storage.updateSync({ syncStatus: 'error', lastErrorCode: code }, runEpoch);
            }
            await notifyUiUpdated('state:updated');
            throw err;
        }
    })();

    activeRefreshEpoch = runEpoch;
    activeRefreshPromise = refreshTask;

    try {
        return await refreshTask;
    } finally {
        if (activeRefreshPromise === refreshTask) {
            activeRefreshPromise = null;
            activeRefreshEpoch = null;
        }
    }
}

async function syncWorkspaceWithBoundedRetry(expectedEpoch) {
    const transientCodes = new Set(['NETWORK_ERROR', 'SERVER_ERROR', 'RATE_LIMITED']);
    for (let attempt = 1; attempt <= 3; attempt += 1) {
        if ((await storage.getSessionEpoch()) !== Number(expectedEpoch)) {
            return { authenticated: false, superseded: true };
        }
        try {
            return await refreshFullWorkspaceData({ forcePoll: true, expectedEpoch });
        } catch (err) {
            const code = classifyApiErrorCode(err);
            if (!transientCodes.has(code) || attempt >= 3) {
                return { authenticated: true, ok: false, errorCode: code };
            }
            const waitMs = err instanceof ApiClientError && err.retryAfterSeconds > 0
                ? Math.min(3000, err.retryAfterSeconds * 1000)
                : 350 * attempt;
            await new Promise((r) => setTimeout(r, waitMs));
        }
    }
    return { authenticated: true, ok: false, errorCode: 'NETWORK_ERROR' };
}

export async function pollIncrementalEvents({ suppressNotifications = false } = {}) {
    if (activeEventPollPromise) return activeEventPollPromise;

    activeEventPollPromise = (async () => {
        const creds = await storage.getCredentials();
        if (!creds?.accessToken) {
            await clearBadge();
            return;
        }
        const runEpoch = Number(creds.sessionEpoch || 0);

        const sync = await storage.getSync();
        if (sync.nextAllowedPollAtMs && Date.now() < sync.nextAllowedPollAtMs && !suppressNotifications) {
            return;
        }

        try {
            const res = await client.getEvents(sync.eventCursor || null);
            if ((await storage.getSessionEpoch()) !== runEpoch) {
                return;
            }
            const seen = new Set(Array.isArray(sync.seenEventIds) ? sync.seenEventIds : []);
            const incomingEvents = Array.isArray(res?.events) ? res.events : [];
            const newEvents = [];
            for (const evt of incomingEvents) {
                const key = String(evt.eventId || evt.messageId || '');
                if (!key || seen.has(key)) continue;
                seen.add(key);
                newEvents.push(evt);
            }

            await storage.updateSync(
                {
                    eventCursor: res.cursor || sync.eventCursor,
                    seenEventIds: [...seen],
                    backoffStep: 0,
                    nextAllowedPollAtMs: 0,
                    lastErrorCode: null,
                    lastPollAtMs: Date.now(),
                    unreadCount: Number(res.unreadCount || 0),
                },
                runEpoch
            );
            await updateBadge(res.unreadCount || 0);

            if (newEvents.length > 0 || res.resyncRequired) {
                const prefs = await storage.getPrefs();
                if (!suppressNotifications && !res.baseline && newEvents.length > 0 && prefs.notificationsEnabled) {
                    const latest = newEvents[newEvents.length - 1];
                    const title = tr(prefs.locale, 'appName');
                    const message = prefs.notificationPreviewEnabled
                        ? `${latest.senderName || latest.senderAddress} · ${latest.subject} (${latest.envelopeRecipient})`
                        : `${latest.envelopeRecipient}`;
                    await safeNotify({ title, message, messageId: latest.messageId });
                }
                // Refresh popup cache in background if unread/messages changed
                await refreshFullWorkspaceData({ forcePoll: false, expectedEpoch: runEpoch }).catch(() => {});
            }
        } catch (err) {
            const code = classifyApiErrorCode(err);
            if ((await storage.getSessionEpoch()) !== runEpoch || code === 'SESSION_SUPERSEDED') {
                return;
            }
            if (FATAL_AUTH_CODES.has(code)) {
                await clearBadge();
                if (api?.alarms) await api.alarms.clear(ALARM_POLL);
                await notifyUiUpdated('state:updated');
                return;
            }
            const nextStep = Math.min(4, Number(sync.backoffStep || 0) + 1);
            const retryMs = err instanceof ApiClientError && err.retryAfterSeconds > 0
                ? err.retryAfterSeconds * 1000
                : Math.min(300000, 30000 * (2 ** (nextStep - 1)));
            await storage.updateSync(
                {
                    backoffStep: nextStep,
                    nextAllowedPollAtMs: Date.now() + retryMs,
                    lastErrorCode: code,
                    lastPollAtMs: Date.now(),
                },
                runEpoch
            );
        }
    })();

    try {
        return await activeEventPollPromise;
    } finally {
        activeEventPollPromise = null;
    }
}

async function checkPairingStep() {
    if (activePairPollPromise) return activePairPollPromise;

    activePairPollPromise = (async () => {
        const pairing = await storage.getPairing();
        if (!pairing) {
            if (api?.alarms) await api.alarms.clear(ALARM_PAIR);
            return { status: 'none' };
        }
        if (pairing.expiresAtMs && Date.now() > pairing.expiresAtMs) {
            await storage.clearPairing();
            await storage.updateSync({ syncStatus: 'error', lastErrorCode: 'PAIRING_EXPIRED' });
            if (api?.alarms) await api.alarms.clear(ALARM_PAIR);
            await notifyUiUpdated('state:updated');
            return { status: 'expired' };
        }

        let res;
        try {
            res = await client.pollPairing(pairing);
        } catch (err) {
            const code = classifyApiErrorCode(err);
            if (['PAIRING_EXPIRED', 'PAIRING_DENIED', 'PAIRING_ALREADY_CONSUMED', 'AUTH_ACCOUNT_PAUSED', 'PAIRING_INVALID', 'PAIRING_VERIFIER_INVALID'].includes(code)) {
                await storage.clearPairing();
                await storage.updateSync({ syncStatus: 'error', lastErrorCode: code });
                if (api?.alarms) await api.alarms.clear(ALARM_PAIR);
                await notifyUiUpdated('state:updated');
                return { status: 'failed', errorCode: code };
            }
            return { status: 'pending', errorCode: code };
        }

        if (res?.status === 'approved' && res.creds) {
            if (api?.alarms) await api.alarms.clear(ALARM_PAIR);
            await notifyUiUpdated('state:updated');
            await syncWorkspaceWithBoundedRetry(res.creds.sessionEpoch);
        }
        return res;
    })();

    try {
        return await activePairPollPromise;
    } finally {
        activePairPollPromise = null;
    }
}

async function handleContextFill(info, tab, { generateNew = false, copyOnly = false } = {}) {
    const prefs = await storage.getPrefs();
    const locale = prefs.locale;
    const creds = await storage.getCredentials();
    if (!creds?.accessToken) {
        await safeNotify({ title: tr(locale, 'appName'), message: tr(locale, 'errors.AUTH_REQUIRED') });
        return;
    }

    const tabId = tab?.id;
    const frameId = Number.isInteger(info?.frameId) ? info.frameId : 0;
    if (!tabId || tabId < 0) return;

    if (copyOnly) {
        const cur = await resolveSelectedActiveAddress();
        if (!cur) {
            await safeNotify({ title: tr(locale, 'appName'), message: tr(locale, 'ctxNoCurrent') });
            return;
        }
        try {
            await api.scripting.executeScript({
                target: { tabId, frameIds: [frameId] },
                func: copyOnlyInTab,
                args: [{ text: cur.fullAddress, toastText: tr(locale, 'copiedAddress') }],
            });
        } catch {
            await safeNotify({ title: tr(locale, 'appName'), message: cur.fullAddress });
        }
        return;
    }

    let captured = null;
    try {
        const capResults = await api.scripting.executeScript({
            target: { tabId, frameIds: [frameId] },
            func: captureEditableTarget,
        });
        captured = capResults?.[0]?.result || null;
    } catch {
        captured = null;
    }

    let addressToFill = null;
    if (generateNew) {
        try {
            const cache = await storage.getCache();
            const defaultDomain = cache?.me?.preferences?.defaultDomain || cache?.domains?.[0]?.domain || null;
            const ttlPreset = cache?.me?.capabilities?.defaultTtlPreset || '24h';
            const idemKey = `ext_ctx_${generateRandomHex(12)}`;
            const res = await client.createAddress(
                {
                    random: true,
                    domain: defaultDomain,
                    ttlPreset,
                    collectionId: 'auto',
                },
                idemKey
            );
            addressToFill = res?.address?.fullAddress || null;
            if (res?.address?.id) {
                await storage.updatePrefs({ currentAddressId: res.address.id });
            }
            await refreshFullWorkspaceData({ forcePoll: false }).catch(() => {});
        } catch (err) {
            const code = err instanceof ApiClientError ? err.code : 'GENERIC';
            await safeNotify({
                title: tr(locale, 'appName'),
                message: tr(locale, `errors.${code}`) || tr(locale, 'errors.GENERIC'),
            });
            return;
        }
    } else {
        const cur = await resolveSelectedActiveAddress();
        addressToFill = cur?.fullAddress || null;
        if (!addressToFill) {
            await safeNotify({ title: tr(locale, 'appName'), message: tr(locale, 'ctxNoCurrent') });
            return;
        }
    }

    if (!captured?.ok) {
        try {
            await api.scripting.executeScript({
                target: { tabId },
                func: copyOnlyInTab,
                args: [{ text: addressToFill, toastText: tr(locale, 'ctxProtectedPage') }],
            });
        } catch {
            await safeNotify({
                title: tr(locale, 'appName'),
                message: `${tr(locale, 'ctxProtectedPage')} ${addressToFill}`,
            });
        }
        return;
    }

    try {
        const applyRes = await api.scripting.executeScript({
            target: { tabId, frameIds: [frameId] },
            func: applyCapturedFill,
            args: [{
                token: captured.token,
                address: addressToFill,
                confirmText: tr(locale, 'ctxNonEmptyConfirm'),
                changedMsg: tr(locale, 'ctxChangedTarget'),
                filledMsg: `${tr(locale, 'copiedAddress')}: ${addressToFill}`,
                copiedMsg: tr(locale, 'ctxProtectedPage'),
            }],
        });
        const outcome = applyRes?.[0]?.result;
        if (!outcome?.ok && outcome?.reason === 'target_changed' && !outcome?.copied) {
            await safeNotify({ title: tr(locale, 'appName'), message: `${tr(locale, 'ctxChangedTarget')} ${addressToFill}` });
        }
    } catch {
        await safeNotify({ title: tr(locale, 'appName'), message: `${tr(locale, 'ctxProtectedPage')} ${addressToFill}` });
    }
}

async function handleActionMessage(msg) {
    switch (msg.type) {
        case 'popup:getState': {
            const pairing = await storage.getPairing();
            if (pairing) {
                await checkPairingStep().catch(() => {});
            }
            const [freshCreds, freshPairing, prefs, freshSync, freshCache] = await Promise.all([
                storage.getCredentials(),
                storage.getPairing(),
                storage.getPrefs(),
                storage.getSync(),
                storage.getCache(),
            ]);
            if (freshCreds?.accessToken && !freshCache && freshSync?.syncStatus !== 'error') {
                refreshFullWorkspaceData({
                    forcePoll: false,
                    expectedEpoch: freshCreds.sessionEpoch ?? null,
                }).catch(() => {});
            }
            return {
                ok: true,
                config: EXT_CONFIG,
                creds: freshCreds ? { username: freshCreds.username, role: freshCreds.role, deviceId: freshCreds.deviceId, sessionEpoch: freshCreds.sessionEpoch } : null,
                pairing: freshPairing ? { userCode: freshPairing.userCode, verificationHash: freshPairing.verificationHash, expiresAtMs: freshPairing.expiresAtMs } : null,
                prefs,
                sync: freshSync,
                cache: freshCache,
            };
        }

        case 'popup:pairStart': {
            if (api?.alarms) {
                await api.alarms.clear(ALARM_POLL);
                await api.alarms.clear(ALARM_PAIR);
            }
            await clearBadge();
            await storage.clearPrivateSession({ errorCode: null });
            const pairing = await client.startPairing();
            if (api?.tabs?.create) {
                await api.tabs.create({ url: `${EXT_CONFIG.origin}/${pairing.verificationHash}` });
            }
            if (api?.alarms) {
                api.alarms.create(ALARM_PAIR, { delayInMinutes: 0.05, periodInMinutes: 0.05 });
            }
            // Fast poll loop for up to ~30s while browser/popup awaits user click
            (async () => {
                for (let i = 0; i < 15; i += 1) {
                    await new Promise((r) => setTimeout(r, 1500));
                    const p = await storage.getPairing();
                    if (!p) break;
                    const res = await checkPairingStep().catch(() => ({ status: 'pending' }));
                    if (res.status !== 'pending') break;
                }
            })();
            return {
                ok: true,
                pairing: { userCode: pairing.userCode, verificationHash: pairing.verificationHash, expiresAtMs: pairing.expiresAtMs },
            };
        }

        case 'popup:pairPollNow': {
            const res = await checkPairingStep();
            return { ok: true, result: res };
        }

        case 'popup:pairOpenTab': {
            const pairing = await storage.getPairing();
            if (!pairing) return { ok: false, code: 'PAIRING_NOT_FOUND' };
            if (api?.tabs?.create) {
                await api.tabs.create({ url: `${EXT_CONFIG.origin}/${pairing.verificationHash}` });
            }
            return { ok: true };
        }

        case 'popup:pairCancel': {
            await storage.clearPairing();
            if (api?.alarms) await api.alarms.clear(ALARM_PAIR);
            return { ok: true };
        }

        case 'popup:disconnect': {
            if (api?.alarms) {
                await api.alarms.clear(ALARM_POLL);
                await api.alarms.clear(ALARM_PAIR);
            }
            await client.revokeSelf();
            await clearBadge();
            return { ok: true };
        }

        case 'popup:refresh': {
            try {
                const res = await refreshFullWorkspaceData({ forcePoll: true });
                if (res && res.superseded) {
                    return { ok: false, errorCode: 'SESSION_SUPERSEDED', message: 'Session changed' };
                }
                return { ok: true, ...res };
            } catch (err) {
                const code = classifyApiErrorCode(err);
                return { ok: false, errorCode: code, message: err.message };
            }
        }

        case 'popup:createAddress': {
            const payload = msg.payload && typeof msg.payload === 'object' ? msg.payload : {};
            const idemKey = typeof msg.idempotencyKey === 'string' && msg.idempotencyKey ? msg.idempotencyKey : `ext_${generateRandomHex(12)}`;
            try {
                const res = await client.createAddress(payload, idemKey);
                if (res?.address?.id) {
                    await storage.updatePrefs({ currentAddressId: res.address.id });
                }
                const full = await refreshFullWorkspaceData({ forcePoll: false }).catch(() => null);
                await notifyUiUpdated('state:updated');
                return { ok: true, address: res.address, cache: full?.cache || null };
            } catch (err) {
                const code = err instanceof ApiClientError ? err.code : 'NETWORK_ERROR';
                await storage.updateSync({ lastErrorCode: code });
                return { ok: false, errorCode: code, message: err.message };
            }
        }

        case 'popup:selectAddress': {
            const nextId = msg.addressId ? Number(msg.addressId) : null;
            await storage.updatePrefs({ currentAddressId: nextId });
            await refreshFullWorkspaceData({ forcePoll: false }).catch(() => {});
            return { ok: true };
        }

        case 'popup:updatePrefs': {
            const patch = msg.patch && typeof msg.patch === 'object' ? msg.patch : {};
            const next = await storage.updatePrefs(patch);
            if (Object.prototype.hasOwnProperty.call(patch, 'locale')) {
                await ensureMenus();
            }
            if (Object.prototype.hasOwnProperty.call(patch, 'filterCurrentOnly')) {
                await refreshFullWorkspaceData({ forcePoll: false }).catch(() => {});
            }
            return { ok: true, prefs: next };
        }

        default:
            return { ok: false, errorCode: 'UNKNOWN_COMMAND' };
    }
}

if (api?.runtime) {
    api.runtime.onInstalled.addListener(async () => {
        await storage.hardenAccessLevel();
        await ensureMenus();
        const creds = await storage.getCredentials();
        if (creds?.accessToken) {
            await ensurePollAlarm();
            await refreshFullWorkspaceData({ forcePoll: false }).catch(() => {});
        }
    });

    api.runtime.onStartup?.addListener(async () => {
        await storage.hardenAccessLevel();
        await ensureMenus();
        const creds = await storage.getCredentials();
        if (creds?.accessToken) {
            await ensurePollAlarm();
            await pollIncrementalEvents({ suppressNotifications: false });
        }
    });

    api.alarms?.onAlarm.addListener(async (alarm) => {
        if (alarm.name === ALARM_POLL) {
            await pollIncrementalEvents({ suppressNotifications: false });
        } else if (alarm.name === ALARM_PAIR) {
            await checkPairingStep();
        }
    });

    api.contextMenus?.onClicked.addListener(async (info, tab) => {
        if (info.menuItemId === MENU_IDS.USE_CURRENT) {
            await handleContextFill(info, tab, { generateNew: false });
        } else if (info.menuItemId === MENU_IDS.GENERATE_FILL) {
            await handleContextFill(info, tab, { generateNew: true });
        } else if (info.menuItemId === MENU_IDS.COPY_CURRENT) {
            await handleContextFill(info, tab, { copyOnly: true });
        }
    });

    api.commands?.onCommand.addListener(async (command) => {
        if (command === 'copy-current-address') {
            const [tab] = await api.tabs.query({ active: true, currentWindow: true });
            if (tab) {
                await handleContextFill({ frameId: 0 }, tab, { copyOnly: true });
            }
        }
    });

    api.notifications?.onClicked.addListener(async (notificationId) => {
        if (notificationId.startsWith('lunvex_msg_')) {
            const msgId = Number(notificationId.slice('lunvex_msg_'.length));
            if (Number.isInteger(msgId) && msgId > 0 && api.tabs?.create) {
                await api.tabs.create({ url: `${EXT_CONFIG.origin}/#mail?msg=${msgId}` });
            }
        }
    });

    api.runtime.onMessage.addListener((message, sender, sendResponse) => {
        if (sender?.id !== api.runtime.id) {
            return false;
        }
        if (!message || typeof message.type !== 'string' || !message.type.startsWith('popup:')) {
            return false;
        }
        (async () => {
            try {
                const reply = await handleActionMessage(message);
                sendResponse(reply);
            } catch (err) {
                sendResponse({ ok: false, errorCode: 'GENERIC', message: err?.message || 'Error' });
            }
        })();
        return true;
    });
}
