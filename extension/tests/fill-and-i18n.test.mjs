import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';

import { applyCapturedFill, captureEditableTarget } from '../src/content/fill.js';
import { formatUtcToLocal, tr } from '../src/shared/i18n.js';

function collectLeafKeys(obj, prefix = '') {
    const out = [];
    for (const [k, v] of Object.entries(obj)) {
        const next = prefix ? `${prefix}.${k}` : k;
        if (v && typeof v === 'object' && !Array.isArray(v)) {
            out.push(...collectLeafKeys(v, next));
        } else {
            out.push(next);
        }
    }
    return out;
}

test('Extension i18n dictionary has full EN/RU key parity and no unresolved fallbacks', async () => {
    const i18nSource = fs.readFileSync(
        path.resolve(import.meta.dirname, '..', 'src', 'shared', 'i18n.js'),
        'utf8'
    );
    // Spot-check all top-level and nested sections via tr() helper + formatUtcToLocal
    assert.equal(tr('en', 'appName'), 'Lunvex Mail');
    assert.equal(tr('ru', 'appName'), 'Lunvex Mail');
    assert.equal(tr('en', 'ttlPresets.never'), 'Permanent');
    assert.equal(tr('ru', 'ttlPresets.never'), 'Постоянный');
    assert.equal(tr('en', 'errors.TOKEN_REVOKED').includes('revoked'), true);
    assert.equal(tr('ru', 'errors.TOKEN_REVOKED').includes('отозван'), true);
    assert.equal(tr('en', 'syncingTitle').length > 0, true);
    assert.equal(tr('ru', 'syncingTitle').length > 0, true);
    assert.equal(tr('en', 'errors.INSUFFICIENT_SCOPE').length > 0, true);
    assert.equal(tr('ru', 'errors.INSUFFICIENT_SCOPE').length > 0, true);
    assert.notEqual(formatUtcToLocal('en', '2026-12-10T10:00:00Z'), '');

    // Verify EN and RU blocks inside i18n.js define exact same set of keys
    const enMatch = i18nSource.match(/\ben:\s*\{([\s\S]*?)\n\s*\},\n\s*ru:\s*\{/);
    const ruMatch = i18nSource.match(/\bru:\s*\{([\s\S]*?)\n\s*\},\n\};/);
    assert.ok(enMatch && ruMatch, 'i18n.js should contain en and ru sections');
    const enObj = new Function(`return ({${enMatch[1]}});`)();
    const ruObj = new Function(`return ({${ruMatch[1]}});`)();
    const enKeys = new Set(collectLeafKeys(enObj));
    const ruKeys = new Set(collectLeafKeys(ruObj));

    const missingInRu = [...enKeys].filter((k) => !ruKeys.has(k));
    const missingInEn = [...ruKeys].filter((k) => !enKeys.has(k));
    assert.deepEqual(missingInRu, [], `Missing keys in RU: ${missingInRu.join(', ')}`);
    assert.deepEqual(missingInEn, [], `Missing keys in EN: ${missingInEn.join(', ')}`);
});

function installDomEnv(activeElement, { hasFocus = true, confirmResult = true, clipboardOk = true } = {}) {
    const dispatched = [];
    const copied = [];
    const addedNodes = [];

    class FakeInput {
        constructor(props = {}) {
            this.tagName = props.tagName || 'INPUT';
            this.type = props.type ?? 'email';
            this.disabled = Boolean(props.disabled);
            this.readOnly = Boolean(props.readOnly);
            this.dataset = {};
            this._value = props.value ?? '';
        }
        get value() {
            return this._value;
        }
        set value(v) {
            this._value = String(v);
        }
        dispatchEvent(ev) {
            dispatched.push(ev.type);
            return true;
        }
    }

    const fakeDoc = {
        activeElement,
        hasFocus: () => hasFocus,
        body: {
            appendChild(node) {
                addedNodes.push(node);
            },
        },
        documentElement: {
            appendChild(node) {
                addedNodes.push(node);
            },
        },
        createElement(tag) {
            return {
                tagName: tag.toUpperCase(),
                attributes: {},
                style: {},
                setAttribute(k, v) { this.attributes[k] = v; },
                attachShadow() {
                    return {
                        appendChild(child) {
                            addedNodes.push(child);
                        },
                    };
                },
                remove() {},
            };
        },
    };

    const prev = {
        document: globalThis.document,
        window: globalThis.window,
        HTMLInputElement: globalThis.HTMLInputElement,
        HTMLTextAreaElement: globalThis.HTMLTextAreaElement,
        Event: globalThis.Event,
    };

    globalThis.document = fakeDoc;
    globalThis.window = {
        location: { origin: 'https://shop.example' },
        confirm: () => confirmResult,
    };
    globalThis.HTMLInputElement = FakeInput;
    globalThis.HTMLTextAreaElement = FakeInput;
    globalThis.Event = class FakeEvent {
        constructor(type, init = {}) {
            this.type = type;
            Object.assign(this, init);
        }
    };
    Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: {
            clipboard: {
                async writeText(txt) {
                    if (!clipboardOk) throw new Error('clipboard denied');
                    copied.push(txt);
                },
            },
        },
    });

    return {
        FakeInput,
        dispatched,
        copied,
        restore() {
            globalThis.document = prev.document;
            globalThis.window = prev.window;
            globalThis.HTMLInputElement = prev.HTMLInputElement;
            globalThis.HTMLTextAreaElement = prev.HTMLTextAreaElement;
            globalThis.Event = prev.Event;
        },
    };
}

test('captureEditableTarget and applyCapturedFill validate focus, non-empty confirm, and target changes', async () => {
    // 1. Password field is rejected
    {
        const env = installDomEnv(null);
        const pwInput = new env.FakeInput({ type: 'password' });
        globalThis.document.activeElement = pwInput;
        try {
            const cap = captureEditableTarget();
            assert.equal(cap.ok, false);
            assert.equal(cap.reason, 'unsupported_type');
        } finally {
            env.restore();
        }
    }

    // 2. Empty email input gets captured and filled via native setter + input/change events
    {
        const env = installDomEnv(null);
        const emailInput = new env.FakeInput({ type: 'email', value: '' });
        globalThis.document.activeElement = emailInput;
        try {
            const cap = captureEditableTarget();
            assert.equal(cap.ok, true);
            assert.equal(cap.isEmpty, true);
            const res = applyCapturedFill({
                token: cap.token,
                address: 'alias1@example.test',
                confirmText: 'Overwrite?',
                changedMsg: 'Changed',
                filledMsg: 'Filled',
                copiedMsg: 'Copied',
            });
            assert.equal(res.ok, true);
            assert.equal(emailInput.value, 'alias1@example.test');
            assert.deepEqual(env.dispatched, ['input', 'change']);
        } finally {
            env.restore();
        }
    }

    // 3. Non-empty field respects declined confirm
    {
        const env = installDomEnv(null, { confirmResult: false });
        const emailInput = new env.FakeInput({ type: 'email', value: 'existing@site.test' });
        globalThis.document.activeElement = emailInput;
        try {
            const cap = captureEditableTarget();
            const res = applyCapturedFill({
                token: cap.token,
                address: 'alias2@example.test',
                confirmText: 'Overwrite?',
                changedMsg: 'Changed',
                filledMsg: 'Filled',
                copiedMsg: 'Copied',
            });
            assert.equal(res.ok, false);
            assert.equal(res.reason, 'user_declined');
            assert.equal(emailInput.value, 'existing@site.test');
        } finally {
            env.restore();
        }
    }

    // 4. Focus/target change aborts fill cleanly and copies to clipboard
    {
        const env = installDomEnv(null);
        const firstInput = new env.FakeInput({ type: 'email', value: '' });
        const secondInput = new env.FakeInput({ type: 'email', value: '' });
        globalThis.document.activeElement = firstInput;
        try {
            const cap = captureEditableTarget();
            globalThis.document.activeElement = secondInput;
            const res = await applyCapturedFill({
                token: cap.token,
                address: 'alias3@example.test',
                confirmText: 'Overwrite?',
                changedMsg: 'Changed',
                filledMsg: 'Filled',
                copiedMsg: 'Copied',
            });
            assert.equal(res.ok, false);
            assert.equal(res.reason, 'target_changed');
            assert.equal(res.copied, true);
            assert.equal(firstInput.value, '');
            assert.equal(secondInput.value, '');
            assert.deepEqual(env.copied, ['alias3@example.test']);
        } finally {
            env.restore();
        }
    }
});
