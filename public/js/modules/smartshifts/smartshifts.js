/**
 * Planner main module
 *
 * Entry point of the planner: sets up the controls and provides the
 * interface app.js uses
 */

import { smartShiftsState } from '../../core/state.js';
import * as Navigation from './navigation.js';
import { renderSmartShifts, updateWeekLayoutToggle } from './rendering.js';
import { initializeCellActions } from './zellen-aktionen.js';
import { initializeSmartShiftsAreaFilter } from './bereichsfilter.js';
import { initializeWeekReleaseButton } from './freigabe.js';
import { loadSmartShiftsState, saveSmartShiftsState } from './zustand.js';
import { clearNotesCache } from './notizen.js';
import { exportEmployeePlan, exportPDFAreas, exportPDFTimeline } from '../../core/exports.js';
import { openCalendarExportModal } from '../../ui/modals/calendar-export.js';
import { openTeamLink } from '../../ui/modals/wochenplan-link.js';
import { openAutoAssignmentWizard } from '../../ui/modals/auto-assignment.js';
import { openQuickCreateModal, updateQuickCreateMatchingEmployees } from '../../ui/modals/quick-create.js';
import { bindOnce } from '../../core/utils.js';

/**
 * Sets up navigation, filters and action buttons of the planner (on every
 * switch to the tab)
 */
function initializeSmartShifts() {
    loadSmartShiftsState();
    clearNotesCache();
    Navigation.initializeNavigation();
    initializeCellActions();

    // Align the controls with the loaded state
    const weeklyModeToggle = document.getElementById('smartshifts-weekly-mode');
    if (weeklyModeToggle) {
        weeklyModeToggle.checked = smartShiftsState.currentView === 'week';
    }
    const filters = {
        'smartshifts-filter-unterbesetzt': 'filterUnderstaffed',
        'smartshifts-filter-ohne-lead': 'filterNoLead',
        'smartshifts-filter-konflikt': 'filterConflict'
    };
    for (const [id, field] of Object.entries(filters)) {
        const checkbox = document.getElementById(id);
        if (checkbox) checkbox.checked = smartShiftsState[field];
    }
    updateWeekLayoutToggle();

    initializeControls(weeklyModeToggle, filters);
    initializeSmartShiftsAreaFilter();
    initializeExportDropdown();
    initializeWeekReleaseButton();
}

/**
 * Listeners for the view toggles, filters and action buttons (once)
 */
function initializeControls(weeklyModeToggle, filters) {
    const tab = document.getElementById('tab-smartshifts');
    if (!bindOnce(tab)) return;

    // Day/week toggle
    weeklyModeToggle?.addEventListener('change', async (e) => {
        smartShiftsState.currentView = e.target.checked ? 'week' : 'day';
        saveSmartShiftsState();
        await renderSmartShifts();
        updateWeekLayoutToggle();
    });

    // Week layout toggle (horizontal/vertical)
    document.getElementById('week-layout-toggle')?.addEventListener('click', async (e) => {
        e.preventDefault();
        e.stopPropagation();
        smartShiftsState.weekLayout = smartShiftsState.weekLayout === 'horizontal' ? 'vertical' : 'horizontal';
        saveSmartShiftsState();
        await renderSmartShifts();
    });

    for (const [id, field] of Object.entries(filters)) {
        document.getElementById(id)?.addEventListener('change', async (e) => {
            smartShiftsState[field] = e.target.checked;
            saveSmartShiftsState();
            await renderSmartShifts();
        });
    }

    document.getElementById('smartshifts-wizard')?.addEventListener('click', startSmartShiftsWizard);
    document.getElementById('btn-auto-assignment')?.addEventListener('click', openAutoAssignmentWizard);
}

/**
 * Export dropdown in the planner tab (once)
 */
function initializeExportDropdown() {
    const exportDropdownBtn = document.getElementById('export-dropdown-btn');
    const exportDropdownMenu = document.getElementById('export-dropdown-menu');
    if (!exportDropdownBtn || !exportDropdownMenu || exportDropdownBtn.dataset.listenerAdded) return;
    exportDropdownBtn.dataset.listenerAdded = 'true';

    const closeDropdown = () => {
        exportDropdownMenu.hidden = true;
    };

    exportDropdownBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        if (!exportDropdownMenu.hidden) {
            closeDropdown();
            return;
        }
        // Below the button (position: fixed)
        const rect = exportDropdownBtn.getBoundingClientRect();
        exportDropdownMenu.style.top = (rect.bottom + 4) + 'px';
        exportDropdownMenu.style.right = (window.innerWidth - rect.right) + 'px';
        exportDropdownMenu.style.left = 'auto';
        exportDropdownMenu.hidden = false;
    });

    // Clicking the options does not close the dropdown
    ['export-show-names', 'export-show-colors'].forEach(id => {
        document.getElementById(id)?.addEventListener('click', (e) => e.stopPropagation());
    });

    document.addEventListener('click', (e) => {
        if (!exportDropdownBtn.contains(e.target) && !exportDropdownMenu.contains(e.target)) {
            closeDropdown();
        }
    });

    const actions = {
        'export-mitarbeiter': exportEmployeePlan,
        'export-pdf-bereich': exportPDFAreas,
        'export-pdf-timeline': exportPDFTimeline,
        'open-calendar-export': openCalendarExportModal,
        'open-wochenplan-link': openTeamLink
    };
    for (const [id, action] of Object.entries(actions)) {
        document.getElementById(id)?.addEventListener('click', () => {
            action();
            closeDropdown();
        });
    }
}

/**
 * Opens the quick creation of shifts; a filtered area is preselected
 */
function startSmartShiftsWizard() {
    openQuickCreateModal();

    if (smartShiftsState.selectedAreaIds.length > 0) {
        const areaSelect = document.getElementById('quick-bereich');
        if (areaSelect) {
            areaSelect.value = smartShiftsState.selectedAreaIds[0];
            areaSelect.dispatchEvent(new Event('change'));
            updateQuickCreateMatchingEmployees();
        }
    }
}

// Interface for app.js (import * as SmartShifts)
export {
    initializeSmartShifts,
    renderSmartShifts
};
