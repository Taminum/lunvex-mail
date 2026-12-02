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
        case 'mail':
            return renderMailPolicyTab(state);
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
