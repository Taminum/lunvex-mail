import test from 'node:test';
import assert from 'node:assert/strict';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import {
    DEFAULT_DEV_EXTENSION_ID,
    DEFAULT_DEV_ORIGIN,
    normalizeOrigin,
    resolveBuildSettings,
    toHostPermissionPattern,
    validateExtensionId,
} from '../src/shared/build-config.mjs';

test('normalizeOrigin normalizes valid https origin and preserves non-default port', () => {
    assert.equal(normalizeOrigin('https://Mail.Example.Test/'), 'https://mail.example.test');
    assert.equal(normalizeOrigin('https://mail.example.test:8443'), 'https://mail.example.test:8443');
    assert.equal(toHostPermissionPattern('https://mail.example.test:8443'), 'https://mail.example.test/*');
    assert.equal(toHostPermissionPattern('https://mail.example.test'), 'https://mail.example.test/*');
});

test('normalizeOrigin rejects http in distribution mode and invalid paths, query, fragments, or userinfo', () => {
    assert.throws(() => normalizeOrigin('', { allowHttp: false }), /non-empty/);
    assert.throws(() => normalizeOrigin('http://mail.example.test', { allowHttp: false }), /https:\/\//);
    assert.equal(normalizeOrigin('http://127.0.0.1:8080', { allowHttp: true }), 'http://127.0.0.1:8080');
    assert.throws(() => normalizeOrigin('https://user:pass@mail.example.test', { allowHttp: false }), /userinfo/);
    assert.throws(() => normalizeOrigin('https://mail.example.test/subpath', { allowHttp: false }), /path/);
    assert.throws(() => normalizeOrigin('https://mail.example.test/?a=1', { allowHttp: false }), /query/);
    assert.throws(() => normalizeOrigin('https://mail.example.test/#frag', { allowHttp: false }), /fragment/);
    assert.throws(() => normalizeOrigin('ftp://mail.example.test', { allowHttp: true }), /https: or http:/);
});

test('validateExtensionId enforces Gecko email or braced UUID format and blocks doc placeholder on prod builds', () => {
    assert.equal(validateExtensionId('companion@custom-test.invalid'), 'companion@custom-test.invalid');
    assert.equal(
        validateExtensionId('{12345678-1234-4123-8123-123456789abc}'),
        '{12345678-1234-4123-8123-123456789abc}',
    );
    assert.throws(() => validateExtensionId(''), /required/);
    assert.throws(() => validateExtensionId('invalid-id-without-domain'), /Gecko/);
    assert.throws(() => validateExtensionId('bad id@example.test'), /whitespace/);
    assert.throws(() => validateExtensionId('companion@mail.example.com'), /placeholder/);
    assert.equal(
        validateExtensionId('companion@mail.example.com', { allowExamplePlaceholder: true }),
        'companion@mail.example.com',
    );
});

test('resolveBuildSettings supports dev-only mode and enforces prod env parameters otherwise', () => {
    const dev = resolveBuildSettings({ env: {}, argv: ['--dev-only'] });
    assert.equal(dev.devOnly, true);
    assert.equal(dev.devOrigin, DEFAULT_DEV_ORIGIN);
    assert.equal(dev.extensionId, DEFAULT_DEV_EXTENSION_ID);

    assert.throws(() => resolveBuildSettings({ env: {}, argv: [] }), /LUNVEX_ORIGIN/);
    assert.throws(() => resolveBuildSettings({
        env: { LUNVEX_ORIGIN: 'https://mail.custom-test.invalid' },
        argv: [],
    }), /LUNVEX_EXTENSION_ID/);
    assert.throws(() => resolveBuildSettings({
        env: {
            LUNVEX_ORIGIN: 'https://mail.custom-test.invalid',
            LUNVEX_EXTENSION_ID: 'companion@mail.example.com',
        },
        argv: [],
    }), /placeholder/);

    const prod = resolveBuildSettings({
        env: {
            LUNVEX_ORIGIN: 'https://mail.custom-test.invalid:8443/',
            LUNVEX_EXTENSION_ID: 'companion@custom-test.invalid',
        },
        argv: [],
    });
    assert.equal(prod.devOnly, false);
    assert.equal(prod.origin, 'https://mail.custom-test.invalid:8443');
    assert.equal(prod.hostPermission, 'https://mail.custom-test.invalid/*');
    assert.equal(prod.extensionId, 'companion@custom-test.invalid');
    assert.equal(prod.updateUrl, 'https://mail.custom-test.invalid:8443/downloads/extensions/updates.json');
});

test('extension/scripts/build.mjs fails cleanly when required distribution env vars are missing', () => {
    const extRoot = path.resolve(import.meta.dirname, '..');
    const scriptPath = path.join(extRoot, 'scripts', 'build.mjs');
    const cleanEnv = { ...process.env };
    delete cleanEnv.LUNVEX_ORIGIN;
    delete cleanEnv.LUNVEX_EXTENSION_ID;
    delete cleanEnv.LUNVEX_UPDATE_URL;

    assert.throws(() => {
        execFileSync(process.execPath, [scriptPath], { env: cleanEnv, stdio: 'pipe' });
    });
});
