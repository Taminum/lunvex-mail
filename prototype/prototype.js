/* Lunvex Mail — Interactive Visual Prototype (Synthetic Data Only) */

const SYNTHETIC_ADDRESSES = [
    {
        id: 'addr-1',
        localPart: 'gh-dev-91',
        fullAddress: 'gh-dev-91@example.test',
        siteDomain: 'github.com',
        ttlPreset: 'never',
        status: 'active',
        ttlLabel: 'Бессрочный',
        expiresInMinutes: null,
        expiresAtDisplay: null,
    },
    {
        id: 'addr-2',
        localPart: 'nordcloud-test',
        fullAddress: 'nordcloud-test@example.test',
        siteDomain: 'nordcloud.example',
        ttlPreset: '10m',
        status: 'active',
        ttlLabel: '8м осталось',
        expiresInMinutes: 8,
        expiresAtDisplay: 'Сегодня, 04:10',
    },
    {
        id: 'addr-3',
        localPart: 'vostok-shop',
        fullAddress: 'vostok-shop@example.test',
        siteDomain: 'vostok-shop.example',
        ttlPreset: '24h',
        status: 'active',
        ttlLabel: '23ч 15м',
        expiresInMinutes: 1395,
        expiresAtDisplay: 'Завтра, 03:17',
    },
    {
        id: 'addr-4',
        localPart: 'ticket-fast',
        fullAddress: 'ticket-fast@example.test',
        siteDomain: 'cinema.example',
        ttlPreset: '7d',
        status: 'paused',
        ttlLabel: 'На паузе · 6д',
        expiresInMinutes: 8640,
        expiresAtDisplay: 'Через 6 дней',
    },
    {
        id: 'addr-5',
        localPart: 'promo-archive',
        fullAddress: 'promo-archive@example.test',
        siteDomain: 'store.example',
        ttlPreset: '1h',
        status: 'expired',
        ttlLabel: 'Истёк 2ч назад',
        expiresInMinutes: -120,
        expiresAtDisplay: 'Истёк 02:02',
    },
];

const SYNTHETIC_MESSAGES = [
    {
        id: 'msg-101',
        addressId: 'addr-2',
        envelopeRecipient: 'nordcloud-test@example.test',
        headerTo: 'nordcloud-test@example.test',
        senderName: 'NordCloud Auth',
        senderAddress: 'security@nordcloud.example',
        subject: 'Код подтверждения входа: 847291',
        snippet: 'Используйте одноразовый код 847291 для подтверждения входа в консоль.',
        receivedAtLabel: '2 мин назад',
        receivedAtUtc: '2026-12-01 23:00:12 UTC',
        category: 'otp',
        categoryLabel: 'Коды подтверждения',
        isRead: false,
        isPinned: false,
        otpCode: '847291',
        otpContext: 'Код подтверждения входа',
        remoteBlockedCount: 2,
        attachments: [],
        plainBody:
            'Здравствуйте!\n\nДля завершения входа в панель NordCloud введите одноразовый код:\n\n847291\n\nКод действителен 10 минут. Если вы не запрашивали вход, проигнорируйте это письмо.',
        htmlBody: `
            <div style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; color: #1f2937; line-height: 1.6;">
                <p style="margin: 0 0 12px;">Здравствуйте!</p>
                <p style="margin: 0 0 16px;">Для завершения входа в панель управления <strong>NordCloud</strong> введите одноразовый код подтверждения:</p>
                <div style="margin: 0 0 16px; padding: 14px 18px; background: #f3f6f8; border: 1px solid #d5dfe6; border-radius: 8px; font-family: monospace; font-size: 22px; font-weight: 700; letter-spacing: 0.14em; color: #0f766e;">
                    847291
                </div>
                <p style="margin: 0 0 12px; font-size: 13.5px; color: #475569;">Код действителен 10 минут. Запрос выполнен из браузера Firefox.</p>
                <p style="margin: 0; font-size: 13px; color: #64748b;">Если вы не запрашивали этот вход, просто удалите письмо.</p>
            </div>
        `,
        rawHeaders:
            'Return-Path: <bounce+992@nordcloud.example>\nDelivered-To: nordcloud-test@example.test\nReceived: from mx1.nordcloud.example (mx1.nordcloud.example [198.51.100.24])\n\tby mail.example.test (Postfix) with ESMTPS id 4B91C20A\n\tfor <nordcloud-test@example.test>; Tue, 01 Dec 2026 23:00:12 +0000 (UTC)\nFrom: NordCloud Auth <security@nordcloud.example>\nTo: nordcloud-test@example.test\nSubject: =?UTF-8?B?0JrQvtC0INC/0L7RgtCy0LXRgNC20LTQtdC90LjRjyDQstGF0L7QtNCwOiA4NDcyOTE=?=\nMessage-ID: <auth-847291@nordcloud.example>\nMIME-Version: 1.0\nContent-Type: multipart/alternative; boundary="nc-part-1"',
    },
    {
        id: 'msg-102',
        addressId: 'addr-1',
        envelopeRecipient: 'gh-dev-91@example.test',
        headerTo: 'team-alias@external.example (доставлено по BCC)',
        senderName: 'GitHub',
        senderAddress: 'noreply@github.com',
        subject: '[GitHub] Подтверждение добавления SSH-ключа',
        snippet: 'Новый ключ ED25519 «workstation-home» был добавлен в ваш аккаунт.',
        receivedAtLabel: '18 мин назад',
        receivedAtUtc: '2026-12-01 22:44:05 UTC',
        category: 'account',
        categoryLabel: 'Регистрация / аккаунт',
        isRead: false,
        isPinned: true,
        otpCode: null,
        otpContext: null,
        remoteBlockedCount: 1,
        attachments: [],
        plainBody:
            'К вашей учётной записи GitHub добавлен новый SSH-ключ:\n\nНазвание: workstation-home\nОтпечаток: SHA256:4kP9...xQ8m\n\nОбратите внимание: заголовок To отличается от SMTP envelope получателя (BCC-маршрутизация сохранена корректно).',
        htmlBody: `
            <div style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; color: #1f2937; line-height: 1.6;">
                <h2 style="margin: 0 0 10px; font-size: 16px; color: #111827;">Добавлен новый SSH-ключ</h2>
                <p style="margin: 0 0 12px;">К вашей учётной записи добавлен ключ <strong>workstation-home</strong> (ED25519).</p>
                <table style="width: 100%; border-collapse: collapse; margin: 0 0 14px; font-size: 13.5px;">
                    <tr>
                        <td style="padding: 6px 10px; border: 1px solid #e2e8f0; color: #64748b; width: 130px;">Отпечаток</td>
                        <td style="padding: 6px 10px; border: 1px solid #e2e8f0; font-family: monospace;">SHA256:4kP9n2...xQ8m</td>
                    </tr>
                    <tr>
                        <td style="padding: 6px 10px; border: 1px solid #e2e8f0; color: #64748b;">Маршрутизация</td>
                        <td style="padding: 6px 10px; border: 1px solid #e2e8f0;">SMTP envelope: <code>gh-dev-91@example.test</code></td>
                    </tr>
                </table>
                <p style="margin: 0; font-size: 13px; color: #475569;">Если это действие выполнили вы, никаких дополнительных шагов не требуется.</p>
            </div>
        `,
        rawHeaders:
            'Return-Path: <noreply@github.com>\nX-Original-Envelope-To: gh-dev-91@example.test\nFrom: GitHub <noreply@github.com>\nTo: team-alias@external.example\nSubject: [GitHub] Подтверждение добавления SSH-ключа\nMessage-ID: <key-notify-992@github.com>\nContent-Type: text/html; charset=UTF-8',
    },
    {
        id: 'msg-103',
        addressId: 'addr-3',
        envelopeRecipient: 'vostok-shop@example.test',
        headerTo: 'vostok-shop@example.test',
        senderName: 'Магазин «Восток»',
        senderAddress: 'orders@vostok-shop.example',
        subject: 'Заказ #VS-408219 передан в доставку + чек',
        snippet: 'Сборный заказ №VS-408219 отправлен. Чек и гарантийный талон во вложении.',
        receivedAtLabel: '1 ч назад',
        receivedAtUtc: '2026-12-01 21:58:00 UTC',
        category: 'orders',
        categoryLabel: 'Покупки / заказы',
        isRead: false,
        isPinned: false,
        otpCode: null,
        otpContext: null,
        remoteBlockedCount: 3,
        attachments: [
            { id: 'att-1', name: 'receipt-VS-408219.pdf', size: '142 КБ', mime: 'application/pdf' },
            { id: 'att-2', name: 'warranty-card.png', size: '38 КБ', mime: 'image/png' },
        ],
        plainBody:
            'Добрый день!\n\nВаш заказ №VS-408219 передан курьерской службе.\nНомер отслеживания: TRACK-9918204-RU (не является OTP-кодом).\n\nЭлектронный чек приложен к этому письму.',
        htmlBody: `
            <div style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; color: #1f2937; line-height: 1.6;">
                <p style="margin: 0 0 10px;">Добрый день!</p>
                <p style="margin: 0 0 12px;">Ваш заказ <strong>№VS-408219</strong> передан в службу доставки. Плановая дата получения: 3 декабря.</p>
                <p style="margin: 0 0 12px; font-size: 13.5px; color: #475569;">Номер заказа и трек-номер <code>TRACK-9918204-RU</code> сохранены корректно без ложного определения как OTP.</p>
                <p style="margin: 0;"><a href="https://vostok-shop.example/orders/VS-408219" target="_blank" rel="noopener noreferrer" style="color: #0f766e;">Открыть страницу заказа</a></p>
            </div>
        `,
        rawHeaders:
            'Return-Path: <orders@vostok-shop.example>\nFrom: "Магазин «Восток»" <orders@vostok-shop.example>\nTo: vostok-shop@example.test\nSubject: Заказ #VS-408219 передан в доставку + чек\nMessage-ID: <vs-408219@vostok-shop.example>\nContent-Type: multipart/mixed; boundary="vs-mixed-91"',
    },
    {
        id: 'msg-104',
        addressId: 'addr-1',
        envelopeRecipient: 'gh-dev-91@example.test',
        headerTo: 'gh-dev-91@example.test',
        senderName: 'CI Runner Alerts',
        senderAddress: 'alerts@ci.example',
        subject: 'Код подтверждения токена деплоя: 394-018',
        snippet: 'Введите код 394-018 для выпуска read-only deploy-токена.',
        receivedAtLabel: 'Вчера, 19:14',
        receivedAtUtc: '2026-12-01 14:14:00 UTC',
        category: 'otp',
        categoryLabel: 'Коды подтверждения',
        isRead: true,
        isPinned: false,
        otpCode: '394018',
        otpContext: 'Код выпуска токена',
        remoteBlockedCount: 0,
        attachments: [],
        plainBody: 'Для подтверждения выпуска токена введите код: 394-018.\nСрок действия — 15 минут.',
        htmlBody: null,
        rawHeaders:
            'Return-Path: <alerts@ci.example>\nFrom: CI Runner Alerts <alerts@ci.example>\nTo: gh-dev-91@example.test\nSubject: Код подтверждения токена деплоя: 394-018\nContent-Type: text/plain; charset=UTF-8',
    },
    {
        id: 'msg-105',
        addressId: 'addr-5',
        envelopeRecipient: 'promo-archive@example.test',
        headerTo: 'promo-archive@example.test',
        senderName: 'Store Archive',
        senderAddress: 'billing@store.example',
        subject: 'Лицензионный ключ продления (сохранено в архиве)',
        snippet: 'Закреплённое письмо сохранено после истечения временного адреса.',
        receivedAtLabel: '28 нояб.',
        receivedAtUtc: '2026-11-28 10:20:00 UTC',
        category: 'orders',
        categoryLabel: 'Покупки / заказы',
        isRead: true,
        isPinned: true,
        otpCode: null,
        otpContext: null,
        remoteBlockedCount: 0,
        attachments: [
            { id: 'att-3', name: 'license-certificate.txt', size: '4 КБ', mime: 'text/plain' },
        ],
        plainBody:
            'Ваше закреплённое письмо сохранено в архиве владельца, несмотря на то что временный адрес promo-archive@example.test уже истёк.\n\nУдаление возможно только вручную.',
        htmlBody: null,
        rawHeaders:
            'Return-Path: <billing@store.example>\nFrom: Store Archive <billing@store.example>\nTo: promo-archive@example.test\nSubject: Лицензионный ключ продления (сохранено в архиве)\nContent-Type: text/plain; charset=UTF-8',
    },
];

const state = {
    theme: 'light',
    mobileView: 'addresses', // 'addresses' | 'inbox' | 'reader'
    addressTab: 'active', // 'active' | 'archive'
    selectedScope: 'all', // 'all' | addressId
    selectedMessageId: 'msg-101',
    searchQuery: '',
    categoryFilter: 'all', // 'all' | 'otp' | 'account' | 'orders' | 'notifications' | 'other'
    unreadOnly: false,
    pinnedOnly: false,
    attachmentsOnly: false,
    dismissedOtpIds: new Set(),
    showRawHeaders: false,
    readerViewMode: 'auto', // 'auto' | 'plain'
    offlineSimulated: false,
    railWidth: 304,
    listWidth: 432,
    addresses: structuredClone(SYNTHETIC_ADDRESSES),
    messages: structuredClone(SYNTHETIC_MESSAGES),
    createMode: 'random',
    createTtl: '24h',
    cmdSelectedIndex: 0,
};

const els = {
    appShell: document.getElementById('app-shell'),
    workspace: document.getElementById('workspace'),
    mobileBackBtn: document.getElementById('mobile-back-btn'),
    mobileBackLabel: document.getElementById('mobile-back-label'),
    syncStatus: document.getElementById('sync-status'),
    syncStatusText: document.getElementById('sync-status-text'),
    statusBanner: document.getElementById('status-banner'),
    statusBannerText: document.getElementById('status-banner-text'),
    searchInput: document.getElementById('search-input'),
    mobileSearchInput: document.getElementById('mobile-search-input'),
    themeToggleBtn: document.getElementById('theme-toggle-btn'),
    themeIconUse: document.getElementById('theme-icon-use'),
    allInboxBtn: document.getElementById('all-inbox-btn'),
    allUnreadCount: document.getElementById('all-unread-count'),
    addressList: document.getElementById('address-list'),
    railTabs: document.querySelectorAll('.rail-tab'),
    listScopeTitle: document.getElementById('list-scope-title'),
    listCopyScopeBtn: document.getElementById('list-copy-scope-btn'),
    listScopeTtl: document.getElementById('list-scope-ttl'),
    filterChips: document.querySelectorAll('[data-filter-cat]'),
    unreadToggleBtn: document.getElementById('filter-unread-btn'),
    pinnedToggleBtn: document.getElementById('filter-pinned-btn'),
    filesToggleBtn: document.getElementById('filter-files-btn'),
    otpStrip: document.getElementById('otp-strip'),
    otpStripLabel: document.getElementById('otp-strip-label'),
    otpStripCode: document.getElementById('otp-strip-code'),
    otpStripCopyBtn: document.getElementById('otp-strip-copy-btn'),
    otpStripDismissBtn: document.getElementById('otp-strip-dismiss-btn'),
    messageList: document.getElementById('message-list'),
    listPaginationInfo: document.getElementById('list-pagination-info'),
    readerEmpty: document.getElementById('reader-empty'),
    readerArticle: document.getElementById('reader-article'),
    readerSubject: document.getElementById('reader-subject'),
    readerSender: document.getElementById('reader-sender'),
    readerEnvelope: document.getElementById('reader-envelope'),
    readerHeaderTo: document.getElementById('reader-header-to'),
    readerDate: document.getElementById('reader-date'),
    readerCategory: document.getElementById('reader-category'),
    readerPinBtn: document.getElementById('reader-pin-btn'),
    readerUnreadBtn: document.getElementById('reader-unread-btn'),
    readerModeBtn: document.getElementById('reader-mode-btn'),
    readerEmlBtn: document.getElementById('reader-eml-btn'),
    readerDeleteBtn: document.getElementById('reader-delete-btn'),
    readerRemoteNotice: document.getElementById('reader-remote-notice'),
    readerRemoteNoticeText: document.getElementById('reader-remote-notice-text'),
    readerOtpCard: document.getElementById('reader-otp-card'),
    readerOtpValue: document.getElementById('reader-otp-value'),
    readerOtpContext: document.getElementById('reader-otp-context'),
    readerOtpCopyBtn: document.getElementById('reader-otp-copy-btn'),
    readerAttachments: document.getElementById('reader-attachments'),
    readerIframe: document.getElementById('reader-iframe'),
    readerPlain: document.getElementById('reader-plain'),
    headersToggleBtn: document.getElementById('headers-toggle-btn'),
    rawHeadersBox: document.getElementById('raw-headers-box'),
    createModal: document.getElementById('create-modal'),
    createModeBtns: document.querySelectorAll('[data-create-mode]'),
    manualFieldGroup: document.getElementById('manual-field-group'),
    manualLocalInput: document.getElementById('manual-local-input'),
    siteDomainInput: document.getElementById('site-domain-input'),
    ttlOptions: document.querySelectorAll('[data-ttl-preset]'),
    ttlPreviewHint: document.getElementById('ttl-preview-hint'),
    cmdModal: document.getElementById('cmd-modal'),
    cmdInput: document.getElementById('cmd-input'),
    cmdList: document.getElementById('cmd-list'),
    toast: document.getElementById('toast'),
    liveRegion: document.getElementById('aria-live-region'),
};

function iconSvg(name, extraClass = '') {
    return `<svg class="icon ${extraClass}" aria-hidden="true"><use href="#icon-${name}"></use></svg>`;
}

let toastTimer = null;
function showToast(text) {
    els.toast.textContent = text;
    els.toast.hidden = false;
    els.liveRegion.textContent = text;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => {
        els.toast.hidden = true;
    }, 2200);
}

async function copyText(text, label) {
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
        } else {
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
        }
        showToast(label ? `${label}: ${text}` : `Скопировано: ${text}`);
    } catch {
        showToast(`Не удалось автоматически скопировать. Значение: ${text}`);
    }
}

function setTheme(theme) {
    state.theme = theme;
    document.documentElement.setAttribute('data-theme', theme);
    els.themeIconUse.setAttribute('href', theme === 'dark' ? '#icon-sun' : '#icon-moon');
    els.themeToggleBtn.setAttribute(
        'aria-label',
        theme === 'dark' ? 'Переключить на светлую тему' : 'Переключить на тёмную тему'
    );
    renderReader();
}

function isMobileViewport() {
    return window.matchMedia('(max-width: 900px)').matches;
}

function setMobileView(view, pushHistory = true) {
    state.mobileView = view;
    els.appShell.setAttribute('data-mobile-view', view);
    if (view === 'addresses') {
        els.mobileBackBtn.hidden = true;
    } else if (view === 'inbox') {
        els.mobileBackBtn.hidden = false;
        els.mobileBackLabel.textContent = 'Адреса';
    } else {
        els.mobileBackBtn.hidden = false;
        els.mobileBackLabel.textContent = 'Входящие';
    }
    if (pushHistory && isMobileViewport()) {
        history.pushState({ mobileView: view }, '');
    }
}

function getFilteredAddresses() {
    return state.addresses.filter((addr) => {
        if (state.addressTab === 'active') {
            return addr.status === 'active' || addr.status === 'paused';
        }
        return addr.status === 'expired';
    });
}

function getFilteredMessages() {
    const q = state.searchQuery.trim().toLowerCase();
    return state.messages.filter((msg) => {
        if (state.selectedScope !== 'all' && msg.addressId !== state.selectedScope) {
            return false;
        }
        if (state.categoryFilter !== 'all' && msg.category !== state.categoryFilter) {
            return false;
        }
        if (state.unreadOnly && msg.isRead) {
            return false;
        }
        if (state.pinnedOnly && !msg.isPinned) {
            return false;
        }
        if (state.attachmentsOnly && msg.attachments.length === 0) {
            return false;
        }
        if (q !== '') {
            const hay = [
                msg.subject,
                msg.senderName,
                msg.senderAddress,
                msg.envelopeRecipient,
                msg.snippet,
                msg.otpCode || '',
            ]
                .join(' ')
                .toLowerCase();
            if (!hay.includes(q)) {
                return false;
            }
        }
        return true;
    });
}

function renderAddresses() {
    const totalUnread = state.messages.filter((m) => !m.isRead).length;
    els.allUnreadCount.textContent = String(totalUnread);
    els.allUnreadCount.hidden = totalUnread === 0;
    els.allInboxBtn.classList.toggle('is-active', state.selectedScope === 'all');

    els.railTabs.forEach((btn) => {
        btn.classList.toggle('is-active', btn.dataset.railTab === state.addressTab);
    });

    const visibleAddresses = getFilteredAddresses();
    if (visibleAddresses.length === 0) {
        els.addressList.innerHTML = `
            <div class="empty-state" style="min-height: 160px; padding: 20px 12px;">
                <p class="empty-state-title">Нет адресов в этой группе</p>
                <p class="empty-state-desc">Создайте новый адрес или переключитесь между активными и архивом.</p>
            </div>
        `;
        return;
    }

    els.addressList.innerHTML = visibleAddresses
        .map((addr) => {
            const unread = state.messages.filter((m) => m.addressId === addr.id && !m.isRead).length;
            const isSelected = state.selectedScope === addr.id;
            const ttlClass =
                addr.status === 'paused'
                    ? 'is-paused'
                    : addr.status === 'expired'
                      ? 'is-expired'
                      : addr.expiresInMinutes !== null && addr.expiresInMinutes <= 15
                        ? 'is-soon'
                        : '';
            const ttlIcon =
                addr.ttlPreset === 'never'
                    ? 'infinity'
                    : addr.status === 'paused'
                      ? 'pause'
                      : 'clock';

            return `
                <div class="address-item ${isSelected ? 'is-active' : ''}" data-address-id="${addr.id}">
                    <div class="address-item-top">
                        <button type="button" class="address-select-btn" data-select-address="${addr.id}" title="${addr.fullAddress}">
                            <span class="address-email">${addr.fullAddress}</span>
                        </button>
                        <div class="address-quick-actions">
                            <button type="button" class="icon-mini-btn" data-copy-address="${addr.fullAddress}" aria-label="Копировать ${addr.fullAddress}" title="Копировать адрес">
                                ${iconSvg('copy', 'icon-sm')}
                            </button>
                            <button type="button" class="icon-mini-btn" data-toggle-pause="${addr.id}" aria-label="${addr.status === 'paused' ? 'Возобновить приём' : 'Поставить на паузу'}" title="${addr.status === 'paused' ? 'Возобновить приём' : 'Пауза'}">
                                ${iconSvg(addr.status === 'paused' ? 'play' : 'pause', 'icon-sm')}
                            </button>
                        </div>
                    </div>
                    <div class="address-item-meta">
                        <div class="address-meta-left">
                            <span class="ttl-label ${ttlClass}">
                                ${iconSvg(ttlIcon, 'icon-sm')}
                                <span>${addr.ttlLabel}</span>
                            </span>
                            ${addr.siteDomain ? `<span class="site-tag">${addr.siteDomain}</span>` : ''}
                        </div>
                        ${unread > 0 ? `<span class="unread-dot-num" title="Непрочитанных: ${unread}">${unread}</span>` : ''}
                    </div>
                </div>
            `;
        })
        .join('');
}

function renderListHeaderAndOtp(filteredMessages) {
    if (state.selectedScope === 'all') {
        els.listScopeTitle.textContent = 'Все входящие';
        els.listScopeTitle.classList.remove('is-mono');
        els.listCopyScopeBtn.hidden = true;
        els.listScopeTtl.hidden = true;
    } else {
        const addr = state.addresses.find((a) => a.id === state.selectedScope);
        els.listScopeTitle.textContent = addr ? addr.fullAddress : 'Входящие';
        els.listScopeTitle.classList.add('is-mono');
        els.listCopyScopeBtn.hidden = !addr;
        els.listCopyScopeBtn.dataset.copyValue = addr ? addr.fullAddress : '';
        els.listScopeTtl.hidden = !addr;
        els.listScopeTtl.textContent = addr ? addr.ttlLabel : '';
    }

    els.filterChips.forEach((chip) => {
        chip.classList.toggle('is-active', chip.dataset.filterCat === state.categoryFilter);
    });
    els.unreadToggleBtn.classList.toggle('is-active', state.unreadOnly);
    els.pinnedToggleBtn.classList.toggle('is-active', state.pinnedOnly);
    els.filesToggleBtn.classList.toggle('is-active', state.attachmentsOnly);

    // Show slim scope OTP bar when a fresh unread OTP exists in scope and is not redundant with the currently opened desktop message
    const latestOtpMsg = filteredMessages.find(
        (m) => m.otpCode && !state.dismissedOtpIds.has(m.id) && !m.isRead
    );
    const redundantOnDesktop =
        latestOtpMsg && !isMobileViewport() && state.selectedMessageId === latestOtpMsg.id;

    if (latestOtpMsg && !redundantOnDesktop) {
        els.otpStrip.hidden = false;
        els.otpStripLabel.textContent =
            state.selectedScope === 'all'
                ? `${latestOtpMsg.senderName} → ${latestOtpMsg.envelopeRecipient}`
                : latestOtpMsg.senderName;
        els.otpStripCode.textContent = latestOtpMsg.otpCode;
        els.otpStripCopyBtn.dataset.otpValue = latestOtpMsg.otpCode;
        els.otpStripDismissBtn.dataset.otpMsgId = latestOtpMsg.id;
    } else {
        els.otpStrip.hidden = true;
    }
}

function renderMessageList() {
    const filtered = getFilteredMessages();
    renderListHeaderAndOtp(filtered);

    if (filtered.length === 0) {
        els.messageList.innerHTML = `
            <div class="empty-state">
                ${iconSvg('inbox', 'icon-lg')}
                <p class="empty-state-title">Писем не найдено</p>
                <p class="empty-state-desc">Новые письма появятся автоматически без перезагрузки страницы. Попробуйте сбросить фильтры.</p>
                <button type="button" class="btn btn-secondary btn-sm" id="reset-filters-btn">Сбросить фильтры</button>
            </div>
        `;
        els.listPaginationInfo.textContent = '0 из 0';
        return;
    }

    els.messageList.innerHTML = filtered
        .map((msg) => {
            const isSelected = state.selectedMessageId === msg.id;
            return `
                <div class="msg-row ${!msg.isRead ? 'is-unread' : ''} ${isSelected ? 'is-selected' : ''}"
                     role="button" tabindex="0" data-select-message="${msg.id}">
                    <div class="msg-row-top">
                        <span class="msg-sender">${msg.senderName}</span>
                        <span class="msg-time">${msg.receivedAtLabel}</span>
                    </div>
                    <div class="msg-subject">${msg.subject}</div>
                    <div class="msg-snippet">${msg.snippet}</div>
                    <div class="msg-meta-row">
                        <div class="msg-meta-left">
                            ${state.selectedScope === 'all' ? `<span class="msg-recipient-tag">${msg.envelopeRecipient}</span>` : `<span>${msg.categoryLabel}</span>`}
                        </div>
                        <div class="msg-meta-icons">
                            ${
                                msg.otpCode
                                    ? `<button type="button" class="inline-otp-copy" data-inline-otp="${msg.otpCode}" title="Копировать код ${msg.otpCode}">${iconSvg('key-round', 'icon-sm')}<span>${msg.otpCode}</span></button>`
                                    : ''
                            }
                            ${msg.attachments.length > 0 ? `<span title="Вложений: ${msg.attachments.length}">${iconSvg('paperclip', 'icon-sm')} ${msg.attachments.length}</span>` : ''}
                            ${msg.isPinned ? `<span title="Закреплено" style="color: var(--accent-ink)">${iconSvg('pin', 'icon-sm')}</span>` : ''}
                        </div>
                    </div>
                </div>
            `;
        })
        .join('');

    els.listPaginationInfo.textContent = `Показано ${filtered.length} из ${filtered.length} · Стр. 1`;
}

function buildSandboxedSrcdoc(htmlBody) {
    // Email HTML frequently specifies dark inline ink colors assuming a paper background,
    // so rendering inside a crisp light reading sheet preserves contrast in both UI themes.
    const isDark = state.theme === 'dark';
    const bgCol = isDark ? '#f5f7f9' : '#ffffff';
    const pad = isDark ? '16px' : '2px 0';
    return `<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src 'none'; connect-src 'none'; frame-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none';">
<style>
  body { margin: 0; padding: ${pad}; background: ${bgCol}; color: #111827; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; font-size: 15px; line-height: 1.6; max-width: 68ch; overflow-wrap: anywhere; }
  a { color: #0f766e; }
  table { max-width: 100%; }
  code { background: #e8eef3; color: #0f172a; padding: 1px 5px; border-radius: 4px; font-size: 0.9em; }
</style>
</head>
<body>${htmlBody}</body>
</html>`;
}

function renderReader() {
    const filtered = getFilteredMessages();
    const msg = filtered.find((m) => m.id === state.selectedMessageId) || null;

    if (!msg) {
        els.readerEmpty.hidden = false;
        els.readerArticle.hidden = true;
        return;
    }

    els.readerEmpty.hidden = true;
    els.readerArticle.hidden = false;

    els.readerSubject.textContent = msg.subject;
    els.readerSender.textContent = `${msg.senderName} <${msg.senderAddress}>`;
    els.readerEnvelope.textContent = msg.envelopeRecipient;
    els.readerHeaderTo.textContent = msg.headerTo;
    els.readerDate.textContent = `${msg.receivedAtLabel} (${msg.receivedAtUtc})`;
    els.readerCategory.textContent = msg.categoryLabel;

    els.readerPinBtn.classList.toggle('is-active', msg.isPinned);
    els.readerPinBtn.innerHTML = `${iconSvg(msg.isPinned ? 'pin-off' : 'pin', 'icon-sm')} <span class="toolbar-label-primary">${msg.isPinned ? 'Открепить' : 'Закрепить'}</span>`;
    els.readerUnreadBtn.innerHTML = `${iconSvg('mail-open', 'icon-sm')} <span class="toolbar-label-desktop">${msg.isRead ? 'Непрочитанным' : 'Прочитано'}</span>`;

    const hasHtml = Boolean(msg.htmlBody);
    els.readerModeBtn.hidden = !hasHtml;
    els.readerModeBtn.innerHTML = `${iconSvg('file-code', 'icon-sm')} <span class="toolbar-label-desktop">${state.readerViewMode === 'plain' ? 'HTML' : 'Текст'}</span>`;

    if (msg.remoteBlockedCount > 0 && state.readerViewMode !== 'plain') {
        els.readerRemoteNotice.hidden = false;
        els.readerRemoteNoticeText.textContent = `Внешние ресурсы и трекеры заблокированы (${msg.remoteBlockedCount}). HTML изолирован в sandbox.`;
    } else {
        els.readerRemoteNotice.hidden = true;
    }

    if (msg.otpCode) {
        els.readerOtpCard.hidden = false;
        els.readerOtpValue.textContent = msg.otpCode;
        els.readerOtpContext.textContent = msg.otpContext || 'Код подтверждения';
        els.readerOtpCopyBtn.dataset.otpValue = msg.otpCode;
    } else {
        els.readerOtpCard.hidden = true;
    }

    if (msg.attachments.length > 0) {
        els.readerAttachments.hidden = false;
        els.readerAttachments.innerHTML = msg.attachments
            .map(
                (att) => `
                <button type="button" class="attachment-chip" data-download-att="${att.name}">
                    ${iconSvg('download', 'icon-sm')}
                    <span>${att.name}</span>
                    <span class="attachment-size">${att.size}</span>
                </button>
            `
            )
            .join('');
    } else {
        els.readerAttachments.hidden = true;
        els.readerAttachments.innerHTML = '';
    }

    if (hasHtml && state.readerViewMode !== 'plain') {
        els.readerIframe.hidden = false;
        els.readerPlain.hidden = true;
        els.readerIframe.srcdoc = buildSandboxedSrcdoc(msg.htmlBody);
    } else {
        els.readerIframe.hidden = true;
        els.readerPlain.hidden = false;
        els.readerPlain.textContent = msg.plainBody;
    }

    els.rawHeadersBox.textContent = msg.rawHeaders;
    els.rawHeadersBox.hidden = !state.showRawHeaders;
}

function renderAll() {
    renderAddresses();
    renderMessageList();
    renderReader();
}

function selectScope(scope) {
    state.selectedScope = scope;
    const filtered = getFilteredMessages();
    if (!filtered.some((m) => m.id === state.selectedMessageId)) {
        state.selectedMessageId = filtered[0] ? filtered[0].id : null;
    }
    state.showRawHeaders = false;
    renderAll();
    if (isMobileViewport()) {
        setMobileView('inbox');
    }
}

function selectMessage(msgId) {
    state.selectedMessageId = msgId;
    const msg = state.messages.find((m) => m.id === msgId);
    if (msg && !msg.isRead) {
        msg.isRead = true;
    }
    state.showRawHeaders = false;
    state.readerViewMode = 'auto';
    renderAll();
    if (isMobileViewport()) {
        setMobileView('reader');
    }
}

function openCreateModal(initialMode = 'random') {
    state.createMode = initialMode;
    updateCreateModalUi();
    els.createModal.hidden = false;
    if (initialMode === 'manual') {
        els.manualLocalInput.focus();
    } else {
        els.siteDomainInput.focus();
    }
}

function updateCreateModalUi() {
    els.createModeBtns.forEach((btn) => {
        btn.classList.toggle('is-active', btn.dataset.createMode === state.createMode);
    });
    els.manualFieldGroup.hidden = state.createMode !== 'manual';
    els.ttlOptions.forEach((btn) => {
        btn.classList.toggle('is-active', btn.dataset.ttlPreset === state.createTtl);
    });
    const labels = {
        '10m': 'Истекает через 10 минут (UTC хранение, показ в локальном времени).',
        '1h': 'Истекает через 1 час после создания.',
        '24h': 'Истекает через 24 часа после создания.',
        '7d': 'Истекает через 7 дней после создания.',
        never: 'Бессрочный адрес (expires_at = NULL). Приём не ограничивается по времени.',
    };
    els.ttlPreviewHint.textContent = labels[state.createTtl] || '';
}

function generateRandomLocalPart() {
    const chars = 'abcdefghjkmnpqrstuvwxyz23456789';
    const bytes = new Uint8Array(8);
    crypto.getRandomValues(bytes);
    let out = '';
    for (const b of bytes) {
        out += chars[b % chars.length];
    }
    return `lv-${out}`;
}

function createAddressFromModal() {
    const localPart =
        state.createMode === 'manual'
            ? els.manualLocalInput.value.trim().toLowerCase()
            : generateRandomLocalPart();

    if (localPart.length < 3) {
        showToast('Введите имя адреса (минимум 3 символа)');
        return;
    }

    const fullAddress = `${localPart}@example.test`;
    if (state.addresses.some((a) => a.fullAddress === fullAddress)) {
        showToast('Такой адрес уже существует или находится в tombstone');
        return;
    }

    const siteRaw = els.siteDomainInput.value.trim().toLowerCase().replace(/^https?:\/\//, '').split('/')[0];
    const ttlMap = {
        '10m': '10м осталось',
        '1h': '1ч осталось',
        '24h': '24ч осталось',
        '7d': '7д осталось',
        never: 'Бессрочный',
    };

    const newAddr = {
        id: `addr-${Date.now()}`,
        localPart,
        fullAddress,
        siteDomain: siteRaw || null,
        ttlPreset: state.createTtl,
        status: 'active',
        ttlLabel: ttlMap[state.createTtl] || '24ч осталось',
        expiresInMinutes: state.createTtl === 'never' ? null : 60,
        expiresAtDisplay: null,
    };

    state.addresses.unshift(newAddr);
    state.addressTab = 'active';
    els.manualLocalInput.value = '';
    els.siteDomainInput.value = '';
    els.createModal.hidden = true;
    selectScope(newAddr.id);
    copyText(fullAddress, 'Адрес создан и скопирован');
}

function quickCreateRandomAddress() {
    const localPart = generateRandomLocalPart();
    const fullAddress = `${localPart}@example.test`;
    const newAddr = {
        id: `addr-${Date.now()}`,
        localPart,
        fullAddress,
        siteDomain: null,
        ttlPreset: '24h',
        status: 'active',
        ttlLabel: '24ч осталось',
        expiresInMinutes: 1440,
        expiresAtDisplay: null,
    };
    state.addresses.unshift(newAddr);
    state.addressTab = 'active';
    selectScope(newAddr.id);
    copyText(fullAddress, 'Создан случайный адрес');
}

const COMMANDS = [
    { id: 'cmd-random', label: 'Создать случайный адрес', shortcut: 'N', icon: 'shuffle', run: () => quickCreateRandomAddress() },
    { id: 'cmd-create', label: 'Создать адрес вручную / с настройками', shortcut: '', icon: 'plus', run: () => openCreateModal('manual') },
    { id: 'cmd-all', label: 'Перейти во «Все входящие»', shortcut: '', icon: 'inbox', run: () => selectScope('all') },
    { id: 'cmd-theme', label: 'Переключить светлую / тёмную тему', shortcut: '', icon: 'sun', run: () => setTheme(state.theme === 'dark' ? 'light' : 'dark') },
    { id: 'cmd-offline', label: 'Проверить баннер офлайн-состояния (демо)', shortcut: '', icon: 'wifi-off', run: () => toggleOfflineDemo() },
    { id: 'cmd-search', label: 'Перейти к поиску писем', shortcut: '/', icon: 'search', run: () => els.searchInput.focus() },
];

function toggleOfflineDemo() {
    state.offlineSimulated = !state.offlineSimulated;
    els.statusBanner.hidden = !state.offlineSimulated;
    els.syncStatus.classList.toggle('is-offline', state.offlineSimulated);
    els.syncStatusText.textContent = state.offlineSimulated ? 'Офлайн' : 'Онлайн · 5с';
}

function openCommandPalette() {
    els.cmdInput.value = '';
    state.cmdSelectedIndex = 0;
    renderCommandList();
    els.cmdModal.hidden = false;
    els.cmdInput.focus();
}

function getFilteredCommands() {
    const q = els.cmdInput.value.trim().toLowerCase();
    return COMMANDS.filter((c) => !q || c.label.toLowerCase().includes(q));
}

function renderCommandList() {
    const list = getFilteredCommands();
    if (state.cmdSelectedIndex >= list.length) state.cmdSelectedIndex = 0;
    els.cmdList.innerHTML = list
        .map(
            (c, idx) => `
            <button type="button" class="cmd-item ${idx === state.cmdSelectedIndex ? 'is-selected' : ''}" data-cmd-id="${c.id}">
                <span class="cmd-item-left">
                    ${iconSvg(c.icon, 'icon-sm')}
                    <span>${c.label}</span>
                </span>
                ${c.shortcut ? `<span class="cmd-shortcut">${c.shortcut}</span>` : ''}
            </button>
        `
        )
        .join('');
}

// Event bindings
document.addEventListener('click', (e) => {
    const copyAddr = e.target.closest('[data-copy-address]');
    if (copyAddr) {
        e.stopPropagation();
        copyText(copyAddr.dataset.copyAddress, 'Адрес скопирован');
        return;
    }

    const togglePause = e.target.closest('[data-toggle-pause]');
    if (togglePause) {
        e.stopPropagation();
        const addr = state.addresses.find((a) => a.id === togglePause.dataset.togglePause);
        if (addr && addr.status !== 'expired') {
            addr.status = addr.status === 'paused' ? 'active' : 'paused';
            addr.ttlLabel = addr.status === 'paused' ? 'На паузе' : addr.ttlPreset === 'never' ? 'Бессрочный' : '23ч осталось';
            renderAddresses();
            showToast(addr.status === 'paused' ? 'Приём писем приостановлен' : 'Приём писем возобновлён');
        }
        return;
    }

    const selectAddr = e.target.closest('[data-select-address]');
    if (selectAddr) {
        selectScope(selectAddr.dataset.selectAddress);
        return;
    }

    const inlineOtp = e.target.closest('[data-inline-otp]');
    if (inlineOtp) {
        e.stopPropagation();
        copyText(inlineOtp.dataset.inlineOtp, 'Код скопирован');
        return;
    }

    const selectMsg = e.target.closest('[data-select-message]');
    if (selectMsg) {
        selectMessage(selectMsg.dataset.selectMessage);
        return;
    }

    const resetBtn = e.target.closest('#reset-filters-btn');
    if (resetBtn) {
        state.searchQuery = '';
        state.categoryFilter = 'all';
        state.unreadOnly = false;
        state.pinnedOnly = false;
        state.attachmentsOnly = false;
        els.searchInput.value = '';
        els.mobileSearchInput.value = '';
        renderAll();
        return;
    }

    const dlAtt = e.target.closest('[data-download-att]');
    if (dlAtt) {
        showToast(`Демо-скачивание через авторизованный endpoint: ${dlAtt.dataset.downloadAtt}`);
        return;
    }

    const cmdBtn = e.target.closest('[data-cmd-id]');
    if (cmdBtn) {
        const cmd = COMMANDS.find((c) => c.id === cmdBtn.dataset.cmdId);
        els.cmdModal.hidden = true;
        if (cmd) cmd.run();
    }
});

els.allInboxBtn.addEventListener('click', () => selectScope('all'));

els.railTabs.forEach((btn) => {
    btn.addEventListener('click', () => {
        state.addressTab = btn.dataset.railTab;
        renderAddresses();
    });
});

els.filterChips.forEach((chip) => {
    chip.addEventListener('click', () => {
        state.categoryFilter = chip.dataset.filterCat;
        renderAll();
    });
});

els.unreadToggleBtn.addEventListener('click', () => {
    state.unreadOnly = !state.unreadOnly;
    renderAll();
});

els.pinnedToggleBtn.addEventListener('click', () => {
    state.pinnedOnly = !state.pinnedOnly;
    renderAll();
});

els.filesToggleBtn.addEventListener('click', () => {
    state.attachmentsOnly = !state.attachmentsOnly;
    renderAll();
});

const onSearch = (val) => {
    state.searchQuery = val;
    renderAll();
};
els.searchInput.addEventListener('input', (e) => {
    els.mobileSearchInput.value = e.target.value;
    onSearch(e.target.value);
});
els.mobileSearchInput.addEventListener('input', (e) => {
    els.searchInput.value = e.target.value;
    onSearch(e.target.value);
});

els.listCopyScopeBtn.addEventListener('click', () => {
    copyText(els.listCopyScopeBtn.dataset.copyValue, 'Адрес скопирован');
});

els.otpStripCopyBtn.addEventListener('click', () => {
    copyText(els.otpStripCopyBtn.dataset.otpValue, 'Код скопирован');
});

els.otpStripDismissBtn.addEventListener('click', () => {
    state.dismissedOtpIds.add(els.otpStripDismissBtn.dataset.otpMsgId);
    renderMessageList();
});

els.readerOtpCopyBtn.addEventListener('click', () => {
    copyText(els.readerOtpCopyBtn.dataset.otpValue, 'Код скопирован');
});

els.readerPinBtn.addEventListener('click', () => {
    const msg = state.messages.find((m) => m.id === state.selectedMessageId);
    if (!msg) return;
    msg.isPinned = !msg.isPinned;
    renderAll();
    showToast(msg.isPinned ? 'Письмо закреплено в архиве' : 'Закрепление снято');
});

els.readerUnreadBtn.addEventListener('click', () => {
    const msg = state.messages.find((m) => m.id === state.selectedMessageId);
    if (!msg) return;
    msg.isRead = !msg.isRead;
    renderAll();
});

els.readerModeBtn.addEventListener('click', () => {
    state.readerViewMode = state.readerViewMode === 'plain' ? 'auto' : 'plain';
    renderReader();
});

els.readerEmlBtn.addEventListener('click', () => {
    showToast('Скачивание исходного .eml через авторизованный endpoint');
});

els.readerDeleteBtn.addEventListener('click', () => {
    const idx = state.messages.findIndex((m) => m.id === state.selectedMessageId);
    if (idx === -1) return;
    state.messages.splice(idx, 1);
    const filtered = getFilteredMessages();
    state.selectedMessageId = filtered[0] ? filtered[0].id : null;
    renderAll();
    if (isMobileViewport()) {
        setMobileView('inbox');
    }
    showToast('Письмо удалено (демо)');
});

els.headersToggleBtn.addEventListener('click', () => {
    state.showRawHeaders = !state.showRawHeaders;
    els.rawHeadersBox.hidden = !state.showRawHeaders;
});

document.getElementById('open-create-btn').addEventListener('click', () => openCreateModal('random'));
document.getElementById('quick-random-btn').addEventListener('click', () => quickCreateRandomAddress());
document.getElementById('open-cmd-btn').addEventListener('click', () => openCommandPalette());
document.getElementById('banner-action-btn').addEventListener('click', () => openCommandPalette());
els.themeToggleBtn.addEventListener('click', () => setTheme(state.theme === 'dark' ? 'light' : 'dark'));

document.getElementById('create-modal-close').addEventListener('click', () => (els.createModal.hidden = true));
document.getElementById('create-modal-cancel').addEventListener('click', () => (els.createModal.hidden = true));
document.getElementById('create-modal-submit').addEventListener('click', () => createAddressFromModal());

els.createModeBtns.forEach((btn) => {
    btn.addEventListener('click', () => {
        state.createMode = btn.dataset.createMode;
        updateCreateModalUi();
    });
});

els.ttlOptions.forEach((btn) => {
    btn.addEventListener('click', () => {
        state.createTtl = btn.dataset.ttlPreset;
        updateCreateModalUi();
    });
});

els.cmdInput.addEventListener('input', () => {
    state.cmdSelectedIndex = 0;
    renderCommandList();
});

document.getElementById('cmd-modal-close').addEventListener('click', () => (els.cmdModal.hidden = true));

els.createModal.addEventListener('click', (e) => {
    if (e.target === els.createModal) els.createModal.hidden = true;
});
els.cmdModal.addEventListener('click', (e) => {
    if (e.target === els.cmdModal) els.cmdModal.hidden = true;
});

els.mobileBackBtn.addEventListener('click', () => {
    if (state.mobileView === 'reader') {
        setMobileView('inbox');
    } else if (state.mobileView === 'inbox') {
        setMobileView('addresses');
    }
});

window.addEventListener('popstate', (e) => {
    if (isMobileViewport() && e.state && e.state.mobileView) {
        setMobileView(e.state.mobileView, false);
    }
});

// Keyboard shortcuts (never intercept inside inputs)
document.addEventListener('keydown', (e) => {
    const tag = document.activeElement?.tagName;
    const isTyping = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT';

    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        openCommandPalette();
        return;
    }

    if (e.key === 'Escape') {
        if (!els.cmdModal.hidden) {
            els.cmdModal.hidden = true;
            return;
        }
        if (!els.createModal.hidden) {
            els.createModal.hidden = true;
            return;
        }
        if (isTyping) {
            document.activeElement.blur();
        }
        return;
    }

    if (!els.cmdModal.hidden) {
        const list = getFilteredCommands();
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            state.cmdSelectedIndex = (state.cmdSelectedIndex + 1) % Math.max(1, list.length);
            renderCommandList();
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            state.cmdSelectedIndex = (state.cmdSelectedIndex - 1 + list.length) % Math.max(1, list.length);
            renderCommandList();
        } else if (e.key === 'Enter' && list[state.cmdSelectedIndex]) {
            e.preventDefault();
            els.cmdModal.hidden = true;
            list[state.cmdSelectedIndex].run();
        }
        return;
    }

    if (isTyping) return;

    if (e.key === '/') {
        e.preventDefault();
        els.searchInput.focus();
    } else if (e.key.toLowerCase() === 'n') {
        e.preventDefault();
        openCreateModal('random');
    } else if (e.key.toLowerCase() === 'c') {
        const activeAddr = state.addresses.find((a) => a.id === state.selectedScope);
        if (activeAddr) {
            e.preventDefault();
            copyText(activeAddr.fullAddress, 'Адрес скопирован');
        }
    } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        const list = getFilteredMessages();
        if (list.length === 0) return;
        e.preventDefault();
        const curIdx = list.findIndex((m) => m.id === state.selectedMessageId);
        const nextIdx =
            e.key === 'ArrowDown'
                ? Math.min(list.length - 1, curIdx + 1)
                : Math.max(0, curIdx - 1);
        selectMessage(list[nextIdx].id);
    }
});

// Resizable desktop splitters
function initSplitter(splitterId, cssVar, minW, maxW, getStartWidth) {
    const splitter = document.getElementById(splitterId);
    if (!splitter) return;
    splitter.addEventListener('pointerdown', (e) => {
        if (window.matchMedia('(max-width: 1180px)').matches) return;
        e.preventDefault();
        splitter.classList.add('is-dragging');
        const startX = e.clientX;
        const startWidth = getStartWidth();

        const onMove = (ev) => {
            const next = Math.min(maxW, Math.max(minW, startWidth + (ev.clientX - startX)));
            document.documentElement.style.setProperty(cssVar, `${next}px`);
            if (cssVar === '--rail-w') state.railWidth = next;
            if (cssVar === '--list-w') state.listWidth = next;
        };
        const onUp = () => {
            splitter.classList.remove('is-dragging');
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
        };
        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
    });
}

initSplitter('splitter-rail', '--rail-w', 250, 380, () => state.railWidth);
initSplitter('splitter-list', '--list-w', 340, 540, () => state.listWidth);

// URL query overrides for rapid theme/mobile screenshot inspection: ?theme=dark&view=inbox
const params = new URLSearchParams(window.location.search);
if (params.get('theme') === 'dark') {
    setTheme('dark');
} else {
    setTheme('light');
}
if (params.get('view')) {
    setMobileView(params.get('view'), false);
} else {
    setMobileView('addresses', false);
}

renderAll();
