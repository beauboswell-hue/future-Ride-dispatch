export const THEME_STORAGE_KEY = 'fl-console-theme';

export function normalizeTheme(value) {
    return value === 'light' ? 'light' : 'dark';
}

export function readSavedTheme() {
    if (typeof window !== 'undefined') {
        try {
            const saved = window.localStorage.getItem(THEME_STORAGE_KEY);
            if (saved === 'light' || saved === 'dark') {
                return saved;
            }
        } catch {
            // Ignore storage errors (e.g., private browsing)
        }
    }

    if (typeof document !== 'undefined') {
        if (document.documentElement.getAttribute('data-theme') === 'light') {
            return 'light';
        }
        if (document.documentElement.classList.contains('dark')) {
            return 'dark';
        }
    }

    return 'dark';
}

export function persistTheme(theme) {
    const normalized = normalizeTheme(theme);

    if (typeof window !== 'undefined') {
        try {
            window.localStorage.setItem(THEME_STORAGE_KEY, normalized);
        } catch {
            // Ignore storage errors (e.g., private browsing)
        }
    }

    return normalized;
}

/**
 * Synchronize theme attributes and classes across BOTH `<html>` and `<body>`
 * so Tailwind `[data-theme="dark"]` / `.dark` utilities, `ember-ui`
 * `body[data-theme='dark'|'light']` rules, and `future-limo-theme.css`
 * `html.dark` / `html:not(.dark)` rules always switch cleanly together.
 */
export function applyThemeToDom(theme) {
    const normalized = normalizeTheme(theme);
    const isDark = normalized === 'dark';

    if (typeof document === 'undefined') {
        return normalized;
    }

    const html = document.documentElement;
    if (html) {
        html.classList.toggle('dark', isDark);
        html.classList.toggle('light', !isDark);
        html.setAttribute('data-theme', normalized);
    }

    const body = document.body;
    if (body) {
        body.classList.toggle('dark', isDark);
        body.classList.toggle('dark-theme', isDark);
        body.classList.toggle('light-theme', !isDark);
        body.setAttribute('data-theme', normalized);
        body.dataset.theme = normalized;
    }

    const themeColorMeta = document.querySelector('meta[name="theme-color"]');
    if (themeColorMeta) {
        themeColorMeta.setAttribute('content', isDark ? '#090D16' : '#ffffff');
    }

    return normalized;
}
