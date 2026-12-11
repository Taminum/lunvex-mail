export const DEFAULT_DEV_ORIGIN = 'http://temp.example.test';
export const DEFAULT_DEV_EXTENSION_ID = 'companion-dev@example.test';
export const EXAMPLE_PLACEHOLDER_IDS = new Set([
    'companion@mail.example.com',
]);

const GECKO_EMAIL_ID_RE = /^[A-Za-z0-9][A-Za-z0-9._+-]*@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/;
const GECKO_UUID_ID_RE = /^\{[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\}$/;

/**
 * Validates and normalizes an external Lunvex Mail origin for WebExtension builds.
 * Rejects invalid URLs, userinfo, non-root paths, query strings, fragments, and non-HTTPS schemes (unless allowHttp is true).
 *
 * @param {string} raw
 * @param {{ allowHttp?: boolean }} [options]
 * @returns {string} Normalized scheme + host (+ non-default port), without trailing slash.
 */
export function normalizeOrigin(raw, { allowHttp = false } = {}) {
    if (typeof raw !== 'string' || raw.trim() === '') {
        throw new Error('LUNVEX_ORIGIN must be a non-empty origin URL (for example https://mail.example.com).');
    }

    const trimmed = raw.trim();
    if (/[\r\n\0]/.test(trimmed)) {
        throw new Error('LUNVEX_ORIGIN contains invalid control characters.');
    }

    let parsed;
    try {
        parsed = new URL(trimmed);
    } catch {
        throw new Error(`Invalid LUNVEX_ORIGIN "${trimmed}": must be a valid URL.`);
    }

    if (parsed.username !== '' || parsed.password !== '') {
        throw new Error('LUNVEX_ORIGIN must not contain credentials (userinfo).');
    }

    if (allowHttp) {
        if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
            throw new Error(`Invalid LUNVEX_ORIGIN scheme "${parsed.protocol}": expected https: or http:.`);
        }
    } else if (parsed.protocol !== 'https:') {
        throw new Error(`Distribution builds require an https:// LUNVEX_ORIGIN (got "${parsed.protocol}"). Pass --dev-only for local HTTP development targets.`);
    }

    if (parsed.pathname !== '/' && parsed.pathname !== '') {
        throw new Error(`LUNVEX_ORIGIN must be an origin without a path component (got path "${parsed.pathname}").`);
    }
    if (parsed.search !== '') {
        throw new Error('LUNVEX_ORIGIN must not include a query string.');
    }
    if (parsed.hash !== '') {
        throw new Error('LUNVEX_ORIGIN must not include a URL fragment.');
    }
    if (!parsed.hostname) {
        throw new Error('LUNVEX_ORIGIN must contain a valid hostname.');
    }

    return parsed.origin;
}

/**
 * Converts a normalized origin (which may include a non-default port) to a valid MV3 host_permissions pattern.
 * Browser match patterns omit ports (`<scheme>://<host>/*`).
 *
 * @param {string} normalizedOrigin
 * @returns {string}
 */
export function toHostPermissionPattern(normalizedOrigin) {
    const parsed = new URL(normalizedOrigin);
    return `${parsed.protocol}//${parsed.hostname}/*`;
}

/**
 * Validates a Firefox / Gecko WebExtension add-on ID (email-style or braced UUID).
 * Rejects documentation placeholder IDs on distribution builds unless explicitly permitted.
 *
 * @param {string} raw
 * @param {{ allowExamplePlaceholder?: boolean }} [options]
 * @returns {string}
 */
export function validateExtensionId(raw, { allowExamplePlaceholder = false } = {}) {
    if (typeof raw !== 'string' || raw.trim() === '') {
        throw new Error('LUNVEX_EXTENSION_ID is required for distribution builds (for example companion@mail.yourdomain.example).');
    }

    const trimmed = raw.trim();
    if (/[\s/\\]/.test(trimmed)) {
        throw new Error(`Invalid LUNVEX_EXTENSION_ID "${trimmed}": whitespace and slashes are not permitted.`);
    }

    if (!GECKO_EMAIL_ID_RE.test(trimmed) && !GECKO_UUID_ID_RE.test(trimmed)) {
        throw new Error(`Invalid LUNVEX_EXTENSION_ID "${trimmed}": must be a Gecko email-format add-on ID or braced UUID.`);
    }

    if (!allowExamplePlaceholder && EXAMPLE_PLACEHOLDER_IDS.has(trimmed.toLowerCase())) {
        throw new Error(`Refusing documentation placeholder LUNVEX_EXTENSION_ID "${trimmed}" for distribution build. Supply your own add-on ID.`);
    }

    return trimmed;
}

/**
 * Validates an optional Firefox update manifest URL.
 *
 * @param {string | undefined | null} raw
 * @param {string} defaultOrigin
 * @returns {string}
 */
export function resolveUpdateUrl(raw, defaultOrigin) {
    if (typeof raw !== 'string' || raw.trim() === '') {
        return `${defaultOrigin}/downloads/extensions/updates.json`;
    }
    const trimmed = raw.trim();
    let parsed;
    try {
        parsed = new URL(trimmed);
    } catch {
        throw new Error(`Invalid LUNVEX_UPDATE_URL "${trimmed}".`);
    }
    if (parsed.username !== '' || parsed.password !== '') {
        throw new Error('LUNVEX_UPDATE_URL must not contain userinfo.');
    }
    if (parsed.protocol !== 'https:') {
        throw new Error('LUNVEX_UPDATE_URL must use https://.');
    }
    return parsed.toString();
}

/**
 * Parses CLI flags passed to extension/scripts/build.mjs.
 *
 * @param {string[]} argv
 */
export function parseCliArgs(argv = []) {
    const out = {
        devOnly: false,
        origin: null,
        extensionId: null,
        updateUrl: null,
        devOrigin: null,
    };

    for (let i = 0; i < argv.length; i += 1) {
        const arg = String(argv[i]);
        if (arg === '--dev-only') {
            out.devOnly = true;
        } else if (arg.startsWith('--origin=')) {
            out.origin = arg.slice('--origin='.length);
        } else if (arg === '--origin' && i + 1 < argv.length) {
            out.origin = String(argv[++i]);
        } else if (arg.startsWith('--extension-id=')) {
            out.extensionId = arg.slice('--extension-id='.length);
        } else if (arg === '--extension-id' && i + 1 < argv.length) {
            out.extensionId = String(argv[++i]);
        } else if (arg.startsWith('--update-url=')) {
            out.updateUrl = arg.slice('--update-url='.length);
        } else if (arg === '--update-url' && i + 1 < argv.length) {
            out.updateUrl = String(argv[++i]);
        } else if (arg.startsWith('--dev-origin=')) {
            out.devOrigin = arg.slice('--dev-origin='.length);
        } else if (arg === '--dev-origin' && i + 1 < argv.length) {
            out.devOrigin = String(argv[++i]);
        }
    }

    return out;
}

/**
 * Resolves and validates complete build settings from CLI flags and environment variables.
 *
 * @param {{ env?: Record<string, string | undefined>, argv?: string[] }} [input]
 */
export function resolveBuildSettings({ env = process.env, argv = [] } = {}) {
    const cli = parseCliArgs(argv);
    const devOrigin = normalizeOrigin(cli.devOrigin ?? env.LUNVEX_DEV_ORIGIN ?? DEFAULT_DEV_ORIGIN, { allowHttp: true });

    if (cli.devOnly) {
        const rawExtId = cli.extensionId ?? env.LUNVEX_EXTENSION_ID ?? DEFAULT_DEV_EXTENSION_ID;
        const extensionId = validateExtensionId(rawExtId, { allowExamplePlaceholder: true });
        return {
            devOnly: true,
            origin: null,
            hostPermission: null,
            extensionId,
            updateUrl: null,
            devOrigin,
            devHostPermissions: Array.from(new Set([toHostPermissionPattern(devOrigin), 'http://127.0.0.1/*'])),
        };
    }

    const rawOrigin = cli.origin ?? env.LUNVEX_ORIGIN ?? '';
    const origin = normalizeOrigin(rawOrigin, { allowHttp: false });
    const rawExtId = cli.extensionId ?? env.LUNVEX_EXTENSION_ID ?? '';
    const extensionId = validateExtensionId(rawExtId, { allowExamplePlaceholder: false });
    const updateUrl = resolveUpdateUrl(cli.updateUrl ?? env.LUNVEX_UPDATE_URL ?? '', origin);

    return {
        devOnly: false,
        origin,
        hostPermission: toHostPermissionPattern(origin),
        extensionId,
        updateUrl,
        devOrigin,
        devHostPermissions: Array.from(new Set([toHostPermissionPattern(devOrigin), 'http://127.0.0.1/*'])),
    };
}
