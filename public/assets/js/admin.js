/* Administration Console Workspace UI renderer for Lunvex Mail */

import { t } from '/assets/js/i18n.js';
import { renderDomainsTab, renderUsersTab } from '/assets/js/admin-domains-users.js';
import { escapeHtml, formatBytes, formatDurationHuman, formatLocalDateTime, formatUtcDateTime, iconSvg } from '/assets/js/ui.js';

export const ADMIN_TABS = [
    { id: 'overview', icon: 'inbox' },
    { id: 'users', icon: 'users' },
    { id: 'domains', icon: 'globe' },
    { id: 'storage', icon: 'hard-drive' },
    { id: 'backups', icon: 'database' },
    { id: 'mail', icon: 'mail' },
    { id: 'antispam', icon: 'shield-check' },
    { id: 'retention', icon: 'clock' },
    { id: 'system', icon: 'server' },
    { id: 'logs', icon: 'file-code' },
];

const QUOTA_PRESETS_GIB = [1, 5, 10, 20, 50, 100];

export function renderAdminWorkspace(container, state) {
    if (!container) return;

    const activeTab = ADMIN_TABS.some((tab) => tab.id === state.adminTab) ? state.adminTab : 'overview';
    const data = state.adminData || {};
    const mobileNavOpen = Boolean(state.adminMobileDrawerOpen);

    container.innerHTML = `
        <div class="admin-shell ${mobileNavOpen ? 'admin-nav-open' : ''}" id="adminShell">
            <div class="admin-side-shade" id="adminSideShade" ${mobileNavOpen ? '' : 'hidden'} aria-hidden="true"></div>

            <aside class="admin-sidebar" id="adminSidebar" aria-label="${escapeHtml(t('admin.navSectionsLabel'))}">
                <div class="admin-side-head">
                    <div class="admin-side-brand">
                        <span class="admin-title-sm">${escapeHtml(t('admin.title'))}</span>
                        <span class="muted small">v${escapeHtml(data.overview?.version || state.appVersion || '1.4.1')}</span>
                    </div>
                    <button type="button" class="icon-btn admin-nav-close-btn" id="adminCloseNavBtn" aria-label="${escapeHtml(t('common.close'))}">
                        ${iconSvg('panel-left', 'icon-sm')}
                    </button>
                </div>
                <nav class="admin-nav-list" aria-label="${escapeHtml(t('admin.navSectionsLabel'))}">
                    ${ADMIN_TABS.map(
                        (tab) => `
                        <button type="button"
                                class="admin-nav-btn ${tab.id === activeTab ? 'is-active' : ''}"
                                data-admin-tab="${tab.id}"
                                ${tab.id === activeTab ? 'aria-current="page"' : ''}>
                            ${iconSvg(tab.icon, 'icon-sm')}
                            <span>${escapeHtml(t('admin.tabs.' + tab.id))}</span>
                        </button>
                    `
                    ).join('')}
                </nav>
            </aside>

            <div class="admin-main" id="adminMain">
                <div class="admin-header">
                    <div class="admin-header-left">
                        <button type="button" class="btn btn-secondary btn-sm admin-mobile-nav-btn" id="adminMobileNavBtn" aria-expanded="${mobileNavOpen ? 'true' : 'false'}" aria-controls="adminSidebar">
                            ${iconSvg('panel-left', 'icon-sm')}
                            <span>${escapeHtml(t('admin.navMenu'))}</span>
                        </button>
                        <div>
                            <h1 class="admin-title">${escapeHtml(t('admin.tabs.' + activeTab))}</h1>
                            <p class="admin-subtitle">${escapeHtml(t('admin.subtitle'))}</p>
                        </div>
                    </div>
                    <div class="admin-header-actions">
                        <button type="button" class="btn btn-secondary btn-sm" id="admin-refresh-btn" ${data.loading ? 'disabled' : ''}>
                            ${iconSvg('refresh-cw', 'icon-sm')}
                            <span>${escapeHtml(t('admin.refresh'))}</span>
                        </button>
                    </div>
                </div>

                ${data.error ? `<div class="reader-notice is-warning" role="alert">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(data.error)}</span></div>` : ''}

                <div class="admin-body" id="admin-tab-content">
                    ${data.loading && !data.policy && !data.overview
                        ? `<div class="empty-state"><p class="empty-state-title">${escapeHtml(t('common.loading'))}</p></div>`
                        : renderActiveAdminTab(activeTab, state)}
                </div>
            </div>
        </div>
    `;
}

function renderActiveAdminTab(tab, state) {
    switch (tab) {
        case 'overview':
            return renderOverviewTab(state);
        case 'users':
            return renderUsersTab(state);
        case 'domains':
            return renderDomainsTab(state);
        case 'storage':
            return renderStorageTab(state);
        case 'backups':
            return renderBackupsTab(state);
        case 'mail':
            return renderMailPolicyTab(state);
        case 'antispam':
            return renderAntispamTab(state);
        case 'retention':
            return renderRetentionTab(state);
        case 'system':
            return renderSystemTab(state);
        case 'logs':
            return renderLogsSecurityTab(state);
        default:
            return renderOverviewTab(state);
    }
}

function renderOverviewTab(state) {
    const ov = state.adminData?.overview;
    if (!ov) {
        return `<div class="empty-state"><p class="empty-state-title">${escapeHtml(t('common.loading'))}</p></div>`;
    }

    const c = ov.counts || {};
    const st = ov.storage || {};
    const mailPol = ov.policy?.mail || {};
    const pct = Math.min(100, Math.max(0, Number(st.usagePercent || 0)));
    const statusBadgeClass = st.quotaStatus === 'exceeded' || st.quotaStatus === 'critical'
        ? 'is-danger'
        : st.quotaStatus === 'warning'
            ? 'is-warning'
            : 'is-ok';

    const healthState = ov.healthStatus || ((ov.warnings || []).length > 0 ? 'warning' : 'healthy');
    const healthDetail = ov.healthDetail || healthState;
    const healthBadgeCls = healthState === 'critical' ? 'is-danger' : healthState === 'warning' ? 'is-warning' : 'is-ok';
    const healthLabel = healthDetail === 'critical'
        ? t('admin.overview.healthCritical')
        : healthDetail === 'telemetry_unavailable'
            ? t('admin.overview.healthTelemetryUnavailable')
            : healthDetail === 'partial_telemetry'
                ? t('admin.overview.healthPartialTelemetry')
                : healthState === 'warning'
                    ? t('admin.overview.healthWarning')
                    : t('admin.overview.healthHealthy');

    return `
        <div class="admin-stack">
            <p class="field-hint" style="margin:0;">${escapeHtml(t('admin.overview.systemScopeNote'))}</p>
            <div class="admin-overview-top">
                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.overview.usersDomainsTitle'))}</h2>
                    </div>
                    <div class="admin-stat-grid">
                        <div class="admin-stat">
                            <span class="admin-stat-label">${escapeHtml(t('admin.overview.activeUsers'))}</span>
                            <span class="admin-stat-value">${Number(c.activeUsers || 0)} <span class="muted small">/ ${Number(c.totalUsers || 0)}</span></span>
                        </div>
                        <div class="admin-stat">
                            <span class="admin-stat-label">${escapeHtml(t('admin.overview.pausedUsers'))}</span>
                            <span class="admin-stat-value">${Number(c.pausedUsers || 0)}</span>
                        </div>
                        <div class="admin-stat">
                            <span class="admin-stat-label">${escapeHtml(t('admin.overview.activeDomains'))}</span>
                            <span class="admin-stat-value">${Number(c.activeDomains || 0)} <span class="muted small">/ ${Number(c.totalDomains || 0)}</span></span>
                        </div>
                        <div class="admin-stat">
                            <span class="admin-stat-label">${escapeHtml(t('admin.overview.pendingDomains'))}</span>
                            <span class="admin-stat-value">${Number(c.pendingDnsDomains || 0)}</span>
                        </div>
                    </div>
                </section>

                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.overview.addressesTitle'))}</h2>
                    </div>
                    <div class="admin-stat-grid">
                        <div class="admin-stat">
                            <span class="admin-stat-label">${escapeHtml(t('admin.overview.activeAddresses'))}</span>
                            <span class="admin-stat-value">${Number(c.activeAddresses || 0)}</span>
                        </div>
                        <div class="admin-stat">
                            <span class="admin-stat-label">${escapeHtml(t('admin.overview.permanentAddresses'))}</span>
                            <span class="admin-stat-value">${Number(c.permanentAddresses || 0)}</span>
                        </div>
                        <div class="admin-stat">
                            <span class="admin-stat-label">${escapeHtml(t('admin.overview.pausedAddresses'))}</span>
                            <span class="admin-stat-value">${Number(c.pausedAddresses || 0)}</span>
                        </div>
                        <div class="admin-stat">
                            <span class="admin-stat-label">${escapeHtml(t('admin.overview.expiredAddresses'))}</span>
                            <span class="admin-stat-value">${Number(c.expiredAddresses || 0)}</span>
                        </div>
                    </div>
                </section>

                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.overview.messagesTitle'))}</h2>
                    </div>
                    <div class="admin-stat-grid">
                        <div class="admin-stat">
                            <span class="admin-stat-label">${escapeHtml(t('admin.overview.totalMessages'))}</span>
                            <span class="admin-stat-value">${Number(c.totalMessages || 0)}</span>
                        </div>
                        <div class="admin-stat">
                            <span class="admin-stat-label">${escapeHtml(t('admin.overview.unreadMessages'))}</span>
                            <span class="admin-stat-value">${Number(c.unreadMessages || 0)}</span>
                        </div>
                        <div class="admin-stat">
                            <span class="admin-stat-label">${escapeHtml(t('admin.overview.pinnedMessages'))}</span>
                            <span class="admin-stat-value">${Number(c.pinnedMessages || 0)}</span>
                        </div>
                        <div class="admin-stat">
                            <span class="admin-stat-label">${escapeHtml(t('admin.overview.spamMessages'))}</span>
                            <span class="admin-stat-value">${Number(c.spamMessages || 0)}</span>
                        </div>
                    </div>
                </section>

                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.overview.storageTitle'))}</h2>
                        <span class="admin-badge ${statusBadgeClass}">${escapeHtml(t('admin.storage.status' + capitalize(st.quotaStatus || 'ok')))}</span>
                    </div>
                    <div class="quota-meter-track">
                        <div class="quota-meter-fill ${statusBadgeClass}" style="width: ${pct}%;"></div>
                    </div>
                    <div class="admin-kv-list" style="margin-top:12px;">
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.storage.usedMail'))}</span><strong>${escapeHtml(formatBytes(st.usedBytes))}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.storage.effectiveQuota'))}</span><strong>${escapeHtml(formatBytes(st.quotaBytes))} (${pct.toFixed(1)}%)</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.storage.hostDiskFree'))}</span><strong>${st.diskFreeBytes !== null && st.diskFreeBytes !== undefined ? escapeHtml(formatBytes(st.diskFreeBytes)) : escapeHtml(t('admin.storage.unknown'))}</strong></div>
                    </div>
                </section>
            </div>

            <div class="admin-overview-mid">
                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.overview.mailSummaryTitle'))}</h2>
                        <span class="domain-chip">v${escapeHtml(ov.version || state.appVersion || '1.1.0')}</span>
                    </div>
                    <div class="admin-kv-list">
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.mail.appLimit'))}</span><strong>${escapeHtml(formatBytes(mailPol.maxMessageBytes || 0))}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.mail.storeRawEml'))}</span><strong>${mailPol.storeRawEml ? 'ON' : 'OFF'}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.overview.lastReceived'))}</span><strong>${ov.system?.lastReceivedAtUtc ? escapeHtml(formatLocalDateTime(ov.system.lastReceivedAtUtc)) : escapeHtml(t('admin.overview.noneYet'))}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.overview.lastBackup'))}</span><strong>${ov.system?.lastBackup ? `${escapeHtml(ov.system.lastBackup.mode)} · ${escapeHtml(ov.system.lastBackup.localStatus)} / ${escapeHtml(ov.system.lastBackup.remoteStatus)}` : escapeHtml(t('admin.overview.noneYet'))}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.overview.lastCleanup'))}</span><strong>${ov.system?.lastCleanup?.ranAtUtc ? escapeHtml(formatLocalDateTime(ov.system.lastCleanup.ranAtUtc)) : escapeHtml(t('admin.overview.noneYet'))}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.overview.postfixQueue'))}</span><strong>${ov.system?.postfixQueue?.status === 'pending' ? escapeHtml(t('admin.system.statusPending')) : (ov.system?.postfixQueue?.count !== null && ov.system?.postfixQueue?.count !== undefined ? escapeHtml(`${ov.system.postfixQueue.count} (${t('admin.system.status' + capitalize(ov.system.postfixQueue.status || 'ok'))})`) : escapeHtml(t('admin.system.statusUnknown')))}</strong></div>
                    </div>
                </section>

                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.overview.servicesTitle'))}</h2>
                        <span class="admin-badge ${healthBadgeCls}">${escapeHtml(healthLabel)}</span>
                    </div>
                    <div class="admin-service-grid">
                        ${renderServiceChips(ov.system?.services || {})}
                    </div>
                </section>
            </div>

            <section class="admin-card">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.overview.warningsTitle'))}</h2>
                    <span class="admin-badge ${(ov.warnings || []).length > 0 ? 'is-warning' : 'is-ok'}">${(ov.warnings || []).length}</span>
                </div>
                ${(ov.warnings || []).length === 0
                    ? `<p class="field-hint" style="margin:0;">${escapeHtml(t('admin.overview.noWarnings'))}</p>`
                    : `<div class="admin-stack" style="gap:8px;">
                        ${(ov.warnings || []).map((w) => `<div class="reader-notice is-warning" style="margin:0;">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(w)}</span></div>`).join('')}
                       </div>`}
            </section>
        </div>
    `;
}

function renderStorageTab(state) {
    const st = state.adminData?.storage;
    const pol = state.adminData?.policy?.storage;
    const constraints = state.adminData?.policy?.constraints || {};
    if (!st || !pol) {
        return `<div class="empty-state"><p class="empty-state-title">${escapeHtml(t('common.loading'))}</p></div>`;
    }

    const quotaBytes = Number(pol.quotaBytes || st.quotaBytes || 0);
    const isExactGib = quotaBytes > 0 && quotaBytes % (1024 * 1024 * 1024) === 0;
    const unit = isExactGib ? 'gib' : 'mib';
    const unitValue = isExactGib
        ? Math.round(quotaBytes / (1024 * 1024 * 1024))
        : Math.max(10, Math.round(quotaBytes / (1024 * 1024)));
    const reserveMiB = Math.round(Number(pol.diskReserveBytes || 0) / (1024 * 1024));
    const pct = Math.min(100, Math.max(0, Number(st.usagePercent || 0)));
    const statusBadgeClass = st.quotaStatus === 'exceeded' || st.quotaStatus === 'critical'
        ? 'is-danger'
        : st.quotaStatus === 'warning'
            ? 'is-warning'
            : 'is-ok';

    return `
        <div class="admin-grid">
            <section class="admin-card">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.storage.usageTitle'))}</h2>
                    <span class="admin-badge ${statusBadgeClass}">${escapeHtml(t('admin.storage.status' + capitalize(st.quotaStatus || 'ok')))}</span>
                </div>
                <div class="quota-meter-track">
                    <div class="quota-meter-fill ${statusBadgeClass}" style="width: ${pct}%;"></div>
                </div>
                <div class="admin-kv-list" style="margin-top:14px;">
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.storage.usedMail'))}</span><strong>${escapeHtml(formatBytes(st.usedBytes))} (${pct.toFixed(1)}%)</strong></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.storage.rawEmlUsed'))}</span><span>${escapeHtml(formatBytes(st.rawEmlBytes))}</span></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.storage.attachmentsUsed'))}</span><span>${escapeHtml(formatBytes(st.attachmentsBytes))}</span></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.storage.stagingUsed'))}</span><span>${escapeHtml(formatBytes(st.stagingBytes))}</span></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.storage.localBackupsUsed'))}</span><span>${escapeHtml(formatBytes(st.localBackupsBytes))}</span></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.storage.hostDiskTotal'))}</span><span>${st.diskTotalBytes !== null ? escapeHtml(formatBytes(st.diskTotalBytes)) : escapeHtml(t('admin.storage.unknown'))}</span></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.storage.hostDiskFree'))}</span><span>${st.diskFreeBytes !== null ? escapeHtml(formatBytes(st.diskFreeBytes)) : escapeHtml(t('admin.storage.unknown'))}</span></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.storage.safeMaxQuota'))}</span><strong>${st.maxSafeQuotaBytes !== null ? escapeHtml(formatBytes(st.maxSafeQuotaBytes)) : escapeHtml(t('admin.storage.unlimited'))}</strong></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.storage.envCeiling'))}</span><span>${constraints.storageQuotaCeilingBytes ? escapeHtml(formatBytes(constraints.storageQuotaCeilingBytes)) : escapeHtml(t('admin.storage.unlimited'))}</span></div>
                </div>
                ${
                    st.sameFilesystem !== null
                        ? `<p class="field-hint" style="margin-top:12px;">${escapeHtml(t(st.sameFilesystem ? 'admin.storage.sameFsNotice' : 'admin.storage.separateFsNotice'))}</p>`
                        : ''
                }
                <div style="margin-top:14px;">
                    <button type="button" class="btn btn-secondary btn-sm" id="admin-recalc-storage-btn">
                        ${iconSvg('refresh-cw', 'icon-sm')}
                        <span>${escapeHtml(t('admin.storage.recalculate'))}</span>
                    </button>
                </div>
            </section>

            <section class="admin-card">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.storage.policyFormTitle'))}</h2>
                </div>
                <form id="admin-storage-form" class="admin-form">
                    <div class="form-field">
                        <span class="form-label">${escapeHtml(t('admin.storage.presetsLabel'))}</span>
                        <div class="admin-preset-row">
                            ${QUOTA_PRESETS_GIB.map((gib) => {
                                const bytes = gib * 1024 * 1024 * 1024;
                                return `<button type="button" class="chip ${quotaBytes === bytes ? 'is-active' : ''}" data-quota-preset-gib="${gib}">${gib} GiB</button>`;
                            }).join('')}
                        </div>
                    </div>

                    <div class="admin-form-row">
                        <div class="form-field">
                            <label class="form-label" for="admin-quota-val">${escapeHtml(t('admin.storage.customQuotaLabel'))}</label>
                            <input type="number" id="admin-quota-val" class="text-input" min="1" step="1" value="${unitValue}" required>
                        </div>
                        <div class="form-field">
                            <label class="form-label" for="admin-quota-unit">${escapeHtml(t('admin.storage.unitLabel'))}</label>
                            <select id="admin-quota-unit" class="select-input">
                                <option value="gib" ${unit === 'gib' ? 'selected' : ''}>GiB</option>
                                <option value="mib" ${unit === 'mib' ? 'selected' : ''}>MiB</option>
                            </select>
                        </div>
                    </div>

                    <div class="admin-form-row">
                        <div class="form-field">
                            <label class="form-label" for="admin-warn-pct">${escapeHtml(t('admin.storage.warningPctLabel'))}</label>
                            <input type="number" id="admin-warn-pct" class="text-input" min="50" max="98" value="${Number(pol.warningThresholdPercent || 80)}" required>
                        </div>
                        <div class="form-field">
                            <label class="form-label" for="admin-crit-pct">${escapeHtml(t('admin.storage.criticalPctLabel'))}</label>
                            <input type="number" id="admin-crit-pct" class="text-input" min="51" max="99" value="${Number(pol.criticalThresholdPercent || 95)}" required>
                        </div>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="admin-default-user-quota">${escapeHtml(t('admin.storage.defaultUserQuotaLabel'))}</label>
                        <input type="number" id="admin-default-user-quota" class="text-input" min="0" step="1" value="${Math.round(Number(pol.defaultUserQuotaBytes || 0) / (1024 * 1024))}" required>
                        <p class="field-hint">${escapeHtml(t('admin.storage.defaultUserQuotaHint'))}</p>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="admin-disk-reserve">${escapeHtml(t('admin.storage.diskReserveLabel'))}</label>
                        <input type="number" id="admin-disk-reserve" class="text-input" min="${Math.ceil(Number(constraints.diskReserveMinBytes || 0) / (1024 * 1024))}" step="1" value="${reserveMiB}" required>
                        <p class="field-hint">${escapeHtml(t('admin.storage.minReserveHint', { min: formatBytes(constraints.diskReserveMinBytes || 0) }))}</p>
                    </div>

                    <div class="admin-form-actions">
                        <button type="submit" class="btn btn-primary">${escapeHtml(t('admin.storage.saveBtn'))}</button>
                    </div>
                </form>
            </section>
        </div>
    `;
}

function renderMailPolicyTab(state) {
    const mail = state.adminData?.policy?.mail;
    const constraints = state.adminData?.policy?.constraints || {};
    if (!mail) {
        return `<div class="empty-state"><p class="empty-state-title">${escapeHtml(t('common.loading'))}</p></div>`;
    }

    const postfixLimit = constraints.postfixMessageSizeLimitBytes;
    const reqServerConfig = Boolean(constraints.requiresServerConfiguration);

    return `
        <div class="admin-stack">
            <section class="admin-card">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.mail.postfixTitle'))}</h2>
                    ${
                        reqServerConfig
                            ? `<span class="admin-badge is-warning">${escapeHtml(t('admin.mail.requiresServerConfig').split(':')[0])}</span>`
                            : ''
                    }
                </div>
                <div class="admin-kv-list">
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.mail.postfixLimit'))}</span><strong>${postfixLimit ? escapeHtml(formatBytes(postfixLimit)) : escapeHtml(t('admin.storage.unknown'))}</strong></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.mail.appLimit'))}</span><strong>${escapeHtml(formatBytes(mail.maxMessageBytes))}</strong></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.mail.decodedEstimate'))}</span><span>${escapeHtml(formatBytes(constraints.estimatedMaxDecodedAttachmentBytes || 0))}</span></div>
                </div>
                ${
                    reqServerConfig
                        ? `<div class="reader-notice is-warning" style="margin-top:12px;">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(t('admin.mail.requiresServerConfig'))}</span></div>`
                        : postfixLimit === null
                            ? `<p class="field-hint" style="margin-top:10px;">${escapeHtml(t('admin.mail.postfixUnknownHint'))}</p>`
                            : ''
                }
            </section>

            <form id="admin-mail-form" class="admin-grid">
                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.mail.limitsFormTitle'))}</h2>
                    </div>
                    <div class="admin-form">
                        <div class="admin-form-row">
                            <div class="form-field">
                                <label class="form-label" for="admin-mail-max-msg">${escapeHtml(t('admin.mail.maxMessageMiB'))}</label>
                                <input type="number" id="admin-mail-max-msg" class="text-input" min="64" max="${Math.floor(Number(constraints.mailMaxMessageCeilingBytes || 104857600) / 1024)}" value="${Math.round(Number(mail.maxMessageBytes) / 1024)}" required>
                            </div>
                            <div class="form-field">
                                <label class="form-label" for="admin-mail-max-att">${escapeHtml(t('admin.mail.maxAttachmentKiB'))}</label>
                                <input type="number" id="admin-mail-max-att" class="text-input" min="0" value="${Math.round(Number(mail.maxAttachmentBytes) / 1024)}" required>
                            </div>
                        </div>

                        <div class="admin-form-row">
                            <div class="form-field">
                                <label class="form-label" for="admin-mail-max-count">${escapeHtml(t('admin.mail.maxAttachmentsCount'))}</label>
                                <input type="number" id="admin-mail-max-count" class="text-input" min="0" max="200" value="${Number(mail.maxAttachmentsPerMessage)}" required>
                            </div>
                            <div class="form-field">
                                <label class="form-label" for="admin-mail-max-parts">${escapeHtml(t('admin.mail.maxMimeParts'))}</label>
                                <input type="number" id="admin-mail-max-parts" class="text-input" min="10" max="1000" value="${Number(mail.maxMimeParts)}" required>
                            </div>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="admin-mail-max-depth">${escapeHtml(t('admin.mail.maxMimeDepth'))}</label>
                            <input type="number" id="admin-mail-max-depth" class="text-input" min="3" max="64" value="${Number(mail.maxMimeDepth)}" required>
                        </div>

                        <label class="admin-checkbox-row">
                            <input type="checkbox" id="admin-mail-store-eml" ${mail.storeRawEml ? 'checked' : ''}>
                            <span>${escapeHtml(t('admin.mail.storeRawEml'))}</span>
                        </label>
                        <p class="field-hint">${escapeHtml(t('admin.mail.storeRawEmlHint'))}</p>
                    </div>
                </section>

                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.mail.attachmentPolicyTitle'))}</h2>
                    </div>
                    <div class="admin-form">
                        <div class="form-field">
                            <label class="form-label" for="admin-mail-att-mode">${escapeHtml(t('admin.mail.attachmentMode'))}</label>
                            <select id="admin-mail-att-mode" class="select-input">
                                <option value="allow_safe" ${mail.attachmentMode === 'allow_safe' ? 'selected' : ''}>${escapeHtml(t('admin.mail.modeAllowSafe'))}</option>
                                <option value="denylist" ${mail.attachmentMode === 'denylist' ? 'selected' : ''}>${escapeHtml(t('admin.mail.modeDenylist'))}</option>
                                <option value="allowlist" ${mail.attachmentMode === 'allowlist' ? 'selected' : ''}>${escapeHtml(t('admin.mail.modeAllowlist'))}</option>
                                <option value="block_all" ${mail.attachmentMode === 'block_all' ? 'selected' : ''}>${escapeHtml(t('admin.mail.modeBlockAll'))}</option>
                            </select>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="admin-mail-allowed-ext">${escapeHtml(t('admin.mail.allowedExtensions'))}</label>
                            <input type="text" id="admin-mail-allowed-ext" class="text-input" value="${escapeHtml((mail.allowedExtensions || []).join(', '))}">
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="admin-mail-denied-ext">${escapeHtml(t('admin.mail.deniedExtensions'))}</label>
                            <input type="text" id="admin-mail-denied-ext" class="text-input" value="${escapeHtml((mail.deniedExtensions || []).join(', '))}">
                        </div>

                        <div class="admin-form-row">
                            <div class="form-field">
                                <label class="form-label" for="admin-mail-rate-rcpt">${escapeHtml(t('admin.mail.rateRecipient'))}</label>
                                <input type="number" id="admin-mail-rate-rcpt" class="text-input" min="0" max="100000" value="${Number(mail.maxMessagesPerHourPerRecipient || 0)}" required>
                            </div>
                            <div class="form-field">
                                <label class="form-label" for="admin-mail-rate-sender">${escapeHtml(t('admin.mail.rateSender'))}</label>
                                <input type="number" id="admin-mail-rate-sender" class="text-input" min="0" max="100000" value="${Number(mail.maxMessagesPerHourPerSender || 0)}" required>
                            </div>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="admin-mail-rate-action">${escapeHtml(t('admin.mail.rateAction'))}</label>
                            <select id="admin-mail-rate-action" class="select-input">
                                <option value="quarantine" ${mail.rateLimitAction === 'quarantine' ? 'selected' : ''}>${escapeHtml(t('admin.mail.rateActionQuarantine'))}</option>
                                <option value="tempfail" ${mail.rateLimitAction === 'tempfail' ? 'selected' : ''}>${escapeHtml(t('admin.mail.rateActionTempfail'))}</option>
                            </select>
                        </div>

                        <div class="admin-form-actions">
                            <button type="submit" class="btn btn-primary">${escapeHtml(t('admin.mail.saveBtn'))}</button>
                        </div>
                    </div>
                </section>
            </form>
        </div>
    `;
}

function renderBackupsTab(state) {
    const bk = state.adminData?.backups;
    const pol = state.adminData?.policy?.backups;
    if (!bk || !pol) {
        return `<div class="empty-state"><p class="empty-state-title">${escapeHtml(t('common.loading'))}</p></div>`;
    }

    const localDest = bk.destinations?.local || {};
    const gdDest = bk.destinations?.gdrive_crypt || {};
    const gdBadgeClass = gdDest.status === 'connected'
        ? 'is-ok'
        : gdDest.status === 'configured_untested'
            ? 'is-warning'
            : gdDest.status === 'not_configured'
                ? 'is-warning'
                : 'is-danger';

    const gdStatusLabel = {
        connected: t('admin.backups.statusConnected'),
        unavailable: t('admin.backups.statusUnavailable'),
        not_configured: t('admin.backups.statusNotConfigured'),
        configured_untested: t('admin.backups.statusConfiguredUntested'),
    }[gdDest.status] || gdDest.status || t('admin.storage.unknown');

    const runs = bk.runs || [];
    const jobs = bk.jobs || [];

    return `
        <div class="admin-stack">
            <div class="admin-grid">
                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.backups.destinationsTitle'))}</h2>
                    </div>
                    <div class="admin-kv-list">
                        <div class="admin-kv-row">
                            <span>${escapeHtml(t('admin.backups.localDest'))}</span>
                            <span class="admin-badge ${localDest.status === 'connected' ? 'is-ok' : 'is-danger'}">
                                ${escapeHtml(localDest.status === 'connected' ? t('admin.backups.statusConnected') : t('admin.backups.statusUnavailable'))}
                            </span>
                        </div>
                        <div class="admin-kv-row">
                            <span>${escapeHtml(t('admin.storage.hostDiskFree'))}</span>
                            <span>${localDest.freeBytes !== null && localDest.freeBytes !== undefined ? escapeHtml(formatBytes(localDest.freeBytes)) : escapeHtml(t('admin.storage.unknown'))}</span>
                        </div>
                        <div class="admin-kv-row">
                            <span>${escapeHtml(t('admin.backups.remoteDest'))}</span>
                            <span class="admin-badge ${gdBadgeClass}">${escapeHtml(gdStatusLabel)}</span>
                        </div>
                        ${
                            gdDest.remoteName
                                ? `<div class="admin-kv-row"><span>rclone crypt</span><span class="meta-mono">${escapeHtml(gdDest.remoteName)}</span></div>`
                                : ''
                        }
                        ${
                            gdDest.quotaTotalBytes
                                ? `<div class="admin-kv-row"><span>${escapeHtml(t('admin.backups.remoteQuota'))}</span><span>${escapeHtml(formatBytes(gdDest.quotaUsedBytes || 0))} / ${escapeHtml(formatBytes(gdDest.quotaTotalBytes))}</span></div>`
                                : ''
                        }
                    </div>
                    ${gdDest.error ? `<div class="reader-notice is-warning" style="margin-top:10px;">${escapeHtml(gdDest.error)}</div>` : ''}
                    <p class="field-hint" style="margin-top:10px;">${escapeHtml(t('admin.backups.rcloneSecurityHint'))}</p>
                    <div class="admin-preset-row" style="margin-top:12px;">
                        <button type="button" class="btn btn-secondary btn-sm" id="admin-backup-test-remote-btn">
                            ${iconSvg('refresh-cw', 'icon-sm')}
                            <span>${escapeHtml(t('admin.backups.testRemoteBtn'))}</span>
                        </button>
                    </div>
                </section>

                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.backups.runNowTitle'))}</h2>
                    </div>
                    <div class="admin-preset-row">
                        <button type="button" class="btn btn-primary btn-sm" id="admin-backup-run-essential-btn">
                            ${iconSvg('database', 'icon-sm')}
                            <span>${escapeHtml(t('admin.backups.runEssentialBtn'))}</span>
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm" id="admin-backup-run-full-btn">
                            ${iconSvg('hard-drive', 'icon-sm')}
                            <span>${escapeHtml(t('admin.backups.runFullBtn'))}</span>
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm" id="admin-backup-retention-dry-run-btn">
                            ${iconSvg('sliders-horizontal', 'icon-sm')}
                            <span>${escapeHtml(t('admin.backups.retentionDryRunBtn'))}</span>
                        </button>
                    </div>
                    <p class="field-hint" style="margin-top:10px;">${escapeHtml(t('admin.backups.lastGoodProtectedHint'))}</p>
                    ${
                        jobs.length > 0
                            ? `<div style="margin-top:12px;">
                                   <div class="form-label" style="margin-bottom:6px;">${escapeHtml(t('admin.backups.jobsTitle'))}</div>
                                   <div class="admin-kv-list">
                                       ${jobs
                                           .slice(0, 4)
                                           .map(
                                               (j) => `<div class="admin-kv-row"><span class="meta-mono">${escapeHtml(j.jobType)} (#${j.id})</span><span class="admin-badge ${j.status === 'succeeded' ? 'is-ok' : j.status === 'failed' ? 'is-danger' : 'is-warning'}">${escapeHtml(j.status)}</span></div>`
                                           )
                                           .join('')}
                                   </div>
                               </div>`
                            : ''
                    }
                </section>
            </div>

            <section class="admin-card">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.backups.policyFormTitle'))}</h2>
                </div>
                <form id="admin-backups-form" class="admin-form">
                    <label class="admin-checkbox-row">
                        <input type="checkbox" id="admin-bk-sched-enabled" ${pol.scheduleEnabled ? 'checked' : ''}>
                        <span>${escapeHtml(t('admin.backups.scheduleEnabled'))}</span>
                    </label>
                    <div class="admin-form-row">
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-tz">${escapeHtml(t('admin.backups.timezoneLabel'))}</label>
                            <input type="text" id="admin-bk-tz" class="text-input" value="${escapeHtml(pol.timezone || 'UTC')}" required>
                        </div>
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-daily-hour">${escapeHtml(t('admin.backups.dailyHourLabel'))}</label>
                            <select id="admin-bk-daily-hour" class="select-input">
                                ${Array.from({ length: 24 }, (_, h) => {
                                    const label = `${String(h).padStart(2, '0')}:00`;
                                    return `<option value="${h}" ${Number(pol.dailyHour ?? 3) === h ? 'selected' : ''}>${escapeHtml(label)}</option>`;
                                }).join('')}
                            </select>
                        </div>
                    </div>
                    <div class="admin-form-row">
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-daily-mode">${escapeHtml(t('admin.backups.dailyModeLabel'))}</label>
                            <select id="admin-bk-daily-mode" class="select-input">
                                <option value="essential" ${pol.dailyMode === 'essential' ? 'selected' : ''}>${escapeHtml(t('admin.backups.modeEssential'))}</option>
                                <option value="full" ${pol.dailyMode === 'full' ? 'selected' : ''}>${escapeHtml(t('admin.backups.modeFull'))}</option>
                            </select>
                        </div>
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-weekly-day">${escapeHtml(t('admin.backups.weeklyDayLabel'))}</label>
                            <select id="admin-bk-weekly-day" class="select-input">
                                ${[0, 1, 2, 3, 4, 5, 6].map((d) => `<option value="${d}" ${Number(pol.weeklyDay ?? 0) === d ? 'selected' : ''}>${escapeHtml(t('admin.backups.weekdays.' + d))}</option>`).join('')}
                            </select>
                        </div>
                    </div>
                    <div class="admin-form-row">
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-weekly-mode">${escapeHtml(t('admin.backups.weeklyModeLabel'))}</label>
                            <select id="admin-bk-weekly-mode" class="select-input">
                                <option value="essential" ${pol.weeklyMode === 'essential' ? 'selected' : ''}>${escapeHtml(t('admin.backups.modeEssential'))}</option>
                                <option value="full" ${pol.weeklyMode === 'full' ? 'selected' : ''}>${escapeHtml(t('admin.backups.modeFull'))}</option>
                            </select>
                        </div>
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-retries">${escapeHtml(t('admin.backups.uploadRetries'))}</label>
                            <input type="number" id="admin-bk-retries" class="text-input" min="0" max="10" value="${Number(pol.uploadRetries ?? 3)}" required>
                        </div>
                    </div>
                    <label class="admin-checkbox-row">
                        <input type="checkbox" id="admin-bk-local-enabled" ${pol.localEnabled ? 'checked' : ''}>
                        <span>${escapeHtml(t('admin.backups.localEnabled'))}</span>
                    </label>
                    <div class="admin-form-row">
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-local-daily">${escapeHtml(t('admin.backups.localKeepDaily'))}</label>
                            <input type="number" id="admin-bk-local-daily" class="text-input" min="1" max="365" value="${Number(pol.localKeepDaily ?? 7)}" required>
                        </div>
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-local-weekly">${escapeHtml(t('admin.backups.localKeepWeekly'))}</label>
                            <input type="number" id="admin-bk-local-weekly" class="text-input" min="0" max="104" value="${Number(pol.localKeepWeekly ?? 4)}" required>
                        </div>
                    </div>
                    <div class="admin-form-row">
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-local-manual-full">${escapeHtml(t('admin.backups.localKeepManualFull'))}</label>
                            <input type="number" id="admin-bk-local-manual-full" class="text-input" min="0" max="365" value="${Number(pol.localKeepManualFull ?? 3)}" required>
                        </div>
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-local-manual-essential">${escapeHtml(t('admin.backups.localKeepManualEssential'))}</label>
                            <input type="number" id="admin-bk-local-manual-essential" class="text-input" min="0" max="365" value="${Number(pol.localKeepManualEssential ?? 1)}" required>
                        </div>
                    </div>
                    <label class="admin-checkbox-row">
                        <input type="checkbox" id="admin-bk-remote-enabled" ${pol.remoteEnabled ? 'checked' : ''}>
                        <span>${escapeHtml(t('admin.backups.remoteEnabled'))}</span>
                    </label>
                    <div class="admin-form-row">
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-remote-daily">${escapeHtml(t('admin.backups.remoteKeepDaily'))}</label>
                            <input type="number" id="admin-bk-remote-daily" class="text-input" min="1" max="365" value="${Number(pol.remoteKeepDaily ?? 30)}" required>
                        </div>
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-remote-weekly">${escapeHtml(t('admin.backups.remoteKeepWeekly'))}</label>
                            <input type="number" id="admin-bk-remote-weekly" class="text-input" min="0" max="104" value="${Number(pol.remoteKeepWeekly ?? 12)}" required>
                        </div>
                    </div>
                    <div class="admin-form-row">
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-remote-manual-full">${escapeHtml(t('admin.backups.remoteKeepManualFull'))}</label>
                            <input type="number" id="admin-bk-remote-manual-full" class="text-input" min="0" max="365" value="${Number(pol.remoteKeepManualFull ?? 10)}" required>
                        </div>
                        <div class="form-field">
                            <label class="form-label" for="admin-bk-remote-manual-essential">${escapeHtml(t('admin.backups.remoteKeepManualEssential'))}</label>
                            <input type="number" id="admin-bk-remote-manual-essential" class="text-input" min="0" max="365" value="${Number(pol.remoteKeepManualEssential ?? 3)}" required>
                        </div>
                    </div>
                    <label class="admin-checkbox-row">
                        <input type="checkbox" id="admin-bk-verify-upload" ${pol.verifyAfterUpload ? 'checked' : ''}>
                        <span>${escapeHtml(t('admin.backups.verifyAfterUpload'))}</span>
                    </label>
                    <div class="admin-form-actions">
                        <button type="submit" class="btn btn-primary">${escapeHtml(t('admin.backups.saveBtn'))}</button>
                    </div>
                </form>
            </section>

            ${renderRetentionDryRunPanel(state.adminData?.retentionDryRun)}

            <section class="admin-card">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.backups.historyTitle'))}</h2>
                </div>
                ${
                    runs.length === 0
                        ? `<p class="field-hint" style="margin:0;">${escapeHtml(t('admin.backups.noRunsYet'))}</p>`
                        : `<div class="admin-stack">
                               ${runs
                                   .map(
                                       (run) => `
                                   <div class="admin-run-row">
                                       <div class="admin-run-meta">
                                           <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                               <strong class="meta-mono">${escapeHtml(run.backupUid)}</strong>
                                               <span class="domain-chip">${escapeHtml(formatBackupCategoryLabel(run))}</span>
                                               ${(run.category === 'scheduled_daily' || run.category === 'scheduled_weekly') ? `<span class="domain-chip">${escapeHtml(run.mode)}</span>` : ''}
                                               ${renderBackupProtectionBadges(run)}
                                           </div>
                                           <div class="field-hint">
                                               ${escapeHtml(formatLocalDateTime(run.createdAtUtc))} · ${escapeHtml(formatBytes(run.archiveBytes))}
                                               · local: <strong>${escapeHtml(run.localStatus)}</strong>
                                               · drive: <strong>${escapeHtml(run.remoteStatus)}</strong>
                                               · verify: <strong>${escapeHtml(run.verifyStatus)}</strong>
                                               ${run.lastError ? ` · <span style="color:var(--status-danger);">${escapeHtml(run.lastError)}</span>` : ''}
                                           </div>
                                       </div>
                                       <div class="admin-preset-row">
                                           ${
                                               run.downloadAvailable
                                                   ? `<a class="btn btn-secondary btn-sm" href="/api/admin/backups/${run.id}/download" download style="text-decoration:none;">${escapeHtml(t('admin.backups.downloadBtn'))}</a>`
                                                   : ''
                                           }
                                           <button type="button" class="btn btn-secondary btn-sm" data-backup-verify="${run.id}">${escapeHtml(t('admin.backups.verifyBtn'))}</button>
                                           ${
                                               run.downloadAvailable && (run.remoteStatus === 'failed' || run.remoteStatus === 'none')
                                                   ? `<button type="button" class="btn btn-secondary btn-sm" data-backup-retry="${run.id}">${escapeHtml(t('admin.backups.retryUploadBtn'))}</button>`
                                                   : ''
                                           }
                                           <button type="button" class="btn btn-secondary btn-sm" data-backup-preview="${run.id}">${escapeHtml(t('admin.backups.previewBtn'))}</button>
                                       </div>
                                   </div>
                               `
                                   )
                                   .join('')}
                           </div>`
                }
            </section>
        </div>
    `;
}

function renderAntispamTab(state) {
    const as = state.adminData?.antispam;
    const pol = state.adminData?.policy?.spam;
    if (!as || !pol) {
        return `<div class="empty-state"><p class="empty-state-title">${escapeHtml(t('common.loading'))}</p></div>`;
    }

    const rspamd = as.rspamd || {};
    const lists = as.lists || [];
    const rules = as.rules || [];
    const testRes = state.adminData?.spamTestResult;

    const rspamdClass = serviceBadgeClass(rspamd.status || 'not_configured');
    const rspamdLabel = t('admin.system.status' + capitalize(rspamd.status || 'not_configured'));

    return `
        <div class="admin-stack">
            <div class="admin-grid">
                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.antispam.statusTitle'))}</h2>
                        <span class="admin-badge ${rspamdClass}">${escapeHtml(rspamdLabel)}</span>
                    </div>
                    <p class="field-hint">${escapeHtml(t('admin.antispam.precedenceHint'))}</p>
                    <form id="admin-spam-form" class="admin-form" style="margin-top:10px;">
                        <label class="admin-checkbox-row">
                            <input type="checkbox" id="admin-spam-enabled" ${pol.enabled ? 'checked' : ''}>
                            <span>${escapeHtml(t('admin.antispam.enabledLabel'))}</span>
                        </label>
                        <label class="admin-checkbox-row">
                            <input type="checkbox" id="admin-spam-preserve-otp" ${pol.preserveOtpQuarantine ? 'checked' : ''}>
                            <span>${escapeHtml(t('admin.antispam.preserveOtpLabel'))}</span>
                        </label>
                        <div class="admin-form-row">
                            <div class="form-field">
                                <label class="form-label" for="admin-spam-qthresh">${escapeHtml(t('admin.antispam.quarantineThresholdLabel'))}</label>
                                <input type="number" step="0.5" min="1" max="100" id="admin-spam-qthresh" class="text-input" value="${Number(pol.quarantineThreshold ?? 5)}">
                            </div>
                            <div class="form-field">
                                <label class="form-label" for="admin-spam-rthresh">${escapeHtml(t('admin.antispam.rejectThresholdLabel'))}</label>
                                <input type="number" step="0.5" min="5" max="200" id="admin-spam-rthresh" class="text-input" value="${Number(pol.rejectThreshold ?? 15)}">
                            </div>
                        </div>
                        <label class="admin-checkbox-row">
                            <input type="checkbox" id="admin-spam-rspamd-enabled" ${pol.rspamdEnabled ? 'checked' : ''}>
                            <span>${escapeHtml(t('admin.antispam.rspamdEnabledLabel'))}</span>
                        </label>
                        <label class="admin-checkbox-row">
                            <input type="checkbox" id="admin-spam-optin-reject" ${pol.optInSmtpReject ? 'checked' : ''}>
                            <span>${escapeHtml(t('admin.antispam.optInRejectLabel'))}</span>
                        </label>
                        ${rspamd.error ? `<div class="reader-notice is-warning">${escapeHtml(rspamd.error)}</div>` : ''}
                        <div class="admin-form-actions">
                            <button type="button" class="btn btn-secondary btn-sm" id="admin-spam-rescan-btn">${escapeHtml(t('admin.antispam.rescanBtn'))}</button>
                            <button type="submit" class="btn btn-primary">${escapeHtml(t('admin.antispam.saveBtn'))}</button>
                        </div>
                    </form>
                </section>

                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.antispam.testerTitle'))}</h2>
                    </div>
                    <form id="admin-spam-test-form" class="admin-form">
                        <div class="admin-form-row">
                            <input type="text" id="spam-test-env" class="text-input" placeholder="envelope@sender.test">
                            <input type="text" id="spam-test-from" class="text-input" placeholder="From header sender@domain.test">
                        </div>
                        <input type="text" id="spam-test-subj" class="text-input" placeholder="Subject">
                        <input type="text" id="spam-test-body" class="text-input" placeholder="Body excerpt">
                        <div class="admin-form-actions">
                            <button type="submit" class="btn btn-secondary btn-sm">${escapeHtml(t('admin.antispam.testBtn'))}</button>
                        </div>
                    </form>
                    ${
                        testRes
                            ? `<div class="reader-notice ${testRes.isSpam ? 'is-warning' : ''}" style="margin-top:10px;">
                                   <strong>${escapeHtml(testRes.action)}</strong> (${escapeHtml(testRes.source || 'default')}) — ${escapeHtml(testRes.reason || 'Clean Inbox')}
                               </div>`
                            : ''
                    }
                </section>
            </div>

            <div class="admin-grid">
                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.antispam.listsTitle'))}</h2>
                    </div>
                    <form id="admin-spam-list-form" class="admin-form">
                        <div class="admin-form-row">
                            <select id="spam-list-type" class="select-input">
                                <option value="allow">${escapeHtml(t('admin.antispam.listTypeAllow'))}</option>
                                <option value="block">${escapeHtml(t('admin.antispam.listTypeBlock'))}</option>
                            </select>
                            <select id="spam-entry-type" class="select-input">
                                <option value="domain">${escapeHtml(t('admin.antispam.entryTypeDomain'))}</option>
                                <option value="email">${escapeHtml(t('admin.antispam.entryTypeEmail'))}</option>
                            </select>
                        </div>
                        <div class="admin-form-row">
                            <input type="text" id="spam-list-pattern" class="text-input" placeholder="example.org or user@example.org" required>
                            <select id="spam-list-scope" class="select-input">
                                <option value="both">${escapeHtml(t('admin.antispam.scopeBoth'))}</option>
                                <option value="envelope_sender">${escapeHtml(t('admin.antispam.scopeEnvelope'))}</option>
                                <option value="from_header">${escapeHtml(t('admin.antispam.scopeFrom'))}</option>
                            </select>
                        </div>
                        <label class="admin-checkbox-row">
                            <input type="checkbox" id="spam-list-subdomains" checked>
                            <span>${escapeHtml(t('admin.antispam.includeSubdomains'))}</span>
                        </label>
                        <div class="admin-form-actions">
                            <button type="submit" class="btn btn-primary btn-sm">${escapeHtml(t('admin.antispam.addListBtn'))}</button>
                        </div>
                    </form>
                    <div class="admin-stack" style="margin-top:12px;">
                        ${lists
                            .map(
                                (e) => `<div class="admin-run-row">
                                    <span><span class="admin-badge ${e.listType === 'allow' ? 'is-ok' : 'is-danger'}">${escapeHtml(e.listType)}</span> <strong class="meta-mono">${escapeHtml(e.pattern)}</strong> <span class="field-hint">(${escapeHtml(e.entryType)} · ${escapeHtml(e.scopeField)})</span></span>
                                    <button type="button" class="btn btn-danger-ghost btn-sm" data-delete-spam-list="${e.id}">${escapeHtml(t('common.delete'))}</button>
                                </div>`
                            )
                            .join('')}
                    </div>
                </section>

                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.antispam.rulesTitle'))}</h2>
                    </div>
                    <form id="admin-spam-rule-form" class="admin-form">
                        <div class="admin-form-row">
                            <input type="text" id="spam-rule-name" class="text-input" placeholder="${escapeHtml(t('admin.antispam.ruleName'))}" required>
                            <input type="number" id="spam-rule-prio" class="text-input" min="1" max="10000" value="100" required>
                        </div>
                        <div class="admin-form-row">
                            <select id="spam-rule-field" class="select-input">
                                <option value="subject">Subject</option>
                                <option value="from_address">From address</option>
                                <option value="envelope_sender">Envelope sender</option>
                                <option value="body_text">Body text</option>
                                <option value="any_header_text">Raw headers</option>
                            </select>
                            <select id="spam-rule-mode" class="select-input">
                                <option value="contains">Contains</option>
                                <option value="exact">Exact</option>
                                <option value="domain">Domain</option>
                                <option value="ends_with">Ends with</option>
                            </select>
                        </div>
                        <div class="admin-form-row">
                            <input type="text" id="spam-rule-pattern" class="text-input" placeholder="Pattern" required>
                            <select id="spam-rule-action" class="select-input">
                                <option value="quarantine">${escapeHtml(t('admin.antispam.ruleActionQuarantine'))}</option>
                                <option value="allow">${escapeHtml(t('admin.antispam.ruleActionAllow'))}</option>
                                <option value="tag">${escapeHtml(t('admin.antispam.ruleActionTag'))}</option>
                            </select>
                        </div>
                        <div class="admin-form-actions">
                            <button type="submit" class="btn btn-primary btn-sm">${escapeHtml(t('admin.antispam.addRuleBtn'))}</button>
                        </div>
                    </form>
                    <div class="admin-stack" style="margin-top:12px;">
                        ${rules
                            .map(
                                (r) => `<div class="admin-run-row">
                                    <div class="admin-run-meta">
                                        <strong>#${r.priority} ${escapeHtml(r.name)} (${escapeHtml(r.action)})</strong>
                                        <span class="field-hint meta-mono">${escapeHtml(r.targetField)} ${escapeHtml(r.matchMode)} "${escapeHtml(r.pattern)}" · hits: ${r.hitCount}</span>
                                    </div>
                                    <div class="admin-preset-row">
                                        <button type="button" class="btn btn-secondary btn-sm" data-toggle-spam-rule="${r.id}" data-next-enabled="${r.isEnabled ? '0' : '1'}">${r.isEnabled ? 'ON' : 'OFF'}</button>
                                        <button type="button" class="btn btn-danger-ghost btn-sm" data-delete-spam-rule="${r.id}">${escapeHtml(t('common.delete'))}</button>
                                    </div>
                                </div>`
                            )
                            .join('')}
                    </div>
                </section>
            </div>
        </div>
    `;
}

function renderRetentionTab(state) {
    const retData = state.adminData?.retention;
    const pol = state.adminData?.policy?.retention;
    if (!retData || !pol) {
        return `<div class="empty-state"><p class="empty-state-title">${escapeHtml(t('common.loading'))}</p></div>`;
    }

    const preview = retData.preview || {};
    const allTtls = ['10m', '1h', '24h', '7d', 'never'];
    const enabledTtls = pol.enabledTtlPresets || allTtls;

    return `
        <div class="admin-grid">
            <section class="admin-card">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.retention.addressPolicyTitle'))}</h2>
                </div>
                <form id="admin-retention-form" class="admin-form">
                    <div class="form-field">
                        <label class="form-label" for="ret-default-ttl">${escapeHtml(t('admin.retention.defaultTtlLabel'))}</label>
                        <select id="ret-default-ttl" class="select-input">
                            ${allTtls.map((p) => `<option value="${p}" ${pol.defaultTtlPreset === p ? 'selected' : ''}>${escapeHtml(t('ttl.' + p))}</option>`).join('')}
                        </select>
                    </div>
                    <div class="form-field">
                        <span class="form-label">${escapeHtml(t('admin.retention.enabledTtlLabel'))}</span>
                        <div class="admin-preset-row">
                            ${allTtls
                                .map(
                                    (p) => `<label class="admin-checkbox-row" style="border:1px solid var(--border); padding:4px 8px; border-radius:6px;">
                                        <input type="checkbox" class="ret-ttl-checkbox" value="${p}" ${enabledTtls.includes(p) ? 'checked' : ''}>
                                        <span>${escapeHtml(t('ttl.' + p))}</span>
                                    </label>`
                                )
                                .join('')}
                        </div>
                    </div>
                    <label class="admin-checkbox-row">
                        <input type="checkbox" id="ret-allow-random" ${pol.allowRandomAddresses ? 'checked' : ''}>
                        <span>${escapeHtml(t('admin.retention.allowRandomLabel'))}</span>
                    </label>
                    <div class="admin-form-row">
                        <div class="form-field">
                            <label class="form-label" for="ret-rand-len">${escapeHtml(t('admin.retention.randomLengthLabel'))}</label>
                            <input type="number" id="ret-rand-len" class="text-input" min="6" max="24" value="${Number(pol.randomLocalPartLength ?? 10)}" required>
                        </div>
                        <div class="form-field">
                            <label class="form-label" for="ret-max-active">${escapeHtml(t('admin.retention.maxActiveLabel'))}</label>
                            <input type="number" id="ret-max-active" class="text-input" min="0" max="10000" value="${Number(pol.maxActiveAddresses ?? 0)}" required>
                        </div>
                    </div>
                    <div class="form-field">
                        <label class="form-label" for="ret-extra-reserved">${escapeHtml(t('admin.retention.extraReservedLabel'))}</label>
                        <input type="text" id="ret-extra-reserved" class="text-input" value="${escapeHtml((pol.extraReservedLocalParts || []).join(', '))}">
                    </div>
                    <hr style="border:none; border-top:1px solid var(--border); margin:4px 0;">
                    <div class="form-label">${escapeHtml(t('admin.retention.messagePolicyTitle'))}</div>
                    <div class="admin-form-row">
                        <div class="form-field">
                            <label class="form-label" for="ret-exp-days">${escapeHtml(t('admin.retention.expiredDaysLabel'))}</label>
                            <input type="number" id="ret-exp-days" class="text-input" min="0" max="3650" value="${Number(pol.expiredMessageRetentionDays ?? 0)}" required>
                        </div>
                        <div class="form-field">
                            <label class="form-label" for="ret-del-days">${escapeHtml(t('admin.retention.deletedDaysLabel'))}</label>
                            <input type="number" id="ret-del-days" class="text-input" min="0" max="3650" value="${Number(pol.deletedAddressArchiveDays ?? 0)}" required>
                        </div>
                    </div>
                    <div class="form-field">
                        <label class="form-label" for="ret-spam-days">${escapeHtml(t('admin.retention.spamDaysLabel'))}</label>
                        <input type="number" id="ret-spam-days" class="text-input" min="1" max="3650" value="${Number(pol.spamRetentionDays ?? 14)}" required>
                    </div>
                    <p class="field-hint">${escapeHtml(t('admin.retention.pinnedSafeHint'))}</p>
                    <div class="admin-form-actions">
                        <button type="submit" class="btn btn-primary">${escapeHtml(t('admin.retention.saveBtn'))}</button>
                    </div>
                </form>
            </section>

            <section class="admin-card">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.retention.cleanupTitle'))}</h2>
                </div>
                <div class="admin-kv-list">
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.retention.previewExpired'))}</span><strong>${Number(preview.expiredMessages || 0)}</strong></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.retention.previewDeleted'))}</span><strong>${Number(preview.deletedArchiveMessages || 0)}</strong></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.retention.previewSpam'))}</span><strong>${Number(preview.spamMessages || 0)}</strong></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.retention.previewFreed'))}</span><strong>${escapeHtml(formatBytes(preview.estimatedFreedBytes || 0))}</strong></div>
                </div>
                <form id="admin-cleanup-run-form" class="admin-form" style="margin-top:14px;">
                    <div class="form-field">
                        <label class="form-label" for="admin-cleanup-pw">${escapeHtml(t('admin.retention.reauthLabel'))}</label>
                        <input type="password" id="admin-cleanup-pw" class="text-input" autocomplete="current-password" required>
                    </div>
                    <div class="admin-form-actions">
                        <button type="submit" class="btn btn-danger">${escapeHtml(t('admin.retention.runCleanupBtn'))}</button>
                    </div>
                </form>
            </section>
        </div>
    `;
}

function serviceBadgeClass(status) {
    switch (status) {
        case 'active':
        case 'ok':
        case 'connected':
        case 'empty':
            return 'is-ok';
        case 'warning':
        case 'degraded':
        case 'stale':
        case 'queued':
            return 'is-warning';
        case 'failed':
        case 'inactive':
        case 'unavailable':
        case 'error':
            return 'is-danger';
        default:
            return 'is-muted';
    }
}

function renderServiceChips(services) {
    const keys = [
        'nginx',
        'phpFpm',
        'postfix',
        'mariadb',
        'cleanupTimer',
        'backupWorkerTimer',
        'queueProbeTimer',
        'rspamd',
    ];
    return keys
        .map((key) => {
            const st = String(services?.[key] || 'unknown');
            const label = t('admin.system.serviceNames.' + key);
            const badgeText = t('admin.system.status' + capitalize(st));
            return `
                <div class="admin-service-row">
                    <span>${escapeHtml(label)}</span>
                    <span class="admin-badge ${serviceBadgeClass(st)}">${escapeHtml(badgeText)}</span>
                </div>
            `;
        })
        .join('');
}

function renderSystemTab(state) {
    const sys = state.adminData?.system;
    if (!sys) {
        return `<div class="empty-state"><p class="empty-state-title">${escapeHtml(t('common.loading'))}</p></div>`;
    }

    const q = sys.postfixQueue || {};
    const paths = sys.paths || {};
    const queueCountText = q.status === 'pending'
        ? t('admin.system.statusPending')
        : q.count !== null && q.count !== undefined
            ? String(q.count)
            : t('admin.system.statusUnknown');
    const queueAgeText = q.status === 'empty'
        ? t('admin.system.notApplicable')
        : q.status === 'pending'
            ? t('admin.system.statusPending')
            : q.oldestAgeSeconds !== null && q.oldestAgeSeconds !== undefined
                ? formatDurationHuman(q.oldestAgeSeconds)
                : t('admin.system.statusUnknown');
    const isDockerRuntime = sys.runtimeMode === 'docker';
    const isPartialTelemetry = !isDockerRuntime && sys.collectorAvailable && !sys.collectorStale && sys.systemdAvailable === false;
    const isCollectorOk = sys.collectorAvailable && !sys.collectorStale && (isDockerRuntime ? sys.telemetryStatus === 'healthy' : sys.systemdAvailable !== false);
    const collectorBadgeClass = isCollectorOk ? 'is-ok' : 'is-warning';
    const collectorBadgeLabel = !sys.collectorAvailable
        ? t('admin.system.statusUnknown')
        : sys.collectorStale
            ? t('admin.system.collectorStale')
            : (!isCollectorOk || isPartialTelemetry)
                ? t('admin.system.collectorPartial')
                : t('admin.system.collectorFresh');
    const tlsInfo = sys.tls || null;
    const tlsStatusText = tlsInfo && tlsInfo.status && tlsInfo.status !== 'not_configured'
        ? (tlsInfo.status === 'valid' && Number.isFinite(tlsInfo.daysRemaining)
            ? `${t('admin.system.tlsStatusValid')} (${tlsInfo.daysRemaining}d)`
            : tlsInfo.status === 'expiring' && Number.isFinite(tlsInfo.daysRemaining)
                ? `${t('admin.system.tlsStatusExpiring')} (${tlsInfo.daysRemaining}d)`
                : t('admin.system.tlsStatus' + capitalize(String(tlsInfo.status))))
        : null;
    const smtpStatusText = sys.smtpPort25Listening === true
        ? t('admin.system.smtpListening')
        : sys.smtpPort25Listening === false
            ? t('admin.system.smtpNotListening')
            : t('admin.system.statusUnknown');

    return `
        <div class="admin-stack">
            <div class="admin-overview-top">
                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.system.runtimeTitle'))}</h2>
                        <span class="admin-badge ${collectorBadgeClass}">
                            ${escapeHtml(collectorBadgeLabel)}
                        </span>
                    </div>
                    ${!sys.collectorAvailable ? `<p class="field-hint" style="margin:0 0 10px;">${escapeHtml(t('admin.system.collectorMissing'))}</p>` : ''}
                    ${sys.collectorStale ? `<p class="field-hint" style="margin:0 0 10px; color:var(--status-warning);">${escapeHtml(t('admin.system.collectorStale'))}</p>` : ''}
                    ${isPartialTelemetry ? `<p class="field-hint" style="margin:0 0 10px;">${escapeHtml(t('admin.system.collectorSystemdUnavailable'))}</p>` : ''}
                    <div class="admin-kv-list">
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.appVersion'))}</span><strong>v${escapeHtml(sys.version || state.appVersion || '1.4.1')}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.gitCommit'))}</span><strong class="meta-mono">${escapeHtml(sys.gitCommit || '—')}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.phpVersion'))}</span><strong class="meta-mono">${escapeHtml(sys.phpVersion || '—')}${sys.phpFpmUnit ? ` (${escapeHtml(sys.phpFpmUnit)})` : ''}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.dbVersion'))}</span><strong class="meta-mono">${escapeHtml(sys.dbVersion || t('admin.system.statusUnknown'))}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.dbSize'))}</span><strong>${sys.dbSizeBytes !== null && sys.dbSizeBytes !== undefined ? escapeHtml(formatBytes(sys.dbSizeBytes)) : escapeHtml(t('admin.system.statusUnknown'))}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.collectedAt'))}</span><strong>${sys.collectedAtUtc ? escapeHtml(formatLocalDateTime(sys.collectedAtUtc)) : escapeHtml(t('admin.overview.noneYet'))}</strong></div>
                    </div>
                </section>

                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.system.postfixTitle'))}</h2>
                        <span class="admin-badge ${serviceBadgeClass(q.status || 'unknown')}">${escapeHtml(t('admin.system.status' + capitalize(q.status || 'unknown')))}</span>
                    </div>
                    <div class="admin-kv-list">
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.postfixUnit'))}</span><strong class="meta-mono">${escapeHtml(sys.postfixUnit || 'postfix@-.service')}${sys.postfixSubState ? ` (${escapeHtml(sys.postfixSubState)})` : ''}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.smtpListener'))}</span><strong>${escapeHtml(smtpStatusText)}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.postfixLimit'))}</span><strong>${sys.postfixMessageSizeLimitBytes ? escapeHtml(formatBytes(sys.postfixMessageSizeLimitBytes)) : escapeHtml(t('admin.system.statusUnknown'))}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.postfixQueueCount'))}</span><strong>${escapeHtml(queueCountText)}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.postfixQueueAge'))}</span><strong>${escapeHtml(queueAgeText)}</strong></div>
                    </div>
                    ${q.error ? `<div class="reader-notice is-warning" style="margin-top:10px; border-radius:6px;">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(q.error)}</span></div>` : ''}
                </section>

                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.system.pathsTitle'))}</h2>
                    </div>
                    <div class="admin-kv-list">
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.storagePath'))}</span><code class="meta-mono">${escapeHtml(paths.storagePath || '—')}</code></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.backupsPath'))}</span><code class="meta-mono">${escapeHtml(paths.backupsPath || '—')}</code></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.logPath'))}</span><code class="meta-mono">${escapeHtml(paths.logPath || '—')}</code></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.rcloneConfigured'))}</span><strong>${escapeHtml(paths.rcloneConfigured ? t('admin.system.configured') : t('admin.system.notConfigured'))}</strong></div>
                        <div class="admin-kv-row"><span>${escapeHtml(t('admin.system.rspamdConfigured'))}</span><strong>${escapeHtml(paths.rspamdConfigured ? t('admin.system.configured') : t('admin.system.notConfigured'))}</strong></div>
                        ${tlsStatusText ? `<div class="admin-kv-row"><span>${escapeHtml(t('admin.system.tlsStatusLabel'))}</span><strong>${escapeHtml(tlsStatusText)}</strong></div>` : ''}
                    </div>
                </section>
            </div>

            <section class="admin-card">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.system.servicesTitle'))}</h2>
                </div>
                <div class="admin-service-grid">
                    ${renderServiceChips(sys.services || {})}
                </div>
            </section>

            ${Array.isArray(sys.warnings) && sys.warnings.length > 0 ? `
            <section class="admin-card">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.overview.warningsTitle'))}</h2>
                    <span class="admin-badge is-warning">${sys.warnings.length}</span>
                </div>
                <div class="admin-stack" style="gap:8px;">
                    ${sys.warnings.map((w) => `<div class="reader-notice is-warning" style="margin:0;">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(w)}</span></div>`).join('')}
                </div>
            </section>` : ''}
        </div>
    `;
}

function renderLogsSecurityTab(state) {
    const logs = state.adminData?.logs;
    if (!logs) {
        return `<div class="empty-state"><p class="empty-state-title">${escapeHtml(t('common.loading'))}</p></div>`;
    }

    const sec = logs.security || {};
    const eventsData = logs.events || { items: [], total: 0, page: 1, perPage: 25 };
    const auditData = logs.auditLogs || { items: [], total: 0, page: 1, perPage: 20 };
    const flt = state.adminData?.logsFilter || { channel: 'all', severity: 'all', q: '', page: 1, auditPage: 1 };

    const evTotalPages = Math.max(1, Math.ceil((eventsData.total || 0) / (eventsData.perPage || 25)));
    const audTotalPages = Math.max(1, Math.ceil((auditData.total || 0) / (auditData.perPage || 20)));
    const evPage = Math.max(1, Number(eventsData.page || 1));
    const audPage = Math.max(1, Number(auditData.page || 1));

    const channels = ['all', 'ingest', 'auth', 'backup', 'cleanup', 'spam', 'admin'];
    const severities = ['all', 'info', 'warning', 'error'];

    return `
        <div class="admin-grid">
            <section class="admin-card" style="grid-column: 1 / -1;">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.logs.securityTitle'))}</h2>
                    <span class="domain-chip">${escapeHtml(t('admin.logs.authEpoch'))}: ${Number(sec.authEpoch || 1)}</span>
                </div>
                <div class="admin-kv-list" style="margin-bottom:14px;">
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.logs.sessionTtl'))}</span><strong>${escapeHtml(formatDurationHuman(sec.sessionTtlSeconds || 0))}</strong></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.logs.loginAttempts'))}</span><strong>${Number(sec.loginMaxAttempts || 0)}</strong></div>
                    <div class="admin-kv-row"><span>${escapeHtml(t('admin.logs.lockoutDuration'))}</span><strong>${escapeHtml(formatDurationHuman(sec.loginLockoutSeconds || 0))}</strong></div>
                </div>
                <form id="admin-revoke-sessions-form" class="admin-form">
                    <div class="admin-form-row">
                        <div class="form-field">
                            <label class="form-label" for="admin-revoke-sessions-pw">${escapeHtml(t('admin.logs.revokePasswordLabel'))}</label>
                            <input type="password" id="admin-revoke-sessions-pw" class="text-input" autocomplete="current-password" required>
                        </div>
                        <div class="admin-form-actions" style="align-self:end;">
                            <button type="submit" class="btn btn-danger">${escapeHtml(t('admin.logs.revokeOthersBtn'))}</button>
                        </div>
                    </div>
                </form>
            </section>

            <section class="admin-card" style="grid-column: 1 / -1;">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.logs.eventsTitle'))}</h2>
                </div>
                <form id="admin-logs-filter-form" class="admin-log-filter-bar">
                    <div class="form-field" style="min-width:140px;">
                        <label class="form-label" for="logs-channel">${escapeHtml(t('admin.logs.channelLabel'))}</label>
                        <select id="logs-channel" class="text-input">
                            ${channels.map((ch) => `<option value="${ch}" ${flt.channel === ch ? 'selected' : ''}>${escapeHtml(ch === 'all' ? t('admin.logs.allChannels') : ch)}</option>`).join('')}
                        </select>
                    </div>
                    <div class="form-field" style="min-width:140px;">
                        <label class="form-label" for="logs-severity">${escapeHtml(t('admin.logs.severityLabel'))}</label>
                        <select id="logs-severity" class="text-input">
                            ${severities.map((sv) => `<option value="${sv}" ${flt.severity === sv ? 'selected' : ''}>${escapeHtml(sv === 'all' ? t('admin.logs.allSeverities') : sv)}</option>`).join('')}
                        </select>
                    </div>
                    <div class="form-field" style="flex:1 1 200px;">
                        <label class="form-label" for="logs-search">${escapeHtml(t('admin.logs.searchLabel'))}</label>
                        <input type="text" id="logs-search" class="text-input" value="${escapeHtml(flt.q || '')}">
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">${escapeHtml(t('admin.logs.applyFilterBtn'))}</button>
                    <button type="button" id="admin-logs-reset-btn" class="btn btn-secondary btn-sm">${escapeHtml(t('admin.logs.resetFilterBtn'))}</button>
                </form>

                ${(eventsData.items || []).length === 0
                    ? `<p class="field-hint">${escapeHtml(t('admin.logs.noEvents'))}</p>`
                    : `<div class="admin-table-wrap">
                        <table class="admin-table">
                            <thead>
                                <tr>
                                    <th>${escapeHtml(t('admin.logs.colTime'))}</th>
                                    <th>${escapeHtml(t('admin.logs.colChannel'))}</th>
                                    <th>${escapeHtml(t('admin.logs.colSeverity'))}</th>
                                    <th>${escapeHtml(t('admin.logs.colCode'))}</th>
                                    <th>${escapeHtml(t('admin.logs.colMessage'))}</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${(eventsData.items || []).map((ev) => {
                                    const sevCls = ev.severity === 'error' ? 'is-danger' : ev.severity === 'warning' ? 'is-warning' : 'is-muted';
                                    return `
                                        <tr>
                                            <td class="meta-mono" style="white-space:nowrap;">${escapeHtml(formatUtcDateTime(ev.createdAtUtc))}</td>
                                            <td><span class="domain-chip">${escapeHtml(ev.channel)}</span></td>
                                            <td><span class="admin-badge ${sevCls}">${escapeHtml(ev.severity)}</span></td>
                                            <td class="meta-mono">${escapeHtml(ev.eventCode)}</td>
                                            <td>
                                                <div>${escapeHtml(ev.message)}</div>
                                                ${ev.context ? `<pre class="admin-diff-pre">${escapeHtml(JSON.stringify(ev.context))}</pre>` : ''}
                                            </td>
                                        </tr>
                                    `;
                                }).join('')}
                            </tbody>
                        </table>
                    </div>`}
                <div class="admin-pagination">
                    <span>${escapeHtml(t('admin.logs.pageInfo', { page: evPage, pages: evTotalPages, total: eventsData.total || 0 }))}</span>
                    <div style="display:flex; gap:6px;">
                        <button type="button" class="btn btn-secondary btn-sm" data-logs-page="${evPage - 1}" ${evPage <= 1 ? 'disabled' : ''}>${escapeHtml(t('admin.logs.prevPage'))}</button>
                        <button type="button" class="btn btn-secondary btn-sm" data-logs-page="${evPage + 1}" ${evPage >= evTotalPages ? 'disabled' : ''}>${escapeHtml(t('admin.logs.nextPage'))}</button>
                    </div>
                </div>
            </section>

            <section class="admin-card" style="grid-column: 1 / -1;">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.logs.auditTitle'))}</h2>
                </div>
                ${(auditData.items || []).length === 0
                    ? `<p class="field-hint">${escapeHtml(t('admin.logs.noAudits'))}</p>`
                    : `<div class="admin-table-wrap">
                        <table class="admin-table">
                            <thead>
                                <tr>
                                    <th>${escapeHtml(t('admin.logs.colTime'))}</th>
                                    <th>${escapeHtml(t('admin.logs.colActor'))}</th>
                                    <th>${escapeHtml(t('admin.logs.colAction'))}</th>
                                    <th>${escapeHtml(t('admin.logs.colTarget'))}</th>
                                    <th>${escapeHtml(t('admin.logs.colDiff'))}</th>
                                    <th>${escapeHtml(t('admin.logs.colIp'))}</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${(auditData.items || []).map((log) => `
                                    <tr>
                                        <td class="meta-mono" style="white-space:nowrap;">${escapeHtml(formatUtcDateTime(log.createdAtUtc))}</td>
                                        <td>${escapeHtml(log.actor || 'system')}</td>
                                        <td class="meta-mono">${escapeHtml(log.action)}</td>
                                        <td class="meta-mono">${escapeHtml(log.targetType)}${log.targetId ? ':' + escapeHtml(log.targetId) : ''}</td>
                                        <td><pre class="admin-diff-pre">${escapeHtml(JSON.stringify({ before: log.before, after: log.after }))}</pre></td>
                                        <td class="meta-mono">${escapeHtml(log.clientIp || '—')}</td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>`}
                <div class="admin-pagination">
                    <span>${escapeHtml(t('admin.logs.pageInfo', { page: audPage, pages: audTotalPages, total: auditData.total || 0 }))}</span>
                    <div style="display:flex; gap:6px;">
                        <button type="button" class="btn btn-secondary btn-sm" data-audit-page="${audPage - 1}" ${audPage <= 1 ? 'disabled' : ''}>${escapeHtml(t('admin.logs.prevPage'))}</button>
                        <button type="button" class="btn btn-secondary btn-sm" data-audit-page="${audPage + 1}" ${audPage >= audTotalPages ? 'disabled' : ''}>${escapeHtml(t('admin.logs.nextPage'))}</button>
                    </div>
                </div>
            </section>
        </div>
    `;
}

function formatBackupCategoryLabel(run) {
    const cat = String(
        run.category ||
            (run.triggerType === 'scheduled'
                ? (run.scheduleTier === 'weekly' ? 'scheduled_weekly' : 'scheduled_daily')
                : (run.mode === 'full' ? 'manual_full' : 'manual_essential'))
    );
    const key = 'admin.backups.categories.' + cat;
    const translated = t(key);
    return translated === key ? cat : translated;
}

function renderBackupProtectionBadges(run) {
    const localMask = (run.isProtectedLocalLastGood ? 1 : 0) | (run.isProtectedLocalLastFull ? 2 : 0);
    const remoteMask = (run.isProtectedRemoteLastGood ? 1 : 0) | (run.isProtectedRemoteLastFull ? 2 : 0);

    if (localMask === 0 && remoteMask === 0) {
        return run.isProtectedLastGood
            ? `<span class="admin-badge is-ok">${escapeHtml(t('admin.backups.lastGoodBadge'))}</span>`
            : '';
    }

    if (localMask === remoteMask) {
        const key = localMask === 3
            ? 'admin.backups.protectedBothGoodFull'
            : localMask === 2
                ? 'admin.backups.protectedBothFull'
                : 'admin.backups.protectedBothGood';
        return `<span class="admin-badge is-ok">${escapeHtml(t(key))}</span>`;
    }

    const badges = [];
    if (localMask > 0) {
        const lk = localMask === 3
            ? 'admin.backups.protectedLocalGoodFull'
            : localMask === 2
                ? 'admin.backups.protectedLocalFull'
                : 'admin.backups.protectedLocalGood';
        badges.push(`<span class="admin-badge is-ok">${escapeHtml(t(lk))}</span>`);
    }
    if (remoteMask > 0) {
        const rk = remoteMask === 3
            ? 'admin.backups.protectedRemoteGoodFull'
            : remoteMask === 2
                ? 'admin.backups.protectedRemoteFull'
                : 'admin.backups.protectedRemoteGood';
        badges.push(`<span class="admin-badge is-ok">${escapeHtml(t(rk))}</span>`);
    }
    return badges.join(' ');
}

function renderRetentionDryRunPanel(dryRun) {
    if (!dryRun) return '';
    const sum = dryRun.summary || {};
    const renderSide = (title, sideObj) => {
        const entries = [...(sideObj?.prune || []), ...(sideObj?.keep || [])];
        if (entries.length === 0) {
            return `<div style="margin-top:8px;"><div class="form-label">${escapeHtml(title)}</div><p class="field-hint" style="margin:4px 0 0;">${escapeHtml(t('admin.backups.retentionDryRunEmpty'))}</p></div>`;
        }
        return `
            <div style="margin-top:10px;">
                <div class="form-label" style="margin-bottom:6px;">${escapeHtml(title)}</div>
                <div class="admin-stack" style="gap:6px;">
                    ${entries.map((item) => `
                        <div class="admin-run-row" style="padding:8px 10px;">
                            <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                <span class="admin-badge ${item.action === 'keep' ? 'is-ok' : 'is-warning'}">${escapeHtml(item.action === 'keep' ? t('admin.backups.retentionDryRunKeep') : t('admin.backups.retentionDryRunPrune'))}</span>
                                <span class="meta-mono">${escapeHtml(item.backupUid)}</span>
                                <span class="domain-chip">${escapeHtml(formatBackupCategoryLabel(item))}</span>
                            </div>
                            <div class="field-hint">${escapeHtml((item.reasons || []).join(', '))}</div>
                        </div>
                    `).join('')}
                </div>
            </div>
        `;
    };

    return `
        <section class="admin-card" id="admin-retention-dry-run-card">
            <div class="admin-card-head" style="flex-wrap:wrap; gap:8px;">
                <h2 class="admin-card-title">${escapeHtml(t('admin.backups.retentionDryRunTitle'))}</h2>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <span class="domain-chip">${escapeHtml(t('admin.backups.retentionDryRunSummary', {
                        lk: sum.localKeepCount || 0,
                        lp: sum.localPruneCount || 0,
                        rk: sum.remoteKeepCount || 0,
                        rp: sum.remotePruneCount || 0,
                    }))}</span>
                    <button type="button" class="btn btn-secondary btn-sm" id="admin-retention-dry-run-close">${escapeHtml(t('common.close'))}</button>
                </div>
            </div>
            ${renderSide(t('admin.backups.retentionDryRunLocal'), dryRun.local)}
            ${renderSide(t('admin.backups.retentionDryRunRemote'), dryRun.remote)}
        </section>
    `;
}

function capitalize(str) {
    const s = String(str || '');
    return s.charAt(0).toUpperCase() + s.slice(1);
}
