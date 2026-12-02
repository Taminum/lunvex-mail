/* In-memory application state. Email contents are NEVER persisted in localStorage/IndexedDB. */

const UI_PREF_THEME = 'lunvex_ui_theme';
const UI_PREF_LOCALE = 'lunvex_ui_locale';
const UI_PREF_READER_WIDTH = 'lunvex_ui_reader_width';
const UI_PREF_RAIL_W = 'lunvex_rail_w';
const UI_PREF_LIST_W = 'lunvex_list_w';

export function normalizeReaderWidth(val) {
    return val === 'full' ? 'full' : 'compact';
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
        offline: !navigator.onLine,
        knownMessageIds: null, // Initialized on first fetch to avoid notifying on page load
        railWidth: clampWidth(loadUiPref(UI_PREF_RAIL_W, 304), 250, 380, 304),
        listWidth: clampWidth(loadUiPref(UI_PREF_LIST_W, 432), 340, 540, 432),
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
