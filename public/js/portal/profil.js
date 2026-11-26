/**
 * Employee portal: profile, own email address and calendar subscription
 */

import { api } from '../core/api.js';
import { escapeHtml, formatDateTime, copyToClipboard, weekdayName } from '../core/utils.js';
import { showCopyResult } from './hilfen.js';
import { showSessions } from '../ui/sitzungen.js';
import { showAlert, showConfirm } from '../ui/dialogs.js';
import { t, tHtml } from '../core/i18n.js';

export function initProfile() {
    document.getElementById('change-password').addEventListener('click', () => {
        window.location.href = 'change-password.html';
    });
    document.getElementById('btn-get-calendar-url').addEventListener('click', fetchCalendarUrl);
    document.getElementById('btn-edit-email').addEventListener('click', startEditEmail);
    document.getElementById('btn-cancel-email').addEventListener('click', cancelEditEmail);
    document.getElementById('btn-save-email').addEventListener('click', saveEmail);
}

export async function loadProfile() {
    showSessions(document.getElementById('portal-sitzungen'));
    loadCalendarStatus();
    try {
        const profile = await api.get('portal/profile', { showErrors: false });

        document.getElementById('profile-name').textContent = profile.name;
        document.getElementById('profile-email').textContent = profile.email || '-';
        document.getElementById('profile-hours').textContent = t('ui_portal.hours', { hours: profile.weekly_hours });
        document.getElementById('profile-areas').textContent = profile.area_names || '-';
        document.getElementById('available-hours').textContent = t('ui_portal.hours', { hours: profile.weekly_hours });

        // Work days abbreviated: Montag -> Mo
        const workDaysEl = document.getElementById('profile-arbeitstage');
        if (profile.work_days && profile.work_days.length > 0) {
            workDaysEl.textContent = profile.work_days.map(day => weekdayName(day).substring(0, 2)).join(', ');
        } else {
            workDaysEl.textContent = t('ui_portal.all_days');
        }
    } catch (error) {
        if (error.status === 401) return;
        console.error('Failed to load the profile:', error);
    }
}

function showEmailMsg(text, isError) {
    const el = document.getElementById('profile-email-msg');
    el.textContent = text;
    el.classList.toggle('is-error', isError);
    el.classList.toggle('is-success', !isError);
    el.hidden = false;
}

function startEditEmail() {
    const current = document.getElementById('profile-email').textContent;
    const input = document.getElementById('profile-email-input');
    input.value = (current && current !== '-') ? current : '';
    document.getElementById('profile-email-passwort').value = '';
    document.getElementById('profile-email-display').hidden = true;
    document.getElementById('profile-email-edit').hidden = false;
    document.getElementById('profile-email-msg').hidden = true;
    input.focus();
}

function cancelEditEmail() {
    document.getElementById('profile-email-edit').hidden = true;
    document.getElementById('profile-email-display').hidden = false;
    document.getElementById('profile-email-msg').hidden = true;
}

async function saveEmail() {
    const email = document.getElementById('profile-email-input').value.trim();
    // Simple check in the browser; the backend has the final say
    if (email !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
        showEmailMsg(t('ui_portal.email_invalid'), true);
        return;
    }
    const password = document.getElementById('profile-email-passwort').value;
    if (!password) {
        showEmailMsg(t('ui_portal.email_password_missing'), true);
        return;
    }
    const saveBtn = document.getElementById('btn-save-email');
    saveBtn.disabled = true;
    saveBtn.textContent = t('ui_portal.saving');
    try {
        await api.put('portal/profile', { email, password }, { showErrors: false });
        document.getElementById('profile-email').textContent = email || '-';
        cancelEditEmail();
        showEmailMsg(t('ui_portal.email_saved'), false);
    } catch (error) {
        // Server response: its error text; network error: the browser's message
        const message = error.status
            ? error.message || t('ui_portal.save_failed')
            : error.message || t('ui_portal.save_failed_retry');
        showEmailMsg(message, true);
    } finally {
        saveBtn.disabled = false;
        saveBtn.textContent = t('ui_portal.save');
    }
}

// Is there an active subscription address? It is stored only as a hash and
// shown once when it is created, so a second click creates a new one.
let calendarFeedActive = false;

function showCalendarStatus() {
    const btn = document.getElementById('btn-get-calendar-url');
    btn.textContent = t(calendarFeedActive ? 'ui_portal.calendar_renew_url' : 'ui_portal.calendar_show_url');
}

async function loadCalendarStatus() {
    const status = document.getElementById('calendar-subscription-status');
    try {
        const feed = await api.get('portal/calendar-token', { showErrors: false });
        calendarFeedActive = feed.active;
        status.textContent = feed.active ? t('ui_portal.calendar_active_since', { date: formatDateTime(feed.created_at) }) : '';
        status.hidden = !feed.active;
    } catch {
        // Not enabled or not logged in: the button explains it on click
        calendarFeedActive = false;
        status.hidden = true;
    }
    showCalendarStatus();
}

async function fetchCalendarUrl() {
    if (calendarFeedActive && !await showConfirm(t('ui_portal.calendar_confirm_renew'))) return;
    const btn = document.getElementById('btn-get-calendar-url');
    btn.disabled = true;
    btn.textContent = t('ui_portal.loading_short');

    try {
        const data = await api.post('portal/calendar-token', undefined, { showErrors: false });
        showCalendarUrl(data.url);
    } catch (error) {
        if (error.status === 403) {
            showAlert(t('ui_portal.calendar_not_enabled'));
        } else if (error.status !== 401) {
            console.error('Failed to load the calendar URL:', error);
            showAlert(t('ui_portal.calendar_error'));
        }
    } finally {
        btn.disabled = false;
        await loadCalendarStatus();
    }
}

function showCalendarUrl(url) {
    const modal = document.createElement('div');
    modal.className = 'modal-overlay calendar-dialog-overlay';
    modal.innerHTML = `
        <div class="calendar-dialog">
            <div class="calendar-dialog-head">
                <h3 class="u-m-0">${tHtml('ui_portal.calendar_subscribe')}</h3>
                <button data-action="schliessen" class="calendar-dialog-close" data-dialog-close aria-label="${tHtml('ui_app.close')}">×</button>
            </div>

            <p class="calendar-dialog-hint">${tHtml('ui_portal.calendar_copy_hint')}</p>
            <p class="calendar-dialog-hint"><strong>${tHtml('ui_portal.calendar_url_once')}</strong></p>

            <div class="u-flex u-gap-8 u-mb-20">
                <input type="text" id="calendar-url-input" class="calendar-url-input" aria-label="${tHtml('ui_portal.calendar_url_label')}" value="${escapeHtml(url)}" readonly>
                <button data-action="kopieren" class="btn-primary">
                    ${tHtml('ui_portal.copy')}
                </button>
            </div>

            <div class="calendar-instructions">
                <strong class="calendar-instructions-title">${tHtml('ui_portal.instructions')}</strong>
                <ul>
                    <li><strong>${tHtml('ui_portal.calendar_google')}</strong> ${tHtml('ui_portal.calendar_google_steps')}</li>
                    <li><strong>${tHtml('ui_portal.calendar_outlook')}</strong> ${tHtml('ui_portal.calendar_outlook_steps')}</li>
                    <li><strong>${tHtml('ui_portal.calendar_apple')}</strong> ${tHtml('ui_portal.calendar_apple_steps')}</li>
                </ul>
            </div>

            <div class="calendar-warning">
                <strong>${tHtml('ui_portal.note')}</strong> ${tHtml('ui_portal.calendar_share_warning')}
            </div>
        </div>
    `;
    document.body.appendChild(modal);

    modal.addEventListener('click', async (event) => {
        if (event.target === modal || event.target.closest('[data-action="schliessen"]')) {
            modal.remove();
            return;
        }
        const copyButton = event.target.closest('[data-action="kopieren"]');
        if (copyButton) {
            const input = modal.querySelector('#calendar-url-input');
            input.select();
            showCopyResult(copyButton, await copyToClipboard(input.value));
        }
    });
}
