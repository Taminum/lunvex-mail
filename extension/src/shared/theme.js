export function resolveTheme(pref) {
    if (pref === 'system') {
        return globalThis.matchMedia?.('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }
    return pref === 'light' ? 'light' : 'dark';
}

export function applyPopupThemeAndScale(prefTheme, uiScale) {
    const resolved = resolveTheme(prefTheme);
    document.documentElement.setAttribute('data-theme', resolved);
    const scale = ['90', '100', '110', '125', '150'].includes(String(uiScale)) ? String(uiScale) : '100';
    document.documentElement.style.fontSize = `${Math.round((Number(scale) / 100) * 16)}px`;
}
