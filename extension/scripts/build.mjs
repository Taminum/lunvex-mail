import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { resolveBuildSettings } from '../src/shared/build-config.mjs';

const EXT_ROOT = path.resolve(import.meta.dirname, '..');
const REPO_ROOT = path.resolve(EXT_ROOT, '..');
const SRC_DIR = path.join(EXT_ROOT, 'src');
const DIST_DIR = path.join(EXT_ROOT, 'dist');
const MANIFESTS_DIR = path.join(EXT_ROOT, 'manifests');
const RELEASE_EXT_DIR = path.join(REPO_ROOT, 'dist', 'extensions');
const PUBLIC_EXT_DIR = path.join(REPO_ROOT, 'public', 'downloads', 'extensions');

const pkg = JSON.parse(fs.readFileSync(path.join(EXT_ROOT, 'package.json'), 'utf8'));
const VERSION = String(pkg.version || '1.0.0');

const SHARED_SCOPES = [
    'profile:read',
    'addresses:read',
    'addresses:create',
    'messages:read',
    'codes:read',
    'events:read',
];

const REQUIRED_ICONS = ['icon-16.png', 'icon-32.png', 'icon-48.png', 'icon-128.png'];
for (const iconFile of REQUIRED_ICONS) {
    const iconPath = path.join(SRC_DIR, 'icons', iconFile);
    if (!fs.existsSync(iconPath)) {
        throw new Error(`Missing required PNG icon "${iconPath}". Run "npm run icons" first.`);
    }
}

function buildConfigJs({ origin, browserFamily, clientName, clientVersion, isDevBuild }) {
    const obj = {
        origin,
        browserFamily,
        clientName,
        clientVersion,
        isDevBuild,
        scopes: SHARED_SCOPES,
    };
    return `// Auto-generated build target configuration (${browserFamily}${isDevBuild ? '-dev' : '-prod'})\n`
        + `export const EXT_CONFIG = Object.freeze(${JSON.stringify(obj, null, 4)});\n`;
}

function copyTree(src, dest) {
    fs.mkdirSync(dest, { recursive: true });
    const entries = fs.readdirSync(src, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name));
    for (const entry of entries) {
        if (entry.name.startsWith('.') || entry.name === 'node_modules') {
            continue;
        }
        const srcPath = path.join(src, entry.name);
        const destPath = path.join(dest, entry.name);
        if (entry.isDirectory()) {
            copyTree(srcPath, destPath);
        } else if (entry.isFile()) {
            fs.copyFileSync(srcPath, destPath);
        }
    }
}

// Deterministic forward-slash ZIP builder using Node zlib (safe for AMO & Chrome Web Store on Windows/Linux)
const CRC_TABLE = (() => {
    const tbl = new Uint32Array(256);
    for (let i = 0; i < 256; i++) {
        let c = i;
        for (let k = 0; k < 8; k++) {
            c = (c & 1) ? (0xedb88320 ^ (c >>> 1)) : (c >>> 1);
        }
        tbl[i] = c >>> 0;
    }
    return tbl;
})();

function crc32(buf) {
    let c = 0xffffffff;
    for (let i = 0; i < buf.length; i++) {
        c = CRC_TABLE[(c ^ buf[i]) & 0xff] ^ (c >>> 8);
    }
    return (c ^ 0xffffffff) >>> 0;
}

function collectFilesSorted(rootDir, relBase = '') {
    const out = [];
    const curDir = relBase ? path.join(rootDir, relBase) : rootDir;
    const entries = fs.readdirSync(curDir, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name));
    for (const entry of entries) {
        const rel = relBase ? `${relBase}/${entry.name}` : entry.name;
        if (entry.isDirectory()) {
            out.push(...collectFilesSorted(rootDir, rel));
        } else if (entry.isFile()) {
            out.push({
                relPosix: rel.replace(/\\/g, '/'),
                fullPath: path.join(rootDir, rel),
            });
        }
    }
    return out;
}

function createZipFromDir(sourceDir, outZipPath) {
    const files = collectFilesSorted(sourceDir);
    const localChunks = [];
    const centralChunks = [];
    let offset = 0;

    // Fixed reproducible DOS timestamp (2026-01-01 00:00:00) so builds are deterministic
    const dosTime = 0x0000;
    const dosDate = ((2026 - 1980) << 9) | (1 << 5) | 1;

    for (const file of files) {
        const nameBuf = Buffer.from(file.relPosix, 'utf8');
        const raw = fs.readFileSync(file.fullPath);
        const compressed = zlib.deflateRawSync(raw, { level: 9 });
        const useStore = compressed.length >= raw.length;
        const payload = useStore ? raw : compressed;
        const method = useStore ? 0 : 8;
        const crc = crc32(raw);

        const localHeader = Buffer.alloc(30);
        localHeader.writeUInt32LE(0x04034b50, 0);
        localHeader.writeUInt16LE(20, 4); // version needed
        localHeader.writeUInt16LE(0x0800, 6); // UTF-8 filename flag
        localHeader.writeUInt16LE(method, 8);
        localHeader.writeUInt16LE(dosTime, 10);
        localHeader.writeUInt16LE(dosDate, 12);
        localHeader.writeUInt32LE(crc, 14);
        localHeader.writeUInt32LE(payload.length, 18);
        localHeader.writeUInt32LE(raw.length, 22);
        localHeader.writeUInt16LE(nameBuf.length, 26);
        localHeader.writeUInt16LE(0, 28);

        localChunks.push(localHeader, nameBuf, payload);

        const centralHeader = Buffer.alloc(46);
        centralHeader.writeUInt32LE(0x02014b50, 0);
        centralHeader.writeUInt16LE(0x031e, 4); // Unix creator
        centralHeader.writeUInt16LE(20, 6);
        centralHeader.writeUInt16LE(0x0800, 8);
        centralHeader.writeUInt16LE(method, 10);
        centralHeader.writeUInt16LE(dosTime, 12);
        centralHeader.writeUInt16LE(dosDate, 14);
        centralHeader.writeUInt32LE(crc, 16);
        centralHeader.writeUInt32LE(payload.length, 20);
        centralHeader.writeUInt32LE(raw.length, 24);
        centralHeader.writeUInt16LE(nameBuf.length, 28);
        centralHeader.writeUInt16LE(0, 30);
        centralHeader.writeUInt16LE(0, 32);
        centralHeader.writeUInt16LE(0, 34);
        centralHeader.writeUInt16LE(0, 36);
        centralHeader.writeUInt32LE((0o100644 << 16) >>> 0, 38);
        centralHeader.writeUInt32LE(offset, 42);

        centralChunks.push(centralHeader, nameBuf);
        offset += localHeader.length + nameBuf.length + payload.length;
    }

    const centralBuf = Buffer.concat(centralChunks);
    const eocd = Buffer.alloc(22);
    eocd.writeUInt32LE(0x06054b50, 0);
    eocd.writeUInt16LE(0, 4);
    eocd.writeUInt16LE(0, 6);
    eocd.writeUInt16LE(files.length, 8);
    eocd.writeUInt16LE(files.length, 10);
    eocd.writeUInt32LE(centralBuf.length, 12);
    eocd.writeUInt32LE(offset, 16);
    eocd.writeUInt16LE(0, 20);

    const outBuf = Buffer.concat([...localChunks, centralBuf, eocd]);
    fs.mkdirSync(path.dirname(outZipPath), { recursive: true });
    fs.writeFileSync(outZipPath, outBuf);
    const sha256 = crypto.createHash('sha256').update(outBuf).digest('hex');
    fs.writeFileSync(`${outZipPath}.sha256`, `${sha256}  ${path.basename(outZipPath)}\n`, 'utf8');
    return { bytes: outBuf.length, sha256 };
}

function readJson(filePath) {
    return JSON.parse(fs.readFileSync(filePath, 'utf8'));
}

function buildTarget(target) {
    const outDir = path.join(DIST_DIR, target.name);
    fs.rmSync(outDir, { recursive: true, force: true });
    fs.mkdirSync(outDir, { recursive: true });

    copyTree(SRC_DIR, path.join(outDir, 'src'));

    const configSource = buildConfigJs({
        origin: target.origin,
        browserFamily: target.browserFamily,
        clientName: 'Lunvex Mail Companion',
        clientVersion: VERSION,
        isDevBuild: target.isDevBuild,
    });
    fs.writeFileSync(path.join(outDir, 'src', 'shared', 'config.js'), configSource, 'utf8');

    const manifest = readJson(path.join(MANIFESTS_DIR, target.manifestFile));
    manifest.version = VERSION;
    manifest.host_permissions = [...target.hostPermissions];

    if (target.browserFamily === 'firefox') {
        manifest.browser_specific_settings = manifest.browser_specific_settings || {};
        manifest.browser_specific_settings.gecko = manifest.browser_specific_settings.gecko || {};
        if (target.extensionId) {
            manifest.browser_specific_settings.gecko.id = target.extensionId;
        }
        if (target.updateUrl) {
            manifest.browser_specific_settings.gecko.update_url = target.updateUrl;
        } else {
            delete manifest.browser_specific_settings.gecko.update_url;
        }
    }

    fs.writeFileSync(path.join(outDir, 'manifest.json'), JSON.stringify(manifest, null, 2) + '\n', 'utf8');
    return outDir;
}

const settings = resolveBuildSettings({ env: process.env, argv: process.argv.slice(2) });

fs.rmSync(DIST_DIR, { recursive: true, force: true });
fs.mkdirSync(DIST_DIR, { recursive: true });

if (settings.devOnly) {
    const devTargets = [
        {
            name: 'firefox-dev',
            manifestFile: 'firefox.json',
            browserFamily: 'firefox',
            origin: settings.devOrigin,
            hostPermissions: settings.devHostPermissions,
            extensionId: settings.extensionId,
            updateUrl: null,
            isDevBuild: true,
        },
        {
            name: 'chromium-dev',
            manifestFile: 'chromium.json',
            browserFamily: 'chromium',
            origin: settings.devOrigin,
            hostPermissions: settings.devHostPermissions,
            isDevBuild: true,
        },
    ];

    for (const t of devTargets) {
        buildTarget(t);
    }

    console.log(JSON.stringify({
        ok: true,
        mode: 'dev-only',
        version: VERSION,
        devOrigin: settings.devOrigin,
        targets: devTargets.map((t) => t.name),
    }, null, 2));
    process.exit(0);
}

fs.mkdirSync(RELEASE_EXT_DIR, { recursive: true });
fs.mkdirSync(PUBLIC_EXT_DIR, { recursive: true });

const targets = [
    {
        name: 'firefox-prod',
        manifestFile: 'firefox.json',
        browserFamily: 'firefox',
        origin: settings.origin,
        hostPermissions: [settings.hostPermission],
        extensionId: settings.extensionId,
        updateUrl: settings.updateUrl,
        isDevBuild: false,
    },
    {
        name: 'firefox-dev',
        manifestFile: 'firefox.json',
        browserFamily: 'firefox',
        origin: settings.devOrigin,
        hostPermissions: settings.devHostPermissions,
        extensionId: settings.extensionId,
        updateUrl: null,
        isDevBuild: true,
    },
    {
        name: 'chromium-prod',
        manifestFile: 'chromium.json',
        browserFamily: 'chromium',
        origin: settings.origin,
        hostPermissions: [settings.hostPermission],
        isDevBuild: false,
    },
    {
        name: 'chromium-dev',
        manifestFile: 'chromium.json',
        browserFamily: 'chromium',
        origin: settings.devOrigin,
        hostPermissions: settings.devHostPermissions,
        isDevBuild: true,
    },
    {
        name: 'chromium-cws',
        manifestFile: 'chromium.json',
        browserFamily: 'chromium',
        origin: settings.origin,
        hostPermissions: [settings.hostPermission],
        isDevBuild: false,
    },
];

for (const t of targets) {
    buildTarget(t);
}

const chrZipName = `lunvex-mail-companion-chromium-v${VERSION}.zip`;
const chrCwsName = `lunvex-mail-companion-chromium-cws-v${VERSION}.zip`;
const ffUnsignedName = `lunvex-mail-companion-firefox-unsigned-v${VERSION}.zip`;

const chrInfo = createZipFromDir(path.join(DIST_DIR, 'chromium-prod'), path.join(RELEASE_EXT_DIR, chrZipName));
const chrCwsInfo = createZipFromDir(path.join(DIST_DIR, 'chromium-cws'), path.join(RELEASE_EXT_DIR, chrCwsName));
const ffUnsignedInfo = createZipFromDir(path.join(DIST_DIR, 'firefox-prod'), path.join(RELEASE_EXT_DIR, ffUnsignedName));

// Publish Chromium manual ZIP to public/downloads/extensions/
const publicChrPath = path.join(PUBLIC_EXT_DIR, 'lunvex-mail-companion-chromium.zip');
fs.copyFileSync(path.join(RELEASE_EXT_DIR, chrZipName), publicChrPath);

// Preserve all prior signed XPIs side-by-side during update rollout + publish immutable versioned path for current release
for (const fname of fs.readdirSync(RELEASE_EXT_DIR).sort()) {
    const m = /^lunvex-mail-companion-firefox-v(\d+\.\d+\.\d+)\.xpi$/.exec(fname);
    if (!m || m[1] === VERSION) continue;
    const srcHist = path.join(RELEASE_EXT_DIR, fname);
    const dstHist = path.join(PUBLIC_EXT_DIR, fname);
    if (!fs.existsSync(dstHist)) {
        fs.copyFileSync(srcHist, dstHist);
    }
}

const versionedPublicXpi = path.join(PUBLIC_EXT_DIR, `lunvex-mail-companion-firefox-v${VERSION}.xpi`);
const currentReleaseXpi = path.join(RELEASE_EXT_DIR, `lunvex-mail-companion-firefox-v${VERSION}.xpi`);
if (fs.existsSync(currentReleaseXpi)) {
    fs.copyFileSync(currentReleaseXpi, versionedPublicXpi);
}
const publicXpiPath = path.join(PUBLIC_EXT_DIR, 'lunvex-mail-companion-firefox.xpi');
if (fs.existsSync(versionedPublicXpi)) {
    fs.copyFileSync(versionedPublicXpi, publicXpiPath);
}

let firefoxMeta = {
    id: settings.extensionId,
    minBrowserVersion: '140.0',
    signingStatus: 'pending',
    downloadUrl: null,
    updateManifestUrl: '/downloads/extensions/updates.json',
    sha256: null,
};
const updatesByVer = new Map();
for (const fname of fs.readdirSync(PUBLIC_EXT_DIR).sort()) {
    const m = /^lunvex-mail-companion-firefox-v(\d+\.\d+\.\d+)\.xpi$/.exec(fname);
    if (!m) continue;
    const ver = m[1];
    const xpiPath = path.join(PUBLIC_EXT_DIR, fname);
    const xpiSha = crypto.createHash('sha256').update(fs.readFileSync(xpiPath)).digest('hex');
    updatesByVer.set(ver, {
        version: ver,
        update_link: `${settings.origin}/downloads/extensions/${fname}`,
        update_hash: `sha256:${xpiSha}`,
        applications: {
            gecko: {
                strict_min_version: ver === '1.0.0' ? '128.0' : '140.0',
            },
        },
    });
    if (ver === VERSION) {
        firefoxMeta = {
            id: settings.extensionId,
            minBrowserVersion: '140.0',
            signingStatus: 'signed',
            downloadUrl: `/downloads/extensions/${fname}`,
            updateManifestUrl: '/downloads/extensions/updates.json',
            sha256: xpiSha,
        };
    }
}
const cmpSemver = (a, b) => {
    const pa = a.split('.').map(Number);
    const pb = b.split('.').map(Number);
    for (let i = 0; i < Math.max(pa.length, pb.length); i++) {
        const diff = (pa[i] || 0) - (pb[i] || 0);
        if (diff !== 0) return diff;
    }
    return 0;
};
const updatesList = Array.from(updatesByVer.values()).sort((a, b) => cmpSemver(a.version, b.version));

const updatesJson = {
    addons: {
        [settings.extensionId]: {
            updates: updatesList,
        },
    },
};

const catalog = {
    companionVersion: VERSION,
    minServerVersion: '1.4.0',
    apiVersion: 'v1',
    releasedAtUtc: new Date().toISOString().replace(/\.\d{3}Z$/, 'Z'),
    firefox: firefoxMeta,
    chromium: {
        minBrowserVersion: '116',
        cwsPublished: false,
        cwsUrl: null,
        zipUrl: '/downloads/extensions/lunvex-mail-companion-chromium.zip',
        sha256: chrInfo.sha256,
    },
    changelog: [
        `Lunvex Mail Companion v${VERSION}: parameterized origin and extension ID build pipeline for clean self-hosted deployments.`,
        'Firefox 140.0+ (Android 142.0+) manifest alignment, epoch-isolated reconnect sync, and adaptive popup sizing.',
    ],
};

fs.writeFileSync(path.join(PUBLIC_EXT_DIR, 'catalog.json'), JSON.stringify(catalog, null, 2) + '\n', 'utf8');
fs.writeFileSync(path.join(PUBLIC_EXT_DIR, 'updates.json'), JSON.stringify(updatesJson, null, 2) + '\n', 'utf8');

console.log(JSON.stringify({
    ok: true,
    mode: 'distribution',
    version: VERSION,
    origin: settings.origin,
    extensionId: settings.extensionId,
    targets: targets.map((t) => t.name),
    archives: {
        chromium: { file: chrZipName, bytes: chrInfo.bytes, sha256: chrInfo.sha256 },
        chromiumCws: { file: chrCwsName, bytes: chrCwsInfo.bytes, sha256: chrCwsInfo.sha256 },
        firefoxUnsigned: { file: ffUnsignedName, bytes: ffUnsignedInfo.bytes, sha256: ffUnsignedInfo.sha256 },
    },
    firefoxSigningStatus: firefoxMeta.signingStatus,
}, null, 2));
