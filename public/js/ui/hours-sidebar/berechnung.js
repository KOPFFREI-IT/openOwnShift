/**
 * Hours sidebar: calculation
 *
 * Weekly target, utilization, shifts and conflicts per employee plus the
 * level of the monthly utilization. No DOM access.
 */

import { data, currentWeek } from '../../core/data.js';
import { canLead } from '../../core/rollen.js';
import {
    calculateEmployeeHours,
    hasAbsenceConflict,
    isAbsenceEffective,
    assignmentsOf,
    timeConflict,
    checkRestPeriodViolation,
    checkMaxDailyHours,
    checkMaxWeeklyHours,
    MONTH_NAMES
} from '../../core/utils.js';
import { t } from '../../core/i18n.js';

/**
 * Weekly target of an employee from the server (GET /reports/week, ReportService):
 * contract hours minus absences and public holidays on their work days.
 * Loaded together with the week's absences (loadWeekAbsences).
 */
export function getWeekTarget(employee) {
    return data.weekTargets?.[employee.id] ?? {
        contract_hours: employee.weekly_hours || 0,
        absence_hours: 0,
        absence_days: 0,
        holiday_hours: 0,
        holiday_days: 0,
        target: employee.weekly_hours || 0
    };
}

export function daysText(days) {
    const number = Number.isInteger(days) ? days : days.toFixed(1);
    return days === 1 ? t('ui_employees.sidebar_day_one') : t('ui_employees.sidebar_days', { count: number });
}

/**
 * Compact hours with a dot (27.75 → "27.75h", 7.5 → "7.5h", 8 → "8h")
 */
export function formatHoursCompact(hours) {
    if (hours % 1 === 0) return `${hours}h`;
    if (hours % 0.5 === 0) return `${hours.toFixed(1)}h`;
    return `${hours.toFixed(2)}h`;
}

/**
 * Weekly utilization in percent (planned / weekly target). Without a target
 * (e.g. 0 contract hours or absent the whole week) any planned hours are
 * infinitely too many (Infinity), without planned hours it fits (100).
 */
export function calculateUtilization(employeeId) {
    const employee = data.employees.find(m => m.id === employeeId);
    if (!employee) return 0;

    const planned = calculateEmployeeHours(employeeId);
    const targetHours = getWeekTarget(employee).target;

    if (targetHours <= 0) return planned > 0 ? Infinity : 100;
    return (planned / targetHours) * 100;
}

/** Utilization as text, e.g. "85%"; a dash without target */
export function utilizationText(utilization) {
    return Number.isFinite(utilization) ? `${utilization.toFixed(0)}%` : '–';
}

export function getUtilizationClass(utilization) {
    if (utilization < 90) return 'utilization-low';
    if (utilization <= 100) return 'utilization-normal';
    if (utilization <= 110) return 'utilization-over';
    return 'utilization-critical';
}

function isInWeek(date) {
    return date >= currentWeek.dates[0].date && date <= currentWeek.dates[6].date;
}

/**
 * Assigned shifts (team and lead) of an employee in the current week; with
 * an area filter only in these areas
 */
function countAssignedShifts(employeeId, areaIds) {
    return assignmentsOf(employeeId)
        .filter(e => isInWeek(e.date) && (!areaIds || areaIds.includes(e.shift.area_id)))
        .reduce((count, e) => count + (e.team ? 1 : 0) + (e.lead ? 1 : 0), 0);
}

/**
 * Conflicts and hints of an employee in the week
 * @returns {{infos: Array<{icon: string, tooltip: string}>, isCritical: boolean}}
 */
function getEmployeeWeekConflicts(employeeId) {
    const infos = [];
    let isCritical = false;
    const assignments = assignmentsOf(employeeId);

    // Effective absences of the week only
    const absences = data.weekAbsences?.filter(a => a.employee_id === employeeId && isAbsenceEffective(a)) || [];
    if (absences.length > 0) {
        const shiftDuringAbsence = assignments.some(entry =>
            absences.some(abs => entry.date >= abs.start_date && entry.date <= abs.end_date)
        );
        if (shiftDuringAbsence) {
            infos.push({ icon: '⛔', tooltip: t('ui_employees.sidebar_conflict_absence') });
            isCritical = true;
        } else {
            infos.push({ icon: '📅', tooltip: t('ui_employees.sidebar_info_absence') });
        }
    }

    // Overlapping shifts are always critical (physically impossible)
    if (assignments.some(e => timeConflict(employeeId, e.shift, e.date))) {
        infos.push({ icon: '⏰', tooltip: t('ui_employees.sidebar_conflict_overlap') });
        isCritical = true;
    }

    // Rest period (ArbZG §5)
    const rest = assignments.map(e => checkRestPeriodViolation(employeeId, e.shift, e.date)).find(Boolean);
    if (rest) {
        infos.push({ icon: '😴', tooltip: t('ui_employees.sidebar_conflict_rest', { hours: rest.minRestHours }) });
        isCritical = true;
    }

    // Max. daily working time (ArbZG §3): only a warning, the law allows exceptions
    if (assignments.some(e => checkMaxDailyHours(employeeId, e.shift, e.date))) {
        infos.push({ icon: '⏱️', tooltip: t('ui_employees.sidebar_warning_max_day') });
    }

    // Max. weekly working time (ArbZG §3): only a warning
    const maxWeek = checkMaxWeeklyHours(employeeId);
    if (maxWeek) {
        infos.push({ icon: '📊', tooltip: t('ui_employees.sidebar_warning_max_week', { hours: maxWeek.actualHours.toFixed(1), max: maxWeek.maxHours }) });
    }

    return { infos, isCritical };
}

const SORTS = {
    'utilization-desc': (a, b) => b.utilization - a.utilization,
    'utilization-asc': (a, b) => a.utilization - b.utilization,
    'name-asc': (a, b) => a.employee.name.localeCompare(b.employee.name),
    'name-desc': (a, b) => b.employee.name.localeCompare(a.employee.name),
    'hours-desc': (a, b) => b.planned - a.planned,
    'hours-asc': (a, b) => a.planned - b.planned,
    'shifts-desc': (a, b) => b.shiftCount - a.shiftCount,
    'shifts-asc': (a, b) => a.shiftCount - b.shiftCount
};

/**
 * Figures of the active employees (or leads), filtered and sorted
 * @param {Object} options - { leadsOnly, areaIds, search, sortBy, hideAbsent, hideFullyUtilized }
 */
export function employeeStatistics(employeeList, options) {
    const { leadsOnly, areaIds, search, sortBy, hideAbsent, hideFullyUtilized } = options;
    const hasAreaFilter = areaIds && areaIds.length > 0;

    let filtered = employeeList.filter(ma => ma.active && canLead(ma) === leadsOnly);
    if (hasAreaFilter) {
        filtered = filtered.filter(ma => Array.isArray(ma.area_ids) && ma.area_ids.some(b => areaIds.includes(b)));
    }
    if (search) {
        const query = search.toLowerCase();
        filtered = filtered.filter(ma => ma.name.toLowerCase().includes(query));
    }

    let result = filtered.map(ma => {
        const utilization = calculateUtilization(ma.id);
        const conflictData = getEmployeeWeekConflicts(ma.id);

        // Only critical conflicts color the card red, hints do not
        let utilizationClass = getUtilizationClass(utilization);
        let isAbsentWholeWeek = false;
        if (conflictData.isCritical) {
            utilizationClass = 'utilization-critical';
        } else {
            const target = getWeekTarget(ma);
            isAbsentWholeWeek = target.absence_hours > 0 && target.target < 0.01;
            if (isAbsentWholeWeek) {
                utilizationClass = 'utilization-absent';
            }
        }

        return {
            employee: ma,
            planned: calculateEmployeeHours(ma.id),
            utilization,
            shiftCount: countAssignedShifts(ma.id, hasAreaFilter ? areaIds : null),
            conflicts: conflictData.infos,
            utilizationClass,
            isAbsentWholeWeek
        };
    });

    if (hideAbsent) {
        result = result.filter(s => !s.isAbsentWholeWeek);
    }
    if (hideFullyUtilized) {
        result = result.filter(s => s.utilization < 100);
    }

    // Employees absent the whole week always last, then by the chosen order
    const sort = SORTS[sortBy] || SORTS['utilization-desc'];
    result.sort((a, b) => {
        if (a.isAbsentWholeWeek !== b.isAbsentWholeWeek) {
            return a.isAbsentWholeWeek ? 1 : -1;
        }
        return sort(a, b);
    });

    return result;
}

/**
 * Assignments (team and lead) of an employee in the current week with their
 * conflicts, sorted by date and start
 */
export function weekShiftsWithConflicts(employeeId) {
    const shifts = assignmentsOf(employeeId)
        .filter(e => isInWeek(e.date))
        .flatMap(({ date, shift, team, lead }) => [
            ...(team ? [{ date, shift, role: 'Team' }] : []),
            ...(lead ? [{ date, shift, role: 'Lead' }] : [])
        ]);

    shifts.sort((a, b) => {
        const dateCompare = a.date.localeCompare(b.date);
        if (dateCompare !== 0) return dateCompare;
        return (a.shift.start_time || '').localeCompare(b.shift.start_time || '');
    });

    return shifts.map(entry => ({
        ...entry,
        hours: (entry.shift.net_hours ?? entry.shift.hours) || 0,
        conflicts: shiftConflicts(employeeId, entry.shift, entry.date)
    }));
}

/**
 * Conflicts of a single assignment as readable messages
 */
function shiftConflicts(employeeId, shift, date) {
    const conflicts = [];

    const absence = hasAbsenceConflict(employeeId, date);
    if (absence) {
        conflicts.push({ icon: '🏖️', message: t('ui_employees.sidebar_absent', { type: absence.type_name || t('ui_employees.sidebar_absence') }) });
    }

    if (timeConflict(employeeId, shift, date)) {
        conflicts.push({ icon: '⏰', message: t('ui_employees.sidebar_overlap') });
    }

    const rest = checkRestPeriodViolation(employeeId, shift, date);
    if (rest) {
        conflicts.push({
            icon: '😴',
            message: t(rest.direction === 'previous' ? 'ui_employees.sidebar_rest_previous' : 'ui_employees.sidebar_rest_next', { actual: rest.actualRestHours.toFixed(1), target: rest.minRestHours })
        });
    }

    const maxDay = checkMaxDailyHours(employeeId, shift, date);
    if (maxDay) {
        conflicts.push({
            icon: '⚠️',
            message: t('ui_employees.sidebar_max_day', { hours: maxDay.actualHours.toFixed(1), max: maxDay.maxHours })
        });
    }

    return conflicts;
}

// ============================================
// MONTHLY UTILIZATION
// ============================================

export function getMonthlyIcon(utilization) {
    if (utilization < 85) return '⬇️'; // too little
    if (utilization > 115) return '⬆️'; // too much
    if (utilization > 105) return '⚠️'; // slightly above
    if (utilization < 95) return '📊'; // slightly below
    return '✓'; // 95-105 %
}

export function getMonthlyColor(utilization) {
    if (utilization >= 95 && utilization <= 105) return '#16a34a';
    if (utilization >= 85 && utilization <= 115) return '#f59e0b';
    return '#dc2626';
}

export function getMonthlyUtilizationClass(utilization) {
    if (utilization >= 95 && utilization <= 105) return 'monthly-ok';
    if (utilization >= 85 && utilization < 95) return 'monthly-low';
    if (utilization > 105 && utilization <= 115) return 'monthly-high';
    if (utilization < 85) return 'monthly-critical-low';
    return 'monthly-critical-high';
}

export function getMonthName(month) {
    return MONTH_NAMES[(month || 1) - 1] || t('ui_employees.sidebar_unknown_month');
}
