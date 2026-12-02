/* Administration Console Workspace UI renderer for Lunvex Mail */

import { t } from '/assets/js/i18n.js';
import { escapeHtml, formatBytes, formatLocalDateTime, iconSvg } from '/assets/js/ui.js';

export const ADMIN_TABS = [
    { id: 'overview', icon: 'inbox' },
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

    container.innerHTML = `
        <div class="admin-container">
            <div class="admin-header">
                <div class="admin-header-left">
                    <button type="button" class="btn btn-secondary btn-sm" id="admin-back-btn">
                        ${iconSvg('arrow-left', 'icon-sm')}
                        <span>${escapeHtml(t('admin.backToInbox'))}</span>
                    </button>
                    <div>
                        <h1 class="admin-title">${escapeHtml(t('admin.title'))}</h1>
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

            <nav class="admin-tabs" role="tablist" aria-label="${escapeHtml(t('admin.title'))}">
                ${ADMIN_TABS.map(
                    (tab) => `
                    <button type="button"
                            class="admin-tab-btn ${tab.id === activeTab ? 'is-active' : ''}"
                            data-admin-tab="${tab.id}"
                            role="tab"
                            aria-selected="${tab.id === activeTab ? 'true' : 'false'}">
                        ${iconSvg(tab.icon, 'icon-sm')}
                        <span>${escapeHtml(t('admin.tabs.' + tab.id))}</span>
                    </button>
                `
                ).join('')}
            </nav>

            ${data.error ? `<div class="reader-notice is-warning" role="alert">${iconSvg('shield-alert', 'icon-sm')}<span>${escapeHtml(data.error)}</span></div>` : ''}

            <div class="admin-body" id="admin-tab-content">
                ${data.loading && !data.policy && !data.overview
                    ? `<div class="empty-state"><p class="empty-state-title">${escapeHtml(t('common.loading'))}</p></div>`
                    : renderActiveAdminTab(activeTab, state)}
            </div>
        </div>
    `;
}

function renderActiveAdminTab(tab, state) {
    switch (tab) {
        case 'overview':
            return renderOverviewTab(state);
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
        default:
            return renderPendingTab(tab);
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

    return `
        <div class="admin-grid">
            <section class="admin-card">
                <div class="admin-card-head">
                    <h2 class="admin-card-title">${escapeHtml(t('admin.overview.addressesTitle'))}</h2>
                    <span class="domain-chip">${escapeHtml(state.primaryDomain)}</span>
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
                </div>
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
                            <input type="number" id="admin-bk-daily-hour" class="text-input" min="0" max="23" value="${Number(pol.dailyHour ?? 3)}" required>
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
                            <input type="number" id="admin-bk-weekly-day" class="text-input" min="0" max="6" value="${Number(pol.weeklyDay ?? 0)}" required>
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
                    <label class="admin-checkbox-row">
                        <input type="checkbox" id="admin-bk-verify-upload" ${pol.verifyAfterUpload ? 'checked' : ''}>
                        <span>${escapeHtml(t('admin.backups.verifyAfterUpload'))}</span>
                    </label>
                    <div class="admin-form-actions">
                        <button type="submit" class="btn btn-primary">${escapeHtml(t('admin.backups.saveBtn'))}</button>
                    </div>
                </form>
            </section>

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
                                               <span class="domain-chip">${escapeHtml(run.mode)}</span>
                                               <span class="domain-chip">${escapeHtml(run.triggerType)}</span>
                                               ${run.isProtectedLastGood ? `<span class="admin-badge is-ok">${escapeHtml(t('admin.backups.lastGoodBadge'))}</span>` : ''}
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

    const rspamdClass = rspamd.status === 'connected' ? 'is-ok' : rspamd.status === 'not_configured' ? 'is-warning' : 'is-danger';

    return `
        <div class="admin-stack">
            <div class="admin-grid">
                <section class="admin-card">
                    <div class="admin-card-head">
                        <h2 class="admin-card-title">${escapeHtml(t('admin.antispam.statusTitle'))}</h2>
                        <span class="admin-badge ${rspamdClass}">${escapeHtml(rspamd.status || 'not_configured')}</span>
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
                                        <span>${escapeHtml(p)}</span>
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

function renderPendingTab(tab) {
    return `
        <section class="admin-card">
            <div class="admin-card-head">
                <h2 class="admin-card-title">${escapeHtml(t('admin.tabs.' + tab))}</h2>
                <span class="domain-chip">${escapeHtml(t('admin.pendingStageTitle'))}</span>
            </div>
            <p class="field-hint" style="margin:0;">${escapeHtml(t('admin.pendingStageDesc'))}</p>
        </section>
    `;
}

function capitalize(str) {
    const s = String(str || '');
    return s.charAt(0).toUpperCase() + s.slice(1);
}
