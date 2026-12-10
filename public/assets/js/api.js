/* API Client for Lunvex Mail */

export class ApiError extends Error {
    constructor(code, message, status, extra = {}) {
        super(message);
        this.code = code;
        this.status = status;
        this.extra = extra;
    }
}

let csrfToken = '';
let loginCsrfToken = document.querySelector('meta[name="lunvex-login-csrf"]')?.content || '';

export function setCsrfToken(token) {
    csrfToken = token || '';
}

export function setLoginCsrfToken(token) {
    loginCsrfToken = token || '';
}

async function request(method, path, body = null, useLoginCsrf = false) {
    const headers = { Accept: 'application/json' };
    const tokenToSend = useLoginCsrf ? loginCsrfToken : csrfToken;
    if (['POST', 'PATCH', 'PUT', 'DELETE'].includes(method) && tokenToSend) {
        headers['X-CSRF-Token'] = tokenToSend;
    }

    const opts = {
        method,
        credentials: 'same-origin',
        headers,
    };

    if (body !== null) {
        headers['Content-Type'] = 'application/json';
        opts.body = JSON.stringify(body);
    }

    let response;
    try {
        response = await fetch(path, opts);
    } catch {
        throw new ApiError('NETWORK_ERROR', 'Network error', 0);
    }

    let payload = null;
    try {
        payload = await response.json();
    } catch {
        payload = null;
    }

    if (!response.ok) {
        const errCode = payload?.error?.code || 'HTTP_' + response.status;
        const errMsg = payload?.error?.message || response.statusText || 'Request failed';
        throw new ApiError(errCode, errMsg, response.status, payload || {});
    }

    return payload;
}

export const api = {
    getSession: () => request('GET', '/api/session'),
    login: (username, password) => request('POST', '/api/login', { username, password }, true),
    logout: () => request('POST', '/api/logout', {}),
    updateSettings: (settings) => request('PATCH', '/api/settings', settings),
    changePassword: (currentPassword, newPassword) =>
        request('POST', '/api/password', { currentPassword, newPassword }),
    getSystemStatus: () => request('GET', '/api/system/status'),
    listAddresses: () => request('GET', '/api/addresses'),
    createAddress: (payload) => request('POST', '/api/addresses', payload),
    updateAddressTtl: (id, ttlPreset) => request('PATCH', `/api/addresses/${id}/ttl`, { ttlPreset }),
    updateAddressCollection: (id, collectionId) =>
        request('PATCH', `/api/addresses/${id}/collection`, { collectionId }),
    setAddressPaused: (id, paused) => request('PATCH', `/api/addresses/${id}/pause`, { paused }),
    deleteAddress: (id) => request('DELETE', `/api/addresses/${id}`),
    listCollections: () => request('GET', '/api/collections'),
    createCollection: (name) => request('POST', '/api/collections', { name }),
    renameCollection: (id, name) => request('PATCH', `/api/collections/${id}`, { name }),
    deleteCollection: (id) => request('DELETE', `/api/collections/${id}`),
    listMessages: (params) => {
        const qs = new URLSearchParams();
        if (params.addressId) qs.set('address_id', String(params.addressId));
        else if (params.uncategorizedOnly) qs.set('collection_id', 'uncategorized');
        else if (params.collectionId) qs.set('collection_id', String(params.collectionId));
        if (params.domain && params.domain !== 'all') qs.set('domain', String(params.domain));
        if (params.category && params.category !== 'all') qs.set('category', params.category);
        if (params.codesOnly) qs.set('codes', '1');
        if (params.unreadOnly) qs.set('unread', '1');
        if (params.pinnedOnly) qs.set('pinned', '1');
        if (params.attachmentsOnly) qs.set('attachments', '1');
        if (params.spamOnly) qs.set('spam', '1');
        if (params.sort === 'asc') qs.set('sort', 'asc');
        if (params.search) qs.set('q', params.search);
        qs.set('page', String(params.page || 1));
        qs.set('per_page', String(params.perPage || 30));
        return request('GET', `/api/messages?${qs.toString()}`);
    },
    getMessage: (id) => request('GET', `/api/messages/${id}`),
    setMessageRead: (id, isRead) => request('POST', `/api/messages/${id}/read`, { isRead }),
    setMessagePinned: (id, isPinned) => request('POST', `/api/messages/${id}/pin`, { isPinned }),
    setMessageSpam: (id, isSpam) => request('POST', `/api/messages/${id}/spam`, { isSpam }),
    deleteMessage: (id) => request('DELETE', `/api/messages/${id}`),
    adminOverview: () => request('GET', '/api/admin/overview'),
    adminGetPolicy: () => request('GET', '/api/admin/policy'),
    adminUpdateStoragePolicy: (payload) => request('PATCH', '/api/admin/policy/storage', payload),
    adminRecalculateStorage: () => request('POST', '/api/admin/storage/recalculate', {}),
    adminUpdateMailPolicy: (payload) => request('PATCH', '/api/admin/policy/mail', payload),
    adminGetBackups: () => request('GET', '/api/admin/backups'),
    adminRetentionDryRun: () => request('GET', '/api/admin/backups/retention-dry-run'),
    adminUpdateBackupsPolicy: (payload) => request('PATCH', '/api/admin/policy/backups', payload),
    adminTestRemoteBackup: () => request('POST', '/api/admin/backups/test-remote', {}),
    adminRunBackup: (mode, uploadRemote = null) => request('POST', '/api/admin/backups/run', { mode, uploadRemote }),
    adminRetryBackupUpload: (id) => request('POST', `/api/admin/backups/${id}/retry-upload`, {}),
    adminVerifyBackup: (id) => request('POST', `/api/admin/backups/${id}/verify`, {}),
    adminPreviewBackup: (id) => request('GET', `/api/admin/backups/${id}/preview`),
    adminRestoreBackup: (id, payload) => request('POST', `/api/admin/backups/${id}/restore`, payload),
    adminGetAntispam: () => request('GET', '/api/admin/antispam'),
    adminUpdateSpamPolicy: (payload) => request('PATCH', '/api/admin/policy/spam', payload),
    adminAddSpamListEntry: (payload) => request('POST', '/api/admin/antispam/lists', payload),
    adminDeleteSpamListEntry: (id) => request('DELETE', `/api/admin/antispam/lists/${id}`),
    adminCreateSpamRule: (payload) => request('POST', '/api/admin/antispam/rules', payload),
    adminToggleSpamRule: (id, isEnabled) => request('PATCH', `/api/admin/antispam/rules/${id}`, { isEnabled }),
    adminDeleteSpamRule: (id) => request('DELETE', `/api/admin/antispam/rules/${id}`),
    adminTestSpamRules: (payload) => request('POST', '/api/admin/antispam/test', payload),
    adminRescanSpam: () => request('POST', '/api/admin/antispam/rescan', {}),
    adminGetRetention: () => request('GET', '/api/admin/retention'),
    adminUpdateRetentionPolicy: (payload) => request('PATCH', '/api/admin/policy/retention', payload),
    adminRunCleanupNow: (password) => request('POST', '/api/admin/retention/cleanup', { password }),
    adminGetSystem: () => request('GET', '/api/admin/system'),
    adminGetLogs: (params = {}) => {
        const qs = new URLSearchParams();
        if (params.channel && params.channel !== 'all') qs.set('channel', String(params.channel));
        if (params.severity && params.severity !== 'all') qs.set('severity', String(params.severity));
        if (params.q) qs.set('q', String(params.q));
        if (params.page && Number(params.page) > 1) qs.set('page', String(params.page));
        if (params.auditPage && Number(params.auditPage) > 1) qs.set('audit_page', String(params.auditPage));
        const suffix = qs.toString();
        return request('GET', suffix ? `/api/admin/logs?${suffix}` : '/api/admin/logs');
    },
    adminRevokeOtherSessions: (password) => request('POST', '/api/admin/security/revoke-sessions', { password }),
    adminReauth: (password) => request('POST', '/api/admin/reauth', { password }),
    adminListDomains: () => request('GET', '/api/admin/domains'),
    adminCreateDomain: (payload) => request('POST', '/api/admin/domains', payload),
    adminUpdateDomain: (id, payload) => request('PATCH', `/api/admin/domains/${id}`, payload),
    adminCheckDomainDns: (id) => request('POST', `/api/admin/domains/${id}/check-dns`, {}),
    adminGetDomainDependencies: (id) => request('GET', `/api/admin/domains/${id}/dependencies`),
    adminArchiveDomain: (id, password) => request('POST', `/api/admin/domains/${id}/archive`, { password }),
    adminDeleteDomain: (id, payload = {}) => request('DELETE', `/api/admin/domains/${id}`, payload),
    adminListUsers: () => request('GET', '/api/admin/users'),
    adminCreateUser: (payload) => request('POST', '/api/admin/users', payload),
    adminUpdateUser: (id, payload) => request('PATCH', `/api/admin/users/${id}`, payload),
    adminResetUserPassword: (id, payload) => request('POST', `/api/admin/users/${id}/reset-password`, payload),
    adminRevokeUserSessions: (id, password) => request('POST', `/api/admin/users/${id}/revoke-sessions`, { password }),
    adminGetUserIntegrations: (id) => request('GET', `/api/admin/users/${id}/integrations`),
    adminRevokeUserIntegrations: (id, password) => request('POST', `/api/admin/users/${id}/revoke-integrations`, password ? { password } : {}),
    getExtensionCatalog: () => request('GET', '/api/integrations/extensions'),
    getPairingInfo: (code) => request('GET', `/api/integrations/pair/${encodeURIComponent(code)}`),
    approvePairing: (userCode) => request('POST', '/api/integrations/pair/approve', { userCode }),
    denyPairing: (userCode) => request('POST', '/api/integrations/pair/deny', { userCode }),
    listDevices: () => request('GET', '/api/integrations/devices'),
    revokeDevice: (id) => request('DELETE', `/api/integrations/devices/${id}`),
    listApiTokens: () => request('GET', '/api/integrations/tokens'),
    createApiToken: (payload) => request('POST', '/api/integrations/tokens', payload),
    revokeApiToken: (id) => request('DELETE', `/api/integrations/tokens/${id}`),
    fetchInlineCidAsDataUrl: async (attachmentId, mimeType) => {
        const res = await fetch(`/api/attachments/${attachmentId}?inline=1`, {
            credentials: 'same-origin',
        });
        if (!res.ok) return null;
        const buf = await res.arrayBuffer();
        const bytes = new Uint8Array(buf);
        let bin = '';
        const chunkSize = 0x8000;
        for (let i = 0; i < bytes.length; i += chunkSize) {
            bin += String.fromCharCode(...bytes.subarray(i, i + chunkSize));
        }
        return `data:${mimeType};base64,${btoa(bin)}`;
    },
};
