/**
 * Core: HTML escaping
 *
 * A module without dependencies, so i18n.js (tHtml) can use it as well;
 * utils.js re-exports it.
 */

const ENTITIES = {
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#039;'
};

/**
 * Escapes HTML special characters for safe display
 */
export function escapeHtml(text) {
    if (text === null || text === undefined) return '';
    return String(text).replace(/[&<>"']/g, m => ENTITIES[m]);
}
