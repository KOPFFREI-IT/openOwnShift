/**
 * Planner: actions of the shift cells
 *
 * One click and one change listener on the planner container handle all
 * buttons and dropdowns of the shift cells and groups (data-action).
 */

import { data } from '../../core/data.js';
import { smartShiftsState } from '../../core/state.js';
import {
    addVariantToGroup,
    addVariantToShift,
    assignLeadToShiftSmart,
    assignEmployeeToShiftSmart,
    deleteGroupFromSmartShifts,
    deleteShiftFromSmartShifts,
    openGroupModal,
    openEmployeeModalSmart,
    removeLeadAssignment,
    removeEmployeeFromSlot
} from './assignments.js';
import { bindOnce, weekdayName } from '../../core/utils.js';

/**
 * Shift id and date of the cell (single shift or variant of a group)
 */
function cellOf(element) {
    const cell = element.closest('[data-schicht-id][data-date]');
    return cell ? { shiftId: cell.dataset.schichtId, date: cell.dataset.date } : null;
}

function groupOf(element) {
    const group = element.closest('.shift-group[data-gruppe-id]');
    return group ? { groupId: group.dataset.gruppeId, date: group.dataset.date } : null;
}

function groupName(groupId) {
    const group = (smartShiftsState.groupIndex || {})[groupId] || [];
    return group[0]?.group_name || group[0]?.name || '';
}

const clickActions = {
    'variante-schicht': (button) => addVariantToShift(cellOf(button).shiftId),
    'mitarbeiter-auswahl': (button) => {
        const { shiftId, date } = cellOf(button);
        return openEmployeeModalSmart(shiftId, date);
    },
    'schicht-loeschen': (button) => {
        const { shiftId } = cellOf(button);
        const shift = data.shifts.find(s => String(s.id) === String(shiftId));
        return deleteShiftFromSmartShifts(shiftId, shift?.name || '', weekdayName(shift?.weekday));
    },
    'zuweisung-entfernen': (button) => {
        const { shiftId, date } = cellOf(button);
        return removeEmployeeFromSlot(shiftId, date, parseInt(button.dataset.slot, 10));
    },
    'lead-entfernen': (button) => {
        const { shiftId, date } = cellOf(button);
        return removeLeadAssignment(shiftId, date);
    },
    'gruppe-bearbeiten': (button) => {
        const { groupId, date } = groupOf(button);
        return openGroupModal(groupId, date);
    },
    'variante-gruppe': (button) => addVariantToGroup(groupOf(button).groupId),
    'gruppe-loeschen': (button) => {
        const { groupId } = groupOf(button);
        return deleteGroupFromSmartShifts(groupId, groupName(groupId));
    }
};

/**
 * Registers the listeners on the planner container (once)
 */
export function initializeCellActions() {
    const container = document.getElementById('smartshifts-container');
    if (!bindOnce(container)) return;

    container.addEventListener('click', (e) => {
        const button = e.target.closest('[data-action]');
        const action = button && clickActions[button.dataset.action];
        if (action) action(button);
    });

    container.addEventListener('change', (e) => {
        const select = e.target;
        const cell = cellOf(select);
        if (!cell) return;
        if (select.classList.contains('team-select')) {
            assignEmployeeToShiftSmart(cell.shiftId, cell.date, parseInt(select.dataset.slot, 10), select.value);
        } else if (select.classList.contains('lead-select')) {
            assignLeadToShiftSmart(cell.shiftId, cell.date, select.value);
        }
    });
}
