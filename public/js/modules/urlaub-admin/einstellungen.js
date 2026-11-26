/**
 * Leave management: leave settings (approval, remaining vacation, counted
 * weekdays, defaults, request deadlines, mail notifications)
 */

import { api } from '../../core/api.js';
import { t } from '../../core/i18n.js';
import { showConfirm } from '../../ui/dialogs.js';
import { showNotification } from './gemeinsam.js';
import { clearSettingsCache } from './kontingente.js';
import { ROLE_GROUPS, hasRole } from '../../core/rollen.js';

export function initLeaveSettings() {
    document.getElementById('urlaub-einstellungen-form').addEventListener('submit', (e) => {
        e.preventDefault();
        saveSettings();
    });
    document.getElementById('antrag-deadline-aktiv').addEventListener('change', updateDeadlineSettingsVisibility);
}

export async function loadLeaveSettings() {
    // The form is only visible to admins (saving is admin-only as well)
    if (!hasRole(ROLE_GROUPS.ADMIN)) return;
    try {
        const settings = await api.get('/settings/leave');
        const notificationEmails = await api.get('/settings/mail-notifications');
        renderSettings(settings, notificationEmails);
    } catch (error) {
        console.error('[LeaveAdmin] Failed to load the settings:', error);
        if (!error.alreadyShown) showNotification(t('ui_leave.settings_load_error', { detail: error.message }), 'error');
    }
}

function renderSettings(settings, notificationEmails = {}) {
    const form = document.getElementById('urlaub-einstellungen-form');
    if (!form) return;

    // Counted weekday checkboxes from the comma-separated value
    const countedWeekdays = (settings.counted_weekdays || '1,2,3,4,5')
        .split(',').map(part => part.trim());
    form.querySelectorAll('[name^="berechnungstag_"]').forEach(cb => {
        cb.checked = countedWeekdays.includes(cb.value);
    });

    Object.keys(settings).forEach(key => {
        if (key === 'counted_weekdays') return;
        const input = form.querySelector(`[name="${key}"]`);
        if (input) {
            if (input.type === 'checkbox') {
                input.checked = settings[key] === '1';
            } else {
                input.value = settings[key];
            }
        }
    });

    // Recipient address in the labels of the mail switches
    const leaveEmail = notificationEmails.notify_leave || '';
    updateEmailLabel('mail_on_request', leaveEmail, t('ui_leave.mail_on_request'));
    updateEmailLabel('mail_on_approval', leaveEmail, t('ui_leave.mail_on_approval'), true);
    updateEmailLabel('mail_on_rejection', leaveEmail, t('ui_leave.mail_on_rejection'), true);

    updateDeadlineSettingsVisibility();
}

/** Sets the label text next to a mail checkbox (via DOM, without innerHTML) */
function updateEmailLabel(inputName, email, label, toEmployee = false) {
    const textSpan = document.querySelector(`input[name="${inputName}"]`)?.closest('label')?.querySelector('.email-label-text');
    if (!textSpan) return;

    if (toEmployee) {
        textSpan.textContent = ` ${t('ui_leave.mail_label_employee', { label })}`;
        return;
    }

    // The address is an element of its own in place of {recipient}
    const [before, after = ''] = t('ui_leave.mail_label_recipient', { label }).split('{recipient}');
    textSpan.textContent = ` ${before}`;

    if (email) {
        const codeEl = document.createElement('code');
        codeEl.className = 'email-badge';
        codeEl.textContent = email;
        textSpan.appendChild(codeEl);
    } else {
        const spanEl = document.createElement('span');
        spanEl.className = 'email-not-configured';
        spanEl.textContent = t('ui_leave.mail_not_configured');
        textSpan.appendChild(spanEl);
    }
    textSpan.appendChild(document.createTextNode(after));
}

function updateDeadlineSettingsVisibility() {
    const checkbox = document.getElementById('antrag-deadline-aktiv');
    const settings = document.getElementById('deadline-settings');
    if (!checkbox || !settings) return;

    settings.classList.toggle('urlaub-inaktiv', !checkbox.checked);
    settings.querySelectorAll('input, select').forEach(input => {
        input.disabled = !checkbox.checked;
    });
}

async function saveSettings() {
    const form = document.getElementById('urlaub-einstellungen-form');
    if (!form) return;

    const settings = {};

    // Join the counted weekdays into a comma-separated value
    const countedWeekdays = Array.from(form.querySelectorAll('[name^="berechnungstag_"]'))
        .filter(cb => cb.checked)
        .map(cb => cb.value);
    if (countedWeekdays.length === 0) {
        showNotification(t('ui_leave.counted_days_required'), 'error');
        return;
    }
    settings.counted_weekdays = countedWeekdays.join(',');

    // Checkboxes explicitly as '1'/'0': unchecked ones are missing from
    // FormData, otherwise switches could not be turned off any more
    form.querySelectorAll('input[type="checkbox"]').forEach(cb => {
        if (cb.name && !cb.name.startsWith('berechnungstag_')) {
            settings[cb.name] = cb.checked ? '1' : '0';
        }
    });

    // Remaining fields from FormData (disabled deadline fields are left out on purpose)
    for (const [key, value] of new FormData(form).entries()) {
        if (key in settings || key.startsWith('berechnungstag_')) continue;
        settings[key] = value;
    }

    try {
        let response;
        try {
            response = await api.put('/settings/leave', settings);
        } catch (error) {
            // Stored entitlements change: only after confirmation
            if (error.code !== 'entitlements_change') throw error;
            const { count, year } = error.details || {};
            if (!await showConfirm(t(count === 1 ? 'ui_leave.settings_entitlements_confirm_one' : 'ui_leave.settings_entitlements_confirm_other',
                { count, year }))) return;
            response = await api.put('/settings/leave', { ...settings, confirm_entitlements: true });
        }
        clearSettingsCache();
        showNotification(savedMessage(response), 'success');
    } catch (error) {
        if (!error.alreadyShown) showNotification(t('ui_leave.save_error', { detail: error.message }), 'error');
    }
}

/** Message after saving: rules kept and entitlements adjusted */
function savedMessage(response) {
    const keptYears = response?.rules_kept_years || [];
    const parts = [keptYears.length > 0
        ? t('ui_leave.settings_saved_rules_kept', { year: Math.max(...keptYears) })
        : t('ui_leave.settings_saved')];
    const adjusted = response?.entitlements_updated || 0;
    if (adjusted > 0) {
        parts.push(t(adjusted === 1 ? 'ui_leave.settings_entitlements_updated_one' : 'ui_leave.settings_entitlements_updated_other',
            { count: adjusted }));
    }
    return parts.join(' ');
}
