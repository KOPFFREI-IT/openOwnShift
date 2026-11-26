/**
 * Auto planner: scoring
 *
 * Open positions of the week, candidates, scoring and the proposals. The
 * proposals are made one after another on a provisional schedule so that
 * later positions take the assignments already proposed into account.
 * No DOM access.
 */

import { data, currentWeek } from '../../../core/data.js';
import {
    calculateEmployeeHours,
    isoWeekday,
    shiftHours
} from '../../../core/utils.js';
import {
    getTeamEmployees,
    getLeadEmployees,
    getAssignmentsForShift,
    checkAssignment
} from '../../../modules/smartshifts/helpers.js';
import { getWeekTarget } from '../../hours-sidebar/berechnung.js';
import { t } from '../../../core/i18n.js';

const deepCopy = (value) => JSON.parse(JSON.stringify(value));

// Active employees without leads
export const getAvailableEmployees = getTeamEmployees;

// Active leads
export const getAvailableLeads = getLeadEmployees;

/**
 * Open positions of the week (lead and team), leads first, then by date
 * @param {Array} selectedAreaIds - area ids, empty = all
 */
export function collectOpenPositions(selectedAreaIds) {
    const positions = [];
    let areas = data.areas || [];
    if (selectedAreaIds.length > 0) {
        areas = areas.filter(b => selectedAreaIds.includes(b.id));
    }

    for (const { date } of currentWeek.dates || []) {
        const dayNumber = isoWeekday(date);

        for (const area of areas) {
            const shifts = (data.shifts || []).filter(s =>
                String(s.area_id) === String(area.id) && s.weekday === dayNumber
            );

            for (const shift of shifts) {
                if (shift.needs_lead && !data.scheduleLeads?.[date]?.[shift.id]) {
                    positions.push({ type: 'lead', shift, area, date, priority: 100 });
                }

                // Without required staff (0) there are no open team positions
                const staffed = getAssignmentsForShift(shift.id, date).length;
                const openPositions = (parseInt(shift.required_staff, 10) || 0) - staffed;
                for (let i = 0; i < openPositions; i++) {
                    positions.push({ type: 'team', shift, area, date, priority: 50, slotIndex: staffed + i });
                }
            }
        }
    }

    positions.sort((a, b) => {
        if (b.priority !== a.priority) return b.priority - a.priority;
        return a.date.localeCompare(b.date);
    });

    return positions;
}

/**
 * Week and month hours of all active employees and leads
 * @param {Object|null} monthlyData - response of reports/month
 */
export function calculateWeekStats(monthlyData) {
    const weekStats = {};

    for (const emp of [...getAvailableEmployees(), ...getAvailableLeads()]) {
        const weekActualHours = calculateEmployeeHours(emp.id) || 0;
        // Weekly target minus public holidays and absences
        const weekTargetHours = getWeekTarget(emp).target;

        let shiftCount = (data.schedule[emp.id] || []).length;
        if (emp.can_lead && data.scheduleLeads) {
            Object.values(data.scheduleLeads).forEach(leadsOfDay => {
                shiftCount += Object.values(leadsOfDay).filter(leadId => String(leadId) === String(emp.id)).length;
            });
        }

        const monthly = monthlyData?.employees?.find(m => String(m.id) === String(emp.id));

        weekStats[emp.id] = {
            employee: emp,
            targetHours: weekTargetHours,
            actualHours: weekActualHours,
            utilization: weekTargetHours > 0 ? Math.round((weekActualHours / weekTargetHours) * 100) : 0,
            shiftCount,
            monthActualHours: monthly ? parseFloat(monthly.actual_hours) || 0 : 0,
            monthTargetHours: monthly ? parseFloat(monthly.target_hours) || 0 : 0,
            monthUtilization: monthly ? parseFloat(monthly.utilization_percent) || 0 : 0
        };
    }

    return weekStats;
}

function belongsToArea(emp, areaId) {
    return (emp.area_ids || []).includes(String(areaId));
}

/**
 * Candidates of a position: for the team the employees of the area, for the
 * lead all leads (they usually have no area, as in the planner)
 */
function candidatesFor(position) {
    return position.type === 'lead'
        ? getAvailableLeads()
        : getAvailableEmployees().filter(emp => belongsToArea(emp, position.area.id));
}

/**
 * Checks against the provisional schedule of this run: time conflicts, rest
 * period, daily and weekly working time and overtime thus also see the
 * previous proposals (the checks read data.schedule)
 */
function withProvisionalSchedule(tempSchedule, tempLeads, check) {
    const { schedule, scheduleLeads } = data;
    data.schedule = tempSchedule;
    data.scheduleLeads = tempLeads;
    try {
        return check();
    } finally {
        data.schedule = schedule;
        data.scheduleLeads = scheduleLeads;
    }
}

/**
 * Enters a proposed assignment into the provisional schedule
 */
function addToTempSchedule(tempSchedule, tempLeads, emp, position) {
    if (position.type === 'lead') {
        if (!tempLeads[position.date]) tempLeads[position.date] = {};
        tempLeads[position.date][position.shift.id] = emp.id;
    } else {
        if (!tempSchedule[emp.id]) tempSchedule[emp.id] = [];
        tempSchedule[emp.id].push({ shift_id: position.shift.id, date: position.date });
    }
}

const blocked = (reasons) => ({ score: -1, blocked: true, warnings: reasons, blockingReasons: reasons });

/**
 * Is the person already planned on that day in this shift or another
 * variant of its group, in the team or as lead, saved or proposed in this run?
 */
function alreadyPlanned(emp, position, tempSchedule, tempLeads) {
    const { shift, date } = position;
    const sameShift = (shiftId) => String(shiftId) === String(shift.id) || (!!shift.group_id &&
        (data.shifts || []).some(s => String(s.id) === String(shiftId) && s.group_id === shift.group_id));

    const inTeam = (tempSchedule[emp.id] || []).some(e => e.date === date && sameShift(e.shift_id));
    const asLead = Object.entries(tempLeads[date] || {})
        .some(([shiftId, leadId]) => String(leadId) === String(emp.id) && sameShift(shiftId));
    return inTeam || asLead;
}

/**
 * Score of a candidate for a position on the provisional schedule
 * @param {Object} options - { balanceHours, allowSoftConflicts, maxUtilization }
 */
function scoreCandidate(emp, position, tempStats, tempSchedule, tempLeads, options) {
    if (alreadyPlanned(emp, position, tempSchedule, tempLeads)) {
        return blocked([t('ui_planning.aa_already_assigned')]);
    }

    // The same rules as in the planner and the backend; the automatic
    // assignment makes no exceptions
    const check = withProvisionalSchedule(tempSchedule, tempLeads,
        () => checkAssignment(emp, position.shift, position.date, position.type === 'lead'));
    if (check.hard.length > 0) {
        return blocked(check.hard);
    }
    // Soft reasons are warnings with a deduction; without the option they block
    if (!options.allowSoftConflicts && check.soft.length > 0) {
        return blocked(check.soft);
    }
    const warnings = [...check.soft];
    let score = 100 - warnings.length * 15;

    // The weekly utilization must not exceed maxUtilization
    const stats = tempStats[emp.id];
    if (stats && stats.targetHours > 0) {
        const newUtilization = ((stats.actualHours + shiftHours(position.shift)) / stats.targetHours) * 100;
        const maxAllowed = options.maxUtilization || 100;
        if (newUtilization > maxAllowed) {
            return {
                ...blocked([t('ui_planning.aa_would_reach_max', { percent: newUtilization.toFixed(0), max: maxAllowed })]),
                blockingReasons: [t('ui_planning.aa_would_reach_week', { percent: newUtilization.toFixed(0) })]
            };
        }
    }

    // Hours balance: month hours (up to 50 points) before week hours (up to 20 points)
    if (options.balanceHours && stats) {
        if (stats.monthTargetHours > 0) {
            score += Math.min(50, Math.max(-30, (100 - stats.monthUtilization) * 0.6));
        }
        score += Math.min(20, Math.max(-10, (100 - stats.utilization) * 0.3));
    }

    // Already planned this week: small bonus for continuity
    if (stats && stats.shiftCount > 0) {
        score += 5;
    }

    return { score: Math.max(0, score), blocked: false, warnings, blockingReasons: [] };
}

/**
 * Adds an assignment to the provisional hours
 */
function updateTempStats(tempStats, emp, position) {
    const stats = tempStats[emp.id];
    if (!stats) return;

    const hours = shiftHours(position.shift);
    stats.actualHours += hours;
    stats.shiftCount += 1;
    stats.utilization = stats.targetHours > 0 ? Math.round((stats.actualHours / stats.targetHours) * 100) : 0;
    stats.monthActualHours += hours;
    stats.monthUtilization = stats.monthTargetHours > 0 ? Math.round((stats.monthActualHours / stats.monthTargetHours) * 100) : 0;
}

/**
 * Makes the best proposal for every open position; successful ones first,
 * then by date
 */
export function generateProposals(positions, weekStats, options) {
    const proposals = [];
    const tempStats = deepCopy(weekStats);
    const tempSchedule = deepCopy(data.schedule || {});
    const tempLeads = deepCopy(data.scheduleLeads || {});

    for (const position of positions) {
        const scored = candidatesFor(position)
            .map(emp => ({ employee: emp, ...scoreCandidate(emp, position, tempStats, tempSchedule, tempLeads, options) }))
            .sort((a, b) => {
                if (a.blocked && !b.blocked) return 1;
                if (!a.blocked && b.blocked) return -1;
                return b.score - a.score;
            });

        const best = scored.find(s => !s.blocked);
        proposals.push({
            position,
            candidate: best?.employee || null,
            // Hours before this proposal, including the previous proposals
            statsBefore: best ? deepCopy(tempStats[best.employee.id] || null) : null,
            score: best?.score || 0,
            warnings: best?.warnings || [],
            blocked: !best,
            blockReason: !best
                ? (scored.length > 0 ? t('ui_planning.aa_all_conflicts') : t('ui_planning.aa_no_qualified'))
                : null,
            accepted: !!best
        });

        // Keep the proposal so the next positions take it into account
        if (best) {
            updateTempStats(tempStats, best.employee, position);
            addToTempSchedule(tempSchedule, tempLeads, best.employee, position);
        }
    }

    proposals.sort((a, b) => {
        if (a.candidate && !b.candidate) return -1;
        if (!a.candidate && b.candidate) return 1;
        return a.position.date.localeCompare(b.position.date);
    });

    return proposals;
}

/**
 * Forecast after taking over the accepted proposals, grouped by utilization
 * (month, otherwise week): below 90 %, 90–110 %, above 110 %
 */
export function hoursForecast(weekStats, proposals) {
    const projectedStats = deepCopy(weekStats);
    proposals.forEach(proposal => {
        if (proposal.accepted && proposal.candidate) {
            updateTempStats(projectedStats, proposal.candidate, proposal.position);
        }
    });

    const categories = { underplanned: [], ok: [], overplanned: [] };
    Object.values(projectedStats).forEach(stats => {
        const utilization = stats.monthTargetHours > 0 ? stats.monthUtilization : stats.utilization;
        if (utilization < 90) categories.underplanned.push(stats);
        else if (utilization > 110) categories.overplanned.push(stats);
        else categories.ok.push(stats);
    });

    categories.underplanned.sort((a, b) => (a.monthUtilization || a.utilization) - (b.monthUtilization || b.utilization));
    categories.overplanned.sort((a, b) => (b.monthUtilization || b.utilization) - (a.monthUtilization || a.utilization));
    return categories;
}
