/* DOM rendering, safe HTML adaptation, and localization-aware UI helpers for Lunvex Mail v1.2.0 */

import { getLocale, t } from '/assets/js/i18n.js';
import { getSavedReaderHeight, normalizeUiScale } from '/assets/js/state.js';

export const SETTINGS_TABS = [
    { id: 'general', icon: 'sliders-horizontal' },
    { id: 'account', icon: 'shield-check' },
    { id: 'integration', icon: 'globe' },
    { id: 'tokens', icon: 'key-round' },
];

export function normalizeSettingsTab(raw) {
    const clean = String(raw || '').trim().toLowerCase();
    if (clean === 'appearance' || clean === 'mail') return 'general';
    if (clean === 'extensions' || clean === 'devices') return 'integration';
    return SETTINGS_TABS.some((tab) => tab.id === clean) ? clean : 'general';
}

function scopeDescription(scope) {
    const key = `settings.pairScopeDescs.${scope}`;
    const desc = t(key);
    return desc === key ? String(scope) : desc;
}

function getIntlLocale() {
    return getLocale() === 'ru' ? 'ru-RU' : 'en-US';
}

function getSpriteUrl(name) {
    const ver = document.documentElement?.dataset?.assetVersion;
    const base = ver ? `/assets/icons/icons-sprite.svg?v=${encodeURIComponent(ver)}` : '/assets/icons/icons-sprite.svg';
    return `${base}#icon-${name}`;
}

export function escapeHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

export function iconSvg(name, extraClass = '') {
    return `<svg class="icon ${extraClass}" aria-hidden="true"><use href="${getSpriteUrl(name)}"></use></svg>`;
}

export function lunvexBrandSvg() {
    return `<svg viewBox="0 0 32 32" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 5v22h22M12 5l8 14L28 5"/></svg>`;
}

export function formatBytes(bytes) {
    const n = Number(bytes) || 0;
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KiB`;
    if (n < 1024 * 1024 * 1024) return `${(n / (1024 * 1024)).toFixed(1)} MiB`;
    return `${(n / (1024 * 1024 * 1024)).toFixed(2)} GiB`;
}

export function formatUtcDateTime(utcIso) {
    if (!utcIso) return '';
    const d = new Date(utcIso);
    if (Number.isNaN(d.getTime())) return String(utcIso);
    return `${d.toISOString().slice(0, 19).replace('T', ' ')} UTC`;
}

function pluralRu(n, one, few, many) {
    const mod100 = Math.abs(n) % 100;
    const mod10 = mod100 % 10;
    if (mod100 > 10 && mod100 < 20) return many;
    if (mod10 > 1 && mod10 < 5) return few;
    if (mod10 === 1) return one;
    return many;
}

export function formatDurationHuman(seconds) {
    const s = Math.max(0, Math.round(Number(seconds) || 0));
    const ru = getLocale() === 'ru';
    const unit = (val, enS, enP, ru1, ru2, ru5) =>
        ru ? `${val} ${pluralRu(val, ru1, ru2, ru5)}` : `${val} ${val === 1 ? enS : enP}`;

    if (s >= 3600 && s % 3600 === 0) {
        return unit(s / 3600, 'hour', 'hours', 'час', 'часа', 'часов');
    }
    if (s >= 60 && s % 60 === 0) {
        return unit(s / 60, 'minute', 'minutes', 'минута', 'минуты', 'минут');
    }
    return unit(s, 'second', 'seconds', 'секунда', 'секунды', 'секунд');
}

export function formatLocalDateTime(utcIso) {
    if (!utcIso) return '';
    const d = new Date(utcIso);
    if (Number.isNaN(d.getTime())) return utcIso;
    return d.toLocaleString(getIntlLocale(), {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

export function getDayGroupLabel(utcIso) {
    if (!utcIso) return '';
    const d = new Date(utcIso);
    if (Number.isNaN(d.getTime())) return '';
    const now = new Date();
    const yesterday = new Date(now.getTime() - 86400000);
    if (d.toDateString() === now.toDateString()) return t('common.today');
    if (d.toDateString() === yesterday.toDateString()) return t('common.yesterday');
    return d.toLocaleDateString(getIntlLocale(), {
        month: 'short',
        day: 'numeric',
        year: d.getFullYear() !== now.getFullYear() ? 'numeric' : undefined,
    });
}

export function formatRelativeTime(utcIso) {
    if (!utcIso) return '';
    const d = new Date(utcIso);
    if (Number.isNaN(d.getTime())) return '';
    const now = new Date();
    if (d.toDateString() === now.toDateString()) {
        return d.toLocaleTimeString(getIntlLocale(), { hour: '2-digit', minute: '2-digit' });
    }
    return d.toLocaleDateString(getIntlLocale(), { month: 'short', day: 'numeric' });
}

export function formatAddressTtlLabel(addr) {
    if (!addr) return '';
    if (addr.effectiveState === 'paused') return t('ttl.paused');
    if (addr.effectiveState === 'expired' || addr.effectiveState === 'deleted') return t('ttl.expired');
    if (addr.isPermanent || !addr.expiresAtUtc) return t('ttl.never');

    const diffMs = new Date(addr.expiresAtUtc).getTime() - Date.now();
    if (diffMs <= 0) return t('ttl.expired');

    const totalMin = Math.floor(diffMs / 60000);
    if (totalMin < 1) return t('ttl.remainingSoon');
    if (totalMin < 60) return t('ttl.remainingMinutes', { m: totalMin });
    const hours = Math.floor(totalMin / 60);
    const mins = totalMin % 60;
    if (hours < 24) return t('ttl.remainingHours', { h: hours, m: mins });
    const days = Math.floor(hours / 24);
    const remHours = hours % 24;
    return t('ttl.remainingDays', { d: days, h: remHours });
}

export function getSenderDomain(senderAddress) {
    const raw = String(senderAddress || '').trim();
    const at = raw.lastIndexOf('@');
    if (at === -1 || at === raw.length - 1) return '';
    return raw.slice(at + 1).toLowerCase();
}

export function getSenderInitials(senderName, senderAddress) {
    const src = (senderName || getSenderDomain(senderAddress) || senderAddress || 'M').trim();
    const words = src.split(/[\s.@_-]+/).filter(Boolean);
    if (words.length >= 2) {
        const a = Array.from(words[0])[0] || '';
        const b = Array.from(words[1])[0] || '';
        return (a + b).toUpperCase();
    }
    const chars = Array.from(words[0] || 'M');
    return chars.slice(0, 2).join('').toUpperCase();
}

export function scopeIsAll(scope) {
    return !scope || scope.type === 'all';
}

export function scopeIsAddress(scope, id = null) {
    return Boolean(scope && scope.type === 'address' && (id === null || scope.id === id));
}

export function scopeIsCollection(scope, id = null) {
    return Boolean(scope && scope.type === 'collection' && (id === null || scope.id === id));
}

export function scopeIsUncategorized(scope) {
    return Boolean(scope && scope.type === 'uncategorized');
}

export function getCollectionDisplayName(collectionId, collections) {
    if (collectionId === null || collectionId === undefined) return t('sidebar.uncategorized');
    const col = (collections || []).find((c) => c.id === Number(collectionId));
    return col ? col.name : t('sidebar.uncategorized');
}

export function getScopeTitle(state) {
    if (state.filters.tab === 'spam' && scopeIsAll(state.selectedScope)) {
        return t('list.spamTitle');
    }
    if (scopeIsAddress(state.selectedScope)) {
        const addr = state.addresses.find((a) => a.id === state.selectedScope.id);
        return addr ? addr.fullAddress : t('list.inboxTitle');
    }
    if (scopeIsCollection(state.selectedScope)) {
        return getCollectionDisplayName(state.selectedScope.id, state.collections);
    }
    if (scopeIsUncategorized(state.selectedScope)) {
        return t('sidebar.uncategorized');
    }
    return t('list.allInboxTitle');
}

export function renderLoginView(root, state, errorText = '') {
    root.innerHTML = `
        <div class="auth-screen">
            <div class="auth-top-controls">
                <button type="button" class="btn btn-secondary btn-sm" id="login-lang-btn">
                    ${state.settings.locale.toUpperCase()}
                </button>
                <button type="button" class="btn btn-secondary btn-sm" id="login-theme-btn">
                    ${iconSvg(state.settings.theme === 'light' ? 'moon' : 'sun', 'icon-sm')}
                    <span>${escapeHtml(t('settings.theme' + state.settings.theme.charAt(0).toUpperCase() + state.settings.theme.slice(1)))}</span>
                </button>
            </div>
            <div class="auth-card">
                <div class="auth-brand">
                    ${lunvexBrandSvg()}
                    <h1>${escapeHtml(t('appName'))}</h1>
                </div>
                <p class="auth-subtitle">${escapeHtml(t('auth.subtitle'))}</p>
                ${errorText ? `<div class="auth-error" role="alert">${escapeHtml(errorText)}</div>` : ''}
                <form class="auth-form" id="login-form">
                    <div class="form-field">
                        <label class="form-label" for="login-username">${escapeHtml(t('auth.username'))}</label>
                        <input type="text" id="login-username" name="username" class="text-input" autocomplete="username" required autofocus>
                    </div>
                    <div class="form-field">
                        <label class="form-label" for="login-password">${escapeHtml(t('auth.password'))}</label>
                        <input type="password" id="login-password" name="password" class="text-input" autocomplete="current-password" required>
                    </div>
                    <button type="submit" class="btn btn-primary" id="login-submit-btn">
                        ${escapeHtml(t('auth.signIn'))}
                    </button>
                </form>
                <p class="auth-hint">${escapeHtml(t('auth.cliHint'))}</p>
            </div>
        </div>
    `;
}

export function renderWorkspaceShell(root, state) {
    const versionSuffix = state.appVersion ? ` v${escapeHtml(state.appVersion)}` : '';
    const ttlOptions = (state.enabledTtlPresets || ['10m', '1h', '24h', '7d', 'never'])
        .map((p) => `<option value="${escapeHtml(p)}" ${state.uiRefs.quickTtl === p ? 'selected' : ''}>${escapeHtml(t('ttl.' + p))}</option>`)
        .join('');

    root.innerHTML = `
        <div class="app" id="app-shell">
            <header class="top">
                <button type="button" class="icon-btn" id="toggleSidebar" title="${escapeHtml(t('sidebar.toggle'))}" aria-label="${escapeHtml(t('sidebar.toggle'))}" aria-expanded="true" aria-controls="addressSidebar">
                    ${iconSvg('panel-left')}
                </button>
                <a href="#mail" class="brand" id="brandLink" aria-label="${escapeHtml(t('appName'))}">
                    ${lunvexBrandSvg()}
                    <span>Lunvex <em>Mail</em></span>
                </a>
                <nav class="nav" aria-label="Primary navigation">
                    <button type="button" id="navMail" class="active">${escapeHtml(t('nav.mail'))}</button>
                    <button type="button" id="navAddresses">${escapeHtml(t('nav.addresses'))}</button>
                    <button type="button" id="navAdmin" ${state.role !== 'owner' ? 'hidden' : ''}>${escapeHtml(t('nav.admin'))}</button>
                </nav>
                <button type="button" class="outline btn-sm mobile-nav-menu-btn" id="mobileNavMenuBtn" aria-haspopup="menu" aria-expanded="false" aria-controls="mobileNavPopover" aria-label="${escapeHtml(t('nav.menuLabel'))}">
                    <span id="mobileNavCurrentLabel">${escapeHtml(t('nav.mail'))}</span>
                    ${iconSvg('chevron-down', 'icon-sm')}
                </button>
                <div class="spacer"></div>
                <span class="live ${state.offline || !state.backendReachable ? 'is-offline' : ''}" id="sync-status" role="status">
                    <i class="dot" aria-hidden="true"></i>
                    <span id="sync-status-text">${escapeHtml(state.offline ? t('common.offline') : state.backendReachable ? t('common.listening') : t('common.backendDown'))}</span>
                </span>
                <div class="top-actions">
                    <button type="button" class="icon-btn" id="open-cmd-btn" title="${escapeHtml(t('topbar.commandPaletteTitle'))}" aria-label="${escapeHtml(t('topbar.commandPaletteTitle'))}">
                        ${iconSvg('command')}
                    </button>
                    <button type="button" class="icon-btn" id="open-settings-btn" title="${escapeHtml(t('nav.settings'))}" aria-label="${escapeHtml(t('nav.settings'))}">
                        ${iconSvg('settings')}
                    </button>
                </div>
            </header>

            <div class="status-banner" id="status-banner" ${state.offline || !state.backendReachable ? '' : 'hidden'} role="status">
                <span id="status-banner-text">${escapeHtml(t('offlineBanner.text'))}</span>
                <button type="button" class="btn btn-secondary btn-sm" id="offline-retry-btn">${escapeHtml(t('offlineBanner.retry'))}</button>
            </div>

            <div class="shell" id="shell">
                <div class="side-shade" id="sideShade" aria-hidden="true"></div>

                <aside class="address-sidebar" id="addressSidebar" aria-label="${escapeHtml(t('sidebar.title'))}">
                    <div class="side-top">
                        <div class="side-title">
                            <span>${escapeHtml(t('sidebar.title'))}</span>
                            <span id="sideTotal" class="muted small">0</span>
                        </div>
                        <button type="button" class="icon-btn" id="hideSidebar" title="${escapeHtml(t('sidebar.collapse'))}" aria-label="${escapeHtml(t('sidebar.collapse'))}">
                            ${iconSvg('panel-left')}
                        </button>
                    </div>
                    <div class="side-search">
                        ${iconSvg('search', 'icon-sm')}
                        <input type="search" id="sideSearch" value="${escapeHtml(state.sidebarSearch)}" placeholder="${escapeHtml(t('sidebar.searchPlaceholder'))}" aria-label="${escapeHtml(t('sidebar.searchPlaceholder'))}" autocomplete="off">
                    </div>
                    <button type="button" class="side-all" id="sideAll"></button>
                    <div class="collection-head">
                        <span>${escapeHtml(t('sidebar.collections'))}</span>
                        <button type="button" class="icon-btn" id="addFolderBtn" title="${escapeHtml(t('sidebar.newCollection'))}" aria-label="${escapeHtml(t('sidebar.newCollection'))}">
                            ${iconSvg('plus', 'icon-sm')}
                        </button>
                    </div>
                    <div class="side-tree" id="sideTree"></div>
                    <div class="side-bottom">
                        <button type="button" id="manageSideBtn">
                            ${iconSvg('sliders-horizontal', 'icon-sm')}
                            <span>${escapeHtml(t('sidebar.manageAddresses'))}</span>
                        </button>
                    </div>
                </aside>

                <div class="sidebar-resizer" id="sidebarResizer" role="separator" aria-label="${escapeHtml(t('sidebar.resizeLabel'))}" aria-orientation="vertical" aria-valuemin="180" aria-valuemax="420" tabindex="0"></div>

                <div class="main-area" id="mainArea">
                    <section class="addressbar" id="addressBarSection" aria-label="Quick address bar">
                        <div class="address-tool">
                            <div class="current-row">
                                <div class="addrmark" aria-hidden="true">${iconSvg('mail')}</div>
                                <div class="address-info">
                                    <div class="eyebrow" id="currentLabel">${escapeHtml(t('addressBar.currentAddress'))}</div>
                                    <button type="button" class="current-btn" id="switchAddress" title="${escapeHtml(t('addressBar.chooseAddress'))}" aria-label="${escapeHtml(t('addressBar.chooseAddress'))}" aria-expanded="false">
                                        <span id="currentAddressText">—</span>
                                        <span class="current-chevron" aria-hidden="true">${iconSvg('chevron-down', 'icon-sm')}</span>
                                    </button>
                                    <div class="ttl" id="currentTtl"></div>
                                </div>
                                <div class="addr-actions">
                                    <button type="button" class="addr-copy-btn" id="copyAddressBtn" disabled>
                                        ${iconSvg('copy', 'icon-sm')}
                                        <span>${escapeHtml(t('common.copy'))}</span>
                                    </button>
                                </div>
                            </div>

                            <form class="create-inline" id="quickForm" novalidate>
                                <label class="create-label" for="quickLocal">${escapeHtml(t('addressBar.newAddress'))}</label>
                                <div class="name-field">
                                    <input type="text" id="quickLocal" value="${escapeHtml(state.uiRefs.quickLocal)}" aria-label="${escapeHtml(t('addressBar.newAddress'))}" placeholder="${escapeHtml(state.allowRandomAddressGeneration ? t('addressBar.namePlaceholder') : t('addressBar.randomDisabledHint'))}" maxlength="64" autocomplete="off" spellcheck="false">
                                    <span class="domain-picker-wrap" id="quickDomainWrap">
                                        <span class="domain-suffix" id="quickDomainSuffix">@${escapeHtml(state.primaryDomain)}</span>
                                        <select id="quickDomainSelect" class="domain-select-inline" hidden aria-label="${escapeHtml(t('addressBar.domainLabel'))}"></select>
                                    </span>
                                    <button type="button" class="icon-btn" id="randomizeBtn" title="${escapeHtml(t('addressBar.randomizeTitle'))}" aria-label="${escapeHtml(t('addressBar.randomizeTitle'))}" ${state.allowRandomAddressGeneration ? '' : 'disabled hidden'}>
                                        ${iconSvg('shuffle', 'icon-sm')}
                                    </button>
                                </div>
                                <select id="quickTTL" aria-label="${escapeHtml(t('addressBar.lifetimeLabel'))}">${ttlOptions}</select>
                                <select id="quickFolder" aria-label="${escapeHtml(t('addressBar.collectionLabel'))}"></select>
                                <button type="submit" class="primary" id="createAndCopyBtn">
                                    ${iconSvg('plus', 'icon-sm')}
                                    <span>${escapeHtml(t('addresses.createSubmit'))}</span>
                                </button>
                            </form>
                        </div>
                        <div class="address-inline-feedback" id="addressInlineFeedback" hidden role="status"></div>
                    </section>

                    <main class="workspace" id="workspace">
                        <section class="inbox" id="inboxSection" aria-label="${escapeHtml(t('list.inboxTitle'))}">
                            <div class="inbox-controls">
                                <div class="inbox-head">
                                    <h1 id="inboxHeading">${escapeHtml(t('list.allInboxTitle'))}</h1>
                                    <span class="count" id="countSummary"></span>
                                    <div class="spacer"></div>
                                    <select id="inboxDomainFilter" class="select-input inbox-domain-select" hidden aria-label="${escapeHtml(t('list.filterDomainLabel'))}"></select>
                                    <button type="button" class="scope" id="scopeBtn" aria-expanded="false"></button>
                                </div>
                                <div class="toolbar">
                                    <div class="filters" id="filtersBar" role="tablist" aria-label="Message filters"></div>
                                    <button type="button" class="icon-btn outline" id="moreFiltersBtn" title="${escapeHtml(t('list.moreFilters'))}" aria-label="${escapeHtml(t('list.moreFilters'))}" aria-expanded="false">
                                        ${iconSvg('sliders-horizontal', 'icon-sm')}
                                    </button>
                                    <div class="spacer"></div>
                                    <div class="search">
                                        ${iconSvg('search', 'icon-sm')}
                                        <input type="search" id="searchInput" value="${escapeHtml(state.filters.search)}" placeholder="${escapeHtml(t('topbar.searchPlaceholder'))}" aria-label="${escapeHtml(t('topbar.searchPlaceholder'))}" autocomplete="off">
                                        <kbd>Ctrl K</kbd>
                                    </div>
                                    <button type="button" class="icon-btn outline" id="togglePreviewBtn" title="${escapeHtml(t('list.togglePreview'))}" aria-label="${escapeHtml(t('list.togglePreview'))}" aria-pressed="false">
                                        ${iconSvg('panel-left', 'icon-sm')}
                                    </button>
                                    <button type="button" class="icon-btn outline" id="sortBtn" title="${escapeHtml(t('list.sortTitle'))}" aria-label="${escapeHtml(t('list.sortTitle'))}">
                                        ${iconSvg('arrow-up-down', 'icon-sm')}
                                    </button>
                                </div>
                            </div>
                            <div class="list" id="messageList"></div>
                        </section>

                        <aside class="reader" id="reader" aria-label="Message Reader">
                            <div class="resizer" id="resizer" role="separator" aria-label="${escapeHtml(t('reader.resizeLabel'))}" aria-orientation="vertical" aria-valuemin="30" aria-valuemax="70" tabindex="0"></div>
                            <div class="reader-head">
                                <button type="button" class="icon-btn" id="closeReaderBtn" title="${escapeHtml(t('reader.close'))}" aria-label="${escapeHtml(t('reader.close'))}">
                                    ${iconSvg('x')}
                                </button>
                                <span class="muted small">${escapeHtml(t('reader.headerLabel'))}</span>
                                <div class="spacer"></div>
                                <button type="button" class="icon-btn" id="readerPinBtn" title="${escapeHtml(t('reader.pin'))}" aria-label="${escapeHtml(t('reader.pin'))}">
                                    ${iconSvg('pin', 'icon-sm')}
                                </button>
                                <button type="button" class="btn btn-secondary btn-sm" id="reader-view-menu-btn" aria-haspopup="menu" aria-expanded="false" aria-controls="reader-view-popover">
                                    ${iconSvg('file-code', 'icon-sm')}
                                    <span id="reader-view-label">${escapeHtml(t('reader.viewMenu'))}</span>
                                    ${iconSvg('chevron-down', 'icon-sm')}
                                </button>
                                <button type="button" class="icon-btn desktop-only" id="reader-width-toggle-btn" aria-pressed="false" title="${escapeHtml(t('reader.expandWidthTooltip'))}" aria-label="${escapeHtml(t('reader.expandWidthTooltip'))}">
                                    ${iconSvg('maximize-2', 'icon-sm')}
                                </button>
                                <button type="button" class="icon-btn" id="readerExpandBtn" title="${escapeHtml(t('reader.fullscreenEnter'))}" aria-label="${escapeHtml(t('reader.fullscreenEnter'))}" aria-pressed="false">
                                    ${iconSvg('inbox', 'icon-sm')}
                                </button>
                                <button type="button" class="icon-btn" id="reader-more-menu-btn" aria-haspopup="menu" aria-expanded="false" aria-controls="reader-more-popover" title="${escapeHtml(t('reader.moreActions'))}" aria-label="${escapeHtml(t('reader.moreActions'))}">
                                    ${iconSvg('ellipsis', 'icon-sm')}
                                </button>
                            </div>
                            <div class="reader-body" id="readerBody"></div>
                        </aside>
                    </main>

                    <section class="addresses" id="addressesSection" hidden aria-label="${escapeHtml(t('nav.addresses'))}"></section>
                </div>
                <section class="settings-workspace" id="settingsSection" hidden aria-label="${escapeHtml(t('nav.settings'))}"></section>
                <main class="admin-workspace" id="admin-workspace" hidden></main>
            </div>

            <footer class="footer" id="appFooter">
                <span>${escapeHtml(t('appName'))}${versionSuffix} · ${escapeHtml(t('common.receiveOnlyBadge'))}</span>
                <div class="spacer"></div>
                <span class="storage-label" id="footerStorageLabel"></span>
                <span class="storage" aria-hidden="true"><i id="footerStorageFill"></i></span>
            </footer>
        </div>

        <!-- Generic Contextual Popover -->
        <div class="popover" id="pop" hidden></div>

        <!-- Reader View Menu -->
        <div class="popover-menu popover" id="reader-view-popover" hidden role="menu"></div>

        <!-- Reader Actions Menu -->
        <div class="popover-menu popover" id="reader-more-popover" hidden role="menu"></div>

        <!-- Compact Mobile Primary Navigation Menu -->
        <div class="popover-menu popover" id="mobileNavPopover" hidden role="menu"></div>

        <!-- Create / Rename Collection Modal -->
        <dialog id="folderDialog" aria-labelledby="folderDialogTitle">
            <form id="folderForm">
                <div class="dialog-head">
                    <h2 id="folderDialogTitle">${escapeHtml(t('sidebar.newCollection'))}</h2>
                    <button type="button" class="icon-mini-btn" data-close-dialog="folderDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
                </div>
                <div class="form-field">
                    <label class="form-label" for="folderNameInput">${escapeHtml(t('collections.nameLabel'))}</label>
                    <input type="text" id="folderNameInput" class="text-input" required maxlength="48" placeholder="${escapeHtml(t('collections.namePlaceholder'))}" autocomplete="off">
                </div>
                <div class="auth-error" id="folderDialogError" hidden role="alert"></div>
                <div class="dialog-actions">
                    <button type="button" class="outline" data-close-dialog="folderDialog">${escapeHtml(t('common.cancel'))}</button>
                    <button type="submit" class="primary" id="folderDialogSubmit">${escapeHtml(t('collections.createSubmit'))}</button>
                </div>
            </form>
        </dialog>

        <!-- Delete Collection Confirmation Modal -->
        <dialog id="deleteCollectionDialog" aria-labelledby="deleteCollectionTitle">
            <div class="dialog-head">
                <h2 id="deleteCollectionTitle">${escapeHtml(t('collections.deleteTitle'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="deleteCollectionDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <p id="deleteCollectionDesc" class="field-hint" style="color:var(--text-soft);"></p>
            <div class="dialog-actions">
                <button type="button" class="outline" data-close-dialog="deleteCollectionDialog">${escapeHtml(t('common.cancel'))}</button>
                <button type="button" class="btn-danger" id="confirmDeleteCollectionBtn">${escapeHtml(t('common.delete'))}</button>
            </div>
        </dialog>

        <!-- Change TTL Modal -->
        <dialog id="ttlDialog" aria-labelledby="ttlDialogTitle">
            <div class="dialog-head">
                <h2 id="ttlDialogTitle">${escapeHtml(t('addresses.changeTtl'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="ttlDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <div class="meta-mono small" id="ttlModalAddress" style="margin-bottom:0.85rem;"></div>
            <div class="ttl-grid" id="editTtlGrid">
                ${(state.enabledTtlPresets || ['10m', '1h', '24h', '7d', 'never'])
                    .map((p) => `<button type="button" class="ttl-option" data-edit-ttl="${escapeHtml(p)}">${escapeHtml(t('ttl.' + p))}</button>`)
                    .join('')}
            </div>
            <p class="field-hint" id="editTtlHint" style="margin-top:0.65rem;"></p>
            <div class="dialog-actions">
                <button type="button" class="outline" data-close-dialog="ttlDialog">${escapeHtml(t('common.cancel'))}</button>
                <button type="button" class="primary" id="ttlModalSubmit">${escapeHtml(t('common.save'))}</button>
            </div>
        </dialog>

        <!-- Delete Address Confirmation Modal -->
        <dialog id="deleteAddressDialog" aria-labelledby="deleteAddressTitle">
            <div class="dialog-head">
                <h2 id="deleteAddressTitle">${escapeHtml(t('addresses.deleteTitle'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="deleteAddressDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <p id="deleteAddressWarning" class="field-hint" style="color:var(--text-soft);"></p>
            <div class="dialog-actions">
                <button type="button" class="outline" data-close-dialog="deleteAddressDialog">${escapeHtml(t('common.cancel'))}</button>
                <button type="button" class="btn-danger" id="deleteAddressConfirmBtn">${escapeHtml(t('addresses.deleteConfirm'))}</button>
            </div>
        </dialog>

        <!-- Change Password Modal -->
        <dialog id="passwordDialog" aria-labelledby="passwordDialogTitle">
            <div class="dialog-head">
                <h2 id="passwordDialogTitle">${escapeHtml(t('auth.changePassword'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="passwordDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <form id="passwordModalForm">
                <div class="auth-error" id="passwordModalError" hidden role="alert" style="margin-bottom:0.75rem;"></div>
                <div class="form-field" style="margin-bottom:0.75rem;">
                    <label class="form-label" for="pw-current">${escapeHtml(t('auth.currentPassword'))}</label>
                    <input type="password" id="pw-current" class="text-input" autocomplete="current-password" required>
                </div>
                <div class="form-field">
                    <label class="form-label" for="pw-new">${escapeHtml(t('auth.newPassword'))}</label>
                    <input type="password" id="pw-new" class="text-input" autocomplete="new-password" minlength="10" required>
                </div>
                <div class="dialog-actions">
                    <button type="button" class="outline" data-close-dialog="passwordDialog">${escapeHtml(t('common.cancel'))}</button>
                    <button type="submit" class="primary">${escapeHtml(t('common.save'))}</button>
                </div>
            </form>
        </dialog>

        <!-- Command Palette Modal -->
        <dialog id="cmdDialog" class="cmd-dialog" aria-label="Command palette">
            <div class="cmd-search-wrap">
                ${iconSvg('search', 'icon-sm')}
                <input type="text" id="cmdInput" class="cmd-input" placeholder="${escapeHtml(t('commands.placeholder'))}" autocomplete="off">
                <button type="button" class="icon-mini-btn" data-close-dialog="cmdDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <div class="cmd-list" id="cmdList"></div>
        </dialog>

        <!-- Backup Preview & Reauth Restore Modal -->
        <dialog id="backupRestoreDialog" aria-labelledby="backupRestoreTitle">
            <div class="dialog-head">
                <h2 id="backupRestoreTitle">${escapeHtml(t('admin.backups.restoreModalTitle'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="backupRestoreDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <div id="backupRestoreModalBody"></div>
        </dialog>

        <!-- Admin User Create/Edit Modal -->
        <dialog id="userModalDialog" aria-labelledby="userModalTitle">
            <div class="dialog-head">
                <h2 id="userModalTitle">${escapeHtml(t('admin.users.createTitle'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="userModalDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <div id="userModalBody"></div>
        </dialog>

        <!-- Admin User Password Reset / Session Revoke Modal -->
        <dialog id="userSecurityDialog" class="dialog-structured dialog-user-security" aria-labelledby="userSecurityTitle">
            <div class="dialog-head">
                <h2 id="userSecurityTitle">${escapeHtml(t('admin.users.securityTitle'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="userSecurityDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <div class="dialog-structured-body" id="userSecurityBody"></div>
        </dialog>

        <!-- Admin Domain Create/Edit Modal -->
        <dialog id="domainFormDialog" aria-labelledby="domainFormTitle">
            <div class="dialog-head">
                <h2 id="domainFormTitle">${escapeHtml(t('admin.domains.addTitle'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="domainFormDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <div id="domainFormBody"></div>
        </dialog>

        <!-- Admin Domain DNS Diagnostics & Instructions Modal -->
        <dialog id="domainDnsDialog" class="dialog-wide" aria-labelledby="domainDnsTitle">
            <div class="dialog-head">
                <h2 id="domainDnsTitle">${escapeHtml(t('admin.domains.btnDnsSetup'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="domainDnsDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <div id="domainDnsBody"></div>
        </dialog>

        <!-- Admin Domain Dependencies / Safe Archive Modal -->
        <dialog id="domainDepsDialog" aria-labelledby="domainDepsTitle">
            <div class="dialog-head">
                <h2 id="domainDepsTitle">${escapeHtml(t('admin.domains.btnArchiveDelete'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="domainDepsDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <div id="domainDepsBody"></div>
        </dialog>

        <!-- Browser Extension Pairing Consent Modal -->
        <dialog id="pairConsentDialog" aria-labelledby="pairConsentTitle">
            <div class="dialog-head">
                <h2 id="pairConsentTitle">${escapeHtml(t('settings.pairTitle'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="pairConsentDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <div id="pairConsentBody"></div>
        </dialog>

        <!-- Create Personal API Token Modal -->
        <dialog id="patCreateDialog" aria-labelledby="patCreateTitle">
            <div class="dialog-head">
                <h2 id="patCreateTitle">${escapeHtml(t('settings.apiPatModalTitle'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="patCreateDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <div id="patCreateBody"></div>
        </dialog>

        <!-- One-time Personal API Token Reveal Modal -->
        <dialog id="patRevealDialog" aria-labelledby="patRevealTitle">
            <div class="dialog-head">
                <h2 id="patRevealTitle">${escapeHtml(t('settings.apiPatRevealTitle'))}</h2>
                <button type="button" class="icon-mini-btn" data-close-dialog="patRevealDialog" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
            </div>
            <div id="patRevealBody"></div>
        </dialog>

        <div class="dnd-drag-preview" id="dndDragPreview" hidden aria-hidden="true"></div>
        <div class="toast" id="toast" hidden role="status"></div>
        <div class="sr-only" id="aria-live-region" aria-live="polite" aria-atomic="true"></div>
    `;
}

export function renderAddressBar(state) {
    const activeAddr =
        state.addresses.find((a) => a.id === state.activeAddressId && a.status !== 'deleted') ||
        state.addresses.find((a) => a.status !== 'deleted') ||
        null;

    const labelEl = document.getElementById('currentLabel');
    const addrTextEl = document.getElementById('currentAddressText');
    const ttlEl = document.getElementById('currentTtl');
    const copyBtn = document.getElementById('copyAddressBtn');
    const switchBtn = document.getElementById('switchAddress');
    const quickDomainEl = document.getElementById('quickDomainSuffix');
    const quickDomainSelect = document.getElementById('quickDomainSelect');
    const quickTtlEl = document.getElementById('quickTTL');
    const quickFolderEl = document.getElementById('quickFolder');
    const quickLocalEl = document.getElementById('quickLocal');
    const randomBtn = document.getElementById('randomizeBtn');
    const createBtn = document.getElementById('createAndCopyBtn');
    const feedbackEl = document.getElementById('addressInlineFeedback');

    const selectableDomains = Array.isArray(state.domains) ? state.domains : [];
    const domainNames = selectableDomains.map((d) => d.domain);
    const hasNoDomains = selectableDomains.length === 0;
    const hasMultiDomains = selectableDomains.length > 1;
    let activeDomain = state.uiRefs.quickDomain || state.defaultDomain || state.primaryDomain;
    if (!domainNames.includes(activeDomain)) {
        activeDomain = domainNames[0] || '';
    }
    state.uiRefs.quickDomain = activeDomain;

    if (quickDomainEl && quickDomainSelect) {
        if (hasNoDomains) {
            quickDomainEl.hidden = false;
            quickDomainEl.textContent = `@${t('addressBar.noAllowedDomains')}`;
            quickDomainEl.classList.add('is-disabled');
            quickDomainSelect.hidden = true;
            quickDomainSelect.innerHTML = '';
        } else if (!hasMultiDomains) {
            quickDomainEl.hidden = false;
            quickDomainEl.classList.remove('is-disabled');
            const singleDom = selectableDomains[0];
            quickDomainEl.textContent = `@${singleDom.unicodeDomain ? `${singleDom.domain} (${singleDom.unicodeDomain})` : singleDom.domain}`;
            quickDomainSelect.hidden = true;
            quickDomainSelect.innerHTML = `<option value="${escapeHtml(singleDom.domain)}" selected>${escapeHtml(singleDom.domain)}</option>`;
        } else {
            quickDomainEl.hidden = false;
            quickDomainEl.classList.remove('is-disabled');
            quickDomainEl.textContent = '@';
            const domSig = selectableDomains.map((d) => `${d.id}:${d.domain}`).join('|');
            if (quickDomainSelect.dataset.domSig !== domSig) {
                quickDomainSelect.innerHTML = selectableDomains
                    .map((d) => {
                        const label = d.unicodeDomain ? `${d.domain} (${d.unicodeDomain})` : d.domain;
                        return `<option value="${escapeHtml(d.domain)}">${escapeHtml(label)}</option>`;
                    })
                    .join('');
                quickDomainSelect.dataset.domSig = domSig;
            }
            quickDomainSelect.hidden = false;
            quickDomainSelect.value = activeDomain;
        }
    }

    if (labelEl) {
        if (!activeAddr) {
            labelEl.textContent = t('addressBar.noAddressYet');
        } else if (scopeIsAddress(state.selectedScope, activeAddr.id)) {
            labelEl.textContent = t('addressBar.currentAddress');
        } else {
            labelEl.textContent = t('addressBar.lastSelected');
        }
    }

    if (addrTextEl) {
        addrTextEl.textContent = activeAddr ? activeAddr.fullAddress : '—';
    }
    if (switchBtn) {
        switchBtn.title = `${t('addressBar.chooseAddress')} (${state.addresses.filter((a) => a.status !== 'deleted').length})`;
    }
    if (copyBtn) {
        copyBtn.disabled = !activeAddr;
        copyBtn.dataset.copy = activeAddr ? activeAddr.fullAddress : '';
    }
    if (ttlEl) {
        if (!activeAddr) {
            ttlEl.textContent = t('addressBar.emptyPickerPrompt');
        } else {
            const ttlText = activeAddr.isPermanent
                ? t('addressBar.permanentDetail')
                : t('addressBar.lifetimeDetail', { label: formatAddressTtlLabel(activeAddr) });
            const colName = getCollectionDisplayName(activeAddr.collectionId, state.collections);
            ttlEl.textContent = `${ttlText} · ${colName}`;
        }
    }

    if (quickTtlEl) {
        const presets = state.enabledTtlPresets || ['10m', '1h', '24h', '7d', 'never'];
        if (!presets.includes(state.uiRefs.quickTtl)) {
            state.uiRefs.quickTtl = presets.includes(state.settings.defaultTtl) ? state.settings.defaultTtl : presets[0] || '24h';
        }
        const optionsHtml = presets
            .map((p) => `<option value="${escapeHtml(p)}" ${state.uiRefs.quickTtl === p ? 'selected' : ''}>${escapeHtml(t('ttl.' + p))}</option>`)
            .join('');
        if (quickTtlEl.dataset.presetsKey !== presets.join(',')) {
            quickTtlEl.innerHTML = optionsHtml;
            quickTtlEl.dataset.presetsKey = presets.join(',');
        }
        quickTtlEl.value = state.uiRefs.quickTtl;
    }

    if (quickFolderEl) {
        const cols = state.collections || [];
        const sig = cols.map((c) => `${c.id}:${c.name}`).join('|') + '|' + getLocale();
        if (quickFolderEl.dataset.colSig !== sig) {
            quickFolderEl.innerHTML = [
                `<option value="auto">${escapeHtml(t('collections.auto'))}</option>`,
                ...cols.map((c) => `<option value="${c.id}">${escapeHtml(c.name)}</option>`),
                `<option value="none">${escapeHtml(t('sidebar.uncategorized'))}</option>`,
            ].join('');
            quickFolderEl.dataset.colSig = sig;
        }
        const curVal = String(state.uiRefs.quickCollection || 'auto');
        const validVals = new Set(['auto', 'none', ...cols.map((c) => String(c.id))]);
        quickFolderEl.value = validVals.has(curVal) ? curVal : 'auto';
        state.uiRefs.quickCollection = quickFolderEl.value;
    }

    if (quickLocalEl) {
        quickLocalEl.disabled = hasNoDomains;
        quickLocalEl.placeholder = hasNoDomains
            ? t('addressBar.noAllowedDomains')
            : state.allowRandomAddressGeneration
              ? t('addressBar.namePlaceholder')
              : t('addressBar.randomDisabledHint');
    }
    if (quickTtlEl) quickTtlEl.disabled = hasNoDomains;
    if (quickFolderEl) quickFolderEl.disabled = hasNoDomains;
    if (randomBtn) {
        randomBtn.hidden = !state.allowRandomAddressGeneration || hasNoDomains;
        randomBtn.disabled = !state.allowRandomAddressGeneration || hasNoDomains;
    }
    if (createBtn) {
        createBtn.disabled = Boolean(state.uiRefs.createBusy) || hasNoDomains;
    }

    if (feedbackEl) {
        if (state.uiRefs.quickError) {
            feedbackEl.hidden = false;
            feedbackEl.className = 'address-inline-feedback is-error';
            feedbackEl.innerHTML = `<span>${escapeHtml(state.uiRefs.quickError)}</span>`;
        } else if (hasNoDomains) {
            feedbackEl.hidden = false;
            feedbackEl.className = 'address-inline-feedback is-info';
            feedbackEl.innerHTML = `<span>${escapeHtml(t('addressBar.noDomainsHint'))}</span>`;
        } else if (state.uiRefs.quickCreatedManualFallback) {
            const val = state.uiRefs.quickCreatedManualFallback;
            feedbackEl.hidden = false;
            feedbackEl.className = 'address-inline-feedback is-info';
            feedbackEl.innerHTML = `
                <span>${escapeHtml(t('addressBar.copyManualFallback', { value: val }))}</span>
                <button type="button" class="outline btn-sm" data-copy="${escapeHtml(val)}">${iconSvg('copy', 'icon-sm')}<span>${escapeHtml(t('common.copy'))}</span></button>
            `;
        } else {
            feedbackEl.hidden = true;
            feedbackEl.innerHTML = '';
        }
    }
}

export function renderSidebar(state) {
    const nonDeleted = state.addresses.filter((a) => a.status !== 'deleted');
    const q = (state.sidebarSearch || '').trim().toLowerCase();

    const sideTotalEl = document.getElementById('sideTotal');
    const sideAllEl = document.getElementById('sideAll');
    const sideTreeEl = document.getElementById('sideTree');
    if (sideTotalEl) sideTotalEl.textContent = String(nonDeleted.length);

    const totalUnread = state.addresses.reduce((acc, a) => acc + (Number(a.unreadCount) || 0), 0);
    if (sideAllEl) {
        sideAllEl.classList.toggle('active', scopeIsAll(state.selectedScope) && state.view === 'mail');
        sideAllEl.innerHTML = `
            ${iconSvg('inbox', 'icon-sm')}
            <span>${escapeHtml(t('sidebar.allAddresses'))}</span>
            <span class="side-num">${totalUnread}</span>
        `;
    }

    if (!sideTreeEl) return;
    const prevScroll = sideTreeEl.scrollTop;

    const groups = (state.collections || []).map((col) => {
        const key = String(col.id);
        const allItems = nonDeleted.filter((a) => Number(a.collectionId) === Number(col.id));
        const colMatches = col.name.toLowerCase().includes(q);
        const filteredItems = q
            ? (colMatches ? allItems : allItems.filter((a) => a.fullAddress.toLowerCase().includes(q) || (a.siteDomain || '').toLowerCase().includes(q)))
            : allItems;
        return {
            key,
            collection: col,
            isUncategorized: false,
            allItems,
            items: filteredItems,
            visible: !q || colMatches || filteredItems.length > 0,
        };
    });

    const uncatAll = nonDeleted.filter((a) => a.collectionId === null || a.collectionId === undefined);
    const isDragging = Boolean(state.dndState?.draggingAddressId);
    if (uncatAll.length > 0 || isDragging) {
        const uncatName = t('sidebar.uncategorized');
        const nameMatch = uncatName.toLowerCase().includes(q);
        const filteredUncat = q
            ? (nameMatch ? uncatAll : uncatAll.filter((a) => a.fullAddress.toLowerCase().includes(q) || (a.siteDomain || '').toLowerCase().includes(q)))
            : uncatAll;
        groups.push({
            key: 'uncategorized',
            collection: { id: null, name: uncatName },
            isUncategorized: true,
            allItems: uncatAll,
            items: filteredUncat,
            visible: isDragging || !q || nameMatch || filteredUncat.length > 0,
        });
    }

    const visibleGroups = groups.filter((g) => g.visible);
    if (visibleGroups.length === 0) {
        sideTreeEl.innerHTML = `<div class="side-empty">${escapeHtml(t('sidebar.noMatches'))}</div>`;
        sideTreeEl.scrollTop = prevScroll;
        return;
    }

    sideTreeEl.innerHTML = visibleGroups
        .map((g) => {
            const expanded = Boolean(q) || state.expandedCollectionKeys.has(g.key);
            const isActiveScope = g.isUncategorized
                ? scopeIsUncategorized(state.selectedScope)
                : scopeIsCollection(state.selectedScope, g.collection.id);
            const dropAttr = g.isUncategorized ? 'uncategorized' : String(g.collection.id);

            return `
                <div class="folder-group" data-group-key="${escapeHtml(g.key)}" data-drop-collection="${escapeHtml(dropAttr)}">
                    <div class="folder-row ${isActiveScope && state.view === 'mail' ? 'active' : ''}" data-drop-target="${escapeHtml(dropAttr)}">
                        <button type="button"
                                class="folder-toggle"
                                data-expand-folder="${escapeHtml(g.key)}"
                                aria-label="${escapeHtml(t(expanded ? 'sidebar.collapseFolder' : 'sidebar.expand', { name: g.collection.name }))}"
                                aria-expanded="${expanded ? 'true' : 'false'}">
                            ${iconSvg(expanded ? 'chevron-down' : 'chevron-right', 'icon-sm')}
                        </button>
                        <button type="button"
                                class="folder-select"
                                data-select-folder="${escapeHtml(g.key)}"
                                title="${escapeHtml(g.collection.name)}">
                            ${iconSvg('folder', 'icon-sm')}
                            <span class="folder-label">${escapeHtml(g.collection.name)}</span>
                            <span class="side-num">${g.allItems.length}</span>
                        </button>
                        ${
                            !g.isUncategorized
                                ? `<button type="button" class="folder-more-btn" data-collection-menu="${g.collection.id}" title="${escapeHtml(t('sidebar.collectionActions'))}" aria-label="${escapeHtml(t('sidebar.collectionActions'))}" aria-expanded="false">${iconSvg('ellipsis', 'icon-sm')}</button>`
                                : ''
                        }
                    </div>
                    ${
                        expanded
                            ? `<div class="folder-children">
                                ${
                                    g.items.length > 0
                                        ? g.items
                                              .map((a) => {
                                                  const isAddrSelected = scopeIsAddress(state.selectedScope, a.id) && state.view === 'mail';
                                                  const isDraggedSource = Number(state.dndState?.draggingAddressId) === Number(a.id);
                                                  let metaClass = '';
                                                  if (a.effectiveState === 'paused') metaClass = 'is-paused';
                                                  else if (a.effectiveState === 'expired') metaClass = 'is-expired';
                                                  else if (a.expiresAtUtc) {
                                                      const minsLeft = (new Date(a.expiresAtUtc).getTime() - Date.now()) / 60000;
                                                      if (minsLeft <= 15) metaClass = 'is-soon';
                                                  }
                                                  const ttlStr = formatAddressTtlLabel(a);
                                                  const unreadSuffix = a.unreadCount > 0 ? ` · ${t('sidebar.newCount', { count: a.unreadCount })}` : '';
                                                  const atIdx = String(a.fullAddress || '').indexOf('@');
                                                  const addressHtml = atIdx > 0
                                                      ? `${escapeHtml(a.fullAddress.slice(0, atIdx + 1))}<wbr>${escapeHtml(a.fullAddress.slice(atIdx + 1))}`
                                                      : escapeHtml(a.fullAddress);
                                                  return `
                                                      <div class="side-address ${isAddrSelected ? 'active' : ''} ${isDraggedSource ? 'is-drag-source' : ''}" data-side-address-row="${a.id}" data-source-collection="${a.collectionId === null ? 'uncategorized' : String(a.collectionId)}">
                                                          <button type="button" class="side-drag-handle" data-drag-address="${a.id}" title="${escapeHtml(t('collections.dragHint'))}" aria-label="${escapeHtml(t('collections.dragHint'))} ${escapeHtml(a.fullAddress)}">
                                                              ${iconSvg('grip-vertical', 'icon-sm')}
                                                          </button>
                                                          <button type="button" class="side-address-select" data-side-address="${a.id}" title="${escapeHtml(a.fullAddress)}">
                                                              <span class="side-address-name">${addressHtml}</span>
                                                              <span class="side-address-meta ${metaClass}">${escapeHtml(ttlStr + unreadSuffix)}</span>
                                                          </button>
                                                          <button type="button" class="side-copy" data-copy="${escapeHtml(a.fullAddress)}" title="${escapeHtml(t('common.copy'))} ${escapeHtml(a.fullAddress)}" aria-label="${escapeHtml(t('common.copy'))} ${escapeHtml(a.fullAddress)}">
                                                              ${iconSvg('copy', 'icon-sm')}
                                                          </button>
                                                          <button type="button" class="side-addr-more-btn" data-address-menu="${a.id}" title="${escapeHtml(t('collections.moveAction'))}" aria-label="${escapeHtml(t('collections.moveAction'))} ${escapeHtml(a.fullAddress)}" aria-expanded="false">
                                                              ${iconSvg('ellipsis', 'icon-sm')}
                                                          </button>
                                                      </div>
                                                  `;
                                              })
                                              .join('')
                                        : `<div class="side-empty">${escapeHtml(isDragging ? t('collections.dropHere') : t('sidebar.noAddressesInGroup'))}</div>`
                                }
                            </div>`
                            : ''
                    }
                </div>
            `;
        })
        .join('');

    sideTreeEl.scrollTop = prevScroll;
}

export function renderFooterStorage(state) {
    const footerEl = document.getElementById('appFooter');
    const labelEl = document.getElementById('footerStorageLabel');
    const fillEl = document.getElementById('footerStorageFill');
    const syncEl = document.getElementById('sync-status');
    const syncTextEl = document.getElementById('sync-status-text');
    const bannerEl = document.getElementById('status-banner');
    const bannerTextEl = document.getElementById('status-banner-text');

    if (syncEl && syncTextEl) {
        const down = state.offline || !state.backendReachable;
        syncEl.classList.toggle('is-offline', down);
        syncTextEl.textContent = state.offline
            ? t('common.offline')
            : !state.backendReachable
              ? t('common.backendDown')
              : t('common.listening');
        if (bannerEl) bannerEl.hidden = !down;
        if (bannerTextEl && down) {
            bannerTextEl.textContent = state.offline ? t('offlineBanner.text') : t('common.backendDown');
        }
    }

    if (!footerEl || !labelEl || !fillEl || !state.systemStatus) return;
    const s = state.systemStatus;
    const used = Number(s.storageUsedBytes || 0);
    const limit = Number(s.storageLimitBytes || 0);
    const pct = limit > 0 ? Math.min(100, Math.round((used / limit) * 100)) : 0;

    labelEl.textContent = t('rail.storageUsed', {
        used: formatBytes(used),
        limit: limit > 0 ? formatBytes(limit) : t('admin.storage.unlimited'),
    });
    fillEl.style.width = `${pct}%`;

    const isDanger = s.storageQuotaStatus === 'critical' || s.storageQuotaStatus === 'exceeded' || Boolean(s.storageQuotaExceeded);
    const isWarn = !isDanger && (s.storageQuotaStatus === 'warning' || Boolean(s.storageQuotaNearLimit));
    footerEl.classList.toggle('is-danger', isDanger);
    footerEl.classList.toggle('is-warning', isWarn);
    footerEl.title = s.storageQuotaExceeded
        ? t('rail.storageExceeded')
        : isWarn || isDanger
          ? t('rail.storageNearLimit')
          : '';
}

export function renderInboxPane(state) {
    const headingEl = document.getElementById('inboxHeading');
    const countEl = document.getElementById('countSummary');
    const scopeBtn = document.getElementById('scopeBtn');
    const inboxDomFilterEl = document.getElementById('inboxDomainFilter');
    const filtersBarEl = document.getElementById('filtersBar');
    const moreFiltersBtn = document.getElementById('moreFiltersBtn');
    const listEl = document.getElementById('messageList');
    const sortBtn = document.getElementById('sortBtn');
    const workspaceEl = document.getElementById('workspace');

    const readerOpen = state.selectedMessageId !== null && state.selectedMessageDetail !== null;
    if (workspaceEl) {
        workspaceEl.classList.toggle('reading', readerOpen);
        workspaceEl.classList.toggle('is-reader-fullscreen', Boolean(readerOpen && state.readerFullscreen));
    }

    const res = state.messagesResult;
    if (headingEl) {
        headingEl.textContent = getScopeTitle(state);
    }
    if (countEl) {
        countEl.textContent = t('list.countsSummary', {
            total: res.total || 0,
            unread: res.unreadTotal || 0,
        });
    }

    if (scopeBtn) {
        const isAll = scopeIsAll(state.selectedScope);
        const isCol = scopeIsCollection(state.selectedScope);
        const isUncat = scopeIsUncategorized(state.selectedScope);
        const scopeLabel = isAll
            ? t('list.scopeAll')
            : isCol
              ? getCollectionDisplayName(state.selectedScope.id, state.collections)
              : isUncat
                ? t('sidebar.uncategorized')
                : t('list.scopeCurrent');
        scopeBtn.classList.toggle('active', !scopeIsAddress(state.selectedScope));
        scopeBtn.title = t('list.chooseScope');
        scopeBtn.innerHTML = `${iconSvg(isCol || isUncat ? 'folder' : 'inbox', 'icon-sm')}<span>${escapeHtml(scopeLabel)}</span>${iconSvg('chevron-down', 'icon-sm')}`;
    }

    if (inboxDomFilterEl) {
        const fDoms = Array.isArray(state.filterDomains) ? state.filterDomains : [];
        if (fDoms.length > 1) {
            inboxDomFilterEl.hidden = false;
            const sig = fDoms.map((d) => `${d.id}:${d.domain}`).join('|') + '|' + t('list.filterAllDomains');
            if (inboxDomFilterEl.dataset.domSig !== sig) {
                inboxDomFilterEl.innerHTML = [
                    `<option value="all">${escapeHtml(t('list.filterAllDomains'))}</option>`,
                    ...fDoms.map((d) => `<option value="${escapeHtml(d.domain)}">@${escapeHtml(d.unicodeDomain ? `${d.domain} (${d.unicodeDomain})` : d.domain)}</option>`),
                ].join('');
                inboxDomFilterEl.dataset.domSig = sig;
            }
            const cur = state.filters.domain || 'all';
            inboxDomFilterEl.value = fDoms.some((d) => d.domain === cur) ? cur : 'all';
            state.filters.domain = inboxDomFilterEl.value;
        } else {
            inboxDomFilterEl.hidden = true;
            state.filters.domain = 'all';
        }
    }

    if (filtersBarEl) {
        const tabs = [
            ['all', t('list.filterAll'), res.scopeTotal ?? 0],
            ['codes', t('list.filterOtp'), res.codesTotal ?? 0],
            ['unread', t('list.filterUnread'), res.unreadTotal ?? 0],
            ['pinned', t('list.filterPinned'), res.pinnedTotal ?? 0],
            ['spam', t('list.filterSpam'), res.spamTotal ?? 0],
        ];
        filtersBarEl.innerHTML = tabs
            .map(
                ([key, label, cnt]) => `
                    <button type="button"
                            role="tab"
                            aria-selected="${state.filters.tab === key ? 'true' : 'false'}"
                            data-filter-tab="${key}"
                            class="${state.filters.tab === key ? 'active' : ''}">
                        <span>${escapeHtml(label)}</span>
                        <span class="filter-count">${Number(cnt) || 0}</span>
                    </button>
                `
            )
            .join('');
    }

    if (moreFiltersBtn) {
        const hasExtra = (state.filters.category && state.filters.category !== 'all') || state.filters.attachmentsOnly;
        moreFiltersBtn.classList.toggle('is-active', Boolean(hasExtra));
    }

    if (sortBtn) {
        const sortLabel = t(state.filters.sort === 'asc' ? 'list.sortAsc' : 'list.sortDesc');
        sortBtn.title = sortLabel;
        sortBtn.setAttribute('aria-label', sortLabel);
    }

    updatePreviewToggleUi(state);

    if (!listEl) return;
    const prevScroll = listEl.scrollTop;
    const showRecipientInCard = !scopeIsAddress(state.selectedScope);

    if (!res.items || res.items.length === 0) {
        const hasFilters =
            state.filters.search.trim() !== '' ||
            state.filters.tab !== 'all' ||
            state.filters.category !== 'all' ||
            state.filters.attachmentsOnly;

        listEl.innerHTML = hasFilters
            ? `
                <div class="empty">
                    ${iconSvg('inbox')}
                    <strong>${escapeHtml(t('list.filterEmptyTitle'))}</strong>
                    <span>${escapeHtml(t('list.filterEmptyDesc'))}</span>
                    <button type="button" class="outline btn-sm" id="reset-filters-btn">${escapeHtml(t('list.resetFilters'))}</button>
                </div>
            `
            : `
                <div class="empty">
                    ${iconSvg('inbox')}
                    <strong>${escapeHtml(t('list.waitingEmptyTitle'))}</strong>
                    <span>${escapeHtml(t('list.waitingEmptyDesc'))}</span>
                </div>
            `;
        listEl.scrollTop = 0;
        return;
    }

    let lastDay = '';
    const cardsHtml = res.items
        .map((msg) => {
            const day = getDayGroupLabel(msg.receivedAtUtc);
            const dayHeading = day && day !== lastDay ? `<div class="day">${escapeHtml(day)}</div>` : '';
            lastDay = day;

            const isSelected = state.selectedMessageId === msg.id;
            const senderDisplay = msg.senderName || msg.senderAddress || '(unknown)';
            const senderDomain = getSenderDomain(msg.senderAddress) || msg.senderAddress || '';
            const initials = getSenderInitials(msg.senderName, msg.senderAddress);
            const timeLabel = formatRelativeTime(msg.receivedAtUtc);
            const snippetPrefix = showRecipientInCard
                ? `<span class="rcpt-inline">${escapeHtml(msg.envelopeRecipient)}</span> · `
                : '';

            return `
                ${dayHeading}
                <article tabindex="0"
                         role="button"
                         aria-label="${escapeHtml(t('list.openMessage', { sender: senderDisplay }))}"
                         aria-pressed="${isSelected ? 'true' : 'false'}"
                         class="mail ${!msg.isRead ? 'unread' : ''} ${isSelected ? 'selected' : ''}"
                         data-select-message="${msg.id}">
                    <div class="avatar" aria-hidden="true">${escapeHtml(initials)}</div>
                    <div class="mail-content">
                        <div class="sender">
                            <div class="sendertext">
                                <div class="sendername" title="${escapeHtml(senderDisplay)}">${escapeHtml(senderDisplay)}</div>
                                <div class="senderdomain">${escapeHtml(senderDomain)}</div>
                            </div>
                        </div>
                        <div class="subjectbox">
                            <div class="subjectline">
                                <div class="subject" title="${escapeHtml(msg.subject || '(no subject)')}">${escapeHtml(msg.subject || '(no subject)')}</div>
                                ${
                                    msg.hasAttachments || msg.isSpam
                                        ? `<span class="mail-badges-inline">
                                            ${msg.hasAttachments ? `<span title="${msg.attachmentCount}">${iconSvg('paperclip', 'icon-sm')}${msg.attachmentCount}</span>` : ''}
                                            ${msg.isSpam ? `<span style="color:var(--danger)" title="Spam">${iconSvg('shield-alert', 'icon-sm')}</span>` : ''}
                                          </span>`
                                        : ''
                                }
                            </div>
                            <div class="preview">${snippetPrefix}${escapeHtml(msg.snippet || '')}</div>
                        </div>
                    </div>
                    <div class="mail-meta">
                        ${
                            msg.otpCode
                                ? `<button type="button" class="code mono" data-inline-otp="${escapeHtml(msg.otpCode)}" title="${escapeHtml(t('list.otpCopyShort', { code: msg.otpCode }))}">
                                    <span>${escapeHtml(msg.otpCode)}</span>
                                    ${iconSvg('copy', 'icon-sm')}
                                  </button>`
                                : '<span class="no-code"></span>'
                        }
                        <div class="time" title="${escapeHtml(formatLocalDateTime(msg.receivedAtUtc))}">${escapeHtml(timeLabel)}</div>
                        <div class="row-actions">
                            <button type="button" class="pin-btn ${msg.isPinned ? 'pinned' : ''}" data-pin-msg="${msg.id}" title="${escapeHtml(t(msg.isPinned ? 'reader.unpin' : 'reader.pin'))}" aria-label="${escapeHtml(t(msg.isPinned ? 'reader.unpin' : 'reader.pin'))}">
                                ${iconSvg('pin', 'icon-sm')}
                            </button>
                            <button type="button" data-msg-more="${msg.id}" title="${escapeHtml(t('reader.moreActions'))}" aria-label="${escapeHtml(t('reader.moreActions'))}" aria-expanded="false">
                                ${iconSvg('ellipsis', 'icon-sm')}
                            </button>
                        </div>
                    </div>
                </article>
            `;
        })
        .join('');

    const paginationHtml =
        res.totalPages > 1
            ? `
                <div class="list-pagination">
                    <span>${escapeHtml(t('common.pageInfo', { page: res.page, totalPages: res.totalPages, total: res.total }))}</span>
                    <div class="pagination-controls">
                        <button type="button" class="outline btn-sm" id="page-prev-btn" ${res.page <= 1 ? 'disabled' : ''}>${escapeHtml(t('common.prev'))}</button>
                        <button type="button" class="outline btn-sm" id="page-next-btn" ${res.page >= res.totalPages ? 'disabled' : ''}>${escapeHtml(t('common.next'))}</button>
                    </div>
                </div>
            `
            : '';

    listEl.innerHTML = cardsHtml + paginationHtml;
    listEl.scrollTop = prevScroll;
}

export function updatePreviewToggleUi(state) {
    const btn = document.getElementById('togglePreviewBtn');
    if (!btn) return;
    const isOpen = state.selectedMessageId !== null && state.selectedMessageDetail !== null;
    const tip = t(isOpen ? 'list.closeReader' : 'list.reopenLast');
    btn.setAttribute('aria-pressed', isOpen ? 'true' : 'false');
    btn.title = tip;
    btn.setAttribute('aria-label', tip);
}

const NAMED_CSS_COLORS = {
    black: [0, 0, 0, 1],
    white: [255, 255, 255, 1],
    gray: [128, 128, 128, 1],
    grey: [128, 128, 128, 1],
    silver: [192, 192, 192, 1],
    darkgray: [169, 169, 169, 1],
    darkgrey: [169, 169, 169, 1],
    lightgray: [211, 211, 211, 1],
    lightgrey: [211, 211, 211, 1],
    dimgray: [105, 105, 105, 1],
    dimgrey: [105, 105, 105, 1],
    red: [255, 0, 0, 1],
    green: [0, 128, 0, 1],
    blue: [0, 0, 255, 1],
    navy: [0, 0, 128, 1],
    teal: [0, 128, 128, 1],
    aqua: [0, 255, 255, 1],
    cyan: [0, 255, 255, 1],
    maroon: [128, 0, 0, 1],
    purple: [128, 0, 128, 1],
    olive: [128, 128, 0, 1],
    yellow: [255, 255, 0, 1],
    orange: [255, 165, 0, 1],
    lime: [0, 255, 0, 1],
    fuchsia: [255, 0, 255, 1],
    transparent: [0, 0, 0, 0],
};

function parseCssColor(raw) {
    if (!raw || typeof raw !== 'string') return null;
    const val = raw.trim().toLowerCase();
    if (NAMED_CSS_COLORS[val]) return NAMED_CSS_COLORS[val];

    const hex = val.match(/^#([0-9a-f]{3,8})$/i);
    if (hex) {
        const h = hex[1];
        if (h.length === 3 || h.length === 4) {
            const r = parseInt(h[0] + h[0], 16);
            const g = parseInt(h[1] + h[1], 16);
            const b = parseInt(h[2] + h[2], 16);
            const a = h.length === 4 ? parseInt(h[3] + h[3], 16) / 255 : 1;
            return [r, g, b, a];
        }
        if (h.length === 6 || h.length === 8) {
            const r = parseInt(h.slice(0, 2), 16);
            const g = parseInt(h.slice(2, 4), 16);
            const b = parseInt(h.slice(4, 6), 16);
            const a = h.length === 8 ? parseInt(h.slice(6, 8), 16) / 255 : 1;
            return [r, g, b, a];
        }
    }

    const rgb = val.match(/^rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)(?:\s*[,/]\s*([\d.]+))?\s*\)$/);
    if (rgb) {
        return [
            Math.min(255, Math.max(0, Number(rgb[1]))),
            Math.min(255, Math.max(0, Number(rgb[2]))),
            Math.min(255, Math.max(0, Number(rgb[3]))),
            rgb[4] !== undefined ? Math.min(1, Math.max(0, Number(rgb[4]))) : 1,
        ];
    }

    return null;
}

function relativeLuminance(r, g, b) {
    const channel = (c) => {
        const v = c / 255;
        return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
    };
    return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
}

function rgbToHsl(r, g, b) {
    r /= 255;
    g /= 255;
    b /= 255;
    const max = Math.max(r, g, b);
    const min = Math.min(r, g, b);
    let h = 0;
    let s = 0;
    const l = (max + min) / 2;
    if (max !== min) {
        const d = max - min;
        s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
        if (max === r) h = (g - b) / d + (g < b ? 6 : 0);
        else if (max === g) h = (b - r) / d + 2;
        else h = (r - g) / d + 4;
        h /= 6;
    }
    return { h, s, l };
}

function hslToCssRgb(h, s, l) {
    let r;
    let g;
    let b;
    if (s === 0) {
        r = g = b = l;
    } else {
        const hue2rgb = (p, q, tVal) => {
            let t2 = tVal;
            if (t2 < 0) t2 += 1;
            if (t2 > 1) t2 -= 1;
            if (t2 < 1 / 6) return p + (q - p) * 6 * t2;
            if (t2 < 1 / 2) return q;
            if (t2 < 2 / 3) return p + (q - p) * (2 / 3 - t2) * 6;
            return p;
        };
        const q = l < 0.5 ? l * (1 + s) : l + s - l * s;
        const p = 2 * l - q;
        r = hue2rgb(p, q, h + 1 / 3);
        g = hue2rgb(p, q, h);
        b = hue2rgb(p, q, h - 1 / 3);
    }
    return `rgb(${Math.round(r * 255)}, ${Math.round(g * 255)}, ${Math.round(b * 255)})`;
}

function parsePixelLength(raw) {
    if (!raw) return null;
    const m = String(raw).trim().match(/^(\d+(?:\.\d+)?)(?:px)?$/i);
    return m ? Number(m[1]) : null;
}

function isTrackingPixelImg(img) {
    const wAttr = parsePixelLength(img.getAttribute('width'));
    const hAttr = parsePixelLength(img.getAttribute('height'));
    const wStyle = parsePixelLength(img.style?.width);
    const hStyle = parsePixelLength(img.style?.height);
    const w = wStyle ?? wAttr;
    const h = hStyle ?? hAttr;
    if (w !== null && h !== null && w <= 2 && h <= 2) return true;
    const alt = (img.getAttribute('alt') || '').trim();
    return alt === '' && w !== null && w <= 2;
}

export function adaptHtmlForDarkTheme(htmlBody, options = {}) {
    if (!htmlBody) return '';
    const {
        cleanMode = false,
        adaptColors = true,
        blockedImageLabel = t('reader.blockedImagePlaceholder'),
    } = options;
    const parser = new DOMParser();
    const doc = parser.parseFromString(htmlBody, 'text/html');
    const bgLumMap = new WeakMap();
    const DARK_BASE_LUM = 0.012;

    for (const img of Array.from(doc.body.querySelectorAll('img'))) {
        const src = (img.getAttribute('src') || '').trim();
        if (src && src.toLowerCase().startsWith('data:')) {
            continue;
        }
        if (src) {
            img.removeAttribute('src');
        }
        if (isTrackingPixelImg(img)) {
            img.remove();
            continue;
        }
        const altText = (img.getAttribute('alt') || '').trim();
        const ph = doc.createElement('span');
        ph.className = 'blocked-img-ph';
        ph.setAttribute('title', blockedImageLabel);
        ph.textContent = altText !== '' ? `[${blockedImageLabel}: ${altText}]` : `[${blockedImageLabel}]`;
        img.replaceWith(ph);
    }

    if (cleanMode) {
        const stripAttrs = ['style', 'bgcolor', 'color', 'align', 'valign', 'width', 'height', 'cellpadding', 'cellspacing', 'border', 'face', 'size'];
        for (const el of Array.from(doc.body.querySelectorAll('*'))) {
            for (const attr of stripAttrs) {
                if (el.hasAttribute(attr)) el.removeAttribute(attr);
            }
        }
    }

    for (const table of Array.from(doc.body.querySelectorAll('table'))) {
        if (table.parentElement && table.parentElement.closest('table')) {
            continue;
        }
        const firstRowCells = table.rows?.[0]?.cells?.length || 0;
        const maxRowCols = Array.from(table.rows || []).reduce((acc, r) => Math.max(acc, r.cells?.length || 0), 0);
        const hasHeaderCells = Boolean(table.querySelector('thead, th'));
        const attrWidth = parsePixelLength(table.getAttribute('width')) ?? 0;
        if (hasHeaderCells || maxRowCols >= 3 || firstRowCells >= 3 || (!cleanMode && attrWidth > 340)) {
            table.classList.add('mail-data-table');
            const scrollWrap = doc.createElement('div');
            scrollWrap.className = 'mail-table-scroll';
            table.parentNode.insertBefore(scrollWrap, table);
            scrollWrap.appendChild(table);
        } else {
            table.classList.add('mail-layout-table');
        }
    }

    if (!adaptColors || cleanMode) {
        return doc.body.innerHTML;
    }

    const all = Array.from(doc.body.querySelectorAll('*'));
    for (const el of all) {
        const parentLum = el.parentElement && bgLumMap.has(el.parentElement)
            ? bgLumMap.get(el.parentElement)
            : DARK_BASE_LUM;
        let currentBgLum = parentLum;

        const legacyBg = el.getAttribute('bgcolor');
        if (legacyBg && !el.style.backgroundColor) {
            el.style.backgroundColor = legacyBg;
        }
        el.removeAttribute('bgcolor');

        if (el.tagName === 'FONT') {
            const legacyColor = el.getAttribute('color');
            if (legacyColor && !el.style.color) {
                el.style.color = legacyColor;
            }
            el.removeAttribute('color');
        }

        const bgRaw = el.style.backgroundColor;
        if (bgRaw) {
            const parsed = parseCssColor(bgRaw);
            if (parsed) {
                const [r, g, b, a] = parsed;
                if (a < 0.08) {
                    el.style.backgroundColor = 'transparent';
                } else {
                    const lum = relativeLuminance(r, g, b);
                    const { s } = rgbToHsl(r, g, b);
                    if (lum >= 0.62) {
                        const hasBoxFeel = Boolean(el.style.border || el.style.borderWidth || el.style.padding || el.style.paddingTop);
                        el.style.backgroundColor = hasBoxFeel ? '#242729' : 'transparent';
                        currentBgLum = hasBoxFeel ? 0.019 : DARK_BASE_LUM;
                    } else if (lum >= 0.25 && s < 0.14) {
                        el.style.backgroundColor = '#1e2123';
                        currentBgLum = 0.015;
                    } else {
                        currentBgLum = lum;
                    }
                }
            }
        }
        bgLumMap.set(el, currentBgLum);

        const fgRaw = el.style.color;
        if (fgRaw) {
            const parsed = parseCssColor(fgRaw);
            if (parsed && parsed[3] >= 0.1) {
                const [r, g, b] = parsed;
                const fgLum = relativeLuminance(r, g, b);
                const { h, s, l } = rgbToHsl(r, g, b);
                if (currentBgLum < 0.35 && fgLum < 0.42) {
                    if (s < 0.16) {
                        el.style.color = fgLum < 0.12 ? '#E3E6E4' : '#C7CCCA';
                    } else {
                        el.style.color = hslToCssRgb(h, Math.max(0.45, Math.min(0.85, s)), Math.max(l, 0.68));
                    }
                } else if (currentBgLum >= 0.45 && fgLum > 0.35) {
                    el.style.color = '#202522';
                }
            }
        }

        for (const prop of ['borderColor', 'borderTopColor', 'borderRightColor', 'borderBottomColor', 'borderLeftColor']) {
            const bRaw = el.style[prop];
            if (!bRaw) continue;
            const parsed = parseCssColor(bRaw);
            if (parsed && parsed[3] >= 0.1) {
                const lum = relativeLuminance(parsed[0], parsed[1], parsed[2]);
                if (lum > 0.72 || lum < 0.08) {
                    el.style[prop] = '#34383B';
                }
            }
        }
    }

    return doc.body.innerHTML;
}

export function extractSafeMessageLinks(msg, hydratedHtml = null) {
    const found = [];
    const seenUrls = new Set();

    const pushCandidate = (rawUrl, label = '') => {
        if (!rawUrl || typeof rawUrl !== 'string') return;
        let parsed;
        try {
            parsed = new URL(rawUrl.trim());
        } catch {
            return;
        }
        if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
            return;
        }
        const href = parsed.toString();
        if (seenUrls.has(href)) return;
        seenUrls.add(href);

        const cleanLabel = String(label || '').trim() || parsed.hostname + parsed.pathname;
        let suspiciousMismatch = false;
        const labelDomainMatch = cleanLabel.match(/^https?:\/\/([^/\s]+)/i);
        if (labelDomainMatch && labelDomainMatch[1].toLowerCase() !== parsed.hostname.toLowerCase()) {
            suspiciousMismatch = true;
        }

        found.push({
            href,
            label: cleanLabel.slice(0, 120),
            host: parsed.hostname,
            isInsecureHttp: parsed.protocol === 'http:',
            isPunycode: parsed.hostname.startsWith('xn--') || parsed.hostname.includes('.xn--'),
            suspiciousMismatch,
        });
    };

    const htmlSrc = hydratedHtml || msg?.htmlSanitized || '';
    if (htmlSrc) {
        try {
            const doc = new DOMParser().parseFromString(htmlSrc, 'text/html');
            for (const a of Array.from(doc.querySelectorAll('a[href]'))) {
                if (found.length >= 12) break;
                pushCandidate(a.getAttribute('href') || '', a.textContent || '');
            }
        } catch {
            // Ignore malformed snippet parsing cleanly
        }
    }

    if (msg?.textBody && found.length < 12) {
        const matches = String(msg.textBody).match(/https?:\/\/[^\s<>"')\]]+/gi) || [];
        for (const raw of matches) {
            if (found.length >= 12) break;
            const trimmed = raw.replace(/[.,;:!?]+$/, '');
            pushCandidate(trimmed, '');
        }
    }

    return found;
}

export function estimateHtmlFrameHeight(htmlBody, fullWidth = false) {
    if (!htmlBody) return 48;
    const parser = new DOMParser();
    const doc = parser.parseFromString(htmlBody, 'text/html');

    const paneEl = document.getElementById('reader');
    const availableW = paneEl && paneEl.clientWidth > 0 ? paneEl.clientWidth : (window.innerWidth || 1024);
    const isMobile = window.matchMedia('(max-width: 760px)').matches;
    const contentW = isMobile
        ? Math.max(240, availableW - 40)
        : fullWidth
          ? Math.max(300, availableW - 64)
          : Math.min(720, Math.max(280, availableW - 76));
    const charsPerLine = Math.max(24, Math.floor(contentW / 8.3));

    let totalLines = 0;
    let blockSpacing = 0;
    let imgHeight = 0;
    let lineChars = 0;

    const flushLine = () => {
        if (lineChars > 0) {
            totalLines += Math.max(1, Math.ceil(lineChars / charsPerLine));
            lineChars = 0;
        }
    };

    const BLOCK_TAGS = new Set(['P', 'DIV', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'LI', 'TR', 'BLOCKQUOTE', 'PRE', 'TABLE', 'HR']);
    const walk = (node) => {
        if (node.nodeType === Node.TEXT_NODE) {
            const collapsed = (node.nodeValue || '').replace(/\s+/g, ' ');
            if (collapsed.trim() !== '') {
                lineChars += collapsed.trim().length + 1;
            }
            return;
        }
        if (node.nodeType !== Node.ELEMENT_NODE) return;

        const tag = node.tagName;
        if (tag === 'BR') {
            if (lineChars === 0) totalLines += 1;
            else flushLine();
            return;
        }
        if (tag === 'IMG') {
            const src = node.getAttribute('src') || '';
            if (src) {
                const wAttr = Number(node.getAttribute('width') || 0);
                const hAttr = Number(node.getAttribute('height') || 0);
                if (wAttr > 2 || hAttr > 2 || (!wAttr && !hAttr)) {
                    imgHeight += hAttr > 2 ? Math.min(340, hAttr) + 12 : 48;
                }
            } else if ((node.getAttribute('alt') || '').trim() !== '') {
                lineChars += (node.getAttribute('alt') || '').trim().length + 1;
            }
            return;
        }

        const isBlock = BLOCK_TAGS.has(tag);
        if (isBlock) flushLine();
        for (const child of node.childNodes) {
            walk(child);
        }
        if (isBlock) {
            flushLine();
            if (tag === 'TABLE') blockSpacing += 44;
            else if (tag === 'H1' || tag === 'H2' || tag === 'H3') blockSpacing += 24;
            else if (tag === 'P' || tag.startsWith('H') || tag === 'BLOCKQUOTE' || tag === 'PRE') blockSpacing += 12;
            else if (tag === 'TR') blockSpacing += 14;
            else if (tag === 'HR') blockSpacing += 8;
        }
    };

    walk(doc.body);
    flushLine();

    if (totalLines === 0 && imgHeight === 0) totalLines = 1;

    const rawEstimate = Math.round(totalLines * 24 + blockSpacing + imgHeight + 36);
    const maxViewportCap = Math.max(280, Math.round((window.innerHeight || 900) * 0.65));
    return Math.min(maxViewportCap, Math.max(48, rawEstimate));
}

export function getActiveReaderViewMode(state, hasHtml) {
    if (!hasHtml || state.readerViewMode === 'plain') {
        return 'plain';
    }
    if (state.readerCleanMode) {
        return 'reader';
    }
    if (state.readerOriginalHtml) {
        return 'original';
    }
    return 'formatted';
}

export function buildSandboxedSrcdoc(htmlBody, resolvedTheme, { originalLook = false, cleanMode = false, uiScale = '100', fontSize = null } = {}) {
    const effectiveOriginal = Boolean(originalLook) && !cleanMode;
    const useDarkAdapted = resolvedTheme === 'dark' && !effectiveOriginal;
    const processedHtml = adaptHtmlForDarkTheme(htmlBody, {
        cleanMode: Boolean(cleanMode),
        adaptColors: useDarkAdapted,
    });
    const scaleFactor = Number(normalizeUiScale(uiScale ?? fontSize ?? '100')) / 100;
    const bgCol = useDarkAdapted ? '#17191B' : '#ffffff';
    const fgCol = useDarkAdapted ? '#E3E6E4' : '#202522';
    const linkCol = useDarkAdapted ? '#C4E86B' : '#456619';
    const codeBg = useDarkAdapted ? '#242729' : '#e8ebe7';
    const codeFg = useDarkAdapted ? '#E3E6E4' : '#202522';
    const borderCol = useDarkAdapted ? '#34383B' : '#cbd1cb';
    const quoteCol = useDarkAdapted ? '#C7CCCA' : '#434b46';
    const mutCol = useDarkAdapted ? '#969D9F' : '#606963';
    const pad = !useDarkAdapted && resolvedTheme === 'dark' ? '14px' : (cleanMode ? '6px 4px' : '4px 6px');
    const bodyFontSize = effectiveOriginal ? '15px' : `${(15.5 * scaleFactor).toFixed(2)}px`;
    const bodyLineHeight = cleanMode ? '1.7' : '1.62';
    const cleanCss = cleanMode
        ? `body { max-width: 66ch; } h1,h2,h3 { line-height: 1.3; margin-top: 1.1em; }`
        : '';

    return `<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src 'none'; connect-src 'none'; frame-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none';">
<style>
  html, body { margin: 0; padding: 0; background: ${bgCol}; color: ${fgCol}; }
  body { padding: ${pad}; font-family: Inter, system-ui, -apple-system, "Segoe UI", sans-serif; font-size: ${bodyFontSize}; line-height: ${bodyLineHeight}; max-width: 100%; overflow-wrap: anywhere; word-break: break-word; box-sizing: border-box; }
  p:first-child { margin-top: 0; }
  p:last-child { margin-bottom: 0; }
  a { color: ${linkCol}; overflow-wrap: anywhere; }
  img { max-width: 100%; height: auto; }
  table.mail-layout-table { max-width: 100%; border-collapse: collapse; }
  .mail-table-scroll { width: 100%; max-width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 10px 0; border-radius: 6px; }
  table.mail-data-table { width: max-content; min-width: 100%; border-collapse: collapse; }
  table.mail-data-table th, table.mail-data-table td { border: 1px solid ${borderCol}; padding: 6px 10px; vertical-align: top; white-space: normal; word-break: normal; }
  table.mail-data-table th { background: ${codeBg}; font-weight: 600; text-align: left; }
  .blocked-img-ph { display: inline-block; padding: 2px 7px; margin: 2px 0; border-radius: 5px; border: 1px solid ${borderCol}; background: ${codeBg}; color: ${mutCol}; font-size: 0.85em; }
  blockquote { margin: 10px 0; padding-left: 12px; border-left: 3px solid ${borderCol}; color: ${quoteCol}; }
  hr { border: 0; border-top: 1px solid ${borderCol}; margin: 14px 0; }
  code, pre { background: ${codeBg}; color: ${codeFg}; padding: 1px 5px; border-radius: 4px; font-size: 0.9em; }
  pre { padding: 10px 12px; overflow-x: auto; max-width: 100%; }
  ${cleanCss}
</style>
</head>
<body>${processedHtml}</body>
</html>`;
}

export function clampReaderHeightForViewport(desiredPx) {
    const maxViewportH = Math.max(240, (window.innerHeight || 900) - 140);
    return Math.min(maxViewportH, Math.max(48, Math.round(Number(desiredPx) || 48)));
}

export function applyReaderWidthUi(state) {
    const mode = state.settings.readerWidth === 'full' ? 'full' : 'compact';
    const scale = normalizeUiScale(state.settings.uiScale || state.settings.fontSize || '100');
    document.documentElement.dataset.readerWidth = mode;
    document.documentElement.dataset.uiScale = scale;
    document.documentElement.style.setProperty('--ui-scale', String(Number(scale) / 100));
    document.documentElement.dataset.density = state.settings.density || 'comfortable';

    const btn = document.getElementById('reader-width-toggle-btn');
    if (btn) {
        const isFull = mode === 'full';
        const tip = t(isFull ? 'reader.compactWidthTooltip' : 'reader.expandWidthTooltip');
        btn.classList.toggle('is-active', isFull);
        btn.setAttribute('aria-pressed', isFull ? 'true' : 'false');
        btn.setAttribute('title', tip);
        btn.setAttribute('aria-label', tip);
        const useEl = btn.querySelector('use');
        if (useEl) {
            useEl.setAttribute('href', getSpriteUrl(isFull ? 'minimize-2' : 'maximize-2'));
        }
    }

    const expandBtn = document.getElementById('readerExpandBtn');
    if (expandBtn) {
        const isFs = Boolean(state.readerFullscreen);
        const fsTip = t(isFs ? 'reader.fullscreenExit' : 'reader.fullscreenEnter');
        expandBtn.classList.toggle('is-active', isFs);
        expandBtn.setAttribute('aria-pressed', isFs ? 'true' : 'false');
        expandBtn.title = fsTip;
        expandBtn.setAttribute('aria-label', fsTip);
    }

    const wrap = document.getElementById('reader-iframe-wrap');
    if (wrap && wrap.dataset.rawHtmlLen) {
        if (wrap.dataset.customHeight === '1') {
            const curH = parseInt(wrap.style.height || '0', 10);
            if (curH > 0) {
                const clamped = clampReaderHeightForViewport(curH);
                if (clamped !== curH) wrap.style.height = `${clamped}px`;
            }
        } else if (!wrap.dataset.autoHeight || wrap.style.height === wrap.dataset.autoHeight) {
            const htmlForSize = state.selectedMessageDetail?._hydratedHtml || state.selectedMessageDetail?.htmlSanitized || '';
            if (htmlForSize) {
                const scaleFactor = Number(scale) / 100;
                const nextH = `${Math.round(estimateHtmlFrameHeight(htmlForSize, mode === 'full') * scaleFactor)}px`;
                wrap.style.height = nextH;
                wrap.dataset.autoHeight = nextH;
            }
        }
    }
}

export function renderReaderPane(state, resolvedTheme, hydratedHtml = null) {
    const readerEl = document.getElementById('reader');
    const bodyEl = document.getElementById('readerBody');
    const workspaceEl = document.getElementById('workspace');
    if (!readerEl || !bodyEl) return;

    const msg = state.selectedMessageDetail;
    const isOpen = Boolean(msg && state.selectedMessageId === msg.id);

    readerEl.classList.toggle('open', isOpen);
    readerEl.classList.toggle('is-fullscreen', isOpen && Boolean(state.readerFullscreen));
    if (workspaceEl) {
        workspaceEl.classList.toggle('reading', isOpen);
        workspaceEl.classList.toggle('is-reader-fullscreen', isOpen && Boolean(state.readerFullscreen));
    }
    updatePreviewToggleUi(state);

    if (!isOpen) {
        bodyEl.innerHTML = '';
        delete bodyEl.dataset.renderKey;
        delete bodyEl.dataset.renderedMsgId;
        applyReaderWidthUi(state);
        return;
    }

    const pinBtn = document.getElementById('readerPinBtn');
    if (pinBtn) {
        pinBtn.classList.toggle('pinned', Boolean(msg.isPinned));
        const pinLabel = t(msg.isPinned ? 'reader.unpin' : 'reader.pin');
        pinBtn.title = pinLabel;
        pinBtn.setAttribute('aria-label', pinLabel);
    }

    const hasHtml = Boolean(msg.htmlSanitized);
    const activeView = getActiveReaderViewMode(state, hasHtml);
    const useHtml = hasHtml && activeView !== 'plain';
    const currentScale = normalizeUiScale(state.settings.uiScale || state.settings.fontSize || '100');

    const viewMenuBtn = document.getElementById('reader-view-menu-btn');
    const viewLabelEl = document.getElementById('reader-view-label');
    const viewMap = {
        formatted: t('reader.viewFormatted'),
        reader: t('reader.viewReader'),
        plain: t('reader.viewPlain'),
        original: t('reader.viewOriginal'),
    };
    if (viewMenuBtn) viewMenuBtn.classList.toggle('is-active', activeView !== 'formatted');
    if (viewLabelEl) viewLabelEl.textContent = `${t('reader.viewMenu')}: ${viewMap[activeView] || t('reader.viewMenu')}`;

    const renderKey = JSON.stringify([
        msg.id,
        Boolean(msg.isPinned),
        Boolean(msg.isRead),
        Boolean(msg.isSpam),
        activeView,
        Boolean(state.showTechDetails),
        resolvedTheme,
        state.settings.locale,
        currentScale,
        state.settings.density || 'comfortable',
        Boolean(hydratedHtml),
    ]);

    if (bodyEl.dataset.renderKey === renderKey && bodyEl.firstElementChild !== null) {
        applyReaderWidthUi(state);
        return;
    }

    const sameMessage = Number(bodyEl.dataset.renderedMsgId) === msg.id;
    const prevScroll = sameMessage ? bodyEl.scrollTop : 0;

    bodyEl.dataset.renderKey = renderKey;
    bodyEl.dataset.renderedMsgId = String(msg.id);

    const senderDisplay = msg.senderName || msg.senderAddress || '(unknown)';
    const senderAddrLine = msg.senderName && msg.senderAddress ? msg.senderAddress : '';
    const initials = getSenderInitials(msg.senderName, msg.senderAddress);
    const headerToDiffers =
        msg.headerTo && !msg.headerTo.toLowerCase().includes(msg.envelopeRecipient.toLowerCase());
    const downloadAttachments = (msg.attachments || []).filter((a) => !a.isInline || !a.isSafeInlineImage);
    const safeLinks = extractSafeMessageLinks(msg, hydratedHtml);

    bodyEl.innerHTML = `
        <div class="reader-content-shell">
            <h2>${escapeHtml(msg.subject || '(no subject)')}</h2>

            <div class="from">
                <div class="avatar" aria-hidden="true">${escapeHtml(initials)}</div>
                <div class="from-meta">
                    <strong>${escapeHtml(senderDisplay)}</strong>
                    ${senderAddrLine ? `<div class="small muted">${escapeHtml(senderAddrLine)}</div>` : ''}
                    <div class="small muted">
                        ${escapeHtml(t('reader.to'))}: <span class="mono">${escapeHtml(msg.envelopeRecipient)}</span>
                        ${msg.collectionName ? ` · <span>${escapeHtml(msg.collectionName)}</span>` : ''}
                        · <span title="${escapeHtml(formatUtcDateTime(msg.receivedAtUtc))}">${escapeHtml(formatLocalDateTime(msg.receivedAtUtc))}</span>
                        · <span class="category-tag">${escapeHtml(t('categories.' + msg.category))}</span>
                    </div>
                    ${headerToDiffers ? `<div class="mismatch-hint">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(t('reader.envelopeMismatchHint'))}</span></div>` : ''}
                </div>
            </div>

            ${
                msg.isSpam
                    ? `<div class="reader-notice is-warning">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(t('reader.spamBanner', { reason: msg.spamReason || 'Spam' }))}</span></div>`
                    : ''
            }

            ${
                msg.attachmentWarnings && msg.attachmentWarnings.length > 0
                    ? `<div class="reader-notice is-warning">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(t('reader.attachmentWarningsTitle'))}: ${escapeHtml(msg.attachmentWarnings.join(' '))}</span></div>`
                    : ''
            }

            ${
                msg.otpCode
                    ? `<div class="reader-code">
                           <div>
                               <div class="small muted">${escapeHtml(t('reader.otpCardTitle', { recipient: msg.envelopeRecipient }))}</div>
                               <strong class="mono">${escapeHtml(msg.otpCode)}</strong>
                           </div>
                           <div class="spacer"></div>
                           <button type="button" class="outline" id="reader-otp-copy-btn" data-inline-otp="${escapeHtml(msg.otpCode)}">
                               ${iconSvg('copy', 'icon-sm')}
                               <span>${escapeHtml(t('reader.copyCode'))}</span>
                           </button>
                       </div>`
                    : ''
            }

            ${
                downloadAttachments.length > 0
                    ? `<div class="reader-attachments">
                           ${downloadAttachments
                               .map(
                                   (att) => `
                               <a class="attachment-chip" href="/api/attachments/${att.id}" download="${escapeHtml(att.filename)}">
                                   ${iconSvg('download', 'icon-sm')}
                                   <span>${escapeHtml(att.filename)}</span>
                                   <span class="attachment-size">${escapeHtml(formatBytes(att.sizeBytes))}</span>
                               </a>
                           `
                               )
                               .join('')}
                       </div>`
                    : ''
            }

            <div class="reader-body-wrap">
                ${
                    useHtml
                        ? `<div class="reader-iframe-wrap ${activeView === 'original' ? 'is-original' : ''}" id="reader-iframe-wrap" data-raw-html-len="${String((hydratedHtml ?? msg.htmlSanitized ?? '').length)}">
                               <iframe id="reader-iframe" class="reader-iframe" sandbox="" referrerpolicy="no-referrer" title="${escapeHtml(msg.subject)}"></iframe>
                           </div>`
                        : `<pre class="reader-plain">${escapeHtml(msg.textBody || t('reader.noBody'))}</pre>`
                }
            </div>

            ${
                safeLinks.length > 0
                    ? `<div class="reader-links-card">
                           <div class="reader-links-head">
                               <span>${escapeHtml(t('reader.linksTitle'))} (${safeLinks.length})</span>
                               <span class="small muted">${escapeHtml(t('reader.linksSafetyNote'))}</span>
                           </div>
                           <div class="reader-links-list">
                               ${safeLinks
                                   .map(
                                       (lnk) => `
                                   <div class="reader-link-row">
                                       <div class="reader-link-dest">
                                           <div class="reader-link-label">
                                               ${escapeHtml(lnk.label)}
                                               ${lnk.isInsecureHttp ? ` <span class="admin-badge is-warning">${escapeHtml(t('reader.linksInsecure'))}</span>` : ''}
                                               ${lnk.isPunycode || lnk.suspiciousMismatch ? ` <span class="admin-badge is-warning">${escapeHtml(t('reader.linksPunycode'))}</span>` : ''}
                                           </div>
                                           <div class="reader-link-url">${escapeHtml(lnk.href)}</div>
                                       </div>
                                       <div class="reader-link-actions">
                                           <button type="button" class="outline btn-sm" data-copy-link="${escapeHtml(lnk.href)}">
                                               ${iconSvg('copy', 'icon-sm')}
                                               <span>${escapeHtml(t('common.copy'))}</span>
                                           </button>
                                           <a class="reader-link-open" href="${escapeHtml(lnk.href)}" target="_blank" rel="noopener noreferrer nofollow">
                                               <span>${escapeHtml(t('reader.linksOpen'))}</span>
                                               ${iconSvg('external-link', 'icon-sm')}
                                           </a>
                                       </div>
                                   </div>
                               `
                                   )
                                   .join('')}
                           </div>
                       </div>`
                    : ''
            }

            <details class="security" id="readerSecurityDetails" ${state.showTechDetails ? 'open' : ''}>
                <summary>${iconSvg('shield-check', 'icon-sm')}<span>${escapeHtml(useHtml && msg.hasRemoteResourcesBlocked ? t('reader.sandboxCollapsedLabel') : t('reader.techDetailsToggle'))}</span></summary>
                <p class="small muted" style="margin:0.55rem 0;">${escapeHtml(t('reader.remoteBlockedNotice'))}</p>
                <div class="tech-kv-grid">
                    <span class="meta-key">${escapeHtml(t('reader.techEnvelopeRcpt'))}</span>
                    <span class="meta-mono">${escapeHtml(msg.envelopeRecipient)}</span>
                    <span class="meta-key">${escapeHtml(t('reader.techEnvelopeSender'))}</span>
                    <span class="meta-mono">${escapeHtml(msg.envelopeSender || '—')}</span>
                    <span class="meta-key">${escapeHtml(t('reader.techHeaderTo'))}</span>
                    <span class="meta-mono">${escapeHtml(msg.headerTo || '—')}</span>
                    ${msg.headerCc ? `<span class="meta-key">${escapeHtml(t('reader.techHeaderCc'))}</span><span class="meta-mono">${escapeHtml(msg.headerCc)}</span>` : ''}
                    ${msg.messageIdHeader ? `<span class="meta-key">${escapeHtml(t('reader.techMessageId'))}</span><span class="meta-mono">${escapeHtml(msg.messageIdHeader)}</span>` : ''}
                    ${msg.authResults ? `<span class="meta-key">SPF / DKIM / DMARC</span><span class="meta-mono">SPF=${escapeHtml(msg.authResults.spf || '—')} DKIM=${escapeHtml(msg.authResults.dkim || '—')} DMARC=${escapeHtml(msg.authResults.dmarc || '—')}</span>` : ''}
                </div>
                <pre class="raw-headers-box">${escapeHtml(msg.rawHeaders)}</pre>
            </details>
        </div>
    `;

    if (useHtml) {
        const htmlToRender = hydratedHtml ?? msg.htmlSanitized;
        const wrap = document.getElementById('reader-iframe-wrap');
        const iframe = document.getElementById('reader-iframe');
        if (wrap) {
            const scaleFactor = Number(currentScale) / 100;
            const autoH = Math.round(estimateHtmlFrameHeight(htmlToRender, state.settings.readerWidth === 'full') * scaleFactor);
            const savedHeight = getSavedReaderHeight(msg.id);
            wrap.dataset.msgId = String(msg.id);
            wrap.dataset.autoHeight = `${autoH}px`;
            wrap.dataset.programmaticStamp = String(Date.now());
            if (savedHeight) {
                wrap.style.height = `${clampReaderHeightForViewport(savedHeight.h)}px`;
                wrap.dataset.customHeight = '1';
            } else {
                wrap.style.height = `${autoH}px`;
                delete wrap.dataset.customHeight;
            }
        }
        if (iframe) {
            iframe.srcdoc = buildSandboxedSrcdoc(htmlToRender, resolvedTheme, {
                originalLook: activeView === 'original',
                cleanMode: activeView === 'reader',
                uiScale: currentScale,
            });
        }
    }

    applyReaderWidthUi(state);
    bodyEl.scrollTop = sameMessage ? prevScroll : 0;
}

export function renderAddressesView(container, state) {
    if (!container) return;
    const prevScroll = container.scrollTop;

    const colFilter = state.addressViewCollectionFilter || 'all';
    const domainFilter = state.addressViewDomainFilter || 'all';
    const statusFilter = state.addressViewStatusFilter || 'all';
    const search = (state.addressViewSearch || '').trim().toLowerCase();
    const filterDoms = Array.isArray(state.filterDomains) ? state.filterDomains : [];

    const filtered = state.addresses.filter((addr) => {
        if (colFilter === 'uncategorized' && addr.collectionId !== null && addr.collectionId !== undefined) {
            return false;
        }
        if (colFilter !== 'all' && colFilter !== 'uncategorized' && Number(addr.collectionId) !== Number(colFilter)) {
            return false;
        }
        if (domainFilter !== 'all' && String(addr.domain || '') !== String(domainFilter)) {
            return false;
        }
        if (statusFilter === 'active' && !['active', 'paused'].includes(addr.effectiveState)) {
            return false;
        }
        if (statusFilter === 'archive' && !['expired', 'deleted'].includes(addr.effectiveState)) {
            return false;
        }
        if (search) {
            const colName = getCollectionDisplayName(addr.collectionId, state.collections).toLowerCase();
            if (
                !addr.fullAddress.toLowerCase().includes(search) &&
                !(addr.siteDomain || '').toLowerCase().includes(search) &&
                !colName.includes(search)
            ) {
                return false;
            }
        }
        return true;
    });

    const cols = state.collections || [];
    const activeInputFocused = document.activeElement?.id === 'addressSearchInput';
    const selStart = activeInputFocused ? document.activeElement.selectionStart : null;

    const summaryLabel = filtered.length === 1
        ? t('addresses.summaryTotalOne')
        : t('addresses.summaryTotal', { count: filtered.length });

    container.innerHTML = `
        <div class="address-heading">
            <h1>${escapeHtml(t('nav.addresses'))}</h1>
            <span class="muted">${escapeHtml(summaryLabel)}</span>
            <div class="spacer"></div>
            <button type="button" class="outline btn-sm" id="addressesNewCollectionBtn">
                ${iconSvg('plus', 'icon-sm')}
                <span>${escapeHtml(t('sidebar.newCollection'))}</span>
            </button>
        </div>

        <div class="collections-strip" aria-label="${escapeHtml(t('sidebar.collections'))}">
            <div class="collection-pill ${colFilter === 'all' ? 'is-active' : ''}">
                <button type="button" data-addr-col-filter="all">${escapeHtml(t('addresses.allCollectionsFilter'))} (${state.addresses.length})</button>
            </div>
            ${cols
                .map(
                    (c) => `
                <div class="collection-pill ${colFilter === String(c.id) ? 'is-active' : ''}">
                    <button type="button" data-addr-col-filter="${c.id}">${iconSvg('folder', 'icon-sm')}<span>${escapeHtml(c.name)}</span> <span class="muted">(${c.addressCount})</span></button>
                    <button type="button" data-rename-collection="${c.id}" title="${escapeHtml(t('sidebar.renameCollection'))}" aria-label="${escapeHtml(t('sidebar.renameCollection'))} ${escapeHtml(c.name)}">${iconSvg('edit-2', 'icon-sm')}</button>
                    <button type="button" data-delete-collection="${c.id}" title="${escapeHtml(t('sidebar.deleteCollection'))}" aria-label="${escapeHtml(t('sidebar.deleteCollection'))} ${escapeHtml(c.name)}">${iconSvg('trash-2', 'icon-sm')}</button>
                </div>
            `
                )
                .join('')}
            <div class="collection-pill ${colFilter === 'uncategorized' ? 'is-active' : ''}">
                <button type="button" data-addr-col-filter="uncategorized">${escapeHtml(t('sidebar.uncategorized'))} <span class="muted">(${state.addresses.filter((a) => !a.collectionId && a.status !== 'deleted').length})</span></button>
            </div>
        </div>

        <div class="address-filters-row">
            <input type="search" id="addressSearchInput" class="text-input" value="${escapeHtml(state.addressViewSearch || '')}" placeholder="${escapeHtml(t('addresses.searchPlaceholder'))}" aria-label="${escapeHtml(t('addresses.searchPlaceholder'))}" autocomplete="off">
            <select id="addressCollectionSelect" class="select-input" aria-label="${escapeHtml(t('sidebar.collections'))}">
                <option value="all" ${colFilter === 'all' ? 'selected' : ''}>${escapeHtml(t('addresses.allCollectionsFilter'))}</option>
                ${cols.map((c) => `<option value="${c.id}" ${colFilter === String(c.id) ? 'selected' : ''}>${escapeHtml(c.name)}</option>`).join('')}
                <option value="uncategorized" ${colFilter === 'uncategorized' ? 'selected' : ''}>${escapeHtml(t('sidebar.uncategorized'))}</option>
            </select>
            ${
                filterDoms.length > 1
                    ? `<select id="addressDomainSelect" class="select-input" aria-label="${escapeHtml(t('addresses.domainFilterLabel'))}">
                        <option value="all" ${domainFilter === 'all' ? 'selected' : ''}>${escapeHtml(t('addresses.allDomainsFilter'))}</option>
                        ${filterDoms.map((d) => `<option value="${escapeHtml(d.domain)}" ${domainFilter === d.domain ? 'selected' : ''}>@${escapeHtml(d.unicodeDomain ? `${d.domain} (${d.unicodeDomain})` : d.domain)}</option>`).join('')}
                       </select>`
                    : ''
            }
            <select id="addressStatusSelect" class="select-input" aria-label="${escapeHtml(t('addresses.allStatusesFilter'))}">
                <option value="all" ${statusFilter === 'all' ? 'selected' : ''}>${escapeHtml(t('addresses.allStatusesFilter'))}</option>
                <option value="active" ${statusFilter === 'active' ? 'selected' : ''}>${escapeHtml(t('addresses.statusActive'))}</option>
                <option value="archive" ${statusFilter === 'archive' ? 'selected' : ''}>${escapeHtml(t('addresses.statusArchive'))}</option>
            </select>
        </div>

        <div class="address-list">
            ${
                filtered.length > 0
                    ? filtered
                          .map((addr) => {
                              const isSelected = addr.id === state.activeAddressId;
                              const isDeleted = addr.status === 'deleted';
                              const isPaused = addr.status === 'paused';
                              const statusBadge =
                                  addr.effectiveState === 'deleted'
                                      ? `<span class="admin-badge is-danger">${escapeHtml(t('ttl.expired'))}</span>`
                                      : addr.effectiveState === 'expired'
                                        ? `<span class="admin-badge is-warning">${escapeHtml(t('ttl.expired'))}</span>`
                                        : addr.effectiveState === 'paused'
                                          ? `<span class="admin-badge is-muted">${escapeHtml(t('ttl.paused'))}</span>`
                                          : '';
                              const ttlText = addr.isPermanent
                                  ? t('ttl.never')
                                  : formatAddressTtlLabel(addr);
                              return `
                                <div class="address-card ${isSelected ? 'active' : ''}">
                                    <div class="addrmark" aria-hidden="true">${iconSvg('mail')}</div>
                                    <div class="address-card-main">
                                        <div class="name">${escapeHtml(addr.fullAddress)} ${statusBadge}</div>
                                        <div class="meta">
                                            ${escapeHtml(ttlText)}
                                            · ${escapeHtml(t('addresses.messagesCount', { count: addr.totalCount || 0 }))}
                                            ${addr.unreadCount > 0 ? ` · ${escapeHtml(t('sidebar.newCount', { count: addr.unreadCount }))}` : ''}
                                            ${addr.siteDomain ? ` · ${escapeHtml(addr.siteDomain)}` : ''}
                                        </div>
                                    </div>
                                    <div class="address-card-actions">
                                        <select class="move-folder" data-move-address-collection="${addr.id}" aria-label="${escapeHtml(t('addresses.moveCollection', { address: addr.fullAddress }))}" ${isDeleted ? 'disabled' : ''}>
                                            <option value="none" ${addr.collectionId === null ? 'selected' : ''}>${escapeHtml(t('sidebar.uncategorized'))}</option>
                                            ${cols.map((c) => `<option value="${c.id}" ${Number(addr.collectionId) === Number(c.id) ? 'selected' : ''}>${escapeHtml(c.name)}</option>`).join('')}
                                        </select>
                                        <button type="button" class="icon-btn" data-copy="${escapeHtml(addr.fullAddress)}" title="${escapeHtml(t('common.copy'))}" aria-label="${escapeHtml(t('common.copy'))} ${escapeHtml(addr.fullAddress)}">
                                            ${iconSvg('copy', 'icon-sm')}
                                        </button>
                                        <button type="button" class="icon-btn" data-open-address-inbox="${addr.id}" title="${escapeHtml(t('addresses.openInbox'))}" aria-label="${escapeHtml(t('addresses.openInbox'))} ${escapeHtml(addr.fullAddress)}">
                                            ${iconSvg('chevron-right', 'icon-sm')}
                                        </button>
                                        ${
                                            !isDeleted
                                                ? `<button type="button" class="icon-btn" data-open-ttl-modal="${addr.id}" title="${escapeHtml(t('addresses.changeTtl'))}" aria-label="${escapeHtml(t('addresses.changeTtl'))}">${iconSvg('clock', 'icon-sm')}</button>
                                                   <button type="button" class="icon-btn" data-toggle-pause="${addr.id}" title="${escapeHtml(t(isPaused ? 'addresses.resume' : 'addresses.pause'))}" aria-label="${escapeHtml(t(isPaused ? 'addresses.resume' : 'addresses.pause'))}">${iconSvg(isPaused ? 'play' : 'pause', 'icon-sm')}</button>
                                                   <button type="button" class="icon-btn" data-open-delete-addr="${addr.id}" title="${escapeHtml(t('addresses.deleteConfirm'))}" aria-label="${escapeHtml(t('addresses.deleteConfirm'))}" style="color:var(--danger);">${iconSvg('trash-2', 'icon-sm')}</button>`
                                                : ''
                                        }
                                    </div>
                                </div>
                              `;
                          })
                          .join('')
                    : `<div class="muted">${escapeHtml(t('addresses.noMatchingAddresses'))}</div>`
            }
        </div>
    `;

    container.scrollTop = prevScroll;
    if (activeInputFocused) {
        const nextInp = document.getElementById('addressSearchInput');
        if (nextInp) {
            nextInp.focus();
            if (selStart !== null) {
                try {
                    nextInp.setSelectionRange(selStart, selStart);
                } catch {
                    // Ignore non-selectable inputs cleanly
                }
            }
        }
    }
}

export function renderSettingsView(container, state) {
    if (!container) return;
    const activeTab = normalizeSettingsTab(state.settingsTab);
    const mobileNavOpen = Boolean(state.settingsMobileDrawerOpen);

    container.innerHTML = `
        <div class="settings-shell ${mobileNavOpen ? 'settings-nav-open' : ''}" id="settingsShell">
            <div class="settings-side-shade" id="settingsSideShade" ${mobileNavOpen ? '' : 'hidden'} aria-hidden="true"></div>

            <aside class="settings-sidebar" id="settingsSidebar" aria-label="${escapeHtml(t('settings.navSectionsLabel'))}">
                <div class="settings-side-head">
                    <div class="settings-side-brand">
                        <span class="settings-title-sm">${escapeHtml(t('settings.title'))}</span>
                        <span class="muted small">v${escapeHtml(state.appVersion || '1.4.1')}</span>
                    </div>
                    <button type="button" class="icon-btn settings-nav-close-btn" id="settingsCloseNavBtn" aria-label="${escapeHtml(t('common.close'))}">
                        ${iconSvg('panel-left', 'icon-sm')}
                    </button>
                </div>
                <nav class="settings-nav-list" aria-label="${escapeHtml(t('settings.navSectionsLabel'))}">
                    ${SETTINGS_TABS.map(
                        (tab) => `
                        <button type="button"
                                class="settings-nav-btn ${tab.id === activeTab ? 'is-active' : ''}"
                                data-settings-tab="${tab.id}"
                                ${tab.id === activeTab ? 'aria-current="page"' : ''}>
                            ${iconSvg(tab.icon, 'icon-sm')}
                            <span>${escapeHtml(t('settings.tabs.' + tab.id))}</span>
                        </button>
                    `
                    ).join('')}
                </nav>
            </aside>

            <div class="settings-main" id="settingsMain">
                <div class="settings-header">
                    <div class="settings-header-left">
                        <button type="button" class="btn btn-secondary btn-sm settings-mobile-nav-btn" id="settingsMobileNavBtn" aria-expanded="${mobileNavOpen ? 'true' : 'false'}" aria-controls="settingsSidebar">
                            ${iconSvg('panel-left', 'icon-sm')}
                            <span>${escapeHtml(t('settings.navMenu'))}</span>
                        </button>
                        <div>
                            <h1 class="settings-title">${escapeHtml(t('settings.tabs.' + activeTab))}</h1>
                            <p class="settings-subtitle">${escapeHtml(t('settings.tabSubtitles.' + activeTab))}</p>
                        </div>
                    </div>
                    <div class="settings-header-actions">
                        <button type="button" class="outline btn-sm" id="settingsBackBtn">
                            ${iconSvg('arrow-left', 'icon-sm')}
                            <span>${escapeHtml(t('settings.backToMail'))}</span>
                        </button>
                    </div>
                </div>

                <div class="settings-body" id="settings-tab-content">
                    ${renderActiveSettingsTab(activeTab, state)}
                </div>
            </div>
        </div>
    `;
}

function renderActiveSettingsTab(tab, state) {
    switch (tab) {
        case 'general':
            return `<div class="settings-two-col">${renderSettingsAppearanceTab(state)}${renderSettingsMailTab(state)}</div>`;
        case 'account':
            return renderSettingsAccountTab(state);
        case 'integration':
            return `<div class="settings-stack">${renderSettingsExtensionsSection(state)}${renderSettingsDevicesSection(state)}</div>`;
        case 'tokens':
            return renderSettingsTokensSection(state);
        default:
            return `<div class="settings-two-col">${renderSettingsAppearanceTab(state)}${renderSettingsMailTab(state)}</div>`;
    }
}

function renderSettingsAppearanceTab(state) {
    const curScale = normalizeUiScale(state.settings.uiScale || state.settings.fontSize || '100');
    return `
        <section class="settings-card">
            <h2>${escapeHtml(t('settings.appearanceGroup'))}</h2>

            <div class="form-field">
                <span class="form-label">${escapeHtml(t('settings.language'))}</span>
                <div class="segmented-2">
                    <button type="button" class="seg-btn ${state.settings.locale === 'en' ? 'is-active' : ''}" data-set-locale="en">English</button>
                    <button type="button" class="seg-btn ${state.settings.locale === 'ru' ? 'is-active' : ''}" data-set-locale="ru">Русский</button>
                </div>
            </div>

            <div class="form-field">
                <span class="form-label">${escapeHtml(t('settings.theme'))}</span>
                <div class="segmented-3">
                    <button type="button" class="seg-btn ${state.settings.theme === 'dark' ? 'is-active' : ''}" data-set-theme="dark">${escapeHtml(t('settings.themeDark'))}</button>
                    <button type="button" class="seg-btn ${state.settings.theme === 'light' ? 'is-active' : ''}" data-set-theme="light">${escapeHtml(t('settings.themeLight'))}</button>
                    <button type="button" class="seg-btn ${state.settings.theme === 'system' ? 'is-active' : ''}" data-set-theme="system">${escapeHtml(t('settings.themeSystem'))}</button>
                </div>
            </div>

            <div class="settings-form-pair">
                <div class="form-field">
                    <label class="form-label" for="settingsUiScale">${escapeHtml(t('settings.interfaceScale'))}</label>
                    <select id="settingsUiScale" class="select-input">
                        ${['90', '100', '110', '125', '150'].map((s) => `<option value="${s}" ${curScale === s ? 'selected' : ''}>${s}%</option>`).join('')}
                    </select>
                </div>

                <div class="form-field">
                    <span class="form-label">${escapeHtml(t('settings.density'))}</span>
                    <div class="segmented-2">
                        <button type="button" class="seg-btn ${(state.settings.density || 'comfortable') === 'compact' ? 'is-active' : ''}" data-set-density="compact">${escapeHtml(t('settings.densityCompact'))}</button>
                        <button type="button" class="seg-btn ${(state.settings.density || 'comfortable') === 'comfortable' ? 'is-active' : ''}" data-set-density="comfortable">${escapeHtml(t('settings.densityComfortable'))}</button>
                    </div>
                </div>
            </div>
        </section>
    `;
}

function renderSettingsMailTab(state) {
    const ttlChoices = ['10m', '1h', '24h', '7d', 'never'];
    return `
        <section class="settings-card">
            <h2>${escapeHtml(t('settings.mailGroup'))}</h2>

            <div class="form-field">
                <label class="form-label" for="settingsDefaultTtl">${escapeHtml(t('settings.defaultTtl'))}</label>
                <select id="settingsDefaultTtl" class="select-input">
                    ${ttlChoices.map((p) => `<option value="${p}" ${state.settings.defaultTtl === p ? 'selected' : ''}>${escapeHtml(t('ttl.' + p))}</option>`).join('')}
                </select>
            </div>

            <button type="button" class="toggle-row" id="toggle-sound-btn" aria-pressed="${state.settings.soundEnabled ? 'true' : 'false'}">
                <span>${escapeHtml(t('settings.sound'))}</span>
                <span class="toggle-pill" aria-hidden="true"></span>
            </button>

            <button type="button" class="toggle-row" id="toggle-desktop-btn" aria-pressed="${state.settings.desktopNotifications ? 'true' : 'false'}">
                <span>${escapeHtml(t('settings.desktopNotify'))}</span>
                <span class="toggle-pill" aria-hidden="true"></span>
            </button>
        </section>
    `;
}

function renderSettingsAccountTab(state) {
    const sys = state.systemStatus || {};
    const lim = state.limits || {};
    const usedB = Number(sys.storageUsedBytes || 0);
    const qB = Number(sys.storageLimitBytes || lim.quotaBytes || 0);
    const activeA = Number(sys.activeAddresses || state.addresses.filter((a) => a.effectiveState === 'active' || a.effectiveState === 'paused').length || 0);
    const maxA = Number(sys.maxActiveAddresses || lim.maxActiveAddresses || 0);
    const doms = Array.isArray(state.domains) ? state.domains : [];

    return `
        <section class="settings-card settings-account-card">
            <div class="admin-kv-list">
                <div class="admin-kv-row">
                    <span>${escapeHtml(t('settings.signedInAs'))}</span>
                    <strong class="mono">${escapeHtml(state.username)}</strong>
                </div>
                <div class="admin-kv-row">
                    <span>${escapeHtml(t('settings.accountRole'))}</span>
                    <strong>${escapeHtml(state.role === 'owner' ? t('settings.roleOwner') : t('settings.roleUser'))}</strong>
                </div>
                <div class="admin-kv-row">
                    <span>${escapeHtml(t('settings.ownUsage'))}</span>
                    <strong class="mono">${escapeHtml(formatBytes(usedB))} / ${escapeHtml(qB > 0 ? formatBytes(qB) : t('admin.storage.unlimited'))}</strong>
                </div>
                <div class="admin-kv-row">
                    <span>${escapeHtml(t('settings.addressLimit'))}</span>
                    <strong class="mono">${activeA} / ${escapeHtml(maxA > 0 ? String(maxA) : t('settings.unlimited'))}</strong>
                </div>
                <div class="admin-kv-row">
                    <span>${escapeHtml(t('settings.allowedDomains'))}</span>
                    <span class="mono small">${doms.length > 0 ? escapeHtml(doms.map((d) => d.domain).join(', ')) : escapeHtml(t('settings.noDomainsAssigned'))}</span>
                </div>
            </div>
            <div class="settings-account-actions">
                ${
                    state.role === 'owner'
                        ? `<button type="button" class="outline" id="settingsOpenAdminBtn">
                               ${iconSvg('sliders-horizontal', 'icon-sm')}
                               <span>${escapeHtml(t('settings.openAdminConsole'))}</span>
                           </button>`
                        : ''
                }
                <button type="button" class="outline" id="settingsChangePwBtn">
                    ${iconSvg('key-round', 'icon-sm')}
                    <span>${escapeHtml(t('auth.changePassword'))}</span>
                </button>
                <button type="button" class="btn-danger" id="settingsLogoutBtn">
                    ${iconSvg('log-out', 'icon-sm')}
                    <span>${escapeHtml(t('auth.logout'))}</span>
                </button>
            </div>
        </section>
    `;
}

function renderSettingsExtensionsSection(state) {
    const cat = state.integrations?.catalog;
    const ff = cat?.firefox || {};
    const chr = cat?.chromium || {};
    const ffSigned = ff.signingStatus === 'signed' && typeof ff.downloadUrl === 'string' && ff.downloadUrl !== '';
    const ffNotBuilt = !ffSigned && (!ff.signingStatus || ff.signingStatus === 'not_built');
    const ffStatusBadge = ffSigned
        ? `<span class="admin-badge is-ok">${escapeHtml(t('settings.extStatusSigned'))}</span>`
        : `<span class="admin-badge is-muted">${escapeHtml(ff.signingStatus === 'pending' ? t('settings.extStatusPending') : (ffNotBuilt ? t('settings.extStatusNotBuilt') : t('settings.extStatusUnsigned')))}</span>`;
    const cwsAvailable = Boolean(chr.cwsPublished && typeof chr.cwsUrl === 'string' && chr.cwsUrl !== '');
    const chrZipAvailable = typeof chr.zipUrl === 'string' && chr.zipUrl !== '';
    const changelogItems = Array.isArray(cat?.changelog) ? cat.changelog : [];
    const ver = cat?.companionVersion || '1.0.3';
    const minSrv = cat?.minServerVersion || '1.4.0';
    const minFfBrowser = ff.minBrowserVersion || '140.0';
    const minChrBrowser = chr.minBrowserVersion || '116';
    const relUtc = cat?.releasedAtUtc ? formatLocalDateTime(cat.releasedAtUtc) : '—';
    const activeDevCount = (Array.isArray(state.integrations?.devices) ? state.integrations.devices : []).filter((d) => d.status === 'active').length;

    return `
        <div class="settings-stack">
            <div class="settings-section-toolbar">
                <div class="ext-meta-pills">
                    <span class="admin-badge is-muted mono">${escapeHtml(t('settings.extVersion'))}: v${escapeHtml(ver)}</span>
                    <span class="admin-badge is-muted mono">${escapeHtml(t('settings.extMinServer'))}: ${escapeHtml(minSrv)}+</span>
                    <span class="admin-badge is-muted">${escapeHtml(t('settings.extReleased'))}: ${escapeHtml(relUtc)}</span>
                </div>
                <span class="small muted">${escapeHtml(t('settings.extDeviceCountHint', { count: activeDevCount }))}</span>
            </div>

            <div class="reader-notice is-info ext-mobile-note">${iconSvg('globe', 'icon-sm')}<span>${escapeHtml(t('settings.extMobileNotice'))}</span></div>

            <div class="ext-platform-grid">
                <section class="ext-platform-card is-primary-browser">
                    <div class="ext-platform-head">
                        <div class="ext-platform-title-wrap">
                            <h2>${escapeHtml(t('settings.extFirefoxTitle'))}</h2>
                            <span class="admin-badge is-muted mono">v${escapeHtml(ver)}</span>
                        </div>
                        ${ffStatusBadge}
                    </div>
                    <p class="small muted">${escapeHtml(t('settings.extFirefoxDesc', { minBrowser: minFfBrowser }))}</p>
                    <div class="ext-actions-row">
                        ${
                            ffSigned
                                ? `<a class="primary btn" id="extFirefoxInstallBtn" href="${escapeHtml(ff.downloadUrl)}">
                                       ${iconSvg('plus', 'icon-sm')}
                                       <span>${escapeHtml(t('settings.extFirefoxInstallBtn'))}</span>
                                   </a>
                                   <a class="outline btn" id="extFirefoxDownloadBtn" href="${escapeHtml(ff.downloadUrl)}" download>
                                       ${iconSvg('download', 'icon-sm')}
                                       <span>${escapeHtml(t('settings.extFirefoxDownloadBtn'))}</span>
                                   </a>`
                                : `<span class="small muted">${escapeHtml(t(ffNotBuilt ? 'settings.extFirefoxSelfBuildNote' : 'settings.extFirefoxPendingNote'))}</span>`
                        }
                    </div>
                    <details class="ext-details">
                        <summary>${escapeHtml(t('settings.extDetailsToggle'))}</summary>
                        <div class="ext-details-body">
                            <p class="small muted">${escapeHtml(t('settings.extFirefoxHowTo'))}</p>
                            <div class="admin-kv-list">
                                <div class="admin-kv-row"><span>${escapeHtml(t('settings.extMinBrowser'))}</span><span class="mono">Firefox ${escapeHtml(minFfBrowser)}+</span></div>
                                <div class="admin-kv-row"><span>${escapeHtml(t('settings.extMinServer'))}</span><span class="mono">${escapeHtml(minSrv)}+</span></div>
                            </div>
                            ${
                                ff.sha256
                                    ? `<div class="ext-sha-row">
                                           <span class="small muted">${escapeHtml(t('settings.extSha256'))}:</span>
                                           <code class="meta-mono small ext-sha-val">${escapeHtml(ff.sha256)}</code>
                                           <button type="button" class="outline btn-sm" data-copy-sha="${escapeHtml(ff.sha256)}">${escapeHtml(t('common.copy'))}</button>
                                       </div>`
                                    : ''
                            }
                            ${
                                changelogItems.length > 0
                                    ? `<div class="ext-changelog">
                                           <span class="small muted">${escapeHtml(t('settings.extChangelog'))}:</span>
                                           <ul class="small">${changelogItems.map((line) => `<li>${escapeHtml(String(line))}</li>`).join('')}</ul>
                                       </div>`
                                    : ''
                            }
                        </div>
                    </details>
                </section>

                <section class="ext-platform-card">
                    <div class="ext-platform-head">
                        <div class="ext-platform-title-wrap">
                            <h2>${escapeHtml(t('settings.extChromeTitle'))}</h2>
                            <span class="admin-badge is-muted mono">v${escapeHtml(ver)}</span>
                        </div>
                        <span class="admin-badge ${cwsAvailable ? 'is-ok' : 'is-muted'}">${escapeHtml(cwsAvailable ? t('settings.extCwsPublished') : t('settings.extCwsManualOnly'))}</span>
                    </div>
                    <p class="small muted">${escapeHtml(t('settings.extChromeDesc', { minBrowser: minChrBrowser }))}</p>
                    <div class="ext-actions-row">
                        ${
                            cwsAvailable
                                ? `<a class="primary btn" id="extChromeCwsBtn" href="${escapeHtml(chr.cwsUrl)}" target="_blank" rel="noopener noreferrer">
                                       ${iconSvg('external-link', 'icon-sm')}
                                       <span>${escapeHtml(t('settings.extChromeStoreBtn'))}</span>
                                   </a>`
                                : ''
                        }
                        ${
                            chrZipAvailable
                                ? `<a class="${cwsAvailable ? 'outline' : 'primary'} btn" id="extChromiumZipBtn" href="${escapeHtml(chr.zipUrl)}" download>
                                       ${iconSvg('download', 'icon-sm')}
                                       <span>${escapeHtml(t('settings.extChromeZipBtn'))}</span>
                                   </a>`
                                : `<span class="small muted">${escapeHtml(t('settings.extNotAvailable'))}</span>`
                        }
                    </div>
                    <details class="ext-details">
                        <summary>${escapeHtml(t('settings.extDetailsToggle'))}</summary>
                        <div class="ext-details-body">
                            ${
                                !cwsAvailable
                                    ? `<div class="ext-manual-steps small">
                                           <strong>${escapeHtml(t('settings.extChromeManualTitle'))}</strong>
                                           <div>${escapeHtml(t('settings.extChromeStep1'))}</div>
                                           <div>${escapeHtml(t('settings.extChromeStep2'))}</div>
                                           <div>${escapeHtml(t('settings.extChromeStep3'))}</div>
                                           <div>${escapeHtml(t('settings.extChromeStep4'))}</div>
                                       </div>`
                                    : ''
                            }
                            <div class="admin-kv-list">
                                <div class="admin-kv-row"><span>${escapeHtml(t('settings.extMinBrowser'))}</span><span class="mono">Chromium ${escapeHtml(minChrBrowser)}+</span></div>
                                <div class="admin-kv-row"><span>${escapeHtml(t('settings.extMinServer'))}</span><span class="mono">${escapeHtml(minSrv)}+</span></div>
                            </div>
                            ${
                                chr.sha256
                                    ? `<div class="ext-sha-row">
                                           <span class="small muted">${escapeHtml(t('settings.extSha256'))}:</span>
                                           <code class="meta-mono small ext-sha-val">${escapeHtml(chr.sha256)}</code>
                                           <button type="button" class="outline btn-sm" data-copy-sha="${escapeHtml(chr.sha256)}">${escapeHtml(t('common.copy'))}</button>
                                       </div>`
                                    : ''
                            }
                            ${
                                changelogItems.length > 0
                                    ? `<div class="ext-changelog">
                                           <span class="small muted">${escapeHtml(t('settings.extChangelog'))}:</span>
                                           <ul class="small">${changelogItems.map((line) => `<li>${escapeHtml(String(line))}</li>`).join('')}</ul>
                                       </div>`
                                    : ''
                            }
                        </div>
                    </details>
                </section>
            </div>
        </div>
    `;
}

function statusBadgeHtml(st) {
    if (st === 'active') return `<span class="admin-badge is-ok">${escapeHtml(t('settings.apiStatusActive'))}</span>`;
    if (st === 'expired') return `<span class="admin-badge is-muted">${escapeHtml(t('settings.apiStatusExpired'))}</span>`;
    return `<span class="admin-badge is-danger">${escapeHtml(t('settings.apiStatusRevoked'))}</span>`;
}

function renderSettingsDevicesSection(state) {
    const devices = Array.isArray(state.integrations?.devices) ? state.integrations.devices : [];

    return `
        <section class="settings-card">
            <div class="settings-section-head">
                <div>
                    <h2>${escapeHtml(t('settings.apiDevicesTitle'))}</h2>
                    <p class="field-hint">${escapeHtml(t('settings.apiConnectHint'))}</p>
                </div>
                <div class="ext-actions-row">
                    <button type="button" class="primary btn-sm" id="settingsOpenPairCodeBtn">
                        ${iconSvg('shield-check', 'icon-sm')}
                        <span>${escapeHtml(t('settings.apiEnterCodeBtn'))}</span>
                    </button>
                </div>
            </div>

            ${
                devices.length === 0
                    ? `<p class="small muted" style="margin:0;">${escapeHtml(t('settings.apiDevicesEmpty'))}</p>`
                    : `<div class="integ-list">
                           ${devices
                               .map(
                                   (d) => `
                               <div class="integ-row">
                                   <div class="integ-row-main">
                                       <div class="integ-row-title">
                                           <strong>${escapeHtml(d.deviceName)}</strong>
                                           ${statusBadgeHtml(d.status)}
                                       </div>
                                       <div class="small muted">${escapeHtml(t('settings.apiDeviceMeta', {
                                           browser: d.browserFamily || 'browser',
                                           version: d.clientVersion || '1.0.0',
                                           lastSeen: d.lastSeenAtUtc ? formatLocalDateTime(d.lastSeenAtUtc) : t('settings.apiNeverSeen'),
                                       }))}</div>
                                       <div class="small muted">${escapeHtml(t('settings.apiCreatedMeta', { created: formatLocalDateTime(d.createdAtUtc) }))}</div>
                                       <div class="scope-chips">${(d.scopes || []).map((s) => `<span class="scope-chip" title="${escapeHtml(s)}">${escapeHtml(scopeDescription(s))} <code class="mono muted">${escapeHtml(s)}</code></span>`).join('')}</div>
                                   </div>
                                   ${
                                       d.status === 'active'
                                           ? `<button type="button" class="outline btn-sm" data-revoke-device-id="${Number(d.id)}">${escapeHtml(t('settings.apiDeviceRevoke'))}</button>`
                                           : ''
                                   }
                               </div>`
                               )
                               .join('')}
                       </div>`
            }
        </section>
    `;
}

function renderSettingsTokensSection(state) {
    const tokens = Array.isArray(state.integrations?.tokens) ? state.integrations.tokens : [];

    return `
        <section class="settings-card">
            <div class="settings-section-head">
                <p class="field-hint" style="margin:0;">${escapeHtml(t('settings.apiTokensNote'))}</p>
                <div class="ext-actions-row">
                    <button type="button" class="primary btn-sm" id="settingsCreatePatBtn">
                        ${iconSvg('plus', 'icon-sm')}
                        <span>${escapeHtml(t('settings.apiCreateTokenBtn'))}</span>
                    </button>
                </div>
            </div>

            ${
                tokens.length === 0
                    ? `<p class="small muted" style="margin:0;">${escapeHtml(t('settings.apiTokensEmpty'))}</p>`
                    : `<div class="integ-list">
                           ${tokens
                               .map(
                                   (tk) => `
                               <div class="integ-row">
                                   <div class="integ-row-main">
                                       <div class="integ-row-title">
                                           <strong>${escapeHtml(tk.name)}</strong>
                                           ${statusBadgeHtml(tk.status)}
                                       </div>
                                       <div class="small muted mono">${escapeHtml(t('settings.apiTokenMeta', {
                                           prefix: tk.prefix || 'lvx_pat_',
                                           expires: formatLocalDateTime(tk.expiresAtUtc),
                                           lastUsed: tk.lastUsedAtUtc ? formatLocalDateTime(tk.lastUsedAtUtc) : t('settings.apiNeverSeen'),
                                       }))}</div>
                                       <div class="scope-chips">${(tk.scopes || []).map((s) => `<span class="scope-chip" title="${escapeHtml(s)}">${escapeHtml(scopeDescription(s))} <code class="mono muted">${escapeHtml(s)}</code></span>`).join('')}</div>
                                   </div>
                                   ${
                                       tk.status === 'active'
                                           ? `<button type="button" class="outline btn-sm" data-revoke-pat-id="${Number(tk.id)}">${escapeHtml(t('settings.apiTokenRevoke'))}</button>`
                                           : ''
                                   }
                               </div>`
                               )
                               .join('')}
                       </div>`
            }
        </section>
    `;
}

export function renderPairConsentHtml(state) {
    const integ = state.integrations || {};
    const data = integ.pendingPairData;
    const err = integ.pendingPairError || '';
    const codeVal = integ.pendingPairCode || '';

    if (!data) {
        return `
            <form id="pairLookupForm" class="admin-form">
                <p class="small muted" style="margin:0;">${escapeHtml(t('settings.pairSubtitle'))}</p>
                <div class="form-field">
                    <label class="form-label" for="pairCodeInput">${escapeHtml(t('settings.pairEnterCodeLabel'))}</label>
                    <input type="text" id="pairCodeInput" class="text-input mono" value="${escapeHtml(codeVal)}" placeholder="ABCD-EFGH" maxlength="16" required autocomplete="off">
                </div>
                ${err ? `<div class="auth-error" role="alert">${escapeHtml(err)}</div>` : ''}
                <div class="dialog-actions">
                    <button type="button" class="outline" data-close-dialog="pairConsentDialog">${escapeHtml(t('common.cancel'))}</button>
                    <button type="submit" class="primary">${escapeHtml(t('settings.pairLookupBtn'))}</button>
                </div>
            </form>
        `;
    }

    const p = data.pairing || {};
    const acc = data.account || {};

    return `
        <div class="admin-form">
            <p class="small muted" style="margin:0;">${escapeHtml(t('settings.pairSubtitle'))}</p>
            <div class="admin-kv-list">
                <div class="admin-kv-row"><span>${escapeHtml(t('settings.pairClientLabel'))}</span><strong>${escapeHtml(p.clientName || 'Lunvex Mail Companion')}</strong></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('settings.pairBrowserLabel'))}</span><span class="mono">${escapeHtml((p.browserFamily || 'other') + ' ' + (p.clientVersion || ''))}</span></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('settings.pairCodeLabel'))}</span><strong class="pair-code-pill mono">${escapeHtml(p.userCode || '')}</strong></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('settings.pairAccountLabel'))}</span><strong class="mono">${escapeHtml(acc.username || state.username)} (${escapeHtml(acc.role || state.role)})</strong></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('settings.pairExpiresLabel'))}</span><span>${escapeHtml(p.expiresAtUtc ? formatLocalDateTime(p.expiresAtUtc) : '—')}</span></div>
            </div>
            <div class="form-field">
                <span class="form-label">${escapeHtml(t('settings.pairScopesLabel'))}</span>
                <ul class="pair-scope-list">
                    ${(p.scopes || []).map((s) => `<li><span>${escapeHtml(scopeDescription(s))}</span> <code class="mono muted small">${escapeHtml(s)}</code></li>`).join('')}
                </ul>
            </div>
            ${err ? `<div class="auth-error" role="alert">${escapeHtml(err)}</div>` : ''}
            <div class="dialog-actions">
                <button type="button" class="outline" id="pairDenyBtn" data-pair-code="${escapeHtml(p.userCode || '')}">${escapeHtml(t('settings.pairDenyBtn'))}</button>
                <button type="button" class="primary" id="pairApproveBtn" data-pair-code="${escapeHtml(p.userCode || '')}">${escapeHtml(t('settings.pairApproveBtn'))}</button>
            </div>
        </div>
    `;
}

export function renderPatCreateHtml(state) {
    const scopes = state.integrations?.availableScopes || ['profile:read', 'addresses:read', 'addresses:create', 'messages:read', 'codes:read', 'events:read'];
    const defDays = Number(state.integrations?.defaultExpiryDays || 30);
    const maxDays = Number(state.integrations?.maxExpiryDays || 90);

    return `
        <form id="patCreateForm" class="admin-form" novalidate>
            <div class="form-field">
                <label class="form-label" for="patNameInput">${escapeHtml(t('settings.apiPatNameLabel'))}</label>
                <input type="text" id="patNameInput" class="text-input" maxlength="80" required placeholder="${escapeHtml(t('settings.apiPatNamePlaceholder'))}" autocomplete="off">
            </div>
            <div class="form-field">
                <span class="form-label">${escapeHtml(t('settings.apiPatScopesLabel'))}</span>
                <div class="pat-scopes-list">
                    ${scopes
                        .map(
                            (s) => `
                        <label class="admin-checkbox-row">
                            <input type="checkbox" name="patScope" value="${escapeHtml(s)}">
                            <span><span>${escapeHtml(scopeDescription(s))}</span> <code class="mono small muted">${escapeHtml(s)}</code></span>
                        </label>`
                        )
                        .join('')}
                </div>
            </div>
            <div class="form-field">
                <label class="form-label" for="patExpiryInput">${escapeHtml(t('settings.apiPatExpiryLabel', { max: maxDays }))}</label>
                <input type="number" id="patExpiryInput" class="text-input mono" min="1" max="${maxDays}" value="${defDays}" required>
            </div>
            <div class="form-field">
                <label class="form-label" for="patPasswordInput">${escapeHtml(t('settings.apiPatPasswordLabel'))}</label>
                <input type="password" id="patPasswordInput" class="text-input" required autocomplete="current-password" placeholder="••••••••">
            </div>
            <div class="auth-error" id="patCreateError" hidden role="alert"></div>
            <div class="dialog-actions">
                <button type="button" class="outline" data-close-dialog="patCreateDialog">${escapeHtml(t('common.cancel'))}</button>
                <button type="submit" class="primary">${escapeHtml(t('settings.apiPatSubmitBtn'))}</button>
            </div>
        </form>
    `;
}

export function renderPatRevealHtml(tokenMeta, plaintextToken) {
    return `
        <div class="admin-form">
            <div class="reader-notice is-warning">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(t('settings.apiPatRevealWarn'))}</span></div>
            <div class="admin-kv-row"><span>${escapeHtml(t('settings.apiPatNameLabel'))}</span><strong>${escapeHtml(tokenMeta?.name || '')}</strong></div>
            <div class="pat-reveal-box">
                <code class="mono" id="patRevealCode">${escapeHtml(plaintextToken || '')}</code>
                <button type="button" class="primary btn-sm" id="patRevealCopyBtn" data-pat-secret="${escapeHtml(plaintextToken || '')}">
                    ${iconSvg('copy', 'icon-sm')}
                    <span>${escapeHtml(t('common.copy'))}</span>
                </button>
            </div>
            <div class="dialog-actions">
                <button type="button" class="primary" data-close-dialog="patRevealDialog">${escapeHtml(t('common.close'))}</button>
            </div>
        </div>
    `;
}
