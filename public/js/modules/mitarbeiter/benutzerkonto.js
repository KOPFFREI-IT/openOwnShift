/**
 * Employees: user account in the employee dialog
 *
 * Suggests a username, checks the password rules while typing and sends
 * the invitation email.
 */

import { api } from '../../core/api.js';
import { showAlert, showConfirm } from '../../ui/dialogs.js';
import { loadMinLength, passwordRules } from '../../core/passwortregeln.js';
import { t } from '../../core/i18n.js';

let passwordMinLength = 8;

// List items of the password rules in the employee dialog
const RULE_ELEMENTS = {
    length: 'pw-req-length',
    upper: 'pw-req-upper',
    lower: 'pw-req-lower',
    digit: 'pw-req-number',
    special: 'pw-req-special',
    username: 'pw-req-username'
};

/**
 * Username from the name, e.g. "Jörg Müller" → "joerg.mueller"
 */
export function usernameFromName(name) {
    return name.toLowerCase()
        .replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss')
        .replace(/[^a-z\s]/g, '')
        .trim()
        .replace(/\s+/g, '.');
}

/**
 * Shows the configured minimum length at the password field of the employee dialog
 */
export async function loadPasswordRequirements() {
    passwordMinLength = await loadMinLength();
    const minLengthSpan = document.getElementById('pw-min-length');
    if (minLengthSpan) minLengthSpan.textContent = passwordMinLength;
    const passwordInput = document.getElementById('input-password');
    if (passwordInput) {
        passwordInput.minLength = passwordMinLength;
        passwordInput.placeholder = t('ui_employees.password_min_placeholder', { count: passwordMinLength });
    }
}

/**
 * Is the invitation email preselected for new accounts? (System > Email; read
 * on every opening so that a changed setting applies at once)
 */
export async function invitationDefault() {
    try {
        const config = await api.get('settings/general', { showErrors: false });
        return config.auto_send_invitation_email !== '0';
    } catch {
        return true;
    }
}

/**
 * Live check of the password rules (bind once)
 */
export function bindPasswordCheck() {
    const passwordInput = document.getElementById('input-password');
    const requirementsList = document.getElementById('password-requirements-list');
    if (!passwordInput || !requirementsList) return;

    passwordInput.addEventListener('input', validatePasswordLive);
    passwordInput.addEventListener('focus', () => {
        requirementsList.hidden = false;
    });

    // The username affects the rule "must not contain the username"
    document.getElementById('input-username')?.addEventListener('input', () => {
        if (passwordInput.value.length > 0) validatePasswordLive();
    });
}

function validatePasswordLive() {
    const password = document.getElementById('input-password').value;
    const username = document.getElementById('input-username').value;
    
    if (password.length === 0) {
        resetPasswordRequirements();
        return;
    }

    const checks = passwordRules(password, username, passwordMinLength)
        .map(rule => ({ id: RULE_ELEMENTS[rule.key], valid: rule.met }));

    checks.forEach(({ id, valid }) => {
        const el = document.getElementById(id);
        if (el) {
            el.classList.toggle('is-met', valid);
            el.classList.toggle('is-unmet', !valid);
            el.textContent = (valid ? '✓ ' : '✗ ') + el.textContent.substring(2);
        }
    });
}

function resetPasswordRequirements() {
    const ids = ['pw-req-length', 'pw-req-upper', 'pw-req-lower', 'pw-req-number', 'pw-req-special', 'pw-req-username'];
    ids.forEach(id => {
        const el = document.getElementById(id);
        if (el) {
            el.classList.remove('is-met', 'is-unmet');
            el.textContent = '○ ' + el.textContent.substring(2);
        }
    });
}

/**
 * Sends an invitation email to an existing employee; the server generates
 * a new temporary password for it
 */
export async function sendInvitationEmail(employeeId, employeeName, email) {
    const confirmed = await showConfirm(
        t('ui_employees.invitation_confirm', { name: employeeName, email })
    );

    if (!confirmed) return;

    try {
        await api.post(`employees/${employeeId}/send-invitation`);
        await showAlert(t('ui_employees.invitation_sent', { email }));
    } catch (error) {
        console.error('Failed to send invitation:', error);
        if (!error.alreadyShown) await showAlert(`❌ ${error.message || t('ui_employees.invitation_failed')}`);
    }
}
