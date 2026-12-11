// Minimal ephemeral page helpers injected ONLY on explicit user action (contextMenus / command) via activeTab.
// Never reads passwords, cookies, unrelated fields, or transmits the page URL to Lunvex Mail.

export function captureEditableTarget() {
    const active = document.activeElement;
    if (!document.hasFocus() || !active) {
        return { ok: false, reason: 'no_focus' };
    }
    const tag = (active.tagName || '').toLowerCase();
    const isInput = tag === 'input';
    const isTextarea = tag === 'textarea';
    if (!isInput && !isTextarea) {
        return { ok: false, reason: 'not_editable' };
    }
    const type = isInput ? String(active.type || 'text').toLowerCase() : 'textarea';
    if (isInput && !['email', 'text', 'search', 'url', ''].includes(type)) {
        return { ok: false, reason: 'unsupported_type' };
    }
    if (active.disabled || active.readOnly) {
        return { ok: false, reason: 'readonly' };
    }

    const token =
        typeof crypto?.randomUUID === 'function'
            ? crypto.randomUUID()
            : `${Date.now()}_${Math.random().toString(36).slice(2)}`;
    active.dataset.lvxTargetToken = token;

    return {
        ok: true,
        token,
        isEmpty: String(active.value || '').trim() === '',
        origin: window.location.origin,
    };
}

export function applyCapturedFill({ token, address, confirmText, changedMsg, filledMsg, copiedMsg }) {
    function showPageToast(text, isWarning = false) {
        try {
            const host = document.createElement('div');
            host.setAttribute('aria-live', 'polite');
            const shadow = host.attachShadow({ mode: 'closed' });
            const box = document.createElement('div');
            box.textContent = text;
            box.style.cssText = [
                'position:fixed',
                'right:16px',
                'bottom:16px',
                'z-index:2147483647',
                'max-width:340px',
                'padding:10px 14px',
                'border-radius:8px',
                'font:13px/1.4 system-ui,-apple-system,sans-serif',
                `background:${isWarning ? '#2a1f16' : '#17191b'}`,
                'color:#e3e6e4',
                `border:1px solid ${isWarning ? '#edbf66' : '#c4e86b'}`,
                'box-shadow:0 10px 28px rgba(0,0,0,0.45)',
            ].join(';');
            shadow.appendChild(box);
            (document.body || document.documentElement).appendChild(host);
            setTimeout(() => host.remove(), 3500);
        } catch {
            // Ignore Shadow DOM attachment issues cleanly
        }
    }

    async function fallbackCopy() {
        try {
            if (navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(address);
                return true;
            }
        } catch {
            // Fallback to hidden textarea selection inside user-gesture frame
        }
        try {
            const ta = document.createElement('textarea');
            ta.value = address;
            ta.setAttribute('readonly', '');
            ta.style.cssText = 'position:fixed;left:-9999px;top:-9999px;opacity:0;';
            document.body.appendChild(ta);
            ta.select();
            const ok = document.execCommand('copy');
            ta.remove();
            return ok;
        } catch {
            return false;
        }
    }

    if (!address) {
        return { ok: false, reason: 'no_address' };
    }

    const active = document.activeElement;
    if (!document.hasFocus() || !active || active.dataset?.lvxTargetToken !== token) {
        return fallbackCopy().then((copied) => {
            if (copied) showPageToast(changedMsg, true);
            return { ok: false, reason: 'target_changed', copied };
        });
    }

    delete active.dataset.lvxTargetToken;

    if (String(active.value || '').trim() !== '') {
        const proceed = window.confirm(confirmText);
        if (!proceed) {
            return { ok: false, reason: 'user_declined', copied: false };
        }
    }

    // Compatible with React/Vue controlled inputs via native prototype value setter
    const proto = active.tagName.toLowerCase() === 'textarea'
        ? HTMLTextAreaElement.prototype
        : HTMLInputElement.prototype;
    const desc = Object.getOwnPropertyDescriptor(proto, 'value');
    if (desc && typeof desc.set === 'function') {
        desc.set.call(active, address);
    } else {
        active.value = address;
    }

    active.dispatchEvent(new Event('input', { bubbles: true, cancelable: true }));
    active.dispatchEvent(new Event('change', { bubbles: true, cancelable: true }));
    showPageToast(filledMsg || copiedMsg);

    return { ok: true, copied: false };
}

export async function copyOnlyInTab({ text, toastText }) {
    let copied = false;
    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(text);
            copied = true;
        }
    } catch {
        copied = false;
    }
    if (!copied) {
        try {
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.cssText = 'position:fixed;left:-9999px;top:-9999px;opacity:0;';
            document.body.appendChild(ta);
            ta.select();
            copied = document.execCommand('copy');
            ta.remove();
        } catch {
            copied = false;
        }
    }
    if (copied && toastText) {
        try {
            const host = document.createElement('div');
            const shadow = host.attachShadow({ mode: 'closed' });
            const box = document.createElement('div');
            box.textContent = toastText;
            box.style.cssText = 'position:fixed;right:16px;bottom:16px;z-index:2147483647;padding:10px 14px;border-radius:8px;font:13px/1.4 system-ui,sans-serif;background:#17191b;color:#e3e6e4;border:1px solid #c4e86b;box-shadow:0 10px 28px rgba(0,0,0,0.45);';
            shadow.appendChild(box);
            (document.body || document.documentElement).appendChild(host);
            setTimeout(() => host.remove(), 3000);
        } catch {
            // Ignore
        }
    }
    return { copied };
}
