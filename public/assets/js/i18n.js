import en from '/assets/i18n/en.js';
import ru from '/assets/i18n/ru.js';

const DICTIONARIES = { en, ru };
let currentLocale = 'en';

export function setLocale(locale) {
    currentLocale = Object.prototype.hasOwnProperty.call(DICTIONARIES, locale) ? locale : 'en';
    document.documentElement.lang = currentLocale;
}

export function getLocale() {
    return currentLocale;
}

export function t(key, vars = {}) {
    const parts = key.split('.');
    let node = DICTIONARIES[currentLocale] || DICTIONARIES.en;
    for (const part of parts) {
        if (node && typeof node === 'object' && Object.prototype.hasOwnProperty.call(node, part)) {
            node = node[part];
        } else {
            node = null;
            break;
        }
    }

    if (typeof node !== 'string') {
        let fallback = DICTIONARIES.en;
        for (const part of parts) {
            if (fallback && typeof fallback === 'object' && Object.prototype.hasOwnProperty.call(fallback, part)) {
                fallback = fallback[part];
            } else {
                fallback = key;
                break;
            }
        }
        node = typeof fallback === 'string' ? fallback : key;
    }

    return node.replace(/\{([a-zA-Z0-9_]+)\}/g, (_, k) =>
        Object.prototype.hasOwnProperty.call(vars, k) ? String(vars[k]) : `{${k}}`
    );
}
