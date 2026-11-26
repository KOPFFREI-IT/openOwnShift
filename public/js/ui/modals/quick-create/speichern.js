/**
 * Quick creation: saving
 *
 * Creates the shifts of the shown week (one-off) or a shift template from
 * which the backend generates the shifts for the period (recurring).
 * Preselected employees and lead are assigned in the shown week.
 */

import { api } from '../../../core/api.js';
import { data, currentWeek } from '../../../core/data.js';
import { calculateShiftHours, formatLocalDate, getMondayOfWeek, getWeeksInYear, weekdayName } from '../../../core/utils.js';
import { showAlert } from '../../dialogs.js';
import { renderSmartShifts } from '../../../modules/smartshifts/rendering.js';
import { getQuickBreaks } from './pausen.js';
import { selectedQualification } from '../../../modules/qualifikationen/qualifikationen.js';
import { recurrence } from './wiederkehrend.js';
import { preselectedEmployees, selectedLead } from './mitarbeiter.js';
import { loadWeekShifts, loadWeekLeads, loadSchedule } from '../../../core/laden.js';
import { t } from '../../../core/i18n.js';


const dateOfWeekday = (weekday) => currentWeek.dates[weekday - 1]?.date;

/**
 * Submits the form
 * @returns {Promise<boolean>} true if something was saved
 */
export async function saveQuickCreate() {
    const areaId = document.getElementById('quick-bereich').value;
    const input = {
        areaId,
        name: document.getElementById('quick-name').value,
        startTime: document.getElementById('quick-von').value,
        endTime: document.getElementById('quick-bis').value,
        required_staff: parseInt(document.getElementById('quick-soll').value, 10),
        needsLead: document.getElementById('quick-needs-lead').checked,
        qualificationId: selectedQualification(document.getElementById('quick-qualifikation')),
        days: Array.from(document.querySelectorAll('.quick-wochentag:checked')).map(cb => Number(cb.value))
    };

    if (input.days.length === 0) {
        await showAlert(t('ui_planning.qc_choose_weekday'));
        return false;
    }

    // End before start is a night shift across midnight (22:00-06:00)
    if (!input.startTime || !input.endTime || input.startTime === input.endTime) {
        await showAlert(t('ui_planning.qc_times_required'));
        return false;
    }
    input.hours = calculateShiftHours(input.startTime, input.endTime);

    try {
        if (document.getElementById('quick-wiederkehrend')?.checked) {
            await saveRecurring(input);
            return true;
        }
        return await saveOneOff(input);
    } catch (error) {
        console.error('Failed to create:', error);
        if (!error.alreadyShown) await showAlert(t('ui_planning.qc_create_error'));
        return false;
    }
}

/**
 * Assigns lead and preselected employees to the new shifts of the shown week
 * one by one; the server checks every assignment (e.g. absence).
 * @param {Array<{id, weekday}>} shifts
 * @returns {Promise<string[]>} notes about rejected assignments
 */
async function assign(shifts, employeeIds, leadId) {
    const rejected = [];
    const name = (id) => data.employees.find(m => m.id === id)?.name || id;
    const attempt = async (request, who, date) => {
        try {
            await request();
        } catch (error) {
            rejected.push(t('ui_planning.qc_rejected_entry', { who, date: date.split('-').reverse().join('.'), error: error.message }));
        }
    };

    for (const shift of shifts) {
        const date = dateOfWeekday(shift.weekday);
        if (!date) continue;
        const target = { year: currentWeek.year, week: currentWeek.week, shift_id: shift.id, date };

        for (const employeeId of employeeIds) {
            await attempt(() => api.post('assignments', { ...target, employee_id: employeeId }, { showErrors: false }), name(employeeId), date);
        }
        if (leadId) {
            await attempt(() => api.post('assignments/lead', { ...target, employee_id: leadId }, { showErrors: false }), t('ui_planning.qc_lead_suffix', { name: name(leadId) }), date);
        }
    }

    if (employeeIds.length > 0) {
        await loadSchedule();
    }
    if (leadId) {
        await loadWeekLeads();
    }
    return rejected;
}

/** Note about rejected assignments for the final message */
function rejectedNote(rejected) {
    return rejected.length ? t('ui_planning.qc_not_assigned', { list: rejected.join('\n') }) : '';
}

async function redraw() {
    if (document.getElementById('tab-smartshifts')?.classList.contains('active')) {
        await renderSmartShifts();
    }
}

/**
 * Shifts only for the shown week. If a day fails, those already created
 * stay: they are shown and deselected in the form so that saving again only
 * creates the remaining days.
 * @returns {Promise<boolean>} true if all days were created
 */
async function saveOneOff(input) {
    const breaks = getQuickBreaks();

    // One after another to avoid locks in SQLite
    const created = [];
    for (const weekday of input.days) {
        try {
            const result = await api.post('shifts', {
                year: currentWeek.year,
                week: currentWeek.week,
                weekday,
                area_id: input.areaId,
                name: input.name,
                start_time: input.startTime,
                end_time: input.endTime,
                required_staff: input.required_staff,
                needs_lead: input.needsLead ? 1 : 0,
                qualification_id: input.qualificationId,
                breaks: breaks.length > 0 ? breaks : undefined
            }, { showErrors: false });
            created.push({ id: result.id, weekday });
        } catch (error) {
            if (created.length === 0) {
                await showAlert(t('ui_planning.qc_not_created', { error: error.message }));
                return false;
            }
            // The shifts already created get their preselections now; saving
            // again only creates and staffs the remaining days
            const employeeIds = preselectedEmployees();
            const leadId = selectedLead();
            const rejected = (employeeIds.length > 0 || leadId) ? await assign(created, employeeIds, leadId) : [];
            await loadWeekShifts();
            await redraw();
            created.forEach(({ weekday: day }) => {
                const field = document.querySelector(`.quick-wochentag[value="${day}"]`);
                if (field) {
                    field.checked = false;
                    field.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
            await showAlert(t('ui_planning.qc_partially_created', {
                created: created.length,
                total: input.days.length,
                days: created.map(a => weekdayName(a.weekday)).join(', '),
                day: weekdayName(weekday),
                error: error.message,
                rejected: rejectedNote(rejected)
            }));
            return false;
        }
    }

    const employeeIds = preselectedEmployees();
    const leadId = selectedLead();
    const rejected = (employeeIds.length > 0 || leadId) ? await assign(created, employeeIds, leadId) : [];

    await loadWeekShifts();
    await redraw();

    const count = input.days.length;
    const employeesText = employeeIds.length > 0 ? t('ui_planning.qc_with_employees', { count: employeeIds.length }) : '';
    const leadText = leadId ? t('ui_planning.qc_with_lead') : '';
    const values = { count, employees: employeesText, lead: leadText, rejected: rejectedNote(rejected) };
    await showAlert(count > 1 ? t('ui_planning.qc_created_many', values) : t('ui_planning.qc_created_one', values));
    return true;
}

/**
 * Creates a shift template; the backend generates the shifts of the period
 */
async function saveRecurring(input) {
    const currentYear = currentWeek?.year || new Date().getFullYear();
    const currentWeekNumber = currentWeek?.week || 1;
    const breaks = getQuickBreaks();
    const r = recurrence({ fromWeek: currentWeekNumber, fromYear: currentYear, toWeek: getWeeksInYear(currentYear), toYear: currentYear });

    // Valid from the Monday of the first to the Sunday of the last week (local date)
    const lastSunday = getMondayOfWeek(r.toYear, r.toWeek);
    lastSunday.setDate(lastSunday.getDate() + 6);

    const response = await api.post('shift-templates', {
        name: input.name,
        area_id: input.areaId,
        recurrence: r.kind,
        recurrence_interval: r.kind === 'every_x_weeks' ? r.interval : 1,
        weekdays: input.days.join(','),
        start_time: input.startTime,
        end_time: input.endTime,
        required_staff: input.required_staff,
        needs_lead: input.needsLead ? 1 : 0,
        qualification_id: input.qualificationId,
        valid_from: formatLocalDate(getMondayOfWeek(r.fromYear, r.fromWeek)),
        valid_until: formatLocalDate(lastSunday),
        skip_holidays: document.getElementById('quick-feiertage-ausschliessen')?.checked ? 1 : 0,
        skip_existing: document.getElementById('quick-skip-existing')?.checked ? 1 : 0,
        active: 1,
        // Generate the shifts right away
        generate: true,
        generate_from_week: r.fromWeek,
        generate_from_year: r.fromYear,
        generate_to_week: r.toWeek,
        generate_to_year: r.toYear,
        breaks: breaks.length > 0 ? breaks : undefined
    });

    const count = response?.generated_count ?? 0;
    await loadWeekShifts();
    await redraw();

    // Recurring shifts have no preselected employees (wiederkehrend.js)
    const message = count > 0
        ? t('ui_planning.qc_recurring_created', { count })
        : t('ui_planning.qc_recurring_none');
    await showAlert(message);
}
