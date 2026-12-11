export function resolveTheme(pref) {
    if (pref === 'system') {
        return globalThis.matchMedia?.('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }
    return pref === 'light' ? 'light' : 'dark';
}

export function applyPopupThemeAndScale(prefTheme, uiScale, locale = null) {
    const resolved = resolveTheme(prefTheme);
    document.documentElement.setAttribute('data-theme', resolved);
    if (locale === 'ru' || locale === 'en') {
        document.documentElement.lang = locale;
    }
    const scale = ['90', '100', '110', '125', '150'].includes(String(uiScale)) ? String(uiScale) : '100';
    document.documentElement.dataset.uiScale = scale;
    const basePx = 13.5;
    document.documentElement.style.fontSize = `${((Number(scale) / 100) * basePx).toFixed(2)}px`;
}
