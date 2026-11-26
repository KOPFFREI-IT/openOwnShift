/**
 * Templates tab: week templates and shift templates (recurring shifts)
 */

import * as WeekTemplates from './wochen-templates.js';
import * as ShiftTemplates from './schicht-vorlagen.js';
import * as PlannerDropdown from './smartshifts-dropdown.js';
import { bindOnce } from '../../core/utils.js';

export async function initTemplates() {
    setupSubTabs();

    await WeekTemplates.initWeekTemplates();
    await ShiftTemplates.initShiftTemplates();
}

/**
 * Sub-tab navigation (listener bound only once, initTemplates runs on every tab change)
 */
function setupSubTabs() {
    const bar = document.querySelector('#tab-vorlagen .sub-tabs');
    if (!bindOnce(bar)) return;

    bar.addEventListener('click', (e) => {
        const btn = e.target.closest('.sub-tab-btn[data-subtab]');
        if (!btn) return;

        bar.querySelectorAll('.sub-tab-btn[data-subtab]').forEach(b => b.classList.toggle('active', b === btn));
        document.querySelectorAll('#tab-vorlagen .subtab-content').forEach(content => {
            content.classList.toggle('active', content.id === `subtab-${btn.dataset.subtab}`);
        });
    });
}

/**
 * Template dropdown in the planner
 */
export function initPlannerTemplates() {
    PlannerDropdown.initTemplatesDropdown();
}
