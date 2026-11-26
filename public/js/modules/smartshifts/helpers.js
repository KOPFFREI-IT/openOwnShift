/**
 * Planner: helpers
 *
 * Assignments, absence conflicts, warnings and employee lists for the shift
 * cells of the planner
 */

import { api } from '../../core/api.js';
import { data } from '../../core/data.js';
import { showErrorAlert, showWarningConfirm } from '../../ui/dialogs.js';
import { hasAbsenceConflict, timeConflict, checkRestPeriodViolation, checkMaxDailyHours, checkMaxWeeklyHours, calculateEmployeeHours, calculateShiftHours, getWeekdayNameFromDate, isoWeekday, WEEKDAYS_SHORT, weekdayName, formatDate } from '../../core/utils.js';
import { checkAvailabilityViolationsSync } from '../../services/verfuegbarkeitsregeln.js';
import { holidayOn, getWorkOnHolidaysConfig, holidayAppliesToShift } from '../feiertage/utils.js';
import { missingQualification } from '../qualifikationen/qualifikationen.js';
import { canLead } from '../../core/rollen.js';
import { t } from '../../core/i18n.js';


// Team assignments per shift and day. Derived from data.schedule and rebuilt
// as soon as it is replaced; changes therefore always replace it
// (laden.js, assignments.js) instead of mutating it
let assignmentIndex = {};
let assignmentIndexSource = null;

function getAssignmentsForShift(shiftId, date) {
    if (assignmentIndexSource !== data.schedule) {
        assignmentIndex = {};
        Object.entries(data.schedule || {}).forEach(([employeeId, entries]) => {
            entries.forEach(entry => {
                const key = `${String(entry.shift_id)}_${entry.date}`;
                (assignmentIndex[key] ||= []).push({ ...entry, employee_id: employeeId });
            });
        });
        // Places in the order of assignment so they stay put when redrawn
        Object.values(assignmentIndex).forEach(list => list.sort((a, b) => (Number(a.id) || 0) - (Number(b.id) || 0)));
        assignmentIndexSource = data.schedule;
    }
    return assignmentIndex[`${String(shiftId)}_${date}`] || [];
}

function getLeadForShift(shiftId, date) {
    const leadId = data.scheduleLeads[date]?.[shiftId];
    return leadId ? { employee_id: leadId, shift_id: shiftId, date } : null;
}

/**
 * Conflict of an assigned employee: deactivated/anonymized or absent
 */
function conflictFor(role, employeeId, date) {
    // With "show inactive" the employee list also contains deactivated ones
    const employee = activeEmployees().find(m => m.id === employeeId);
    if (!employee) {
        // Not in the active list: deactivated or anonymized
        const info = data.scheduleEmployees?.[employeeId];
        const name = info?.name || t('ui_planning.cell_unknown_employee', { id: employeeId });
        return {
            role,
            employee_id: employeeId,
            employee_name: name,
            reason: info?.anonymized ? t('ui_planning.conflict_anonymized') : t('ui_planning.conflict_deactivated'),
            color: '#ef4444',
            is_inactive: true
        };
    }

    const absence = hasAbsenceConflict(employeeId, date);
    if (!absence) return null;
    return {
        role,
        employee_id: employeeId,
        employee_name: employee.name || t('ui_planning.unknown'),
        reason: absence.type_name || t('ui_planning.conflict_absent'),
        color: absence.type_color
    };
}

/**
 * Conflicts of a shift: assigned employees or the lead are absent or no longer active
 * @returns {Array} conflicts with employee and reason
 */
function getShiftAbsenceConflicts(shiftId, date) {
    const conflicts = getAssignmentsForShift(shiftId, date)
        .map(a => conflictFor('team', a.employee_id, date));

    const lead = getLeadForShift(shiftId, date);
    if (lead) {
        conflicts.push(conflictFor('lead', lead.employee_id, date));
    }

    return conflicts.filter(Boolean);
}

/**
 * Active employees (data.employees also contains deactivated ones with
 * "show inactive" in the Employees tab)
 */
function activeEmployees() {
    return (data.employees || []).filter(m => m.active !== false && m.active !== 0);
}

// All active employees except leads for the team dropdowns (also unqualified ones)
function getTeamEmployees() {
    return activeEmployees().filter(m => !canLead(m));
}

// All active leads, regardless of area: leads usually have no areas and can
// lead any shift
function getLeadEmployees() {
    return activeEmployees().filter(canLead);
}

/**
 * Class of a check (checkAssignment) for selection lists: blocked, only as
 * an exception, with notices or without restriction. Rank for sorting
 * (fitting ones first) and CSS class of the option, the same for team and lead.
 */
const CHECK_CLASSES = {
    ok: { rank: 0, cssClass: 'option-ok' },
    notice: { rank: 1, cssClass: 'option-info' },
    exception: { rank: 2, cssClass: 'option-blocked' },
    blocked: { rank: 3, cssClass: 'option-blocked' }
};

function checkClass(check) {
    if (check.blocked.length > 0) return CHECK_CLASSES.blocked;
    if (check.exception.length > 0) return CHECK_CLASSES.exception;
    return check.hasWarnings ? CHECK_CLASSES.notice : CHECK_CLASSES.ok;
}

/** Comparison for selection lists: by class, then by name ({ emp, info }) */
function compareByCheckClass(a, b) {
    return checkClass(a.info).rank - checkClass(b.info).rank || a.emp.name.localeCompare(b.emp.name);
}


/**
 * Checks an assignment of `person` to `shift` on `date` and returns icons
 * and warnings ordered by severity (hardest first). Classification as in the
 * backend (api/services/AssignmentCheck.php):
 * - blocked: absent, time conflict, required qualification missing
 * - exception: hard work day, holiday or availability rule; only possible
 *   explicitly as an exception (e.g. a substitute)
 * - soft: notices
 * For team members the area membership is added.
 * softCodes: code per notice in soft (same order), e.g. 'overtime'; callers
 * tell notices apart by it, never by the text.
 *
 * @returns {{icons: string, warnings: string[], blocked: string[], exception: string[], hard: string[],
 *   soft: string[], softCodes: (string|null)[], hasWarnings: boolean, isQualified: boolean, isBlocked: boolean}}
 */
function checkAssignment(person, shift, date, asLead) {
    const warnings = [];
    const icons = [];
    const lists = { blocked: [], exception: [], soft: [] };
    const softCodes = [];
    const report = (icon, text, kind = 'soft', code = null) => {
        icons.push(icon);
        warnings.push(text);
        lists[kind].push(text);
        if (kind === 'soft') softCodes.push(code);
    };

    const weekday = getWeekdayNameFromDate(date);
    const workDays = (person.work_days || []).map(Number);
    const worksThisDay = workDays.includes(isoWeekday(date));
    const workDaysStrict = person.work_days_strict === true || person.work_days_strict === 1;
    const hardWorkDayViolated = !worksThisDay && workDays.length > 0 && workDaysStrict;
    const softWorkDayViolated = !worksThisDay && workDays.length > 0 && !workDaysStrict;

    let availabilityViolations = { hard: [], soft: [] };
    try {
        if (!data.availabilityRules) {
            console.warn('Availability rules not loaded; they should be loaded at app start.');
        } else {
            availabilityViolations = checkAvailabilityViolationsSync(
                person.id,
                date,
                shift.start_time,
                shift.end_time
            );
        }
    } catch (e) {
        console.error('Availability check failed:', e);
    }

    // 1. Absence
    const absence = hasAbsenceConflict(person.id, date);
    if (absence) {
        report('⛔', t('ui_planning.check_absence', { type: absence.type_name || t('ui_planning.conflict_absent'), from: formatDate(absence.start_date), to: formatDate(absence.end_date) }), 'blocked');
    }

    // 2. Hard availability rule
    availabilityViolations.hard.forEach(msg => report('🚫', t('ui_planning.check_availability_hard', { message: msg }), 'exception'));

    // 3. Hard work day
    if (hardWorkDayViolated) {
        const workDaysText = workDays.map(day => WEEKDAYS_SHORT[day - 1] || day).join(', ');
        report('🚫', t('ui_planning.check_not_working_day', { weekday, days: workDaysText }), 'exception');
    }

    // 4. Qualification required by the shift (required = blocked, as in the backend)
    const missingQual = missingQualification(person, shift, date);
    if (missingQual) {
        report(missingQual.required ? '🚫' : '🎓',
            missingQual.required
                ? t('ui_planning.check_qualification_missing_required', { name: missingQual.name })
                : t('ui_planning.check_qualification_missing', { name: missingQual.name }),
            missingQual.required ? 'blocked' : 'soft');
    }

    // 5. Time conflict with another assignment (hard)
    const conflict = timeConflict(person.id, shift, date);
    if (conflict) {
        const area = data.areas.find(b => b.id === conflict.area_id);
        report('⏰', t('ui_planning.check_time_conflict', {
            area: area?.name || t('ui_planning.area_fallback'),
            shift: conflict.name,
            from: conflict.start_time || '',
            to: conflict.end_time || ''
        }), 'blocked');
    }

    // 5b. The same shift already in the other role (team and lead at once is not possible)
    const alreadyInTeam = (data.schedule[person.id] || [])
        .some(e => String(e.shift_id) === String(shift.id) && e.date === date);
    const alreadyLead = data.scheduleLeads?.[date]?.[String(shift.id)] === person.id;
    if (asLead ? alreadyInTeam : alreadyLead) {
        report('⛔', asLead ? t('ui_planning.check_already_in_team') : t('ui_planning.check_already_lead'), 'blocked');
    }

    // 6. Public holiday: global and personal setting (team and lead)
    // On a half holiday only for shifts in its free half (like the server check)
    const holiday = holidayOn(date);
    if (holiday && holidayAppliesToShift(holiday, shift.start_time)) {
        if (!getWorkOnHolidaysConfig()) {
            report('🎄', t('ui_planning.check_holiday_closed', { name: holiday.name }));
        }
        const worksHolidays = person.works_holidays === 1 || person.works_holidays === true;
        const holidaysStrict = person.works_holidays_strict === 1 || person.works_holidays_strict === true;
        if (!worksHolidays && holidaysStrict) {
            report('🚫', t('ui_planning.check_no_holidays', { name: holiday.name }), 'exception');
        } else if (!worksHolidays) {
            report('🎄', t('ui_planning.check_prefers_no_holidays', { name: holiday.name }));
        }
    }

    let isQualified = true;
    if (!asLead) {
        // Membership in the shift's area
        isQualified = (person.area_ids || []).includes(shift.area_id);
        if (!isQualified) {
            const area = data.areas.find(b => b.id === shift.area_id);
            report('⚠️', t('ui_planning.check_not_qualified', { area: area?.name || t('ui_planning.area_fallback') }));
        }
    }

    // Overtime: do not count a shift that is already assigned twice
    const planned = calculateEmployeeHours(person.id);
    const shiftHours = (shift.net_hours ?? shift.hours) || calculateShiftHours(shift.start_time, shift.end_time);
    const totalAfterAssignment = ((alreadyInTeam || alreadyLead) ? planned - shiftHours : planned) + shiftHours;
    if (totalAfterAssignment > person.weekly_hours) {
        report('⏱️', t('ui_planning.check_overtime', { hours: (totalAfterAssignment - person.weekly_hours).toFixed(1) }), 'soft', 'overtime');
    }

    // Soft work day
    if (softWorkDayViolated) {
        report('📅', t('ui_planning.check_prefers_not_day', { weekday, days: workDays.map(weekdayName).join(', ') || t('ui_planning.check_no_days') }));
    }

    // Soft availability rule
    availabilityViolations.soft.forEach(msg => report('ℹ️', t('ui_planning.check_availability_soft', { message: msg })));

    // Rest period (11 h between shifts, German Working Hours Act §5)
    const rest = checkRestPeriodViolation(person.id, shift, date);
    if (rest) {
        const direction = rest.direction === 'previous' ? t('ui_planning.check_rest_previous_day') : t('ui_planning.check_rest_next_day');
        report('😴', t('ui_planning.check_rest_violated', {
            actual: rest.actualRestHours.toFixed(1),
            minimum: rest.minRestHours,
            shift: rest.conflictShift.name,
            direction
        }));
    }

    // Maximum daily and weekly working time (German Working Hours Act §3)
    const maxDay = checkMaxDailyHours(person.id, shift, date);
    if (maxDay) {
        report('⏱️', t('ui_planning.check_max_day', { actual: maxDay.actualHours.toFixed(1), max: maxDay.maxHours }));
    }
    const maxWeek = checkMaxWeeklyHours(person.id, shift, date);
    if (maxWeek) {
        report('📊', t('ui_planning.check_max_week', { actual: maxWeek.actualHours.toFixed(1), max: maxWeek.maxHours }));
    }

    return {
        icons: icons.join(' '),
        warnings,
        ...lists,
        softCodes,
        hard: [...lists.blocked, ...lists.exception],
        hasWarnings: warnings.length > 0,
        isQualified,
        isBlocked: lists.blocked.length > 0
    };
}

/**
 * Asks before an assignment checked by checkAssignment: blocked = message
 * and abort, exception = explicit confirmation (gets logged), notices =
 * normal question
 *
 * @returns {Promise<{exception: boolean}|null>} null = do not assign
 */
async function confirmAssignment(name, check) {
    if (check.isBlocked) {
        await showErrorAlert({ title: t('ui_planning.confirm_blocked_title', { name }), reasons: check.blocked });
        return null;
    }
    if (check.exception.length > 0) {
        const ok = await showWarningConfirm({
            title: t('ui_planning.confirm_exception_title', { name }),
            warnings: [...check.exception, ...check.soft],
            question: t('ui_planning.confirm_exception_question'),
            type: 'error'
        });
        return ok ? { exception: true } : null;
    }
    if (check.soft.length > 0) {
        const ok = await showWarningConfirm({
            title: t('ui_planning.confirm_soft_title', { name }),
            warnings: check.soft,
            question: t('ui_planning.confirm_soft_question'),
            type: 'warning'
        });
        return ok ? { exception: false } : null;
    }
    return { exception: false };
}

function getLeadWarningsForShift(lead, shift, date) {
    return checkAssignment(lead, shift, date, true);
}

function getEmployeeWarningsForShift(employee, shift, date) {
    return checkAssignment(employee, shift, date, false);
}

// Members of the weekend ('we') or night pool ('nacht') of an area with the dates of their pool assignments
async function getPoolMembersForArea(areaId, kind) {
    try {
        const poolMembers = await api.get(`areas/${areaId}/pools/${kind === 'we' ? 'weekend' : 'night'}`);
        return poolMembers.map(pm => {
            const employee = data.employees.find(m => m.id === pm.employee_id);
            if (!employee) return null;
            return {
                ...employee,
                assignment_dates: pm.assignment_dates || [] // dates of the pool assignments, newest first
            };
        }).filter(m => m !== null);
    } catch (error) {
        console.error('Failed to load the pool:', error);
        return [];
    }
}

/**
 * Updates a week shift. If existing assignments would then only be possible
 * as an exception, asks and sends again with the confirmation; blocked cases
 * (e.g. double booking) are reported.
 * @returns {Promise<boolean>} false if nothing was saved (errors are already reported)
 */
async function updateShift(shiftId, values) {
    try {
        await api.put(`shifts/${shiftId}`, values);
        return true;
    } catch (error) {
        if (error.status !== 409) throw error;
        if (error.code !== 'exception_possible') {
            await showErrorAlert({ title: t('ui_planning.shift_not_saved'), reasons: [error.message] });
            return false;
        }
        const ok = await showWarningConfirm({
            title: t('ui_planning.shift_exception_title'),
            warnings: error.details?.reasons || [],
            question: t('ui_planning.shift_exception_question'),
            type: 'error'
        });
        if (!ok) return false;
        await api.put(`shifts/${shiftId}`, { ...values, exception: true });
        return true;
    }
}

export {
    updateShift,
    checkClass,
    compareByCheckClass,
    checkAssignment,
    confirmAssignment,
    getAssignmentsForShift,
    getLeadForShift,
    getTeamEmployees,
    getLeadWarningsForShift,
    getEmployeeWarningsForShift,
    getLeadEmployees,
    getPoolMembersForArea,
    getShiftAbsenceConflicts
};
