/**
 * Calendar export dialog: exports the displayed week as an ICS calendar for
 * one employee or all scheduled ones (ZIP), as a download or by mail. Errors
 * and results appear in the dialog's status (not additionally as a toast).
 */

import { api } from '../../core/api.js';
import { exportUrl } from '../../core/exports.js';
import { data, currentWeek } from '../../core/data.js';
import { getTeamEmployees, getLeadEmployees } from '../../modules/smartshifts/helpers.js';
import { t, tHtml } from '../../core/i18n.js';

let initialized = false;

const STATUS_CLASSES = {
    info: 'status-box--info',
    success: 'status-box--success',
    warning: 'status-box--warning',
    error: 'status-box--error'
};

/**
 * Shows the status below the buttons; hidden without text
 * @param {'info'|'success'|'warning'|'error'} kind
 */
function showSendStatus(text, kind = 'info') {
    const statusDiv = document.getElementById('email-send-status');
    if (!statusDiv) return;
    statusDiv.hidden = !text;
    statusDiv.textContent = text || '';
    statusDiv.classList.remove(...Object.values(STATUS_CLASSES));
    statusDiv.classList.add(STATUS_CLASSES[kind]);
}

/** Binds the dialog's listeners on first open */
function initializeEventListeners() {
    if (initialized) return;

    document.getElementById('close-calendar-export')?.addEventListener('click', closeCalendarExportModal);
    document.getElementById('cancel-calendar-export')?.addEventListener('click', closeCalendarExportModal);
    document.getElementById('download-calendar-export')?.addEventListener('click', downloadCalendarExport);
    document.getElementById('email-calendar-export')?.addEventListener('click', emailCalendarExport);
    document.getElementById('calendar-export-mitarbeiter')?.addEventListener('change', updateCalendarExportButton);

    initialized = true;
}

export function openCalendarExportModal() {
    initializeEventListeners();
    const modal = document.getElementById('modal-calendar-export');
    const employeeSelect = document.getElementById('calendar-export-mitarbeiter');
    const weekDisplay = document.getElementById('calendar-export-week');

    weekDisplay.textContent = t('ui_templates.week_of_year', { week: String(currentWeek.week).padStart(2, '0'), year: currentWeek.year });
    showSendStatus('');

    // Active employees and shift leads
    employeeSelect.innerHTML = `<option value="all">${tHtml('ui_templates.ics_all_employees_zip')}</option>`;
    [...getTeamEmployees(), ...getLeadEmployees()]
        .sort((a, b) => a.name.localeCompare(b.name))
        .forEach(employee => {
            const option = document.createElement('option');
            option.value = employee.id;
            option.textContent = employee.name;
            employeeSelect.appendChild(option);
        });

    updateCalendarExportButton();
    modal.classList.add('active');
}

function closeCalendarExportModal() {
    document.getElementById('modal-calendar-export').classList.remove('active');
}

/**
 * Button text matching the selection (all: ZIP, single: ICS)
 */
function updateCalendarExportButton() {
    const select = document.getElementById('calendar-export-mitarbeiter');
    document.getElementById('calendar-export-btn-text').textContent = select.value === 'all' ? t('ui_templates.ics_download_zip') : t('ui_templates.ics_download_ics');
    showSendStatus('');
}

/**
 * Downloads the calendar export (ICS or ZIP). Via a link instead of
 * window.open: after waiting for the token, browsers would block the window.
 */
async function downloadCalendarExport() {
    const selectedValue = document.getElementById('calendar-export-mitarbeiter').value;
    const { year, week } = currentWeek;

    try {
        let url;
        if (selectedValue === 'all') {
            url = await exportUrl(`export/ics-bulk/${year}/${week}`);
        } else {
            url = await exportUrl(`export/ics/${selectedValue}`, { year, week });
        }

        const link = document.createElement('a');
        link.href = url;
        link.download = '';
        document.body.appendChild(link);
        link.click();
        link.remove();
        closeCalendarExportModal();
    } catch (error) {
        console.error('ICS download failed:', error);
        showSendStatus(t('ui_templates.error_with_message', { message: error.message }), 'error');
    }
}

/**
 * Sends calendars by mail (one employee or all scheduled ones)
 */
async function emailCalendarExport() {
    const selectedValue = document.getElementById('calendar-export-mitarbeiter').value;
    const { year, week } = currentWeek;

    try {
        if (selectedValue === 'all') {
            showSendStatus(t('ui_templates.ics_sending_emails'));
            const result = await api.post('email/send-bulk', { year, week }, { showErrors: false });

            const sent = result.sent || 0;
            const total = result.total || 0;
            const failed = (result.results || []).filter(r => !r.sent).map(r => r.employee);
            let text = total === 0
                ? t('ui_templates.ics_nobody_with_email')
                : t('ui_templates.ics_emails_sent', { sent, total });
            if (failed.length > 0) text += `\n\n${t('ui_templates.ics_failed_for', { names: failed.join(', ') })}`;
            showSendStatus(text, total > 0 && sent === total ? 'success' : (sent > 0 ? 'warning' : 'error'));
            return;
        }

        const employee = data.employees.find(m => m.id === selectedValue);
        if (!employee) throw new Error(t('ui_templates.employee_not_found'));
        if (!employee.email) {
            showSendStatus(t('ui_templates.ics_no_email', { name: employee.name }), 'error');
            return;
        }

        showSendStatus(t('ui_templates.ics_sending_email'));
        const result = await api.post('email/send-ics', { employee_id: selectedValue, year, week }, { showErrors: false });
        if (!result.sent) throw new Error(result.message || t('ui_templates.ics_send_failed'));
        showSendStatus(t('ui_templates.ics_email_sent', { name: employee.name, email: employee.email }), 'success');
    } catch (error) {
        console.error('Sending mail failed:', error);
        showSendStatus(t('ui_templates.error_with_message', { message: error.message }), 'error');
    }
}
