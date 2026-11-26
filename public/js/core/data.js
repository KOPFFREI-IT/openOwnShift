/**
 * Core: shared data structures of the planning application
 */

// All loaded data
export let data = {
    areas: [],
    employees: [],
    schedule: {},
    scheduleEmployees: {}, // employees referenced by assignments: {id: {name, active}}, including inactive and anonymised ones
    qualifications: [], // master data; per employee in employees[].qualifications
    absence_types: [],
    absences: [],
    weekAbsences: [], // absences of the week shown in the schedule
    weekCompanyHolidays: [], // company holidays of the week shown
    weekTargets: {}, // weekly target per employee from the server: {id: {contract_hours, absence_hours, holiday_hours, target, ...}}
    scheduleLeads: {}, // shift leads per shift: {date: {shift_id: employee_id}}
    shifts: [], // shifts of the week
    availabilityRules: {}, // cache: {employee_id: [rules]}
    specialShiftConfig: null // detection of weekend and night shifts
};

// Working time rules (German working hours act) for the checks in utils.js; values from the settings
export const workingTimeRules = {
    breaks_check: true,
    break_after_6h: 30,
    break_after_9h: 45,
    rest_period_check: true,
    rest_period_hours: 11,
    max_daily_hours_check: true,
    max_daily_hours: 10,
    max_weekly_hours_check: true,
    max_weekly_hours: 48
};

// Week shown in the schedule
export let currentWeek = {
    year: 2024,
    week: 1,
    dates: []
};

// Month shown in the reports
export let currentMonth = {
    month: new Date().getMonth() + 1, // 1-12
    year: new Date().getFullYear()
};
