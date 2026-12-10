/* Administration Users & Domains panels and accessible modal dialogs */

import { t } from '/assets/js/i18n.js';
import { escapeHtml, formatBytes, formatLocalDateTime, iconSvg } from '/assets/js/ui.js';

function userStatusBadge(status) {
    return status === 'active'
        ? `<span class="admin-badge is-ok">${escapeHtml(t('admin.users.statusActive'))}</span>`
        : `<span class="admin-badge is-danger">${escapeHtml(t('admin.users.statusPaused'))}</span>`;
}

function domainStatusBadge(status) {
    switch (status) {
        case 'active':
            return `<span class="admin-badge is-ok">${escapeHtml(t('admin.domains.statusActive'))}</span>`;
        case 'pending_dns':
            return `<span class="admin-badge is-warning">${escapeHtml(t('admin.domains.statusPendingDns'))}</span>`;
        case 'archived':
            return `<span class="admin-badge is-muted">${escapeHtml(t('admin.domains.statusArchived'))}</span>`;
        default:
            return `<span class="admin-badge is-danger">${escapeHtml(t('admin.domains.statusPaused'))}</span>`;
    }
}

function dnsStatusBadge(status) {
    switch (status) {
        case 'ok':
            return `<span class="admin-badge is-ok">${escapeHtml(t('admin.domains.dnsStatusOk'))}</span>`;
        case 'warning':
            return `<span class="admin-badge is-warning">${escapeHtml(t('admin.domains.dnsStatusWarning'))}</span>`;
        case 'error':
            return `<span class="admin-badge is-danger">${escapeHtml(t('admin.domains.dnsStatusError'))}</span>`;
        default:
            return `<span class="admin-badge is-muted">${escapeHtml(t('admin.domains.dnsStatusUnchecked'))}</span>`;
    }
}

export function renderUsersTab(state) {
    const usersPayload = state.adminData?.users;
    if (!usersPayload) {
        return `<div class="empty-state"><p class="empty-state-title">${escapeHtml(t('common.loading'))}</p></div>`;
    }

    const users = Array.isArray(usersPayload.users) ? usersPayload.users : [];
    const filter = state.adminData?.usersFilter || { q: '', status: 'all', role: 'all' };
    const q = (filter.q || '').trim().toLowerCase();

    const filtered = users.filter((u) => {
        if (filter.status !== 'all' && u.status !== filter.status) return false;
        if (filter.role !== 'all' && u.role !== filter.role) return false;
        if (q) {
            const domText = (u.domains || []).map((d) => d.domain).join(' ').toLowerCase();
            if (!String(u.username || '').toLowerCase().includes(q) && !domText.includes(q)) return false;
        }
        return true;
    });

    const activeOwnersCount = users.filter((u) => u.role === 'owner' && u.status === 'active').length;

    return `
        <div class="admin-stack">
            <section class="admin-card">
                <div class="admin-card-head">
                    <div>
                        <h2 class="admin-card-title">${escapeHtml(t('admin.users.title'))}</h2>
                        <p class="field-hint" style="margin:4px 0 0;">${escapeHtml(t('admin.users.subtitle'))}</p>
                    </div>
                    <button type="button" class="btn btn-primary btn-sm" id="admin-user-create-btn">
                        ${iconSvg('plus', 'icon-sm')}
                        <span>${escapeHtml(t('admin.users.newBtn'))}</span>
                    </button>
                </div>

                <search>
                    <div class="admin-table-filters">
                        <input type="search" id="admin-users-search" class="text-input" value="${escapeHtml(filter.q || '')}" placeholder="${escapeHtml(t('admin.users.searchPlaceholder'))}" aria-label="${escapeHtml(t('admin.users.searchPlaceholder'))}">
                        <select id="admin-users-role-filter" class="select-input" aria-label="${escapeHtml(t('admin.users.allRoles'))}">
                            <option value="all" ${filter.role === 'all' ? 'selected' : ''}>${escapeHtml(t('admin.users.allRoles'))}</option>
                            <option value="owner" ${filter.role === 'owner' ? 'selected' : ''}>${escapeHtml(t('admin.users.roleOwner'))}</option>
                            <option value="user" ${filter.role === 'user' ? 'selected' : ''}>${escapeHtml(t('admin.users.roleUser'))}</option>
                        </select>
                        <select id="admin-users-status-filter" class="select-input" aria-label="${escapeHtml(t('admin.users.allStatuses'))}">
                            <option value="all" ${filter.status === 'all' ? 'selected' : ''}>${escapeHtml(t('admin.users.allStatuses'))}</option>
                            <option value="active" ${filter.status === 'active' ? 'selected' : ''}>${escapeHtml(t('admin.users.statusActive'))}</option>
                            <option value="paused" ${filter.status === 'paused' ? 'selected' : ''}>${escapeHtml(t('admin.users.statusPaused'))}</option>
                        </select>
                    </div>
                </search>

                ${
                    filtered.length === 0
                        ? `<p class="field-hint" style="margin:12px 0 0;">${escapeHtml(t('admin.users.noMatching'))}</p>`
                        : `<div tabindex="0" role="region" aria-labelledby="adminUsersTableCap" class="admin-table-wrapper">
                            <table class="admin-table admin-users-table" style="--label-1:'${escapeHtml(t('admin.users.colUser'))}';--label-2:'${escapeHtml(t('admin.users.colRoleStatus'))}';--label-3:'${escapeHtml(t('admin.users.colDomains'))}';--label-4:'${escapeHtml(t('admin.users.colAddresses'))}';--label-5:'${escapeHtml(t('admin.users.colQuota'))}';--label-6:'${escapeHtml(t('admin.users.colLastLogin'))}';--label-7:'${escapeHtml(t('admin.users.colActions'))}';">
                                <caption id="adminUsersTableCap" class="sr-only">${escapeHtml(t('admin.users.title'))}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">${escapeHtml(t('admin.users.colUser'))}</th>
                                        <th scope="col">${escapeHtml(t('admin.users.colRoleStatus'))}</th>
                                        <th scope="col">${escapeHtml(t('admin.users.colDomains'))}</th>
                                        <th scope="col">${escapeHtml(t('admin.users.colAddresses'))}</th>
                                        <th scope="col">${escapeHtml(t('admin.users.colQuota'))}</th>
                                        <th scope="col">${escapeHtml(t('admin.users.colLastLogin'))}</th>
                                        <th scope="col">${escapeHtml(t('admin.users.colActions'))}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    ${filtered
                                        .map((u) => {
                                            const isOwner = u.role === 'owner';
                                            const isSelf = Number(u.id) === Number(state.ownerId);
                                            const lockPause = isOwner && (isSelf || (u.status === 'active' && activeOwnersCount <= 1));
                                            const effMax = Number(u.effectiveMaxActiveAddresses || 0);
                                            const addrText = `${Number(u.activeAddressesCount || 0)} / ${effMax > 0 ? effMax : t('settings.unlimited')}`;
                                            const effQuota = Number(u.effectiveQuotaBytes || 0);
                                            const quotaText = `${formatBytes(u.usedBytes || 0)} / ${effQuota > 0 ? formatBytes(effQuota) : t('admin.users.unlimitedLabel')}${u.quotaBytes === null ? ` (${t('admin.users.defaultSuffix')})` : ''}`;
                                            const domBadges = isOwner
                                                ? `<span class="domain-chip">${escapeHtml(t('admin.users.allActiveImplicit'))}</span>`
                                                : (u.domains || []).length > 0
                                                    ? (u.domains || []).map((d) => `<span class="domain-chip">${escapeHtml(d.domain)}</span>`).join(' ')
                                                    : `<span class="muted small">${escapeHtml(t('admin.users.noneAssigned'))}</span>`;
                                            const toggleNextStatus = u.status === 'active' ? 'paused' : 'active';
                                            return `
                                                <tr>
                                                    <th scope="row" class="mono">
                                                        <span>${escapeHtml(u.username)}</span>
                                                    </th>
                                                    <td>
                                                        <div class="admin-cell-badges">
                                                            <span class="domain-chip">${escapeHtml(isOwner ? t('admin.users.roleOwner') : t('admin.users.roleUser'))}</span>
                                                            ${userStatusBadge(u.status)}
                                                        </div>
                                                    </td>
                                                    <td><div class="admin-chip-wrap">${domBadges}</div></td>
                                                    <td class="mono small">${escapeHtml(addrText)}</td>
                                                    <td class="mono small">${escapeHtml(quotaText)}</td>
                                                    <td class="small">${u.lastLoginAtUtc ? escapeHtml(formatLocalDateTime(u.lastLoginAtUtc)) : `<span class="muted">${escapeHtml(t('admin.users.neverLoggedIn'))}</span>`}</td>
                                                    <td>
                                                        <div class="admin-row-actions">
                                                            <button type="button" class="btn btn-secondary btn-sm" data-admin-user-edit="${u.id}">${escapeHtml(t('admin.users.editBtn'))}</button>
                                                            <button type="button" class="btn btn-secondary btn-sm" data-admin-user-resetpw="${u.id}">${escapeHtml(t('admin.users.resetPwBtn'))}</button>
                                                            <button type="button" class="btn btn-secondary btn-sm" data-admin-user-revoke="${u.id}">${escapeHtml(t('admin.users.revokeBtn'))}</button>
                                                            ${
                                                                !lockPause
                                                                    ? `<button type="button" class="btn ${u.status === 'active' ? 'btn-danger' : 'btn-secondary'} btn-sm" data-admin-user-toggle-status="${u.id}" data-next-status="${toggleNextStatus}">${escapeHtml(t(u.status === 'active' ? 'admin.users.pauseBtn' : 'admin.users.resumeBtn'))}</button>`
                                                                    : ''
                                                            }
                                                        </div>
                                                    </td>
                                                </tr>
                                            `;
                                        })
                                        .join('')}
                                </tbody>
                            </table>
                           </div>`
                }
            </section>
        </div>
    `;
}

export function renderDomainsTab(state) {
    const domainsPayload = state.adminData?.domains;
    if (!domainsPayload) {
        return `<div class="empty-state"><p class="empty-state-title">${escapeHtml(t('common.loading'))}</p></div>`;
    }

    const domains = Array.isArray(domainsPayload.domains) ? domainsPayload.domains : [];
    const filter = state.adminData?.domainsFilter || { q: '', status: 'all' };
    const q = (filter.q || '').trim().toLowerCase();

    const filtered = domains.filter((d) => {
        if (filter.status !== 'all' && d.status !== filter.status) return false;
        if (q) {
            const hay = `${d.domain || ''} ${d.unicodeDomain || ''} ${d.displayName || ''}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });

    const mailHost = domainsPayload.mailHost || 'mail.example.test';
    const ipv6Mode = domainsPayload.ipv6Enabled ? t('admin.domains.ipv6ModeEnabled') : t('admin.domains.ipv6ModeDisabled');

    return `
        <div class="admin-stack">
            <section class="admin-card">
                <div class="admin-card-head">
                    <div>
                        <h2 class="admin-card-title">${escapeHtml(t('admin.domains.title'))}</h2>
                        <p class="field-hint" style="margin:4px 0 0;">${escapeHtml(t('admin.domains.subtitle'))}</p>
                    </div>
                    <button type="button" class="btn btn-primary btn-sm" id="admin-domain-create-btn">
                        ${iconSvg('plus', 'icon-sm')}
                        <span>${escapeHtml(t('admin.domains.addBtn'))}</span>
                    </button>
                </div>

                <div class="reader-notice" style="margin-bottom:14px;">
                    ${iconSvg('server', 'icon-sm')}
                    <span class="mono small">${escapeHtml(t('admin.domains.mailHostBanner', { host: mailHost, ipv6Mode }))}</span>
                </div>

                <search>
                    <div class="admin-table-filters">
                        <input type="search" id="admin-domains-search" class="text-input" value="${escapeHtml(filter.q || '')}" placeholder="${escapeHtml(t('admin.domains.searchPlaceholder'))}" aria-label="${escapeHtml(t('admin.domains.searchPlaceholder'))}">
                        <select id="admin-domains-status-filter" class="select-input" aria-label="${escapeHtml(t('admin.domains.allStatuses'))}">
                            <option value="all" ${filter.status === 'all' ? 'selected' : ''}>${escapeHtml(t('admin.domains.allStatuses'))}</option>
                            <option value="active" ${filter.status === 'active' ? 'selected' : ''}>${escapeHtml(t('admin.domains.statusActive'))}</option>
                            <option value="pending_dns" ${filter.status === 'pending_dns' ? 'selected' : ''}>${escapeHtml(t('admin.domains.statusPendingDns'))}</option>
                            <option value="paused" ${filter.status === 'paused' ? 'selected' : ''}>${escapeHtml(t('admin.domains.statusPaused'))}</option>
                            <option value="archived" ${filter.status === 'archived' ? 'selected' : ''}>${escapeHtml(t('admin.domains.statusArchived'))}</option>
                        </select>
                    </div>
                </search>

                ${
                    filtered.length === 0
                        ? `<p class="field-hint" style="margin:12px 0 0;">${escapeHtml(t('admin.users.noMatching'))}</p>`
                        : `<div tabindex="0" role="region" aria-labelledby="adminDomainsTableCap" class="admin-table-wrapper">
                            <table class="admin-table admin-domains-table" style="--label-1:'${escapeHtml(t('admin.domains.colDomain'))}';--label-2:'${escapeHtml(t('admin.domains.colStatus'))}';--label-3:'${escapeHtml(t('admin.domains.colUsers'))}';--label-4:'${escapeHtml(t('admin.domains.colUsage'))}';--label-5:'${escapeHtml(t('admin.domains.colDns'))}';--label-6:'${escapeHtml(t('admin.domains.colActions'))}';">
                                <caption id="adminDomainsTableCap" class="sr-only">${escapeHtml(t('admin.domains.title'))}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">${escapeHtml(t('admin.domains.colDomain'))}</th>
                                        <th scope="col">${escapeHtml(t('admin.domains.colStatus'))}</th>
                                        <th scope="col">${escapeHtml(t('admin.domains.colUsers'))}</th>
                                        <th scope="col">${escapeHtml(t('admin.domains.colUsage'))}</th>
                                        <th scope="col">${escapeHtml(t('admin.domains.colDns'))}</th>
                                        <th scope="col">${escapeHtml(t('admin.domains.colActions'))}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    ${filtered
                                        .map((d) => {
                                            const idnSub = d.unicodeDomain ? ` <span class="muted small">(${escapeHtml(d.unicodeDomain)})</span>` : '';
                                            const disp = d.displayName ? `<div class="muted small">${escapeHtml(d.displayName)}</div>` : '';
                                            const regularAllowed = (d.allowedUsers || []).filter((u) => u.role !== 'owner');
                                            const usersSummary = regularAllowed.length > 0
                                                ? `${escapeHtml(t('admin.domains.usersCountLabel', { count: regularAllowed.length }))}: <span class="mono small">${escapeHtml(regularAllowed.map((u) => u.username).join(', '))}</span>`
                                                : escapeHtml(t('admin.domains.ownerOnlyLabel'));
                                            const mailLast = d.lastReceivedAtUtc
                                                ? escapeHtml(t('admin.domains.lastMailAt', { time: formatLocalDateTime(d.lastReceivedAtUtc) }))
                                                : escapeHtml(t('admin.domains.noMailYet'));
                                            const dnsCheckedLabel = d.dnsLastCheckedAtUtc
                                                ? formatLocalDateTime(d.dnsLastCheckedAtUtc)
                                                : t('admin.domains.dnsNeverChecked');
                                            return `
                                                <tr>
                                                    <th scope="row">
                                                        <div class="mono">${escapeHtml(d.domain)}${idnSub}</div>
                                                        ${disp}
                                                    </th>
                                                    <td>
                                                        <div class="admin-cell-badges">
                                                            ${domainStatusBadge(d.status)}
                                                            ${d.isPrimary ? `<span class="domain-chip">${escapeHtml(t('admin.domains.badgePrimary'))}</span>` : ''}
                                                            ${d.isDefault ? `<span class="admin-badge is-ok">${escapeHtml(t('admin.domains.badgeDefault'))}</span>` : ''}
                                                        </div>
                                                    </td>
                                                    <td class="small">${usersSummary}</td>
                                                    <td class="small">
                                                        <div class="mono">${Number(d.addressesCount || 0)} addr · ${Number(d.messagesCount || 0)} msg</div>
                                                        <div class="muted">${mailLast}</div>
                                                    </td>
                                                    <td class="small">
                                                        <div>${dnsStatusBadge(d.dnsLastStatus)}</div>
                                                        <div class="muted" style="margin-top:4px;">${escapeHtml(dnsCheckedLabel)}</div>
                                                    </td>
                                                    <td>
                                                        <div class="admin-row-actions">
                                                            <button type="button" class="btn btn-secondary btn-sm" data-admin-domain-dns="${d.id}">${escapeHtml(t('admin.domains.btnDnsSetup'))}</button>
                                                            <button type="button" class="btn btn-secondary btn-sm" data-admin-domain-edit="${d.id}">${escapeHtml(t('admin.domains.btnEdit'))}</button>
                                                            ${
                                                                d.status === 'pending_dns'
                                                                    ? `<button type="button" class="btn btn-primary btn-sm" data-admin-domain-action="${d.id}" data-domain-action="activate">${escapeHtml(t('admin.domains.btnActivate'))}</button>`
                                                                    : d.status === 'active'
                                                                        ? `${!d.isDefault ? `<button type="button" class="btn btn-secondary btn-sm" data-admin-domain-default="${d.id}">${escapeHtml(t('admin.domains.btnSetDefault'))}</button>` : ''}
                                                                           <button type="button" class="btn btn-secondary btn-sm" data-admin-domain-action="${d.id}" data-domain-action="pause">${escapeHtml(t('admin.domains.btnPause'))}</button>`
                                                                        : `<button type="button" class="btn btn-primary btn-sm" data-admin-domain-action="${d.id}" data-domain-action="resume">${escapeHtml(t('admin.domains.btnResume'))}</button>`
                                                            }
                                                            ${
                                                                d.status !== 'archived' || Number(d.addressesCount || 0) === 0
                                                                    ? `<button type="button" class="btn btn-danger btn-sm" data-admin-domain-deps="${d.id}">${escapeHtml(t('admin.domains.btnArchiveDelete'))}</button>`
                                                                    : ''
                                                            }
                                                        </div>
                                                    </td>
                                                </tr>
                                            `;
                                        })
                                        .join('')}
                                </tbody>
                            </table>
                           </div>`
                }
            </section>
        </div>
    `;
}

export function renderUserModalHtml(user, domainsPayload, systemPolicy) {
    const isEdit = Boolean(user);
    const allDomains = Array.isArray(domainsPayload?.domains) ? domainsPayload.domains : [];
    const selectableDomains = allDomains.filter((d) => d.status !== 'archived');
    const assignedIds = new Set((user?.domains || []).map((d) => Number(d.id)));
    const roleVal = user?.role || 'user';
    const statusVal = user?.status || 'active';
    const quotaMiB = user && user.quotaBytes !== null && user.quotaBytes !== undefined ? Math.round(Number(user.quotaBytes) / (1024 * 1024)) : '';
    const maxAddrVal = user && user.maxActiveAddresses !== null && user.maxActiveAddresses !== undefined ? String(user.maxActiveAddresses) : '';
    const defUserQuotaBytes = Number(systemPolicy?.storage?.defaultUserQuotaBytes || 0);
    const defGlobalMaxAddr = Number(systemPolicy?.mail?.maxActiveAddresses || 0);
    const hintQuota = defUserQuotaBytes > 0
        ? t('admin.users.quotaHintWithDefault', { size: formatBytes(defUserQuotaBytes) })
        : t('admin.users.quotaHintUnlimited');
    const hintAddr = defGlobalMaxAddr > 0
        ? t('admin.users.maxAddrHintWithDefault', { count: defGlobalMaxAddr })
        : t('admin.users.maxAddrHintUnlimited');

    return `
        <form id="userModalForm" class="admin-form" novalidate data-edit-user-id="${isEdit ? Number(user.id) : ''}">
            <div class="form-field">
                <label class="form-label" for="userFormUsername">${escapeHtml(t('admin.users.usernameLabel'))}</label>
                <span id="userFormNameHint" class="field-hint">${escapeHtml(t('admin.users.usernameHint'))}</span>
                <input type="text"
                       id="userFormUsername"
                       name="username"
                       class="text-input mono"
                       value="${escapeHtml(user?.username || '')}"
                       ${isEdit ? 'readonly' : 'required'}
                       minlength="3"
                       maxlength="64"
                       pattern="[a-zA-Z0-9](?:[a-zA-Z0-9._\\-]{1,62}[a-zA-Z0-9])?"
                       autocomplete="off"
                       aria-describedby="userFormNameHint"
                       data-error="userFormUsernameError">
                <div id="userFormUsernameError" class="field-error-msg">${escapeHtml(t('admin.users.usernameInvalid'))}</div>
            </div>

            ${
                !isEdit
                    ? `<div class="form-field">
                        <label class="form-label" for="userFormPassword">${escapeHtml(t('admin.users.passwordLabel'))}</label>
                        <span id="userFormPwHint" class="field-hint">${escapeHtml(t('admin.users.passwordHint'))}</span>
                        <input type="password"
                               id="userFormPassword"
                               name="password"
                               class="text-input"
                               required
                               minlength="10"
                               autocomplete="new-password"
                               aria-describedby="userFormPwHint"
                               data-error="userFormPwError">
                        <div id="userFormPwError" class="field-error-msg">${escapeHtml(t('admin.users.passwordInvalid'))}</div>
                    </div>`
                    : ''
            }

            <div class="admin-form-row">
                <div class="form-field">
                    <label class="form-label" for="userFormRole">${escapeHtml(t('admin.users.roleLabel'))}</label>
                    <select id="userFormRole" name="role" class="select-input">
                        <option value="user" ${roleVal === 'user' ? 'selected' : ''}>${escapeHtml(t('admin.users.roleUser'))}</option>
                        <option value="owner" ${roleVal === 'owner' ? 'selected' : ''}>${escapeHtml(t('admin.users.roleOwner'))}</option>
                    </select>
                </div>
                <div class="form-field">
                    <label class="form-label" for="userFormStatus">${escapeHtml(t('admin.users.statusLabel'))}</label>
                    <select id="userFormStatus" name="status" class="select-input">
                        <option value="active" ${statusVal === 'active' ? 'selected' : ''}>${escapeHtml(t('admin.users.statusActive'))}</option>
                        <option value="paused" ${statusVal === 'paused' ? 'selected' : ''}>${escapeHtml(t('admin.users.statusPaused'))}</option>
                    </select>
                </div>
            </div>

            <div class="admin-form-row">
                <div class="form-field">
                    <label class="form-label" for="userFormQuotaMib">${escapeHtml(t('admin.users.quotaMibLabel'))}</label>
                    <span id="userFormQuotaHint" class="field-hint">${escapeHtml(hintQuota)}</span>
                    <input type="number"
                           id="userFormQuotaMib"
                           name="quotaMib"
                           class="text-input"
                           min="0"
                           step="1"
                           value="${escapeHtml(quotaMiB)}"
                           placeholder="${escapeHtml(t('admin.users.inheritPlaceholder'))}"
                           aria-describedby="userFormQuotaHint">
                </div>
                <div class="form-field">
                    <label class="form-label" for="userFormMaxAddresses">${escapeHtml(t('admin.users.maxAddrLabel'))}</label>
                    <span id="userFormAddrHint" class="field-hint">${escapeHtml(hintAddr)}</span>
                    <input type="number"
                           id="userFormMaxAddresses"
                           name="maxActiveAddresses"
                           class="text-input"
                           min="0"
                           step="1"
                           value="${escapeHtml(maxAddrVal)}"
                           placeholder="${escapeHtml(t('admin.users.inheritPlaceholder'))}"
                           aria-describedby="userFormAddrHint">
                </div>
            </div>

            <div class="form-field" id="userFormDomainsGroup">
                <span class="form-label">${escapeHtml(t('admin.users.allowedDomainsLabel'))}</span>
                <p class="field-hint" id="userFormOwnerDomainsNote" ${roleVal === 'owner' ? '' : 'hidden'}>${escapeHtml(t('admin.users.ownerDomainsNote'))}</p>
                <div class="admin-checkbox-grid" id="userFormDomainChecks" ${roleVal === 'owner' ? 'hidden' : ''}>
                    ${
                        selectableDomains.length > 0
                            ? selectableDomains
                                  .map(
                                      (d) => `
                                <label class="admin-checkbox-row">
                                    <input type="checkbox" name="domainIds" value="${d.id}" ${assignedIds.has(Number(d.id)) ? 'checked' : ''}>
                                    <span class="mono small">${escapeHtml(d.domain)}${d.unicodeDomain ? ` (${escapeHtml(d.unicodeDomain)})` : ''}</span>
                                </label>
                            `
                                  )
                                  .join('')
                            : `<span class="muted small">${escapeHtml(t('admin.users.noSelectableDomains'))}</span>`
                    }
                </div>
            </div>

            <div class="auth-error" id="userModalError" hidden role="alert"></div>
            <div class="dialog-actions">
                <button type="button" class="outline" data-close-dialog="userModalDialog">${escapeHtml(t('common.cancel'))}</button>
                <button type="submit" class="primary" id="userModalSubmitBtn">${escapeHtml(isEdit ? t('common.save') : t('admin.users.createSubmit'))}</button>
            </div>
        </form>
    `;
}

export function renderUserSecurityModalHtml(user, integrations = null, activeTab = 'password') {
    const tab = ['password', 'sessions', 'integrations'].includes(activeTab) ? activeTab : 'password';
    const devCount = Number(integrations?.activeDevicesCount ?? 0);
    const patCount = Number(integrations?.activeTokensCount ?? 0);

    let panelHtml = '';
    if (tab === 'password') {
        panelHtml = `
            <section class="security-action-section" role="tabpanel" id="userSecPanelPassword" aria-labelledby="userSecTabPassword">
                <p class="field-hint" style="margin:0;">${escapeHtml(t('admin.users.resetPwNotice'))}</p>
                <form id="userResetPwForm" class="admin-form" novalidate data-user-id="${Number(user.id)}">
                    <div class="form-field">
                        <label class="form-label" for="userResetPwInput">${escapeHtml(t('admin.users.newPasswordLabel'))}</label>
                        <span id="userResetPwHint" class="field-hint">${escapeHtml(t('admin.users.passwordHint'))}</span>
                        <input type="password"
                               id="userResetPwInput"
                               class="text-input"
                               required
                               minlength="10"
                               autocomplete="new-password"
                               aria-describedby="userResetPwHint"
                               data-error="userResetPwError">
                        <div id="userResetPwError" class="field-error-msg">${escapeHtml(t('admin.users.passwordInvalid'))}</div>
                    </div>
                    <div class="form-field">
                        <label class="form-label" for="userResetPwOwnerPw">${escapeHtml(t('admin.users.ownerConfirmLabel'))}</label>
                        <input type="password"
                               id="userResetPwOwnerPw"
                               class="text-input"
                               autocomplete="current-password"
                               placeholder="••••••••">
                    </div>
                    <div class="auth-error" id="userResetPwFormError" hidden role="alert"></div>
                    <div class="admin-form-actions">
                        <button type="submit" class="primary">${escapeHtml(t('admin.users.resetPwSubmit'))}</button>
                    </div>
                </form>
            </section>
        `;
    } else if (tab === 'sessions') {
        panelHtml = `
            <section class="security-action-section" role="tabpanel" id="userSecPanelSessions" aria-labelledby="userSecTabSessions">
                <p class="field-hint" style="margin:0;">${escapeHtml(t('admin.users.sessionsRevokeConsequence'))}</p>
                <form id="userRevokeSessionsForm" class="admin-form" novalidate data-user-id="${Number(user.id)}">
                    <div class="form-field">
                        <label class="form-label" for="userRevokeSessionsOwnerPw">${escapeHtml(t('admin.users.ownerConfirmLabel'))}</label>
                        <input type="password"
                               id="userRevokeSessionsOwnerPw"
                               class="text-input"
                               autocomplete="current-password"
                               placeholder="••••••••">
                    </div>
                    <div class="auth-error" id="userRevokeSessionsError" hidden role="alert"></div>
                    <div class="admin-form-actions">
                        <button type="submit" class="btn btn-secondary" id="userSecurityRevokeBtn">${escapeHtml(t('admin.users.revokeSessionsNow'))}</button>
                    </div>
                </form>
            </section>
        `;
    } else {
        panelHtml = `
            <section class="security-action-section" role="tabpanel" id="userSecPanelIntegrations" aria-labelledby="userSecTabIntegrations">
                <div class="admin-kv-row">
                    <span>${escapeHtml(t('admin.users.integrationsTitle'))}</span>
                    <span class="small muted" id="userSecurityIntegrationsSummary">${escapeHtml(t('admin.users.integrationsSummary', { devices: devCount, tokens: patCount }))}</span>
                </div>
                <p class="field-hint" style="margin:0;">${escapeHtml(t('admin.users.integrationsRevokeConsequence'))}</p>
                <form id="userRevokeIntegrationsForm" class="admin-form" novalidate data-user-id="${Number(user.id)}">
                    <div class="form-field">
                        <label class="form-label" for="userRevokeIntegrationsOwnerPw">${escapeHtml(t('admin.users.ownerConfirmLabel'))}</label>
                        <input type="password"
                               id="userRevokeIntegrationsOwnerPw"
                               class="text-input"
                               autocomplete="current-password"
                               placeholder="••••••••">
                    </div>
                    <div class="auth-error" id="userRevokeIntegrationsError" hidden role="alert"></div>
                    <div class="admin-form-actions">
                        <button type="submit" class="btn btn-secondary" id="userSecurityRevokeIntegrationsBtn">${escapeHtml(t('admin.users.revokeIntegrationsBtn'))}</button>
                    </div>
                </form>
            </section>
        `;
    }

    return `
        <div class="dialog-sticky-meta">
            <div class="admin-kv-row">
                <span>${escapeHtml(t('admin.users.colUser'))}</span>
                <strong class="mono">${escapeHtml(user.username)}</strong>
            </div>
            <div class="security-tabs" role="tablist" aria-label="${escapeHtml(t('admin.users.securityTitle'))}">
                <button type="button"
                        role="tab"
                        id="userSecTabPassword"
                        aria-controls="userSecPanelPassword"
                        aria-selected="${tab === 'password' ? 'true' : 'false'}"
                        class="security-tab-btn ${tab === 'password' ? 'is-active' : ''}"
                        data-user-security-tab="password">${escapeHtml(t('admin.users.securityTabs.password'))}</button>
                <button type="button"
                        role="tab"
                        id="userSecTabSessions"
                        aria-controls="userSecPanelSessions"
                        aria-selected="${tab === 'sessions' ? 'true' : 'false'}"
                        class="security-tab-btn ${tab === 'sessions' ? 'is-active' : ''}"
                        data-user-security-tab="sessions">${escapeHtml(t('admin.users.securityTabs.sessions'))}</button>
                <button type="button"
                        role="tab"
                        id="userSecTabIntegrations"
                        aria-controls="userSecPanelIntegrations"
                        aria-selected="${tab === 'integrations' ? 'true' : 'false'}"
                        class="security-tab-btn ${tab === 'integrations' ? 'is-active' : ''}"
                        data-user-security-tab="integrations">${escapeHtml(t('admin.users.securityTabs.integrations'))}</button>
            </div>
        </div>
        <div class="dialog-scroll-body">
            ${panelHtml}
        </div>
        <div class="dialog-footer">
            <button type="button" class="outline" data-close-dialog="userSecurityDialog">${escapeHtml(t('common.close'))}</button>
        </div>
    `;
}

export function renderDomainFormModalHtml(domain, usersPayload) {
    const isEdit = Boolean(domain);
    const regularUsers = (Array.isArray(usersPayload?.users) ? usersPayload.users : []).filter((u) => u.role !== 'owner');
    const assignedUserIds = new Set((domain?.allowedUsers || []).map((u) => Number(u.id)));
    const statusVal = domain?.status || 'pending_dns';

    return `
        <form id="domainForm" class="admin-form" novalidate data-edit-domain-id="${isEdit ? Number(domain.id) : ''}">
            <div class="form-field">
                <label class="form-label" for="domainFormName">${escapeHtml(t('admin.domains.domainLabel'))}</label>
                <span id="domainFormNameHint" class="field-hint">${escapeHtml(t('admin.domains.domainHint'))}</span>
                <input type="text"
                       id="domainFormName"
                       class="text-input mono"
                       value="${escapeHtml(domain?.domain || '')}"
                       ${isEdit ? 'readonly' : 'required'}
                       maxlength="253"
                       placeholder="mail.company.tld"
                       autocomplete="off"
                       aria-describedby="domainFormNameHint"
                       data-error="domainFormNameError">
                <div id="domainFormNameError" class="field-error-msg">${escapeHtml(t('admin.domains.domainInvalid'))}</div>
            </div>

            <div class="admin-form-row">
                <div class="form-field">
                    <label class="form-label" for="domainFormDisplayName">${escapeHtml(t('admin.domains.displayNameLabel'))}</label>
                    <input type="text" id="domainFormDisplayName" class="text-input" value="${escapeHtml(domain?.displayName || '')}" maxlength="120" placeholder="${escapeHtml(t('admin.domains.displayNamePlaceholder'))}">
                </div>
                <div class="form-field">
                    <label class="form-label" for="domainFormStatus">${escapeHtml(t('admin.domains.statusLabel'))}</label>
                    <select id="domainFormStatus" class="select-input">
                        <option value="pending_dns" ${statusVal === 'pending_dns' ? 'selected' : ''}>${escapeHtml(t('admin.domains.statusPendingDns'))}</option>
                        <option value="active" ${statusVal === 'active' ? 'selected' : ''}>${escapeHtml(t('admin.domains.statusActive'))}</option>
                        <option value="paused" ${statusVal === 'paused' ? 'selected' : ''}>${escapeHtml(t('admin.domains.statusPaused'))}</option>
                    </select>
                </div>
            </div>

            <label class="admin-checkbox-row">
                <input type="checkbox" id="domainFormDefault" ${domain?.isDefault ? 'checked' : ''}>
                <span>${escapeHtml(t('admin.domains.setAsDefaultLabel'))}</span>
            </label>

            <div class="form-field">
                <span class="form-label">${escapeHtml(t('admin.domains.allowedUsersLabel'))}</span>
                <span class="field-hint">${escapeHtml(t('admin.domains.allowedUsersHint'))}</span>
                <div class="admin-checkbox-grid">
                    ${
                        regularUsers.length > 0
                            ? regularUsers
                                  .map(
                                      (u) => `
                                <label class="admin-checkbox-row">
                                    <input type="checkbox" name="allowedUserIds" value="${u.id}" ${assignedUserIds.has(Number(u.id)) ? 'checked' : ''}>
                                    <span class="mono small">${escapeHtml(u.username)}</span>
                                </label>
                            `
                                  )
                                  .join('')
                            : `<span class="muted small">${escapeHtml(t('admin.domains.noRegularUsers'))}</span>`
                    }
                </div>
            </div>

            <div class="auth-error" id="domainFormError" hidden role="alert"></div>
            <div class="dialog-actions">
                <button type="button" class="outline" data-close-dialog="domainFormDialog">${escapeHtml(t('common.cancel'))}</button>
                <button type="submit" class="primary">${escapeHtml(isEdit ? t('common.save') : t('admin.domains.createSubmit'))}</button>
            </div>
        </form>
    `;
}

export function renderDomainDnsModalHtml(domain, diag, mailHost, ipv6Enabled) {
    const recs = [];
    recs.push({ type: 'MX', name: domain.domain, value: `10 ${mailHost}.` });
    recs.push({ type: 'TXT', name: domain.domain, value: 'v=spf1 -all' });
    recs.push({ type: 'TXT', name: `_dmarc.${domain.domain}`, value: 'v=DMARC1; p=reject; adkim=s; aspf=s' });

    const mxList = Array.isArray(diag?.mxRecords) ? diag.mxRecords : [];
    const aList = Array.isArray(diag?.mailHostA) ? diag.mailHostA : [];
    const aaaaList = Array.isArray(diag?.mailHostAAAA) ? diag.mailHostAAAA : [];
    const errors = Array.isArray(diag?.errors) ? diag.errors : [];
    const warnings = Array.isArray(diag?.warnings) ? diag.warnings : [];

    return `
        <div class="admin-stack">
            <div>
                <div class="mono" style="font-size:1rem; font-weight:700;">${escapeHtml(domain.domain)}${domain.unicodeDomain ? ` <span class="muted small">(${escapeHtml(domain.unicodeDomain)})</span>` : ''}</div>
                <p class="field-hint" style="margin-top:4px;">${escapeHtml(t('admin.domains.dnsSetupIntro', { host: mailHost }))}</p>
            </div>

            <div class="admin-dns-records">
                ${recs
                    .map(
                        (r) => `
                    <div class="admin-dns-row">
                        <span><strong>${escapeHtml(r.type)}</strong> ${escapeHtml(r.name)} -> ${escapeHtml(r.value)}</span>
                        <button type="button" class="outline btn-sm" data-copy="${escapeHtml(r.value)}">${iconSvg('copy', 'icon-sm')}<span>${escapeHtml(t('common.copy'))}</span></button>
                    </div>
                `
                    )
                    .join('')}
            </div>

            <div class="admin-kv-row">
                <span>${escapeHtml(t('admin.domains.ipv6NoteLabel'))}</span>
                <span class="small">${escapeHtml(ipv6Enabled ? t('admin.domains.ipv6ModeEnabled') : t('admin.domains.ipv6ModeDisabled'))}</span>
            </div>

            <div class="admin-card" style="padding:0.85rem;">
                <div class="admin-card-head" style="margin-bottom:0.55rem;">
                    <div style="display:flex; align-items:center; gap:0.55rem;">
                        <span class="admin-card-title" style="font-size:0.95rem;">${escapeHtml(t('admin.domains.dnsLiveResult'))}</span>
                        ${dnsStatusBadge(diag?.status || domain.dnsLastStatus)}
                    </div>
                    <button type="button" class="btn btn-primary btn-sm" id="runDomainDnsCheckBtn" data-domain-id="${Number(domain.id)}">
                        ${iconSvg('refresh-cw', 'icon-sm')}
                        <span>${escapeHtml(t('admin.domains.runDnsCheck'))}</span>
                    </button>
                </div>
                ${
                    diag
                        ? `<div class="admin-kv-list">
                            <div class="admin-kv-row"><span>${escapeHtml(t('admin.domains.checkedAt'))}</span><span class="mono small">${escapeHtml(diag.checkedAtUtc ? formatLocalDateTime(diag.checkedAtUtc) : '—')}</span></div>
                            <div class="admin-kv-row"><span>MX</span><span class="mono small">${escapeHtml(mxList.length > 0 ? mxList.map((m) => `${m.priority} ${m.target}`).join(', ') : '—')}</span></div>
                            <div class="admin-kv-row"><span>A (${escapeHtml(mailHost)})</span><span class="mono small">${escapeHtml(aList.length > 0 ? aList.join(', ') : '—')}</span></div>
                            ${ipv6Enabled ? `<div class="admin-kv-row"><span>AAAA (${escapeHtml(mailHost)})</span><span class="mono small">${escapeHtml(aaaaList.length > 0 ? aaaaList.join(', ') : '—')}</span></div>` : ''}
                            ${
                                errors.length > 0
                                    ? `<div class="reader-notice is-warning" style="margin-top:6px;"><div>${errors.map((errText) => `<div>${escapeHtml(String(errText))}</div>`).join('')}</div></div>`
                                    : ''
                            }
                            ${
                                warnings.length > 0
                                    ? `<ul class="small muted" style="margin:6px 0 0 18px; padding:0;">${warnings.map((wText) => `<li>${escapeHtml(String(wText))}</li>`).join('')}</ul>`
                                    : ''
                            }
                           </div>`
                        : `<p class="field-hint">${escapeHtml(t('admin.domains.dnsClickCheckHint'))}</p>`
                }
            </div>

            <div class="dialog-actions">
                <button type="button" class="outline" data-close-dialog="domainDnsDialog">${escapeHtml(t('common.close'))}</button>
            </div>
        </div>
    `;
}

export function renderDomainDepsModalHtml(domain, deps) {
    const canDelete = Boolean(deps?.canHardDelete);
    return `
        <div class="admin-stack">
            <div class="mono" style="font-size:1rem; font-weight:700;">${escapeHtml(domain.domain)}</div>
            <div class="admin-kv-list">
                <div class="admin-kv-row"><span>${escapeHtml(t('admin.domains.depsAddresses'))}</span><strong class="mono">${Number(deps?.totalAddresses || 0)}</strong></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('admin.domains.depsActive'))}</span><strong class="mono">${Number(deps?.activeAddresses || 0)} (${Number(deps?.pausedAddresses || 0)} paused)</strong></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('admin.domains.depsDeletedAddr'))}</span><strong class="mono">${Number(deps?.deletedAddresses || 0)}</strong></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('admin.domains.depsMessages'))}</span><strong class="mono">${Number(deps?.totalMessages || 0)}</strong></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('admin.domains.depsPinned'))}</span><strong class="mono">${Number(deps?.pinnedMessages || 0)}</strong></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('admin.domains.depsTombstones'))}</span><strong class="mono">${Number(deps?.tombstonesCount || 0)}</strong></div>
                <div class="admin-kv-row"><span>${escapeHtml(t('admin.domains.depsPermittedUsers'))}</span><strong class="mono">${Number(deps?.userPermissionsCount || 0)}</strong></div>
            </div>
            <p class="field-hint">${escapeHtml(canDelete ? t('admin.domains.canDeleteHint') : t('admin.domains.mustArchiveHint'))}</p>
            <div class="form-field">
                <label class="form-label" for="domainDepsOwnerPw">${escapeHtml(t('admin.backups.reauthPasswordLabel'))}</label>
                <input type="password"
                       id="domainDepsOwnerPw"
                       class="text-input"
                       autocomplete="current-password"
                       placeholder="••••••••">
            </div>
            <div class="auth-error" id="domainDepsError" hidden role="alert"></div>
            <div class="dialog-actions">
                <button type="button" class="outline" data-close-dialog="domainDepsDialog">${escapeHtml(t('common.cancel'))}</button>
                ${
                    domain.status !== 'archived' && !domain.isPrimary
                        ? `<button type="button" class="btn btn-secondary" id="confirmDomainArchiveBtn" data-domain-id="${Number(domain.id)}">${escapeHtml(t('admin.domains.archiveBtn'))}</button>`
                        : ''
                }
                <button type="button" class="btn btn-danger" id="confirmDomainDeleteBtn" data-domain-id="${Number(domain.id)}" ${canDelete ? '' : 'disabled'}>${escapeHtml(t('common.delete'))}</button>
            </div>
        </div>
    `;
}
