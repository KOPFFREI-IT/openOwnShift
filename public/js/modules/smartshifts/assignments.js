/**
 * Planner: assignments
 *
 * Team and lead assignments, deleting shifts and groups, and adding time
 * variants
 */

import { api } from '../../core/api.js';
import { data, currentWeek } from '../../core/data.js';
import { smartShiftsState } from '../../core/state.js';
import { getWeekdayName, parseLocalDate, weekdayName } from '../../core/utils.js';
import { showAlert, showConfirm } from '../../ui/dialogs.js';
import {
    confirmAssignment,
    getEmployeeWarningsForShift,
    getLeadWarningsForShift,
    getAssignmentsForShift,
    getLeadForShift
} from './helpers.js';
import { updateAllShiftCellsForWeek } from './cells.js';
import { renderSmartShifts } from './rendering.js';
import { showVariantModal } from './varianten.js';
import { renderHoursSidebar } from '../../ui/hours-sidebar.js';
import { openGroupEditModal } from '../../ui/modals/group-modal.js';
import { openEmployeeSelectionModal } from '../../ui/modals/mitarbeiter-auswahl.js';
import { loadWeekShifts, loadSchedule } from '../../core/laden.js';
import { t } from '../../core/i18n.js';

function findShift(shiftId) {
    return data.shifts.find(s => String(s.id) === String(shiftId));
}

function weekdayOf(date) {
    return getWeekdayName(parseLocalDate(date));
}

async function deleteShiftFromSmartShifts(shiftId, shiftName, weekday) {
    const confirmed = await showConfirm(
        t('ui_planning.as_delete_shift_confirm', { name: shiftName, weekday })
    );
    if (!confirmed) return;

    try {
        await api.delete(`shifts/${shiftId}`);
        await loadWeekShifts();
        await loadSchedule();
        await renderSmartShifts();
        await showAlert(t('ui_planning.as_shift_deleted'));
    } catch (error) {
        console.error('Failed to delete the shift:', error);
        if (!error.alreadyShown) await showAlert(t('ui_planning.as_shift_delete_error'));
    }
}

// ============================================
// SHIFT GROUPS
// ============================================

/**
 * Variants of a group, from the group index of the last render or directly
 * from the week shifts
 */
function findGroup(groupId) {
    const fromIndex = (smartShiftsState.groupIndex || {})[groupId];
    if (fromIndex && fromIndex.length > 0) return fromIndex;
    return (data.shifts || [])
        .filter(s => s.group_id === groupId)
        .sort((a, b) => (b.needs_lead || 0) - (a.needs_lead || 0) || (a.start_time || '').localeCompare(b.start_time || ''));
}

async function deleteGroupFromSmartShifts(groupId, groupName) {
    const group = (smartShiftsState.groupIndex || {})[groupId];

    if (!group || group.length === 0) {
        await showAlert(t('ui_planning.as_group_not_found'));
        return;
    }

    if (group.length === 1) {
        await deleteShiftFromSmartShifts(group[0].id, groupName, weekdayName(group[0].weekday));
        return;
    }

    const confirmed = await showConfirm(
        t('ui_planning.as_delete_group_confirm', { name: groupName, count: group.length })
    );
    if (!confirmed) return;

    try {
        await api.delete(`shifts/${group[0].id}`, { delete_group: true });
        await loadWeekShifts();
        await loadSchedule();
        await renderSmartShifts();
        await showAlert(t('ui_planning.as_group_deleted'));
    } catch (error) {
        console.error('Failed to delete the group:', error);
        if (!error.alreadyShown) await showAlert(t('ui_planning.as_group_delete_error'));
    }
}

function addVariantToGroup(groupId) {
    const group = findGroup(groupId);
    if (group.length === 0) return;
    showVariantModal(group[0]);
}

async function addVariantToShift(shiftId) {
    const shift = findShift(shiftId);
    if (!shift) {
        await showAlert(t('ui_planning.as_shift_not_found'));
        return;
    }
    showVariantModal(shift);
}

async function openGroupModal(groupId, date) {
    const group = findGroup(groupId);
    if (group.length === 0) {
        console.error('[openGroupModal] Group not found:', groupId, 'Index keys:', Object.keys(smartShiftsState.groupIndex || {}));
        await showAlert(t('ui_planning.as_group_not_found'));
        return;
    }
    openGroupEditModal(group, date);
}

// Opens the employee selection for a shift
async function openEmployeeModalSmart(shiftId, date) {
    const shift = findShift(shiftId);
    if (!shift) {
        await showAlert(t('ui_planning.as_shift_not_found'));
        console.error('Shift not found:', shiftId, 'Available:', data.shifts.map(s => s.id));
        return;
    }
    openEmployeeSelectionModal(shift, date, weekdayOf(date));
}

// ============================================
// LEAD
// ============================================

async function removeLead(shiftId, date, leadId) {
    await api.delete('assignments/lead', {
        year: currentWeek.year,
        week: currentWeek.week,
        shift_id: shiftId,
        date: date,
        employee_id: leadId
    });
}

/**
 * Sets the lead of a shift; an empty value removes it
 */
async function assignLeadToShiftSmart(shiftId, date, leadId) {
    const assignedLeadId = data.scheduleLeads[date]?.[shiftId];

    if (!leadId) {
        if (!assignedLeadId) return;
        try {
            await removeLead(shiftId, date, assignedLeadId);
            delete data.scheduleLeads[date][shiftId];
            // Re-evaluate all shifts of the week (conflicts)
            updateAllShiftCellsForWeek();
            renderHoursSidebar();
        } catch (error) {
            console.error('Error removing lead:', error);
            if (!error.alreadyShown) await showAlert(t('ui_planning.as_lead_remove_error'));
        }
        return;
    }

    // Ask by the same rules as the backend (blocked, exception, notice)
    const shift = findShift(shiftId);
    const lead = data.employees.find(m => m.id === leadId);
    let exception = false;
    if (shift && lead) {
        const answer = await confirmAssignment(lead.name || t('ui_planning.unknown'), getLeadWarningsForShift(lead, shift, date));
        if (!answer) {
            const select = findCell(shiftId, date)?.querySelector('select.lead-select');
            if (select) select.value = assignedLeadId || '';
            return;
        }
        exception = answer.exception;
    }

    try {
        // The server only replaces an existing lead once the new one is allowed
        await api.post('assignments/lead', {
            year: currentWeek.year,
            week: currentWeek.week,
            shift_id: shiftId,
            date: date,
            employee_id: leadId,
            exception
        });

        if (!data.scheduleLeads[date]) {
            data.scheduleLeads[date] = {};
        }
        data.scheduleLeads[date][shiftId] = leadId;

        updateAllShiftCellsForWeek();
        renderHoursSidebar();
    } catch (error) {
        console.error('Error assigning lead:', error);
        if (!error.alreadyShown) await showAlert(error.status === 409 ? error.message : t('ui_planning.as_lead_assign_error'));
        const select = findCell(shiftId, date)?.querySelector('select.lead-select');
        if (select) select.value = assignedLeadId || '';
    }
}

// ============================================
// TEAM
// ============================================

/**
 * Cell (single shift or variant) of a shift on a date
 */
function findCell(shiftId, date) {
    return document.querySelector(`.shift-cell[data-schicht-id="${shiftId}"][data-date="${date}"], .group-variant-cell[data-schicht-id="${shiftId}"][data-date="${date}"]`);
}

function resetDropdownToPrevious(shiftId, date, slotIndex) {
    const previousValue = getAssignmentsForShift(shiftId, date)[slotIndex]?.employee_id || '';
    const select = findCell(shiftId, date)?.querySelector(`select.team-select[data-slot="${slotIndex}"]`);
    if (select) select.value = previousValue;
}

/**
 * Fills a slot of a shift anew; an empty value clears the slot
 */
async function assignEmployeeToShiftSmart(shiftId, date, slotIndex, employeeId) {
    const previous = getAssignmentsForShift(shiftId, date)[slotIndex]?.employee_id || null;
    if ((employeeId || null) === previous) return;
    try {
        if (!employeeId) {
            await removeTeamAssignment(previous, shiftId, date);
        } else {
            const shift = findShift(shiftId);
            const employee = data.employees.find(m => m.id === employeeId);
            const answer = shift && employee
                ? await confirmAssignment(employee.name || t('ui_planning.unknown'), getEmployeeWarningsForShift(employee, shift, date))
                : { exception: false };
            if (!answer) {
                resetDropdownToPrevious(shiftId, date, slotIndex);
                return;
            }
            // The server only replaces the previous assignment once the new one is allowed
            await addTeamAssignment(employeeId, shiftId, date, answer.exception, previous);
        }

        updateAllShiftCellsForWeek();
        renderHoursSidebar();
    } catch (error) {
        console.error('Error assigning employee:', error);
        await reportAssignmentError(error);
        resetDropdownToPrevious(shiftId, date, slotIndex);
    }
}

/**
 * Reports a failed assignment unless api.js has already shown it
 * (api.js does not report conflicts itself; their text names the reason)
 */
async function reportAssignmentError(error) {
    if (error.alreadyShown) return;
    await showAlert(error.status === 409 ? error.message : t('ui_planning.as_employee_assign_error'));
}

// Removes an assignment via the X button
async function removeEmployeeFromSlot(shiftId, date, slotIndex) {
    try {
        const existingInSlot = getAssignmentsForShift(shiftId, date)[slotIndex];
        if (!existingInSlot || !existingInSlot.employee_id) return;

        const employee = data.employees.find(m => m.id === existingInSlot.employee_id);
        const employeeName = employee ? employee.name : t('ui_planning.unknown');

        const confirmed = await showConfirm(t('ui_planning.as_remove_employee_confirm', { name: employeeName }));
        if (!confirmed) return;

        await assignEmployeeToShiftSmart(shiftId, date, slotIndex, '');
    } catch (error) {
        console.error('Failed to remove the assignment:', error);
        if (!error.alreadyShown) await showAlert(t('ui_planning.as_remove_assignment_error'));
    }
}

// Removes the lead via the X button
async function removeLeadAssignment(shiftId, date) {
    try {
        const lead = getLeadForShift(shiftId, date);
        if (!lead || !lead.employee_id) return;

        const leadEmployee = data.employees.find(m => m.id === lead.employee_id);
        const leadName = leadEmployee ? leadEmployee.name : t('ui_planning.unknown');

        const confirmed = await showConfirm(t('ui_planning.as_remove_lead_confirm', { name: leadName }));
        if (!confirmed) return;

        await assignLeadToShiftSmart(shiftId, date, '');
    } catch (error) {
        console.error('Failed to remove the lead:', error);
        if (!error.alreadyShown) await showAlert(t('ui_planning.as_lead_remove_error'));
    }
}

// ============================================
// SINGLE ASSIGNMENT REQUESTS
// ============================================

/**
 * Adds a single team assignment and updates the local state
 * @param {number|string} employeeId
 * @param {number|string} shiftId
 * @param {string} date - YYYY-MM-DD
 * @param {boolean} exception - confirmed as an exception
 * @param {string|null} replaces - employee whose assignment is removed in the same step
 */
async function addTeamAssignment(employeeId, shiftId, date, exception = false, replaces = null) {
    const { id } = await api.post('assignments', {
        year: currentWeek.year,
        week: currentWeek.week,
        employee_id: employeeId,
        shift_id: shiftId,
        date: date,
        exception,
        ...(replaces ? { replaces } : {})
    });

    if (replaces) removeLocally(replaces, shiftId, date);
    // Replace instead of mutating: derived indexes detect the change this way
    data.schedule = {
        ...data.schedule,
        [employeeId]: [...(data.schedule[employeeId] || []), { id, shift_id: shiftId, date, employee_id: employeeId }]
    };
}

/** Removes an assignment from the local state (see addTeamAssignment) */
function removeLocally(employeeId, shiftId, date) {
    const { [employeeId]: previous = [], ...others } = data.schedule;
    const remaining = previous.filter(e => !(String(e.shift_id) === String(shiftId) && e.date === date));
    data.schedule = remaining.length > 0 ? { ...others, [employeeId]: remaining } : others;
}

/**
 * Removes a single team assignment and updates the local state
 * @param {number|string} employeeId
 * @param {number|string} shiftId
 * @param {string} date - YYYY-MM-DD
 */
async function removeTeamAssignment(employeeId, shiftId, date) {
    await api.delete('assignments', {
        year: currentWeek.year,
        week: currentWeek.week,
        employee_id: employeeId,
        shift_id: shiftId,
        date: date
    });
    removeLocally(employeeId, shiftId, date);
}

export {
    deleteShiftFromSmartShifts,
    deleteGroupFromSmartShifts,
    addVariantToGroup,
    addVariantToShift,
    openGroupModal,
    openEmployeeModalSmart,
    assignLeadToShiftSmart,
    assignEmployeeToShiftSmart,
    removeEmployeeFromSlot,
    removeLeadAssignment,
    reportAssignmentError,
    addTeamAssignment,
    removeTeamAssignment
};
