import { EXT_CONFIG } from '../shared/config.js';
import { formatUtcToLocal, tr } from '../shared/i18n.js';
import { getBrowserApi } from '../shared/storage.js';
import { applyPopupThemeAndScale } from '../shared/theme.js';

const api = getBrowserApi();
const root = document.getElementById('popupRoot');

const ui = {
    state: null,
    showSettings: false,
    showPicker: false,
    pickerQuery: '',
    localPart: '',
    selectedDomain: '',
    selectedTtl: '',
    selectedCollection: 'auto',
    creating: false,
    pendingIdemKey: null,
    clipboardFallbackValue: '',
    toastText: '',
    pairTimer: null,
};

function esc(v) {
    return String(v ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function t(key) {
    return tr(ui.state?.prefs?.locale || 'en', key);
}

function formatBytes(bytes) {
    const n = Number(bytes) || 0;
    if (n < 1024) return `${n} B`;
    if (n < 1048576) return `${(n / 1024).toFixed(1)} KiB`;
    if (n < 1073741824) return `${(n / 1048576).toFixed(1)} MiB`;
    return `${(n / 1073741824).toFixed(2)} GiB`;
}

function showInlineToast(msg) {
    ui.toastText = msg;
    render();
    setTimeout(() => {
        if (ui.toastText === msg) {
            ui.toastText = '';
            render();
        }
    }, 3000);
}

async function copySafe(text, successMsg) {
    try {
        await navigator.clipboard.writeText(text);
        ui.clipboardFallbackValue = '';
        showInlineToast(successMsg);
        return true;
    } catch {
        ui.clipboardFallbackValue = text;
        render();
        return false;
    }
}

async function sendBg(type, extra = {}) {
    return api.runtime.sendMessage({ type, ...extra });
}

async function loadState({ refreshNetwork = false } = {}) {
    const res = await sendBg('popup:getState');
    if (res?.ok) {
        ui.state = res;
        applyPopupThemeAndScale(res.prefs?.theme || 'dark', res.prefs?.uiScale || '100', res.prefs?.locale || 'en');
        syncFormDefaults();
        render();
    }
    if (ui.state?.pairing) {
        startPairPollingLoop();
    } else {
        stopPairPollingLoop();
    }
    if (refreshNetwork && ui.state?.creds) {
        const ref = await sendBg('popup:refresh');
        if (ref?.ok) {
            await loadState({ refreshNetwork: false });
        } else if (ref && !ref.ok) {
            await loadState({ refreshNetwork: false });
        }
    }
}

function syncFormDefaults() {
    const cache = ui.state?.cache;
    const domains = Array.isArray(cache?.domains) ? cache.domains : [];
    const domainNames = domains.map((d) => d.domain);
    if (!ui.selectedDomain || !domainNames.includes(ui.selectedDomain)) {
        const prefDom = cache?.me?.preferences?.defaultDomain;
        ui.selectedDomain = domainNames.includes(prefDom) ? prefDom : (domainNames[0] || '');
    }
    const enabledTtls = cache?.me?.capabilities?.enabledTtlPresets || ['10m', '1h', '24h', '7d', 'never'];
    if (!ui.selectedTtl || !enabledTtls.includes(ui.selectedTtl)) {
        const prefTtl = cache?.me?.capabilities?.defaultTtlPreset || '24h';
        ui.selectedTtl = enabledTtls.includes(prefTtl) ? prefTtl : enabledTtls[0];
    }
}

function startPairPollingLoop() {
    if (ui.pairTimer) return;
    ui.pairTimer = setInterval(async () => {
        const res = await sendBg('popup:pairPollNow').catch(() => null);
        if (!res?.ok) return;
        const fresh = await sendBg('popup:getState').catch(() => null);
        if (fresh?.ok) {
            ui.state = fresh;
            applyPopupThemeAndScale(fresh.prefs?.theme || 'dark', fresh.prefs?.uiScale || '100', fresh.prefs?.locale || 'en');
            if (!fresh.pairing) {
                stopPairPollingLoop();
                syncFormDefaults();
            }
            render();
        }
    }, 1500);
}

function stopPairPollingLoop() {
    if (ui.pairTimer) {
        clearInterval(ui.pairTimer);
        ui.pairTimer = null;
    }
}

function errorTextForCode(code) {
    const dictErr = t(`errors.${code}`);
    if (dictErr && !dictErr.startsWith('errors.')) return dictErr;
    return t('errors.GENERIC');
}

function renderTopBar() {
    const st = ui.state;
    const connected = Boolean(st?.creds);
    const origin = st?.config?.origin || EXT_CONFIG.origin;

    return `
        <header class="top-bar">
            <div class="brand-mark">
                <svg viewBox="0 0 32 32" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 5v22h22M12 5l8 14L28 5"/></svg>
                <span>${esc(t('appName'))}</span>
                ${st?.config?.isDevBuild ? '<span class="chip">DEV</span>' : ''}
            </div>
            <div class="spacer"></div>
            <button type="button" class="icon-btn open-web-btn" id="openWebBtn" data-origin="${esc(origin)}" title="${esc(t('openApp'))}" aria-label="${esc(t('openApp'))}">
                <svg class="ext-icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
                <span class="open-web-label">${esc(t('openApp'))}</span>
            </button>
            <button type="button" class="icon-btn settings-gear-btn" id="toggleSettingsBtn" aria-expanded="${ui.showSettings ? 'true' : 'false'}" aria-label="${esc(t('settingsTitle'))}" title="${esc(t('settingsTitle'))}">⚙</button>
        </header>
        ${connected ? `<div class="section" style="padding-top:6px;padding-bottom:6px;flex-direction:row;align-items:center;justify-content:space-between;"><span class="small muted">${esc(t('connectedAs'))} <strong class="mono" style="color:var(--text)">${esc(st.creds.username)}</strong></span><button type="button" class="outline-btn btn-sm" id="refreshBtn" aria-label="${esc(t('retryBtn'))}" title="${esc(t('retryBtn'))}">↻</button></div>` : ''}
    `;
}

function renderSettingsPanel() {
    const prefs = ui.state?.prefs || {};
    const connected = Boolean(ui.state?.creds);
    const locale = prefs.locale || 'en';
    const theme = prefs.theme || 'dark';
    const scale = String(prefs.uiScale || '100');

    return `
        <section class="section">
            <div class="section-head">
                <span class="section-title">${esc(t('settingsTitle'))}</span>
                <button type="button" class="outline-btn btn-sm" id="closeSettingsBtn">✕</button>
            </div>
            <div>
                <div class="small muted" style="margin-bottom:4px;">${esc(t('themeLabel'))}</div>
                <div class="segmented">
                    <button type="button" class="seg-btn ${theme === 'dark' ? 'is-active' : ''}" data-pref-theme="dark">${esc(t('themeDark'))}</button>
                    <button type="button" class="seg-btn ${theme === 'light' ? 'is-active' : ''}" data-pref-theme="light">${esc(t('themeLight'))}</button>
                    <button type="button" class="seg-btn ${theme === 'system' ? 'is-active' : ''}" data-pref-theme="system">${esc(t('themeSystem'))}</button>
                </div>
            </div>
            <div class="form-row-2">
                <div>
                    <div class="small muted" style="margin-bottom:4px;">${esc(t('localeLabel'))}</div>
                    <div class="segmented two">
                        <button type="button" class="seg-btn ${locale === 'en' ? 'is-active' : ''}" data-pref-locale="en">EN</button>
                        <button type="button" class="seg-btn ${locale === 'ru' ? 'is-active' : ''}" data-pref-locale="ru">RU</button>
                    </div>
                </div>
                <div>
                    <div class="small muted" style="margin-bottom:4px;">${esc(t('scaleLabel'))}</div>
                    <select id="prefScaleSelect" class="select">
                        ${['90', '100', '110', '125', '150'].map((s) => `<option value="${s}" ${scale === s ? 'selected' : ''}>${s}%</option>`).join('')}
                    </select>
                </div>
            </div>
            <label class="toggle-line small">
                <input type="checkbox" id="prefNotifyToggle" ${prefs.notificationsEnabled ? 'checked' : ''}>
                <span>${esc(t('notifyLabel'))}</span>
            </label>
            <label class="toggle-line small">
                <input type="checkbox" id="prefNotifyPreviewToggle" ${prefs.notificationPreviewEnabled ? 'checked' : ''} ${!prefs.notificationsEnabled ? 'disabled' : ''}>
                <span>${esc(t('notifyPreviewLabel'))}</span>
            </label>
            <p class="small muted" style="margin:0;">${esc(t('shortcutsHint'))}</p>
            ${
                connected
                    ? `<button type="button" class="danger-btn" id="disconnectBtn">${esc(t('disconnectBtn'))}</button>`
                    : ''
            }
        </section>
    `;
}

function renderSyncing() {
    const version = ui.state?.config?.clientVersion || '1.0.2';
    return `
        <div class="pair-box">
            <strong>${esc(t('syncingTitle'))}</strong>
            <p class="small muted" style="margin:0;">${esc(t('syncingDesc'))}</p>
            <div class="ext-actions-row">
                <button type="button" class="outline-btn btn-sm" id="retrySyncBtn">${esc(t('retryBtn'))}</button>
                <button type="button" class="danger-btn btn-sm" id="disconnectBtn">${esc(t('disconnectBtn'))}</button>
            </div>
        </div>
        <footer class="footer-bar">
            <span class="mono">...</span>
            <span class="mono">v${esc(version)}</span>
        </footer>
    `;
}

function renderSyncError() {
    const syncErr = ui.state?.sync?.lastErrorCode || 'GENERIC';
    const version = ui.state?.config?.clientVersion || '1.0.2';
    return `
        <div class="pair-box">
            <strong>${esc(t('syncErrorTitle'))}</strong>
            <div class="notice is-danger"><span>${esc(errorTextForCode(syncErr))}</span></div>
            <p class="small muted" style="margin:0;">${esc(t('retrySyncHint'))}</p>
            <div class="ext-actions-row">
                <button type="button" class="primary-btn btn-sm" id="retrySyncBtn">${esc(t('retryBtn'))}</button>
                <button type="button" class="danger-btn btn-sm" id="disconnectBtn">${esc(t('disconnectBtn'))}</button>
            </div>
        </div>
        <footer class="footer-bar">
            <span>${esc(t('syncErrorTitle'))}</span>
            <span class="mono">v${esc(version)}</span>
        </footer>
    `;
}

function renderDisconnected() {
    const syncErr = ui.state?.sync?.lastErrorCode;
    return `
        <div class="pair-box">
            ${syncErr ? `<div class="notice is-danger"><span>${esc(errorTextForCode(syncErr))}</span></div>` : ''}
            <strong>${esc(t('disconnectedTitle'))}</strong>
            <p class="small muted" style="margin:0;">${esc(t('disconnectedDesc'))}</p>
            <button type="button" class="primary-btn" id="connectBtn">${esc(t('connectBtn'))}</button>
        </div>
    `;
}

function renderConnecting() {
    const p = ui.state.pairing;
    return `
        <div class="pair-box">
            <strong>${esc(t('connectingTitle'))}</strong>
            <p class="small muted" style="margin:0;">${esc(t('connectingDesc'))}</p>
            <div class="pair-code mono">${esc(p.userCode)}</div>
            <button type="button" class="primary-btn" id="pairOpenTabBtn">${esc(t('openVerifyPage'))}</button>
            <button type="button" class="outline-btn" id="pairCancelBtn">${esc(t('cancelPairBtn'))}</button>
        </div>
    `;
}

function renderConnected() {
    const st = ui.state;
    const cache = st.cache || {};
    const prefs = st.prefs || {};
    const sync = st.sync || {};
    const locale = prefs.locale || 'en';
    const addresses = Array.isArray(cache.addresses) ? cache.addresses : [];
    const activeAddrs = addresses.filter((a) => a.effectiveState === 'active');
    const currentAddr = activeAddrs.find((a) => Number(a.id) === Number(prefs.currentAddressId)) || activeAddrs[0] || null;
    const selectedAnyAddr = addresses.find((a) => Number(a.id) === Number(prefs.currentAddressId)) || null;
    const domains = Array.isArray(cache.domains) ? cache.domains : [];
    const collections = Array.isArray(cache.collections) ? cache.collections : [];
    const enabledTtls = cache.me?.capabilities?.enabledTtlPresets || ['10m', '1h', '24h', '7d', 'never'];
    const canRandom = cache.me?.capabilities?.allowRandomAddressGeneration !== false;
    const codes = Array.isArray(cache.codes) ? cache.codes : [];
    const latestCode = codes[0] || null;
    const messages = Array.isArray(cache.messages) ? cache.messages : [];
    const quotas = cache.me?.quotas || {};
    const origin = st.config?.origin || EXT_CONFIG.origin;

    const filteredPicker = addresses.filter((a) => {
        if (!ui.pickerQuery.trim()) return true;
        return String(a.fullAddress || '').toLowerCase().includes(ui.pickerQuery.trim().toLowerCase());
    });

    return `
        ${sync.lastErrorCode ? `<div class="section"><div class="notice is-warn"><span class="small">${esc(errorTextForCode(sync.lastErrorCode))}</span><button type="button" class="outline-btn btn-sm" id="retrySyncBtn">${esc(t('retryBtn'))}</button></div></div>` : ''}
        ${
            ui.clipboardFallbackValue
                ? `<div class="section"><div class="notice is-warn"><span class="small">${esc(t('copyFallbackWarn'))}</span><input type="text" class="input mono" readonly value="${esc(ui.clipboardFallbackValue)}" id="fallbackCopyInput"></div></div>`
                : ''
        }

        <section class="section">
            <div class="section-head">
                <span class="section-title">${esc(t('currentAddressLabel'))}</span>
                <button type="button" class="outline-btn btn-sm" id="togglePickerBtn">${esc(ui.showPicker ? '▲' : '▾')} ${esc(addresses.length)}</button>
            </div>
            ${
                selectedAnyAddr && selectedAnyAddr.effectiveState !== 'active'
                    ? `<div class="notice is-warn small">${esc(selectedAnyAddr.fullAddress)} — ${esc(t('pausedOrExpiredBadge'))}</div>`
                    : ''
            }
            ${
                currentAddr
                    ? `<div class="current-addr-row">
                           <div style="min-width:0;">
                               <div class="current-addr-value mono">${esc(currentAddr.fullAddress)}</div>
                               <div class="small muted">${esc(t(`ttlPresets.${currentAddr.ttlPreset}`) || currentAddr.ttlPreset)} · ${esc(currentAddr.collectionName || t('uncategorized'))}</div>
                           </div>
                           <button type="button" class="primary-btn btn-sm" id="copyCurrentBtn" data-copy-addr="${esc(currentAddr.fullAddress)}">${esc(t('copyAddress'))}</button>
                       </div>`
                    : `<div class="small muted">${esc(t('noAddresses'))}</div>`
            }
            ${
                ui.showPicker
                    ? `<div class="picker-panel">
                           <input type="search" class="input" id="pickerSearchInput" value="${esc(ui.pickerQuery)}" placeholder="${esc(t('pickAddress'))}">
                           ${filteredPicker
                               .map(
                                   (a) => `
                               <button type="button" class="picker-item ${Number(a.id) === Number(currentAddr?.id) ? 'is-selected' : ''}" data-pick-addr-id="${Number(a.id)}" ${a.effectiveState !== 'active' ? 'disabled' : ''}>
                                   <span class="mono small">${esc(a.fullAddress)}</span>
                                   <span class="chip">${esc(a.effectiveState === 'active' ? (t(`ttlPresets.${a.ttlPreset}`) || a.ttlPreset) : t('pausedOrExpiredBadge'))}</span>
                               </button>`
                               )
                               .join('')}
                       </div>`
                    : ''
            }
        </section>

        <section class="section">
            <span class="section-title">${esc(t('generateTitle'))}</span>
            ${
                domains.length === 0
                    ? `<div class="notice is-warn small">${esc(t('noDomains'))}</div>`
                    : `<form id="createAddrForm" style="display:flex;flex-direction:column;gap:6px;">
                           <div class="input-group">
                               <input type="text" id="createLocalInput" class="input mono" value="${esc(ui.localPart)}" placeholder="${esc(t('localPlaceholder'))}" autocomplete="off">
                               <button type="button" class="icon-btn" id="randomizeBtn" title="${esc(t('randomTooltip'))}" ${!canRandom ? 'disabled' : ''}>⇄</button>
                           </div>
                           <div class="form-row-2 domain-ttl-row">
                               <select id="createDomainSelect" class="select mono">
                                   ${domains.map((d) => `<option value="${esc(d.domain)}" ${d.domain === ui.selectedDomain ? 'selected' : ''}>@${esc(d.unicodeDomain || d.domain)}</option>`).join('')}
                               </select>
                               <select id="createTtlSelect" class="select">
                                   ${enabledTtls.map((p) => `<option value="${esc(p)}" ${p === ui.selectedTtl ? 'selected' : ''}>${esc(t(`ttlPresets.${p}`) || p)}</option>`).join('')}
                               </select>
                           </div>
                           <select id="createCollectionSelect" class="select">
                               <option value="auto" ${ui.selectedCollection === 'auto' ? 'selected' : ''}>${esc(t('collectionLabel'))}: ${esc(t('autoCollection'))}</option>
                               ${collections.map((c) => `<option value="${Number(c.id)}" ${String(ui.selectedCollection) === String(c.id) ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}
                               <option value="uncategorized" ${ui.selectedCollection === 'uncategorized' ? 'selected' : ''}>${esc(t('uncategorized'))}</option>
                           </select>
                           <button type="submit" class="primary-btn" id="createSubmitBtn" ${ui.creating || cache.canCreate === false ? 'disabled' : ''}>
                               ${esc(ui.creating ? t('creatingBtn') : t('createCopyBtn'))}
                           </button>
                       </form>`
            }
        </section>

        <section class="section">
            <span class="section-title">${esc(t('latestCodeTitle'))}</span>
            ${
                latestCode
                    ? `<div class="otp-banner">
                           <div style="min-width:0;">
                               <div class="otp-code-text mono">${esc(latestCode.otpCode)}</div>
                               <div class="small muted mono" style="overflow-wrap:anywhere;">${esc(latestCode.envelopeRecipient)}</div>
                               <div class="small muted">${esc(formatUtcToLocal(locale, latestCode.receivedAtUtc))}</div>
                           </div>
                           <button type="button" class="primary-btn btn-sm" id="copyLatestOtpBtn" data-copy-otp="${esc(latestCode.otpCode)}">${esc(t('copyCodeBtn'))}</button>
                       </div>`
                    : `<div class="small muted">${esc(t('noCodes'))}</div>`
            }
        </section>

        <section class="section" style="border-bottom:0;">
            <div class="section-head">
                <span class="section-title">${esc(t('recentMailTitle'))}</span>
                <div class="segmented two" style="width:auto;">
                    <button type="button" class="seg-btn ${prefs.filterCurrentOnly ? 'is-active' : ''}" data-filter-current="1">${esc(t('filterCurrentAddr'))}</button>
                    <button type="button" class="seg-btn ${!prefs.filterCurrentOnly ? 'is-active' : ''}" data-filter-current="0">${esc(t('filterAllAddrs'))}</button>
                </div>
            </div>
            ${
                messages.length === 0
                    ? `<div class="small muted">${esc(t('noMessages'))}</div>`
                    : `<div class="msg-list">
                           ${messages
                               .slice(0, 6)
                               .map(
                                   (m) => `
                               <div class="msg-row">
                                   <div class="msg-row-top">
                                       <span class="small muted" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(m.senderName || m.senderAddress)}</span>
                                       ${!m.isRead ? `<span class="chip is-accent">${esc(t('unreadBadge'))}</span>` : ''}
                                   </div>
                                   <div class="msg-subject">${esc(m.subject || '(no subject)')}</div>
                                   <div class="msg-row-top small muted">
                                       <span class="mono" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(m.envelopeRecipient)}</span>
                                       <span>${esc(formatUtcToLocal(locale, m.receivedAtUtc))}</span>
                                   </div>
                                   <div class="msg-row-top" style="margin-top:2px;">
                                       ${m.otpCode ? `<span class="chip is-accent mono">${esc(m.otpCode)}</span>` : '<span></span>'}
                                       <a class="outline-btn btn-sm" href="${esc(origin + (m.webPath || `/#mail?msg=${m.id}`))}" data-open-msg-url="${esc(origin + (m.webPath || `/#mail?msg=${m.id}`))}">${esc(t('openMessage'))}</a>
                                   </div>
                               </div>`
                               )
                               .join('')}
                       </div>`
            }
        </section>

        <footer class="footer-bar">
            <span>${esc(t('quotaUsed'))}: <strong class="mono">${esc(formatBytes(quotas.storageUsedBytes || 0))}</strong>${quotas.storageQuotaBytes ? ` / ${esc(formatBytes(quotas.storageQuotaBytes))}` : ''}</span>
            <span class="mono">v${esc(st.config?.clientVersion || '1.0.2')}</span>
        </footer>
    `;
}

const htmlParser = new DOMParser();

function setRootHtml(html) {
    const parsed = htmlParser.parseFromString(String(html), 'text/html');
    const nodes = Array.from(parsed.body.childNodes).map((n) => document.importNode(n, true));
    root.replaceChildren(...nodes);
}

function render() {
    if (!ui.state) {
        setRootHtml('<div class="pair-box muted">Loading...</div>');
        return;
    }

    let bodyHtml = '';
    if (ui.showSettings) {
        bodyHtml = renderSettingsPanel();
    } else if (ui.state.pairing) {
        bodyHtml = renderConnecting();
    } else if (!ui.state.creds) {
        bodyHtml = renderDisconnected();
    } else if (!ui.state.cache) {
        bodyHtml = (ui.state.sync?.syncStatus === 'error' && ui.state.sync?.lastErrorCode)
            ? renderSyncError()
            : renderSyncing();
    } else {
        bodyHtml = renderConnected();
    }

    setRootHtml(`
        ${renderTopBar()}
        ${ui.toastText ? `<div class="toast-inline" role="status">${esc(ui.toastText)}</div>` : ''}
        ${bodyHtml}
    `);
}

root.addEventListener('click', async (e) => {
    const target = e.target;
    if (!(target instanceof Element)) return;

    const webBtn = target.closest('#openWebBtn');
    if (webBtn) {
        const url = webBtn.dataset.origin || EXT_CONFIG.origin;
        await api.tabs?.create?.({ url });
        return;
    }

    const msgLink = target.closest('[data-open-msg-url]');
    if (msgLink) {
        e.preventDefault();
        await api.tabs?.create?.({ url: msgLink.dataset.openMsgUrl });
        return;
    }

    if (target.closest('#toggleSettingsBtn')) {
        ui.showSettings = !ui.showSettings;
        render();
        return;
    }
    if (target.closest('#closeSettingsBtn')) {
        ui.showSettings = false;
        render();
        return;
    }

    if (target.closest('#connectBtn')) {
        const res = await sendBg('popup:pairStart');
        await loadState({ refreshNetwork: false });
        if (!res?.ok) showInlineToast(t('errors.GENERIC'));
        return;
    }

    if (target.closest('#pairOpenTabBtn')) {
        await sendBg('popup:pairOpenTab');
        return;
    }
    if (target.closest('#pairCancelBtn')) {
        await sendBg('popup:pairCancel');
        await loadState({ refreshNetwork: false });
        return;
    }

    if (target.closest('#disconnectBtn')) {
        await sendBg('popup:disconnect');
        ui.showSettings = false;
        await loadState({ refreshNetwork: false });
        return;
    }

    if (target.closest('#refreshBtn') || target.closest('#retrySyncBtn')) {
        await loadState({ refreshNetwork: true });
        return;
    }

    if (target.closest('#togglePickerBtn')) {
        ui.showPicker = !ui.showPicker;
        render();
        if (ui.showPicker) document.getElementById('pickerSearchInput')?.focus();
        return;
    }

    const pickItem = target.closest('[data-pick-addr-id]');
    if (pickItem) {
        const id = Number(pickItem.dataset.pickAddrId);
        ui.showPicker = false;
        await sendBg('popup:selectAddress', { addressId: id });
        await loadState({ refreshNetwork: false });
        return;
    }

    const copyAddrBtn = target.closest('#copyCurrentBtn');
    if (copyAddrBtn) {
        await copySafe(copyAddrBtn.dataset.copyAddr || '', t('copiedAddress'));
        return;
    }

    const copyOtpBtn = target.closest('#copyLatestOtpBtn');
    if (copyOtpBtn) {
        await copySafe(copyOtpBtn.dataset.copyOtp || '', t('copiedCode'));
        return;
    }

    if (target.closest('#randomizeBtn')) {
        ui.localPart = '';
        await submitCreateAddress(true);
        return;
    }

    const themeBtn = target.closest('[data-pref-theme]');
    if (themeBtn) {
        await sendBg('popup:updatePrefs', { patch: { theme: themeBtn.dataset.prefTheme } });
        await loadState({ refreshNetwork: false });
        return;
    }

    const localeBtn = target.closest('[data-pref-locale]');
    if (localeBtn) {
        ui.toastText = '';
        await sendBg('popup:updatePrefs', { patch: { locale: localeBtn.dataset.prefLocale } });
        await loadState({ refreshNetwork: false });
        return;
    }

    const filterBtn = target.closest('[data-filter-current]');
    if (filterBtn) {
        const val = filterBtn.dataset.filterCurrent === '1';
        await sendBg('popup:updatePrefs', { patch: { filterCurrentOnly: val } });
        await loadState({ refreshNetwork: false });
    }
});

root.addEventListener('input', (e) => {
    const tEl = e.target;
    if (!(tEl instanceof HTMLInputElement)) return;
    if (tEl.id === 'pickerSearchInput') {
        ui.pickerQuery = tEl.value;
        render();
        const restored = document.getElementById('pickerSearchInput');
        if (restored) {
            restored.focus();
            restored.setSelectionRange(ui.pickerQuery.length, ui.pickerQuery.length);
        }
    } else if (tEl.id === 'createLocalInput') {
        ui.localPart = tEl.value;
    }
});

root.addEventListener('change', async (e) => {
    const tEl = e.target;
    if (tEl instanceof HTMLSelectElement) {
        if (tEl.id === 'createDomainSelect') ui.selectedDomain = tEl.value;
        else if (tEl.id === 'createTtlSelect') ui.selectedTtl = tEl.value;
        else if (tEl.id === 'createCollectionSelect') ui.selectedCollection = tEl.value;
        else if (tEl.id === 'prefScaleSelect') {
            await sendBg('popup:updatePrefs', { patch: { uiScale: tEl.value } });
            await loadState({ refreshNetwork: false });
        }
    } else if (tEl instanceof HTMLInputElement && tEl.type === 'checkbox') {
        if (tEl.id === 'prefNotifyToggle') {
            let enabled = tEl.checked;
            if (enabled && api.permissions?.request) {
                const granted = await api.permissions.request({ permissions: ['notifications'] }).catch(() => false);
                if (!granted) {
                    enabled = false;
                    tEl.checked = false;
                    showInlineToast(t('notifyDenied'));
                }
            }
            await sendBg('popup:updatePrefs', { patch: { notificationsEnabled: enabled } });
            await loadState({ refreshNetwork: false });
        } else if (tEl.id === 'prefNotifyPreviewToggle') {
            await sendBg('popup:updatePrefs', { patch: { notificationPreviewEnabled: tEl.checked } });
            await loadState({ refreshNetwork: false });
        }
    }
});

root.addEventListener('submit', async (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement) || form.id !== 'createAddrForm') return;
    e.preventDefault();
    const forceRandom = ui.localPart.trim() === '';
    await submitCreateAddress(forceRandom);
});

async function submitCreateAddress(forceRandom) {
    if (ui.creating) return;
    ui.creating = true;
    const idemKey = ui.pendingIdemKey || `pop_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
    ui.pendingIdemKey = idemKey;
    render();

    try {
        const res = await sendBg('popup:createAddress', {
            idempotencyKey: idemKey,
            payload: {
                random: forceRandom,
                localPart: forceRandom ? null : ui.localPart.trim(),
                domain: ui.selectedDomain || null,
                ttlPreset: ui.selectedTtl || '24h',
                collectionId: ui.selectedCollection || 'auto',
            },
        });
        ui.creating = false;
        if (res?.ok && res.address) {
            ui.pendingIdemKey = null;
            ui.localPart = '';
            await loadState({ refreshNetwork: false });
            await copySafe(res.address.fullAddress, `${t('copiedAddress')}: ${res.address.fullAddress}`);
        } else {
            await loadState({ refreshNetwork: false });
            showInlineToast(errorTextForCode(res?.errorCode || 'GENERIC'));
        }
    } catch {
        ui.creating = false;
        showInlineToast(t('errors.NETWORK_ERROR'));
    }
}

if (api?.runtime?.onMessage) {
    api.runtime.onMessage.addListener((msg) => {
        if (msg?.type === 'state:updated') {
            loadState({ refreshNetwork: false });
        }
    });
}

loadState({ refreshNetwork: true });
