/**
 * Export of schedules as PDF
 *
 * Export URLs carry a separate export token instead of the session token:
 * short-lived (5 min), bound to exactly one export and useless for the rest
 * of the API.
 */

import { api } from './api.js';
import { currentWeek } from './data.js';
import { showAlert } from '../ui/dialogs.js';
import { t } from './i18n.js';
import { formatLocalDate } from './utils.js';

/**
 * Downloads the database as a backup (backup_dienstplan_YYYY-MM-DD.db).
 * api.download shows server errors itself (error.alreadyShown).
 */
export function downloadBackup() {
    return api.download('system/backup', `backup_dienstplan_${formatLocalDate(new Date())}.db`);
}

/**
 * URL of an export with a fresh export token. The caller reports errors
 * (also those of the server).
 * @param {string} path - export without api.php, also the scope of the token (e.g. 'export/ics/ma-1')
 * @param {Object<string, string|number>} [params] - further query parameters
 * @returns {Promise<string>}
 */
export async function exportUrl(path, params = {}) {
    const result = await api.post('export-token', { scope: path }, { showErrors: false });
    const token = result?.token;
    if (!token) throw new Error(t('ui_app.export_token_failed'));
    const encoded = path.split('/').map(encodeURIComponent).join('/');
    return `api.php/${encoded}?${new URLSearchParams({ ...params, token })}`;
}

/**
 * Opens an export in a new window. The window opens within the click: after
 * waiting for the token, popup blockers (e.g. in Safari and Firefox) would not
 * allow it any more. It gets its URL as soon as the token is there.
 * @param {string} path - export without api.php, also the scope of the token (e.g. 'export/ics/ma-1')
 * @param {Object<string, string|number>} [params] - further query parameters
 */
async function openExport(path, params = {}) {
    const win = window.open('', '_blank');
    try {
        // The caller reports errors once the empty window is closed again
        const url = await exportUrl(path, params);
        if (win) {
            win.location.href = url;
        } else {
            window.open(url, '_blank');
        }
    } catch (error) {
        win?.close();
        throw error;
    }
}

/** PDF export of the week shown with the chosen display options */
async function exportWeek(kind, errorText) {
    try {
        await openExport(`export/${kind}/${currentWeek.year}/${currentWeek.week}`, {
            show_names: document.getElementById('export-show-names')?.checked ? 1 : 0,
            show_colors: document.getElementById('export-show-colors')?.checked ? 1 : 0
        });
    } catch (error) {
        console.error(errorText, error);
        if (!error.alreadyShown) await showAlert(error.error || errorText);
    }
}

/** Weekly plan per employee as PDF */
export function exportEmployeePlan() {
    return exportWeek('employees', t('ui_app.export_failed'));
}

/** Weekly plan by areas as PDF */
export function exportPDFAreas() {
    return exportWeek('areas', t('ui_app.export_pdf_failed'));
}

/** Week overview (timeline) as PDF */
export function exportPDFTimeline() {
    return exportWeek('timeline', t('ui_app.export_timeline_failed'));
}
