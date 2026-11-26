/**
 * Texts of the user interface: t(key, { placeholder }) like t() on
 * the server, from the same language files (served by texte.php).
 * Static pages mark texts with data-i18n (content) and data-i18n-placeholder,
 * data-i18n-title, data-i18n-aria-label, data-i18n-alt (attributes); translatePage() fills them.
 */
import texts from '../../texte.php';
import { escapeHtml } from './escape.js';

/** Text for a key with {name} placeholders replaced in one step */
export function t(key, params = {}) {
    const text = texts[key] ?? key;
    return text.replace(/\{(\w+)\}/g, (whole, name) => (name in params ? String(params[name]) : whole));
}

const ATTRIBUTES = { i18nPlaceholder: 'placeholder', i18nTitle: 'title', i18nAriaLabel: 'aria-label', i18nAlt: 'alt' };

/** Fills the marked texts of a page or a part of it */
export function translatePage(root = document) {
    root.querySelectorAll('[data-i18n]').forEach((element) => {
        element.textContent = t(element.dataset.i18n);
    });
    for (const [dataName, attribute] of Object.entries(ATTRIBUTES)) {
        const selector = `[data-${dataName.replace(/[A-Z]/g, (c) => `-${c.toLowerCase()}`)}]`;
        root.querySelectorAll(selector).forEach((element) => {
            element.setAttribute(attribute, t(element.dataset[dataName]));
        });
    }
}

/** t() for markup built in JavaScript: the text escaped for HTML */
export function tHtml(key, params = {}) {
    return escapeHtml(t(key, params));
}
