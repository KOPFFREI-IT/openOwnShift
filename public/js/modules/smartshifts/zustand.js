/**
 * Planner: saved view state
 *
 * Date, view, week layout and filters of the planner are kept in
 * localStorage so the planner continues where it was after a reload.
 */

import { smartShiftsState } from '../../core/state.js';
import { formatLocalDate, parseLocalDate } from '../../core/utils.js';

const STORAGE_KEY = 'smartshifts_state';

/**
 * Loads the saved state into smartShiftsState
 */
export function loadSmartShiftsState() {
    try {
        const saved = localStorage.getItem(STORAGE_KEY);
        if (!saved) return;
        const state = JSON.parse(saved);

        // Only take over the date if it is at most 4 weeks away
        if (state.currentDate) {
            const savedDate = parseLocalDate(state.currentDate);
            const diffDays = Math.abs((savedDate - new Date()) / (1000 * 60 * 60 * 24));
            if (diffDays <= 28) {
                smartShiftsState.currentDate = savedDate;
            }
        }

        if (state.currentView) {
            smartShiftsState.currentView = state.currentView;
        }
        if (state.weekLayout) {
            smartShiftsState.weekLayout = state.weekLayout;
        }

        for (const field of ['selectedAreaIds', 'filterUnderstaffed', 'filterNoLead', 'filterConflict']) {
            if (state[field] !== undefined) {
                smartShiftsState[field] = state[field];
            }
        }
    } catch (error) {
        console.error('Failed to load the planner state:', error);
    }
}

/**
 * Saves the current state in localStorage
 */
export function saveSmartShiftsState() {
    try {
        const state = {
            // Local date (toISOString = UTC, would be the previous day)
            currentDate: formatLocalDate(smartShiftsState.currentDate),
            currentView: smartShiftsState.currentView,
            weekLayout: smartShiftsState.weekLayout,
            selectedAreaIds: smartShiftsState.selectedAreaIds,
            filterUnderstaffed: smartShiftsState.filterUnderstaffed,
            filterNoLead: smartShiftsState.filterNoLead,
            filterConflict: smartShiftsState.filterConflict,
            savedAt: new Date().toISOString()
        };

        localStorage.setItem(STORAGE_KEY, JSON.stringify(state));
    } catch (error) {
        console.error('Failed to save the planner state:', error);
    }
}
