import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { JwtApiAuth } from '../node_modules/web-ext/lib/util/submit-addon.js';

const [, , addonId, version, outDir, timeoutRaw = '300'] = process.argv;
if (!addonId || !version || !outDir) {
    console.error('Usage: node download-amo-signed.mjs <addonId> <version> <outDir> [timeoutSec]');
    process.exit(1);
}

const apiKey = process.env.WEB_EXT_API_KEY;
const apiSecret = process.env.WEB_EXT_API_SECRET;
if (!apiKey || !apiSecret) {
    console.error('Missing WEB_EXT_API_KEY / WEB_EXT_API_SECRET in process environment.');
    process.exit(1);
}

const timeoutMs = Math.max(5, Number(timeoutRaw) || 300) * 1000;
const auth = new JwtApiAuth({ apiKey, apiSecret });
const metaUrl = `https://addons.mozilla.org/api/v5/addons/addon/${encodeURIComponent(addonId)}/versions/${encodeURIComponent(version)}/`;

const start = Date.now();
while (true) {
    const res = await fetch(metaUrl, {
        headers: {
            Authorization: await auth.getAuthHeader(),
            Accept: 'application/json',
        },
    });
    if (res.status === 404) {
        process.exit(2); // Not uploaded yet
    }
    if (!res.ok) {
        const text = await res.text();
        console.error(`AMO version check failed (${res.status}): ${text}`);
        process.exit(1);
    }

    const data = await res.json();
    if (data?.channel && data.channel !== 'unlisted') {
        console.error(`Expected unlisted channel, got "${data.channel}".`);
        process.exit(1);
    }

    const file = data?.file;
    if (file?.status === 'public' && typeof file?.url === 'string' && file.url !== '') {
        const dlRes = await fetch(file.url, {
            headers: {
                Authorization: await auth.getAuthHeader(),
            },
        });
        if (!dlRes.ok) {
            console.error(`Failed to download signed XPI (${dlRes.status}).`);
            process.exit(1);
        }
        const buf = Buffer.from(await dlRes.arrayBuffer());
        const actualSha = crypto.createHash('sha256').update(buf).digest('hex');
        if (typeof file.hash === 'string' && file.hash.startsWith('sha256:')) {
            const expectedSha = file.hash.slice('sha256:'.length).toLowerCase();
            if (actualSha !== expectedSha) {
                console.error(`SHA-256 mismatch downloading signed XPI: expected ${expectedSha}, got ${actualSha}`);
                process.exit(1);
            }
        }
        fs.mkdirSync(outDir, { recursive: true });
        const outPath = path.join(outDir, `lunvex-mail-companion-${version}.xpi`);
        fs.writeFileSync(outPath, buf);
        console.log(JSON.stringify({ ok: true, outPath, sha256: actualSha, bytes: buf.length }));
        process.exit(0);
    }

    if (Date.now() - start >= timeoutMs) {
        console.error(`Timed out waiting for AMO approval (last status: ${file?.status || 'unknown'}).`);
        process.exit(3);
    }

    await new Promise((r) => setTimeout(r, 5000));
}
