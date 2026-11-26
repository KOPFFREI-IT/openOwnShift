/**
 * Employee selection: list of employees
 *
 * Availability of each employee for the shift by the same rules as the
 * planner and the backend (checkAssignment), and assigning or removing by
 * click, with notices after a question
 */

import { data } from '../../../core/data.js';
import { bindOnce, calculateEmployeeHours, escapeAttr, escapeHtml } from '../../../core/utils.js';
import { confirmAssignment, getEmployeeWarningsForShift } from '../../../modules/smartshifts/helpers.js';
import { addTeamAssignment, reportAssignmentError, removeTeamAssignment } from '../../../modules/smartshifts/assignments.js';
import { updateAllShiftCellsForWeek } from '../../../modules/smartshifts/cells.js';
import { renderHoursSidebar } from '../../hours-sidebar.js';
import { t, tHtml } from '../../../core/i18n.js';
import { redrawKeepingFocus } from '../../tastatur.js';

// Shown entries by employee id and the shift they belong to
let entries = new Map();
let current = { shift: null, date: null };

function isAssignedToShift(employeeId, shiftId, date) {
    return (data.schedule[employeeId] || []).some(
        e => String(e.shift_id) === String(shiftId) && e.date === date
    );
}

/**
 * Team employees for a shift. Blocked ones (absent, time conflict, required
 * qualification) are missing unless they are already assigned and are to be
 * removed; hard rules with a possible exception are shown with a mark.
 * Sorted: assigned, without notices, with notices; then by free hours.
 */
function getAvailableEmployees(shift, date) {
    return data.employees
        .filter(emp => !emp.can_lead && emp.active !== false)
        .map(emp => {
            const check = getEmployeeWarningsForShift(emp, shift, date);
            const plannedHours = calculateEmployeeHours(emp.id);
            return {
                employee: emp,
                check,
                isAssigned: isAssignedToShift(emp.id, shift.id, date),
                plannedHours,
                freeHours: emp.weekly_hours - plannedHours,
                available: check.warnings.length === 0 && check.isQualified
            };
        })
        .filter(entry => entry.isAssigned || !entry.check.isBlocked)
        .sort((a, b) => {
            if (a.isAssigned !== b.isAssigned) return a.isAssigned ? -1 : 1;
            if (a.available !== b.available) return a.available ? -1 : 1;
            // Whoever needs more hours comes first
            return a.freeHours - b.freeHours;
        });
}

/**
 * Status line of an entry: the most important reason or "available"
 * @returns {[string, string]} text and color class
 */
function statusOf(entry) {
    const { check } = entry;
    if (entry.isAssigned) return [t('ui_planning.ma_status_assigned'), 'ma-status-frei'];
    if (check.exception.length > 0) return [t('ui_planning.ma_status_exception', { reason: check.exception[0] }), 'ma-status-ausnahme'];
    if (check.soft.length > 0) return [t('ui_planning.ma_status_hint', { reason: check.soft[0] }), check.isQualified ? 'ma-status-hinweis' : 'ma-status-ausnahme'];
    return [t('ui_planning.ma_status_available'), 'ma-status-frei'];
}

/** Reasons of an assignment; the first one is in the status line */
const reasonsOf = (entry) => [...entry.check.exception, ...entry.check.soft];

function entryHtml(entry) {
    // All are clickable; those with notices are greyed out
    let state = '';
    if (entry.isAssigned) state = ' ist-zugewiesen';
    else if (!entry.available) state = ' ist-gesperrt';

    const [statusText, statusClass] = statusOf(entry);
    const more = entry.isAssigned ? reasonsOf(entry) : reasonsOf(entry).slice(1);

    return `
        <div class="ma-karte ma-auswahl-eintrag${state}" data-employee-id="${escapeAttr(entry.employee.id)}" role="button" tabindex="0">
            <div class="ma-karte-kopf">
                <strong class="ma-karte-name">${escapeHtml(entry.employee.name)}</strong>
                <span class="ma-karte-status ${statusClass}">${escapeHtml(statusText)}</span>
            </div>
            <div class="ma-karte-stunden">
                ${tHtml('ui_planning.ma_hours_planned', { planned: entry.plannedHours.toFixed(1), weekly: entry.employee.weekly_hours })}
                ${entry.freeHours >= 0 ? tHtml('ui_planning.ma_hours_free', { hours: entry.freeHours.toFixed(1) }) : tHtml('ui_planning.ma_hours_overtime', { hours: Math.abs(entry.freeHours).toFixed(1) })}
            </div>
            ${more.length > 0 ? `<div class="ma-karte-gruende">${more.map(escapeHtml).join('<br>')}</div>` : ''}
        </div>
    `;
}

/**
 * Draws the list for a shift on a date
 */
export async function renderEmployeeList(shift, date) {
    const container = document.getElementById('mitarbeiter-liste');
    bindList(container);
    current = { shift, date };

    const list = getAvailableEmployees(shift, date);
    if (list.length === 0) {
        entries = new Map();
        container.innerHTML = '<p class="u-text-center u-muted">' + tHtml('ui_planning.ma_none_available') + '</p>';
        return;
    }

    entries = new Map(list.map(entry => [entry.employee.id, entry]));
    // After toggling by keyboard the focus stays on the same entry
    redrawKeepingFocus(container, 'data-employee-id', () => {
        container.innerHTML = list.map(entryHtml).join('');
    });
}

/**
 * Assigns or removes (single request) and updates the planner and the
 * sidebar; if the server rejects, the previous state stays
 */
async function toggleAssignment(employeeId, shiftId, date, exception = false) {
    try {
        if (isAssignedToShift(employeeId, shiftId, date)) {
            await removeTeamAssignment(employeeId, shiftId, date);
        } else {
            await addTeamAssignment(employeeId, shiftId, date, exception);
        }
    } catch (error) {
        console.error('Assignment failed:', error);
        await reportAssignmentError(error);
    }
    updateAllShiftCellsForWeek();
    renderHoursSidebar();
}

async function onEntryClick(entry) {
    const { shift, date } = current;

    // A new assignment with notices or as an exception only after confirmation; removing without asking
    let exception = false;
    if (!entry.isAssigned) {
        const answer = await confirmAssignment(entry.employee.name, entry.check);
        if (!answer) return;
        exception = answer.exception;
    }

    await toggleAssignment(entry.employee.id, shift.id, date, exception);
    await renderEmployeeList(shift, date);
}

function bindList(container) {
    if (!bindOnce(container)) return;

    // Hover highlight (not for those already assigned): CSS (.ma-karte:hover)
    container.addEventListener('click', (e) => {
        const element = e.target.closest('.ma-auswahl-eintrag');
        const entry = element && entries.get(element.dataset.employeeId);
        if (entry) onEntryClick(entry);
    });
}
