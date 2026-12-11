/* In-memory application state. Email contents are NEVER persisted in localStorage/IndexedDB. */

const UI_PREF_THEME = 'lunvex_ui_theme';
const UI_PREF_LOCALE = 'lunvex_ui_locale';
const UI_PREF_READER_WIDTH = 'lunvex_ui_reader_width';
const UI_PREF_SCALE = 'lunvex_ui_scale';
const UI_PREF_FONT_SIZE = 'lunvex_ui_font_size';
const UI_PREF_DENSITY = 'lunvex_ui_density';
const UI_PREF_SIDEBAR_OPEN = 'lunvex_ui_sidebar_open';
const UI_PREF_SIDEBAR_W = 'lunvex_ui_sidebar_w';
const UI_PREF_READER_SHARE = 'lunvex_ui_reader_share';
const UI_PREF_READER_HEIGHTS_PREFIX = 'lunvex_ui_reader_heights_u_';
const MAX_STORED_READER_HEIGHTS = 100;
let activeAccountScopeId = 'anon';

export function setStorageAccountScope(ownerId) {
    activeAccountScopeId = ownerId && Number(ownerId) > 0 ? String(Number(ownerId)) : 'anon';
}

function getScopedHeightsKey() {
    return `${UI_PREF_READER_HEIGHTS_PREFIX}${activeAccountScopeId}`;
}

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

export function clampNumber(val, min, max, fallback) {
    const num = Number(val);
    if (!Number.isFinite(num)) return fallback;
    return Math.min(max, Math.max(min, num));
}

export function clampWidth(val, min, max, fallback) {
    const num = Number(val);
    if (!Number.isFinite(num)) return fallback;
    return Math.min(max, Math.max(min, Math.round(num)));
}

export function getSavedReaderHeight(messageId) {
    if (!messageId) return null;
    try {
        const raw = localStorage.getItem(getScopedHeightsKey());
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
        const scopedKey = getScopedHeightsKey();
        const raw = localStorage.getItem(scopedKey);
        const map = raw ? JSON.parse(raw) : {};
        const nextMap = map && typeof map === 'object' ? { ...map } : {};
        const key = String(messageId);
        delete nextMap[key];
        nextMap[key] = { h, w: Math.round(Number(paneWidth) || 0), ts: Date.now() };
        const keys = Object.keys(nextMap);
        if (keys.length > MAX_STORED_READER_HEIGHTS) {
            const overflow = keys.length - MAX_STORED_READER_HEIGHTS;
            for (let i = 0; i < overflow; i += 1) {
                delete nextMap[keys[i]];
            }
        }
        localStorage.setItem(scopedKey, JSON.stringify(nextMap));
    } catch {
        // Ignore storage errors cleanly
    }
}

export function clearSavedReaderHeight(messageId) {
    if (!messageId) return;
    try {
        const scopedKey = getScopedHeightsKey();
        const raw = localStorage.getItem(scopedKey);
        if (!raw) return;
        const map = JSON.parse(raw);
        if (!map || typeof map !== 'object') return;
        delete map[String(messageId)];
        localStorage.setItem(scopedKey, JSON.stringify(map));
    } catch {
        // Ignore storage errors cleanly
    }
}

export function clearAllSavedReaderHeights() {
    try {
        localStorage.removeItem(getScopedHeightsKey());
        localStorage.removeItem('lunvex_ui_reader_heights');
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

export function createInitialState() {
    const savedSidebarOpen = loadUiPref(UI_PREF_SIDEBAR_OPEN, '1') !== '0';
    const savedSidebarWidth = clampWidth(loadUiPref(UI_PREF_SIDEBAR_W, 272), 180, 420, 272);
    const savedReaderShare = clampNumber(loadUiPref(UI_PREF_READER_SHARE, 58), 30, 70, 58);

    return {
        authenticated: false,
        ownerId: null,
        username: '',
        role: 'user',
        appVersion: '',
        primaryDomain: 'example.test',
        defaultDomain: null,
        domains: [],
        filterDomains: [],
        limits: { globalQuotaBytes: 0, quotaBytes: 0, maxActiveAddresses: 0 },
        allowRandomAddressGeneration: true,
        enabledTtlPresets: ['10m', '1h', '24h', '7d', 'never'],
        view: 'mail', // 'mail' | 'addresses' | 'settings' | 'admin'
        settingsTab: 'general',
        settingsMobileDrawerOpen: false,
        adminTab: 'overview',
        adminMobileDrawerOpen: false,
        adminData: {
            loading: false,
            error: null,
            overview: null,
            users: null,
            domains: null,
            policy: null,
            storage: null,
            backups: null,
            antispam: null,
            retention: null,
            system: null,
            logs: null,
            userSecurityTab: 'password',
            userSecurityUserId: null,
            usersFilter: {
                q: '',
                status: 'all',
                role: 'all',
            },
            domainsFilter: {
                q: '',
                status: 'all',
            },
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
            activeDnsModalDomainId: null,
            activeDnsReport: null,
        },
        settings: {
            locale: loadUiPref(UI_PREF_LOCALE, 'en'),
            theme: loadUiPref(UI_PREF_THEME, 'dark'),
            readerWidth: normalizeReaderWidth(loadUiPref(UI_PREF_READER_WIDTH, 'compact')),
            uiScale: normalizeUiScale(loadUiPref(UI_PREF_SCALE, loadUiPref(UI_PREF_FONT_SIZE, '100'))),
            density: normalizeDensity(loadUiPref(UI_PREF_DENSITY, 'comfortable')),
            defaultTtl: '24h',
            defaultDomain: null,
            soundEnabled: false,
            desktopNotifications: false,
            sidebarOpen: savedSidebarOpen,
            sidebarWidth: savedSidebarWidth,
            readerShare: savedReaderShare,
        },
        // Scope: { type: 'all' } | { type: 'address', id: number } | { type: 'collection', id: number } | { type: 'uncategorized' }
        selectedScope: { type: 'all' },
        activeAddressId: null,
        collections: [],
        expandedCollectionKeys: new Set(['personal']),
        collectionsAutoExpandedOnce: false,
        sidebarSearch: '',
        addressViewSearch: '',
        addressViewCollectionFilter: 'all', // 'all' | 'uncategorized' | String(collectionId)
        addressViewDomainFilter: 'all',
        addressViewStatusFilter: 'all', // 'all' | 'active' | 'archive'
        selectedMessageId: null,
        lastOpenedMessageId: null,
        savedListScrollTop: 0,
        selectedMessageDetail: null,
        readerFullscreen: false,
        addresses: [],
        messagesResult: {
            items: [],
            total: 0,
            page: 1,
            perPage: 30,
            totalPages: 1,
            scopeTotal: 0,
            codesTotal: 0,
            unreadTotal: 0,
            pinnedTotal: 0,
            spamTotal: 0,
            latestOtp: null,
        },
        systemStatus: null,
        backendReachable: true,
        integrations: {
            loaded: false,
            loading: false,
            error: null,
            catalog: null,
            devices: [],
            tokens: [],
            availableScopes: ['profile:read', 'addresses:read', 'addresses:create', 'messages:read', 'codes:read', 'events:read'],
            defaultExpiryDays: 30,
            maxExpiryDays: 90,
            newPatPlaintext: null,
            newPatMeta: null,
            pendingPairCode: null,
            pendingPairData: null,
            pendingPairError: null,
            userSecurityIntegrations: null,
        },
        filters: {
            tab: 'all', // 'all' | 'codes' | 'unread' | 'pinned' | 'spam'
            domain: 'all',
            category: 'all',
            attachmentsOnly: false,
            sort: 'desc',
            search: '',
            page: 1,
        },
        showTechDetails: false,
        readerViewMode: 'auto', // 'auto' | 'plain'
        readerOriginalHtml: false,
        readerCleanMode: false,
        offline: !navigator.onLine,
        knownMessageIds: null,
        desktopSidebarOpen: savedSidebarOpen,
        sidebarWidth: savedSidebarWidth,
        readerShare: savedReaderShare,
        dndState: {
            draggingAddressId: null,
            moveSeqByAddress: {},
        },
        uiRefs: {
            quickLocal: '',
            quickDomain: '',
            quickTtl: '24h',
            quickCollection: 'auto',
            quickError: '',
            quickCreatedManualFallback: null,
            createBusy: false,
            ttlTargetAddressId: null,
            ttlSelectedPreset: '24h',
            deleteTargetAddressId: null,
            collectionModalMode: 'create', // 'create' | 'rename'
            collectionTargetId: null,
            deleteCollectionTargetId: null,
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
    SIDEBAR_OPEN: UI_PREF_SIDEBAR_OPEN,
    SIDEBAR_W: UI_PREF_SIDEBAR_W,
    READER_SHARE: UI_PREF_READER_SHARE,
};

export function resetPrivateSessionState(state) {
    state.authenticated = false;
    state.ownerId = null;
    state.username = '';
    state.role = 'user';
    state.defaultDomain = null;
    state.domains = [];
    state.filterDomains = [];
    state.limits = { globalQuotaBytes: 0, quotaBytes: 0, maxActiveAddresses: 0 };
    state.view = 'mail';
    state.settingsTab = 'general';
    state.settingsMobileDrawerOpen = false;
    state.adminTab = 'overview';
    state.adminMobileDrawerOpen = false;
    state.adminData = {
        loading: false,
        error: null,
        overview: null,
        users: null,
        domains: null,
        policy: null,
        storage: null,
        backups: null,
        antispam: null,
        retention: null,
        system: null,
        logs: null,
        userSecurityTab: 'password',
        userSecurityUserId: null,
        usersFilter: { q: '', status: 'all', role: 'all' },
        domainsFilter: { q: '', status: 'all' },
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
        activeDnsModalDomainId: null,
        activeDnsReport: null,
        userSecurityTab: 'password',
        userSecurityUserId: null,
    };
    state.selectedScope = { type: 'all' };
    state.activeAddressId = null;
    state.collections = [];
    state.expandedCollectionKeys = new Set(['personal']);
    state.collectionsAutoExpandedOnce = false;
    state.sidebarSearch = '';
    state.addressViewSearch = '';
    state.addressViewCollectionFilter = 'all';
    state.addressViewDomainFilter = 'all';
    state.addressViewStatusFilter = 'all';
    state.filters = {
        tab: 'all',
        domain: 'all',
        category: 'all',
        attachmentsOnly: false,
        sort: 'desc',
        search: '',
        page: 1,
    };
    state.selectedMessageId = null;
    state.lastOpenedMessageId = null;
    state.selectedMessageDetail = null;
    state.readerFullscreen = false;
    state.readerOriginalHtml = false;
    state.readerCleanMode = false;
    clearAllSavedReaderHeights();
    setStorageAccountScope(null);
    state.addresses = [];
    state.messagesResult = {
        items: [],
        total: 0,
        page: 1,
        perPage: 30,
        totalPages: 1,
        scopeTotal: 0,
        codesTotal: 0,
        unreadTotal: 0,
        pinnedTotal: 0,
        spamTotal: 0,
        latestOtp: null,
    };
    state.systemStatus = null;
    state.integrations = {
        loaded: false,
        loading: false,
        error: null,
        catalog: null,
        devices: [],
        tokens: [],
        availableScopes: ['profile:read', 'addresses:read', 'addresses:create', 'messages:read', 'codes:read', 'events:read'],
        defaultExpiryDays: 30,
        maxExpiryDays: 90,
        newPatPlaintext: null,
        newPatMeta: null,
        pendingPairCode: null,
        pendingPairData: null,
        pendingPairError: null,
        userSecurityIntegrations: null,
    };
    state.knownMessageIds = null;
    state.dndState = { draggingAddressId: null, moveSeqByAddress: {} };
    state.uiRefs.quickLocal = '';
    state.uiRefs.quickDomain = '';
    state.uiRefs.quickError = '';
    state.uiRefs.quickCreatedManualFallback = null;
}
