/**
 * Password rules as on the server (Auth::passwordRuleError): minimum length
 * (configurable), upper- and lowercase letter, digit, special character, not
 * the username. The frontend shows them and checks in advance; the server's
 * check is what counts.
 */

import { responseData } from './api.js';
import { t } from './i18n.js';

const DEFAULT_MIN_LENGTH = 8;

let minLengthRequest = null;

/**
 * Configured minimum length (loaded once per page). If the request fails, the
 * default length applies for now and the next call asks again.
 * @returns {Promise<number>}
 */
export function loadMinLength() {
    minLengthRequest ??= fetch('api.php/settings/password-requirements')
        .then(response => (response.ok ? response.json() : Promise.reject(new Error(`HTTP ${response.status}`))))
        .then(body => Number(responseData(body).password_min_length) || DEFAULT_MIN_LENGTH)
        .catch(() => {
            minLengthRequest = null;
            return DEFAULT_MIN_LENGTH;
        });
    return minLengthRequest;
}

/**
 * All rules with their result for this password
 * @returns {Array<{key: string, text: string, met: boolean}>}
 */
export function passwordRules(password, username, minLength) {
    const name = (username || '').toLowerCase();
    const lower = password.toLowerCase();
    return [
        { key: 'length', text: t('ui_settings.password_rule_length', { min: minLength }), met: [...password].length >= minLength },
        { key: 'upper', text: t('ui_settings.password_rule_upper'), met: /[A-Z]/.test(password) },
        { key: 'lower', text: t('ui_settings.password_rule_lower'), met: /[a-z]/.test(password) },
        { key: 'digit', text: t('ui_settings.password_rule_digit'), met: /[0-9]/.test(password) },
        { key: 'special', text: t('ui_settings.password_rule_special'), met: /[^A-Za-z0-9]/.test(password) },
        { key: 'username', text: t('ui_settings.password_rule_username'), met: !name || (lower !== name && (name.length < 4 || !lower.includes(name))) }
    ];
}

/**
 * First broken rule as a message, otherwise null
 */
export function passwordError(password, username, minLength) {
    return passwordRules(password, username, minLength).find(r => !r.met)?.text || null;
}

/**
 * Elements with data-passwortregeln get the hint text, password fields with
 * data-passwort-neu the minimum length as minlength
 */
export async function showPasswordRules(root = document) {
    const minLength = await loadMinLength();
    root.querySelectorAll('[data-passwortregeln]').forEach((element) => {
        element.textContent = t('ui_settings.password_rules_hint', { min: minLength });
    });
    root.querySelectorAll('[data-passwort-neu]').forEach((field) => {
        field.minLength = minLength;
    });
}
