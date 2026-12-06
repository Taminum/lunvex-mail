/* Main application controller for Lunvex Mail */

import { api, ApiError, setCsrfToken, setLoginCsrfToken } from '/assets/js/api.js';
import { ADMIN_TABS, renderAdminWorkspace } from '/assets/js/admin.js';
import { getLocale, setLocale, t } from '/assets/js/i18n.js';
import { copyToClipboard, notifyNewMessages, showToast } from '/assets/js/notifications.js';
import {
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
    VALID_UI_SCALES,
} from '/assets/js/state.js';
import {
    applyReaderWidthUi,
    clampReaderHeightForViewport,
    escapeHtml,
    estimateHtmlFrameHeight,
    formatLocalDateTime,
    getActiveReaderViewMode,
    iconSvg,
    renderAddressesPane,
    renderListPane,
    renderLoginView,
    renderReaderPane,
    renderWorkspaceShell,
} from '/assets/js/ui.js';

const POLL_INTERVAL_MS = 6000;
const state = createInitialState();
const root = document.getElementById('app-root');
let pollTimer = null;
let searchDebounce = null;
let activeReaderMessageFetchId = 0;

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
        metaTheme.setAttribute('content', resolved === 'dark' ? '#0b0c0e' : '#f7f8fa');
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

function applySavedPaneWidths() {
    document.documentElement.style.setProperty('--rail-w', `${state.railWidth}px`);
    document.documentElement.style.setProperty('--list-w', `${state.listWidth}px`);
}

let settingsSaveChain = Promise.resolve();
let latestWidthReqId = 0;

function enqueueSettingsPatch(patch) {
    settingsSaveChain = settingsSaveChain
        .catch(() => {})
        .then(() => api.updateSettings(patch));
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
        const paneEl = document.querySelector('.pane-reader');
        saveReaderHeight(msgId, clamped, paneEl ? paneEl.clientWidth : window.innerWidth);
        wrap.dataset.customHeight = '1';
        const resetBtn = document.getElementById('reader-reset-height-btn');
        if (resetBtn) resetBtn.hidden = false;
    }
}

function attachReaderWrapHeightPersistence() {
    const articleEl = document.getElementById('reader-article');
    if (!articleEl || articleEl.dataset.heightObserverBound === '1') return;
    articleEl.dataset.heightObserverBound = '1';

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
        mo.observe(articleEl, { childList: true });
    }
    bindCurrentWrap();
}

async function toggleReaderWidth() {
    const next = state.settings.readerWidth === 'full' ? 'compact' : 'full';
    const reqId = ++latestWidthReqId;
    const scrollEl = document.getElementById('reader-scroll');
    const prevScroll = scrollEl ? scrollEl.scrollTop : 0;
    applyReaderWidth(next);
    if (scrollEl) {
        scrollEl.scrollTop = prevScroll;
    }
    if (state.authenticated) {
        try {
            const res = await enqueueSettingsPatch({ readerWidth: next });
            if (reqId === latestWidthReqId && res?.settings) {
                state.settings = { ...state.settings, ...res.settings };
                applyReaderWidthUi(state);
            }
        } catch {
            // Preserve local UI selection silently if transient network error occurs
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

function isMobileViewport() {
    return window.matchMedia('(max-width: 900px)').matches;
}

function setMobileView(view, pushHistory = true) {
    state.mobileView = view;
    const shell = document.getElementById('app-shell');
    const backBtn = document.getElementById('mobile-back-btn');
    const backLabel = document.getElementById('mobile-back-label');
    if (shell) shell.setAttribute('data-mobile-view', view);
    if (backBtn) backBtn.hidden = view === 'addresses';
    if (backLabel) backLabel.textContent = t('common.back');
    if (pushHistory && isMobileViewport()) {
        history.pushState({ mobileView: view }, '');
    }
}

function setOfflineState(isOffline) {
    state.offline = isOffline;
    const banner = document.getElementById('status-banner');
    const syncEl = document.getElementById('sync-status');
    const syncText = document.getElementById('sync-status-text');
    if (banner) banner.hidden = !isOffline;
    if (syncEl) syncEl.classList.toggle('is-offline', isOffline);
    if (syncText) syncText.textContent = isOffline ? t('common.offline') : t('common.onlineSync', { sec: 6 });
}

async function boot() {
    applyTheme(state.settings.theme);
    applyLocale(state.settings.locale);
    applyReaderWidth(state.settings.readerWidth);
    applyTypographyAndDensity(state.settings.uiScale || state.settings.fontSize, state.settings.density);
    applySavedPaneWidths();
    registerServiceWorker();

    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
        if (state.settings.theme === 'system') applyTheme('system');
    });

    window.addEventListener('online', () => {
        setOfflineState(false);
        if (state.authenticated) refreshAll({ isPoll: true });
    });
    window.addEventListener('offline', () => setOfflineState(true));
    window.addEventListener('resize', () => {
        if (state.authenticated) applyReaderWidthUi(state);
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

function applyWorkspaceViewUi() {
    const ws = document.getElementById('workspace');
    const adminWs = document.getElementById('admin-workspace');
    const isAdmin = state.view === 'admin';
    if (ws) ws.hidden = isAdmin;
    if (adminWs) adminWs.hidden = !isAdmin;
    if (isAdmin) {
        renderAdminWorkspace(adminWs, state);
    }
}

async function openAdminView(tab = null, updateHash = true) {
    state.view = 'admin';
    if (tab && ADMIN_TABS.some((x) => x.id === tab)) {
        state.adminTab = tab;
    }
    if (updateHash) {
        const desiredHash = `#admin/${state.adminTab}`;
        if (window.location.hash !== desiredHash) {
            window.location.hash = desiredHash;
        }
    }
    applyWorkspaceViewUi();
    await loadAdminData();
}

async function returnToInboxView(updateHash = true) {
    state.view = 'inbox';
    if (updateHash && window.location.hash.startsWith('#admin')) {
        history.replaceState(null, '', window.location.pathname + window.location.search);
    }
    applyWorkspaceViewUi();
    await refreshAll({ isPoll: false });
}

async function loadAdminData() {
    if (!state.authenticated) return;
    state.adminData = { ...state.adminData, loading: true, error: null };
    applyWorkspaceViewUi();
    try {
        const logsFilter = state.adminData?.logsFilter || {};
        const [ov, pol, bk, antispam, retention, systemRes, logsRes] = await Promise.all([
            api.adminOverview(),
            api.adminGetPolicy(),
            api.adminGetBackups(),
            api.adminGetAntispam(),
            api.adminGetRetention(),
            api.adminGetSystem(),
            api.adminGetLogs(logsFilter),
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
        };
    } catch (err) {
        state.adminData = {
            ...state.adminData,
            loading: false,
            error: translateApiError(err),
        };
    }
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
    state.authenticated = true;
    state.username = session.username || 'owner';
    state.appVersion = session.appVersion || '';
    state.primaryDomain = session.primaryDomain || 'example.test';
    state.allowRandomAddressGeneration = session.allowRandomAddressGeneration !== false;
    if (Array.isArray(session.enabledTtlPresets) && session.enabledTtlPresets.length > 0) {
        state.enabledTtlPresets = session.enabledTtlPresets;
    }
    setCsrfToken(session.csrfToken || '');

    if (session.settings) {
        state.settings = { ...state.settings, ...session.settings };
        applyLocale(state.settings.locale);
        applyTheme(state.settings.theme);
        applyReaderWidth(state.settings.readerWidth);
        applyTypographyAndDensity(state.settings.uiScale || state.settings.fontSize, state.settings.density);
        state.uiRefs.createTtl = session.defaultTtlPreset || state.settings.defaultTtl || '24h';
    }
}

function showLoginScreen(errorText = '') {
    stopPolling();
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
    renderWorkspaceShell(root, state);
    bindWorkspaceEvents();
    setMobileView(state.mobileView, false);
    const hash = window.location.hash || '';
    if (hash.startsWith('#admin')) {
        const seg = hash.replace(/^#admin\/?/, '').split('/')[0] || 'overview';
        await openAdminView(ADMIN_TABS.some((x) => x.id === seg) ? seg : 'overview', false);
        await refreshAll({ isPoll: true });
    } else {
        applyWorkspaceViewUi();
        await refreshAll({ isPoll: false });
    }
    startPolling();
}

async function refreshAll({ isPoll }) {
    try {
        const [addrRes, msgRes, sysRes] = await Promise.all([
            api.listAddresses(),
            api.listMessages({
                addressId: state.selectedScope === 'all' || state.selectedScope === 'spam' ? null : state.selectedScope,
                category: state.filters.category,
                unreadOnly: state.filters.unreadOnly,
                pinnedOnly: state.filters.pinnedOnly,
                attachmentsOnly: state.filters.attachmentsOnly,
                spamOnly: state.filters.spamOnly,
                search: state.filters.search,
                page: state.filters.page,
                perPage: 30,
            }),
            api.getSystemStatus(),
        ]);

        setOfflineState(false);
        state.addresses = addrRes.addresses || [];
        state.primaryDomain = addrRes.primaryDomain || state.primaryDomain;
        state.messagesResult = msgRes;
        state.systemStatus = sysRes.status || null;

        // Track newly arrived unread messages without repeating notifications across polls/reloads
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

        // Never leave a stale reader/OTP from an emptied or switched mailbox
        if (state.selectedMessageId !== null && !msgRes.items.some((m) => m.id === state.selectedMessageId)) {
            if (!isPoll || !state.selectedMessageDetail || (state.selectedScope !== 'all' && state.selectedMessageDetail.addressId !== state.selectedScope)) {
                state.selectedMessageId = null;
                state.selectedMessageDetail = null;
            }
        }

        if (state.selectedMessageId === null && !isMobileViewport() && msgRes.items.length > 0 && !isPoll) {
            await openMessage(msgRes.items[0].id, { markRead: false, navigateMobile: false });
        }

        renderAddressesPane(state);
        renderListPane(state);
        renderReaderPane(state, resolveTheme(state.settings.theme), state.selectedMessageDetail?._hydratedHtml || null);
    } catch (err) {
        if (err instanceof ApiError && err.status === 401) {
            const sess = await api.getSession().catch(() => null);
            if (sess?.loginCsrf) setLoginCsrfToken(sess.loginCsrf);
            showLoginScreen(t('errors.AUTH_REQUIRED'));
            return;
        }
        if (err instanceof ApiError && err.code === 'NETWORK_ERROR') {
            setOfflineState(true);
            return;
        }
        if (!isPoll) {
            showToast(translateApiError(err));
        }
    }
}

async function openMessage(messageId, { markRead = true, navigateMobile = true } = {}) {
    const fetchSeq = ++activeReaderMessageFetchId;
    const isDifferentMessage = state.selectedMessageId !== messageId;
    state.selectedMessageId = messageId;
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
            api.setMessageRead(messageId, true).then(() => api.listAddresses().then((a) => {
                state.addresses = a.addresses || [];
                renderAddressesPane(state);
            })).catch(() => {});
        }

        renderListPane(state);
        renderReaderPane(state, resolveTheme(state.settings.theme), hydratedHtml);

        if (navigateMobile && isMobileViewport()) {
            setMobileView('reader');
        }
    } catch (err) {
        showToast(translateApiError(err));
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
            if (dataUrl) {
                img.setAttribute('src', dataUrl);
            } else {
                img.removeAttribute('src');
            }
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

let lastMenuTriggerEl = null;

function closeAllPopovers(restoreFocus = false) {
    for (const id of ['settings-popover', 'address-menu-popover', 'reader-view-popover', 'reader-more-popover']) {
        const el = document.getElementById(id);
        if (el) el.hidden = true;
    }
    for (const btnId of ['open-settings-btn', 'reader-view-menu-btn', 'reader-more-menu-btn']) {
        const b = document.getElementById(btnId);
        if (b) b.setAttribute('aria-expanded', 'false');
    }
    if (restoreFocus && lastMenuTriggerEl && document.contains(lastMenuTriggerEl)) {
        lastMenuTriggerEl.focus();
    }
    lastMenuTriggerEl = null;
}

function positionPopoverNearAnchor(pop, anchorEl, alignRight = false) {
    const rect = anchorEl.getBoundingClientRect();
    pop.hidden = false;
    pop.style.visibility = 'hidden';
    const popRect = pop.getBoundingClientRect();
    const vw = window.innerWidth;
    const vh = window.innerHeight;
    const width = Math.max(220, popRect.width || 240);
    const height = popRect.height || 180;

    let left = alignRight ? rect.right - width : rect.left;
    left = Math.max(10, Math.min(vw - width - 10, left));
    let top = rect.bottom + 6;
    if (top + height > vh - 10 && rect.top - height - 6 >= 10) {
        top = rect.top - height - 6;
    }
    pop.style.left = `${Math.round(left)}px`;
    pop.style.right = 'auto';
    pop.style.top = `${Math.round(top)}px`;
    pop.style.visibility = '';
}

function openReaderViewPopover(anchorEl, focusFirstItem = false) {
    const pop = document.getElementById('reader-view-popover');
    const msg = state.selectedMessageDetail;
    if (!pop || !msg) return;
    const wasOpen = !pop.hidden;
    closeAllPopovers();
    if (wasOpen) return;

    const hasHtml = Boolean(msg.htmlSanitized);
    const activeView = getActiveReaderViewMode(state, hasHtml);
    const itemHtml = (id, icon, label, hint = null, extraClass = '') => {
        const selected = activeView === id;
        return `
            <button type="button" class="menu-action reader-menu-item ${selected ? 'is-selected' : ''} ${extraClass}" role="menuitemradio" aria-checked="${selected ? 'true' : 'false'}" data-set-reader-view="${id}">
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
        ? `
            ${itemHtml('formatted', 'file-code', t('reader.viewFormatted'), t('reader.viewFormattedHint'))}
            ${itemHtml('reader', 'book-open', t('reader.viewReader'), t('reader.viewReaderHint'))}
            ${itemHtml('plain', 'mail', t('reader.viewPlain'), t('reader.viewPlainHint'))}
            <div class="popover-divider" role="separator"></div>
            ${itemHtml('original', 'eye', t('reader.viewOriginal'), t('reader.viewOriginalHint'))}
          `
        : `${itemHtml('plain', 'mail', t('reader.viewPlain'), t('reader.viewPlainHint'))}`;

    positionPopoverNearAnchor(pop, anchorEl, false);
    anchorEl.setAttribute('aria-expanded', 'true');
    lastMenuTriggerEl = anchorEl;
    if (focusFirstItem) {
        pop.querySelector('[role="menuitemradio"]')?.focus();
    }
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
        `
            <button type="button" class="menu-action" role="menuitem" id="reader-unread-btn">
                ${iconSvg('mail-open', 'icon-sm')}
                <span>${escapeHtml(t(msg.isRead ? 'reader.markUnread' : 'reader.markRead'))}</span>
            </button>
        `,
        `
            <button type="button" class="menu-action" role="menuitem" id="reader-spam-btn">
                ${iconSvg(msg.isSpam ? 'shield-check' : 'shield-alert', 'icon-sm')}
                <span>${escapeHtml(t(msg.isSpam ? 'reader.notSpam' : 'reader.markSpam'))}</span>
            </button>
        `,
    ];
    if (msg.hasRawEml) {
        items.push(`
            <a class="menu-action" role="menuitem" id="reader-download-eml-link" href="/api/messages/${msg.id}/eml" download style="text-decoration:none;">
                ${iconSvg('download', 'icon-sm')}
                <span>${escapeHtml(t('reader.downloadEml'))}</span>
            </a>
        `);
    }
    if (hasCustomH) {
        items.push(`
            <button type="button" class="menu-action" role="menuitem" id="reader-reset-height-btn">
                ${iconSvg('rotate-ccw', 'icon-sm')}
                <span>${escapeHtml(t('reader.resetHeight'))}</span>
            </button>
        `);
    }
    items.push(`<div class="popover-divider" role="separator"></div>`);
    items.push(`
        <button type="button" class="menu-action is-danger" role="menuitem" id="reader-delete-btn">
            ${iconSvg('trash-2', 'icon-sm')}
            <span>${escapeHtml(t('reader.deleteMessage'))}</span>
        </button>
    `);

    pop.innerHTML = items.join('');
    positionPopoverNearAnchor(pop, anchorEl, true);
    anchorEl.setAttribute('aria-expanded', 'true');
    lastMenuTriggerEl = anchorEl;
    if (focusFirstItem) {
        pop.querySelector('[role="menuitem"]')?.focus();
    }
}

function openSettingsPopover(anchorEl) {
    const pop = document.getElementById('settings-popover');
    if (!pop) return;
    const wasOpen = !pop.hidden;
    closeAllPopovers();
    if (wasOpen) return;

    const rect = anchorEl.getBoundingClientRect();
    pop.style.top = `${rect.bottom + 8}px`;
    pop.style.right = `${Math.max(10, window.innerWidth - rect.right)}px`;
    pop.style.left = 'auto';

    const curScale = normalizeUiScale(state.settings.uiScale || state.settings.fontSize || '100');

    pop.innerHTML = `
        <div class="popover-head">
            <span class="popover-user">${escapeHtml(state.username)}</span>
            <span class="popover-subhead">${escapeHtml(t('settings.title'))}</span>
        </div>
        <div class="popover-section">
            <span class="popover-label">${escapeHtml(t('settings.language'))}</span>
            <div class="segmented-2">
                <button type="button" class="seg-btn ${state.settings.locale === 'en' ? 'is-active' : ''}" data-set-locale="en">English</button>
                <button type="button" class="seg-btn ${state.settings.locale === 'ru' ? 'is-active' : ''}" data-set-locale="ru">Русский</button>
            </div>
        </div>
        <div class="popover-section">
            <span class="popover-label">${escapeHtml(t('settings.theme'))}</span>
            <div class="segmented-3">
                <button type="button" class="seg-btn ${state.settings.theme === 'dark' ? 'is-active' : ''}" data-set-theme="dark">${escapeHtml(t('settings.themeDark'))}</button>
                <button type="button" class="seg-btn ${state.settings.theme === 'light' ? 'is-active' : ''}" data-set-theme="light">${escapeHtml(t('settings.themeLight'))}</button>
                <button type="button" class="seg-btn ${state.settings.theme === 'system' ? 'is-active' : ''}" data-set-theme="system">${escapeHtml(t('settings.themeSystem'))}</button>
            </div>
        </div>
        <div class="popover-row-2">
            <div class="popover-section">
                <label class="popover-label" for="settings-ui-scale">${escapeHtml(t('settings.interfaceScale'))}</label>
                <select id="settings-ui-scale" class="select-input">
                    ${VALID_UI_SCALES.map((s) => `<option value="${s}" ${curScale === s ? 'selected' : ''}>${s}%</option>`).join('')}
                </select>
            </div>
            <div class="popover-section">
                <label class="popover-label" for="settings-default-ttl">${escapeHtml(t('settings.defaultTtl'))}</label>
                <select id="settings-default-ttl" class="select-input">
                    ${['10m', '1h', '24h', '7d', 'never']
                        .map((p) => `<option value="${p}" ${state.settings.defaultTtl === p ? 'selected' : ''}>${escapeHtml(t('ttl.' + p))}</option>`)
                        .join('')}
                </select>
            </div>
        </div>
        <div class="popover-section">
            <span class="popover-label">${escapeHtml(t('settings.density'))}</span>
            <div class="segmented-2">
                <button type="button" class="seg-btn ${(state.settings.density || 'comfortable') === 'compact' ? 'is-active' : ''}" data-set-density="compact">${escapeHtml(t('settings.densityCompact'))}</button>
                <button type="button" class="seg-btn ${(state.settings.density || 'comfortable') === 'comfortable' ? 'is-active' : ''}" data-set-density="comfortable">${escapeHtml(t('settings.densityComfortable'))}</button>
            </div>
        </div>
        <button type="button" class="toggle-row" id="toggle-sound-btn" aria-pressed="${state.settings.soundEnabled ? 'true' : 'false'}">
            <span>${escapeHtml(t('settings.sound'))}</span>
            <span class="toggle-pill" aria-hidden="true"></span>
        </button>
        <button type="button" class="toggle-row" id="toggle-desktop-btn" aria-pressed="${state.settings.desktopNotifications ? 'true' : 'false'}">
            <span>${escapeHtml(t('settings.desktopNotify'))}</span>
            <span class="toggle-pill" aria-hidden="true"></span>
        </button>
        <div class="popover-divider"></div>
        <button type="button" class="menu-action" id="menu-admin-btn">${iconSvg('sliders-horizontal', 'icon-sm')}<span>${escapeHtml(t('admin.menuLabel'))}</span></button>
        <button type="button" class="menu-action" id="menu-change-pw-btn">${iconSvg('key-round', 'icon-sm')}<span>${escapeHtml(t('auth.changePassword'))}</span></button>
        <button type="button" class="menu-action is-danger" id="menu-logout-btn">${iconSvg('log-out', 'icon-sm')}<span>${escapeHtml(t('auth.logout'))}</span></button>
    `;

    pop.hidden = false;
    anchorEl.setAttribute('aria-expanded', 'true');
    lastMenuTriggerEl = anchorEl;
}

function openAddressMenuPopover(anchorEl, addressId) {
    const pop = document.getElementById('address-menu-popover');
    const addr = state.addresses.find((a) => a.id === addressId);
    if (!pop || !addr) return;
    closeAllPopovers();

    const rect = anchorEl.getBoundingClientRect();
    pop.style.top = `${Math.min(window.innerHeight - 190, rect.bottom + 4)}px`;
    pop.style.left = `${Math.min(window.innerWidth - 270, Math.max(10, rect.left - 180))}px`;
    pop.style.right = 'auto';

    const isPaused = addr.status === 'paused';
    const isDeleted = addr.status === 'deleted';

    pop.innerHTML = `
        <button type="button" class="menu-action" data-copy-address="${escapeHtml(addr.fullAddress)}">${iconSvg('copy', 'icon-sm')}<span>${escapeHtml(t('common.copy'))}</span></button>
        ${
            !isDeleted
                ? `<button type="button" class="menu-action" data-open-ttl-modal="${addr.id}">${iconSvg('clock', 'icon-sm')}<span>${escapeHtml(t('addresses.changeTtl'))}</span></button>
                   <button type="button" class="menu-action" data-toggle-pause="${addr.id}">${iconSvg(isPaused ? 'play' : 'pause', 'icon-sm')}<span>${escapeHtml(t(isPaused ? 'addresses.resume' : 'addresses.pause'))}</span></button>
                   <div class="popover-divider"></div>
                   <button type="button" class="menu-action is-danger" data-open-delete-addr="${addr.id}">${iconSvg('trash-2', 'icon-sm')}<span>${escapeHtml(t('addresses.deleteConfirm'))}</span></button>`
                : ''
        }
    `;
    pop.hidden = false;
}

function openCreateModal(mode = 'random') {
    state.uiRefs.createMode = mode;
    state.uiRefs.createTtl = state.settings.defaultTtl || '24h';
    if (!state.allowRandomAddressGeneration) state.uiRefs.createMode = 'manual';
    syncCreateModalUi();
    document.getElementById('create-modal').hidden = false;
    if (state.uiRefs.createMode === 'manual') {
        document.getElementById('manual-local-input')?.focus();
    } else {
        document.getElementById('site-domain-input')?.focus();
    }
}

function syncCreateModalUi() {
    document.querySelectorAll('[data-create-mode]').forEach((b) => {
        b.classList.toggle('is-active', b.dataset.createMode === state.uiRefs.createMode);
    });
    const manualGroup = document.getElementById('manual-field-group');
    if (manualGroup) manualGroup.hidden = state.uiRefs.createMode !== 'manual';

    document.querySelectorAll('[data-create-ttl]').forEach((b) => {
        b.classList.toggle('is-active', b.dataset.createTtl === state.uiRefs.createTtl);
    });
    const hint = document.getElementById('create-ttl-hint');
    if (hint) hint.textContent = t('ttl.hint_' + state.uiRefs.createTtl);
}

function openTtlModal(addressId) {
    const addr = state.addresses.find((a) => a.id === addressId);
    if (!addr) return;
    state.uiRefs.ttlTargetAddressId = addressId;
    state.uiRefs.ttlSelectedPreset = addr.ttlPreset || '24h';
    document.getElementById('ttl-modal-address').textContent = addr.fullAddress;
    syncEditTtlUi();
    document.getElementById('ttl-modal').hidden = false;
}

function syncEditTtlUi() {
    document.querySelectorAll('[data-edit-ttl]').forEach((b) => {
        b.classList.toggle('is-active', b.dataset.editTtl === state.uiRefs.ttlSelectedPreset);
    });
    const preset = state.uiRefs.ttlSelectedPreset;
    const msMap = { '10m': 600e3, '1h': 3600e3, '24h': 86400e3, '7d': 604800e3 };
    const hintEl = document.getElementById('edit-ttl-hint');
    if (!hintEl) return;
    if (preset === 'never') {
        hintEl.textContent = t('ttl.hint_never');
    } else {
        const dt = new Date(Date.now() + (msMap[preset] || 86400e3));
        hintEl.textContent = t('ttl.expiresExact', { date: formatLocalDateTime(dt.toISOString()) });
    }
}

function openCommandPalette() {
    const modal = document.getElementById('cmd-modal');
    const input = document.getElementById('cmd-input');
    if (!modal || !input) return;
    input.value = '';
    state.uiRefs.cmdSelectedIndex = 0;
    renderCommands();
    modal.hidden = false;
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
            id: 'manual',
            label: t('commands.createManual'),
            shortcut: '',
            icon: 'plus',
            run: () => openCreateModal('manual'),
        },
        {
            id: 'all',
            label: t('commands.goAllInbox'),
            shortcut: '',
            icon: 'inbox',
            run: () => selectScope('all'),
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
            run: () => document.getElementById('search-input')?.focus(),
        },
        {
            id: 'settings',
            label: t('commands.openSettings'),
            shortcut: '',
            icon: 'settings',
            run: () => {
                const btn = document.getElementById('open-settings-btn');
                if (btn) openSettingsPopover(btn);
            },
        },
        {
            id: 'admin',
            label: t('commands.openAdmin'),
            shortcut: '',
            icon: 'sliders-horizontal',
            run: () => openAdminView('overview'),
        },
    ];
}

function renderCommands() {
    const q = (document.getElementById('cmd-input')?.value || '').trim().toLowerCase();
    const list = getCommands().filter((c) => !q || c.label.toLowerCase().includes(q));
    if (state.uiRefs.cmdSelectedIndex >= list.length) state.uiRefs.cmdSelectedIndex = 0;
    const container = document.getElementById('cmd-list');
    if (!container) return;

    container.innerHTML = list
        .map(
            (c, i) => `
            <button type="button" class="cmd-item ${i === state.uiRefs.cmdSelectedIndex ? 'is-selected' : ''}" data-run-cmd="${c.id}">
                <span class="cmd-item-left">${iconSvg(c.icon, 'icon-sm')}<span>${escapeHtml(c.label)}</span></span>
                ${c.shortcut ? `<span class="cmd-shortcut">${c.shortcut}</span>` : ''}
            </button>
        `
        )
        .join('');
}

async function updateOwnerSetting(patch) {
    if (patch.theme) applyTheme(patch.theme);
    if (patch.locale) applyLocale(patch.locale);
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
            renderWorkspaceShell(root, state);
            bindWorkspaceEvents();
            setMobileView(state.mobileView, false);
            renderAddressesPane(state);
            renderListPane(state);
            renderReaderPane(state, resolveTheme(state.settings.theme), state.selectedMessageDetail?._hydratedHtml || null);
            applyWorkspaceViewUi();
        }
        showToast(t('settings.savedToast'));
    } catch (err) {
        showToast(translateApiError(err));
    }
}

async function handleQuickRandomCreate() {
    try {
        const res = await api.createAddress({
            random: true,
            ttlPreset: state.settings.defaultTtl || '24h',
        });
        const addr = res.address;
        state.addressTab = 'active';
        await selectScope(addr.id);
        await copyToClipboard(addr.fullAddress, t('addresses.createdCopied'));
    } catch (err) {
        showToast(translateApiError(err));
    }
}

async function selectScope(scope) {
    if (state.view === 'admin') {
        state.view = 'inbox';
        history.replaceState(null, '', window.location.pathname + window.location.search);
        applyWorkspaceViewUi();
    }
    state.selectedScope = scope;
    state.filters.spamOnly = scope === 'spam';
    state.filters.page = 1;
    state.selectedMessageId = null;
    state.selectedMessageDetail = null;
    state.dismissedOtpMessageId = null;
    await refreshAll({ isPoll: false });
    if (isMobileViewport()) {
        setMobileView('inbox');
    }
}

function bindWorkspaceEvents() {
    attachReaderWrapHeightPersistence();
    document.getElementById('all-inbox-btn')?.addEventListener('click', () => selectScope('all'));
    document.getElementById('spam-folder-btn')?.addEventListener('click', () => selectScope('spam'));
    document.getElementById('offline-retry-btn')?.addEventListener('click', () => refreshAll({ isPoll: false }));
    document.getElementById('open-create-btn')?.addEventListener('click', () => openCreateModal('random'));
    document.getElementById('quick-random-btn')?.addEventListener('click', () => handleQuickRandomCreate());
    document.getElementById('open-cmd-btn')?.addEventListener('click', () => openCommandPalette());
    document.getElementById('open-settings-btn')?.addEventListener('click', (e) => {
        e.stopPropagation();
        openSettingsPopover(e.currentTarget);
    });

    document.querySelectorAll('.rail-tab').forEach((btn) => {
        btn.addEventListener('click', () => {
            state.addressTab = btn.dataset.railTab;
            renderAddressesPane(state);
        });
    });

    document.getElementById('filter-category-select')?.addEventListener('change', (e) => {
        state.filters.category = e.target.value || 'all';
        state.filters.page = 1;
        refreshAll({ isPoll: false });
    });

    document.getElementById('filter-unread-btn')?.addEventListener('click', () => {
        state.filters.unreadOnly = !state.filters.unreadOnly;
        state.filters.page = 1;
        refreshAll({ isPoll: false });
    });
    document.getElementById('filter-pinned-btn')?.addEventListener('click', () => {
        state.filters.pinnedOnly = !state.filters.pinnedOnly;
        state.filters.page = 1;
        refreshAll({ isPoll: false });
    });
    document.getElementById('filter-files-btn')?.addEventListener('click', () => {
        state.filters.attachmentsOnly = !state.filters.attachmentsOnly;
        state.filters.page = 1;
        refreshAll({ isPoll: false });
    });

    const handleSearchInput = (val) => {
        state.filters.search = val;
        state.filters.page = 1;
        clearTimeout(searchDebounce);
        searchDebounce = setTimeout(() => refreshAll({ isPoll: false }), 220);
    };
    document.getElementById('search-input')?.addEventListener('input', (e) => {
        const mob = document.getElementById('mobile-search-input');
        if (mob) mob.value = e.target.value;
        handleSearchInput(e.target.value);
    });
    document.getElementById('mobile-search-input')?.addEventListener('input', (e) => {
        const desk = document.getElementById('search-input');
        if (desk) desk.value = e.target.value;
        handleSearchInput(e.target.value);
    });

    document.getElementById('page-prev-btn')?.addEventListener('click', () => {
        if (state.filters.page > 1) {
            state.filters.page--;
            refreshAll({ isPoll: false });
        }
    });
    document.getElementById('page-next-btn')?.addEventListener('click', () => {
        if (state.filters.page < state.messagesResult.totalPages) {
            state.filters.page++;
            refreshAll({ isPoll: false });
        }
    });

    document.getElementById('mobile-back-btn')?.addEventListener('click', () => {
        if (state.mobileView === 'reader') setMobileView('inbox');
        else if (state.mobileView === 'inbox') setMobileView('addresses');
    });

    document.getElementById('create-modal-submit')?.addEventListener('click', async () => {
        const localPart = document.getElementById('manual-local-input')?.value.trim() || '';
        const siteDomain = document.getElementById('site-domain-input')?.value.trim() || '';
        try {
            const res = await api.createAddress({
                random: state.uiRefs.createMode === 'random',
                localPart: state.uiRefs.createMode === 'manual' ? localPart : null,
                siteDomain: siteDomain || null,
                ttlPreset: state.uiRefs.createTtl,
            });
            document.getElementById('create-modal').hidden = true;
            document.getElementById('manual-local-input').value = '';
            document.getElementById('site-domain-input').value = '';
            state.addressTab = 'active';
            await selectScope(res.address.id);
            await copyToClipboard(res.address.fullAddress, t('addresses.createdCopied'));
        } catch (err) {
            showToast(translateApiError(err));
        }
    });

    document.getElementById('ttl-modal-submit')?.addEventListener('click', async () => {
        const id = state.uiRefs.ttlTargetAddressId;
        if (!id) return;
        try {
            await api.updateAddressTtl(id, state.uiRefs.ttlSelectedPreset);
            document.getElementById('ttl-modal').hidden = true;
            showToast(t('addresses.ttlUpdated'));
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
    });

    document.getElementById('delete-address-confirm-btn')?.addEventListener('click', async () => {
        const id = state.uiRefs.deleteTargetAddressId;
        if (!id) return;
        try {
            const res = await api.deleteAddress(id);
            document.getElementById('delete-address-modal').hidden = true;
            if (state.selectedScope === id) {
                state.selectedScope = 'all';
                state.selectedMessageId = null;
                state.selectedMessageDetail = null;
            }
            showToast(t('addresses.deletedToast', { pinned: res.preservedPinnedMessages }));
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
    });

    document.getElementById('password-modal-form')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const errBox = document.getElementById('password-modal-error');
        const currentPw = document.getElementById('pw-current').value;
        const newPw = document.getElementById('pw-new').value;
        try {
            const res = await api.changePassword(currentPw, newPw);
            setCsrfToken(res.csrfToken);
            document.getElementById('password-modal').hidden = true;
            e.target.reset();
            errBox.hidden = true;
            showToast(t('auth.passwordUpdated'));
        } catch (err) {
            errBox.textContent = translateApiError(err);
            errBox.hidden = false;
        }
    });

    document.getElementById('cmd-input')?.addEventListener('input', () => {
        state.uiRefs.cmdSelectedIndex = 0;
        renderCommands();
    });

    initSplitter('splitter-rail', '--rail-w', 250, 380, () => state.railWidth, (w) => {
        state.railWidth = w;
        saveUiPref(PREF_KEYS.RAIL_W, w);
    });
    initSplitter('splitter-list', '--list-w', 340, 540, () => state.listWidth, (w) => {
        state.listWidth = w;
        saveUiPref(PREF_KEYS.LIST_W, w);
    });
}

function initSplitter(splitterId, cssVar, minW, maxW, getStart, onSave) {
    const splitter = document.getElementById(splitterId);
    if (!splitter) return;
    splitter.addEventListener('pointerdown', (e) => {
        if (window.matchMedia('(max-width: 1180px)').matches) return;
        e.preventDefault();
        splitter.classList.add('is-dragging');
        const startX = e.clientX;
        const startWidth = getStart();
        let latest = startWidth;

        const onMove = (ev) => {
            latest = clampWidth(startWidth + (ev.clientX - startX), minW, maxW, startWidth);
            document.documentElement.style.setProperty(cssVar, `${latest}px`);
        };
        const onUp = () => {
            splitter.classList.remove('is-dragging');
            onSave(latest);
            applyReaderWidthUi(state);
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
        };
        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
    });
}

// Global delegated click/keyboard handlers bound once on document
document.addEventListener('click', async (e) => {
    if (!state.authenticated) return;

    const target = e.target;
    if (
        !target.closest('.popover-menu') &&
        !target.closest('#open-settings-btn') &&
        !target.closest('[data-open-addr-menu]') &&
        !target.closest('#reader-view-menu-btn') &&
        !target.closest('#reader-more-menu-btn')
    ) {
        closeAllPopovers();
    }

    const closeModal = target.closest('[data-close-modal]');
    if (closeModal) {
        document.getElementById(closeModal.dataset.closeModal).hidden = true;
        return;
    }
    if (target.classList.contains('modal-backdrop')) {
        target.hidden = true;
        return;
    }

    const setLocaleBtn = target.closest('[data-set-locale]');
    if (setLocaleBtn) {
        closeAllPopovers();
        await updateOwnerSetting({ locale: setLocaleBtn.dataset.setLocale });
        return;
    }
    const setThemeBtn = target.closest('[data-set-theme]');
    if (setThemeBtn) {
        await updateOwnerSetting({ theme: setThemeBtn.dataset.setTheme });
        const pop = document.getElementById('settings-popover');
        if (pop && !pop.hidden) {
            document.querySelectorAll('[data-set-theme]').forEach((b) => {
                b.classList.toggle('is-active', b.dataset.setTheme === state.settings.theme);
            });
        }
        return;
    }

    const setDensityBtn = target.closest('[data-set-density]');
    if (setDensityBtn) {
        await updateOwnerSetting({ density: setDensityBtn.dataset.setDensity });
        const pop = document.getElementById('settings-popover');
        if (pop && !pop.hidden) {
            document.querySelectorAll('[data-set-density]').forEach((b) => {
                b.classList.toggle('is-active', b.dataset.setDensity === state.settings.density);
            });
        }
        return;
    }

    if (target.closest('#toggle-sound-btn')) {
        const next = !state.settings.soundEnabled;
        await updateOwnerSetting({ soundEnabled: next });
        document.getElementById('toggle-sound-btn')?.setAttribute('aria-pressed', next ? 'true' : 'false');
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
        document.getElementById('toggle-desktop-btn')?.setAttribute('aria-pressed', next ? 'true' : 'false');
        return;
    }

    if (target.closest('#menu-admin-btn')) {
        closeAllPopovers();
        await openAdminView(state.adminTab || 'overview');
        return;
    }

    if (target.closest('#admin-back-btn')) {
        await returnToInboxView();
        return;
    }

    if (target.closest('#admin-refresh-btn')) {
        await loadAdminData();
        return;
    }

    const adminTabBtn = target.closest('[data-admin-tab]');
    if (adminTabBtn) {
        await openAdminView(adminTabBtn.dataset.adminTab);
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
        const nextPage = Math.max(1, Number(logsPageBtn.dataset.logsPage || 1));
        state.adminData = {
            ...state.adminData,
            logsFilter: { ...(state.adminData?.logsFilter || {}), page: nextPage },
        };
        await refreshAdminLogs();
        return;
    }

    const auditPageBtn = target.closest('[data-audit-page]');
    if (auditPageBtn) {
        const nextAuditPage = Math.max(1, Number(auditPageBtn.dataset.auditPage || 1));
        state.adminData = {
            ...state.adminData,
            logsFilter: { ...(state.adminData?.logsFilter || {}), auditPage: nextAuditPage },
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
        document.querySelectorAll('[data-quota-preset-gib]').forEach((b) => {
            b.classList.toggle('is-active', b === quotaPresetBtn);
        });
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
            document.getElementById('backup-restore-modal').hidden = true;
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
            document.getElementById('backup-restore-modal').hidden = true;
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
        return;
    }

    if (target.closest('#menu-change-pw-btn')) {
        closeAllPopovers();
        document.getElementById('password-modal').hidden = false;
        document.getElementById('pw-current')?.focus();
        return;
    }

    if (target.closest('#menu-logout-btn')) {
        closeAllPopovers();
        try {
            await api.logout();
        } catch {
            // Proceed clearing client state even on network drop
        }
        const fresh = await api.getSession().catch(() => null);
        if (fresh?.loginCsrf) setLoginCsrfToken(fresh.loginCsrf);
        showLoginScreen();
        showToast(t('auth.loggedOut'));
        return;
    }

    const copyAddr = target.closest('[data-copy-address]');
    if (copyAddr) {
        e.stopPropagation();
        closeAllPopovers();
        await copyToClipboard(copyAddr.dataset.copyAddress, t('addresses.addressCopied'));
        return;
    }

    const openAddrMenu = target.closest('[data-open-addr-menu]');
    if (openAddrMenu) {
        e.stopPropagation();
        openAddressMenuPopover(openAddrMenu, Number(openAddrMenu.dataset.openAddrMenu));
        return;
    }

    const openTtl = target.closest('[data-open-ttl-modal]');
    if (openTtl) {
        closeAllPopovers();
        openTtlModal(Number(openTtl.dataset.openTtlModal));
        return;
    }

    const togglePause = target.closest('[data-toggle-pause]');
    if (togglePause) {
        closeAllPopovers();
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
        closeAllPopovers();
        const id = Number(openDelAddr.dataset.openDeleteAddr);
        const addr = state.addresses.find((a) => a.id === id);
        if (!addr) return;
        state.uiRefs.deleteTargetAddressId = id;
        document.getElementById('delete-address-warning').textContent = t('addresses.deleteWarning', {
            address: addr.fullAddress,
        });
        document.getElementById('delete-address-modal').hidden = false;
        return;
    }

    const selectAddr = target.closest('[data-select-address]');
    if (selectAddr) {
        await selectScope(Number(selectAddr.dataset.selectAddress));
        return;
    }

    const addrCard = !target.closest('button') ? target.closest('[data-address-id]') : null;
    if (addrCard) {
        await selectScope(Number(addrCard.dataset.addressId));
        return;
    }

    const inlineOtp = target.closest('[data-inline-otp]');
    if (inlineOtp) {
        e.stopPropagation();
        await copyToClipboard(inlineOtp.dataset.inlineOtp, t('list.otpCopied'));
        return;
    }

    if (target.closest('#otp-strip-dismiss-btn')) {
        state.dismissedOtpMessageId = Number(target.closest('#otp-strip-dismiss-btn').dataset.otpMsgId);
        renderListPane(state);
        return;
    }

    const selectMsg = target.closest('[data-select-message]');
    if (selectMsg) {
        await openMessage(Number(selectMsg.dataset.selectMessage), { markRead: true, navigateMobile: true });
        return;
    }

    if (target.closest('#reset-filters-btn')) {
        state.filters = { category: 'all', unreadOnly: false, pinnedOnly: false, attachmentsOnly: false, spamOnly: state.selectedScope === 'spam', search: '', page: 1 };
        const s1 = document.getElementById('search-input');
        const s2 = document.getElementById('mobile-search-input');
        if (s1) s1.value = '';
        if (s2) s2.value = '';
        await refreshAll({ isPoll: false });
        return;
    }

    if (target.closest('#reader-pin-btn') && state.selectedMessageDetail) {
        const msg = state.selectedMessageDetail;
        const nextPin = !msg.isPinned;
        try {
            const res = await api.setMessagePinned(msg.id, nextPin);
            res.message._hydratedHtml = msg._hydratedHtml ?? null;
            state.selectedMessageDetail = res.message;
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

    if (target.closest('#reader-unread-btn') && state.selectedMessageDetail) {
        closeAllPopovers();
        const msg = state.selectedMessageDetail;
        const nextRead = !msg.isRead;
        try {
            await api.setMessageRead(msg.id, nextRead);
            msg.isRead = nextRead;
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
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
        const msgId = state.selectedMessageId;
        if (msgId) clearSavedReaderHeight(msgId);
        if (wrap) {
            delete wrap.dataset.customHeight;
            wrap.dataset.programmaticStamp = String(Date.now());
            const autoH = wrap.dataset.autoHeight || `${estimateHtmlFrameHeight(state.selectedMessageDetail?._hydratedHtml || state.selectedMessageDetail?.htmlSanitized || '', state.settings.readerWidth === 'full')}px`;
            wrap.style.height = autoH;
        }
        return;
    }

    if (target.closest('#reader-width-toggle-btn')) {
        await toggleReaderWidth();
        return;
    }

    if (target.closest('#reader-spam-btn') && state.selectedMessageDetail) {
        closeAllPopovers();
        const msg = state.selectedMessageDetail;
        const nextSpam = !msg.isSpam;
        try {
            await api.setMessageSpam(msg.id, nextSpam);
            showToast(t(nextSpam ? 'reader.markedSpamToast' : 'reader.rescuedSpamToast'));
            state.selectedMessageId = null;
            state.selectedMessageDetail = null;
            if (isMobileViewport()) setMobileView('inbox');
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    if (target.closest('#headers-toggle-btn')) {
        state.showTechDetails = !state.showTechDetails;
        renderReaderPane(state, resolveTheme(state.settings.theme), state.selectedMessageDetail?._hydratedHtml || null);
        return;
    }

    if (target.closest('#reader-delete-btn') && state.selectedMessageDetail) {
        closeAllPopovers();
        const msgId = state.selectedMessageDetail.id;
        try {
            await api.deleteMessage(msgId);
            clearSavedReaderHeight(msgId);
            state.selectedMessageId = null;
            state.selectedMessageDetail = null;
            showToast(t('reader.deletedToast'));
            if (isMobileViewport()) setMobileView('inbox');
            await refreshAll({ isPoll: false });
        } catch (err) {
            showToast(translateApiError(err));
        }
        return;
    }

    const createModeBtn = target.closest('[data-create-mode]');
    if (createModeBtn) {
        state.uiRefs.createMode = createModeBtn.dataset.createMode;
        syncCreateModalUi();
        return;
    }
    const createTtlBtn = target.closest('[data-create-ttl]');
    if (createTtlBtn) {
        state.uiRefs.createTtl = createTtlBtn.dataset.createTtl;
        syncCreateModalUi();
        return;
    }
    const editTtlBtn = target.closest('[data-edit-ttl]');
    if (editTtlBtn) {
        state.uiRefs.ttlSelectedPreset = editTtlBtn.dataset.editTtl;
        syncEditTtlUi();
        return;
    }

    const runCmd = target.closest('[data-run-cmd]');
    if (runCmd) {
        document.getElementById('cmd-modal').hidden = true;
        const cmd = getCommands().find((c) => c.id === runCmd.dataset.runCmd);
        if (cmd) cmd.run();
    }
});

document.addEventListener('change', async (e) => {
    if (e.target.id === 'settings-default-ttl') {
        await updateOwnerSetting({ defaultTtl: e.target.value });
    } else if (e.target.id === 'settings-ui-scale') {
        await updateOwnerSetting({ uiScale: e.target.value });
    }
});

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

        try {
            const res = await api.adminUpdateStoragePolicy({
                quotaBytes,
                warningThresholdPercent,
                criticalThresholdPercent,
                diskReserveBytes,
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
            if (res.csrfToken) {
                setCsrfToken(res.csrfToken);
            }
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
    const modal = document.getElementById('backup-restore-modal');
    const body = document.getElementById('backup-restore-modal-body');
    if (!modal || !body) return;
    const c = preview.counts || {};
    const complete = preview.completenessVerified !== false;
    const warnings = preview.warnings || [];
    const integrityStatus = String(
        preview.integrityCheckStatus || (preview.bytesIntegrityVerified ? 'passed' : 'pending')
    );
    const integrityBadgeClass = integrityStatus === 'passed'
        ? 'is-ok'
        : integrityStatus === 'failed'
            ? 'is-danger'
            : 'is-muted';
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
                <div class="admin-kv-row"><span>Contents</span><span>${Number(c.addresses || 0)} addr · ${Number(c.messages || 0)} msg · ${Number(c.attachments || 0)} att</span></div>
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
    modal.hidden = false;
}

window.addEventListener('hashchange', async () => {
    if (!state.authenticated) return;
    const h = window.location.hash || '';
    if (h.startsWith('#admin')) {
        const seg = h.replace(/^#admin\/?/, '').split('/')[0] || 'overview';
        await openAdminView(ADMIN_TABS.some((x) => x.id === seg) ? seg : 'overview', false);
    } else if (state.view === 'admin') {
        await returnToInboxView(false);
    }
});

window.addEventListener('popstate', (e) => {
    if (state.authenticated && isMobileViewport() && e.state?.mobileView) {
        setMobileView(e.state.mobileView, false);
    }
});

document.addEventListener('keydown', (e) => {
    if (!state.authenticated) return;

    const tag = document.activeElement?.tagName;
    const isTyping = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT';

    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        openCommandPalette();
        return;
    }

    if (e.key === 'Escape') {
        const hadPopover = ['settings-popover', 'address-menu-popover', 'reader-view-popover', 'reader-more-popover'].some(
            (id) => !document.getElementById(id)?.hidden
        );
        closeAllPopovers(hadPopover);
        if (hadPopover) return;
        for (const id of ['cmd-modal', 'create-modal', 'ttl-modal', 'delete-address-modal', 'password-modal', 'backup-restore-modal']) {
            const el = document.getElementById(id);
            if (el && !el.hidden) {
                el.hidden = true;
                return;
            }
        }
        if (isTyping) document.activeElement.blur();
        return;
    }

    const openMenu = ['reader-view-popover', 'reader-more-popover', 'address-menu-popover']
        .map((id) => document.getElementById(id))
        .find((el) => el && !el.hidden);
    if (openMenu) {
        const items = Array.from(openMenu.querySelectorAll('[role="menuitem"], [role="menuitemradio"]'));
        if (items.length > 0 && ['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(e.key)) {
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

    const cmdModal = document.getElementById('cmd-modal');
    if (cmdModal && !cmdModal.hidden) {
        const q = (document.getElementById('cmd-input')?.value || '').trim().toLowerCase();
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
            cmdModal.hidden = true;
            list[state.uiRefs.cmdSelectedIndex].run();
        }
        return;
    }

    if (isTyping) return;

    if (e.key === '/') {
        e.preventDefault();
        document.getElementById('search-input')?.focus();
    } else if (e.key.toLowerCase() === 'n') {
        e.preventDefault();
        openCreateModal('random');
    } else if (e.key.toLowerCase() === 'c') {
        const addr = state.addresses.find((a) => a.id === state.selectedScope);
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
        openMessage(items[nextIdx].id, { markRead: true, navigateMobile: false });
    } else if (e.key === 'Enter' && document.activeElement?.dataset?.selectMessage) {
        e.preventDefault();
        openMessage(Number(document.activeElement.dataset.selectMessage), { markRead: true, navigateMobile: true });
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

boot();
