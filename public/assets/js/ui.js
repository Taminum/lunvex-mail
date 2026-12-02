/* DOM rendering and localization-aware UI helpers for Lunvex Mail */

import { getLocale, t } from '/assets/js/i18n.js';
import { getSavedReaderHeight } from '/assets/js/state.js';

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

export function formatBytes(bytes) {
    const n = Number(bytes) || 0;
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
    if (n < 1024 * 1024 * 1024) return `${(n / (1024 * 1024)).toFixed(1)} MB`;
    return `${(n / (1024 * 1024 * 1024)).toFixed(2)} GB`;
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

export function formatRelativeTime(utcIso) {
    if (!utcIso) return '';
    const d = new Date(utcIso);
    if (Number.isNaN(d.getTime())) return '';
    const intlLocale = getIntlLocale();
    const now = new Date();
    const diffSec = Math.floor((now.getTime() - d.getTime()) / 1000);
    if (diffSec < 60) return d.toLocaleTimeString(intlLocale, { hour: '2-digit', minute: '2-digit' });
    if (diffSec < 86400 && d.toDateString() === now.toDateString()) {
        return d.toLocaleTimeString(intlLocale, { hour: '2-digit', minute: '2-digit' });
    }
    return d.toLocaleDateString(intlLocale, { month: 'short', day: 'numeric' });
}

export function formatAddressTtlLabel(addr) {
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
                    <img src="/assets/icons/lunvex-mark.svg" alt="" width="28" height="28">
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
                    <button type="submit" class="btn btn-primary" id="login-submit-btn" style="height: 40px;">
                        ${escapeHtml(t('auth.signIn'))}
                    </button>
                </form>
                <p class="auth-hint">${escapeHtml(t('auth.cliHint'))}</p>
            </div>
        </div>
    `;
}

export function renderWorkspaceShell(root, state) {
    root.innerHTML = `
        <div class="app-shell" id="app-shell" data-mobile-view="${escapeHtml(state.mobileView)}">
            <header class="topbar">
                <div class="topbar-left">
                    <button type="button" class="btn btn-ghost mobile-only" id="mobile-back-btn" hidden aria-label="${escapeHtml(t('common.back'))}">
                        ${iconSvg('arrow-left')}
                        <span id="mobile-back-label">${escapeHtml(t('common.back'))}</span>
                    </button>
                    <a href="#top" class="brand" aria-label="${escapeHtml(t('appName'))}">
                        <img src="/assets/icons/lunvex-mark.svg" alt="" class="brand-mark" width="24" height="24">
                        <span>${escapeHtml(t('appName'))}</span>
                    </a>
                    <span class="domain-chip">${escapeHtml(state.primaryDomain)}</span>
                    <span class="sync-status ${state.offline ? 'is-offline' : ''}" id="sync-status">
                        <span class="sync-dot" aria-hidden="true"></span>
                        <span class="sync-status-text" id="sync-status-text">${escapeHtml(state.offline ? t('common.offline') : t('common.onlineSync', { sec: 5 }))}</span>
                    </span>
                </div>

                <div class="topbar-center">
                    <label class="search-box" for="search-input">
                        ${iconSvg('search', 'icon-sm search-icon')}
                        <input type="search" id="search-input" class="search-input" value="${escapeHtml(state.filters.search)}" placeholder="${escapeHtml(t('topbar.searchPlaceholder'))}" autocomplete="off">
                        <span class="kbd-hint">/</span>
                    </label>
                </div>

                <div class="topbar-actions">
                    <div class="btn-group">
                        <button type="button" class="btn btn-primary" id="open-create-btn">
                            ${iconSvg('plus', 'icon-sm')}
                            <span>${escapeHtml(t('topbar.createShort'))}<span class="create-btn-suffix"> ${state.settings.locale === 'en' ? 'address' : 'адрес'}</span></span>
                        </button>
                        ${
                            state.allowRandomAddressGeneration
                                ? `<button type="button" class="btn btn-primary" id="quick-random-btn" title="${escapeHtml(t('topbar.quickRandomTitle'))}" aria-label="${escapeHtml(t('topbar.quickRandomTitle'))}">${iconSvg('shuffle', 'icon-sm')}</button>`
                                : ''
                        }
                    </div>
                    <button type="button" class="btn btn-secondary btn-icon desktop-only" id="open-cmd-btn" title="${escapeHtml(t('topbar.commandPaletteTitle'))}" aria-label="${escapeHtml(t('topbar.commandPaletteTitle'))}">
                        ${iconSvg('command', 'icon-sm')}
                    </button>
                    <button type="button" class="btn btn-secondary btn-icon" id="open-settings-btn" title="${escapeHtml(t('topbar.settingsTitle'))}" aria-label="${escapeHtml(t('topbar.settingsTitle'))}" aria-expanded="false">
                        ${iconSvg('settings', 'icon-sm')}
                    </button>
                </div>
            </header>

            <div class="status-banner" id="status-banner" ${state.offline ? '' : 'hidden'} role="status">
                <span>${escapeHtml(t('offlineBanner.text'))}</span>
                <button type="button" class="btn btn-secondary btn-sm" id="offline-retry-btn">${escapeHtml(t('offlineBanner.retry'))}</button>
            </div>

            <main class="workspace" id="workspace">
                <aside class="pane pane-rail" aria-label="${escapeHtml(t('rail.mailboxes'))}">
                    <div class="rail-section-head">
                        <h2 class="rail-title">${escapeHtml(t('rail.mailboxes'))}</h2>
                    </div>

                    <div class="rail-scroll" id="rail-scroll">
                        <button type="button" class="scope-row ${state.selectedScope === 'all' ? 'is-active' : ''}" id="all-inbox-btn">
                            <span class="scope-row-main">
                                ${iconSvg('inbox', 'icon-sm')}
                                <span>${escapeHtml(t('rail.allInbox'))}</span>
                            </span>
                            <span class="count-pill" id="all-unread-count" hidden>0</span>
                        </button>
                        <button type="button" class="scope-row ${state.selectedScope === 'spam' ? 'is-active' : ''}" id="spam-folder-btn">
                            <span class="scope-row-main">
                                ${iconSvg('shield-alert', 'icon-sm')}
                                <span>${escapeHtml(t('rail.spamFolder'))}</span>
                            </span>
                            <span class="count-pill" id="spam-folder-count" hidden>0</span>
                        </button>

                        <div class="rail-divider" role="separator"></div>

                        <div class="rail-tabs" role="tablist">
                            <button type="button" class="rail-tab ${state.addressTab === 'active' ? 'is-active' : ''}" data-rail-tab="active" role="tab">${escapeHtml(t('rail.tabActive'))}</button>
                            <button type="button" class="rail-tab ${state.addressTab === 'archive' ? 'is-active' : ''}" data-rail-tab="archive" role="tab">${escapeHtml(t('rail.tabArchive'))}</button>
                        </div>

                        <div id="address-list"></div>
                    </div>

                    <div class="rail-footer" id="rail-footer">
                        <span>${escapeHtml(t('common.receiveOnlyBadge'))}</span>
                        <span id="rail-storage-text"></span>
                    </div>
                </aside>

                <div class="splitter" id="splitter-rail" role="separator" aria-orientation="vertical"></div>

                <section class="pane pane-list" aria-label="Inbox">
                    <div class="mobile-search-wrap">
                        <label class="search-box" for="mobile-search-input">
                            ${iconSvg('search', 'icon-sm search-icon')}
                            <input type="search" id="mobile-search-input" class="search-input" value="${escapeHtml(state.filters.search)}" placeholder="${escapeHtml(t('topbar.mobileSearchPlaceholder'))}" autocomplete="off">
                        </label>
                    </div>

                    <div class="list-header">
                        <div class="list-title-row">
                            <h1 class="list-scope-title" id="list-scope-title"></h1>
                            <div class="list-scope-actions">
                                <span class="domain-chip" id="list-scope-ttl" hidden></span>
                                <button type="button" class="btn btn-secondary btn-sm" id="list-copy-scope-btn" hidden>
                                    ${iconSvg('copy', 'icon-sm')}
                                    <span>${escapeHtml(t('common.copy'))}</span>
                                </button>
                            </div>
                        </div>

                        <div class="filter-strip">
                            <div class="filter-group">
                                <button type="button" class="chip" data-filter-cat="all">${escapeHtml(t('list.filterAll'))}</button>
                                <button type="button" class="chip" data-filter-cat="otp">${escapeHtml(t('list.filterOtp'))}</button>
                                <button type="button" class="chip" data-filter-cat="account">${escapeHtml(t('list.filterAccount'))}</button>
                                <button type="button" class="chip" data-filter-cat="orders">${escapeHtml(t('list.filterOrders'))}</button>
                                <button type="button" class="chip" data-filter-cat="notifications">${escapeHtml(t('list.filterNotifications'))}</button>
                                <button type="button" class="chip" data-filter-cat="other">${escapeHtml(t('list.filterOther'))}</button>
                            </div>
                            <div class="filter-group">
                                <button type="button" class="chip" id="filter-unread-btn">${escapeHtml(t('list.filterUnread'))}</button>
                                <button type="button" class="chip" id="filter-pinned-btn">${iconSvg('pin', 'icon-sm')}<span>${escapeHtml(t('list.filterPinned'))}</span></button>
                                <button type="button" class="chip" id="filter-files-btn">${iconSvg('paperclip', 'icon-sm')}<span>${escapeHtml(t('list.filterFiles'))}</span></button>
                            </div>
                        </div>
                    </div>

                    <div class="otp-strip" id="otp-strip" hidden>
                        <div class="otp-strip-info">
                            ${iconSvg('key-round', 'icon-sm')}
                            <button type="button" class="otp-strip-open-btn" id="otp-strip-open-btn">
                                <span class="otp-code-mono" id="otp-strip-code"></span>
                                <span class="otp-strip-label" id="otp-strip-label"></span>
                            </button>
                        </div>
                        <div class="otp-strip-actions">
                            <button type="button" class="btn btn-primary btn-sm" id="otp-strip-copy-btn">${escapeHtml(t('common.copy'))}</button>
                            <button type="button" class="icon-mini-btn" id="otp-strip-dismiss-btn" aria-label="${escapeHtml(t('common.close'))}">
                                ${iconSvg('x', 'icon-sm')}
                            </button>
                        </div>
                    </div>

                    <div class="message-list-scroll" id="message-list"></div>

                    <div class="list-pagination">
                        <span id="list-pagination-info"></span>
                        <div class="pagination-controls">
                            <button type="button" class="btn btn-secondary btn-sm" id="page-prev-btn">${escapeHtml(t('common.prev'))}</button>
                            <button type="button" class="btn btn-secondary btn-sm" id="page-next-btn">${escapeHtml(t('common.next'))}</button>
                        </div>
                    </div>
                </section>

                <div class="splitter" id="splitter-list" role="separator" aria-orientation="vertical"></div>

                <section class="pane pane-reader" aria-label="Message Reader">
                    <div class="reader-scroll" id="reader-scroll">
                        <div class="empty-state" id="reader-empty">
                            ${iconSvg('mail', 'icon-lg')}
                            <p class="empty-state-title">${escapeHtml(t('reader.emptyTitle'))}</p>
                            <p class="empty-state-desc">${escapeHtml(t('reader.emptyDesc'))}</p>
                        </div>
                        <article class="reader-article" id="reader-article" hidden></article>
                    </div>
                </section>
            </main>

            <main class="admin-workspace" id="admin-workspace" hidden></main>
        </div>

        <!-- Settings & Account Popover -->
        <div class="popover-menu" id="settings-popover" hidden role="dialog" aria-label="${escapeHtml(t('settings.title'))}"></div>

        <!-- Address Overflow Action Menu -->
        <div class="popover-menu" id="address-menu-popover" hidden role="menu"></div>

        <!-- Create Address Modal -->
        <div class="modal-backdrop" id="create-modal" hidden role="dialog" aria-modal="true" aria-labelledby="create-modal-title">
            <div class="modal-dialog">
                <div class="modal-head">
                    <h2 class="modal-title" id="create-modal-title">${escapeHtml(t('addresses.createTitle'))}</h2>
                    <button type="button" class="icon-mini-btn" data-close-modal="create-modal" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x')}</button>
                </div>
                <div class="modal-body">
                    <div class="segmented-2">
                        <button type="button" class="seg-btn" data-create-mode="random">${escapeHtml(t('addresses.modeRandom'))}</button>
                        <button type="button" class="seg-btn" data-create-mode="manual">${escapeHtml(t('addresses.modeManual'))}</button>
                    </div>
                    <div class="form-field" id="manual-field-group" hidden>
                        <label class="form-label" for="manual-local-input">${escapeHtml(t('addresses.localPartLabel'))}</label>
                        <div class="input-row">
                            <input type="text" id="manual-local-input" class="text-input" placeholder="${escapeHtml(t('addresses.localPartPlaceholder'))}" autocomplete="off">
                            <span class="input-suffix">@${escapeHtml(state.primaryDomain)}</span>
                        </div>
                        <p class="field-hint">${escapeHtml(t('addresses.localPartHint'))}</p>
                    </div>
                    <div class="form-field">
                        <label class="form-label" for="site-domain-input">${escapeHtml(t('addresses.siteLabel'))}</label>
                        <input type="text" id="site-domain-input" class="text-input" placeholder="${escapeHtml(t('addresses.sitePlaceholder'))}" autocomplete="off">
                        <p class="field-hint">${escapeHtml(t('addresses.siteHint'))}</p>
                    </div>
                    <div class="form-field">
                        <span class="form-label">${escapeHtml(t('addresses.ttlLabel'))}</span>
                        <div class="ttl-grid" id="create-ttl-grid">
                            ${(state.enabledTtlPresets || ['10m', '1h', '24h', '7d', 'never'])
                                .map((p) => `<button type="button" class="ttl-option" data-create-ttl="${p}">${escapeHtml(t('ttl.' + p))}</button>`)
                                .join('')}
                        </div>
                        <p class="field-hint" id="create-ttl-hint"></p>
                    </div>
                </div>
                <div class="modal-foot">
                    <button type="button" class="btn btn-secondary" data-close-modal="create-modal">${escapeHtml(t('common.cancel'))}</button>
                    <button type="button" class="btn btn-primary" id="create-modal-submit">${escapeHtml(t('addresses.createSubmit'))}</button>
                </div>
            </div>
        </div>

        <!-- Change TTL Modal -->
        <div class="modal-backdrop" id="ttl-modal" hidden role="dialog" aria-modal="true">
            <div class="modal-dialog">
                <div class="modal-head">
                    <h2 class="modal-title">${escapeHtml(t('addresses.changeTtl'))}</h2>
                    <button type="button" class="icon-mini-btn" data-close-modal="ttl-modal" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x')}</button>
                </div>
                <div class="modal-body">
                    <div class="meta-mono" id="ttl-modal-address"></div>
                    <div class="ttl-grid" id="edit-ttl-grid">
                        ${['10m', '1h', '24h', '7d', 'never']
                            .map((p) => `<button type="button" class="ttl-option" data-edit-ttl="${p}">${escapeHtml(t('ttl.' + p))}</button>`)
                            .join('')}
                    </div>
                    <p class="field-hint" id="edit-ttl-hint"></p>
                </div>
                <div class="modal-foot">
                    <button type="button" class="btn btn-secondary" data-close-modal="ttl-modal">${escapeHtml(t('common.cancel'))}</button>
                    <button type="button" class="btn btn-primary" id="ttl-modal-submit">${escapeHtml(t('common.save'))}</button>
                </div>
            </div>
        </div>

        <!-- Delete Address Confirmation Modal -->
        <div class="modal-backdrop" id="delete-address-modal" hidden role="dialog" aria-modal="true">
            <div class="modal-dialog">
                <div class="modal-head">
                    <h2 class="modal-title">${escapeHtml(t('addresses.deleteTitle'))}</h2>
                    <button type="button" class="icon-mini-btn" data-close-modal="delete-address-modal" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x')}</button>
                </div>
                <div class="modal-body">
                    <p id="delete-address-warning" style="margin:0; font-size:14px; color:var(--text-secondary);"></p>
                </div>
                <div class="modal-foot">
                    <button type="button" class="btn btn-secondary" data-close-modal="delete-address-modal">${escapeHtml(t('common.cancel'))}</button>
                    <button type="button" class="btn btn-danger" id="delete-address-confirm-btn">${escapeHtml(t('addresses.deleteConfirm'))}</button>
                </div>
            </div>
        </div>

        <!-- Change Password Modal -->
        <div class="modal-backdrop" id="password-modal" hidden role="dialog" aria-modal="true">
            <div class="modal-dialog">
                <div class="modal-head">
                    <h2 class="modal-title">${escapeHtml(t('auth.changePassword'))}</h2>
                    <button type="button" class="icon-mini-btn" data-close-modal="password-modal" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x')}</button>
                </div>
                <form id="password-modal-form">
                    <div class="modal-body">
                        <div class="auth-error" id="password-modal-error" hidden></div>
                        <div class="form-field">
                            <label class="form-label" for="pw-current">${escapeHtml(t('auth.currentPassword'))}</label>
                            <input type="password" id="pw-current" class="text-input" autocomplete="current-password" required>
                        </div>
                        <div class="form-field">
                            <label class="form-label" for="pw-new">${escapeHtml(t('auth.newPassword'))}</label>
                            <input type="password" id="pw-new" class="text-input" autocomplete="new-password" minlength="10" required>
                        </div>
                    </div>
                    <div class="modal-foot">
                        <button type="button" class="btn btn-secondary" data-close-modal="password-modal">${escapeHtml(t('common.cancel'))}</button>
                        <button type="submit" class="btn btn-primary">${escapeHtml(t('common.save'))}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Command Palette Modal -->
        <div class="modal-backdrop" id="cmd-modal" hidden role="dialog" aria-modal="true" aria-label="Command palette">
            <div class="modal-dialog cmd-dialog">
                <div class="cmd-search-wrap">
                    ${iconSvg('search', 'icon-sm')}
                    <input type="text" id="cmd-input" class="cmd-input" placeholder="${escapeHtml(t('commands.placeholder'))}" autocomplete="off">
                    <button type="button" class="icon-mini-btn" data-close-modal="cmd-modal" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x', 'icon-sm')}</button>
                </div>
                <div class="cmd-list" id="cmd-list"></div>
            </div>
        </div>

        <!-- Backup Preview & Reauth Restore Modal -->
        <div class="modal-backdrop" id="backup-restore-modal" hidden role="dialog" aria-modal="true" aria-labelledby="backup-restore-modal-title">
            <div class="modal-dialog">
                <div class="modal-head">
                    <h2 class="modal-title" id="backup-restore-modal-title">${escapeHtml(t('admin.backups.restoreModalTitle'))}</h2>
                    <button type="button" class="icon-mini-btn" data-close-modal="backup-restore-modal" aria-label="${escapeHtml(t('common.close'))}">${iconSvg('x')}</button>
                </div>
                <div class="modal-body" id="backup-restore-modal-body"></div>
            </div>
        </div>

        <div class="toast" id="toast" hidden role="status"></div>
        <div class="sr-only" id="aria-live-region" aria-live="polite" aria-atomic="true"></div>
    `;
}

export function renderAddressesPane(state) {
    const railScroll = document.getElementById('rail-scroll');
    const prevScroll = railScroll ? railScroll.scrollTop : 0;

    const totalUnread = state.addresses.reduce((acc, a) => acc + (a.unreadCount || 0), 0);
    const allUnreadEl = document.getElementById('all-unread-count');
    const allBtn = document.getElementById('all-inbox-btn');
    const spamBtn = document.getElementById('spam-folder-btn');
    const spamCountEl = document.getElementById('spam-folder-count');
    if (allUnreadEl) {
        allUnreadEl.textContent = String(totalUnread);
        allUnreadEl.hidden = totalUnread === 0;
    }
    if (allBtn) {
        allBtn.classList.toggle('is-active', state.selectedScope === 'all');
    }
    const spamCount = Number(state.systemStatus?.spamMessages ?? state.messagesResult?.spamTotal ?? 0);
    if (spamCountEl) {
        spamCountEl.textContent = String(spamCount);
        spamCountEl.hidden = spamCount === 0;
    }
    if (spamBtn) {
        spamBtn.classList.toggle('is-active', state.selectedScope === 'spam');
    }

    document.querySelectorAll('.rail-tab').forEach((btn) => {
        btn.classList.toggle('is-active', btn.dataset.railTab === state.addressTab);
    });

    const filtered = state.addresses.filter((addr) => {
        if (state.addressTab === 'active') {
            return addr.effectiveState === 'active' || addr.effectiveState === 'paused';
        }
        return addr.effectiveState === 'expired' || addr.effectiveState === 'deleted';
    });

    const listEl = document.getElementById('address-list');
    if (!listEl) return;

    if (filtered.length === 0) {
        listEl.innerHTML = `
            <div class="empty-state" style="min-height: 150px; padding: 18px 12px;">
                <p class="empty-state-title">${escapeHtml(t('rail.emptyGroup'))}</p>
                <p class="empty-state-desc">${escapeHtml(t('rail.emptyGroupHint'))}</p>
            </div>
        `;
    } else {
        listEl.innerHTML = filtered
            .map((addr) => {
                const isSelected = state.selectedScope === addr.id;
                const ttlText = formatAddressTtlLabel(addr);
                let ttlClass = '';
                if (addr.effectiveState === 'paused') ttlClass = 'is-paused';
                else if (addr.effectiveState === 'expired' || addr.effectiveState === 'deleted') ttlClass = 'is-expired';
                else if (addr.expiresAtUtc) {
                    const minsLeft = (new Date(addr.expiresAtUtc).getTime() - Date.now()) / 60000;
                    if (minsLeft <= 15) ttlClass = 'is-soon';
                }

                const ttlIcon = addr.isPermanent
                    ? 'infinity'
                    : addr.effectiveState === 'paused'
                      ? 'pause'
                      : 'clock';

                return `
                    <div class="address-item ${isSelected ? 'is-active' : ''}" data-address-id="${addr.id}">
                        <div class="address-item-top">
                            <button type="button" class="address-select-btn" data-select-address="${addr.id}" title="${escapeHtml(addr.fullAddress)}">
                                <span class="address-email">${escapeHtml(addr.fullAddress)}</span>
                            </button>
                            <div class="address-quick-actions">
                                <button type="button" class="icon-mini-btn" data-copy-address="${escapeHtml(addr.fullAddress)}" title="${escapeHtml(t('common.copy'))}" aria-label="${escapeHtml(t('common.copy'))} ${escapeHtml(addr.fullAddress)}">
                                    ${iconSvg('copy', 'icon-sm')}
                                </button>
                                <button type="button" class="icon-mini-btn" data-open-addr-menu="${addr.id}" title="${escapeHtml(t('addresses.actionsMenu'))}" aria-label="${escapeHtml(t('addresses.actionsMenu'))}">
                                    ${iconSvg('ellipsis', 'icon-sm')}
                                </button>
                            </div>
                        </div>
                        <div class="address-item-meta">
                            <div class="address-meta-left">
                                <span class="ttl-label ${ttlClass}" title="${escapeHtml(addr.expiresAtUtc ? formatLocalDateTime(addr.expiresAtUtc) : t('ttl.never'))}">
                                    ${iconSvg(ttlIcon, 'icon-sm')}
                                    <span>${escapeHtml(ttlText)}</span>
                                </span>
                                ${addr.siteDomain ? `<span class="site-tag">${escapeHtml(addr.siteDomain)}</span>` : ''}
                            </div>
                            ${addr.unreadCount > 0 ? `<span class="unread-dot-num">${addr.unreadCount}</span>` : ''}
                        </div>
                    </div>
                `;
            })
            .join('');
    }

    const footerEl = document.getElementById('rail-footer');
    const storageTextEl = document.getElementById('rail-storage-text');
    if (state.systemStatus && storageTextEl && footerEl) {
        const s = state.systemStatus;
        storageTextEl.textContent = t('rail.storageUsed', {
            used: formatBytes(s.storageUsedBytes),
            limit: formatBytes(s.storageLimitBytes),
        });
        const isDanger = s.storageQuotaStatus === 'critical' || s.storageQuotaStatus === 'exceeded' || Boolean(s.storageQuotaExceeded);
        const isWarn = !isDanger && (s.storageQuotaStatus === 'warning' || Boolean(s.storageQuotaNearLimit));
        footerEl.classList.toggle('is-danger', isDanger);
        footerEl.classList.toggle('is-warning', isWarn);
        if (s.storageQuotaExceeded) {
            footerEl.title = t('rail.storageExceeded');
        } else if (isWarn || isDanger) {
            footerEl.title = t('rail.storageNearLimit');
        } else {
            footerEl.title = '';
        }
    }

    if (railScroll) railScroll.scrollTop = prevScroll;
}

export function renderListPane(state) {
    const listScroll = document.getElementById('message-list');
    const prevScroll = listScroll ? listScroll.scrollTop : 0;

    const titleEl = document.getElementById('list-scope-title');
    const copyScopeBtn = document.getElementById('list-copy-scope-btn');
    const scopeTtlEl = document.getElementById('list-scope-ttl');

    if (state.selectedScope === 'all' || state.selectedScope === 'spam') {
        if (titleEl) {
            titleEl.textContent = state.selectedScope === 'spam' ? t('rail.spamFolder') : t('rail.allInbox');
            titleEl.classList.remove('is-mono');
        }
        if (copyScopeBtn) copyScopeBtn.hidden = true;
        if (scopeTtlEl) scopeTtlEl.hidden = true;
    } else {
        const addr = state.addresses.find((a) => a.id === state.selectedScope);
        if (titleEl) {
            titleEl.textContent = addr ? addr.fullAddress : t('rail.allInbox');
            titleEl.classList.add('is-mono');
        }
        if (copyScopeBtn) {
            copyScopeBtn.hidden = !addr;
            copyScopeBtn.dataset.copyAddress = addr ? addr.fullAddress : '';
        }
        if (scopeTtlEl) {
            scopeTtlEl.hidden = !addr;
            scopeTtlEl.textContent = addr ? formatAddressTtlLabel(addr) : '';
        }
    }

    document.querySelectorAll('[data-filter-cat]').forEach((chip) => {
        chip.classList.toggle('is-active', chip.dataset.filterCat === state.filters.category);
    });
    document.getElementById('filter-unread-btn')?.classList.toggle('is-active', state.filters.unreadOnly);
    document.getElementById('filter-pinned-btn')?.classList.toggle('is-active', state.filters.pinnedOnly);
    document.getElementById('filter-files-btn')?.classList.toggle('is-active', state.filters.attachmentsOnly);

    const res = state.messagesResult;
    const otpStrip = document.getElementById('otp-strip');
    const latestOtp = res.latestOtp;
    const isDesktop = !window.matchMedia('(max-width: 900px)').matches;
    const redundantWithOpenReader =
        latestOtp && isDesktop && state.selectedMessageId === latestOtp.messageId;
    const dismissed = latestOtp && state.dismissedOtpMessageId === latestOtp.messageId;

    if (otpStrip) {
        if (latestOtp && !redundantWithOpenReader && !dismissed) {
            otpStrip.hidden = false;
            document.getElementById('otp-strip-code').textContent = latestOtp.otpCode;
            document.getElementById('otp-strip-label').textContent = `${latestOtp.senderName || latestOtp.envelopeRecipient} → ${latestOtp.envelopeRecipient}`;
            document.getElementById('otp-strip-open-btn').dataset.selectMessage = String(latestOtp.messageId);
            document.getElementById('otp-strip-copy-btn').dataset.inlineOtp = latestOtp.otpCode;
            document.getElementById('otp-strip-dismiss-btn').dataset.otpMsgId = String(latestOtp.messageId);
        } else {
            otpStrip.hidden = true;
        }
    }

    if (listScroll) {
        if (res.items.length === 0) {
            listScroll.innerHTML = `
                <div class="empty-state">
                    ${iconSvg('inbox', 'icon-lg')}
                    <p class="empty-state-title">${escapeHtml(t('list.emptyTitle'))}</p>
                    <p class="empty-state-desc">${escapeHtml(t('list.emptyDesc'))}</p>
                    <button type="button" class="btn btn-secondary btn-sm" id="reset-filters-btn">${escapeHtml(t('list.resetFilters'))}</button>
                </div>
            `;
        } else {
            listScroll.innerHTML = res.items
                .map((msg) => {
                    const isSelected = state.selectedMessageId === msg.id;
                    const senderDisplay = msg.senderName || msg.senderAddress || '(unknown)';
                    return `
                        <div class="msg-row ${!msg.isRead ? 'is-unread' : ''} ${isSelected ? 'is-selected' : ''}"
                             role="button" tabindex="0" data-select-message="${msg.id}">
                            <div class="msg-row-top">
                                <span class="msg-sender">${escapeHtml(senderDisplay)}</span>
                                <span class="msg-time" title="${escapeHtml(formatLocalDateTime(msg.receivedAtUtc))}">${escapeHtml(formatRelativeTime(msg.receivedAtUtc))}</span>
                            </div>
                            <div class="msg-subject">${escapeHtml(msg.subject || '(no subject)')}</div>
                            <div class="msg-snippet">${escapeHtml(msg.snippet)}</div>
                            <div class="msg-meta-row">
                                <div class="msg-meta-left">
                                    ${
                                        state.selectedScope === 'all' || state.selectedScope === 'spam'
                                            ? `<span class="msg-recipient-tag">${escapeHtml(msg.envelopeRecipient)}</span><span>${escapeHtml(t('categories.' + msg.category))}</span>`
                                            : `<span>${escapeHtml(t('categories.' + msg.category))}</span>`
                                    }
                                </div>
                                <div class="msg-meta-icons">
                                    ${
                                        msg.otpCode
                                            ? `<button type="button" class="inline-otp-copy" data-inline-otp="${escapeHtml(msg.otpCode)}" title="${escapeHtml(t('list.otpCopyShort', { code: msg.otpCode }))}">${iconSvg('key-round', 'icon-sm')}<span>${escapeHtml(msg.otpCode)}</span></button>`
                                            : ''
                                    }
                                    ${
                                        msg.hasAttachments
                                            ? `<span>${iconSvg('paperclip', 'icon-sm')} ${msg.attachmentCount}</span>`
                                            : ''
                                    }
                                    ${
                                        msg.isPinned
                                            ? `<span style="color: var(--accent-ink)">${iconSvg('pin', 'icon-sm')}</span>`
                                            : ''
                                    }
                                </div>
                            </div>
                        </div>
                    `;
                })
                .join('');
        }
        listScroll.scrollTop = prevScroll;
    }

    const pagInfo = document.getElementById('list-pagination-info');
    if (pagInfo) {
        pagInfo.textContent = t('common.pageInfo', {
            page: res.page,
            totalPages: res.totalPages,
            total: res.total,
        });
    }
    const prevBtn = document.getElementById('page-prev-btn');
    const nextBtn = document.getElementById('page-next-btn');
    if (prevBtn) prevBtn.disabled = res.page <= 1;
    if (nextBtn) nextBtn.disabled = res.page >= res.totalPages;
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
    if (!raw) return null;
    const s = String(raw).trim().toLowerCase();
    if (NAMED_CSS_COLORS[s]) return NAMED_CSS_COLORS[s];

    if (s.startsWith('#')) {
        const hex = s.slice(1);
        if (hex.length === 3 || hex.length === 4) {
            const r = parseInt(hex[0] + hex[0], 16);
            const g = parseInt(hex[1] + hex[1], 16);
            const b = parseInt(hex[2] + hex[2], 16);
            const a = hex.length === 4 ? parseInt(hex[3] + hex[3], 16) / 255 : 1;
            return Number.isNaN(r) ? null : [r, g, b, a];
        }
        if (hex.length === 6 || hex.length === 8) {
            const r = parseInt(hex.slice(0, 2), 16);
            const g = parseInt(hex.slice(2, 4), 16);
            const b = parseInt(hex.slice(4, 6), 16);
            const a = hex.length === 8 ? parseInt(hex.slice(6, 8), 16) / 255 : 1;
            return Number.isNaN(r) ? null : [r, g, b, a];
        }
        return null;
    }

    const m = s.match(/^rgba?\(\s*([0-9]{1,3})\s*,\s*([0-9]{1,3})\s*,\s*([0-9]{1,3})(?:\s*,\s*([0-9.]+))?\s*\)$/);
    if (m) {
        return [
            Math.min(255, Number(m[1])),
            Math.min(255, Number(m[2])),
            Math.min(255, Number(m[3])),
            m[4] !== undefined ? Math.min(1, Math.max(0, Number(m[4]))) : 1,
        ];
    }
    return null;
}

function relativeLuminance(r, g, b) {
    const norm = [r, g, b].map((v) => {
        const c = v / 255;
        return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * norm[0] + 0.7152 * norm[1] + 0.0722 * norm[2];
}

function rgbToHsl(r, g, b) {
    const rn = r / 255;
    const gn = g / 255;
    const bn = b / 255;
    const max = Math.max(rn, gn, bn);
    const min = Math.min(rn, gn, bn);
    const d = max - min;
    let h = 0;
    const l = (max + min) / 2;
    const s = d === 0 ? 0 : d / (1 - Math.abs(2 * l - 1));
    if (d !== 0) {
        if (max === rn) h = ((gn - bn) / d + (gn < bn ? 6 : 0)) * 60;
        else if (max === gn) h = ((bn - rn) / d + 2) * 60;
        else h = ((rn - gn) / d + 4) * 60;
    }
    return { h, s, l };
}

function hslToCssRgb(h, s, l) {
    const c = (1 - Math.abs(2 * l - 1)) * s;
    const x = c * (1 - Math.abs(((h / 60) % 2) - 1));
    const m = l - c / 2;
    let rn = 0;
    let gn = 0;
    let bn = 0;
    if (h < 60) [rn, gn, bn] = [c, x, 0];
    else if (h < 120) [rn, gn, bn] = [x, c, 0];
    else if (h < 180) [rn, gn, bn] = [0, c, x];
    else if (h < 240) [rn, gn, bn] = [0, x, c];
    else if (h < 300) [rn, gn, bn] = [x, 0, c];
    else [rn, gn, bn] = [c, 0, x];
    const r = Math.round((rn + m) * 255);
    const g = Math.round((gn + m) * 255);
    const b = Math.round((bn + m) * 255);
    return `rgb(${r}, ${g}, ${b})`;
}

function parsePixelLength(raw) {
    if (!raw) return null;
    const m = String(raw).trim().match(/^(\d+(?:\.\d+)?)\s*(?:px)?$/i);
    return m ? Number(m[1]) : null;
}

function isTrackingPixelImg(img) {
    const styleDisplay = (img.style?.display || '').toLowerCase();
    const styleVis = (img.style?.visibility || '').toLowerCase();
    if (styleDisplay === 'none' || styleVis === 'hidden') return true;
    const w = parsePixelLength(img.getAttribute('width')) ?? parsePixelLength(img.style?.width);
    const h = parsePixelLength(img.getAttribute('height')) ?? parsePixelLength(img.style?.height);
    if (w !== null && h !== null && w <= 3 && h <= 3) return true;
    if ((w !== null && w <= 1 && h === null) || (h !== null && h <= 1 && w === null)) {
        const alt = (img.getAttribute('alt') || '').trim();
        return alt === '';
    }
    return false;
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

    // 1. Replace blocked external images cleanly and suppress 1x1 tracking pixels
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

    // 2. Clean Reader mode: normalize messy Word/newsletter styling while keeping structural semantics
    if (cleanMode) {
        const stripAttrs = ['style', 'bgcolor', 'color', 'align', 'valign', 'width', 'height', 'cellpadding', 'cellspacing', 'border', 'face', 'size'];
        for (const el of Array.from(doc.body.querySelectorAll('*'))) {
            for (const attr of stripAttrs) {
                if (el.hasAttribute(attr)) el.removeAttribute(attr);
            }
        }
    }

    // 3. Wrap top-level wide data tables in horizontal scroll containers without breaking outer layout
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
                        el.style.backgroundColor = hasBoxFeel ? '#1a1d23' : 'transparent';
                        currentBgLum = hasBoxFeel ? 0.016 : DARK_BASE_LUM;
                    } else if (lum >= 0.25 && s < 0.14) {
                        el.style.backgroundColor = '#21252d';
                        currentBgLum = 0.022;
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
                        el.style.color = fgLum < 0.12 ? '#e6e9ef' : '#c5cbd5';
                    } else {
                        el.style.color = hslToCssRgb(h, Math.max(0.45, Math.min(0.85, s)), Math.max(l, 0.66));
                    }
                } else if (currentBgLum >= 0.45 && fgLum > 0.35) {
                    el.style.color = '#111827';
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
                    el.style[prop] = '#2a2f3a';
                }
            }
        }
    }

    return doc.body.innerHTML;
}

export function estimateHtmlFrameHeight(htmlBody, fullWidth = false) {
    if (!htmlBody) return 60;
    const parser = new DOMParser();
    const doc = parser.parseFromString(htmlBody, 'text/html');

    const paneEl = document.querySelector('.pane-reader');
    const availableW = paneEl && paneEl.clientWidth > 0 ? paneEl.clientWidth : (window.innerWidth || 1024);
    const isMobile = window.matchMedia('(max-width: 900px)').matches;
    const contentW = isMobile
        ? Math.max(260, availableW - 48)
        : fullWidth
          ? Math.max(320, availableW - 76)
          : Math.min(736, Math.max(300, availableW - 88));
    const charsPerLine = Math.max(26, Math.floor(contentW / 8.2));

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
                    imgHeight += hAttr > 2 ? Math.min(360, hAttr) + 12 : 48;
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
            if (tag === 'TABLE') {
                blockSpacing += 46;
            } else if (tag === 'P' || tag.startsWith('H') || tag === 'BLOCKQUOTE' || tag === 'PRE') {
                blockSpacing += 12;
            } else if (tag === 'TR') {
                blockSpacing += 16;
            } else if (tag === 'HR') {
                blockSpacing += 8;
            }
        }
    };

    walk(doc.body);
    flushLine();

    if (totalLines === 0 && imgHeight === 0) {
        totalLines = 1;
    }

    const rawEstimate = Math.round(totalLines * 24 + blockSpacing + imgHeight + 22);
    const maxViewportCap = Math.max(300, Math.round((window.innerHeight || 900) * 0.66));
    return Math.min(maxViewportCap, Math.max(48, rawEstimate));
}

export function buildSandboxedSrcdoc(htmlBody, resolvedTheme, { originalLook = false, cleanMode = false, fontSize = 'default' } = {}) {
    const effectiveOriginal = Boolean(originalLook) && !cleanMode;
    const useDarkAdapted = resolvedTheme === 'dark' && !effectiveOriginal;
    const processedHtml = adaptHtmlForDarkTheme(htmlBody, {
        cleanMode: Boolean(cleanMode),
        adaptColors: useDarkAdapted,
    });
    const bgCol = useDarkAdapted ? '#14161a' : '#ffffff';
    const fgCol = useDarkAdapted ? '#e6e9ef' : '#111827';
    const linkCol = useDarkAdapted ? '#2dd4bf' : '#0f766e';
    const codeBg = useDarkAdapted ? '#1a1d23' : '#eef1f5';
    const codeFg = useDarkAdapted ? '#f3f4f6' : '#0f172a';
    const borderCol = useDarkAdapted ? '#252932' : '#dbe1e8';
    const quoteCol = useDarkAdapted ? '#c5cbd5' : '#3f4a5a';
    const mutCol = useDarkAdapted ? '#9ba4b4' : '#5b6576';
    const pad = !useDarkAdapted && resolvedTheme === 'dark' ? '16px' : (cleanMode ? '6px 4px' : '2px 0');
    const baseFontSize = fontSize === 'small' ? '13.5px' : fontSize === 'large' ? '17px' : '15px';
    const cleanCss = cleanMode
        ? 'body { max-width: 66ch; line-height: 1.68; } h1,h2,h3 { line-height: 1.3; margin-top: 1.1em; }'
        : '';

    return `<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src 'none'; connect-src 'none'; frame-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none';">
<style>
  html, body { margin: 0; padding: 0; background: ${bgCol}; color: ${fgCol}; }
  body { padding: ${pad}; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; font-size: ${baseFontSize}; line-height: 1.6; max-width: 100%; overflow-wrap: break-word; box-sizing: border-box; }
  p:first-child { margin-top: 0; }
  p:last-child { margin-bottom: 0; }
  a { color: ${linkCol}; }
  img { max-width: 100%; height: auto; }
  table.mail-layout-table { max-width: 100%; border-collapse: collapse; }
  .mail-table-scroll { width: 100%; max-width: 100%; overflow-x: auto; margin: 10px 0; border-radius: 6px; }
  table.mail-data-table { width: max-content; min-width: 100%; border-collapse: collapse; }
  table.mail-data-table th, table.mail-data-table td { border: 1px solid ${borderCol}; padding: 6px 10px; vertical-align: top; white-space: normal; word-break: normal; }
  table.mail-data-table th { background: ${codeBg}; font-weight: 600; text-align: left; }
  .blocked-img-ph { display: inline-block; padding: 3px 8px; margin: 2px 0; border-radius: 5px; border: 1px dashed ${borderCol}; background: ${codeBg}; color: ${mutCol}; font-size: 0.85em; }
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
    document.documentElement.dataset.readerWidth = mode;
    document.documentElement.dataset.fontSize = state.settings.fontSize || 'default';
    document.documentElement.dataset.density = state.settings.density || 'comfortable';

    const btn = document.getElementById('reader-width-toggle-btn');
    if (btn) {
        const isFull = mode === 'full';
        const label = t(isFull ? 'reader.compactWidth' : 'reader.expandWidth');
        const tip = t(isFull ? 'reader.compactWidthTooltip' : 'reader.expandWidthTooltip');
        btn.classList.toggle('is-active', isFull);
        btn.setAttribute('aria-pressed', isFull ? 'true' : 'false');
        btn.setAttribute('title', tip);
        btn.setAttribute('aria-label', tip);
        const useEl = btn.querySelector('use');
        if (useEl) {
            useEl.setAttribute('href', getSpriteUrl(isFull ? 'minimize-2' : 'maximize-2'));
        }
        const spanEl = btn.querySelector('.toolbar-label-desktop');
        if (spanEl) spanEl.textContent = label;
    }

    const wrap = document.getElementById('reader-iframe-wrap');
    if (wrap && wrap.dataset.rawHtmlLen) {
        if (wrap.dataset.customHeight === '1') {
            const curH = parseInt(wrap.style.height || '0', 10);
            if (curH > 0) {
                const clamped = clampReaderHeightForViewport(curH);
                if (clamped !== curH) {
                    wrap.style.height = `${clamped}px`;
                }
            }
        } else if (!wrap.dataset.autoHeight || wrap.style.height === wrap.dataset.autoHeight) {
            const htmlForSize = state.selectedMessageDetail?._hydratedHtml || state.selectedMessageDetail?.htmlSanitized || '';
            if (htmlForSize) {
                const nextH = `${estimateHtmlFrameHeight(htmlForSize, mode === 'full')}px`;
                wrap.style.height = nextH;
                wrap.dataset.autoHeight = nextH;
            }
        }
    }
}

export function renderReaderPane(state, resolvedTheme, hydratedHtml = null) {
    const emptyEl = document.getElementById('reader-empty');
    const articleEl = document.getElementById('reader-article');
    const scrollEl = document.getElementById('reader-scroll');
    if (!emptyEl || !articleEl) return;

    const msg = state.selectedMessageDetail;
    if (!msg || state.selectedMessageId !== msg.id) {
        emptyEl.hidden = false;
        articleEl.hidden = true;
        articleEl.innerHTML = '';
        delete articleEl.dataset.renderKey;
        delete articleEl.dataset.renderedMsgId;
        applyReaderWidthUi(state);
        return;
    }

    const hasHtml = Boolean(msg.htmlSanitized);
    const useHtml = hasHtml && state.readerViewMode !== 'plain';
    const renderKey = JSON.stringify([
        msg.id,
        Boolean(msg.isPinned),
        Boolean(msg.isRead),
        state.readerViewMode,
        Boolean(state.readerOriginalHtml),
        Boolean(state.readerCleanMode),
        Boolean(state.showTechDetails),
        resolvedTheme,
        state.settings.locale,
        state.settings.fontSize || 'default',
        state.settings.density || 'comfortable',
        Boolean(hydratedHtml),
    ]);

    if (articleEl.dataset.renderKey === renderKey && articleEl.firstElementChild !== null && !articleEl.hidden) {
        applyReaderWidthUi(state);
        return;
    }

    const sameMessage = Number(articleEl.dataset.renderedMsgId) === msg.id;
    const prevScroll = sameMessage && scrollEl ? scrollEl.scrollTop : 0;

    emptyEl.hidden = true;
    articleEl.hidden = false;
    articleEl.dataset.renderKey = renderKey;
    articleEl.dataset.renderedMsgId = String(msg.id);

    const senderDisplay = msg.senderName
        ? `${msg.senderName} <${msg.senderAddress}>`
        : msg.senderAddress || '(unknown)';

    const headerToDiffers =
        msg.headerTo &&
        !msg.headerTo.toLowerCase().includes(msg.envelopeRecipient.toLowerCase());

    const downloadAttachments = (msg.attachments || []).filter((a) => !a.isInline || !a.isSafeInlineImage);
    const isFullWidth = state.settings.readerWidth === 'full';
    const widthBtnLabel = t(isFullWidth ? 'reader.compactWidth' : 'reader.expandWidth');
    const widthBtnTip = t(isFullWidth ? 'reader.compactWidthTooltip' : 'reader.expandWidthTooltip');
    const origBtnTip = t(state.readerOriginalHtml ? 'reader.originalLookTooltipOn' : 'reader.originalLookTooltipOff');
    const cleanBtnTip = t(state.readerCleanMode ? 'reader.cleanModeTooltipOn' : 'reader.cleanModeTooltipOff');

    articleEl.innerHTML = `
        <div class="reader-toolbar">
            <div class="reader-toolbar-group">
                <button type="button" class="btn btn-secondary btn-sm ${msg.isPinned ? 'is-active' : ''}" id="reader-pin-btn" aria-label="${escapeHtml(t(msg.isPinned ? 'reader.unpin' : 'reader.pin'))}">
                    ${iconSvg(msg.isPinned ? 'pin-off' : 'pin', 'icon-sm')}
                    <span class="toolbar-label-primary">${escapeHtml(t(msg.isPinned ? 'reader.unpin' : 'reader.pin'))}</span>
                </button>
                <button type="button" class="btn btn-secondary btn-sm" id="reader-unread-btn" title="${escapeHtml(t(msg.isRead ? 'reader.markUnread' : 'reader.markRead'))}" aria-label="${escapeHtml(t(msg.isRead ? 'reader.markUnread' : 'reader.markRead'))}">
                    ${iconSvg('mail-open', 'icon-sm')}
                    <span class="toolbar-label-desktop">${escapeHtml(t(msg.isRead ? 'reader.markUnread' : 'reader.markRead'))}</span>
                </button>
                ${
                    hasHtml
                        ? `<button type="button" class="btn btn-secondary btn-sm ${state.readerViewMode === 'plain' ? 'is-active' : ''}" id="reader-mode-btn" title="${escapeHtml(t(useHtml ? 'reader.viewText' : 'reader.viewHtml'))}" aria-label="${escapeHtml(t(useHtml ? 'reader.viewText' : 'reader.viewHtml'))}">
                               ${iconSvg('file-code', 'icon-sm')}
                               <span class="toolbar-label-desktop">${escapeHtml(t(useHtml ? 'reader.viewText' : 'reader.viewHtml'))}</span>
                           </button>
                           <button type="button" class="btn btn-secondary btn-sm ${useHtml && state.readerCleanMode ? 'is-active' : ''}" id="reader-clean-btn" aria-pressed="${useHtml && state.readerCleanMode ? 'true' : 'false'}" title="${escapeHtml(cleanBtnTip)}" aria-label="${escapeHtml(cleanBtnTip)}">
                               ${iconSvg('book-open', 'icon-sm')}
                               <span class="toolbar-label-desktop">${escapeHtml(t('reader.cleanMode'))}</span>
                           </button>`
                        : ''
                }
                ${
                    useHtml
                        ? `<button type="button" class="btn btn-secondary btn-sm ${state.readerOriginalHtml && !state.readerCleanMode ? 'is-active' : ''}" id="reader-original-btn" aria-pressed="${state.readerOriginalHtml && !state.readerCleanMode ? 'true' : 'false'}" title="${escapeHtml(origBtnTip)}" aria-label="${escapeHtml(origBtnTip)}">
                               ${iconSvg('eye', 'icon-sm')}
                               <span class="toolbar-label-desktop">${escapeHtml(t('reader.originalLook'))}</span>
                           </button>`
                        : ''
                }
                ${
                    msg.hasRawEml
                        ? `<a class="btn btn-secondary btn-sm" href="/api/messages/${msg.id}/eml" download title="${escapeHtml(t('reader.downloadEml'))}" aria-label="${escapeHtml(t('reader.downloadEml'))}" style="text-decoration:none;">
                               ${iconSvg('download', 'icon-sm')}
                               <span class="toolbar-label-desktop">${escapeHtml(t('reader.downloadEml'))}</span>
                           </a>`
                        : ''
                }
            </div>
            <div class="reader-toolbar-group">
                <button type="button" class="btn btn-secondary btn-sm ${msg.isSpam ? 'is-active' : ''}" id="reader-spam-btn" title="${escapeHtml(t(msg.isSpam ? 'reader.notSpam' : 'reader.markSpam'))}" aria-label="${escapeHtml(t(msg.isSpam ? 'reader.notSpam' : 'reader.markSpam'))}">
                    ${iconSvg(msg.isSpam ? 'shield-check' : 'shield-alert', 'icon-sm')}
                    <span class="toolbar-label-desktop">${escapeHtml(t(msg.isSpam ? 'reader.notSpam' : 'reader.markSpam'))}</span>
                </button>
                <button type="button" class="btn btn-secondary btn-sm" id="reader-reset-height-btn" hidden title="${escapeHtml(t('reader.resetHeightTooltip'))}" aria-label="${escapeHtml(t('reader.resetHeightTooltip'))}">
                    ${iconSvg('rotate-ccw', 'icon-sm')}
                    <span class="toolbar-label-desktop">${escapeHtml(t('reader.resetHeight'))}</span>
                </button>
                <button type="button" class="btn btn-secondary btn-sm desktop-only ${isFullWidth ? 'is-active' : ''}" id="reader-width-toggle-btn" aria-pressed="${isFullWidth ? 'true' : 'false'}" title="${escapeHtml(widthBtnTip)}" aria-label="${escapeHtml(widthBtnTip)}">
                    ${iconSvg(isFullWidth ? 'minimize-2' : 'maximize-2', 'icon-sm')}
                    <span class="toolbar-label-desktop">${escapeHtml(widthBtnLabel)}</span>
                </button>
                <button type="button" class="btn btn-danger-ghost btn-sm" id="reader-delete-btn" title="${escapeHtml(t('reader.deleteMessage'))}" aria-label="${escapeHtml(t('reader.deleteMessage'))}">
                    ${iconSvg('trash-2', 'icon-sm')}
                    <span class="toolbar-label-desktop">${escapeHtml(t('reader.deleteMessage'))}</span>
                </button>
            </div>
        </div>

        <header class="reader-header">
            <h2 class="reader-subject">${escapeHtml(msg.subject || '(no subject)')}</h2>
            <div class="reader-meta-grid">
                <span class="meta-key">${escapeHtml(t('reader.from'))}</span>
                <span class="meta-val">${escapeHtml(senderDisplay)}</span>

                <span class="meta-key">${escapeHtml(t('reader.to'))}</span>
                <span class="meta-val">
                    <span class="meta-mono">${escapeHtml(msg.envelopeRecipient)}</span>
                    ${headerToDiffers ? `<span class="mismatch-hint">${escapeHtml(t('reader.envelopeMismatchHint'))}</span>` : ''}
                </span>

                <span class="meta-key">${escapeHtml(t('reader.date'))}</span>
                <span class="meta-val">
                    <span title="${escapeHtml(msg.receivedAtUtc)}">${escapeHtml(formatLocalDateTime(msg.receivedAtUtc))}</span>
                    <span class="category-tag">${escapeHtml(t('categories.' + msg.category))}</span>
                </span>
            </div>

            <div class="headers-details">
                <button type="button" class="headers-toggle" id="headers-toggle-btn" aria-expanded="${state.showTechDetails ? 'true' : 'false'}">
                    ${iconSvg(state.showTechDetails ? 'chevron-down' : 'chevron-right', 'icon-sm')}
                    <span>${escapeHtml(t('reader.techDetailsToggle'))}</span>
                </button>
                <div class="tech-panel" id="tech-panel" ${state.showTechDetails ? '' : 'hidden'}>
                    <div class="tech-kv-grid">
                        <span class="meta-key">${escapeHtml(t('reader.techEnvelopeRcpt'))}</span>
                        <span class="meta-mono">${escapeHtml(msg.envelopeRecipient)}</span>
                        <span class="meta-key">${escapeHtml(t('reader.techEnvelopeSender'))}</span>
                        <span class="meta-mono">${escapeHtml(msg.envelopeSender || '—')}</span>
                        <span class="meta-key">${escapeHtml(t('reader.techHeaderTo'))}</span>
                        <span class="meta-mono">${escapeHtml(msg.headerTo || '—')}</span>
                        ${
                            msg.headerCc
                                ? `<span class="meta-key">${escapeHtml(t('reader.techHeaderCc'))}</span><span class="meta-mono">${escapeHtml(msg.headerCc)}</span>`
                                : ''
                        }
                        ${
                            msg.messageIdHeader
                                ? `<span class="meta-key">${escapeHtml(t('reader.techMessageId'))}</span><span class="meta-mono">${escapeHtml(msg.messageIdHeader)}</span>`
                                : ''
                        }
                        ${
                            msg.authResults
                                ? `<span class="meta-key">SPF / DKIM / DMARC</span><span class="meta-mono">SPF=${escapeHtml(msg.authResults.spf || '—')} DKIM=${escapeHtml(msg.authResults.dkim || '—')} DMARC=${escapeHtml(msg.authResults.dmarc || '—')}</span>`
                                : ''
                        }
                    </div>
                    <pre class="raw-headers-box">${escapeHtml(msg.rawHeaders)}</pre>
                </div>
            </div>
        </header>

        ${
            msg.isSpam
                ? `<div class="reader-notice is-warning">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(t('reader.spamBanner', { reason: msg.spamReason || 'Spam' }))}</span></div>`
                : ''
        }

        ${
            useHtml && msg.hasRemoteResourcesBlocked
                ? `<div class="reader-notice">${iconSvg('shield-check', 'icon-sm')}<span>${escapeHtml(t('reader.remoteBlockedNotice'))}</span></div>`
                : ''
        }

        ${
            msg.attachmentWarnings && msg.attachmentWarnings.length > 0
                ? `<div class="reader-notice is-warning">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(t('reader.attachmentWarningsTitle'))}: ${escapeHtml(msg.attachmentWarnings.join(' '))}</span></div>`
                : ''
        }

        ${
            msg.otpCode
                ? `<div class="reader-otp-card">
                       <div class="reader-otp-left">
                           ${iconSvg('key-round')}
                           <div style="min-width:0;">
                               <div class="reader-otp-title">${escapeHtml(t('reader.otpCardTitle', { recipient: msg.envelopeRecipient }))}</div>
                               <div class="reader-otp-value">${escapeHtml(msg.otpCode)}</div>
                               <div class="reader-otp-context">${escapeHtml(t('reader.otpCardSource', { sender: senderDisplay, subject: msg.subject }))}</div>
                           </div>
                       </div>
                       <button type="button" class="btn btn-primary btn-sm" id="reader-otp-copy-btn" data-inline-otp="${escapeHtml(msg.otpCode)}">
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
                    ? `<div class="reader-iframe-wrap ${state.readerOriginalHtml ? 'is-original' : ''}" id="reader-iframe-wrap" data-raw-html-len="${String((hydratedHtml ?? msg.htmlSanitized ?? '').length)}">
                           <iframe id="reader-iframe" class="reader-iframe" sandbox="" referrerpolicy="no-referrer" title="${escapeHtml(msg.subject)}"></iframe>
                       </div>`
                    : `<pre class="reader-plain">${escapeHtml(msg.textBody || t('reader.noBody'))}</pre>`
            }
        </div>
    `;

    if (useHtml) {
        const htmlToRender = hydratedHtml ?? msg.htmlSanitized;
        const wrap = document.getElementById('reader-iframe-wrap');
        const iframe = document.getElementById('reader-iframe');
        const resetBtn = document.getElementById('reader-reset-height-btn');
        if (wrap) {
            const fontScale = state.settings.fontSize === 'large' ? 1.12 : state.settings.fontSize === 'small' ? 0.92 : 1;
            const autoH = Math.round(estimateHtmlFrameHeight(htmlToRender, isFullWidth) * fontScale);
            const savedHeight = getSavedReaderHeight(msg.id);
            wrap.dataset.msgId = String(msg.id);
            wrap.dataset.autoHeight = `${autoH}px`;
            wrap.dataset.programmaticStamp = String(Date.now());
            if (savedHeight) {
                const clampedH = clampReaderHeightForViewport(savedHeight.h);
                wrap.style.height = `${clampedH}px`;
                wrap.dataset.customHeight = '1';
                if (resetBtn) resetBtn.hidden = false;
            } else {
                wrap.style.height = `${autoH}px`;
                delete wrap.dataset.customHeight;
                if (resetBtn) resetBtn.hidden = true;
            }
        }
        if (iframe) {
            iframe.srcdoc = buildSandboxedSrcdoc(htmlToRender, resolvedTheme, {
                originalLook: Boolean(state.readerOriginalHtml),
                cleanMode: Boolean(state.readerCleanMode),
                fontSize: state.settings.fontSize || 'default',
            });
        }
    }

    applyReaderWidthUi(state);
    if (scrollEl) {
        scrollEl.scrollTop = sameMessage ? prevScroll : 0;
    }
}
