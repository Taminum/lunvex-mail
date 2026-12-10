/* Toast, aria-live, subtle Web Audio chime, and Desktop Notifications (no OTP leakage) */

import { t } from '/assets/js/i18n.js';

let toastTimer = null;

export function hideToast() {
    clearTimeout(toastTimer);
    toastTimer = null;
    const toast = document.getElementById('toast');
    if (toast) {
        toast.textContent = '';
        toast.hidden = true;
    }
}

export function showToast(text, options = null) {
    const toast = document.getElementById('toast');
    const live = document.getElementById('aria-live-region');
    const actionLabel = options && typeof options === 'object' ? options.actionLabel : null;
    const onAction = options && typeof options === 'object' && typeof options.onAction === 'function' ? options.onAction : null;
    const durationMs = options && typeof options === 'object' && Number.isFinite(Number(options.durationMs))
        ? Math.max(2000, Number(options.durationMs))
        : (actionLabel ? 6000 : 2600);

    if (toast) {
        toast.textContent = '';
        const textSpan = document.createElement('span');
        textSpan.className = 'toast-msg';
        textSpan.textContent = text;
        toast.appendChild(textSpan);

        if (actionLabel && onAction) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'toast-action-btn';
            btn.textContent = actionLabel;
            btn.addEventListener('click', () => {
                clearTimeout(toastTimer);
                toast.hidden = true;
                onAction();
            });
            toast.appendChild(btn);
        }
        toast.hidden = false;
    }
    if (live) {
        live.textContent = text;
    }
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => {
        if (toast) toast.hidden = true;
    }, durationMs);
}

export async function copyToClipboard(text, successLabel, { silentOnFailure = false } = {}) {
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
            showToast(`${successLabel}: ${text}`);
            return true;
        }
    } catch {
        // Fall through to execCommand fallback cleanly
    }

    try {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        const ok = document.execCommand('copy');
        document.body.removeChild(ta);
        if (ok) {
            showToast(`${successLabel}: ${text}`);
            return true;
        }
    } catch {
        // Clipboard fully blocked
    }

    if (!silentOnFailure) {
        showToast(t('common.copyFailed', { value: text }));
    }
    return false;
}

export function playSubtleChime() {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return;
    try {
        const ctx = new AudioCtx();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(660, ctx.currentTime);
        osc.frequency.exponentialRampToValueAtTime(880, ctx.currentTime + 0.08);
        gain.gain.setValueAtTime(0.05, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.22);
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start();
        osc.stop(ctx.currentTime + 0.23);
        setTimeout(() => ctx.close().catch(() => {}), 300);
    } catch {
        // Autoplay restriction before user interaction is benign
    }
}

export function notifyNewMessages(newMessages, settings) {
    if (!newMessages || newMessages.length === 0) return;

    if (settings.soundEnabled) {
        playSubtleChime();
    }

    const bodyText =
        newMessages.length === 1
            ? t('notifications.newMailBody', { recipient: newMessages[0].envelopeRecipient })
            : t('notifications.newMailCountBody', { count: newMessages.length });

    showToast(bodyText);

    // Privacy rule: NEVER reveal OTP codes or message bodies on lock-screen desktop notifications.
    if (
        settings.desktopNotifications &&
        typeof Notification !== 'undefined' &&
        Notification.permission === 'granted'
    ) {
        try {
            new Notification(t('notifications.newMailTitle'), {
                body: bodyText,
                tag: 'lunvex-new-mail',
                icon: '/assets/icons/icon-192.png',
            });
        } catch {
            // Some mobile/browser contexts disallow direct Notification constructor
        }
    }
}
