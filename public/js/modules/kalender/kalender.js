/**
 * Calendar settings (System > calendar): calendar and portal settings, the
 * overview of week releases and the employees' subscription tokens.
 */

import { api } from '../../core/api.js';
import { bindOnce, escapeAttr, escapeHtml, fillYearSelect, formatDateTime, getMondayOfWeek, parseUtc } from '../../core/utils.js';
import { showAlert, showInfoConfirm, showConfirm } from '../../ui/dialogs.js';
import { getLeadLabels } from '../config/rollen.js';
import { showStatus } from '../config/status.js';
import { t, tHtml } from '../../core/i18n.js';

/**
 * Runs on every opening of the settings. Listeners are bound only on the
 * first call, otherwise every opening would submit the form once more.
 */
export function initCalendarModule() {
    const form = document.getElementById('form-kalender-config');
    if (bindOnce(form)) {
        setupEventListeners();
    }
    loadCalendarSettings();
}

function setupEventListeners() {
    // Fill the year select before loading the data, which reads it
    fillYearSelect(document.getElementById('freigaben-jahr-filter'), { selected: new Date().getFullYear() });

    document.getElementById('form-kalender-config').addEventListener('submit', saveCalendarSettings);
    document.getElementById('freigaben-jahr-filter')?.addEventListener('change', loadReleases);

    // Buttons in the tables (releases and subscriptions)
    for (const id of ['freigaben-tbody', 'tokens-tbody']) {
        document.getElementById(id)?.addEventListener('click', (e) => {
            const button = e.target.closest('[data-action]');
            if (button) TABLE_ACTIONS[button.dataset.action]?.(button.dataset);
        });
    }
}

// ==========================================
// CALENDAR SETTINGS
// ==========================================

async function loadCalendarSettings() {
    try {
        const settings = await api.get('settings/portal');

        const absences = document.getElementById('kalender-abwesenheiten');
        const colleagues = document.getElementById('kalender-kollegen');
        const lead = document.getElementById('kalender-lead');
        const pastWeeks = document.getElementById('kalender-vergangene-wochen');
        const emailDefault = document.getElementById('kalender-email-default');

        if (absences) absences.checked = settings.show_absences === '1';
        if (colleagues) colleagues.checked = settings.show_colleagues === '1';
        if (lead) lead.checked = settings.show_lead === '1';
        if (pastWeeks) pastWeeks.value = settings.past_weeks_limit || '3';
        if (emailDefault) emailDefault.checked = settings.mail_on_release_default === '1';
        const visibility = document.getElementById('kalender-plan-sichtbarkeit');
        if (visibility) visibility.value = settings.plan_visibility || 'all';
        const archive = document.getElementById('kalender-archiv-monate');
        if (archive) archive.value = settings.announcement_archive_months || '6';

        updateLeadLabel();

        await Promise.all([loadReleases(), loadTokens()]);
    } catch (error) {
        console.error('Loading the calendar settings failed:', error);
    }
}

/**
 * Label of the lead checkbox with the configured role name
 */
function updateLeadLabel() {
    const label = document.getElementById('label-kalender-lead');
    const singular = getLeadLabels().singular;
    if (label && singular) {
        label.textContent = t('ui_templates.calendar_lead_label', { lead: singular });
    }
}

async function saveCalendarSettings(e) {
    e.preventDefault();

    const settings = {
        show_absences: document.getElementById('kalender-abwesenheiten').checked ? '1' : '0',
        show_colleagues: document.getElementById('kalender-kollegen').checked ? '1' : '0',
        show_lead: document.getElementById('kalender-lead').checked ? '1' : '0',
        past_weeks_limit: document.getElementById('kalender-vergangene-wochen').value,
        mail_on_release_default: document.getElementById('kalender-email-default').checked ? '1' : '0',
        plan_visibility: document.getElementById('kalender-plan-sichtbarkeit').value,
        announcement_archive_months: document.getElementById('kalender-archiv-monate').value
    };

    try {
        await api.put('settings/portal', settings);
        showStatus('kalender-config-status', 'success', t('ui_templates.calendar_settings_saved'));
    } catch (error) {
        console.error('Saving the calendar settings failed:', error);
        showStatus('kalender-config-status', 'error', t('ui_templates.calendar_settings_save_failed'));
    }
}

// ==========================================
// WEEK RELEASES
// ==========================================

/**
 * Released weeks of the selected year
 */
async function loadReleases() {
    const tbody = document.getElementById('freigaben-tbody');
    const countEl = document.getElementById('freigaben-count');
    const yearFilter = document.getElementById('freigaben-jahr-filter');

    if (!tbody) return;

    const year = yearFilter?.value || new Date().getFullYear();

    try {
        const releases = perWeek(await api.get(`week-releases?year=${year}`));

        if (releases.length === 0) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="5" class="kalender-leer">
                        ${tHtml('ui_templates.calendar_no_releases', { year })}
                    </td>
                </tr>
            `;
            if (countEl) countEl.textContent = '';
            return;
        }

        tbody.innerHTML = releases.map(f => {
            const weekDates = getWeekDates(f.year, f.week);
            const releasedAt = f.released_at ? formatWithTime(f.released_at) : '-';
            const isDraft = f.status === 'draft';

            const statusBadge = isDraft
                ? '<span class="kalender-badge kalender-badge--draft">' + tHtml('ui_templates.calendar_status_draft') + '</span>'
                : '<span class="kalender-badge kalender-badge--active">' + tHtml('ui_templates.calendar_status_active') + '</span>';

            const actionButton = isDraft
                ? `<button class="btn-small btn-release-draft" data-action="freigabe-wechseln" data-year="${escapeAttr(f.year)}" data-week="${escapeAttr(f.week)}" title="${tHtml('ui_templates.calendar_finish_editing')}">
                       ${tHtml('ui_templates.calendar_release')}
                   </button>`
                : `<button class="btn-small btn-danger" data-action="freigabe-wechseln" data-year="${escapeAttr(f.year)}" data-week="${escapeAttr(f.week)}" title="${tHtml('ui_templates.calendar_switch_to_draft')}">
                       ${tHtml('ui_templates.calendar_edit')}
                   </button>`;

            return `
                <tr${isDraft ? ' class="kalender-row--draft"' : ''}>
                    <td>
                        <strong>${tHtml('ui_templates.calendar_week', { week: f.week })}</strong>${statusBadge}
                        <div class="u-text-12 u-muted">${f.areaCount === 1 ? tHtml('ui_templates.calendar_areas_released_one', { count: f.areaCount }) : tHtml('ui_templates.calendar_areas_released_many', { count: f.areaCount })}</div>
                    </td>
                    <td>
                        ${weekDates}
                    </td>
                    <td>
                        ${releasedAt}
                    </td>
                    <td>
                        ${escapeHtml(f.released_by || '-')}
                    </td>
                    <td class="u-text-right">
                        ${actionButton}
                    </td>
                </tr>
            `;
        }).join('');

        if (countEl) {
            // Weeks in draft mode do not count as released
            const drafts = releases.filter(f => f.status === 'draft').length;
            const released = releases.length - drafts;
            const weeksText = released === 1
                ? t('ui_templates.calendar_weeks_released_one', { count: released })
                : t('ui_templates.calendar_weeks_released_many', { count: released });
            countEl.textContent = drafts
                ? t('ui_templates.calendar_released_and_draft', { released: weeksText, draft: drafts })
                : weeksText;
        }
    } catch (error) {
        console.error('Loading the releases failed:', error);
        tbody.innerHTML = `
            <tr>
                <td colspan="5" class="kalender-leer kalender-leer--fehler">
                    ${tHtml('ui_templates.calendar_releases_load_failed')}
                </td>
            </tr>
        `;
    }
}

/**
 * Combines the releases (per week and area) per week: in draft mode as soon
 * as one area is; the latest release wins.
 */
function perWeek(releases) {
    const weeks = new Map();
    for (const f of releases) {
        const key = `${f.year}-${f.week}`;
        const week = weeks.get(key) ?? { year: f.year, week: f.week, status: 'released', areaCount: 0, released_at: null, released_by: null };
        week.areaCount++;
        if (f.status === 'draft') week.status = 'draft';
        if (!week.released_at || (f.released_at && f.released_at > week.released_at)) {
            week.released_at = f.released_at;
            week.released_by = f.released_by;
        }
        weeks.set(key, week);
    }
    return [...weeks.values()];
}

/** Date range of a week, e.g. "06.10. - 12.10.2026" */
function getWeekDates(year, week) {
    const weekStart = getMondayOfWeek(year, week);
    const weekEnd = new Date(weekStart);
    weekEnd.setDate(weekStart.getDate() + 6);

    const dayMonth = (d) => `${d.getDate().toString().padStart(2, '0')}.${(d.getMonth() + 1).toString().padStart(2, '0')}.`;
    return `${dayMonth(weekStart)} - ${dayMonth(weekEnd)}${weekEnd.getFullYear()}`;
}

function formatWithTime(dateStr) {
    return formatDateTime(dateStr, { withTime: true });
}

/**
 * Switches the release status (released <-> draft)
 */
async function toggleRelease(year, week) {
    let currentStatus;
    try {
        const result = await api.get(`week-releases/check/${year}/${week}`);
        currentStatus = result.status;
    } catch (error) {
        console.error('Checking the release status failed:', error);
        return;
    }

    if (currentStatus === 'draft') {
        // Draft -> released: release again, with notifications if anything changed
        try {
            const changesData = await api.get(`week-releases/changes/${year}/${week}`);
            const hasChanges = changesData.has_changes && changesData.changes && changesData.changes.length > 0;

            if (hasChanges) {
                const confirmed = await showConfirm(
                    t('ui_templates.calendar_confirm_rerelease', {
                        week, year, changes: changesData.changes.length, employees: changesData.affected_employees.length
                    })
                );
                if (!confirmed) return;

                const result = await api.post('week-releases/re-release', {
                    year,
                    week,
                    send_emails: true
                });
                showAlert(t('ui_templates.calendar_released_with_emails', { week, year, emails: result.emails_sent || 0 }));
            } else {
                await api.post('week-releases/re-release', {
                    year,
                    week,
                    send_emails: false
                });
                showAlert(t('ui_templates.calendar_released_again', { week, year }));
            }
            loadReleases();
        } catch (error) {
            console.error('Releasing the week failed:', error);
            if (!error.alreadyShown) showAlert(t('ui_templates.calendar_release_failed'));
        }
    } else {
        // Released -> draft: switch to draft mode
        const confirmed = await showInfoConfirm({
            title: t('ui_templates.calendar_edit_title', { week, year }),
            message: t('ui_templates.calendar_edit_message'),
            details: t('ui_templates.calendar_edit_details'),
            icon: '📝',
            okText: t('ui_templates.calendar_edit'),
            cancelText: t('ui_templates.cancel')
        });

        if (!confirmed) {
            return;
        }

        try {
            await api.delete(`week-releases/${year}/${week}`);
            showAlert(t('ui_templates.calendar_now_draft', { week, year }));
            loadReleases();
        } catch (error) {
            console.error('Switching to draft mode failed:', error);
            if (!error.alreadyShown) showAlert(t('ui_templates.calendar_draft_failed'));
        }
    }
}

// ==========================================
// SUBSCRIPTION TOKENS
// ==========================================

/**
 * Subscription status of all active employees
 */
async function loadTokens() {
    const tbody = document.getElementById('tokens-tbody');
    const countEl = document.getElementById('tokens-count');

    if (!tbody) return;

    try {
        const tokens = await api.get('admin/calendar-tokens');

        if (tokens.length === 0) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="4" class="kalender-leer">
                        ${tHtml('ui_templates.calendar_no_employees')}
                    </td>
                </tr>
            `;
            if (countEl) countEl.textContent = '';
            return;
        }

        const activeCount = tokens.filter(entry => entry.token_id && entry.token_active).length;

        tbody.innerHTML = tokens.map(entry => {
            let statusBadge, statusText;

            if (!entry.calendar_feed_allowed) {
                statusBadge = 'abo-status--blocked';
                statusText = tHtml('ui_templates.calendar_blocked');
            } else if (entry.token_id && entry.token_active) {
                statusBadge = 'abo-status--active';
                statusText = tHtml('ui_templates.calendar_active');
            } else {
                statusBadge = 'abo-status--none';
                statusText = tHtml('ui_templates.calendar_no_subscription');
            }

            const lastAccess = entry.last_access
                ? formatRelativeTime(parseUtc(entry.last_access)) // stored in UTC
                : '-';

            const employeeId = escapeAttr(entry.employee_id);
            let actions = '';
            if (!entry.calendar_feed_allowed) {
                actions = `<button class="btn-small btn-secondary" data-action="abo-freigeben" data-employee-id="${escapeAttr(employeeId)}">${tHtml('ui_templates.calendar_release')}</button>`;
            } else if (entry.token_id && entry.token_active) {
                // A new address is created by the employee in the portal; it is shown only there, once
                actions = `<button class="btn-small btn-danger" data-action="token-widerrufen" data-employee-id="${escapeAttr(employeeId)}" title="${tHtml('ui_templates.calendar_revoke_token_hint')}">${tHtml('ui_templates.calendar_revoke')}</button>`;
            } else {
                actions = `<button class="btn-small btn-danger" data-action="abo-sperren" data-employee-id="${escapeAttr(employeeId)}">${tHtml('ui_templates.calendar_block')}</button>`;
            }

            return `
                <tr>
                    <td>
                        ${escapeHtml(entry.employee_name)}
                    </td>
                    <td class="u-text-center">
                        <span class="abo-status ${statusBadge}">
                            ${statusText}
                        </span>
                    </td>
                    <td>
                        ${lastAccess}
                    </td>
                    <td class="u-text-right">
                        <div class="kalender-actions">
                            ${actions}
                        </div>
                    </td>
                </tr>
            `;
        }).join('');

        if (countEl) {
            countEl.textContent = t('ui_templates.calendar_subscriptions_count', { active: activeCount, total: tokens.length });
        }
    } catch (error) {
        console.error('Loading the subscription tokens failed:', error);
        tbody.innerHTML = `
            <tr>
                <td colspan="4" class="kalender-leer kalender-leer--fehler">
                    ${tHtml('ui_templates.calendar_employees_load_failed')}
                </td>
            </tr>
        `;
    }
}

/**
 * Relative time ("5 minutes ago"); older than a week as a date
 */
function formatRelativeTime(date) {
    const now = new Date();
    const diff = now - date;
    const minutes = Math.floor(diff / 60000);
    const hours = Math.floor(diff / 3600000);
    const days = Math.floor(diff / 86400000);

    if (minutes < 1) return t('ui_templates.calendar_just_now');
    if (minutes < 60) return minutes === 1 ? t('ui_templates.calendar_minutes_ago_one', { count: minutes }) : t('ui_templates.calendar_minutes_ago_many', { count: minutes });
    if (hours < 24) return hours === 1 ? t('ui_templates.calendar_hours_ago_one', { count: hours }) : t('ui_templates.calendar_hours_ago_many', { count: hours });
    if (days < 7) return days === 1 ? t('ui_templates.calendar_days_ago_one', { count: days }) : t('ui_templates.calendar_days_ago_many', { count: days });
    return date.toLocaleDateString('de-DE');
}

async function revokeToken(employeeId) {
    if (!await showConfirm(t('ui_templates.calendar_confirm_revoke'))) {
        return;
    }

    try {
        await api.post(`admin/calendar-tokens/${employeeId}/revoke`);
        showAlert(t('ui_templates.calendar_token_revoked'), 'success');
        loadTokens();
    } catch (error) {
        console.error('Revoking the token failed:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.calendar_revoke_failed'), 'error');
    }
}

/**
 * Allows or blocks an employee's calendar subscription
 */
async function toggleAccess(employeeId, allowed) {
    try {
        await api.put(`admin/calendar-tokens/${employeeId}/toggle-access`, { allowed });
        showAlert(allowed ? t('ui_templates.calendar_subscription_released') : t('ui_templates.calendar_subscription_blocked'), 'success');
        loadTokens();
    } catch (error) {
        console.error('Changing the subscription access failed:', error);
        if (!error.alreadyShown) showAlert(allowed ? t('ui_templates.calendar_release_failed') : t('ui_templates.calendar_block_access_failed'), 'error');
    }
}

const TABLE_ACTIONS = {
    'freigabe-wechseln': (d) => toggleRelease(Number(d.year), Number(d.week)),
    'abo-freigeben': (d) => toggleAccess(d.employeeId, 1),
    'abo-sperren': (d) => toggleAccess(d.employeeId, 0),
    'token-widerrufen': (d) => revokeToken(d.employeeId)
};
