/**
 * Planner: release of the calendar week
 *
 * Button "release week" with a warning about incomplete staffing, draft mode
 * and the next release with notification of the affected employees. The
 * release applies per area: planners and admins release all areas, an area
 * manager their own.
 */

import { api } from '../../core/api.js';
import { currentWeek } from '../../core/data.js';
import { escapeHtml, escapeAttr, parseLocalDate } from '../../core/utils.js';
import { showAlert, showInfoConfirm } from '../../ui/dialogs.js';
import { getLeadLabels } from '../config/rollen.js';
import { t, tHtml } from '../../core/i18n.js';

/**
 * Sets up the release button (once); rendering the planner sets its status
 * for the shown week
 */
export function initializeWeekReleaseButton() {
    const releaseBtn = document.getElementById('kw-release-btn');
    if (!releaseBtn || releaseBtn.dataset.listenerAdded) return;

    releaseBtn.dataset.listenerAdded = 'true';
    releaseBtn.addEventListener('click', onReleaseClick);
}

async function onReleaseClick() {
    const year = currentWeek.year;
    const week = currentWeek.week;
    const state = await checkWeekReleaseStatus(year, week);

    if (state.has_changes) {
        // Changed after the release: release again and notify
        await showReReleaseDialog(year, week);
    } else if (state.released && state.all_released) {
        await enterDraftMode(year, week);
    } else {
        // Not yet released, or only for some of the areas
        await releaseWeek(year, week, state.pending);
    }
}

async function enterDraftMode(year, week) {
    const confirmed = await showInfoConfirm({
        title: t('ui_planning.rel_edit_title', { week, year }),
        message: t('ui_planning.rel_edit_message'),
        details: t('ui_planning.rel_edit_details'),
        icon: '📝',
        okText: t('ui_planning.rel_edit_ok'),
        cancelText: t('ui_planning.cancel')
    });
    if (!confirmed) return;

    try {
        await api.delete(`week-releases/${year}/${week}`);
        await showAlert(t('ui_planning.rel_edit_mode', { week, year }));
        updateWeekReleaseButton();
    } catch (error) {
        console.error('Failed to enter draft mode:', error);
        if (!error.alreadyShown) await showAlert(t('ui_planning.rel_edit_error'));
    }
}

/**
 * Releases the week; `areas` are those not yet released (empty = all allowed)
 */
async function releaseWeek(year, week, areas = []) {
    try {
        const warnings = await api.get(`week-releases/warnings/${year}/${week}`);

        let shouldRelease = true;
        if (warnings.has_warnings) {
            shouldRelease = await showReleaseWarningDialog(week, warnings.warnings);
        }
        if (!shouldRelease) return;

        // The backend applies the setting 'mail_on_release_default'
        const response = await api.post('week-releases', areas.length ? { year, week, area_ids: areas } : { year, week });
        await showAlert(t('ui_planning.rel_released', { week, year, mails: mailNotice(response?.emails) }));
        updateWeekReleaseButton();
    } catch (error) {
        console.error('Release failed:', error);
        if (!error.alreadyShown) await showAlert(t('ui_planning.rel_error'));
    }
}

/**
 * Notice about sending the release mails (empty if no mails were intended)
 * @param {{configured: boolean, sent: number, failed: number}|null} mails
 */
function mailNotice(mails) {
    if (!mails) return '';
    if (!mails.configured) return t('ui_planning.rel_mail_not_configured');
    let text = mails.sent ? t('ui_planning.rel_mail_sent', { count: mails.sent }) : '';
    if (mails.failed) text += t('ui_planning.rel_mail_failed', { count: mails.failed });
    return text;
}

/**
 * Release state of the week in the user's areas
 * @returns {Promise<{released: boolean, all_released: boolean, has_changes: boolean,
 *   releasedCount: number, total: number, pending: string[]}>}
 */
async function checkWeekReleaseStatus(year, week) {
    try {
        const result = await api.get(`week-releases/check/${year}/${week}`);
        const areas = Object.entries(result.areas || {});
        return {
            released: result.released,
            all_released: result.all_released,
            has_changes: result.has_changes || false,
            releasedCount: areas.filter(([, status]) => status).length,
            total: areas.length,
            pending: areas.filter(([, status]) => !status).map(([id]) => id)
        };
    } catch (error) {
        console.error('checkWeekReleaseStatus failed:', error);
        return { released: false, all_released: false, has_changes: false, releasedCount: 0, total: 0, pending: [] };
    }
}

/**
 * Adapts color, icon and text of the release button to the status of the week
 */
export async function updateWeekReleaseButton() {
    const releaseBtn = document.getElementById('kw-release-btn');
    const releaseIcon = document.getElementById('kw-release-icon');
    const releaseText = document.getElementById('kw-release-text');
    if (!releaseBtn || !releaseIcon || !releaseText) return;

    const { year, week } = currentWeek;
    const state = await checkWeekReleaseStatus(year, week);
    // Another week is shown by now: its request sets the button
    if (currentWeek.year !== year || currentWeek.week !== week) return;

    // Color per status via the class (planung-dialoge.css)
    releaseBtn.classList.remove('btn-secondary', 'btn-success', 'btn-warning');

    if (state.has_changes) {
        // Changed after the release (draft mode)
        releaseBtn.classList.add('btn-warning');
        releaseIcon.textContent = '⚠';
        releaseText.textContent = t('ui_planning.rel_button_again');
        releaseBtn.title = t('ui_planning.rel_button_again_title');
    } else if (state.released && !state.all_released) {
        releaseBtn.classList.add('btn-warning');
        releaseIcon.textContent = '◐';
        releaseText.textContent = t('ui_planning.rel_button_partial', { released: state.releasedCount, total: state.total });
        releaseBtn.title = t('ui_planning.rel_button_partial_title');
    } else if (state.released) {
        releaseBtn.classList.add('btn-success');
        releaseIcon.textContent = '✓';
        releaseText.textContent = t('ui_planning.rel_button_released');
        releaseBtn.title = t('ui_planning.rel_button_released_title');
    } else {
        releaseBtn.classList.add('btn-secondary');
        releaseIcon.textContent = '';
        releaseText.textContent = t('ui_planning.release_week');
        releaseBtn.title = t('ui_planning.release_title');
    }
}

/**
 * Appends an overlay to the body. A click on the background and Escape close
 * it and call `onClose`; close() closes it without. Escape belongs to a
 * question opened on top (ui/dialogs.js); if the shared helper (ui/modale.js)
 * has already handled it via cancel, nothing more happens.
 * @returns {{overlay: HTMLElement, close: Function}}
 */
function showOverlay(html, onClose) {
    const overlay = document.createElement('div');
    overlay.className = 'modal-overlay freigabe-overlay';
    overlay.innerHTML = html;
    document.body.appendChild(overlay);
    const close = () => {
        overlay.remove();
        document.removeEventListener('keydown', onKey);
    };
    const cancel = () => {
        close();
        onClose();
    };
    const onKey = (e) => {
        if (e.key === 'Escape' && !e.defaultPrevented && !document.querySelector('.custom-dialog.active')) cancel();
    };
    document.addEventListener('keydown', onKey);
    overlay.addEventListener('click', (e) => {
        if (e.target === overlay) cancel();
    });
    return { overlay, close };
}

/**
 * Warns before the release about incompletely staffed shifts
 * @returns {Promise<boolean>} true = release anyway
 */
function showReleaseWarningDialog(week, warnings) {
    return new Promise((resolve) => {
        const warningList = warnings.map(w => `<li class="u-mb-4">${escapeHtml(w.message)}</li>`).join('');

        const { overlay, close } = showOverlay(`
            <div class="freigabe-dialog">
                <h3 class="freigabe-titel">${tHtml('ui_planning.rel_warning_title', { week })}</h3>

                <div class="freigabe-box freigabe-box-warnung">
                    <p class="freigabe-box-titel u-mb-12">
                        ${tHtml('ui_planning.rel_warning_understaffed')}
                    </p>
                    <ul class="freigabe-liste">
                        ${warningList}
                    </ul>
                </div>

                <p class="freigabe-nachsatz">
                    ${tHtml('ui_planning.rel_warning_after')}
                </p>

                <div class="freigabe-aktionen">
                    <button id="cancel-release-dialog" class="btn-secondary">${tHtml('ui_planning.cancel')}</button>
                    <button id="confirm-release-dialog" class="btn-primary">${tHtml('ui_planning.rel_warning_confirm')}</button>
                </div>
            </div>
        `, () => resolve(false));

        overlay.querySelector('#cancel-release-dialog').addEventListener('click', () => {
            close();
            resolve(false);
        });
        overlay.querySelector('#confirm-release-dialog').addEventListener('click', () => {
            close();
            resolve(true);
        });
    });
}

/** Values of a change (old_value/new_value are JSON texts) */
function changeValues(json) {
    try {
        return json ? JSON.parse(json) : {};
    } catch {
        return {};
    }
}

/** Text of a language key as HTML, its {placeholders} replaced by ready markup (escaped by the caller) */
function withMarkup(key, parts) {
    return tHtml(key).replace(/\{(\w+)\}/g, (whole, name) => (name in parts ? parts[name] : whole));
}

function changeRow(change) {
    const date = change.date
        ? tHtml('ui_planning.rel_on_date', { date: parseLocalDate(change.date).toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' }) })
        : '';
    const shiftName = escapeHtml(change.shift_name || t('ui_planning.shift_fallback'));
    const employeeName = escapeHtml(change.employee_name || t('ui_planning.employee_fallback'));
    const oldValues = changeValues(change.old_value);
    const newValues = changeValues(change.new_value);
    const times = (w) => w.start_time ? `${w.start_time.slice(0, 5)}-${w.end_time.slice(0, 5)}` : '';
    const lead = escapeHtml(getLeadLabels().singular);

    const employee = `<strong>${employeeName}</strong>`;
    const shift = `<strong>${shiftName}</strong>`;
    const kinds = {
        assignment_add: ['✓', withMarkup('ui_planning.rel_change_assignment_add', { employee, shift, date })],
        assignment_remove: ['✗', withMarkup('ui_planning.rel_change_assignment_remove', { employee, shift, date })],
        assignment_change: ['~', withMarkup('ui_planning.rel_change_assignment_change', { shift, date, employee: employeeName, old: escapeHtml(times(oldValues)), new: escapeHtml(times(newValues)) })],
        lead_add: ['✓', withMarkup('ui_planning.rel_change_lead_add', { employee, role: lead, shift, date })],
        lead_remove: ['✗', withMarkup('ui_planning.rel_change_lead_remove', { employee, role: lead, shift, date })],
        shift_add: ['+', withMarkup('ui_planning.rel_change_shift_add', { shift })],
        shift_remove: ['✗', withMarkup('ui_planning.rel_change_shift_remove', { shift })],
        shift_change: ['~', withMarkup('ui_planning.rel_change_shift_change', { shift })],
    };
    const [icon, text] = kinds[change.change_type] || ['→', withMarkup('ui_planning.rel_change_other', { employee, shift: shiftName, date })];

    return `<div class="freigabe-zeile">
        <span class="freigabe-zeile-symbol">${icon}</span>
        <span>${text}</span>
    </div>`;
}

function affectedRow(emp, idx) {
    const name = escapeHtml(emp.name);
    if (emp.email) {
        const checkboxId = `notify-emp-${idx}`;
        return `<div class="freigabe-person">
            <input type="checkbox" id="${checkboxId}" data-email="${escapeAttr(emp.email)}" data-name="${escapeAttr(emp.name)}" data-id="${escapeAttr(emp.id)}" class="notify-checkbox" checked>
            <label for="${checkboxId}" class="freigabe-person-name">
                <strong>${name}</strong>
                <span class="freigabe-mail">${escapeHtml(emp.email)}</span>
            </label>
            <span class="freigabe-status-mail">${tHtml('ui_planning.rel_email')}</span>
        </div>`;
    }
    return `<div class="freigabe-person freigabe-person-ohne-mail">
        <span class="freigabe-ohne-mail-symbol">—</span>
        <span class="u-grow">
            <strong>${name}</strong>
        </span>
        <span class="freigabe-status-manuell">${tHtml('ui_planning.rel_notify_manually')}</span>
    </div>`;
}

/**
 * Dialog for releasing again with the list of changes and the selection of
 * the employees to notify
 */
async function showReReleaseDialog(year, week) {
    let changesData;
    try {
        changesData = await api.get(`week-releases/changes/${year}/${week}`);
    } catch (error) {
        console.error('Failed to load the changes:', error);
        if (!error.alreadyShown) await showAlert(t('ui_planning.rel_changes_load_error'));
        return;
    }

    const hasChanges = changesData.has_changes && changesData.changes.length > 0;
    const affected = hasChanges ? changesData.affected_employees : [];
    const employeesWithEmail = affected.filter(e => e.email).length;
    const employeesWithoutEmail = affected.length - employeesWithEmail;

    let dialogContent;
    if (hasChanges) {
        dialogContent = `
            <div class="freigabe-box freigabe-box-warnung">
                <p class="freigabe-box-titel">
                    ${tHtml('ui_planning.rel_changed_after')}
                </p>
                <p class="freigabe-box-text">
                    ${tHtml('ui_planning.rel_changed_after_hint')}
                </p>
            </div>

            <div class="u-mb-20">
                <p class="freigabe-abschnitt-titel">${tHtml('ui_planning.rel_changes_since')}</p>
                <div class="freigabe-scrollliste">
                    ${changesData.changes.map(changeRow).join('')}
                </div>
            </div>

            <div class="u-mb-20">
                <div class="u-flex u-justify-between u-items-center u-mb-12">
                    <p class="freigabe-abschnitt-titel u-m-0">
                        ${tHtml('ui_planning.rel_notify_affected')}
                    </p>
                    ${employeesWithEmail > 1 ? `
                    <div class="u-flex u-gap-8">
                        <button type="button" id="select-all-notify" class="btn-small btn-secondary freigabe-knopf-klein">${tHtml('ui_planning.rel_select_all')}</button>
                        <button type="button" id="select-none-notify" class="btn-small btn-secondary freigabe-knopf-klein">${tHtml('ui_planning.rel_select_none')}</button>
                    </div>
                    ` : ''}
                </div>
                <div class="freigabe-scrollliste">
                    ${affected.map(affectedRow).join('')}
                </div>
                ${employeesWithoutEmail > 0 ? `
                <p class="freigabe-ohne-mail-hinweis">
                    ${employeesWithoutEmail === 1
                        ? tHtml('ui_planning.rel_without_email_one', { count: employeesWithoutEmail })
                        : tHtml('ui_planning.rel_without_email_many', { count: employeesWithoutEmail })}
                </p>
                ` : ''}
            </div>

            <div class="freigabe-box freigabe-box-info">
                <p class="freigabe-box-text u-text-13">
                    <strong>${tHtml('ui_planning.rel_hint_label')}</strong> ${tHtml('ui_planning.rel_hint_personally')}
                </p>
            </div>
        `;
    } else {
        dialogContent = `
            <div class="freigabe-box freigabe-box-ok">
                <p class="freigabe-box-titel">
                    ${tHtml('ui_planning.rel_no_changes')}
                </p>
                <p class="freigabe-box-text">
                    ${tHtml('ui_planning.rel_no_changes_hint')}
                </p>
            </div>
        `;
    }

    const { overlay, close } = showOverlay(`
        <div class="freigabe-dialog freigabe-dialog-breit">
            <h3 class="freigabe-titel">${tHtml('ui_planning.rel_dialog_title', { week })}</h3>
            ${dialogContent}
            <div class="freigabe-aktionen">
                <button id="cancel-rerelease-dialog" class="btn-secondary">${tHtml('ui_planning.cancel')}</button>
                <button id="confirm-rerelease-dialog" class="btn-primary${hasChanges ? ' freigabe-knopf-warnung' : ''}">${hasChanges ? tHtml('ui_planning.rel_release_and_notify') : tHtml('ui_planning.rel_release')}</button>
            </div>
        </div>
    `, () => {});

    const setAll = (value) => overlay.querySelectorAll('.notify-checkbox').forEach(cb => { cb.checked = value; });
    overlay.querySelector('#cancel-rerelease-dialog').addEventListener('click', close);
    overlay.querySelector('#select-all-notify')?.addEventListener('click', () => setAll(true));
    overlay.querySelector('#select-none-notify')?.addEventListener('click', () => setAll(false));

    overlay.querySelector('#confirm-rerelease-dialog').addEventListener('click', async () => {
        const selectedEmployees = [...overlay.querySelectorAll('.notify-checkbox:checked')].map(cb => ({
            id: cb.dataset.id,
            email: cb.dataset.email,
            name: cb.dataset.name
        }));

        try {
            const result = await api.post('week-releases/re-release', {
                year,
                week,
                notify_employees: selectedEmployees
            });

            close();

            let message = t('ui_planning.rel_rereleased', { week, year });
            if (result.emails_sent > 0) {
                message += t('ui_planning.rel_mail_sent', { count: result.emails_sent });
            }
            if (result.emails_failed > 0) {
                message += t('ui_planning.rel_rerelease_mail_failed', { count: result.emails_failed });
            }
            if (employeesWithoutEmail > 0) {
                message += t('ui_planning.rel_rerelease_without_email', { count: employeesWithoutEmail });
            }

            await showAlert(message);
            updateWeekReleaseButton();
        } catch (error) {
            console.error('Releasing again failed:', error);
            if (!error.alreadyShown) await showAlert(t('ui_planning.rel_rerelease_error', { error: error.message || error }));
        }
    });
}
