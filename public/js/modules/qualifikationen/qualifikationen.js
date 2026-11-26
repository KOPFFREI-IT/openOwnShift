/**
 * Qualifications: loading, check for planning and the select field of the
 * shift dialogs. They are managed in the areas tab (verwaltung.js).
 */

import { api } from '../../core/api.js';
import { data } from '../../core/data.js';
import { escapeHtml, escapeAttr } from '../../core/utils.js';
import { tHtml } from '../../core/i18n.js';

export async function loadQualifications() {
    try {
        data.qualifications = await api.get('qualifications', { showErrors: false });
    } catch (error) {
        console.error('Failed to load qualifications:', error);
        data.qualifications = [];
    }
}

export function qualificationById(id) {
    return data.qualifications.find(q => q.id === Number(id)) || null;
}

/**
 * The qualification the shift requires if the employee lacks it on that day
 * (not assigned or expired), otherwise null. An inactive qualification is
 * never required.
 *
 * @returns {{id: number, name: string, required: boolean}|null}
 */
export function missingQualification(employee, shift, date) {
    if (!shift?.qualification_id) return null;
    const required = qualificationById(shift.qualification_id);
    if (!required?.active) return null;
    const has = (employee.qualifications || []).some(q =>
        q.id === required.id && (!q.valid_until || q.valid_until >= date));
    return has ? null : required;
}

/** Options for "qualification required" (empty = none); inactive ones only if already selected */
function qualificationOptions(selected = null) {
    const options = data.qualifications
        .filter(q => q.active || q.id === Number(selected))
        .map(q => `<option value="${escapeAttr(q.id)}"${q.id === Number(selected) ? ' selected' : ''}>${escapeHtml(q.name)}${q.active ? (q.required ? ` ${tHtml('ui_employees.qualification_required')}` : '') : ` ${tHtml('ui_employees.qualification_inactive_suffix')}`}</option>`)
        .join('');
    return `<option value="">${tHtml('ui_employees.select_none')}</option>${options}`;
}

/** Fills a select field; without any qualifications its form group stays hidden */
export function fillQualificationSelect(select, selected = null) {
    if (!select) return;
    select.innerHTML = qualificationOptions(selected);
    const group = select.closest('.form-group');
    if (group) group.hidden = data.qualifications.length === 0;
}

/** Value of a select field for the API (null = none) */
export function selectedQualification(select) {
    return select && select.value ? Number(select.value) : null;
}
