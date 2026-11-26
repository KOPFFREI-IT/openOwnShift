/**
 * Loading the planning data
 *
 * Fills data and currentWeek from core/data.js. Modules import the functions
 * directly; the caller updates the display.
 */

import { api } from './api.js';
import { data, currentWeek } from './data.js';
import { isoWeek } from './utils.js';
import { ROLE_GROUPS, hasRole } from './rollen.js';

export async function loadEmployees() {
    try {
        const showInactive = document.getElementById('show-inactive-toggle')?.checked || false;
        const activeOnly = showInactive ? '0' : '1';

        data.employees = await api.get(`employees?active_only=${activeOnly}`);
    } catch (error) {
        console.error('Failed to load employees:', error);
    }
}

/**
 * Areas for selection lists, without changing data.areas; an empty list if
 * they cannot be loaded
 */
export async function fetchAreaList() {
    try {
        return await api.get('areas');
    } catch (error) {
        console.error('Failed to load areas:', error);
        return [];
    }
}

export async function loadAbsenceTypes() {
    try {
        data.absence_types = await api.get('absence-types');
    } catch (error) {
        console.error('Failed to load absence types:', error);
    }
}

export async function loadAbsences() {
    try {
        data.absences = await api.get('absences');
    } catch (error) {
        console.error('Failed to load absences:', error);
    }
}

export async function loadAvailabilityRules() {
    try {
        const allRules = await api.get('availability-rules');

        // Grouped by employee_id for quick access
        data.availabilityRules = {};
        allRules.forEach(rule => {
            if (!data.availabilityRules[rule.employee_id]) {
                data.availabilityRules[rule.employee_id] = [];
            }
            data.availabilityRules[rule.employee_id].push(rule);
        });
    } catch (error) {
        console.error('Failed to load availability rules:', error);
        data.availabilityRules = {};
    }
}

export async function loadWeekAbsences() {
    const dates = currentWeek.dates;
    const from = dates?.[0]?.date;
    const to = dates?.[dates.length - 1]?.date;

    // The weekly target depends on absences and holidays and is therefore loaded
    // with them (hours display of the planning; area managers for their areas)
    const withTargets = hasRole(ROLE_GROUPS.SCHEDULING_ROLES);

    // Every request on its own: without the targets the absences still show
    const [absences, companyHolidays, targets] = await Promise.all([
        api.get(`absences/week/${currentWeek.year}/${currentWeek.week}`).catch((error) => {
            console.error('Failed to load the absences of this week:', error);
            return [];
        }),
        (from && to) ? api.get(`company-holidays/range?from=${from}&to=${to}`).catch(() => []) : [],
        withTargets ? api.get(`reports/week/${currentWeek.year}/${currentWeek.week}`).catch((error) => {
            console.error('Failed to load the weekly targets:', error);
            return {};
        }) : {}
    ]);
    data.weekAbsences = absences;
    data.weekCompanyHolidays = companyHolidays;
    data.weekTargets = targets;
}

export async function loadWeekLeads() {
    try {
        const result = await api.get(`assignments/leads/${currentWeek.year}/${currentWeek.week}`);

        // Leads and details of the assigned employees
        const leads = result?.leads;
        const employeeInfo = result?.employees || {};

        // Restructured for quick access: {date: {shift_id: employee_id}}
        data.scheduleLeads = {};
        (Array.isArray(leads) ? leads : []).forEach(a => {
            if (!data.scheduleLeads[a.date]) {
                data.scheduleLeads[a.date] = {};
            }
            data.scheduleLeads[a.date][a.shift_id] = a.employee_id;
        });

        // Merge the employee details of the leads into scheduleEmployees
        if (employeeInfo && typeof employeeInfo === 'object') {
            if (!data.scheduleEmployees) data.scheduleEmployees = {};
            Object.assign(data.scheduleEmployees, employeeInfo);
        }

    } catch (error) {
        console.error('Failed to load the shift leads:', error);
        data.scheduleLeads = {};
    }
}

export async function loadWeekShifts() {
    try {
        data.shifts = await api.get(`shifts/${currentWeek.year}/${currentWeek.week}`);
    } catch (error) {
        console.error('Failed to load the shifts of the week:', error);
        data.shifts = [];
    }
}

/**
 * Reloads shifts, assignments and leads of the week shown: after everything
 * that creates or deletes shifts (template, import, variants), because the
 * server removes assignments as well
 */
export async function reloadWeek() {
    await loadWeekShifts();
    await loadSchedule();
    await loadWeekLeads();
}

export async function loadSchedule() {
    try {
        const result = await api.get(`assignments/${currentWeek.year}/${currentWeek.week}`);
        data.schedule = Array.isArray(result.assignments) ? {} : result.assignments;
        // Details of the assigned employees (including inactive and anonymised ones)
        data.scheduleEmployees = result.employees || {};
        return data.schedule;
    } catch (error) {
        console.error('Failed to load the schedule:', error);
        data.schedule = {};
    }
}

/** Days of a week from the server */
async function loadDays(year, week) {
    return (await api.get(`weeks/${year}/${week}`)).dates;
}

export async function loadWeekInfo() {
    try {
        currentWeek.dates = await loadDays(currentWeek.year, currentWeek.week);
    } catch (error) {
        console.error('Failed to load the week info:', error);
    }
}

// Week switch in progress: switches run one after another, so a quick second
// click does not build on half-loaded data and an older response does not
// overwrite a newer one
let pendingSwitch = Promise.resolve();

/**
 * Switches the week shown to the week of the date and loads its data (days,
 * shifts, assignments, leads, absences). Nothing happens if it is already
 * loaded. If its days cannot be loaded, the error is passed on and the
 * previous week stays. The caller has to redraw.
 */
export function switchToWeekOf(date) {
    pendingSwitch = pendingSwitch.catch(() => {}).then(async () => {
        const { year, week } = isoWeek(date);
        if (currentWeek.year === year && currentWeek.week === week && currentWeek.dates?.length) return;
        const dates = await loadDays(year, week);
        currentWeek.year = year;
        currentWeek.week = week;
        currentWeek.dates = dates;
        await loadWeekShifts();
        await loadSchedule();
        await loadWeekAbsences();
        await loadWeekLeads();
    });
    return pendingSwitch;
}

/** Waits until a running week switch is finished */
export function awaitWeekSwitch() {
    return pendingSwitch.catch(() => {});
}
