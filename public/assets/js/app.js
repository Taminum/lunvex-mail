/* Main application controller for Lunvex Mail v1.2.0 */

import { api, ApiError, setCsrfToken, setLoginCsrfToken } from '/assets/js/api.js';
import { ADMIN_TABS, renderAdminWorkspace } from '/assets/js/admin.js';
import {
    renderDomainDepsModalHtml,
    renderDomainDnsModalHtml,
    renderDomainFormModalHtml,
    renderUserModalHtml,
    renderUserSecurityModalHtml,
} from '/assets/js/admin-domains-users.js';
import { getLocale, setLocale, t } from '/assets/js/i18n.js';
import { copyToClipboard, hideToast, notifyNewMessages, showToast } from '/assets/js/notifications.js';
import {
    clampNumber,
    clampWidth,
    clearAllSavedReaderHeights,
    clearSavedReaderHeight,
    createInitialState,
    normalizeDensity,
    normalizeReaderWidth,
    normalizeUiScale,
    PREF_KEYS,
    resetPrivateSessionState,
    saveReaderHeight,
    saveUiPref,
    setStorageAccountScope,
} from '/assets/js/state.js';
import {
    applyReaderWidthUi,
    clampReaderHeightForViewport,
    escapeHtml,
    estimateHtmlFrameHeight,
    formatLocalDateTime,
    formatAddressTtlLabel,
    getCollectionDisplayName,
    iconSvg,
    renderAddressBar,
    renderAddressesView,
    renderFooterStorage,
    renderInboxPane,
    renderLoginView,
    renderPairConsentHtml,
    renderPatCreateHtml,
    renderPatRevealHtml,
    renderReaderPane,
    renderSettingsView,
    renderSidebar,
    renderWorkspaceShell,
    scopeIsAddress,
    scopeIsAll,
    scopeIsCollection,
    scopeIsUncategorized,
    normalizeSettingsTab,
    SETTINGS_TABS,
} from '/assets/js/ui.js';

const POLL_INTERVAL_MS = 6000;
const state = createInitialState();
const root = document.getElementById('app-root');

let pollTimer = null;
let searchDebounce = null;
let activeReaderMessageFetchId = 0;
let settingsSaveChain = Promise.resolve();
let activeRefreshPromise = null;
let latestWidthReqId = 0;
let lastMenuTriggerEl = null;
let popMode = '';
let mobileDrawerOpen = false;
let lastKnownDrawerViewport = window.innerWidth <= 760;

function isDrawerViewport() {
    return window.innerWidth <= 760;
}

function isNarrowReaderViewport() {
    const mainArea = document.getElementById('mainArea');
    const w = mainArea && mainArea.clientWidth > 0 ? mainArea.clientWidth : window.innerWidth;
    return window.innerWidth <= 760 || w <= 620;
}

function resolveTheme(pref) {
    if (pref === 'system') {
        return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }
    return pref === 'light' ? 'light' : 'dark';
}

function applyTheme(pref) {
    state.settings.theme = pref;
    saveUiPref(PREF_KEYS.THEME, pref);
    const resolved = resolveTheme(pref);
    document.documentElement.setAttribute('data-theme', resolved);
    const metaTheme = document.querySelector('meta[name="theme-color"]');
    if (metaTheme) {
        metaTheme.setAttribute('content', resolved === 'dark' ? '#0C0D0E' : '#f1f3f1');
    }
    if (state.authenticated && state.selectedMessageDetail) {
        renderReaderPane(state, resolved, state.selectedMessageDetail._hydratedHtml || null);
    }
}

function applyLocale(locale) {
    setLocale(locale);
    state.settings.locale = getLocale();
    saveUiPref(PREF_KEYS.LOCALE, state.settings.locale);
}

function enqueueSettingsPatch(patch) {
    if (!state.authenticated) return Promise.resolve();
    settingsSaveChain = settingsSaveChain
        .catch(() => {})
        .then(() => (state.authenticated ? api.updateSettings(patch) : Promise.resolve()));
    return settingsSaveChain;
}

function applyReaderWidth(widthMode) {
    const normalized = normalizeReaderWidth(widthMode);
    state.settings.readerWidth = normalized;
    saveUiPref(PREF_KEYS.READER_WIDTH, normalized);
    applyReaderWidthUi(state);
}

function applyTypographyAndDensity(uiScaleOrFontSize, density) {
    const normScale = normalizeUiScale(uiScaleOrFontSize);
    const normDensity = normalizeDensity(density);
    state.settings.uiScale = normScale;
    state.settings.density = normDensity;
    saveUiPref(PREF_KEYS.UI_SCALE, normScale);
    saveUiPref(PREF_KEYS.DENSITY, normDensity);
    document.documentElement.dataset.uiScale = normScale;
    document.documentElement.style.setProperty('--ui-scale', String(Number(normScale) / 100));
    document.documentElement.dataset.density = normDensity;
    if (state.authenticated && state.selectedMessageDetail) {
        renderReaderPane(state, resolveTheme(state.settings.theme), state.selectedMessageDetail._hydratedHtml || null);
    }
}

function applySidebarLayoutUi() {
    const shell = document.getElementById('shell');
    const sidebar = document.getElementById('addressSidebar');
    const toggleBtn = document.getElementById('toggleSidebar');
    const resizer = document.getElementById('sidebarResizer');
    const mainArea = document.getElementById('mainArea');
    const header = document.querySelector('.top');
    const footer = document.getElementById('appFooter');
    if (!shell || !sidebar) return;

    const drawer = isDrawerViewport();
    const isOpen = drawer ? mobileDrawerOpen : Boolean(state.desktopSidebarOpen);
    shell.classList.toggle('side-open', isOpen);
    if (toggleBtn) toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');

    if (drawer) {
        shell.style.removeProperty('--sidebar-width');
        if (isOpen) {
            sidebar.setAttribute('role', 'dialog');
            sidebar.setAttribute('aria-modal', 'true');
            sidebar.inert = false;
            if (mainArea) mainArea.inert = true;
            if (header) header.inert = true;
            if (footer) footer.inert = true;
        } else {
            sidebar.removeAttribute('role');
            sidebar.removeAttribute('aria-modal');
            sidebar.inert = true;
            if (mainArea) mainArea.inert = false;
            if (header) header.inert = false;
            if (footer) footer.inert = false;
        }
    } else {
        sidebar.removeAttribute('role');
        sidebar.removeAttribute('aria-modal');
        sidebar.inert = !isOpen;
        if (mainArea) mainArea.inert = false;
        if (header) header.inert = false;
        if (footer) footer.inert = false;

        const maxAllowed = Math.max(180, Math.min(420, window.innerWidth - 540));
        const clamped = clampWidth(state.sidebarWidth, 180, maxAllowed, 272);
        shell.style.setProperty('--sidebar-width', `${clamped}px`);
        if (resizer) resizer.setAttribute('aria-valuenow', String(clamped));
    }
}

function applyReaderShareUi() {
    const reader = document.getElementById('reader');
    const resizer = document.getElementById('resizer');
    const share = clampNumber(state.readerShare, 30, 70, 58);
    if (reader) {
        reader.style.setProperty('--reader-share', `${share}%`);
    }
    if (resizer) {
        resizer.setAttribute('aria-valuenow', String(Math.round(share)));
    }
}

async function setSidebarOpen(nextOpen, { persist = true, restoreFocus = false } = {}) {
    if (isDrawerViewport()) {
        mobileDrawerOpen = Boolean(nextOpen);
        applySidebarLayoutUi();
        if (mobileDrawerOpen) {
            document.getElementById('sideSearch')?.focus();
        } else if (restoreFocus) {
            document.getElementById('toggleSidebar')?.focus();
        }
        return;
    }

    state.desktopSidebarOpen = Boolean(nextOpen);
    state.settings.sidebarOpen = state.desktopSidebarOpen;
    saveUiPref(PREF_KEYS.SIDEBAR_OPEN, state.desktopSidebarOpen ? '1' : '0');
    applySidebarLayoutUi();

    if (persist && state.authenticated) {
        enqueueSettingsPatch({ sidebarOpen: state.desktopSidebarOpen }).catch(() => {});
    }
}

let activeHeightResizeObserver = null;
let observedWrapEl = null;

function syncReaderWrapCustomHeight(wrap) {
    if (!wrap || !state.selectedMessageId) return;
    const msgId = Number(wrap.dataset.msgId || 0);
    if (!msgId || msgId !== state.selectedMessageId) return;
    const stamp = Number(wrap.dataset.programmaticStamp || 0);
    if (stamp > 0 && Date.now() - stamp < 250) return;

    const inlineH = parseInt(wrap.style.height || '0', 10);
    const autoH = parseInt(wrap.dataset.autoHeight || '0', 10);
    const measuredH = Math.round(wrap.getBoundingClientRect().height);
    if (inlineH >= 48 && Math.abs(inlineH - autoH) > 4) {
        const clamped = clampReaderHeightForViewport(measuredH || inlineH);
        const readerEl = document.getElementById('reader');
        saveReaderHeight(msgId, clamped, readerEl ? readerEl.clientWidth : window.innerWidth);
        wrap.dataset.customHeight = '1';
    }
}

function attachReaderWrapHeightPersistence() {
    const bodyEl = document.getElementById('readerBody');
    if (!bodyEl || bodyEl.dataset.heightObserverBound === '1') return;
    bodyEl.dataset.heightObserverBound = '1';

    if (typeof ResizeObserver === 'function') {
        activeHeightResizeObserver = new ResizeObserver((entries) => {
            for (const entry of entries) {
                syncReaderWrapCustomHeight(entry.target);
            }
        });
    }

    const bindCurrentWrap = () => {
        const wrap = document.getElementById('reader-iframe-wrap');
        if (wrap === observedWrapEl) return;
        if (observedWrapEl && activeHeightResizeObserver) {
            activeHeightResizeObserver.unobserve(observedWrapEl);
        }
        observedWrapEl = wrap;
        if (wrap && activeHeightResizeObserver) {
            activeHeightResizeObserver.observe(wrap);
        }
    };

    if (typeof MutationObserver === 'function') {
        const mo = new MutationObserver(() => bindCurrentWrap());
        mo.observe(bodyEl, { childList: true, subtree: true });
    }
    bindCurrentWrap();
}

async function toggleReaderWidth() {
    const next = state.settings.readerWidth === 'full' ? 'compact' : 'full';
    const reqId = ++latestWidthReqId;
    const bodyEl = document.getElementById('readerBody');
    const prevScroll = bodyEl ? bodyEl.scrollTop : 0;
    applyReaderWidth(next);
    if (bodyEl) bodyEl.scrollTop = prevScroll;
    if (state.authenticated) {
        try {
            const res = await enqueueSettingsPatch({ readerWidth: next });
            if (reqId === latestWidthReqId && res?.settings) {
                state.settings = { ...state.settings, ...res.settings };
                applyReaderWidthUi(state);
            }
        } catch {
            // Preserve local UI selection cleanly
        }
    }
}

function translateApiError(err) {
    if (err instanceof ApiError) {
        if (err.code === 'AUTH_RATE_LIMITED') {
            return t('errors.AUTH_RATE_LIMITED', { seconds: err.extra?.retryAfterSeconds || 60 });
        }
        const key = 'errors.' + err.code;
        const msg = t(key);
        if (msg !== key) return msg;
        return err.message || t('common.unknownError');
    }
    return t('common.unknownError');
}

function setOfflineState(isOffline, backendReachable = state.backendReachable) {
    state.offline = Boolean(isOffline);
    state.backendReachable = Boolean(backendReachable);
    renderFooterStorage(state);
}

function showDialogModal(dialogId) {
    const dlg = document.getElementById(dialogId);
    if (!dlg || typeof dlg.showModal !== 'function') return null;
    if (!dlg.open) {
        dlg.returnValue = '';
        dlg.showModal();
    }
    return dlg;
}

function closeDialogModal(dialogId) {
    const dlg = document.getElementById(dialogId);
    if (!dlg) return;
    if (dlg.open && typeof dlg.close === 'function') {
        dlg.close('');
    }
}

function closeAllPopovers(restoreFocus = false) {
    for (const id of ['pop', 'reader-view-popover', 'reader-more-popover', 'mobileNavPopover']) {
        const el = document.getElementById(id);
        if (el) el.hidden = true;
    }
    popMode = '';
    for (const btnId of ['switchAddress', 'scopeBtn', 'moreFiltersBtn', 'reader-view-menu-btn', 'reader-more-menu-btn', 'mobileNavMenuBtn']) {
        const b = document.getElementById(btnId);
        if (b) b.setAttribute('aria-expanded', 'false');
    }
    document.querySelectorAll('[data-msg-more][aria-expanded="true"], [data-collection-menu][aria-expanded="true"], [data-address-menu][aria-expanded="true"]').forEach((b) => {
        b.setAttribute('aria-expanded', 'false');
    });
    if (restoreFocus && lastMenuTriggerEl && document.contains(lastMenuTriggerEl)) {
        lastMenuTriggerEl.focus();
    }
    lastMenuTriggerEl = null;
}

function positionPopoverNearAnchor(pop, anchorEl, { alignRight = false, widthPx = null } = {}) {
    const rect = anchorEl.getBoundingClientRect();
    if (widthPx) pop.style.width = `${widthPx}px`;
    else pop.style.width = '';
    pop.hidden = false;
    pop.style.visibility = 'hidden';
    const popRect = pop.getBoundingClientRect();
    const vw = window.innerWidth;
    const vh = window.innerHeight;
    const width = Math.min(vw - 16, Math.max(200, popRect.width || 240));
    const height = popRect.height || 180;

    let left = alignRight ? rect.right - width : rect.left;
    left = Math.max(8, Math.min(vw - width - 8, left));
    let top = rect.bottom + 6;
    if (top + height > vh - 8 && rect.top - height - 6 >= 8) {
        top = rect.top - height - 6;
    }
    top = Math.max(8, Math.min(vh - height - 8, top));
    pop.style.left = `${Math.round(left)}px`;
    pop.style.right = 'auto';
    pop.style.top = `${Math.round(top)}px`;
    pop.style.visibility = '';
}

function applyWorkspaceViewUi() {
    if (state.view === 'admin' && state.role !== 'owner') {
        state.view = 'mail';
    }
    const view = state.view;
    const shell = document.getElementById('shell');
    const addrBarEl = document.getElementById('addressBarSection');
    const wsEl = document.getElementById('workspace');
    const addrSec = document.getElementById('addressesSection');
    const setSec = document.getElementById('settingsSection');
    const adminWs = document.getElementById('admin-workspace');
    const navAdminBtn = document.getElementById('navAdmin');
    const mainArea = document.getElementById('mainArea');
    const sidebar = document.getElementById('addressSidebar');
    const header = document.querySelector('.top');
    const footer = document.getElementById('appFooter');
    const toggleSidebarBtn = document.getElementById('toggleSidebar');

    if (navAdminBtn) navAdminBtn.hidden = state.role !== 'owner';
    if (toggleSidebarBtn) toggleSidebarBtn.hidden = view === 'settings';
    if (shell) {
        shell.classList.toggle('is-admin-view', view === 'admin');
        shell.classList.toggle('is-settings-view', view === 'settings');
    }

    document.getElementById('navMail')?.classList.toggle('active', view === 'mail');
    document.getElementById('navAddresses')?.classList.toggle('active', view === 'addresses');
    if (navAdminBtn) navAdminBtn.classList.toggle('active', view === 'admin');
    document.getElementById('open-settings-btn')?.classList.toggle('is-active', view === 'settings');
    const mobileNavLabel = document.getElementById('mobileNavCurrentLabel');
    if (mobileNavLabel) {
        mobileNavLabel.textContent = t(
            view === 'addresses' ? 'nav.addresses' : view === 'admin' ? 'nav.admin' : view === 'settings' ? 'nav.settings' : 'nav.mail'
        );
    }

    if (addrBarEl) addrBarEl.hidden = view !== 'mail';
    if (wsEl) wsEl.hidden = view !== 'mail';
    if (addrSec) addrSec.hidden = view !== 'addresses';
    if (setSec) setSec.hidden = view !== 'settings';
    if (adminWs) adminWs.hidden = view !== 'admin';

    if (view === 'admin') {
        if (sidebar) sidebar.inert = true;
        if (mainArea) mainArea.inert = true;
        if (header) header.inert = false;
        if (footer) footer.inert = false;
        const activeId = document.activeElement?.id || '';
        const selStart = activeId === 'admin-users-search' || activeId === 'admin-domains-search'
            ? document.activeElement.selectionStart
            : null;
        renderAdminWorkspace(adminWs, state);
        if (activeId === 'admin-users-search' || activeId === 'admin-domains-search') {
            const restored = document.getElementById(activeId);
            if (restored) {
                restored.focus();
                if (selStart !== null) {
                    try {
                        restored.setSelectionRange(selStart, selStart);
                    } catch {
                        // Ignore non-selectable inputs cleanly
                    }
                }
            }
        }
    } else if (view === 'settings') {
        if (sidebar) sidebar.inert = true;
        if (mainArea) mainArea.inert = true;
        if (header) header.inert = false;
        if (footer) footer.inert = false;
        renderSettingsView(setSec, state);
    } else {
        applySidebarLayoutUi();
        if (view === 'addresses') {
            renderAddressesView(addrSec, state);
        }
    }
}

function parseSettingsTabFromHash(hash) {
    if (!hash || !hash.startsWith('#settings')) return null;
    const seg = hash.replace(/^#settings\/?/, '').split('/')[0] || '';
    return normalizeSettingsTab(seg);
}

async function setView(nextView, { tab = null, updateHash = true } = {}) {
    closeAllPopovers();
    let normalized = nextView === 'inbox' ? 'mail' : nextView;
    if (normalized === 'admin' && state.role !== 'owner') {
        normalized = 'mail';
        if (window.location.hash.startsWith('#admin')) {
            history.replaceState(null, '', window.location.pathname + window.location.search);
        }
        showToast(t('errors.ADMIN_REQUIRED'));
    }
    state.view = normalized;

    if (normalized === 'admin') {
        mobileDrawerOpen = false;
        state.settingsMobileDrawerOpen = false;
        state.adminMobileDrawerOpen = false;
        if (tab && ADMIN_TABS.some((x) => x.id === tab)) {
            state.adminTab = tab;
        }
        if (updateHash) {
            const desiredHash = `#admin/${state.adminTab}`;
            if (window.location.hash !== desiredHash) window.location.hash = desiredHash;
        }
        applyWorkspaceViewUi();
        await loadAdminData();
        return;
    }

    if (normalized === 'settings') {
        mobileDrawerOpen = false;
        state.adminMobileDrawerOpen = false;
        state.settingsTab = tab !== null ? normalizeSettingsTab(tab) : normalizeSettingsTab(state.settingsTab);
        const desiredHash = `#settings/${state.settingsTab}`;
        if (updateHash) {
            if (window.location.hash !== desiredHash) window.location.hash = desiredHash;
        }
        applyWorkspaceViewUi();
        await loadIntegrationsData();
        return;
    }

    if (updateHash && (window.location.hash.startsWith('#admin') || window.location.hash.startsWith('#settings') || window.location.hash.startsWith('#pair'))) {
        const targetHash = normalized === 'addresses' ? '#addresses' : '#mail';
        if (window.location.hash !== targetHash) window.location.hash = targetHash;
    } else if (updateHash && normalized === 'addresses' && window.location.hash !== '#addresses') {
        window.location.hash = '#addresses';
    } else if (updateHash && normalized === 'mail' && window.location.hash === '#addresses') {
        window.location.hash = '#mail';
    }
    applyWorkspaceViewUi();
}

let integrationsLoadSeq = 0;

async function loadIntegrationsData() {
    if (!state.authenticated) return;
    const seq = ++integrationsLoadSeq;
    try {
        const [catalog, devRes, patRes] = await Promise.all([
            api.getExtensionCatalog(),
            api.listDevices(),
            api.listApiTokens(),
        ]);
        if (!state.authenticated || seq !== integrationsLoadSeq) return;
        state.integrations = {
            ...state.integrations,
            loaded: true,
            loading: false,
            error: null,
            catalog: catalog || null,
            devices: Array.isArray(devRes?.devices) ? devRes.devices : [],
            tokens: Array.isArray(patRes?.tokens) ? patRes.tokens : [],
            availableScopes: Array.isArray(patRes?.availableScopes) ? patRes.availableScopes : state.integrations.availableScopes,
            defaultExpiryDays: Number(patRes?.defaultExpiryDays || 30),
            maxExpiryDays: Number(patRes?.maxExpiryDays || 90),
        };
        if (state.view === 'settings') {
            renderSettingsView(document.getElementById('settingsSection'), state);
        }
    } catch {
        // Non-fatal while browsing settings
    }
}

function parsePairCodeFromHash(hash) {
    if (!hash || !hash.startsWith('#pair')) return null;
    const qIdx = hash.indexOf('?');
    if (qIdx === -1) return '';
    const params = new URLSearchParams(hash.slice(qIdx + 1));
    return (params.get('code') || '').trim();
}

function parseOpenMsgIdFromHash(hash) {
    if (!hash || !hash.startsWith('#mail')) return null;
    const qIdx = hash.indexOf('?');
    if (qIdx === -1) return null;
    const params = new URLSearchParams(hash.slice(qIdx + 1));
    const raw = (params.get('msg') || '').trim();
    return /^\d+$/.test(raw) && Number(raw) > 0 ? Number(raw) : null;
}

async function openPairConsentModal(rawCode = '') {
    const cleanCode = String(rawCode || '').trim().toUpperCase();
    state.integrations.pendingPairCode = cleanCode;
    state.integrations.pendingPairData = null;
    state.integrations.pendingPairError = null;

    if (cleanCode !== '') {
        try {
            const res = await api.getPairingInfo(cleanCode);
            state.integrations.pendingPairData = res;
        } catch (err) {
            state.integrations.pendingPairError = translateApiError(err);
        }
    }

    const bodyEl = document.getElementById('pairConsentBody');
    if (bodyEl) {
        bodyEl.innerHTML = renderPairConsentHtml(state);
    }
    showDialogModal('pairConsentDialog');
    (document.getElementById('pairApproveBtn') || document.getElementById('pairCodeInput'))?.focus();
}

function openPatCreateModal() {
    const bodyEl = document.getElementById('patCreateBody');
    if (!bodyEl) return;
    bodyEl.innerHTML = renderPatCreateHtml(state);
    showDialogModal('patCreateDialog');
    document.getElementById('patNameInput')?.focus();
}

async function loadAdminData() {
    if (!state.authenticated || state.role !== 'owner') return;
    state.adminData = { ...state.adminData, loading: true, error: null };
    applyWorkspaceViewUi();
    try {
        const logsFilter = state.adminData?.logsFilter || {};
        const [ov, pol, bk, antispam, retention, systemRes, logsRes, domainsRes, usersRes] = await Promise.all([
            api.adminOverview(),
            api.adminGetPolicy(),
            api.adminGetBackups(),
            api.adminGetAntispam(),
            api.adminGetRetention(),
            api.adminGetSystem(),
            api.adminGetLogs(logsFilter),
            api.adminListDomains(),
            api.adminListUsers(),
        ]);
        state.adminData = {
            ...state.adminData,
            loading: false,
            error: null,
            overview: ov,
            policy: pol.policy || ov.policy || null,
            storage: pol.storage || ov.storage || null,
            backups: bk.backups || null,
            antispam: antispam || null,
            retention: retention || null,
            system: systemRes?.system || null,
            logs: logsRes || null,
            domains: domainsRes || null,
            users: usersRes || null,
        };
        setOfflineState(false, true);
    } catch (err) {
        if (!state.authenticated) return;
        if (err instanceof ApiError && err.code === 'NETWORK_ERROR') {
            setOfflineState(false, false);
        }
        if (err instanceof ApiError && err.status === 401) {
            const sess = await api.getSession().catch(() => null);
            if (sess?.loginCsrf) setLoginCsrfToken(sess.loginCsrf);
            showLoginScreen(translateApiError(err));
            return;
        }
        if (err instanceof ApiError && err.status === 403) {
            await setView('mail');
            showToast(translateApiError(err));
            return;
        }
        state.adminData = {
            ...state.adminData,
            loading: false,
            error: translateApiError(err),
        };
    }
    if (!state.authenticated) return;
    applyWorkspaceViewUi();
}

async function refreshAdminLogs() {
    if (!state.authenticated) return;
    try {
        const logsRes = await api.adminGetLogs(state.adminData?.logsFilter || {});
        state.adminData = {
            ...state.adminData,
            logs: logsRes || null,
        };
        applyWorkspaceViewUi();
    } catch (err) {
        showToast(translateApiError(err));
    }
}

function hydrateAuthenticatedSession(session) {
    state.ownerId = session.ownerId ?? null;
    setStorageAccountScope(state.ownerId);
    state.authenticated = true;
    state.username = session.username || 'owner';
    state.role = session.role === 'owner' ? 'owner' : 'user';
    state.appVersion = session.appVersion || '';
    state.primaryDomain = session.primaryDomain || 'example.test';
    state.domains = Array.isArray(session.domains) ? session.domains : [];
    state.filterDomains = Array.isArray(session.filterDomains) ? session.filterDomains : [];
    state.defaultDomain = session.defaultDomain ?? session.settings?.defaultDomain ?? null;
    state.limits = session.limits || state.limits;
    state.allowRandomAddressGeneration = session.allowRandomAddressGeneration !== false;
    state.uiRefs.quickDomain = state.defaultDomain || state.domains[0]?.domain || state.primaryDomain;
    if (Array.isArray(session.enabledTtlPresets) && session.enabledTtlPresets.length > 0) {
        state.enabledTtlPresets = session.enabledTtlPresets;
    }
    if (Array.isArray(session.collections)) {
        state.collections = session.collections;
        if (!state.collectionsAutoExpandedOnce && state.collections.length > 0) {
            const personal = state.collections.find((c) => c.slugKey === 'personal') || state.collections[0];
            state.expandedCollectionKeys = new Set([String(personal.id)]);
            state.collectionsAutoExpandedOnce = true;
        }
    }
    setCsrfToken(session.csrfToken || '');

    if (session.settings) {
        state.settings = { ...state.settings, ...session.settings };
        applyLocale(state.settings.locale);
        applyTheme(state.settings.theme);
        applyReaderWidth(state.settings.readerWidth);
        applyTypographyAndDensity(state.settings.uiScale || state.settings.fontSize, state.settings.density);

        if (typeof session.settings.sidebarOpen === 'boolean') {
            state.desktopSidebarOpen = session.settings.sidebarOpen;
            saveUiPref(PREF_KEYS.SIDEBAR_OPEN, state.desktopSidebarOpen ? '1' : '0');
        }
        if (Number.isFinite(Number(session.settings.sidebarWidth))) {
            state.sidebarWidth = clampWidth(session.settings.sidebarWidth, 180, 420, 272);
            saveUiPref(PREF_KEYS.SIDEBAR_W, state.sidebarWidth);
        }
        if (Number.isFinite(Number(session.settings.readerShare))) {
            state.readerShare = clampNumber(session.settings.readerShare, 30, 70, 58);
            saveUiPref(PREF_KEYS.READER_SHARE, state.readerShare);
        }
        state.uiRefs.quickTtl = session.defaultTtlPreset || state.settings.defaultTtl || '24h';
    }
}

function showLoginScreen(errorText = '') {
    stopPolling();
    if (typeof cancelActiveSidebarDrag === 'function') {
        cancelActiveSidebarDrag();
    }
    closeAllPopovers();
    document.querySelectorAll('dialog[open]').forEach((dlg) => {
        if (typeof dlg.close === 'function') dlg.close('');
    });
    hideToast();
    if (window.location.hash.startsWith('#admin') || window.location.hash.startsWith('#settings') || window.location.hash === '#addresses' || window.location.hash === '#mail') {
        history.replaceState(null, '', window.location.pathname + window.location.search);
    }
    resetPrivateSessionState(state);
    renderLoginView(root, state, errorText);
    bindLoginEvents();
}

function bindLoginEvents() {
    document.getElementById('login-lang-btn')?.addEventListener('click', () => {
        applyLocale(state.settings.locale === 'en' ? 'ru' : 'en');
        showLoginScreen();
    });
    document.getElementById('login-theme-btn')?.addEventListener('click', () => {
        const order = ['dark', 'light', 'system'];
        const next = order[(order.indexOf(state.settings.theme) + 1) % order.length];
        applyTheme(next);
        showLoginScreen();
    });

    document.getElementById('login-form')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.currentTarget;
        const submitBtn = document.getElementById('login-submit-btn');
        const username = form.username.value.trim();
        const password = form.password.value;
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = t('auth.signingIn');
        }
        try {
            const res = await api.login(username, password);
            hydrateAuthenticatedSession(res);
            await enterAuthenticatedWorkspace();
        } catch (err) {
            showLoginScreen(translateApiError(err));
        }
    });
}

async function enterAuthenticatedWorkspace() {
    mobileDrawerOpen = false;
    lastKnownDrawerViewport = isDrawerViewport();
    renderWorkspaceShell(root, state);
    renderSidebar(state);
    renderAddressBar(state);
    applySidebarLayoutUi();
    applyReaderShareUi();
    bindWorkspaceEvents();

    const hash = window.location.hash || '';
    const pairCode = parsePairCodeFromHash(hash);
    const openMsgId = parseOpenMsgIdFromHash(hash);

    if (hash.startsWith('#admin')) {
        if (state.role === 'owner') {
            const seg = hash.replace(/^#admin\/?/, '').split('/')[0] || 'overview';
            await setView('admin', {
                tab: ADMIN_TABS.some((x) => x.id === seg) ? seg : 'overview',
                updateHash: false,
            });
            await refreshAll({ isPoll: true });
        } else {
            history.replaceState(null, '', window.location.pathname + window.location.search);
            await setView('mail', { updateHash: false });
            await refreshAll({ isPoll: false });
        }
    } else if (hash.startsWith('#settings')) {
        const sTab = parseSettingsTabFromHash(hash) || 'general';
        const canonicalHash = `#settings/${sTab}`;
        if (hash !== canonicalHash) {
            history.replaceState(null, '', window.location.pathname + window.location.search + canonicalHash);
        }
        await setView('settings', { tab: sTab, updateHash: false });
        await refreshAll({ isPoll: true });
    } else if (hash === '#addresses') {
        await setView('addresses', { updateHash: false });
        await refreshAll({ isPoll: true });
    } else {
        await setView('mail', { updateHash: false });
        await refreshAll({ isPoll: false });
        if (openMsgId !== null) {
            history.replaceState(null, '', window.location.pathname + window.location.search);
            await openMessage(openMsgId, { markRead: true, pushMobileHistory: true });
        }
    }
    if (pairCode !== null) {
        await setView('settings', { tab: 'integration', updateHash: false });
        await openPairConsentModal(pairCode);
    }
    startPolling();
}

function reconcileScopesAfterDataFetch() {
    const validAddrs = state.addresses.filter((a) => a.status !== 'deleted');
    if (state.activeAddressId === null || !validAddrs.some((a) => a.id === state.activeAddressId)) {
        state.activeAddressId = validAddrs[0]?.id ?? null;
    }

    if (scopeIsAddress(state.selectedScope)) {
        const exists = state.addresses.some((a) => a.id === state.selectedScope.id);
        if (!exists) {
            state.selectedScope = { type: 'all' };
        }
    } else if (scopeIsCollection(state.selectedScope)) {
        const colExists = state.collections.some((c) => Number(c.id) === Number(state.selectedScope.id));
        if (!colExists) {
            state.selectedScope = { type: 'all' };
        }
    }
}

async function refreshAll({ isPoll }) {
    const scope = state.selectedScope;
    const msgQuery = {
        addressId: scopeIsAddress(scope) ? scope.id : null,
        collectionId: scopeIsCollection(scope) ? scope.id : null,
        uncategorizedOnly: scopeIsUncategorized(scope),
        domain: state.filters.domain || 'all',
        category: state.filters.category,
        codesOnly: state.filters.tab === 'codes',
        unreadOnly: state.filters.tab === 'unread',
        pinnedOnly: state.filters.tab === 'pinned',
        attachmentsOnly: state.filters.attachmentsOnly,
        spamOnly: state.filters.tab === 'spam',
        sort: state.filters.sort,
        search: state.filters.search,
        page: state.filters.page,
        perPage: 30,
    };

    const refreshRun = (async () => {
        try {
            const [addrRes, msgRes, sysRes] = await Promise.all([
                api.listAddresses(),
                api.listMessages(msgQuery),
                api.getSystemStatus(),
            ]);
            if (!state.authenticated) return;

            setOfflineState(!navigator.onLine, true);
        state.addresses = addrRes.addresses || [];
        if (Array.isArray(addrRes.domains)) {
            state.domains = addrRes.domains;
        }
        if (Array.isArray(addrRes.filterDomains)) {
            state.filterDomains = addrRes.filterDomains;
        }
        if (addrRes.limits) {
            state.limits = addrRes.limits;
        }
        if (addrRes.defaultDomain !== undefined) {
            state.defaultDomain = addrRes.defaultDomain;
        }
        if (Array.isArray(addrRes.collections)) {
            state.collections = addrRes.collections;
            if (!state.collectionsAutoExpandedOnce && state.collections.length > 0) {
                const personal = state.collections.find((c) => c.slugKey === 'personal') || state.collections[0];
                state.expandedCollectionKeys.add(String(personal.id));
                state.collectionsAutoExpandedOnce = true;
            }
        }
        state.primaryDomain = addrRes.primaryDomain || state.primaryDomain;
        state.messagesResult = msgRes;
        state.systemStatus = sysRes.status || null;
        reconcileScopesAfterDataFetch();

        const currentIds = new Set(msgRes.items.map((m) => m.id));
        if (state.knownMessageIds === null) {
            state.knownMessageIds = currentIds;
        } else {
            const newlyArrived = msgRes.items.filter(
                (m) => !state.knownMessageIds.has(m.id) && !m.isRead
            );
            for (const id of currentIds) {
                state.knownMessageIds.add(id);
            }
            if (isPoll && newlyArrived.length > 0) {
                notifyNewMessages(newlyArrived, state.settings);
            }
        }

        if (state.selectedMessageId !== null && !msgRes.items.some((m) => m.id === state.selectedMessageId)) {
            if (!isPoll || !state.selectedMessageDetail || (scopeIsAddress(state.selectedScope) && state.selectedMessageDetail.addressId !== state.selectedScope.id)) {
                state.selectedMessageId = null;
                state.selectedMessageDetail = null;
                state.readerFullscreen = false;
            }
        }

        renderSidebar(state);
        renderAddressBar(state);
        renderInboxPane(state);
        renderReaderPane(state, resolveTheme(state.settings.theme), state.selectedMessageDetail?._hydratedHtml || null);
        renderFooterStorage(state);
        if (state.view === 'addresses') {
            renderAddressesView(document.getElementById('addressesSection'), state);
        } else if (state.view === 'settings') {
            renderSettingsView(document.getElementById('settingsSection'), state);
        }
        } catch (err) {
            if (!state.authenticated) return;
            if (err instanceof ApiError && err.status === 401) {
                const sess = await api.getSession().catch(() => null);
                if (sess?.loginCsrf) setLoginCsrfToken(sess.loginCsrf);
                showLoginScreen(translateApiError(err));
                return;
            }
            if (err instanceof ApiError && (err.code === 'NETWORK_ERROR' || err.status >= 500)) {
                setOfflineState(!navigator.onLine, false);
                return;
            }
            if (!isPoll) {
                showToast(translateApiError(err));
            }
        } finally {
            if (activeRefreshPromise === refreshRun) {
                activeRefreshPromise = null;
            }
        }
    })();
    activeRefreshPromise = refreshRun;
    return refreshRun;
}

async function openMessage(messageId, { markRead = true, pushMobileHistory = true } = {}) {
    const listEl = document.getElementById('messageList');
    if (listEl && listEl.offsetParent !== null) {
        state.savedListScrollTop = listEl.scrollTop;
    }
    const fetchSeq = ++activeReaderMessageFetchId;
    const isDifferentMessage = state.selectedMessageId !== messageId;
    state.selectedMessageId = messageId;
    state.lastOpenedMessageId = messageId;
    state.showTechDetails = false;
    state.readerViewMode = 'auto';
    if (isDifferentMessage) {
        state.readerOriginalHtml = false;
        state.readerCleanMode = false;
    }

    try {
        const res = await api.getMessage(messageId);
        if (fetchSeq !== activeReaderMessageFetchId) return;

        const msg = res.message;
        let hydratedHtml = msg.htmlSanitized;
        if (hydratedHtml && msg.attachments && msg.attachments.some((a) => a.isSafeInlineImage && a.contentId)) {
            hydratedHtml = await hydrateSafeInlineCidImages(hydratedHtml, msg.attachments);
            if (fetchSeq !== activeReaderMessageFetchId) return;
        }
        msg._hydratedHtml = hydratedHtml;
        state.selectedMessageDetail = msg;

        if (markRead && !msg.isRead) {
            msg.isRead = true;
            const row = state.messagesResult.items.find((m) => m.id === messageId);
            if (row) row.isRead = true;
            api.setMessageRead(messageId, true)
                .then(() => refreshAll({ isPoll: true }))
                .catch(() => {});
        }

        renderInboxPane(state);
        renderReaderPane(state, resolveTheme(state.settings.theme), hydratedHtml);

        if (pushMobileHistory && isNarrowReaderViewport()) {
            history.pushState({ readerOpen: true, messageId }, '');
        }
    } catch (err) {
        showToast(translateApiError(err));
    }
}

function closeReader() {
    state.selectedMessageId = null;
    state.selectedMessageDetail = null;
    state.readerFullscreen = false;
    renderInboxPane(state);
    renderReaderPane(state, resolveTheme(state.settings.theme), null);
    const listEl = document.getElementById('messageList');
    if (listEl && Number.isFinite(state.savedListScrollTop)) {
        requestAnimationFrame(() => {
            listEl.scrollTop = state.savedListScrollTop;
        });
    }
}

async function hydrateSafeInlineCidImages(html, attachments) {
    const cidMap = new Map();
    for (const att of attachments) {
        if (att.isSafeInlineImage && att.contentId) {
            cidMap.set(att.contentId.toLowerCase(), att);
        }
    }
    if (cidMap.size === 0) return html;

    const parser = new DOMParser();
    const doc = parser.parseFromString(html, 'text/html');
    const imgs = Array.from(doc.querySelectorAll('img[src]'));

    await Promise.all(
        imgs.map(async (img) => {
            const src = img.getAttribute('src') || '';
            if (!src.toLowerCase().startsWith('cid:')) return;
            const cid = src.slice(4).trim().toLowerCase();
            const att = cidMap.get(cid);
            if (!att) {
                img.removeAttribute('src');
                return;
            }
            const dataUrl = await api.fetchInlineCidAsDataUrl(att.id, att.mimeType);
            if (dataUrl) img.setAttribute('src', dataUrl);
            else img.removeAttribute('src');
        })
    );

    return doc.body.innerHTML;
}

function startPolling() {
    stopPolling();
    pollTimer = setInterval(() => {
        if (!document.hidden && state.authenticated) {
            refreshAll({ isPoll: true });
        }
    }, POLL_INTERVAL_MS);
}

function stopPolling() {
    if (pollTimer !== null) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
}

function openAddressPickerPopover(anchorEl) {
    const pop = document.getElementById('pop');
    if (!pop) return;
    if (!pop.hidden && popMode === 'picker') {
        closeAllPopovers();
        return;
    }
    closeAllPopovers();
    popMode = 'picker';

    const nonDeleted = state.addresses.filter((a) => a.status !== 'deleted');
    const renderItems = (q = '') => {
        const needle = q.trim().toLowerCase();
        const matches = nonDeleted.filter(
            (a) =>
                !needle ||
                a.fullAddress.toLowerCase().includes(needle) ||
                (a.siteDomain || '').toLowerCase().includes(needle) ||
                getCollectionDisplayName(a.collectionId, state.collections).toLowerCase().includes(needle)
        );
        return matches.length > 0
            ? matches
                  .map(
                      (a) => `
                  <button type="button" class="pick ${a.id === state.activeAddressId ? 'active' : ''}" role="menuitemradio" aria-checked="${a.id === state.activeAddressId ? 'true' : 'false'}" data-pick-address="${a.id}">
                      ${iconSvg(a.id === state.activeAddressId ? 'check' : 'mail', 'icon-sm')}
                      <span class="pick-name">
                          <span>${escapeHtml(a.fullAddress)}</span><br>
                          <span class="small muted">${escapeHtml(formatAddressTtlLabel(a))} · ${escapeHtml(getCollectionDisplayName(a.collectionId, state.collections))}</span>
                      </span>
                  </button>
              `
                  )
                  .join('')
            : `<div class="muted small" style="padding:0.75rem;">${escapeHtml(t('addresses.noMatchingAddresses'))}</div>`;
    };

    pop.innerHTML = `
        <input type="search" id="pickerSearch" placeholder="${escapeHtml(t('addressBar.searchAvailable', { count: nonDeleted.length }))}" aria-label="${escapeHtml(t('addressBar.searchAvailable', { count: nonDeleted.length }))}" autocomplete="off">
        <div class="picker-list" id="pickerList" role="menu" focusgroup="menu nomemory">${renderItems()}</div>
        <div class="popover-divider" role="separator"></div>
        <button type="button" class="menu-btn" id="pickerManageAllBtn">${iconSvg('sliders-horizontal', 'icon-sm')}<span>${escapeHtml(t('sidebar.manageAddresses'))}</span></button>
    `;
    positionPopoverNearAnchor(pop, anchorEl, { widthPx: 340 });
    anchorEl.setAttribute('aria-expanded', 'true');
    lastMenuTriggerEl = anchorEl;

    const searchInp = document.getElementById('pickerSearch');
    searchInp?.focus();
    searchInp?.addEventListener('input', (ev) => {
        const list = document.getElementById('pickerList');
        if (list) list.innerHTML = renderItems(ev.target.value);
    });
}

function openScopePickerPopover(anchorEl) {
    const pop = document.getElementById('pop');
    if (!pop) return;
    if (!pop.hidden && popMode === 'scope') {
        closeAllPopovers();
        return;
    }
    closeAllPopovers();
    popMode = 'scope';

    const activeAddr = state.addresses.find((a) => a.id === state.activeAddressId);
    const cols = state.collections || [];
    const hasUncat = state.addresses.some((a) => a.status !== 'deleted' && (a.collectionId === null || a.collectionId === undefined));

    const itemBtn = (label, dataAttr, val, selected, iconName = 'inbox') => `
        <button type="button" class="menu-btn ${selected ? 'is-selected' : ''}" role="menuitemradio" aria-checked="${selected ? 'true' : 'false'}" ${dataAttr}="${escapeHtml(val)}">
            <span class="menu-item-check" aria-hidden="true">${selected ? iconSvg('check', 'icon-sm') : ''}</span>
            ${iconSvg(iconName, 'icon-sm')}
            <span>${escapeHtml(label)}</span>
        </button>
    `;

    pop.innerHTML = `
        <div role="menu" focusgroup="menu nomemory">
            ${activeAddr ? itemBtn(`${t('list.scopeCurrent')}: ${activeAddr.fullAddress}`, 'data-scope-pick', `addr:${activeAddr.id}`, scopeIsAddress(state.selectedScope, activeAddr.id), 'mail') : ''}
            ${itemBtn(t('list.scopeAll'), 'data-scope-pick', 'all', scopeIsAll(state.selectedScope), 'inbox')}
            <div class="popover-divider" role="separator"></div>
            ${cols.map((c) => itemBtn(c.name, 'data-scope-pick', `col:${c.id}`, scopeIsCollection(state.selectedScope, c.id), 'folder')).join('')}
            ${hasUncat ? itemBtn(t('sidebar.uncategorized'), 'data-scope-pick', 'uncategorized', scopeIsUncategorized(state.selectedScope), 'folder') : ''}
        </div>
    `;
    positionPopoverNearAnchor(pop, anchorEl, { alignRight: true, widthPx: 290 });
    anchorEl.setAttribute('aria-expanded', 'true');
    lastMenuTriggerEl = anchorEl;
}

function openMoreFiltersPopover(anchorEl) {
    const pop = document.getElementById('pop');
    if (!pop) return;
    if (!pop.hidden && popMode === 'filters') {
        closeAllPopovers();
        return;
    }
    closeAllPopovers();
    popMode = 'filters';

    const cats = ['all', 'otp', 'account', 'orders', 'notifications', 'other'];
    const catLabel = (c) => (c === 'all' ? t('list.filterAllCategories') : t('categories.' + c));

    pop.innerHTML = `
        <div role="menu" focusgroup="menu nomemory">
            <div class="small muted" style="padding:0.3rem 0.55rem;">${escapeHtml(t('list.filterCategoryLabel'))}</div>
            ${cats
                .map(
                    (c) => `
                <button type="button" class="menu-btn ${state.filters.category === c ? 'is-selected' : ''}" role="menuitemradio" aria-checked="${state.filters.category === c ? 'true' : 'false'}" data-set-category="${c}">
                    <span class="menu-item-check" aria-hidden="true">${state.filters.category === c ? iconSvg('check', 'icon-sm') : ''}</span>
                    <span>${escapeHtml(catLabel(c))}</span>
                </button>
            `
                )
                .join('')}
            <div class="popover-divider" role="separator"></div>
            <button type="button" class="menu-btn ${state.filters.attachmentsOnly ? 'is-selected' : ''}" role="menuitemcheckbox" aria-checked="${state.filters.attachmentsOnly ? 'true' : 'false'}" id="toggleAttachmentsFilterBtn">
                <span class="menu-item-check" aria-hidden="true">${state.filters.attachmentsOnly ? iconSvg('check', 'icon-sm') : ''}</span>
                ${iconSvg('paperclip', 'icon-sm')}
                <span>${escapeHtml(t('list.filterFiles'))}</span>
            </button>
        </div>
    `;
    positionPopoverNearAnchor(pop, anchorEl, { alignRight: false, widthPx: 245 });
    anchorEl.setAttribute('aria-expanded', 'true');
    lastMenuTriggerEl = anchorEl;
}

function openCollectionMenuPopover(anchorEl, collectionId) {
    const pop = document.getElementById('pop');
    const col = state.collections.find((c) => Number(c.id) === Number(collectionId));
    if (!pop || !col) return;
    const wasSame = !pop.hidden && popMode === `col-${collectionId}`;
    closeAllPopovers();
    if (wasSame) return;
    popMode = `col-${collectionId}`;

    pop.innerHTML = `
        <div role="menu" focusgroup="menu nomemory">
            <button type="button" class="menu-btn" role="menuitem" data-rename-collection="${col.id}">${iconSvg('edit-2', 'icon-sm')}<span>${escapeHtml(t('sidebar.renameCollection'))}</span></button>
            <div class="popover-divider" role="separator"></div>
            <button type="button" class="menu-btn danger" role="menuitem" data-delete-collection="${col.id}">${iconSvg('trash-2', 'icon-sm')}<span>${escapeHtml(t('sidebar.deleteCollection'))}</span></button>
        </div>
    `;
    positionPopoverNearAnchor(pop, anchorEl, { alignRight: false, widthPx: 225 });
    anchorEl.setAttribute('aria-expanded', 'true');
    lastMenuTriggerEl = anchorEl;
}

async function moveAddressToCollectionWithUndo(addressId, targetColId, { enableUndo = true } = {}) {
    const addr = state.addresses.find((a) => Number(a.id) === Number(addressId));
    if (!addr) return;
    const prevColId = addr.collectionId ?? null;
    if ((prevColId === null && targetColId === null) || Number(prevColId) === Number(targetColId)) {
        return;
    }

    if (!state.dndState) state.dndState = { draggingAddressId: null, dropTargetCollectionKey: null, moveSeqByAddress: {} };
    if (!state.dndState.moveSeqByAddress) state.dndState.moveSeqByAddress = {};
    const mySeq = (state.dndState.moveSeqByAddress[addressId] || 0) + 1;
    state.dndState.moveSeqByAddress[addressId] = mySeq;

    try {
        const res = await api.updateAddressCollection(addressId, targetColId);
        if (Array.isArray(res.collections)) state.collections = res.collections;
        if (res.address) {
            const idx = state.addresses.findIndex((a) => Number(a.id) === Number(addressId));
            if (idx !== -1) state.addresses[idx] = res.address;
        }
        state.expandedCollectionKeys.add(targetColId === null ? 'uncategorized' : String(targetColId));
        renderSidebar(state);
        renderAddressBar(state);
        if (state.view === 'addresses') {
            renderAddressesView(document.getElementById('addressesSection'), state);
        }

        const msg = t('collections.movedToast', { name: getCollectionDisplayName(targetColId, state.collections) });
        if (enableUndo) {
            showToast(msg, {
                actionLabel: t('collections.undoAction'),
                durationMs: 6500,
                onAction: async () => {
                    if ((state.dndState?.moveSeqByAddress?.[addressId] || 0) !== mySeq) return;
                    await moveAddressToCollectionWithUndo(addressId, prevColId, { enableUndo: false });
                },
            });
        } else {
            showToast(msg);
        }
    } catch (err) {
        showToast(translateApiError(err));
        await refreshAll({ isPoll: true });
    }
}

function openAddressSidebarMenuPopover(anchorEl, addressId) {
    const pop = document.getElementById('pop');
    const addr = state.addresses.find((a) => Number(a.id) === Number(addressId));
    if (!pop || !addr) return;
    const wasSame = !pop.hidden && popMode === `addr-menu-${addressId}`;
    closeAllPopovers();
    if (wasSame) return;
    popMode = `addr-menu-${addressId}`;

    const cols = state.collections || [];
    const curCol = addr.collectionId === null || addr.collectionId === undefined ? 'uncategorized' : String(addr.collectionId);
    const isPaused = addr.status === 'paused';

    const moveButtons = [
        `<div class="small muted" style="padding:0.25rem 0.65rem; font-weight:650;">${escapeHtml(t('collections.moveAction'))}</div>`,
        ...cols.map((c) => {
            const selected = curCol === String(c.id);
            return `<button type="button" class="menu-btn ${selected ? 'is-selected' : ''}" role="menuitemradio" aria-checked="${selected ? 'true' : 'false'}" data-quick-move-addr="${addr.id}" data-target-col="${c.id}">
                <span class="menu-item-check" aria-hidden="true">${selected ? iconSvg('check', 'icon-sm') : ''}</span>
                ${iconSvg('folder', 'icon-sm')}
                <span>${escapeHtml(c.name)}</span>
            </button>`;
        }),
        `<button type="button" class="menu-btn ${curCol === 'uncategorized' ? 'is-selected' : ''}" role="menuitemradio" aria-checked="${curCol === 'uncategorized' ? 'true' : 'false'}" data-quick-move-addr="${addr.id}" data-target-col="uncategorized">
            <span class="menu-item-check" aria-hidden="true">${curCol === 'uncategorized' ? iconSvg('check', 'icon-sm') : ''}</span>
            ${iconSvg('inbox', 'icon-sm')}
            <span>${escapeHtml(t('sidebar.uncategorized'))}</span>
        </button>`,
    ].join('');

    pop.innerHTML = `
        <div role="menu" focusgroup="menu nomemory">
            <button type="button" class="menu-btn" role="menuitem" data-copy="${escapeHtml(addr.fullAddress)}">${iconSvg('copy', 'icon-sm')}<span>${escapeHtml(t('common.copy'))}</span></button>
            <button type="button" class="menu-btn" role="menuitem" data-open-address-inbox="${addr.id}">${iconSvg('inbox', 'icon-sm')}<span>${escapeHtml(t('addresses.openInbox'))}</span></button>
            <button type="button" class="menu-btn" role="menuitem" data-open-ttl-modal="${addr.id}">${iconSvg('clock', 'icon-sm')}<span>${escapeHtml(t('addresses.changeTtl'))}</span></button>
            <button type="button" class="menu-btn" role="menuitem" data-toggle-pause="${addr.id}">${iconSvg(isPaused ? 'play' : 'pause', 'icon-sm')}<span>${escapeHtml(t(isPaused ? 'addresses.resume' : 'addresses.pause'))}</span></button>
            <div class="popover-divider" role="separator"></div>
            ${moveButtons}
            <div class="popover-divider" role="separator"></div>
            <button type="button" class="menu-btn danger" role="menuitem" data-open-delete-addr="${addr.id}">${iconSvg('trash-2', 'icon-sm')}<span>${escapeHtml(t('common.delete'))}</span></button>
        </div>
    `;
    positionPopoverNearAnchor(pop, anchorEl, { alignRight: false, widthPx: 250 });
    anchorEl.setAttribute('aria-expanded', 'true');
    lastMenuTriggerEl = anchorEl;
}

function openMessageActionsPopover(anchorEl, msgId) {
    const pop = document.getElementById('pop');
    const msg =
        (state.selectedMessageDetail && state.selectedMessageDetail.id === msgId ? state.selectedMessageDetail : null) ||
        state.messagesResult.items.find((m) => m.id === msgId);
    if (!pop || !msg) return;
    const wasSame = !pop.hidden && popMode === `msg-${msgId}`;
    closeAllPopovers();
    if (wasSame) return;
    popMode = `msg-${msgId}`;

    pop.innerHTML = `
        <div role="menu" focusgroup="menu nomemory">
            <button type="button" class="menu-btn" role="menuitem" data-pin-msg="${msg.id}">${iconSvg(msg.isPinned ? 'pin-off' : 'pin', 'icon-sm')}<span>${escapeHtml(t(msg.isPinned ? 'reader.unpin' : 'reader.pin'))}</span></button>
            <button type="button" class="menu-btn" role="menuitem" data-toggle-read-msg="${msg.id}" data-next-read="${msg.isRead ? '0' : '1'}">${iconSvg('mail-open', 'icon-sm')}<span>${escapeHtml(t(msg.isRead ? 'reader.markUnread' : 'reader.markRead'))}</span></button>
            <button type="button" class="menu-btn" role="menuitem" data-toggle-spam-msg="${msg.id}" data-next-spam="${msg.isSpam ? '0' : '1'}">${iconSvg(msg.isSpam ? 'shield-check' : 'shield-alert', 'icon-sm')}<span>${escapeHtml(t(msg.isSpam ? 'reader.notSpam' : 'reader.markSpam'))}</span></button>
            <div class="popover-divider" role="separator"></div>
            <button type="button" class="menu-btn danger" role="menuitem" data-delete-msg="${msg.id}">${iconSvg('trash-2', 'icon-sm')}<span>${escapeHtml(t('reader.deleteMessage'))}</span></button>
        </div>
    `;
    positionPopoverNearAnchor(pop, anchorEl, { alignRight: true, widthPx: 220 });
    anchorEl.setAttribute('aria-expanded', 'true');
    lastMenuTriggerEl = anchorEl;
}

function openReaderViewPopover(anchorEl, focusFirstItem = false) {
    const pop = document.getElementById('reader-view-popover');
    const msg = state.selectedMessageDetail;
    if (!pop || !msg) return;
    const wasOpen = !pop.hidden;
    closeAllPopovers();
    if (wasOpen) return;

    const hasHtml = Boolean(msg.htmlSanitized);
    const activeView = hasHtml && state.readerViewMode !== 'plain'
        ? (state.readerCleanMode ? 'reader' : state.readerOriginalHtml ? 'original' : 'formatted')
        : 'plain';

    const itemHtml = (id, icon, label, hint) => {
        const selected = activeView === id;
        return `
            <button type="button" class="menu-action ${selected ? 'is-selected' : ''}" role="menuitemradio" aria-checked="${selected ? 'true' : 'false'}" data-set-reader-view="${id}">
                <span class="menu-item-check" aria-hidden="true">${selected ? iconSvg('check', 'icon-sm') : ''}</span>
                ${iconSvg(icon, 'icon-sm')}
                <span class="menu-item-text">
                    <span class="menu-item-title">${escapeHtml(label)}</span>
                    ${hint ? `<span class="menu-item-hint">${escapeHtml(hint)}</span>` : ''}
                </span>
            </button>
        `;
    };

    pop.innerHTML = hasHtml
        ? `<div role="menu" focusgroup="menu nomemory">
            ${itemHtml('formatted', 'file-code', t('reader.viewFormatted'), t('reader.viewFormattedHint'))}
            ${itemHtml('reader', 'book-open', t('reader.viewReader'), t('reader.viewReaderHint'))}
            ${itemHtml('plain', 'mail', t('reader.viewPlain'), t('reader.viewPlainHint'))}
            <div class="popover-divider" role="separator"></div>
            ${itemHtml('original', 'eye', t('reader.viewOriginal'), t('reader.viewOriginalHint'))}
          </div>`
        : `<div role="menu" focusgroup="menu nomemory">${itemHtml('plain', 'mail', t('reader.viewPlain'), t('reader.viewPlainHint'))}</div>`;

    positionPopoverNearAnchor(pop, anchorEl, { alignRight: true, widthPx: 290 });
    anchorEl.setAttribute('aria-expanded', 'true');
    lastMenuTriggerEl = anchorEl;
    if (focusFirstItem) pop.querySelector('[role="menuitemradio"]')?.focus();
}

function openReaderMorePopover(anchorEl, focusFirstItem = false) {
    const pop = document.getElementById('reader-more-popover');
    const msg = state.selectedMessageDetail;
    if (!pop || !msg) return;
    const wasOpen = !pop.hidden;
    closeAllPopovers();
    if (wasOpen) return;

    const wrap = document.getElementById('reader-iframe-wrap');
    const hasCustomH = Boolean(wrap && wrap.dataset.customHeight === '1');
    const items = [
        `<button type="button" class="menu-action" role="menuitem" data-toggle-read-msg="${msg.id}" data-next-read="${msg.isRead ? '0' : '1'}">${iconSvg('mail-open', 'icon-sm')}<span>${escapeHtml(t(msg.isRead ? 'reader.markUnread' : 'reader.markRead'))}</span></button>`,
        `<button type="button" class="menu-action" role="menuitem" data-toggle-spam-msg="${msg.id}" data-next-spam="${msg.isSpam ? '0' : '1'}">${iconSvg(msg.isSpam ? 'shield-check' : 'shield-alert', 'icon-sm')}<span>${escapeHtml(t(msg.isSpam ? 'reader.notSpam' : 'reader.markSpam'))}</span></button>`,
    ];
    if (msg.hasRawEml) {
        items.push(`<a class="menu-action" role="menuitem" href="/api/messages/${msg.id}/eml" download style="text-decoration:none;">${iconSvg('download', 'icon-sm')}<span>${escapeHtml(t('reader.downloadEml'))}</span></a>`);
    }
    if (hasCustomH) {
        items.push(`<button type="button" class="menu-action" role="menuitem" id="reader-reset-height-btn">${iconSvg('rotate-ccw', 'icon-sm')}<span>${escapeHtml(t('reader.resetHeight'))}</span></button>`);
    }
    items.push(`<div class="popover-divider" role="separator"></div>`);
    items.push(`<button type="button" class="menu-action is-danger" role="menuitem" data-delete-msg="${msg.id}">${iconSvg('trash-2', 'icon-sm')}<span>${escapeHtml(t('reader.deleteMessage'))}</span></button>`);

    pop.innerHTML = `<div role="menu" focusgroup="menu nomemory">${items.join('')}</div>`;
    positionPopoverNearAnchor(pop, anchorEl, { alignRight: true, widthPx: 230 });
    anchorEl.setAttribute('aria-expanded', 'true');
    lastMenuTriggerEl = anchorEl;
    if (focusFirstItem) pop.querySelector('[role="menuitem"]')?.focus();
}

function openMobileNavPopover(anchorEl, focusFirstItem = false) {
    const pop = document.getElementById('mobileNavPopover');
    if (!pop || !anchorEl) return;
    const wasOpen = !pop.hidden;
    closeAllPopovers();
    if (wasOpen) return;

    const itemHtml = (viewKey, iconName, label) => {
        const active = state.view === viewKey;
        return `
            <button type="button" class="menu-action ${active ? 'is-selected' : ''}" role="menuitemradio" aria-checked="${active ? 'true' : 'false'}" data-mobile-nav-view="${viewKey}">
                ${iconSvg(iconName, 'icon-sm')}
                <span>${escapeHtml(label)}</span>
            </button>
        `;
    };
    const items = [
        itemHtml('mail', 'inbox', t('nav.mail')),
        itemHtml('addresses', 'mail', t('nav.addresses')),
    ];
    if (state.role === 'owner') {
        items.push(itemHtml('admin', 'sliders-horizontal', t('nav.admin')));
    }
    pop.innerHTML = `<div role="menu" focusgroup="menu nomemory">${items.join('')}</div>`;
    positionPopoverNearAnchor(pop, anchorEl, { alignRight: false });
    anchorEl.setAttribute('aria-expanded', 'true');
    lastMenuTriggerEl = anchorEl;
    if (focusFirstItem) pop.querySelector('[role="menuitemradio"]')?.focus();
}

function openCollectionModal(mode, collectionId = null) {
    state.uiRefs.collectionModalMode = mode;
    state.uiRefs.collectionTargetId = collectionId;
    const titleEl = document.getElementById('folderDialogTitle');
    const submitEl = document.getElementById('folderDialogSubmit');
    const inputEl = document.getElementById('folderNameInput');
    const errEl = document.getElementById('folderDialogError');

    if (errEl) {
        errEl.hidden = true;
        errEl.textContent = '';
    }

    if (mode === 'rename' && collectionId !== null) {
        const col = state.collections.find((c) => Number(c.id) === Number(collectionId));
        if (!col) return;
        if (titleEl) titleEl.textContent = t('collections.renameTitle');
        if (submitEl) submitEl.textContent = t('common.save');
        if (inputEl) inputEl.value = col.name;
    } else {
        if (titleEl) titleEl.textContent = t('sidebar.newCollection');
        if (submitEl) submitEl.textContent = t('collections.createSubmit');
        if (inputEl) inputEl.value = '';
    }

    showDialogModal('folderDialog');
    inputEl?.focus();
    inputEl?.select();
}

function openDeleteCollectionModal(collectionId) {
    const col = state.collections.find((c) => Number(c.id) === Number(collectionId));
    if (!col) return;
    state.uiRefs.deleteCollectionTargetId = col.id;
    const desc = document.getElementById('deleteCollectionDesc');
    if (desc) {
        desc.textContent = t('collections.deleteConfirmDesc', { name: col.name, count: col.addressCount || 0 });
    }
    showDialogModal('deleteCollectionDialog');
}

function openTtlModal(addressId) {
    const addr = state.addresses.find((a) => a.id === addressId);
    if (!addr) return;
    state.uiRefs.ttlTargetAddressId = addressId;
    state.uiRefs.ttlSelectedPreset = addr.ttlPreset || '24h';
    const label = document.getElementById('ttlModalAddress');
    if (label) label.textContent = addr.fullAddress;
    syncEditTtlUi();
    showDialogModal('ttlDialog');
}

function syncEditTtlUi() {
    document.querySelectorAll('[data-edit-ttl]').forEach((btn) => {
        btn.classList.toggle('is-active', btn.dataset.editTtl === state.uiRefs.ttlSelectedPreset);
    });
    const hint = document.getElementById('editTtlHint');
    if (hint) hint.textContent = t(`ttl.hint_${state.uiRefs.ttlSelectedPreset}`);
}

function openCommandPalette() {
    const input = document.getElementById('cmdInput');
    if (!input) return;
    input.value = '';
    state.uiRefs.cmdSelectedIndex = 0;
    renderCommands();
    showDialogModal('cmdDialog');
    input.focus();
}

function getCommands() {
    return [
        {
            id: 'random',
            label: t('commands.createRandom'),
            shortcut: 'N',
            icon: 'shuffle',
            run: () => handleQuickRandomCreate(),
        },
        {
            id: 'all',
            label: t('commands.goAllInbox'),
            shortcut: '',
            icon: 'inbox',
            run: () => selectScope({ type: 'all' }),
        },
        {
            id: 'theme',
            label: t('commands.toggleTheme'),
            shortcut: '',
            icon: 'sun',
            run: async () => {
                const order = ['dark', 'light', 'system'];
                const next = order[(order.indexOf(state.settings.theme) + 1) % order.length];
                await updateOwnerSetting({ theme: next });
            },
        },
        {
            id: 'lang',
            label: t('commands.toggleLanguage'),
            shortcut: '',
            icon: 'globe',
            run: async () => {
                const next = state.settings.locale === 'en' ? 'ru' : 'en';
                await updateOwnerSetting({ locale: next });
            },
        },
        {
            id: 'readerWidth',
            label: t('commands.toggleReaderWidth'),
            shortcut: '',
            icon: 'maximize-2',
            run: () => toggleReaderWidth(),
        },
        {
            id: 'cleanMode',
            label: t('commands.toggleCleanMode'),
            shortcut: '',
            icon: 'book-open',
            run: () => {
                if (!state.selectedMessageDetail?.htmlSanitized) return;
                state.readerViewMode = 'auto';
                state.readerCleanMode = !state.readerCleanMode;
                if (state.readerCleanMode) state.readerOriginalHtml = false;
                renderReaderPane(state, resolveTheme(state.settings.theme), state.selectedMessageDetail?._hydratedHtml || null);
            },
        },
        {
            id: 'search',
            label: t('commands.focusSearch'),
            shortcut: '/',
            icon: 'search',
            run: async () => {
                await setView('mail');
                document.getElementById('searchInput')?.focus();
            },
        },
        {
            id: 'addresses',
            label: t('sidebar.manageAddresses'),
            shortcut: '',
            icon: 'mail',
            run: () => setView('addresses'),
        },
        {
            id: 'settings',
            label: t('commands.openSettings'),
            shortcut: '',
            icon: 'settings',
            run: () => setView('settings'),
        },
        ...(state.role === 'owner'
            ? [
                  {
                      id: 'admin',
                      label: t('commands.openAdmin'),
                      shortcut: '',
                      icon: 'sliders-horizontal',
                      run: () => setView('admin', { tab: 'overview' }),
                  },
              ]
            : []),
    ];
}

function renderCommands() {
    const q = (document.getElementById('cmdInput')?.value || '').trim().toLowerCase();
    const list = getCommands().filter((c) => !q || c.label.toLowerCase().includes(q));
    if (state.uiRefs.cmdSelectedIndex >= list.length) state.uiRefs.cmdSelectedIndex = 0;
    const container = document.getElementById('cmdList');
    if (!container) return;

    container.innerHTML = list
        .map(
            (c, i) => `
            <button type="button" class="cmd-item ${i === state.uiRefs.cmdSelectedIndex ? 'is-selected' : ''}" data-run-cmd="${c.id}">
                <span style="display:inline-flex;align-items:center;gap:0.55rem;">${iconSvg(c.icon, 'icon-sm')}<span>${escapeHtml(c.label)}</span></span>
                ${c.shortcut ? `<span class="small muted mono">${c.shortcut}</span>` : ''}
            </button>
        `
        )
        .join('');
}

async function updateOwnerSetting(patch) {
    if (patch.theme) applyTheme(patch.theme);
    if (patch.locale) {
        hideToast();
        applyLocale(patch.locale);
    }
    if (patch.uiScale || patch.fontSize || patch.density) {
        applyTypographyAndDensity(
            patch.uiScale || patch.fontSize || state.settings.uiScale || state.settings.fontSize,
            patch.density || state.settings.density
        );
    }
    try {
        const res = await enqueueSettingsPatch(patch);
        state.settings = { ...state.settings, ...res.settings };
        if (patch.uiScale || patch.fontSize || patch.density) {
            applyTypographyAndDensity(state.settings.uiScale || state.settings.fontSize, state.settings.density);
        }
        if (patch.locale) {
            const currentView = state.view;
            renderWorkspaceShell(root, state);
            applySidebarLayoutUi();
            applyReaderShareUi();
            bindWorkspaceEvents();
            state.view = currentView;
            renderSidebar(state);
            renderAddressBar(state);
            renderInboxPane(state);
            renderReaderPane(state, resolveTheme(state.settings.theme), state.selectedMessageDetail?._hydratedHtml || null);
            renderFooterStorage(state);
            applyWorkspaceViewUi();
        } else if (state.view === 'settings') {
            renderSettingsView(document.getElementById('settingsSection'), state);
        }
        showToast(t('settings.savedToast'));
    } catch (err) {
        showToast(translateApiError(err));
    }
}

async function selectScope(scope, { preserveView = false } = {}) {
    closeAllPopovers();
    state.selectedScope = scope;
    if (scopeIsAddress(scope)) {
        state.activeAddressId = scope.id;
    }
    state.filters.page = 1;
    state.selectedMessageId = null;
    state.selectedMessageDetail = null;
    state.readerFullscreen = false;

    if (!preserveView && state.view !== 'mail') {
        await setView('mail');
    }
    if (isDrawerViewport() && mobileDrawerOpen) {
        mobileDrawerOpen = false;
        applySidebarLayoutUi();
    }
    await refreshAll({ isPoll: false });
}

function generateLocalCandidate() {
    const alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
    const bytes = new Uint8Array(6);
    if (window.crypto?.getRandomValues) {
        window.crypto.getRandomValues(bytes);
    } else {
        for (let i = 0; i < 6; i++) bytes[i] = Math.floor(Math.random() * 256);
    }
    let suffix = '';
    for (let i = 0; i < 6; i++) suffix += alphabet[bytes[i] % alphabet.length];
    return `relay-${suffix}`;
}

async function handleQuickRandomCreate() {
    if (!state.allowRandomAddressGeneration) {
        showToast(t('errors.RANDOM_DISABLED'));
        return;
    }
    if (state.uiRefs.createBusy) return;
    await createAddressFromQuickForm({ forceRandom: true });
}

async function createAddressFromQuickForm({ forceRandom = false } = {}) {
    if (state.uiRefs.createBusy) return;
    const localInput = document.getElementById('quickLocal');
    const ttlSelect = document.getElementById('quickTTL');
    const colSelect = document.getElementById('quickFolder');
    const domainSelect = document.getElementById('quickDomainSelect');

    if (!Array.isArray(state.domains) || state.domains.length === 0) {
        state.uiRefs.quickError = t('errors.NO_ALLOWED_DOMAINS');
        renderAddressBar(state);
        return;
    }

    const rawLocal = forceRandom ? '' : (localInput?.value ?? state.uiRefs.quickLocal ?? '').trim();
    const ttlPreset = ttlSelect?.value || state.uiRefs.quickTtl || state.settings.defaultTtl || '24h';
    const colChoice = colSelect?.value || state.uiRefs.quickCollection || 'auto';
    const domainChoice = (domainSelect && !domainSelect.hidden ? domainSelect.value : '') || state.uiRefs.quickDomain || state.domains[0]?.domain || state.primaryDomain;

    state.uiRefs.quickError = '';
    state.uiRefs.quickCreatedManualFallback = null;

    if (!rawLocal && !state.allowRandomAddressGeneration) {
        state.uiRefs.quickError = t('errors.INVALID_ADDRESS_INPUT');
        renderAddressBar(state);
        localInput?.focus();
        return;
    }
    if (rawLocal && !/^[a-z0-9._+\-]+$/i.test(rawLocal)) {
        state.uiRefs.quickError = t('errors.INVALID_ADDRESS_INPUT');
        renderAddressBar(state);
        localInput?.focus();
        return;
    }

    state.uiRefs.createBusy = true;
    renderAddressBar(state);

    let collectionPayload = 'auto';
    if (colChoice === 'none') collectionPayload = 'none';
    else if (colChoice !== 'auto' && /^\d+$/.test(colChoice)) collectionPayload = Number(colChoice);

    try {
        const res = await api.createAddress({
            random: rawLocal === '',
            localPart: rawLocal !== '' ? rawLocal.toLowerCase() : null,
            domain: domainChoice || null,
            ttlPreset,
            collectionId: collectionPayload,
        });
        const created = res.address;
        if (created?.domain) {
            state.defaultDomain = created.domain;
            state.uiRefs.quickDomain = created.domain;
        }
        if (Array.isArray(res.collections)) {
            state.collections = res.collections;
        }
        state.uiRefs.quickLocal = '';
        if (localInput) localInput.value = '';
        if (created.collectionId) {
            state.expandedCollectionKeys.add(String(created.collectionId));
        }

        state.filters.tab = 'all';
        state.filters.search = '';
        const searchEl = document.getElementById('searchInput');
        if (searchEl) searchEl.value = '';

        await selectScope({ type: 'address', id: created.id });

        const copied = await copyToClipboard(created.fullAddress, t('addresses.createdCopied'), {
            silentOnFailure: true,
        });
        if (!copied) {
            state.uiRefs.quickCreatedManualFallback = created.fullAddress;
            renderAddressBar(state);
            showToast(t('common.copyFailed', { value: created.fullAddress }));
        }
    } catch (err) {
        if (err instanceof ApiError && err.code === 'COLLECTION_NOT_FOUND') {
            api.listCollections()
                .then((c) => {
                    state.collections = c.collections || [];
                    renderSidebar(state);
                    renderAddressBar(state);
                })
                .catch(() => {});
        }
        state.uiRefs.quickError = translateApiError(err);
        renderAddressBar(state);
    } finally {
        state.uiRefs.createBusy = false;
        renderAddressBar(state);
    }
}

function bindResizer(handleEl, { onDragMove, onKeyStep, onDragComplete }) {
    if (!handleEl) return;
    handleEl.addEventListener('pointerdown', (e) => {
        if (e.button !== 0 || isDrawerViewport()) return;
        e.preventDefault();
        handleEl.setPointerCapture(e.pointerId);
        handleEl.classList.add('dragging');
        const moveHandler = (ev) => onDragMove(ev);
        const stopHandler = () => {
            handleEl.removeEventListener('pointermove', moveHandler);
            handleEl.classList.remove('dragging');
            onDragComplete();
        };
        handleEl.addEventListener('pointermove', moveHandler);
        handleEl.addEventListener('pointerup', stopHandler, { once: true });
        handleEl.addEventListener('pointercancel', stopHandler, { once: true });
        handleEl.addEventListener('lostpointercapture', stopHandler, { once: true });
    });

    handleEl.addEventListener('keydown', (e) => {
        if (!['ArrowLeft', 'ArrowRight'].includes(e.key) || isDrawerViewport()) return;
        e.preventDefault();
        onKeyStep(e.key === 'ArrowRight' ? 1 : -1);
        onDragComplete();
    });
}

function bindWorkspaceEvents() {
    attachReaderWrapHeightPersistence();

    document.getElementById('toggleSidebar')?.addEventListener('click', () => {
        const drawer = isDrawerViewport();
        setSidebarOpen(drawer ? !mobileDrawerOpen : !state.desktopSidebarOpen);
    });
    document.getElementById('hideSidebar')?.addEventListener('click', () => {
        setSidebarOpen(false, { restoreFocus: true });
    });
    document.getElementById('sideShade')?.addEventListener('click', () => {
        setSidebarOpen(false, { restoreFocus: true });
    });
    document.getElementById('brandLink')?.addEventListener('click', (e) => {
        e.preventDefault();
        setView('mail');
    });
    document.getElementById('navMail')?.addEventListener('click', () => setView('mail'));
    document.getElementById('navAddresses')?.addEventListener('click', () => setView('addresses'));
    document.getElementById('navAdmin')?.addEventListener('click', () => setView('admin', { tab: state.adminTab || 'overview' }));
    document.getElementById('mobileNavMenuBtn')?.addEventListener('click', (e) => {
        e.stopPropagation();
        openMobileNavPopover(e.currentTarget, false);
    });
    document.getElementById('open-settings-btn')?.addEventListener('click', () => {
        setView(state.view === 'settings' ? 'mail' : 'settings');
    });
    document.getElementById('open-cmd-btn')?.addEventListener('click', () => openCommandPalette());
    document.getElementById('offline-retry-btn')?.addEventListener('click', () => refreshAll({ isPoll: false }));

    document.getElementById('sideAll')?.addEventListener('click', () => selectScope({ type: 'all' }));
    document.getElementById('manageSideBtn')?.addEventListener('click', async () => {
        if (isDrawerViewport() && mobileDrawerOpen) {
            mobileDrawerOpen = false;
            applySidebarLayoutUi();
        }
        await setView('addresses');
    });
    document.getElementById('addFolderBtn')?.addEventListener('click', () => openCollectionModal('create'));

    document.getElementById('sideSearch')?.addEventListener('input', (e) => {
        state.sidebarSearch = e.target.value;
        renderSidebar(state);
    });

    document.getElementById('switchAddress')?.addEventListener('click', (e) => {
        e.stopPropagation();
        openAddressPickerPopover(e.currentTarget);
    });
    document.getElementById('scopeBtn')?.addEventListener('click', (e) => {
        e.stopPropagation();
        openScopePickerPopover(e.currentTarget);
    });
    document.getElementById('moreFiltersBtn')?.addEventListener('click', (e) => {
        e.stopPropagation();
        openMoreFiltersPopover(e.currentTarget);
    });

    const quickLocalEl = document.getElementById('quickLocal');
    quickLocalEl?.addEventListener('input', (e) => {
        state.uiRefs.quickLocal = e.target.value;
        if (state.uiRefs.quickError) {
            state.uiRefs.quickError = '';
            renderAddressBar(state);
        }
    });
    document.getElementById('randomizeBtn')?.addEventListener('click', () => {
        if (!state.allowRandomAddressGeneration || !quickLocalEl) return;
        const candidate = generateLocalCandidate();
        quickLocalEl.value = candidate;
        state.uiRefs.quickLocal = candidate;
        state.uiRefs.quickError = '';
        renderAddressBar(state);
        quickLocalEl.focus();
    });
    document.getElementById('quickTTL')?.addEventListener('change', (e) => {
        state.uiRefs.quickTtl = e.target.value;
    });
    document.getElementById('quickDomainSelect')?.addEventListener('change', (e) => {
        const nextDomain = e.target.value;
        state.uiRefs.quickDomain = nextDomain;
        state.defaultDomain = nextDomain;
        if (nextDomain) {
            enqueueSettingsPatch({ defaultDomain: nextDomain }).catch(() => {});
        }
    });
    document.getElementById('inboxDomainFilter')?.addEventListener('change', async (e) => {
        state.filters.domain = e.target.value || 'all';
        state.filters.page = 1;
        closeReader();
        await refreshAll({ isPoll: false });
    });
    document.getElementById('quickFolder')?.addEventListener('change', (e) => {
        state.uiRefs.quickCollection = e.target.value;
    });
    document.getElementById('quickForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        await createAddressFromQuickForm();
    });

    document.getElementById('searchInput')?.addEventListener('input', (e) => {
        state.filters.search = e.target.value;
        state.filters.page = 1;
        clearTimeout(searchDebounce);
        searchDebounce = setTimeout(() => refreshAll({ isPoll: false }), 240);
    });

    document.getElementById('togglePreviewBtn')?.addEventListener('click', () => {
        if (state.selectedMessageId !== null && state.selectedMessageDetail !== null) {
            closeReader();
        } else if (state.lastOpenedMessageId !== null && state.messagesResult.items.some((m) => m.id === state.lastOpenedMessageId)) {
            openMessage(state.lastOpenedMessageId, { markRead: false, pushMobileHistory: true });
        } else {
            showToast(t('list.selectMessageHint'));
        }
    });

    document.getElementById('sortBtn')?.addEventListener('click', async () => {
        state.filters.sort = state.filters.sort === 'asc' ? 'desc' : 'asc';
        state.filters.page = 1;
        showToast(t(state.filters.sort === 'asc' ? 'list.sortAsc' : 'list.sortDesc'));
        await refreshAll({ isPoll: false });
    });

    document.getElementById('closeReaderBtn')?.addEventListener('click', () => closeReader());
    document.getElementById('readerExpandBtn')?.addEventListener('click', () => {
        if (!state.selectedMessageDetail) return;
        state.readerFullscreen = !state.readerFullscreen;
        renderReaderPane(state, resolveTheme(state.settings.theme), state.selectedMessageDetail?._hydratedHtml || null);
    });

    document.getElementById('folderForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const name = (document.getElementById('folderNameInput')?.value || '').trim();
        const errEl = document.getElementById('folderDialogError');
        if (!name) return;

        try {
            if (state.uiRefs.collectionModalMode === 'rename' && state.uiRefs.collectionTargetId) {
                const res = await api.renameCollection(state.uiRefs.collectionTargetId, name);
                if (Array.isArray(res.collections)) state.collections = res.collections;
                showToast(t('collections.renamedToast', { name: res.collection?.name || name }));
            } else {
                const res = await api.createCollection(name);
                if (Array.isArray(res.collections)) state.collections = res.collections;
                if (res.collection?.id) {
                    state.expandedCollectionKeys.add(String(res.collection.id));
                    state.uiRefs.quickCollection = String(res.collection.id);
                }
                showToast(t('collections.createdToast', { name: res.collection?.name || name }));
            }
            closeDialogModal('folderDialog');
            renderSidebar(state);
            renderAddressBar(state);
            if (state.view === 'addresses') {
                renderAddressesView(document.getElementById('addressesSection'), state);
            }
            if (scopeIsCollection(state.selectedScope)) {
                renderInboxPane(state);
            }
        } catch (err) {
            if (errEl) {
                errEl.textContent = translateApiError(err);
                errEl.hidden = false;
            }
        }
    });

    document.getElementById('confirmDeleteCollectionBtn')?.addEventListener('click', async () => {
        const id = state.uiRefs.deleteCollectionTargetId;
        if (!id) return;
        try {
            const res = await api.deleteCollection(id);
            closeDialogModal('deleteCollectionDialog');
            if (Array.isArray(res.collections)) state.collections = res.collections;
            if (scopeIsCollection(state.selectedScope, id)) {
                state.selectedScope = { type: 'all' };
            }
            if (state.addressViewCollectionFilter === String(id)) {
                state.addressViewCollectionFilter = 'all';
            }
            showToast(t('collections.deletedToast', { count: res.movedAddressesCount || 0 }));
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
    });

    document.getElementById('ttlModalSubmit')?.addEventListener('click', async () => {
        const id = state.uiRefs.ttlTargetAddressId;
        if (!id) return;
        try {
            await api.updateAddressTtl(id, state.uiRefs.ttlSelectedPreset);
            closeDialogModal('ttlDialog');
            showToast(t('addresses.ttlUpdated'));
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
    });

    document.getElementById('deleteAddressConfirmBtn')?.addEventListener('click', async () => {
        const id = state.uiRefs.deleteTargetAddressId;
        if (!id) return;
        try {
            const res = await api.deleteAddress(id);
            closeDialogModal('deleteAddressDialog');
            if (scopeIsAddress(state.selectedScope, id)) {
                state.selectedScope = { type: 'all' };
                state.selectedMessageId = null;
                state.selectedMessageDetail = null;
            }
            showToast(t('addresses.deletedToast', { pinned: res.preservedPinnedMessages }));
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
    });

    document.getElementById('passwordModalForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const errBox = document.getElementById('passwordModalError');
        const currentPw = document.getElementById('pw-current')?.value || '';
        const newPw = document.getElementById('pw-new')?.value || '';
        try {
            const res = await api.changePassword(currentPw, newPw);
            setCsrfToken(res.csrfToken);
            closeDialogModal('passwordDialog');
            e.target.reset();
            if (errBox) errBox.hidden = true;
            showToast(t('auth.passwordUpdated'));
        } catch (err) {
            if (errBox) {
                errBox.textContent = translateApiError(err);
                errBox.hidden = false;
            }
        }
    });

    document.getElementById('cmdInput')?.addEventListener('input', () => {
        state.uiRefs.cmdSelectedIndex = 0;
        renderCommands();
    });

    document.querySelectorAll('dialog').forEach((dlg) => {
        dlg.addEventListener('click', (e) => {
            if (e.target === dlg) dlg.close('');
        });
        dlg.addEventListener('close', () => {
            dlg.returnValue = '';
            if (dlg.id === 'userSecurityDialog') {
                clearUserSecuritySensitiveFields();
                state.adminData.userSecurityTab = 'password';
                state.adminData.userSecurityUserId = null;
            }
        });
    });

    bindResizer(document.getElementById('sidebarResizer'), {
        onDragMove: (ev) => {
            const shellLeft = document.getElementById('shell')?.getBoundingClientRect().left || 0;
            const maxAllowed = Math.max(180, Math.min(420, window.innerWidth - 540));
            state.sidebarWidth = clampWidth(ev.clientX - shellLeft, 180, maxAllowed, 272);
            applySidebarLayoutUi();
        },
        onKeyStep: (dir) => {
            const maxAllowed = Math.max(180, Math.min(420, window.innerWidth - 540));
            state.sidebarWidth = clampWidth(state.sidebarWidth + dir * 16, 180, maxAllowed, 272);
            applySidebarLayoutUi();
        },
        onDragComplete: () => {
            saveUiPref(PREF_KEYS.SIDEBAR_W, state.sidebarWidth);
            state.settings.sidebarWidth = state.sidebarWidth;
            enqueueSettingsPatch({ sidebarWidth: state.sidebarWidth }).catch(() => {});
        },
    });

    bindResizer(document.getElementById('resizer'), {
        onDragMove: (ev) => {
            const ws = document.getElementById('workspace');
            if (!ws) return;
            const r = ws.getBoundingClientRect();
            const minPx = Math.min(340, r.width * 0.45);
            const maxPx = Math.min(r.width * 0.7, r.width - 300);
            const targetPx = Math.max(minPx, Math.min(maxPx, r.right - ev.clientX));
            state.readerShare = clampNumber((100 * targetPx) / r.width, 30, 70, 58);
            applyReaderShareUi();
            applyReaderWidthUi(state);
        },
        onKeyStep: (dir) => {
            state.readerShare = clampNumber(state.readerShare - dir * 2, 30, 70, 58);
            applyReaderShareUi();
            applyReaderWidthUi(state);
        },
        onDragComplete: () => {
            const rounded = Math.round(state.readerShare * 100) / 100;
            state.readerShare = rounded;
            state.settings.readerShare = rounded;
            applyReaderShareUi();
            applyReaderWidthUi(state);
            saveUiPref(PREF_KEYS.READER_SHARE, rounded);
            enqueueSettingsPatch({ readerShare: rounded }).catch(() => {});
        },
    });
}

// Document-level delegated events
document.addEventListener('click', async (e) => {
    if (!state.authenticated) return;
    const target = e.target;

    if (
        !target.closest('#pop') &&
        !target.closest('#reader-view-popover') &&
        !target.closest('#reader-more-popover') &&
        !target.closest('#mobileNavPopover') &&
        !target.closest('#switchAddress') &&
        !target.closest('#scopeBtn') &&
        !target.closest('#moreFiltersBtn') &&
        !target.closest('#reader-view-menu-btn') &&
        !target.closest('#reader-more-menu-btn') &&
        !target.closest('#mobileNavMenuBtn') &&
        !target.closest('[data-msg-more]') &&
        !target.closest('[data-collection-menu]')
    ) {
        closeAllPopovers();
    }

    const mobileNavPick = target.closest('[data-mobile-nav-view]');
    if (mobileNavPick) {
        const nextView = mobileNavPick.dataset.mobileNavView || 'mail';
        closeAllPopovers();
        await setView(nextView, nextView === 'admin' ? { tab: state.adminTab || 'overview' } : {});
        return;
    }

    const closeDlg = target.closest('[data-close-dialog]');
    if (closeDlg) {
        closeDialogModal(closeDlg.dataset.closeDialog);
        return;
    }

    const inlineOtp = target.closest('[data-inline-otp]');
    if (inlineOtp) {
        e.stopPropagation();
        await copyToClipboard(inlineOtp.dataset.inlineOtp, t('list.otpCopied'));
        return;
    }

    const copyLinkBtn = target.closest('[data-copy-link]');
    if (copyLinkBtn) {
        e.stopPropagation();
        await copyToClipboard(copyLinkBtn.dataset.copyLink, t('reader.linksCopiedToast'));
        return;
    }

    const copyBtn = target.closest('[data-copy]');
    if (copyBtn) {
        e.stopPropagation();
        const val = copyBtn.dataset.copy || '';
        if (val) {
            const ok = await copyToClipboard(val, t('addresses.addressCopied'));
            if (ok && state.uiRefs.quickCreatedManualFallback === val) {
                state.uiRefs.quickCreatedManualFallback = null;
                renderAddressBar(state);
            }
        }
        return;
    }

    const expandFolder = target.closest('[data-expand-folder]');
    if (expandFolder) {
        const key = String(expandFolder.dataset.expandFolder);
        if (state.expandedCollectionKeys.has(key)) state.expandedCollectionKeys.delete(key);
        else state.expandedCollectionKeys.add(key);
        renderSidebar(state);
        return;
    }

    const selectFolder = target.closest('[data-select-folder]');
    if (selectFolder) {
        const key = String(selectFolder.dataset.selectFolder);
        if (key === 'uncategorized') {
            await selectScope({ type: 'uncategorized' });
        } else {
            state.uiRefs.quickCollection = key;
            state.expandedCollectionKeys.add(key);
            await selectScope({ type: 'collection', id: Number(key) });
        }
        return;
    }

    const colMenuBtn = target.closest('[data-collection-menu]');
    if (colMenuBtn) {
        e.stopPropagation();
        openCollectionMenuPopover(colMenuBtn, Number(colMenuBtn.dataset.collectionMenu));
        return;
    }

    const addrMenuBtn = target.closest('[data-address-menu]');
    if (addrMenuBtn) {
        e.stopPropagation();
        openAddressSidebarMenuPopover(addrMenuBtn, Number(addrMenuBtn.dataset.addressMenu));
        return;
    }

    const quickMoveBtn = target.closest('[data-quick-move-addr]');
    if (quickMoveBtn) {
        const addressId = Number(quickMoveBtn.dataset.quickMoveAddr);
        const rawTarget = quickMoveBtn.dataset.targetCol;
        const targetColId = rawTarget === 'uncategorized' ? null : Number(rawTarget);
        closeAllPopovers();
        await moveAddressToCollectionWithUndo(addressId, targetColId, { enableUndo: true });
        return;
    }

    const sideAddrBtn = target.closest('[data-side-address]');
    if (sideAddrBtn) {
        await selectScope({ type: 'address', id: Number(sideAddrBtn.dataset.sideAddress) });
        return;
    }

    const pickAddrBtn = target.closest('[data-pick-address]');
    if (pickAddrBtn) {
        await selectScope({ type: 'address', id: Number(pickAddrBtn.dataset.pickAddress) });
        return;
    }

    if (target.closest('#pickerManageAllBtn')) {
        closeAllPopovers();
        await setView('addresses');
        return;
    }

    const scopePick = target.closest('[data-scope-pick]');
    if (scopePick) {
        const val = scopePick.dataset.scopePick;
        if (val === 'all') await selectScope({ type: 'all' });
        else if (val === 'uncategorized') await selectScope({ type: 'uncategorized' });
        else if (val.startsWith('addr:')) await selectScope({ type: 'address', id: Number(val.slice(5)) });
        else if (val.startsWith('col:')) await selectScope({ type: 'collection', id: Number(val.slice(4)) });
        return;
    }

    const filterTabBtn = target.closest('[data-filter-tab]');
    if (filterTabBtn) {
        state.filters.tab = filterTabBtn.dataset.filterTab;
        state.filters.page = 1;
        closeReader();
        await refreshAll({ isPoll: false });
        return;
    }

    const setCatBtn = target.closest('[data-set-category]');
    if (setCatBtn) {
        state.filters.category = setCatBtn.dataset.setCategory;
        state.filters.page = 1;
        closeAllPopovers();
        await refreshAll({ isPoll: false });
        return;
    }

    if (target.closest('#toggleAttachmentsFilterBtn')) {
        state.filters.attachmentsOnly = !state.filters.attachmentsOnly;
        state.filters.page = 1;
        closeAllPopovers();
        await refreshAll({ isPoll: false });
        return;
    }

    if (target.closest('#reset-filters-btn')) {
        state.filters = {
            tab: 'all',
            category: 'all',
            domain: 'all',
            attachmentsOnly: false,
            sort: 'desc',
            search: '',
            page: 1,
        };
        const searchEl = document.getElementById('searchInput');
        if (searchEl) searchEl.value = '';
        await refreshAll({ isPoll: false });
        return;
    }

    if (target.closest('#page-prev-btn') && state.filters.page > 1) {
        state.filters.page -= 1;
        await refreshAll({ isPoll: false });
        return;
    }

    if (target.closest('#page-next-btn') && state.filters.page < state.messagesResult.totalPages) {
        state.filters.page += 1;
        await refreshAll({ isPoll: false });
        return;
    }

    const renameColBtn = target.closest('[data-rename-collection]');
    if (renameColBtn) {
        closeAllPopovers();
        openCollectionModal('rename', Number(renameColBtn.dataset.renameCollection));
        return;
    }

    const delColBtn = target.closest('[data-delete-collection]');
    if (delColBtn) {
        closeAllPopovers();
        openDeleteCollectionModal(Number(delColBtn.dataset.deleteCollection));
        return;
    }

    if (target.closest('#addressesNewCollectionBtn')) {
        openCollectionModal('create');
        return;
    }

    const colFilterPill = target.closest('[data-addr-col-filter]');
    if (colFilterPill) {
        state.addressViewCollectionFilter = String(colFilterPill.dataset.addrColFilter);
        renderAddressesView(document.getElementById('addressesSection'), state);
        return;
    }

    const openAddrInbox = target.closest('[data-open-address-inbox]');
    if (openAddrInbox) {
        await selectScope({ type: 'address', id: Number(openAddrInbox.dataset.openAddressInbox) });
        return;
    }

    const openTtlBtn = target.closest('[data-open-ttl-modal]');
    if (openTtlBtn) {
        closeAllPopovers();
        openTtlModal(Number(openTtlBtn.dataset.openTtlModal));
        return;
    }

    const editTtlBtn = target.closest('[data-edit-ttl]');
    if (editTtlBtn) {
        state.uiRefs.ttlSelectedPreset = editTtlBtn.dataset.editTtl;
        syncEditTtlUi();
        return;
    }

    const togglePause = target.closest('[data-toggle-pause]');
    if (togglePause) {
        const id = Number(togglePause.dataset.togglePause);
        const addr = state.addresses.find((a) => a.id === id);
        if (!addr) return;
        const nextPaused = addr.status !== 'paused';
        try {
            await api.setAddressPaused(id, nextPaused);
            showToast(t(nextPaused ? 'addresses.pausedToast' : 'addresses.resumedToast'));
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    const openDelAddr = target.closest('[data-open-delete-addr]');
    if (openDelAddr) {
        const id = Number(openDelAddr.dataset.openDeleteAddr);
        const addr = state.addresses.find((a) => a.id === id);
        if (!addr) return;
        state.uiRefs.deleteTargetAddressId = id;
        const warn = document.getElementById('deleteAddressWarning');
        if (warn) warn.textContent = t('addresses.deleteWarning', { address: addr.fullAddress });
        showDialogModal('deleteAddressDialog');
        return;
    }

    const pinBtn = target.closest('[data-pin-msg]') || (target.closest('#readerPinBtn') && state.selectedMessageDetail ? { dataset: { pinMsg: String(state.selectedMessageDetail.id) } } : null);
    if (pinBtn) {
        e.stopPropagation();
        closeAllPopovers();
        const msgId = Number(pinBtn.dataset.pinMsg);
        const msgObj =
            (state.selectedMessageDetail && state.selectedMessageDetail.id === msgId ? state.selectedMessageDetail : null) ||
            state.messagesResult.items.find((m) => m.id === msgId);
        if (!msgObj) return;
        const nextPin = !msgObj.isPinned;
        try {
            const res = await api.setMessagePinned(msgId, nextPin);
            if (state.selectedMessageDetail && state.selectedMessageDetail.id === msgId) {
                res.message._hydratedHtml = state.selectedMessageDetail._hydratedHtml ?? null;
                state.selectedMessageDetail = res.message;
            }
            showToast(t(nextPin ? 'reader.pinnedToast' : 'reader.unpinnedToast'));
            if (res.subjectToCleanupWarning) {
                setTimeout(() => showToast(t('reader.unpinExpiredWarning')), 1500);
            }
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    const msgMoreBtn = target.closest('[data-msg-more]');
    if (msgMoreBtn) {
        e.stopPropagation();
        openMessageActionsPopover(msgMoreBtn, Number(msgMoreBtn.dataset.msgMore));
        return;
    }

    const toggleReadBtn = target.closest('[data-toggle-read-msg]');
    if (toggleReadBtn) {
        closeAllPopovers();
        const msgId = Number(toggleReadBtn.dataset.toggleReadMsg);
        const nextRead = toggleReadBtn.dataset.nextRead === '1';
        try {
            await api.setMessageRead(msgId, nextRead);
            if (state.selectedMessageDetail && state.selectedMessageDetail.id === msgId) {
                state.selectedMessageDetail.isRead = nextRead;
            }
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    const toggleSpamBtn = target.closest('[data-toggle-spam-msg]');
    if (toggleSpamBtn) {
        closeAllPopovers();
        const msgId = Number(toggleSpamBtn.dataset.toggleSpamMsg);
        const nextSpam = toggleSpamBtn.dataset.nextSpam === '1';
        try {
            await api.setMessageSpam(msgId, nextSpam);
            showToast(t(nextSpam ? 'reader.markedSpamToast' : 'reader.rescuedSpamToast'));
            if (state.selectedMessageId === msgId) {
                state.selectedMessageId = null;
                state.selectedMessageDetail = null;
                state.readerFullscreen = false;
            }
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    const delMsgBtn = target.closest('[data-delete-msg]');
    if (delMsgBtn) {
        closeAllPopovers();
        const msgId = Number(delMsgBtn.dataset.deleteMsg);
        try {
            await api.deleteMessage(msgId);
            clearSavedReaderHeight(msgId);
            if (state.selectedMessageId === msgId) {
                state.selectedMessageId = null;
                state.selectedMessageDetail = null;
                state.readerFullscreen = false;
            }
            showToast(t('reader.deletedToast'));
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    const selectMsg = target.closest('[data-select-message]');
    if (selectMsg) {
        closeAllPopovers();
        await openMessage(Number(selectMsg.dataset.selectMessage), { markRead: true, pushMobileHistory: true });
        return;
    }

    const viewMenuBtn = target.closest('#reader-view-menu-btn');
    if (viewMenuBtn) {
        e.stopPropagation();
        openReaderViewPopover(viewMenuBtn, false);
        return;
    }

    const viewChoiceBtn = target.closest('[data-set-reader-view]');
    if (viewChoiceBtn) {
        const mode = viewChoiceBtn.dataset.setReaderView;
        closeAllPopovers();
        const msg = state.selectedMessageDetail;
        if (!msg) return;
        const hasHtml = Boolean(msg.htmlSanitized);
        if (!hasHtml || mode === 'plain') {
            state.readerViewMode = 'plain';
            state.readerCleanMode = false;
            state.readerOriginalHtml = false;
        } else if (mode === 'reader') {
            state.readerViewMode = 'auto';
            state.readerCleanMode = true;
            state.readerOriginalHtml = false;
        } else if (mode === 'original') {
            state.readerViewMode = 'auto';
            state.readerCleanMode = false;
            state.readerOriginalHtml = true;
        } else {
            state.readerViewMode = 'auto';
            state.readerCleanMode = false;
            state.readerOriginalHtml = false;
        }
        let hydrated = msg.htmlSanitized || null;
        if (state.readerViewMode !== 'plain' && hydrated && !msg._hydratedHtml && msg.attachments?.some((a) => a.isSafeInlineImage && a.contentId)) {
            hydrated = await hydrateSafeInlineCidImages(hydrated, msg.attachments);
            msg._hydratedHtml = hydrated;
        }
        renderReaderPane(state, resolveTheme(state.settings.theme), msg._hydratedHtml || hydrated);
        return;
    }

    const moreMenuBtn = target.closest('#reader-more-menu-btn');
    if (moreMenuBtn) {
        e.stopPropagation();
        openReaderMorePopover(moreMenuBtn, false);
        return;
    }

    if (target.closest('#reader-reset-height-btn')) {
        closeAllPopovers();
        const wrap = document.getElementById('reader-iframe-wrap');
        if (state.selectedMessageId) clearSavedReaderHeight(state.selectedMessageId);
        if (wrap) {
            delete wrap.dataset.customHeight;
            wrap.dataset.programmaticStamp = String(Date.now());
            wrap.style.height =
                wrap.dataset.autoHeight ||
                `${estimateHtmlFrameHeight(state.selectedMessageDetail?._hydratedHtml || state.selectedMessageDetail?.htmlSanitized || '', state.settings.readerWidth === 'full')}px`;
        }
        return;
    }

    if (target.closest('#reader-width-toggle-btn')) {
        await toggleReaderWidth();
        return;
    }

    // Settings view interactions
    if (target.closest('#settingsBackBtn') || target.closest('#admin-back-btn')) {
        await setView('mail');
        return;
    }
    if (target.closest('#settingsMobileNavBtn')) {
        state.settingsMobileDrawerOpen = !state.settingsMobileDrawerOpen;
        applyWorkspaceViewUi();
        return;
    }
    if (target.closest('#settingsCloseNavBtn') || target.closest('#settingsSideShade')) {
        state.settingsMobileDrawerOpen = false;
        applyWorkspaceViewUi();
        document.getElementById('settingsMobileNavBtn')?.focus();
        return;
    }
    const settingsTabBtn = target.closest('[data-settings-tab]');
    if (settingsTabBtn) {
        state.settingsMobileDrawerOpen = false;
        await setView('settings', { tab: settingsTabBtn.dataset.settingsTab });
        return;
    }
    if (target.closest('#settingsOpenAdminBtn')) {
        await setView('admin', { tab: 'overview' });
        return;
    }
    if (target.closest('#settingsChangePwBtn')) {
        const errBox = document.getElementById('passwordModalError');
        if (errBox) errBox.hidden = true;
        showDialogModal('passwordDialog');
        document.getElementById('pw-current')?.focus();
        return;
    }
    if (target.closest('#settingsLogoutBtn')) {
        const logoutBtn = target.closest('#settingsLogoutBtn');
        if (logoutBtn) logoutBtn.disabled = true;
        stopPolling();
        state.authenticated = false;
        await Promise.allSettled([settingsSaveChain, activeRefreshPromise]);
        try {
            await api.logout();
        } catch {
            // Clear local session regardless
        }
        const fresh = await api.getSession().catch(() => null);
        if (fresh?.loginCsrf) setLoginCsrfToken(fresh.loginCsrf);
        showLoginScreen();
        showToast(t('auth.loggedOut'));
        return;
    }

    const copyShaBtn = target.closest('[data-copy-sha]');
    if (copyShaBtn) {
        await copyToClipboard(copyShaBtn.dataset.copySha || '');
        showToast(t('settings.extShaCopied'));
        return;
    }

    if (target.closest('#settingsOpenPairCodeBtn')) {
        await openPairConsentModal('');
        return;
    }

    if (target.closest('#settingsCreatePatBtn')) {
        openPatCreateModal();
        return;
    }

    const revokeDevBtn = target.closest('[data-revoke-device-id]');
    if (revokeDevBtn) {
        const id = Number(revokeDevBtn.dataset.revokeDeviceId);
        try {
            const res = await api.revokeDevice(id);
            state.integrations.devices = Array.isArray(res?.devices) ? res.devices : [];
            renderSettingsView(document.getElementById('settingsSection'), state);
            showToast(t('settings.apiDeviceRevokedToast'));
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    const revokePatBtn = target.closest('[data-revoke-pat-id]');
    if (revokePatBtn) {
        const id = Number(revokePatBtn.dataset.revokePatId);
        try {
            const res = await api.revokeApiToken(id);
            state.integrations.tokens = Array.isArray(res?.tokens) ? res.tokens : [];
            renderSettingsView(document.getElementById('settingsSection'), state);
            showToast(t('settings.apiTokenRevokedToast'));
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    if (target.closest('#pairApproveBtn')) {
        const code = target.closest('#pairApproveBtn').dataset.pairCode || '';
        const btn = target.closest('#pairApproveBtn');
        if (btn) btn.disabled = true;
        try {
            await api.approvePairing(code);
            closeDialogModal('pairConsentDialog');
            if (window.location.hash.startsWith('#pair')) {
                history.replaceState(null, '', window.location.pathname + window.location.search + '#settings/integration');
            }
            showToast(t('settings.pairApprovedToast'));
            await loadIntegrationsData();
        } catch (err) {
            state.integrations.pendingPairError = translateApiError(err);
            const bodyEl = document.getElementById('pairConsentBody');
            if (bodyEl) bodyEl.innerHTML = renderPairConsentHtml(state);
        }
        return;
    }

    if (target.closest('#pairDenyBtn')) {
        const code = target.closest('#pairDenyBtn').dataset.pairCode || '';
        try {
            await api.denyPairing(code);
            closeDialogModal('pairConsentDialog');
            if (window.location.hash.startsWith('#pair')) {
                history.replaceState(null, '', window.location.pathname + window.location.search + '#settings/integration');
            }
            showToast(t('settings.pairDeniedToast'));
        } catch (err) {
            state.integrations.pendingPairError = translateApiError(err);
            const bodyEl = document.getElementById('pairConsentBody');
            if (bodyEl) bodyEl.innerHTML = renderPairConsentHtml(state);
        }
        return;
    }

    if (target.closest('#patRevealCopyBtn')) {
        const secret = target.closest('#patRevealCopyBtn').dataset.patSecret || '';
        await copyToClipboard(secret);
        showToast(t('settings.apiPatCopied'));
        return;
    }

    const setLocaleBtn = target.closest('[data-set-locale]');
    if (setLocaleBtn) {
        await updateOwnerSetting({ locale: setLocaleBtn.dataset.setLocale });
        return;
    }
    const setThemeBtn = target.closest('[data-set-theme]');
    if (setThemeBtn) {
        await updateOwnerSetting({ theme: setThemeBtn.dataset.setTheme });
        return;
    }
    const setDensityBtn = target.closest('[data-set-density]');
    if (setDensityBtn) {
        await updateOwnerSetting({ density: setDensityBtn.dataset.setDensity });
        return;
    }
    if (target.closest('#toggle-sound-btn')) {
        const next = !state.settings.soundEnabled;
        await updateOwnerSetting({ soundEnabled: next });
        return;
    }
    if (target.closest('#toggle-desktop-btn')) {
        let next = !state.settings.desktopNotifications;
        if (next && typeof Notification !== 'undefined' && Notification.permission === 'default') {
            const perm = await Notification.requestPermission();
            if (perm !== 'granted') {
                next = false;
                showToast(t('settings.desktopDenied'));
            }
        } else if (next && typeof Notification !== 'undefined' && Notification.permission === 'denied') {
            next = false;
            showToast(t('settings.desktopDenied'));
        }
        await updateOwnerSetting({ desktopNotifications: next });
        return;
    }

    const runCmd = target.closest('[data-run-cmd]');
    if (runCmd) {
        closeDialogModal('cmdDialog');
        const cmd = getCommands().find((c) => c.id === runCmd.dataset.runCmd);
        if (cmd) cmd.run();
        return;
    }

    // Administration console interactions
    if (target.closest('#adminMobileNavBtn')) {
        state.adminMobileDrawerOpen = !state.adminMobileDrawerOpen;
        applyWorkspaceViewUi();
        return;
    }
    if (target.closest('#adminCloseNavBtn') || target.closest('#adminSideShade')) {
        state.adminMobileDrawerOpen = false;
        applyWorkspaceViewUi();
        return;
    }
    if (target.closest('#admin-refresh-btn')) {
        await loadAdminData();
        return;
    }
    const adminTabBtn = target.closest('[data-admin-tab]');
    if (adminTabBtn) {
        state.adminMobileDrawerOpen = false;
        await setView('admin', { tab: adminTabBtn.dataset.adminTab });
        return;
    }
    if (target.closest('#admin-logs-reset-btn')) {
        state.adminData = {
            ...state.adminData,
            logsFilter: { channel: 'all', severity: 'all', q: '', page: 1, auditPage: 1 },
        };
        await refreshAdminLogs();
        return;
    }
    const logsPageBtn = target.closest('[data-logs-page]');
    if (logsPageBtn) {
        state.adminData = {
            ...state.adminData,
            logsFilter: { ...(state.adminData?.logsFilter || {}), page: Math.max(1, Number(logsPageBtn.dataset.logsPage || 1)) },
        };
        await refreshAdminLogs();
        return;
    }
    const auditPageBtn = target.closest('[data-audit-page]');
    if (auditPageBtn) {
        state.adminData = {
            ...state.adminData,
            logsFilter: { ...(state.adminData?.logsFilter || {}), auditPage: Math.max(1, Number(auditPageBtn.dataset.auditPage || 1)) },
        };
        await refreshAdminLogs();
        return;
    }
    const quotaPresetBtn = target.closest('[data-quota-preset-gib]');
    if (quotaPresetBtn) {
        const valInput = document.getElementById('admin-quota-val');
        const unitSelect = document.getElementById('admin-quota-unit');
        if (valInput) valInput.value = quotaPresetBtn.dataset.quotaPresetGib;
        if (unitSelect) unitSelect.value = 'gib';
        document.querySelectorAll('[data-quota-preset-gib]').forEach((b) => b.classList.toggle('is-active', b === quotaPresetBtn));
        return;
    }
    if (target.closest('#admin-recalc-storage-btn')) {
        try {
            const res = await api.adminRecalculateStorage();
            state.adminData = { ...state.adminData, storage: res.storage, policy: res.policy || state.adminData.policy, error: null };
            showToast(t('admin.storage.recalculatedToast'));
            applyWorkspaceViewUi();
            await refreshAll({ isPoll: true });
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    if (target.closest('#admin-backup-test-remote-btn')) {
        try {
            await api.adminTestRemoteBackup();
            showToast(t('admin.backups.queuedToast'));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    if (target.closest('#admin-backup-run-essential-btn')) {
        try {
            await api.adminRunBackup('essential');
            showToast(t('admin.backups.queuedToast'));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    if (target.closest('#admin-backup-run-full-btn')) {
        try {
            await api.adminRunBackup('full');
            showToast(t('admin.backups.queuedToast'));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    if (target.closest('#admin-backup-retention-dry-run-btn')) {
        try {
            const res = await api.adminRetentionDryRun();
            state.adminData = { ...state.adminData, retentionDryRun: res.retentionDryRun || null };
            applyWorkspaceViewUi();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    if (target.closest('#admin-retention-dry-run-close')) {
        state.adminData = { ...state.adminData, retentionDryRun: null };
        applyWorkspaceViewUi();
        return;
    }
    const bkVerifyBtn = target.closest('[data-backup-verify]');
    if (bkVerifyBtn) {
        try {
            await api.adminVerifyBackup(Number(bkVerifyBtn.dataset.backupVerify));
            showToast(t('admin.backups.queuedToast'));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    const bkRetryBtn = target.closest('[data-backup-retry]');
    if (bkRetryBtn) {
        try {
            await api.adminRetryBackupUpload(Number(bkRetryBtn.dataset.backupRetry));
            showToast(t('admin.backups.queuedToast'));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    const bkPreviewBtn = target.closest('[data-backup-preview]');
    if (bkPreviewBtn) {
        const id = Number(bkPreviewBtn.dataset.backupPreview);
        try {
            const preview = await api.adminPreviewBackup(id);
            openBackupRestoreModal(id, preview);
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    if (target.closest('#backup-dry-run-btn')) {
        const id = state.adminData.backupRestoreModalId;
        const pw = document.getElementById('backup-restore-pw')?.value || '';
        if (!id) return;
        try {
            await api.adminRestoreBackup(id, { dryRun: true, password: pw });
            closeDialogModal('backupRestoreDialog');
            showToast(t('admin.backups.queuedToast'));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    if (target.closest('#backup-apply-restore-btn')) {
        const id = state.adminData.backupRestoreModalId;
        const pw = document.getElementById('backup-restore-pw')?.value || '';
        const confirmText = document.getElementById('backup-restore-confirm-text')?.value || '';
        const allowIncomplete = Boolean(document.getElementById('backup-allow-incomplete')?.checked);
        if (!id) return;
        try {
            await api.adminRestoreBackup(id, { dryRun: false, password: pw, confirmText, allowIncomplete });
            closeDialogModal('backupRestoreDialog');
            showToast(t('admin.backups.queuedToast'));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    if (target.closest('#admin-spam-rescan-btn')) {
        try {
            const res = await api.adminRescanSpam();
            showToast(t('admin.antispam.rescanDone', res.rescan || {}));
            await refreshAll({ isPoll: true });
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    const delListBtn = target.closest('[data-delete-spam-list]');
    if (delListBtn) {
        try {
            await api.adminDeleteSpamListEntry(Number(delListBtn.dataset.deleteSpamList));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    const toggleRuleBtn = target.closest('[data-toggle-spam-rule]');
    if (toggleRuleBtn) {
        try {
            await api.adminToggleSpamRule(Number(toggleRuleBtn.dataset.toggleSpamRule), toggleRuleBtn.dataset.nextEnabled === '1');
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    const delRuleBtn = target.closest('[data-delete-spam-rule]');
    if (delRuleBtn) {
        try {
            await api.adminDeleteSpamRule(Number(delRuleBtn.dataset.deleteSpamRule));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
    }
});

document.addEventListener('input', (e) => {
    if (!state.authenticated) return;
    if (e.target.id === 'addressSearchInput') {
        state.addressViewSearch = e.target.value;
        renderAddressesView(document.getElementById('addressesSection'), state);
    }
});

document.addEventListener('change', async (e) => {
    if (!state.authenticated) return;
    const target = e.target;

    if (target.id === 'settingsDefaultTtl') {
        await updateOwnerSetting({ defaultTtl: target.value });
        return;
    }
    if (target.id === 'settingsUiScale') {
        await updateOwnerSetting({ uiScale: target.value });
        return;
    }
    if (target.id === 'addressCollectionSelect') {
        state.addressViewCollectionFilter = target.value;
        renderAddressesView(document.getElementById('addressesSection'), state);
        return;
    }
    if (target.id === 'addressDomainSelect') {
        state.addressViewDomainFilter = target.value || 'all';
        renderAddressesView(document.getElementById('addressesSection'), state);
        return;
    }
    if (target.id === 'addressStatusSelect') {
        state.addressViewStatusFilter = target.value;
        renderAddressesView(document.getElementById('addressesSection'), state);
        return;
    }
    if (target.matches('[data-move-address-collection]')) {
        const addressId = Number(target.dataset.moveAddressCollection);
        const val = target.value;
        const nextColId = val === 'none' ? null : Number(val);
        await moveAddressToCollectionWithUndo(addressId, nextColId, { enableUndo: true });
    }
});

document.addEventListener('toggle', (e) => {
    if (e.target.id === 'readerSecurityDetails') {
        state.showTechDetails = Boolean(e.target.open);
    }
}, true);

document.addEventListener('submit', async (e) => {
    if (e.target.id === 'admin-storage-form') {
        e.preventDefault();
        const rawVal = Number(document.getElementById('admin-quota-val')?.value || 0);
        const unit = document.getElementById('admin-quota-unit')?.value || 'gib';
        const multiplier = unit === 'gib' ? 1024 * 1024 * 1024 : 1024 * 1024;
        const quotaBytes = Math.round(rawVal * multiplier);
        const warningThresholdPercent = Number(document.getElementById('admin-warn-pct')?.value || 80);
        const criticalThresholdPercent = Number(document.getElementById('admin-crit-pct')?.value || 95);
        const diskReserveBytes = Math.round(Number(document.getElementById('admin-disk-reserve')?.value || 0) * 1024 * 1024);
        const defaultUserQuotaBytes = Math.max(0, Math.round(Number(document.getElementById('admin-default-user-quota')?.value || 0) * 1024 * 1024));

        try {
            const res = await api.adminUpdateStoragePolicy({
                quotaBytes,
                warningThresholdPercent,
                criticalThresholdPercent,
                diskReserveBytes,
                defaultUserQuotaBytes,
            });
            state.adminData = {
                ...state.adminData,
                error: null,
                policy: res.policy,
                storage: res.storage,
                overview: state.adminData.overview ? { ...state.adminData.overview, policy: res.policy, storage: res.storage } : null,
            };
            showToast(t('admin.saved'));
            applyWorkspaceViewUi();
            await refreshAll({ isPoll: true });
        } catch (err) {
            state.adminData = { ...state.adminData, error: translateApiError(err) };
            applyWorkspaceViewUi();
            showToast(translateApiError(err));
        }
        return;
    }

    if (e.target.id === 'admin-mail-form') {
        e.preventDefault();
        const maxMessageBytes = Math.round(Number(document.getElementById('admin-mail-max-msg')?.value || 10240) * 1024);
        const maxAttachmentBytes = Math.round(Number(document.getElementById('admin-mail-max-att')?.value || 2048) * 1024);
        const maxAttachmentsPerMessage = Number(document.getElementById('admin-mail-max-count')?.value || 20);
        const maxMimeParts = Number(document.getElementById('admin-mail-max-parts')?.value || 100);
        const maxMimeDepth = Number(document.getElementById('admin-mail-max-depth')?.value || 12);
        const storeRawEml = Boolean(document.getElementById('admin-mail-store-eml')?.checked);
        const attachmentMode = document.getElementById('admin-mail-att-mode')?.value || 'allow_safe';
        const allowedExtensions = document.getElementById('admin-mail-allowed-ext')?.value || '';
        const deniedExtensions = document.getElementById('admin-mail-denied-ext')?.value || '';
        const maxMessagesPerHourPerRecipient = Number(document.getElementById('admin-mail-rate-rcpt')?.value || 0);
        const maxMessagesPerHourPerSender = Number(document.getElementById('admin-mail-rate-sender')?.value || 0);
        const rateLimitAction = document.getElementById('admin-mail-rate-action')?.value || 'quarantine';

        try {
            const res = await api.adminUpdateMailPolicy({
                maxMessageBytes,
                maxAttachmentBytes,
                maxAttachmentsPerMessage,
                maxMimeParts,
                maxMimeDepth,
                storeRawEml,
                attachmentMode,
                allowedExtensions,
                deniedExtensions,
                maxMessagesPerHourPerRecipient,
                maxMessagesPerHourPerSender,
                rateLimitAction,
            });
            state.adminData = {
                ...state.adminData,
                error: null,
                policy: res.policy,
                storage: res.storage,
                overview: state.adminData.overview ? { ...state.adminData.overview, policy: res.policy } : null,
            };
            showToast(t('admin.saved'));
            applyWorkspaceViewUi();
        } catch (err) {
            state.adminData = { ...state.adminData, error: translateApiError(err) };
            applyWorkspaceViewUi();
            showToast(translateApiError(err));
        }
        return;
    }

    if (e.target.id === 'admin-backups-form') {
        e.preventDefault();
        const readIntField = (id, fallback) => {
            const raw = document.getElementById(id)?.value;
            return raw === '' || raw === undefined || raw === null ? fallback : Number(raw);
        };
        try {
            const res = await api.adminUpdateBackupsPolicy({
                scheduleEnabled: Boolean(document.getElementById('admin-bk-sched-enabled')?.checked),
                timezone: document.getElementById('admin-bk-tz')?.value.trim() || 'UTC',
                dailyHour: parseInt(document.getElementById('admin-bk-daily-hour')?.value ?? '3', 10),
                dailyMode: document.getElementById('admin-bk-daily-mode')?.value || 'essential',
                weeklyDay: parseInt(document.getElementById('admin-bk-weekly-day')?.value ?? '0', 10),
                weeklyMode: document.getElementById('admin-bk-weekly-mode')?.value || 'full',
                localEnabled: Boolean(document.getElementById('admin-bk-local-enabled')?.checked),
                localKeepDaily: readIntField('admin-bk-local-daily', 7),
                localKeepWeekly: readIntField('admin-bk-local-weekly', 4),
                localKeepManualFull: readIntField('admin-bk-local-manual-full', 3),
                localKeepManualEssential: readIntField('admin-bk-local-manual-essential', 1),
                remoteEnabled: Boolean(document.getElementById('admin-bk-remote-enabled')?.checked),
                remoteKeepDaily: readIntField('admin-bk-remote-daily', 30),
                remoteKeepWeekly: readIntField('admin-bk-remote-weekly', 12),
                remoteKeepManualFull: readIntField('admin-bk-remote-manual-full', 10),
                remoteKeepManualEssential: readIntField('admin-bk-remote-manual-essential', 3),
                uploadRetries: readIntField('admin-bk-retries', 3),
                verifyAfterUpload: Boolean(document.getElementById('admin-bk-verify-upload')?.checked),
            });
            state.adminData = { ...state.adminData, error: null, policy: res.policy, storage: res.storage };
            showToast(t('admin.saved'));
            applyWorkspaceViewUi();
        } catch (err) {
            state.adminData = { ...state.adminData, error: translateApiError(err) };
            applyWorkspaceViewUi();
            showToast(translateApiError(err));
        }
        return;
    }

    if (e.target.id === 'admin-spam-form') {
        e.preventDefault();
        try {
            const res = await api.adminUpdateSpamPolicy({
                enabled: Boolean(document.getElementById('admin-spam-enabled')?.checked),
                preserveOtpQuarantine: Boolean(document.getElementById('admin-spam-preserve-otp')?.checked),
                quarantineThreshold: Number(document.getElementById('admin-spam-qthresh')?.value || 5),
                rejectThreshold: Number(document.getElementById('admin-spam-rthresh')?.value || 15),
                rspamdEnabled: Boolean(document.getElementById('admin-spam-rspamd-enabled')?.checked),
                optInSmtpReject: Boolean(document.getElementById('admin-spam-optin-reject')?.checked),
            });
            state.adminData = { ...state.adminData, error: null, policy: res.policy };
            showToast(t('admin.saved'));
            applyWorkspaceViewUi();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    if (e.target.id === 'admin-spam-list-form') {
        e.preventDefault();
        try {
            await api.adminAddSpamListEntry({
                listType: document.getElementById('spam-list-type')?.value || 'allow',
                entryType: document.getElementById('spam-entry-type')?.value || 'domain',
                pattern: document.getElementById('spam-list-pattern')?.value.trim() || '',
                scopeField: document.getElementById('spam-list-scope')?.value || 'both',
                includeSubdomains: Boolean(document.getElementById('spam-list-subdomains')?.checked),
            });
            showToast(t('admin.saved'));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    if (e.target.id === 'admin-spam-rule-form') {
        e.preventDefault();
        try {
            await api.adminCreateSpamRule({
                name: document.getElementById('spam-rule-name')?.value.trim() || '',
                priority: Number(document.getElementById('spam-rule-prio')?.value || 100),
                targetField: document.getElementById('spam-rule-field')?.value || 'subject',
                matchMode: document.getElementById('spam-rule-mode')?.value || 'contains',
                pattern: document.getElementById('spam-rule-pattern')?.value.trim() || '',
                action: document.getElementById('spam-rule-action')?.value || 'quarantine',
            });
            showToast(t('admin.saved'));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    if (e.target.id === 'admin-spam-test-form') {
        e.preventDefault();
        try {
            const res = await api.adminTestSpamRules({
                envelopeSender: document.getElementById('spam-test-env')?.value || '',
                fromAddress: document.getElementById('spam-test-from')?.value || '',
                subject: document.getElementById('spam-test-subj')?.value || '',
                bodyText: document.getElementById('spam-test-body')?.value || '',
            });
            state.adminData.spamTestResult = res.result || null;
            applyWorkspaceViewUi();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    if (e.target.id === 'admin-retention-form') {
        e.preventDefault();
        const enabledTtlPresets = Array.from(document.querySelectorAll('.ret-ttl-checkbox:checked')).map((el) => el.value);
        try {
            const res = await api.adminUpdateRetentionPolicy({
                defaultTtlPreset: document.getElementById('ret-default-ttl')?.value || '24h',
                enabledTtlPresets,
                allowRandomAddresses: Boolean(document.getElementById('ret-allow-random')?.checked),
                randomLocalPartLength: Number(document.getElementById('ret-rand-len')?.value || 10),
                maxActiveAddresses: Number(document.getElementById('ret-max-active')?.value || 0),
                extraReservedLocalParts: document.getElementById('ret-extra-reserved')?.value || '',
                expiredMessageRetentionDays: Number(document.getElementById('ret-exp-days')?.value || 0),
                deletedAddressArchiveDays: Number(document.getElementById('ret-del-days')?.value || 0),
                spamRetentionDays: Number(document.getElementById('ret-spam-days')?.value || 14),
            });
            state.adminData = { ...state.adminData, error: null, policy: res.policy };
            state.allowRandomAddressGeneration = res.policy?.retention?.allowRandomAddresses !== false;
            state.enabledTtlPresets = res.policy?.retention?.enabledTtlPresets || state.enabledTtlPresets;
            renderAddressBar(state);
            showToast(t('admin.saved'));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    if (e.target.id === 'admin-cleanup-run-form') {
        e.preventDefault();
        const pw = document.getElementById('admin-cleanup-pw')?.value || '';
        try {
            const res = await api.adminRunCleanupNow(pw);
            const r = res.report || {};
            showToast(t('admin.retention.cleanupDone', {
                deleted: r.deletedMessages || 0,
                spam: r.deletedSpamMessages || 0,
                files: r.deletedFiles || 0,
                orphans: r.purgedOrphans || 0,
            }));
            await loadAdminData();
            await refreshAll({ isPoll: true });
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    if (e.target.id === 'admin-logs-filter-form') {
        e.preventDefault();
        state.adminData = {
            ...state.adminData,
            logsFilter: {
                ...(state.adminData?.logsFilter || {}),
                channel: document.getElementById('logs-channel')?.value || 'all',
                severity: document.getElementById('logs-severity')?.value || 'all',
                q: (document.getElementById('logs-search')?.value || '').trim(),
                page: 1,
            },
        };
        await refreshAdminLogs();
        return;
    }

    if (e.target.id === 'admin-revoke-sessions-form') {
        e.preventDefault();
        const pwInput = document.getElementById('admin-revoke-sessions-pw');
        const pw = pwInput?.value || '';
        try {
            const res = await api.adminRevokeOtherSessions(pw);
            if (res.csrfToken) setCsrfToken(res.csrfToken);
            if (pwInput) pwInput.value = '';
            showToast(t('admin.logs.revokedToast'));
            await refreshAdminLogs();
        } catch (err) {
            showToast(translateApiError(err));
        }
    }
});

function openBackupRestoreModal(backupId, preview) {
    state.adminData.backupRestoreModalId = backupId;
    state.adminData.backupPreview = preview;
    const body = document.getElementById('backupRestoreModalBody');
    if (!body) return;
    const c = preview.counts || {};
    const complete = preview.completenessVerified !== false;
    const warnings = preview.warnings || [];
    const integrityStatus = String(
        preview.integrityCheckStatus || (preview.bytesIntegrityVerified ? 'passed' : 'pending')
    );
    const integrityBadgeClass = integrityStatus === 'passed' ? 'is-ok' : integrityStatus === 'failed' ? 'is-danger' : 'is-muted';
    const integrityBadgeText = integrityStatus === 'passed'
        ? t('admin.backups.integrityPassed')
        : integrityStatus === 'failed'
            ? t('admin.backups.integrityFailed')
            : t('admin.backups.integrityPending');

    body.innerHTML = `
        <div class="admin-form">
            <div class="reader-notice is-warning">${escapeHtml(t('admin.backups.requiresMaintenanceNotice'))}</div>
            ${
                integrityStatus === 'failed' && preview.integrityError
                    ? `<div class="reader-notice is-warning">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(preview.integrityError)}</span></div>`
                    : ''
            }
            ${
                !complete && warnings.length > 0
                    ? `<div class="reader-notice is-warning">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(warnings.join(' '))}</span></div>`
                    : ''
            }
            <div class="admin-kv-list">
                <div class="admin-kv-row"><span>UID</span><strong class="meta-mono">${escapeHtml(preview.backupUid)}</strong></div>
                <div class="admin-kv-row"><span>Mode</span><strong>${escapeHtml(preview.mode)}</strong></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('admin.backups.bytesVerifiedLabel'))}</span><span class="admin-badge ${integrityBadgeClass}">${escapeHtml(integrityBadgeText)}</span></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('admin.backups.completenessLabel'))}</span><span class="admin-badge ${complete ? 'is-ok' : 'is-danger'}">${escapeHtml(complete ? t('admin.backups.completenessComplete') : t('admin.backups.completenessIncomplete'))}</span></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('admin.backups.restoreDrillLabel'))}</span><span class="field-hint">${escapeHtml(t('admin.backups.restoreDrillNotRun'))}</span></div>
                <div class="admin-kv-row"><span>SHA-256</span><span class="meta-mono" style="word-break:break-all;">${escapeHtml(preview.archiveSha256 || '—')}</span></div>
                <div class="admin-kv-row"><span>Contents</span><span>${Number(c.collections || 0)} col · ${Number(c.addresses || 0)} addr · ${Number(c.messages || 0)} msg · ${Number(c.attachments || 0)} att</span></div>
            </div>
            <pre class="raw-headers-box" style="margin:0;">${escapeHtml(preview.cliCommand || '')}</pre>
            ${
                !complete
                    ? `<label class="admin-checkbox-row"><input type="checkbox" id="backup-allow-incomplete"><span>${escapeHtml(t('admin.backups.allowIncompleteConfirm'))}</span></label>`
                    : ''
            }
            <div class="form-field">
                <label class="form-label" for="backup-restore-pw">${escapeHtml(t('admin.backups.reauthPasswordLabel'))}</label>
                <input type="password" id="backup-restore-pw" class="text-input" autocomplete="current-password" required>
            </div>
            <div class="form-field">
                <label class="form-label" for="backup-restore-confirm-text">${escapeHtml(t('admin.backups.confirmTextLabel'))}</label>
                <input type="text" id="backup-restore-confirm-text" class="text-input" placeholder="RESTORE" autocomplete="off">
            </div>
            <div class="admin-form-actions">
                <button type="button" class="btn btn-secondary" id="backup-dry-run-btn">${escapeHtml(t('admin.backups.dryRunBtn'))}</button>
                <button type="button" class="btn btn-danger" id="backup-apply-restore-btn">${escapeHtml(t('admin.backups.applyRestoreBtn'))}</button>
            </div>
        </div>
    `;
    showDialogModal('backupRestoreDialog');
}

window.addEventListener('hashchange', async () => {
    if (!state.authenticated) return;
    const h = window.location.hash || '';
    const pairCode = parsePairCodeFromHash(h);
    if (pairCode !== null) {
        await setView('settings', { tab: 'integration', updateHash: false });
        await openPairConsentModal(pairCode);
        return;
    }
    const openMsgId = parseOpenMsgIdFromHash(h);
    if (openMsgId !== null) {
        history.replaceState(null, '', window.location.pathname + window.location.search);
        await setView('mail', { updateHash: false });
        await openMessage(openMsgId, { markRead: true, pushMobileHistory: true });
        return;
    }
    if (h.startsWith('#settings')) {
        const sTab = parseSettingsTabFromHash(h) || 'general';
        const canonicalHash = `#settings/${sTab}`;
        if (h !== canonicalHash) {
            history.replaceState(null, '', window.location.pathname + window.location.search + canonicalHash);
        }
        await setView('settings', { tab: sTab, updateHash: false });
        return;
    }
    if (h === '#addresses') {
        await setView('addresses', { updateHash: false });
        return;
    }
    if (h.startsWith('#admin')) {
        if (state.role !== 'owner') {
            history.replaceState(null, '', window.location.pathname + window.location.search);
            await setView('mail', { updateHash: false });
            showToast(t('errors.ADMIN_REQUIRED'));
            return;
        }
        const seg = h.replace(/^#admin\/?/, '').split('/')[0] || 'overview';
        await setView('admin', {
            tab: ADMIN_TABS.some((x) => x.id === seg) ? seg : 'overview',
            updateHash: false,
        });
    } else if (state.view === 'admin' || state.view === 'settings' || state.view === 'addresses') {
        await setView('mail', { updateHash: false });
    }
});

window.addEventListener('popstate', () => {
    if (!state.authenticated) return;
    if (isNarrowReaderViewport() && state.selectedMessageId !== null) {
        closeReader();
    }
});

document.addEventListener('keydown', (e) => {
    if (!state.authenticated) return;

    const tag = document.activeElement?.tagName;
    const isTyping = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT';

    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        closeAllPopovers();
        if (state.view === 'mail' && document.getElementById('searchInput')) {
            document.getElementById('searchInput').focus();
        } else {
            openCommandPalette();
        }
        return;
    }

    if (e.key === 'Escape') {
        if (cancelActiveSidebarDrag()) {
            e.preventDefault();
            return;
        }
        const hadPopover = ['pop', 'reader-view-popover', 'reader-more-popover', 'mobileNavPopover'].some(
            (id) => !document.getElementById(id)?.hidden
        );
        closeAllPopovers(hadPopover);
        if (hadPopover) return;

        if (isDrawerViewport() && mobileDrawerOpen) {
            setSidebarOpen(false, { restoreFocus: true });
            return;
        }
        if (state.view === 'admin' && state.adminMobileDrawerOpen) {
            state.adminMobileDrawerOpen = false;
            applyWorkspaceViewUi();
            document.getElementById('adminMobileNavBtn')?.focus();
            e.preventDefault();
            return;
        }
        if (state.view === 'settings' && state.settingsMobileDrawerOpen) {
            state.settingsMobileDrawerOpen = false;
            applyWorkspaceViewUi();
            document.getElementById('settingsMobileNavBtn')?.focus();
            e.preventDefault();
            return;
        }

        if (document.querySelector('dialog[open]')) {
            return; // native dialog Esc handles closing safely
        }

        if (state.selectedMessageId !== null) {
            closeReader();
            return;
        }
        if (isTyping) document.activeElement.blur();
        return;
    }

    const openMenu = ['pop', 'reader-view-popover', 'reader-more-popover', 'mobileNavPopover']
        .map((id) => document.getElementById(id))
        .find((el) => el && !el.hidden);
    if (openMenu && ['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(e.key)) {
        const items = Array.from(openMenu.querySelectorAll('[role="menuitem"], [role="menuitemradio"], [role="menuitemcheckbox"]'));
        if (items.length > 0) {
            e.preventDefault();
            const cur = items.indexOf(document.activeElement);
            let nextIdx = 0;
            if (e.key === 'ArrowDown') nextIdx = cur >= 0 ? (cur + 1) % items.length : 0;
            else if (e.key === 'ArrowUp') nextIdx = cur >= 0 ? (cur - 1 + items.length) % items.length : items.length - 1;
            else if (e.key === 'End') nextIdx = items.length - 1;
            items[nextIdx]?.focus();
            return;
        }
    }

    const cmdDlg = document.getElementById('cmdDialog');
    if (cmdDlg && cmdDlg.open) {
        const q = (document.getElementById('cmdInput')?.value || '').trim().toLowerCase();
        const list = getCommands().filter((c) => !q || c.label.toLowerCase().includes(q));
        if (e.key === 'ArrowDown' && list.length > 0) {
            e.preventDefault();
            state.uiRefs.cmdSelectedIndex = (state.uiRefs.cmdSelectedIndex + 1) % list.length;
            renderCommands();
        } else if (e.key === 'ArrowUp' && list.length > 0) {
            e.preventDefault();
            state.uiRefs.cmdSelectedIndex = (state.uiRefs.cmdSelectedIndex - 1 + list.length) % list.length;
            renderCommands();
        } else if (e.key === 'Enter' && list[state.uiRefs.cmdSelectedIndex]) {
            e.preventDefault();
            closeDialogModal('cmdDialog');
            list[state.uiRefs.cmdSelectedIndex].run();
        }
        return;
    }

    if (isTyping) return;

    if (e.key === '/') {
        e.preventDefault();
        document.getElementById('searchInput')?.focus();
    } else if (e.key.toLowerCase() === 'n') {
        e.preventDefault();
        handleQuickRandomCreate();
    } else if (e.key.toLowerCase() === 'c') {
        const addr = state.addresses.find((a) => a.id === state.activeAddressId);
        if (addr) {
            e.preventDefault();
            copyToClipboard(addr.fullAddress, t('addresses.addressCopied'));
        }
    } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        const items = state.messagesResult.items;
        if (items.length === 0) return;
        e.preventDefault();
        const curIdx = items.findIndex((m) => m.id === state.selectedMessageId);
        const nextIdx = e.key === 'ArrowDown' ? Math.min(items.length - 1, curIdx + 1) : Math.max(0, curIdx - 1);
        openMessage(items[nextIdx].id, { markRead: true, pushMobileHistory: false });
    } else if (e.key === 'Enter' && document.activeElement?.dataset?.selectMessage) {
        e.preventDefault();
        openMessage(Number(document.activeElement.dataset.selectMessage), { markRead: true, pushMobileHistory: true });
    }
});

let activeSidebarDrag = null;

function cancelActiveSidebarDrag() {
    if (!activeSidebarDrag) return false;
    const prev = activeSidebarDrag;
    activeSidebarDrag = null;
    if (prev.hoverExpandTimer) clearTimeout(prev.hoverExpandTimer);
    if (prev.scrollRaf) cancelAnimationFrame(prev.scrollRaf);
    window.removeEventListener('pointermove', prev.onMove);
    window.removeEventListener('pointerup', prev.onUp);
    window.removeEventListener('pointercancel', prev.onCancel);
    const previewEl = document.getElementById('dndDragPreview');
    if (previewEl) {
        previewEl.hidden = true;
        previewEl.textContent = '';
    }
    document.querySelectorAll('.folder-group.is-drop-target').forEach((el) => el.classList.remove('is-drop-target'));
    if (state.dndState) {
        const wasActive = Boolean(prev.active);
        state.dndState.draggingAddressId = null;
        state.dndState.dropTargetCollectionKey = null;
        if (wasActive && state.authenticated) {
            renderSidebar(state);
        }
    }
    return prev.active;
}

function bindSidebarDragAndDrop() {
    document.addEventListener('pointerdown', (e) => {
        if (e.button !== 0 || !state.authenticated) return;
        const handleBtn = e.target.closest('[data-drag-address]');
        if (!handleBtn) return;

        const addressId = Number(handleBtn.dataset.dragAddress);
        const addr = state.addresses.find((a) => Number(a.id) === addressId);
        if (!addr || addr.status === 'deleted') return;

        cancelActiveSidebarDrag();
        e.preventDefault();

        const dragCtx = {
            active: false,
            pointerId: e.pointerId,
            addressId,
            fullAddress: addr.fullAddress,
            sourceColKey: addr.collectionId === null || addr.collectionId === undefined ? 'uncategorized' : String(addr.collectionId),
            startX: e.clientX,
            startY: e.clientY,
            lastY: e.clientY,
            targetColKey: null,
            hoverExpandColKey: null,
            hoverExpandTimer: null,
            scrollRaf: null,
            onMove: null,
            onUp: null,
            onCancel: null,
        };

        const runEdgeAutoScroll = () => {
            if (!activeSidebarDrag || activeSidebarDrag !== dragCtx || !dragCtx.active) return;
            const sideTree = document.getElementById('sideTree');
            if (sideTree) {
                const rect = sideTree.getBoundingClientRect();
                const edgeZone = 34;
                if (dragCtx.lastY >= rect.top - 12 && dragCtx.lastY <= rect.bottom + 12) {
                    if (dragCtx.lastY < rect.top + edgeZone) {
                        sideTree.scrollTop -= 6;
                    } else if (dragCtx.lastY > rect.bottom - edgeZone) {
                        sideTree.scrollTop += 6;
                    }
                }
            }
            dragCtx.scrollRaf = requestAnimationFrame(runEdgeAutoScroll);
        };

        dragCtx.onMove = (ev) => {
            if (ev.pointerId !== dragCtx.pointerId) return;
            dragCtx.lastY = ev.clientY;

            if (!dragCtx.active) {
                const dist = Math.hypot(ev.clientX - dragCtx.startX, ev.clientY - dragCtx.startY);
                if (dist < 5) return;
                dragCtx.active = true;
                closeAllPopovers();
                if (!state.dndState) state.dndState = { draggingAddressId: null, dropTargetCollectionKey: null, moveSeqByAddress: {} };
                state.dndState.draggingAddressId = dragCtx.addressId;
                renderSidebar(state);
                const previewEl = document.getElementById('dndDragPreview');
                if (previewEl) {
                    previewEl.textContent = dragCtx.fullAddress;
                    previewEl.hidden = false;
                }
                dragCtx.scrollRaf = requestAnimationFrame(runEdgeAutoScroll);
            }

            const previewEl = document.getElementById('dndDragPreview');
            if (previewEl && !previewEl.hidden) {
                previewEl.style.transform = `translate3d(${Math.round(ev.clientX + 12)}px, ${Math.round(ev.clientY + 12)}px, 0)`;
            }

            const under = document.elementFromPoint(ev.clientX, ev.clientY);
            const dropGroup = under?.closest('.folder-group[data-drop-collection]');
            const nextKey = dropGroup ? String(dropGroup.dataset.dropCollection) : null;

            if (nextKey !== dragCtx.targetColKey) {
                dragCtx.targetColKey = nextKey;
                if (state.dndState) state.dndState.dropTargetCollectionKey = nextKey;
                document.querySelectorAll('.folder-group.is-drop-target').forEach((el) => el.classList.remove('is-drop-target'));
                if (dropGroup) dropGroup.classList.add('is-drop-target');

                if (dragCtx.hoverExpandTimer) {
                    clearTimeout(dragCtx.hoverExpandTimer);
                    dragCtx.hoverExpandTimer = null;
                }
                dragCtx.hoverExpandColKey = null;

                if (nextKey && !state.expandedCollectionKeys.has(nextKey)) {
                    dragCtx.hoverExpandColKey = nextKey;
                    dragCtx.hoverExpandTimer = setTimeout(() => {
                        if (!activeSidebarDrag || activeSidebarDrag !== dragCtx || dragCtx.targetColKey !== nextKey) return;
                        state.expandedCollectionKeys.add(nextKey);
                        renderSidebar(state);
                        const reFound = document.querySelector(`.folder-group[data-drop-collection="${CSS.escape(nextKey)}"]`);
                        if (reFound) reFound.classList.add('is-drop-target');
                    }, 450);
                }
            }
        };

        dragCtx.onUp = async (ev) => {
            if (ev.pointerId !== dragCtx.pointerId) return;
            const wasActive = dragCtx.active;
            const dropKey = dragCtx.targetColKey;
            const srcKey = dragCtx.sourceColKey;
            const addrId = dragCtx.addressId;
            cancelActiveSidebarDrag();
            if (!wasActive || !dropKey || dropKey === srcKey) return;
            const targetColId = dropKey === 'uncategorized' ? null : Number(dropKey);
            await moveAddressToCollectionWithUndo(addrId, targetColId, { enableUndo: true });
        };

        dragCtx.onCancel = (ev) => {
            if (ev.pointerId !== dragCtx.pointerId) return;
            cancelActiveSidebarDrag();
        };

        activeSidebarDrag = dragCtx;
        window.addEventListener('pointermove', dragCtx.onMove);
        window.addEventListener('pointerup', dragCtx.onUp);
        window.addEventListener('pointercancel', dragCtx.onCancel);
    });
}

function syncFieldAriaValidity(inputEl, forceCheck = false) {
    if (!inputEl || !inputEl.dataset || !inputEl.dataset.error) return true;
    const errorId = inputEl.dataset.error;
    const baseDesc = (inputEl.dataset.baseDescribedby ?? inputEl.getAttribute('aria-describedby') ?? '').trim();
    if (!inputEl.dataset.baseDescribedby) inputEl.dataset.baseDescribedby = baseDesc;
    if (!forceCheck && !inputEl.dataset.interacted) return true;
    inputEl.dataset.interacted = '1';

    const valid = inputEl.checkValidity();
    if (valid) {
        inputEl.removeAttribute('aria-invalid');
        if (baseDesc) inputEl.setAttribute('aria-describedby', baseDesc);
        else inputEl.removeAttribute('aria-describedby');
    } else {
        inputEl.setAttribute('aria-invalid', 'true');
        const nextDesc = [baseDesc, errorId].filter(Boolean).join(' ');
        if (nextDesc) inputEl.setAttribute('aria-describedby', nextDesc);
    }
    return valid;
}

function validateFormControlsAfterSubmit(formEl) {
    let firstInvalid = null;
    formEl.querySelectorAll('input, select, textarea').forEach((el) => {
        if (el.disabled || el.readOnly) return;
        const ok = syncFieldAriaValidity(el, true);
        if (!ok && !firstInvalid) firstInvalid = el;
    });
    if (firstInvalid) firstInvalid.focus();
    return firstInvalid === null;
}

function showInlineModalError(elId, message) {
    const el = document.getElementById(elId);
    if (!el) return;
    if (message) {
        el.textContent = message;
        el.hidden = false;
    } else {
        el.textContent = '';
        el.hidden = true;
    }
}

function findAdminUserById(userId) {
    const list = state.adminData?.users?.users;
    return Array.isArray(list) ? list.find((u) => Number(u.id) === Number(userId)) || null : null;
}

function findAdminDomainById(domainId) {
    const list = state.adminData?.domains?.domains;
    return Array.isArray(list) ? list.find((d) => Number(d.id) === Number(domainId)) || null : null;
}

function openUserModal(userId = null) {
    const user = userId !== null ? findAdminUserById(userId) : null;
    const titleEl = document.getElementById('userModalTitle');
    const bodyEl = document.getElementById('userModalBody');
    if (!bodyEl) return;
    if (titleEl) titleEl.textContent = user ? t('admin.users.editTitle') : t('admin.users.createTitle');
    bodyEl.innerHTML = renderUserModalHtml(user, state.adminData?.domains, state.adminData?.policy);

    const activeOwnersCount = (state.adminData?.users?.users || []).filter((u) => u.role === 'owner' && u.status === 'active').length;
    const isSelf = user && Number(user.id) === Number(state.ownerId);
    const lockOwnerRole = Boolean(user && user.role === 'owner' && (isSelf || (user.status === 'active' && activeOwnersCount <= 1)));
    const lockOwnerStatus = Boolean(user && user.role === 'owner' && (isSelf || (user.status === 'active' && activeOwnersCount <= 1)));
    const roleEl = document.getElementById('userFormRole');
    const statusEl = document.getElementById('userFormStatus');
    if (roleEl && lockOwnerRole) roleEl.disabled = true;
    if (statusEl && lockOwnerStatus) statusEl.disabled = true;

    showDialogModal('userModalDialog');
    (user ? roleEl : document.getElementById('userFormUsername'))?.focus();
}

function clearUserSecuritySensitiveFields() {
    const dlg = document.getElementById('userSecurityDialog');
    if (!dlg) return;
    dlg.querySelectorAll('input[type="password"]').forEach((inp) => {
        inp.value = '';
        delete inp.dataset.interacted;
        inp.removeAttribute('aria-invalid');
    });
    dlg.querySelectorAll('.auth-error').forEach((errBox) => {
        errBox.textContent = '';
        errBox.hidden = true;
    });
}

async function openUserSecurityModal(userId, initialTab = 'password') {
    const user = findAdminUserById(userId);
    const titleEl = document.getElementById('userSecurityTitle');
    const bodyEl = document.getElementById('userSecurityBody');
    if (!user || !bodyEl) return;
    const validTab = ['password', 'sessions', 'integrations'].includes(initialTab) ? initialTab : 'password';
    state.adminData.userSecurityUserId = Number(user.id);
    state.adminData.userSecurityTab = validTab;
    if (titleEl) titleEl.textContent = t('admin.users.securityTitle');
    const integrations = await api.adminGetUserIntegrations(userId).catch(() => null);
    state.integrations.userSecurityIntegrations = integrations;
    clearUserSecuritySensitiveFields();
    bodyEl.innerHTML = renderUserSecurityModalHtml(user, integrations, validTab);
    showDialogModal('userSecurityDialog');
}

function openDomainFormModal(domainId = null) {
    const domain = domainId !== null ? findAdminDomainById(domainId) : null;
    const titleEl = document.getElementById('domainFormTitle');
    const bodyEl = document.getElementById('domainFormBody');
    if (!bodyEl) return;
    if (titleEl) titleEl.textContent = domain ? t('admin.domains.editTitle') : t('admin.domains.addTitle');
    bodyEl.innerHTML = renderDomainFormModalHtml(domain, state.adminData?.users);
    const statusEl = document.getElementById('domainFormStatus');
    const defEl = document.getElementById('domainFormDefault');
    if (statusEl && defEl && statusEl.value !== 'active') {
        defEl.disabled = true;
    }
    showDialogModal('domainFormDialog');
    (domain ? document.getElementById('domainFormDisplayName') : document.getElementById('domainFormName'))?.focus();
}

function openDomainDnsModal(domainId, report = null) {
    const domain = findAdminDomainById(domainId);
    const bodyEl = document.getElementById('domainDnsBody');
    if (!domain || !bodyEl) return;
    const domainsPayload = state.adminData?.domains || {};
    const effectiveReport = report || domain.dnsLastReport || null;
    bodyEl.innerHTML = renderDomainDnsModalHtml(
        domain,
        effectiveReport,
        domainsPayload.mailHost || 'mail.example.test',
        Boolean(domainsPayload.ipv6Enabled)
    );
    showDialogModal('domainDnsDialog');
}

async function openDomainDepsModal(domainId) {
    const domain = findAdminDomainById(domainId);
    const bodyEl = document.getElementById('domainDepsBody');
    if (!domain || !bodyEl) return;
    try {
        const res = await api.adminGetDomainDependencies(domainId);
        bodyEl.innerHTML = renderDomainDepsModalHtml(domain, res.dependencies || {});
        showDialogModal('domainDepsDialog');
    } catch (err) {
        showToast(translateApiError(err));
    }
}

document.addEventListener('blur', (e) => {
    const target = e.target;
    if (target instanceof HTMLElement && target.dataset?.error) {
        const hasValue = 'value' in target && String(target.value || '') !== '';
        if (target.dataset.interacted || hasValue) {
            syncFieldAriaValidity(target, true);
        }
    }
}, true);

document.addEventListener('input', (e) => {
    const target = e.target;
    if (target instanceof HTMLElement && target.dataset?.error) {
        target.dataset.interacted = '1';
        syncFieldAriaValidity(target, true);
    }
    if (!state.authenticated || state.role !== 'owner') return;
    if (target.id === 'admin-users-search') {
        if (!state.adminData.usersFilter) state.adminData.usersFilter = { q: '', status: 'all', role: 'all' };
        state.adminData.usersFilter.q = target.value;
        applyWorkspaceViewUi();
    } else if (target.id === 'admin-domains-search') {
        if (!state.adminData.domainsFilter) state.adminData.domainsFilter = { q: '', status: 'all' };
        state.adminData.domainsFilter.q = target.value;
        applyWorkspaceViewUi();
    }
}, true);

document.addEventListener('change', (e) => {
    if (!state.authenticated || state.role !== 'owner') return;
    const tEl = e.target;
    if (tEl.id === 'admin-users-role-filter') {
        state.adminData.usersFilter = { ...(state.adminData.usersFilter || { q: '', status: 'all', role: 'all' }), role: tEl.value || 'all' };
        applyWorkspaceViewUi();
    } else if (tEl.id === 'admin-users-status-filter') {
        state.adminData.usersFilter = { ...(state.adminData.usersFilter || { q: '', status: 'all', role: 'all' }), status: tEl.value || 'all' };
        applyWorkspaceViewUi();
    } else if (tEl.id === 'admin-domains-status-filter') {
        state.adminData.domainsFilter = { ...(state.adminData.domainsFilter || { q: '', status: 'all' }), status: tEl.value || 'all' };
        applyWorkspaceViewUi();
    } else if (tEl.id === 'userFormRole') {
        const isOwner = tEl.value === 'owner';
        const checks = document.getElementById('userFormDomainChecks');
        const note = document.getElementById('userFormOwnerDomainsNote');
        if (checks) checks.hidden = isOwner;
        if (note) note.hidden = !isOwner;
    } else if (tEl.id === 'domainFormStatus') {
        const defBox = document.getElementById('domainFormDefault');
        if (defBox) {
            const isActive = tEl.value === 'active';
            defBox.disabled = !isActive;
            if (!isActive) defBox.checked = false;
        }
    }
});

document.addEventListener('click', async (e) => {
    if (!state.authenticated || state.role !== 'owner') return;
    const target = e.target;

    if (target.closest('#admin-user-create-btn')) {
        openUserModal(null);
        return;
    }
    const editUserBtn = target.closest('[data-admin-user-edit]');
    if (editUserBtn) {
        openUserModal(Number(editUserBtn.dataset.adminUserEdit));
        return;
    }
    const secUserBtn = target.closest('[data-admin-user-resetpw]') || target.closest('[data-admin-user-revoke]');
    if (secUserBtn) {
        const uid = Number(secUserBtn.dataset.adminUserResetpw || secUserBtn.dataset.adminUserRevoke);
        const startTab = secUserBtn.hasAttribute('data-admin-user-revoke') ? 'sessions' : 'password';
        openUserSecurityModal(uid, startTab);
        return;
    }
    const secTabBtn = target.closest('[data-user-security-tab]');
    if (secTabBtn) {
        const uid = Number(state.adminData?.userSecurityUserId || 0);
        const user = findAdminUserById(uid);
        const bodyEl = document.getElementById('userSecurityBody');
        const nextTab = secTabBtn.dataset.userSecurityTab || 'password';
        if (user && bodyEl) {
            clearUserSecuritySensitiveFields();
            state.adminData.userSecurityTab = ['password', 'sessions', 'integrations'].includes(nextTab) ? nextTab : 'password';
            bodyEl.innerHTML = renderUserSecurityModalHtml(user, state.integrations.userSecurityIntegrations, state.adminData.userSecurityTab);
            bodyEl.querySelector(`[data-user-security-tab="${state.adminData.userSecurityTab}"]`)?.focus();
        }
        return;
    }
    const toggleUserBtn = target.closest('[data-admin-user-toggle-status]');
    if (toggleUserBtn) {
        const uid = Number(toggleUserBtn.dataset.adminUserToggleStatus);
        const nextStatus = toggleUserBtn.dataset.nextStatus;
        try {
            await api.adminUpdateUser(uid, { status: nextStatus });
            showToast(t('admin.saved'));
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    if (target.closest('#admin-domain-create-btn')) {
        openDomainFormModal(null);
        return;
    }
    const dnsBtn = target.closest('[data-admin-domain-dns]');
    if (dnsBtn) {
        openDomainDnsModal(Number(dnsBtn.dataset.adminDomainDns));
        return;
    }
    if (target.closest('#runDomainDnsCheckBtn')) {
        const btn = target.closest('#runDomainDnsCheckBtn');
        const did = Number(btn.dataset.domainId);
        const dlg = document.getElementById('domainDnsDialog');
        btn.disabled = true;
        try {
            const res = await api.adminCheckDomainDns(did);
            if (Array.isArray(res.domains) && state.adminData?.domains) {
                state.adminData.domains.domains = res.domains;
            }
            if (dlg?.open) {
                const domain = res.domain || findAdminDomainById(did);
                const domainsPayload = state.adminData?.domains || {};
                const bodyEl = document.getElementById('domainDnsBody');
                if (domain && bodyEl) {
                    bodyEl.innerHTML = renderDomainDnsModalHtml(
                        domain,
                        res.report || domain.dnsLastReport || null,
                        domainsPayload.mailHost || 'mail.example.test',
                        Boolean(domainsPayload.ipv6Enabled)
                    );
                }
            }
            await loadAdminData();
        } catch (err) {
            showToast(translateApiError(err));
        } finally {
            const currentBtn = document.getElementById('runDomainDnsCheckBtn');
            if (currentBtn) currentBtn.disabled = false;
        }
        return;
    }
    const editDomainBtn = target.closest('[data-admin-domain-edit]');
    if (editDomainBtn) {
        openDomainFormModal(Number(editDomainBtn.dataset.adminDomainEdit));
        return;
    }
    const actionDomainBtn = target.closest('[data-admin-domain-action]');
    if (actionDomainBtn) {
        const did = Number(actionDomainBtn.dataset.adminDomainAction);
        const action = actionDomainBtn.dataset.domainAction;
        try {
            await api.adminUpdateDomain(did, { action });
            showToast(t('admin.saved'));
            await loadAdminData();
            await refreshAll({ isPoll: true });
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    const defaultDomainBtn = target.closest('[data-admin-domain-default]');
    if (defaultDomainBtn) {
        const did = Number(defaultDomainBtn.dataset.adminDomainDefault);
        try {
            await api.adminUpdateDomain(did, { isDefault: true });
            showToast(t('admin.saved'));
            await loadAdminData();
            await refreshAll({ isPoll: true });
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }
    const depsBtn = target.closest('[data-admin-domain-deps]');
    if (depsBtn) {
        await openDomainDepsModal(Number(depsBtn.dataset.adminDomainDeps));
        return;
    }
    if (target.closest('#confirmDomainArchiveBtn')) {
        const did = Number(target.closest('#confirmDomainArchiveBtn').dataset.domainId);
        const ownerPw = document.getElementById('domainDepsOwnerPw')?.value || '';
        showInlineModalError('domainDepsError', '');
        try {
            await api.adminArchiveDomain(did, ownerPw);
            closeDialogModal('domainDepsDialog');
            showToast(t('admin.domains.archivedToast'));
            await loadAdminData();
            await refreshAll({ isPoll: true });
        } catch (err) {
            showInlineModalError('domainDepsError', translateApiError(err));
        }
        return;
    }
    if (target.closest('#confirmDomainDeleteBtn')) {
        const did = Number(target.closest('#confirmDomainDeleteBtn').dataset.domainId);
        const ownerPw = document.getElementById('domainDepsOwnerPw')?.value || '';
        showInlineModalError('domainDepsError', '');
        try {
            await api.adminDeleteDomain(did, { password: ownerPw });
            closeDialogModal('domainDepsDialog');
            showToast(t('admin.domains.deletedToast'));
            await loadAdminData();
            await refreshAll({ isPoll: true });
        } catch (err) {
            showInlineModalError('domainDepsError', translateApiError(err));
        }
    }
});

async function syncUserSecuritySummary(uid) {
    const refreshedInteg = await api.adminGetUserIntegrations(uid).catch(() => ({ activeDevicesCount: 0, activeTokensCount: 0 }));
    state.integrations.userSecurityIntegrations = refreshedInteg;
    const summaryEl = document.getElementById('userSecurityIntegrationsSummary');
    if (summaryEl) {
        summaryEl.textContent = t('admin.users.integrationsSummary', {
            devices: Number(refreshedInteg?.activeDevicesCount ?? 0),
            tokens: Number(refreshedInteg?.activeTokensCount ?? 0),
        });
    }
}

document.addEventListener('submit', async (e) => {
    if (!state.authenticated || state.role !== 'owner') return;
    const form = e.target;

    if (form.id === 'userModalForm') {
        e.preventDefault();
        showInlineModalError('userModalError', '');
        if (!validateFormControlsAfterSubmit(form)) return;

        const editIdRaw = form.dataset.editUserId || '';
        const isEdit = editIdRaw !== '';
        const role = document.getElementById('userFormRole')?.value || 'user';
        const status = document.getElementById('userFormStatus')?.value || 'active';
        const quotaMibRaw = (document.getElementById('userFormQuotaMib')?.value || '').trim();
        const quotaBytes = quotaMibRaw === '' || Number(quotaMibRaw) <= 0 ? null : Math.round(Number(quotaMibRaw) * 1024 * 1024);
        const maxAddrRaw = (document.getElementById('userFormMaxAddresses')?.value || '').trim();
        const maxActiveAddresses = maxAddrRaw === '' || Number(maxAddrRaw) <= 0 ? null : Math.round(Number(maxAddrRaw));
        const domainIds = role === 'owner'
            ? []
            : Array.from(form.querySelectorAll('input[name="domainIds"]:checked')).map((el) => Number(el.value));

        try {
            if (isEdit) {
                await api.adminUpdateUser(Number(editIdRaw), {
                    role,
                    status,
                    quotaBytes,
                    maxActiveAddresses,
                    domainIds,
                });
            } else {
                const username = (document.getElementById('userFormUsername')?.value || '').trim();
                const password = document.getElementById('userFormPassword')?.value || '';
                await api.adminCreateUser({
                    username,
                    password,
                    role,
                    status,
                    quotaBytes,
                    maxActiveAddresses,
                    domainIds,
                });
            }
            closeDialogModal('userModalDialog');
            showToast(t('admin.saved'));
            await loadAdminData();
            await refreshAll({ isPoll: true });
        } catch (err) {
            showInlineModalError('userModalError', translateApiError(err));
        }
        return;
    }

    if (form.id === 'userResetPwForm') {
        e.preventDefault();
        showInlineModalError('userResetPwFormError', '');
        if (!validateFormControlsAfterSubmit(form)) return;
        const uid = Number(form.dataset.userId);
        const newPassword = document.getElementById('userResetPwInput')?.value || '';
        const ownerPassword = document.getElementById('userResetPwOwnerPw')?.value || '';
        try {
            await api.adminResetUserPassword(uid, { newPassword, password: ownerPassword });
            closeDialogModal('userSecurityDialog');
            showToast(t('admin.users.pwResetToast'));
            await loadAdminData();
        } catch (err) {
            showInlineModalError('userResetPwFormError', translateApiError(err));
        }
        return;
    }

    if (form.id === 'userRevokeSessionsForm') {
        e.preventDefault();
        showInlineModalError('userRevokeSessionsError', '');
        const uid = Number(form.dataset.userId);
        const ownerPw = document.getElementById('userRevokeSessionsOwnerPw')?.value || '';
        const submitBtn = document.getElementById('userSecurityRevokeBtn');
        if (submitBtn) submitBtn.disabled = true;
        try {
            await api.adminRevokeUserSessions(uid, ownerPw);
            await syncUserSecuritySummary(uid);
            const pwField = document.getElementById('userRevokeSessionsOwnerPw');
            if (pwField) pwField.value = '';
            showToast(t('admin.users.sessionsRevokedToast'));
            await loadAdminData();
        } catch (err) {
            showInlineModalError('userRevokeSessionsError', translateApiError(err));
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
        return;
    }

    if (form.id === 'userRevokeIntegrationsForm') {
        e.preventDefault();
        showInlineModalError('userRevokeIntegrationsError', '');
        const uid = Number(form.dataset.userId);
        const ownerPw = document.getElementById('userRevokeIntegrationsOwnerPw')?.value || '';
        const submitBtn = document.getElementById('userSecurityRevokeIntegrationsBtn');
        if (submitBtn) submitBtn.disabled = true;
        try {
            const res = await api.adminRevokeUserIntegrations(uid, ownerPw);
            const rev = res?.revoked || {};
            await syncUserSecuritySummary(uid);
            const pwField = document.getElementById('userRevokeIntegrationsOwnerPw');
            if (pwField) pwField.value = '';
            showToast(t('admin.users.integrationsRevokedToast', {
                devices: Number(rev.devicesRevoked || 0),
                tokens: Number(rev.tokensRevoked || 0),
            }));
            await loadAdminData();
        } catch (err) {
            showInlineModalError('userRevokeIntegrationsError', translateApiError(err));
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
        return;
    }

    if (form.id === 'domainForm') {
        e.preventDefault();
        showInlineModalError('domainFormError', '');
        if (!validateFormControlsAfterSubmit(form)) return;
        const editIdRaw = form.dataset.editDomainId || '';
        const isEdit = editIdRaw !== '';
        const displayName = (document.getElementById('domainFormDisplayName')?.value || '').trim() || null;
        const statusVal = document.getElementById('domainFormStatus')?.value || 'pending_dns';
        const isDefault = statusVal === 'active' && Boolean(document.getElementById('domainFormDefault')?.checked);
        const allowedUserIds = Array.from(form.querySelectorAll('input[name="allowedUserIds"]:checked')).map((el) => Number(el.value));

        try {
            if (isEdit) {
                await api.adminUpdateDomain(Number(editIdRaw), {
                    displayName,
                    status: statusVal,
                    isDefault,
                    allowedUserIds,
                });
            } else {
                const domainName = (document.getElementById('domainFormName')?.value || '').trim();
                const res = await api.adminCreateDomain({
                    domain: domainName,
                    displayName,
                    allowedUserIds,
                });
                const createdId = res?.domain?.id;
                if (createdId && (statusVal !== 'pending_dns' || isDefault)) {
                    await api.adminUpdateDomain(createdId, { status: statusVal, isDefault });
                }
            }
            closeDialogModal('domainFormDialog');
            showToast(t('admin.saved'));
            await loadAdminData();
            await refreshAll({ isPoll: true });
        } catch (err) {
            showInlineModalError('domainFormError', translateApiError(err));
        }
        return;
    }

    if (form.id === 'pairLookupForm') {
        e.preventDefault();
        const rawCode = (document.getElementById('pairCodeInput')?.value || '').trim();
        if (rawCode !== '') {
            await openPairConsentModal(rawCode);
        }
        return;
    }

    if (form.id === 'patCreateForm') {
        e.preventDefault();
        showInlineModalError('patCreateError', '');
        const name = (document.getElementById('patNameInput')?.value || '').trim();
        const scopes = Array.from(form.querySelectorAll('input[name="patScope"]:checked')).map((el) => el.value);
        const expiresDays = Number(document.getElementById('patExpiryInput')?.value || 30);
        const password = document.getElementById('patPasswordInput')?.value || '';
        if (name === '') {
            showInlineModalError('patCreateError', t('errors.INVALID_INPUT'));
            return;
        }
        if (scopes.length === 0) {
            showInlineModalError('patCreateError', t('settings.apiPatScopeRequired'));
            return;
        }
        try {
            const res = await api.createApiToken({ name, scopes, expiresDays, password });
            state.integrations.tokens = Array.isArray(res?.tokens) ? res.tokens : [];
            closeDialogModal('patCreateDialog');
            if (state.view === 'settings') {
                renderSettingsView(document.getElementById('settingsSection'), state);
            }
            const revEl = document.getElementById('patRevealBody');
            if (revEl && res?.plaintextToken) {
                revEl.innerHTML = renderPatRevealHtml(res.token, res.plaintextToken);
                showDialogModal('patRevealDialog');
                document.getElementById('patRevealCopyBtn')?.focus();
            }
        } catch (err) {
            showInlineModalError('patCreateError', translateApiError(err));
        }
    }
});

function registerServiceWorker() {
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker
            .register('/sw.js', { scope: '/' })
            .then((reg) => reg.update().catch(() => {}))
            .catch(() => {});
    }
}

async function boot() {
    applyTheme(state.settings.theme);
    applyLocale(state.settings.locale);
    applyReaderWidth(state.settings.readerWidth);
    applyTypographyAndDensity(state.settings.uiScale || state.settings.fontSize, state.settings.density);
    bindSidebarDragAndDrop();
    registerServiceWorker();

    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
        if (state.settings.theme === 'system') applyTheme('system');
    });

    window.addEventListener('online', () => {
        setOfflineState(false, state.backendReachable);
        if (state.authenticated) refreshAll({ isPoll: true });
    });
    window.addEventListener('offline', () => setOfflineState(true, state.backendReachable));

    window.addEventListener('resize', () => {
        closeAllPopovers();
        if (!state.authenticated) return;
        const nowDrawer = isDrawerViewport();
        if (nowDrawer !== lastKnownDrawerViewport) {
            lastKnownDrawerViewport = nowDrawer;
            mobileDrawerOpen = false;
        }
        applySidebarLayoutUi();
        applyReaderWidthUi(state);
    });

    try {
        const session = await api.getSession();
        state.primaryDomain = session.primaryDomain || 'example.test';
        if (session.authenticated) {
            hydrateAuthenticatedSession(session);
            await enterAuthenticatedWorkspace();
        } else {
            setLoginCsrfToken(session.loginCsrf || '');
            showLoginScreen();
        }
    } catch {
        showLoginScreen(t('errors.NETWORK_ERROR'));
    }
}

boot();
