/**
 * Settings: security (session timeout, password and login rules,
 * 2FA overview of all users)
 */

import { api } from '../../core/api.js';
import { escapeHtml, escapeAttr } from '../../core/utils.js';
import { showAlert, showConfirm } from '../../ui/dialogs.js';
import { showInlineStatus } from './status.js';
import { t, tHtml } from '../../core/i18n.js';

// This section shows errors itself next to the button
const SILENT = { showErrors: false };

export async function loadSecurity() {
    await Promise.all([loadSessionTimeout(), load2FAUsers()]);
}

async function loadSessionTimeout() {
    try {
        const config = await api.get('settings/general', SILENT);

        if (config.session_lifetime) {
            document.getElementById('session-timeout-select').value = config.session_lifetime;
        }
        document.getElementById('session-leerlauf-select').value = config.session_idle_timeout || '0';
        const pw = document.getElementById('sec-password-min-length');
        const at = document.getElementById('sec-max-login-attempts');
        const lo = document.getElementById('sec-lockout-minutes');
        if (config.password_min_length) pw.value = config.password_min_length;
        if (config.max_login_attempts) at.value = config.max_login_attempts;
        // lockout_duration is stored in seconds, shown in minutes
        if (config.lockout_duration) lo.value = Math.round(parseInt(config.lockout_duration, 10) / 60);
    } catch (error) {
        console.error('Failed to load the security settings:', error);
    }
}

async function saveGeneralSettings(statusId, values) {
    const status = document.getElementById(statusId);
    showInlineStatus(status, 'info', t('ui_settings.security_saving'));

    try {
        await api.put('settings/general', values, SILENT);
        showInlineStatus(status, 'success', t('ui_settings.security_saved'));
        setTimeout(() => { status.textContent = ''; }, 3000);
    } catch (error) {
        showInlineStatus(status, 'error', t('ui_settings.security_save_error', { error: error.message || t('ui_settings.security_save_failed') }));
    }
}

function saveSessionTimeout() {
    const select = document.getElementById('session-timeout-select');
    return saveGeneralSettings('session-timeout-status', {
        session_lifetime: select.value,
        session_idle_timeout: document.getElementById('session-leerlauf-select').value
    });
}

function saveLoginSecurity() {
    const pw = parseInt(document.getElementById('sec-password-min-length').value, 10);
    const at = parseInt(document.getElementById('sec-max-login-attempts').value, 10);
    const loMin = parseInt(document.getElementById('sec-lockout-minutes').value, 10);

    if (!(pw >= 6 && pw <= 128) || !(at >= 1 && at <= 100) || !(loMin >= 1 && loMin <= 1440)) {
        showInlineStatus(document.getElementById('login-security-status'), 'error',
            t('ui_settings.security_invalid_values'));
        return;
    }

    return saveGeneralSettings('login-security-status', {
        password_min_length: pw,
        max_login_attempts: at,
        lockout_duration: loMin * 60 // minutes -> seconds
    });
}

function render2FAUsers(users) {
    const enabledCount = users.filter(u => u.two_factor_enabled).length;

    const rows = users.map(user => {
        const statusHtml = `<span class="twofa-status"><span class="twofa-dot${user.two_factor_enabled ? ' twofa-dot-on' : ''}"></span> ${tHtml(user.two_factor_enabled ? 'ui_settings.security_2fa_enabled' : 'ui_settings.security_2fa_disabled')}</span>`;

        const actionHtml = user.two_factor_enabled
            ? `<button type="button" class="btn-2fa-zuruecksetzen" data-action="2fa-zuruecksetzen" data-user-id="${escapeAttr(user.id)}" data-username="${escapeAttr(user.username)}">${tHtml('ui_settings.security_2fa_reset')}</button>`
            : '<span class="settings-hint">-</span>';

        return `
            <tr>
                <td>${escapeHtml(user.username)}</td>
                <td class="u-text-center">${statusHtml}</td>
                <td class="u-text-right">${actionHtml}</td>
            </tr>
        `;
    }).join('');

    return `
        <div class="twofa-summary">
            <span class="u-text-13 u-muted">
                ${tHtml('ui_settings.security_2fa_count')
                    .replace('{enabled}', `<strong>${enabledCount}</strong>`)
                    .replace('{total}', `<strong>${users.length}</strong>`)}
            </span>
        </div>
        <div class="settings-table-frame">
            <table class="twofa-table">
                <thead>
                    <tr>
                        <th>${tHtml('ui_settings.security_column_username')}</th>
                        <th class="u-text-center">${tHtml('ui_settings.security_column_2fa_status')}</th>
                        <th class="u-text-right">${tHtml('ui_settings.security_column_action')}</th>
                    </tr>
                </thead>
                <tbody>${rows}</tbody>
            </table>
        </div>
    `;
}

async function load2FAUsers() {
    const container = document.getElementById('2fa-users-container');

    try {
        const data = await api.get('auth/2fa/users', SILENT);

        if (!data.users || data.users.length === 0) {
            container.innerHTML = `<p class="u-muted">${tHtml('ui_settings.security_no_users')}</p>`;
            return;
        }
        container.innerHTML = render2FAUsers(data.users);
    } catch (error) {
        if (error.status === 403) {
            container.innerHTML = `<p class="u-muted">${tHtml('ui_settings.security_admins_only')}</p>`;
            return;
        }
        console.error('Failed to load the 2FA users:', error);
        container.innerHTML = `<p class="settings-error-text">${tHtml('ui_settings.security_users_load_failed')}</p>`;
    }
}

async function reset2FAForUser(userId, username) {
    if (!await showConfirm(t('ui_settings.security_2fa_reset_confirm', { username }))) {
        return;
    }

    try {
        const data = await api.post('auth/2fa/admin-reset', { user_id: userId });
        await showAlert(data.message || t('ui_settings.security_2fa_reset_done'));
        load2FAUsers();
    } catch (error) {
        console.error('Failed to reset 2FA:', error);
        if (!error.alreadyShown) showAlert(t('ui_settings.security_2fa_reset_failed'));
    }
}

document.getElementById('save-session-timeout-btn')?.addEventListener('click', saveSessionTimeout);
document.getElementById('save-login-security-btn')?.addEventListener('click', saveLoginSecurity);
document.getElementById('2fa-users-container')?.addEventListener('click', (e) => {
    const button = e.target.closest('[data-action="2fa-zuruecksetzen"]');
    if (button) reset2FAForUser(button.dataset.userId, button.dataset.username);
});
