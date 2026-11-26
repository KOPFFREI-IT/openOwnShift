/**
 * Password reset dialog: admins set a new password for a user account
 */

import { api } from '../../core/api.js';
import { showAlert } from '../dialogs.js';
import { getUsersData } from '../../modules/mitarbeiter/zustand.js';
import { showEmployeesWithAccounts } from '../../modules/mitarbeiter/liste.js';
import { t } from '../../core/i18n.js';

/**
 * @param {string} userId
 * @param {string} username - shown in the dialog
 */
export function openResetPasswordModal(userId, username) {
    const modal = document.getElementById('modal-reset-password');
    const form = document.getElementById('form-reset-password');

    form.reset();

    document.getElementById('reset-password-user-id').value = userId;
    document.getElementById('reset-password-username').textContent = username;
    document.getElementById('reset-password-must-change').checked = true;

    modal.classList.add('active');
}

function closeResetPasswordModal() {
    const modal = document.getElementById('modal-reset-password');
    modal.classList.remove('active');
    document.getElementById('form-reset-password').reset();
}

async function handleResetPassword(e) {
    e.preventDefault();

    const userId = document.getElementById('reset-password-user-id').value;
    const newPassword = document.getElementById('reset-password-new').value;
    const confirmPassword = document.getElementById('reset-password-confirm').value;
    const mustChange = document.getElementById('reset-password-must-change').checked;

    if (newPassword !== confirmPassword) {
        await showAlert(t('ui_employees.reset_password_mismatch'));
        return;
    }

    const user = getUsersData().find(u => u.id === userId);

    if (!user) {
        await showAlert(t('ui_employees.reset_password_user_not_found'));
        return;
    }

    try {
        await api.put(`users/${userId}`, {
            password: newPassword,
            must_change_password: mustChange ? 1 : 0,
            // The update requires the existing values
            role: user.role,
            active: user.active,
            email: user.email
        });

        await showAlert(t('ui_employees.reset_password_done'));
        closeResetPasswordModal();
        showEmployeesWithAccounts();
    } catch (error) {
        console.error('Failed to reset password:', error);
        if (!error.alreadyShown) await showAlert(t('ui_employees.reset_password_failed'));
    }
}

export function initializePasswordResetModal() {
    const closeBtn = document.getElementById('close-reset-password');
    const cancelBtn = document.getElementById('cancel-reset-password');
    const form = document.getElementById('form-reset-password');

    if (closeBtn) {
        closeBtn.addEventListener('click', closeResetPasswordModal);
    }
    if (cancelBtn) {
        cancelBtn.addEventListener('click', closeResetPasswordModal);
    }
    if (form) {
        form.addEventListener('submit', handleResetPassword);
    }
}
