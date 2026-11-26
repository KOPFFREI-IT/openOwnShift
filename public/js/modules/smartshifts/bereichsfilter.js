/**
 * Planner: area filter
 *
 * Multiple selection of the shown areas as a dropdown. No or all selected
 * areas mean "show all" (empty list in the state).
 */

import { data } from '../../core/data.js';
import { escapeHtml, escapeAttr, safeColor } from '../../core/utils.js';
import { smartShiftsState } from '../../core/state.js';
import { renderSmartShifts } from './rendering.js';
import { saveSmartShiftsState } from './zustand.js';
import { textColorOn } from './farben.js';
import { t, tHtml } from '../../core/i18n.js';

function allOptions() {
    return document.querySelectorAll('.smartshifts-bereich-option');
}

// Select only one area
function isolateAreaFilter(areaId) {
    allOptions().forEach(cb => {
        cb.checked = cb.value === areaId;
    });
    updateSmartShiftsAreaFilter();
}

// Check all areas; "reset" also leads to "all areas"
function selectAllAreas() {
    allOptions().forEach(cb => {
        cb.checked = true;
    });
    updateSmartShiftsAreaFilter();
}

// Label of the dropdown button
function updateAreaFilterLabel() {
    const label = document.getElementById('smartshifts-bereich-filter-label');
    if (!label) return;

    const selectedIds = smartShiftsState.selectedAreaIds || [];
    const totalCount = data.areas.length;

    if (selectedIds.length === 0 || selectedIds.length === totalCount) {
        label.textContent = t('ui_planning.area_filter_all_areas');
    } else if (selectedIds.length === 1) {
        const area = data.areas.find(b => b.id === selectedIds[0]);
        label.textContent = area ? area.name : t('ui_planning.area_filter_one');
    } else {
        label.textContent = t('ui_planning.area_filter_count', { count: selectedIds.length });
    }
}

function renderOptions(optionsContainer) {
    const selectedIds = smartShiftsState.selectedAreaIds || [];
    const allSelected = selectedIds.length === 0;

    // The "only" button appears on hovering the option (CSS)
    optionsContainer.innerHTML = data.areas.map(b => {
        const isChecked = allSelected || selectedIds.includes(b.id);

        return `
            <div class="bereich-filter-option" data-area-id="${escapeAttr(b.id)}">
                <label>
                    <input type="checkbox" class="smartshifts-bereich-option" value="${escapeAttr(b.id)}" ${isChecked ? 'checked' : ''}>
                    <span class="bereich-filter-farbe" data-style-background="${escapeAttr(safeColor(b.color, 'transparent'))}" data-style-color="${escapeAttr(textColorOn(b.color))}">
                        ${isChecked ? '✓' : ''}
                    </span>
                    <span class="u-grow">${escapeHtml(b.name)}</span>
                </label>
                <button class="btn-isolate-bereich" data-area-id="${escapeAttr(b.id)}" title="${tHtml('ui_planning.area_filter_only_title')}">
                    ${tHtml('ui_planning.area_filter_only')}
                </button>
            </div>
        `;
    }).join('');
}

/**
 * Builds the dropdown with the current areas (on every switch to the
 * planner, areas may have changed) and registers its listeners once
 */
export function initializeSmartShiftsAreaFilter() {
    const button = document.getElementById('smartshifts-bereich-filter-button');
    const menu = document.getElementById('smartshifts-bereich-filter-menu');
    const optionsContainer = document.getElementById('smartshifts-bereich-filter-options');

    if (!button || !menu || !optionsContainer) {
        console.warn('Planner area filter elements not found');
        return;
    }

    // Drop deleted areas from the selection
    if (data.areas.length > 0) {
        const existing = new Set(data.areas.map(b => b.id));
        smartShiftsState.selectedAreaIds = (smartShiftsState.selectedAreaIds || []).filter(id => existing.has(id));
    }
    renderOptions(optionsContainer);
    updateAreaFilterLabel();

    if (button.dataset.initialized === 'true') return;
    button.dataset.initialized = 'true';

    optionsContainer.addEventListener('change', (e) => {
        if (e.target.classList.contains('smartshifts-bereich-option')) {
            updateSmartShiftsAreaFilter();
        }
    });
    optionsContainer.addEventListener('click', (e) => {
        const isolateBtn = e.target.closest('.btn-isolate-bereich');
        if (isolateBtn) {
            e.stopPropagation();
            isolateAreaFilter(isolateBtn.dataset.areaId);
        }
    });

    // Open/close the menu (position: fixed, below the button)
    button.addEventListener('click', (e) => {
        e.stopPropagation();
        if (!menu.hidden) {
            menu.hidden = true;
        } else {
            const rect = button.getBoundingClientRect();
            menu.style.top = (rect.bottom + 4) + 'px';
            menu.hidden = false;
            // Move left at the right edge
            const margin = 8;
            menu.style.left = Math.max(margin, Math.min(rect.left, window.innerWidth - menu.offsetWidth - margin)) + 'px';
        }
    });

    // A click outside or Escape closes the menu
    document.addEventListener('click', (e) => {
        if (!menu.contains(e.target) && e.target !== button) {
            menu.hidden = true;
        }
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !menu.hidden) {
            menu.hidden = true;
        }
    });

    ['bereich-filter-select-all', 'bereich-filter-clear-all'].forEach(id => {
        document.getElementById(id)?.addEventListener('click', (e) => {
            e.stopPropagation();
            selectAllAreas();
        });
    });
}

/**
 * Takes the checked areas into the state and redraws the planner
 */
async function updateSmartShiftsAreaFilter() {
    const checkedBoxes = Array.from(document.querySelectorAll('.smartshifts-bereich-option:checked'));
    const allBoxes = allOptions();

    // All or none selected: empty list (= show all)
    if (checkedBoxes.length === 0 || checkedBoxes.length === allBoxes.length) {
        smartShiftsState.selectedAreaIds = [];
    } else {
        smartShiftsState.selectedAreaIds = checkedBoxes.map(cb => cb.value);
    }

    // Update the check marks in the color boxes
    document.querySelectorAll('.bereich-filter-option').forEach(option => {
        const checkbox = option.querySelector('.smartshifts-bereich-option');
        const colorBox = option.querySelector('.bereich-filter-farbe');
        if (checkbox && colorBox) colorBox.textContent = checkbox.checked ? '✓' : '';
    });

    saveSmartShiftsState();
    updateAreaFilterLabel();

    await renderSmartShifts();
}
