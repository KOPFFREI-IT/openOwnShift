/**
 * Settings: mail delivery (SMTP) and notification recipients
 */

import { api } from '../../core/api.js';
import { showStatus, showInlineStatus } from './status.js';
import { showPrompt } from '../../ui/dialogs.js';
import { t } from '../../core/i18n.js';

const showSMTPStatus = (type, message) => showStatus('smtp-status', type, message);
const showNotifyStatus = (type, message) => showStatus('notify-status', type, message);

export async function loadSMTPConfig() {
    try {
        const config = await api.get('settings/mail');

        document.getElementById('smtp-enabled').checked = config.enabled === '1';
        document.getElementById('smtp-host').value = config.host || '';
        document.getElementById('smtp-port').value = config.port || 587;
        document.getElementById('smtp-encryption').value = config.encryption || 'tls';
        document.getElementById('smtp-username').value = config.username || '';
        document.getElementById('smtp-password').value = config.password || '';
        document.getElementById('smtp-from-email').value = config.from_email || '';
        document.getElementById('smtp-from-name').value = config.from_name || '';

        toggleSMTPFields();

        await Promise.all([loadNotificationEmails(), loadGeneralMailSettings()]);
    } catch (error) {
        console.error('Failed to load the SMTP settings:', error);
    }
}

function toggleSMTPFields() {
    const enabled = document.getElementById('smtp-enabled').checked;
    document.getElementById('smtp-fields').hidden = !enabled;
}

async function saveSMTPConfig(e) {
    e.preventDefault();

    const config = {
        enabled: document.getElementById('smtp-enabled').checked ? 1 : 0,
        host: document.getElementById('smtp-host').value,
        port: parseInt(document.getElementById('smtp-port').value),
        encryption: document.getElementById('smtp-encryption').value,
        username: document.getElementById('smtp-username').value,
        password: document.getElementById('smtp-password').value,
        from_email: document.getElementById('smtp-from-email').value,
        from_name: document.getElementById('smtp-from-name').value
    };

    try {
        await api.put('settings/mail', config, { showErrors: false });
        showSMTPStatus('success', t('ui_settings.email_saved'));
    } catch (error) {
        console.error('Failed to save the SMTP settings:', error);
        showSMTPStatus('error', error.message || t('ui_settings.email_save_failed'));
    }
}

async function sendTestMail() {
    const testEmail = await showPrompt(t('ui_settings.email_test_prompt'));
    if (!testEmail) return;

    if (!testEmail.includes('@')) {
        showSMTPStatus('error', t('ui_settings.email_test_invalid'));
        return;
    }

    showSMTPStatus('info', t('ui_settings.email_test_sending', { email: testEmail }));

    try {
        const result = await api.post('email/test', { email: testEmail }, { showErrors: false });

        if (result.sent) {
            showSMTPStatus('success', t('ui_settings.email_test_sent', { email: testEmail }));
        } else {
            const message = result.message || t('ui_settings.email_unknown_error');
            showSMTPStatus('error', result.detail
                ? t('ui_settings.email_test_error_detail', { message, detail: result.detail })
                : t('ui_settings.email_test_error', { message }));
        }
    } catch (error) {
        showSMTPStatus('error', t('ui_settings.email_test_error', { message: error.message || t('ui_settings.email_test_failed') }));
        console.error(error);
    }
}

/** Invitation default and address for mail links (both in settings/general) */
async function loadGeneralMailSettings() {
    const config = await api.get('settings/general', { showErrors: false });
    const invitation = document.getElementById('einladung-standard');
    if (invitation) invitation.checked = config.auto_send_invitation_email !== '0';
    const appUrl = document.getElementById('app-url');
    if (appUrl) appUrl.value = config.app_url || '';
}

async function saveAppUrl(e) {
    e.preventDefault();
    try {
        await api.put('settings/general', { app_url: document.getElementById('app-url').value.trim() }, { showErrors: false });
        showStatus('app-url-status', 'success', t('ui_settings.email_app_url_saved'));
    } catch (error) {
        showStatus('app-url-status', 'error', error.message || t('ui_settings.email_app_url_save_failed'));
    }
}

/** Saves right away when toggled */
async function saveInvitationDefault(e) {
    const status = document.getElementById('einladung-standard-status');
    try {
        await api.put('settings/general', { auto_send_invitation_email: e.target.checked ? 1 : 0 }, { showErrors: false });
        showInlineStatus(status, 'success', t('ui_settings.email_saved_inline'));
    } catch (error) {
        e.target.checked = !e.target.checked;
        showInlineStatus(status, 'error', t('ui_settings.email_save_error_inline', { error: error.message || t('ui_settings.email_save_failed_inline') }));
    }
}

// Setting and form field of the notification addresses
const NOTIFICATIONS = [['notify_leave', 'notify-email-urlaub'], ['notify_schedule', 'notify-email-dienstplan']];

async function loadNotificationEmails() {
    try {
        const config = await api.get('settings/mail-notifications');
        for (const [key, id] of NOTIFICATIONS) {
            const field = document.getElementById(id);
            if (field) field.value = config[key] || '';
        }
    } catch (error) {
        console.error('Failed to load the notification addresses:', error);
    }
}

async function saveNotificationEmails(e) {
    e.preventDefault();

    const config = Object.fromEntries(NOTIFICATIONS.map(([key, id]) =>
        [key, document.getElementById(id)?.value || '']));

    try {
        await api.put('settings/mail-notifications', config, { showErrors: false });
        showNotifyStatus('success', t('ui_settings.email_recipients_saved'));
    } catch (error) {
        console.error('Failed to save the notification addresses:', error);
        showNotifyStatus('error', error.message || t('ui_settings.email_recipients_save_failed'));
    }
}

document.getElementById('smtp-enabled')?.addEventListener('change', toggleSMTPFields);
document.getElementById('form-smtp-config')?.addEventListener('submit', saveSMTPConfig);
document.getElementById('test-smtp')?.addEventListener('click', sendTestMail);
document.getElementById('form-notification-emails')?.addEventListener('submit', saveNotificationEmails);
document.getElementById('einladung-standard')?.addEventListener('change', saveInvitationDefault);
document.getElementById('form-app-url')?.addEventListener('submit', saveAppUrl);
