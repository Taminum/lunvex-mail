/* In-memory application state. Email contents are NEVER persisted in localStorage/IndexedDB. */

const UI_PREF_THEME = 'lunvex_ui_theme';
const UI_PREF_LOCALE = 'lunvex_ui_locale';
const UI_PREF_READER_WIDTH = 'lunvex_ui_reader_width';
const UI_PREF_SCALE = 'lunvex_ui_scale';
const UI_PREF_FONT_SIZE = 'lunvex_ui_font_size';
const UI_PREF_DENSITY = 'lunvex_ui_density';
const UI_PREF_RAIL_W = 'lunvex_rail_w';
const UI_PREF_LIST_W = 'lunvex_list_w';
const UI_PREF_READER_HEIGHTS = 'lunvex_ui_reader_heights';
const MAX_STORED_READER_HEIGHTS = 100;

export const VALID_UI_SCALES = ['90', '100', '110', '125', '150'];

export function normalizeReaderWidth(val) {
    return val === 'full' ? 'full' : 'compact';
}

export function normalizeUiScale(val) {
    const raw = String(val ?? '').trim().toLowerCase();
    if (raw === 'small' || raw === '90') return '90';
    if (raw === '110') return '110';
    if (raw === 'large' || raw === '125') return '125';
    if (raw === '150') return '150';
    return '100';
}

export function normalizeFontSize(val) {
    return normalizeUiScale(val);
}

export function normalizeDensity(val) {
    return val === 'compact' ? 'compact' : 'comfortable';
}

export function getSavedReaderHeight(messageId) {
    if (!messageId) return null;
    try {
        const raw = localStorage.getItem(UI_PREF_READER_HEIGHTS);
        if (!raw) return null;
        const map = JSON.parse(raw);
        if (!map || typeof map !== 'object') return null;
        const entry = map[String(messageId)];
        if (entry && typeof entry.h === 'number' && Number.isFinite(entry.h) && entry.h >= 48) {
            return entry;
        }
        return null;
    } catch {
        return null;
    }
}

export function saveReaderHeight(messageId, heightPx, paneWidth = 0) {
    if (!messageId) return;
    const h = Math.round(Number(heightPx));
    if (!Number.isFinite(h) || h < 48) return;
    try {
        const raw = localStorage.getItem(UI_PREF_READER_HEIGHTS);
        const map = raw ? JSON.parse(raw) : {};
        const nextMap = map && typeof map === 'object' ? { ...map } : {};
        const key = String(messageId);
        delete nextMap[key]; // refresh LRU insertion order
        nextMap[key] = { h, w: Math.round(Number(paneWidth) || 0), ts: Date.now() };
        const keys = Object.keys(nextMap);
        if (keys.length > MAX_STORED_READER_HEIGHTS) {
            const overflow = keys.length - MAX_STORED_READER_HEIGHTS;
            for (let i = 0; i < overflow; i += 1) {
                delete nextMap[keys[i]];
            }
        }
        localStorage.setItem(UI_PREF_READER_HEIGHTS, JSON.stringify(nextMap));
    } catch {
        // Ignore storage errors cleanly
    }
}

export function clearSavedReaderHeight(messageId) {
    if (!messageId) return;
    try {
        const raw = localStorage.getItem(UI_PREF_READER_HEIGHTS);
        if (!raw) return;
        const map = JSON.parse(raw);
        if (!map || typeof map !== 'object') return;
        delete map[String(messageId)];
        localStorage.setItem(UI_PREF_READER_HEIGHTS, JSON.stringify(map));
    } catch {
        // Ignore storage errors cleanly
    }
}

export function clearAllSavedReaderHeights() {
    try {
        localStorage.removeItem(UI_PREF_READER_HEIGHTS);
    } catch {
        // Ignore storage errors cleanly
    }
}

export function loadUiPref(key, fallback) {
    try {
        const v = localStorage.getItem(key);
        return v !== null ? v : fallback;
    } catch {
        return fallback;
    }
}

export function saveUiPref(key, value) {
    try {
        localStorage.setItem(key, String(value));
    } catch {
        // Ignore storage errors in restricted private browsing modes
    }
}

export function clampWidth(val, min, max, fallback) {
    const num = Number(val);
    if (!Number.isFinite(num)) return fallback;
    return Math.min(max, Math.max(min, Math.round(num)));
}

export function createInitialState() {
    return {
        authenticated: false,
        username: '',
        appVersion: '',
        primaryDomain: 'example.test',
        allowRandomAddressGeneration: true,
        enabledTtlPresets: ['10m', '1h', '24h', '7d', 'never'],
        view: 'inbox', // 'inbox' | 'admin'
        adminTab: 'overview',
        adminData: {
            loading: false,
            error: null,
            overview: null,
            policy: null,
            storage: null,
            backups: null,
            antispam: null,
            retention: null,
            system: null,
            logs: null,
            logsFilter: {
                channel: 'all',
                severity: 'all',
                q: '',
                page: 1,
                auditPage: 1,
            },
            spamTestResult: null,
            backupRestoreModalId: null,
            backupPreview: null,
        },
        settings: {
            locale: loadUiPref(UI_PREF_LOCALE, 'en'),
            theme: loadUiPref(UI_PREF_THEME, 'dark'),
            readerWidth: normalizeReaderWidth(loadUiPref(UI_PREF_READER_WIDTH, 'compact')),
            uiScale: normalizeUiScale(loadUiPref(UI_PREF_SCALE, loadUiPref(UI_PREF_FONT_SIZE, '100'))),
            density: normalizeDensity(loadUiPref(UI_PREF_DENSITY, 'comfortable')),
            defaultTtl: '24h',
            soundEnabled: false,
            desktopNotifications: false,
        },
        mobileView: 'addresses', // 'addresses' | 'inbox' | 'reader'
        addressTab: 'active', // 'active' | 'archive'
        selectedScope: 'all', // 'all' | number(addressId)
        selectedMessageId: null,
        selectedMessageDetail: null,
        addresses: [],
        messagesResult: {
            items: [],
            total: 0,
            page: 1,
            perPage: 30,
            totalPages: 1,
            unreadTotal: 0,
            pinnedTotal: 0,
            latestOtp: null,
        },
        systemStatus: null,
        filters: {
            category: 'all',
            unreadOnly: false,
            pinnedOnly: false,
            attachmentsOnly: false,
            spamOnly: false,
            search: '',
            page: 1,
        },
        dismissedOtpMessageId: null,
        showTechDetails: false,
        readerViewMode: 'auto', // 'auto' | 'plain'
        readerOriginalHtml: false, // per-message Original look toggle for HTML emails
        readerCleanMode: false, // per-message distraction-free Reader mode toggle
        offline: !navigator.onLine,
        knownMessageIds: null, // Initialized on first fetch to avoid notifying on page load
        railWidth: clampWidth(loadUiPref(UI_PREF_RAIL_W, 256), 220, 380, 256),
        listWidth: clampWidth(loadUiPref(UI_PREF_LIST_W, 360), 320, 540, 360),
        uiRefs: {
            createMode: 'random',
            createTtl: '24h',
            ttlTargetAddressId: null,
            ttlSelectedPreset: '24h',
            deleteTargetAddressId: null,
            cmdSelectedIndex: 0,
        },
    };
}

export const PREF_KEYS = {
    THEME: UI_PREF_THEME,
    LOCALE: UI_PREF_LOCALE,
    READER_WIDTH: UI_PREF_READER_WIDTH,
    UI_SCALE: UI_PREF_SCALE,
    FONT_SIZE: UI_PREF_FONT_SIZE,
    DENSITY: UI_PREF_DENSITY,
    RAIL_W: UI_PREF_RAIL_W,
    LIST_W: UI_PREF_LIST_W,
};

export function resetPrivateSessionState(state) {
    state.authenticated = false;
    state.username = '';
    state.view = 'inbox';
    state.adminTab = 'overview';
    state.adminData = {
        loading: false,
        error: null,
        overview: null,
        policy: null,
        storage: null,
        backups: null,
        antispam: null,
        retention: null,
        system: null,
        logs: null,
        logsFilter: {
            channel: 'all',
            severity: 'all',
            q: '',
            page: 1,
            auditPage: 1,
        },
        spamTestResult: null,
        backupRestoreModalId: null,
        backupPreview: null,
    };
    state.selectedScope = 'all';
    state.selectedMessageId = null;
    state.selectedMessageDetail = null;
    state.readerOriginalHtml = false;
    state.readerCleanMode = false;
    clearAllSavedReaderHeights();
    state.addresses = [];
    state.messagesResult = {
        items: [],
        total: 0,
        page: 1,
        perPage: 30,
        totalPages: 1,
        unreadTotal: 0,
        pinnedTotal: 0,
        latestOtp: null,
    };
    state.systemStatus = null;
    state.dismissedOtpMessageId = null;
    state.knownMessageIds = null;
}
