/**
 * Dialog "my account" for admins and planners: change password, two-factor
 * authentication (ui/zwei-faktor.js) and signed-in devices.
 */

import { api } from '../core/api.js';
import { ROLE_NAMES } from '../core/rollen.js';
import { showSessions } from './sitzungen.js';
import { showTwoFactor } from './zwei-faktor.js';
import { t } from '../core/i18n.js';

// The dialog shows errors itself in the matching status field
const SILENT = { showErrors: false };

function showMessage(statusId, text, isError = true) {
    const statusDiv = document.getElementById(statusId);
    statusDiv.textContent = text;
    statusDiv.classList.toggle('konto-status-fehler', isError);
    statusDiv.classList.toggle('konto-status-ok', !isError);
    statusDiv.hidden = false;
}

export function openMyAccountModal() {
    const user = window.auth.getUser();

    const displayName = user.employee_name || user.username;
    document.getElementById('mein-konto-avatar').textContent = displayName.charAt(0).toUpperCase();
    document.getElementById('mein-konto-name').textContent = displayName;
    document.getElementById('mein-konto-role').textContent = ROLE_NAMES[user.role] || user.role;

    showTwoFactor(document.getElementById('mk-2fa'));
    showSessions(document.getElementById('mk-sitzungen'));

    document.getElementById('form-change-password-modal').reset();
    document.getElementById('mk-password-status').hidden = true;

    document.getElementById('modal-mein-konto').hidden = false;
    document.getElementById('mk-current-password').focus();
}

function closeMyAccount() {
    document.getElementById('modal-mein-konto').hidden = true;
}

async function changePassword(e) {
    e.preventDefault();

    const currentPassword = document.getElementById('mk-current-password').value;
    const newPassword = document.getElementById('mk-new-password').value;
    const confirmPassword = document.getElementById('mk-confirm-password').value;

    if (newPassword !== confirmPassword) {
        showMessage('mk-password-status', t('ui_app.passwords_mismatch'));
        return;
    }

    try {
        await api.post('auth/change-password', {
            old_password: currentPassword,
            new_password: newPassword
        }, SILENT);

        showMessage('mk-password-status', t('ui_app.password_changed'), false);
        e.target.reset();
        // The server ended the sign-ins on other devices
        showSessions(document.getElementById('mk-sitzungen'));
    } catch (error) {
        console.error('Changing the password failed:', error);
        showMessage('mk-password-status', error.details?.message || t('ui_app.password_change_failed'));
    }
}

if (document.getElementById('modal-mein-konto')) {
    document.getElementById('form-change-password-modal').addEventListener('submit', changePassword);
    document.getElementById('modal-mein-konto').addEventListener('click', (e) => {
        // A click on the background or "close" closes the dialog
        if (e.target === e.currentTarget || e.target.closest('[data-action="mein-konto-schliessen"]')) {
            closeMyAccount();
        }
    });
}
