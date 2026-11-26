/**
 * Employees: delete and anonymize
 */

import { api } from '../../core/api.js';
import { data } from '../../core/data.js';
import { showAlert, showConfirm } from '../../ui/dialogs.js';
import { loadEmployees } from '../../core/laden.js';
import { showEmployeesWithAccounts } from './liste.js';
import { t } from '../../core/i18n.js';

/**
 * Warning listing the employee's future assignments.
 * @param {string} id - employee ID
 * @param {string} name - employee name
 * @param {string} consequence - what happens to the assignments
 * @returns {Promise<string>} warning text (empty without future assignments)
 */
async function buildFutureAssignmentsWarning(id, name, consequence) {
    try {
        const future = await api.get(`employees/${id}/future-assignments`);
        if (future.total === 0) return '';

        let warning = `\n\n${t('ui_employees.future_warning', { name, count: future.total })}\n`;

        if (future.affected_weeks && future.affected_weeks.length > 0) {
            warning += `\n${t('ui_employees.future_weeks', { weeks: future.affected_weeks.join(', ') })}\n`;
        }

        const details = [];
        const line = (a, key) => t(key, {
            date: a.date || '',
            week: a.week ? t('ui_employees.calendar_week', { week: a.week }) : '',
            shift: a.shift_name || t('ui_employees.shift_fallback')
        });
        for (const a of future.team) {
            details.push(`  • ${line(a, 'ui_employees.future_line_team')}`);
        }
        for (const a of future.lead) {
            details.push(`  • ${line(a, 'ui_employees.future_line_lead')}`);
        }
        if (future.has_more_team || future.has_more_lead) {
            details.push(`  • ${t('ui_employees.future_more')}`);
        }
        warning += details.join('\n');
        warning += `\n\n${consequence}`;
        return warning;
    } catch (e) {
        console.warn('Failed to check future assignments:', e);
        return '';
    }
}

/**
 * Anonymizes an employee (GDPR Art. 17, right to erasure).
 * Removes personal data but keeps the assignments for reports.
 * @returns {Promise<boolean>} true if anonymized
 */
export async function anonymizeEmployee(id, name) {
    const futureWarning = await buildFutureAssignmentsWarning(
        id, name,
        t('ui_employees.anonymize_future_consequence')
    );

    const confirmed = await showConfirm(
        t('ui_employees.anonymize_confirm', { name }) +
        futureWarning +
        `\n\n${t('ui_employees.anonymize_irreversible')}`
    );

    if (!confirmed) return false;

    // Irreversible: ask a second time
    const doubleConfirmed = await showConfirm(
        t('ui_employees.anonymize_confirm_again', { name })
    );

    if (!doubleConfirmed) return false;

    try {
        const result = await api.post(`employees/${id}/anonymize`);
        await showAlert(
            t('ui_employees.anonymize_done', { name: result.anonymized_name || t('ui_employees.anonymized_fallback') })
        );
        await loadEmployees();
        await showEmployeesWithAccounts();
        return true;
    } catch (error) {
        console.error('Failed to anonymize employee:', error);
        const errorMsg = error.message || t('ui_employees.anonymize_failed');
        if (!error.alreadyShown) await showAlert('❌ ' + errorMsg);
        return false;
    }
}

export async function deleteEmployee(id) {
    const employee = data.employees.find(m => m.id === id);
    const employeeName = employee?.name || id;

    const futureWarning = await buildFutureAssignmentsWarning(
        id, employeeName,
        t('ui_employees.delete_future_consequence')
    );

    if (await showConfirm(t('ui_employees.delete_confirm', { name: employeeName }) + futureWarning)) {
        try {
            await api.delete(`employees/${id}`);
            await loadEmployees();
            await showEmployeesWithAccounts();
        } catch (error) {
            console.error('Failed to delete employee:', error);
        }
    }
}
