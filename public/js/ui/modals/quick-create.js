/**
 * Quick creation of shifts
 *
 * Dialog to create shifts for several weekdays at once, one-off or
 * recurring, with breaks and optional preselection of employees. The parts
 * live in ui/modals/quick-create/.
 */

import { data, currentWeek } from '../../core/data.js';
import { WEEKDAYS_SHORT, bindOnce, escapeAttr, formatDayMonth } from '../../core/utils.js';
import { holidayOn } from '../../modules/feiertage/utils.js';
import { fillQualificationSelect } from '../../modules/qualifikationen/qualifikationen.js';
import { bindBreaks, resetQuickBreaks, updateQuickBreaksSummary } from './quick-create/pausen.js';
import { bindRecurring, resetRecurring, updateRecurringPreview } from './quick-create/wiederkehrend.js';
import {
    bindEmployeeSelection,
    resetPreselection,
    updateQuickCreateMatchingEmployees
} from './quick-create/mitarbeiter.js';
import { saveQuickCreate } from './quick-create/speichern.js';
import { tHtml } from '../../core/i18n.js';

const WORKDAYS = [1, 2, 3, 4, 5];


/**
 * Weekdays as two-line labels: date (public holidays marked) and weekday
 */
function renderWeekdayLabels() {
    const container = document.getElementById('quick-wochentage-container');
    if (!container) return;

    if (!currentWeek.dates || currentWeek.dates.length === 0) {
        // Without a loaded week only the weekdays
        container.innerHTML = WEEKDAYS_SHORT.map((name, index) => `
            <label class="quick-wochentag-label">
                <input type="checkbox" class="quick-wochentag" value="${index + 1}">
                <span class="wochentag-name">${name}</span>
            </label>
        `).join('');
        return;
    }

    container.innerHTML = currentWeek.dates.map((dateObj, index) => {
        const holiday = holidayOn(dateObj.date);
        return `
            <label class="quick-wochentag-label${holiday ? ' ist-feiertag' : ''}"${holiday ? ` title="${escapeAttr(holiday.name)}"` : ''}>
                <input type="checkbox" class="quick-wochentag" value="${index + 1}">
                <span class="wochentag-datum">${formatDayMonth(dateObj.date)}${holiday ? ' *' : ''}</span>
                <span class="wochentag-name">${WEEKDAYS_SHORT[index]}</span>
            </label>
        `;
    }).join('');
}

function selectWeekdays(predicate) {
    document.querySelectorAll('.quick-wochentag').forEach(cb => {
        cb.checked = predicate(Number(cb.value));
    });
    updateQuickCreateMatchingEmployees();
    updateRecurringPreview();
}

/**
 * Registers the listeners of the dialog (once)
 */
function bindDialog(modal) {
    if (!bindOnce(modal)) return;

    ['quick-bereich', 'quick-needs-lead', 'quick-qualifikation'].forEach(id => {
        document.getElementById(id)?.addEventListener('change', updateQuickCreateMatchingEmployees);
    });
    ['quick-von', 'quick-bis'].forEach(id => {
        const field = document.getElementById(id);
        field?.addEventListener('change', updateQuickCreateMatchingEmployees);
        field?.addEventListener('change', updateQuickBreaksSummary);
    });

    // The weekday checkboxes are created anew on every opening
    document.getElementById('quick-wochentage-container')?.addEventListener('change', (e) => {
        if (e.target.classList.contains('quick-wochentag')) {
            updateQuickCreateMatchingEmployees();
            updateRecurringPreview();
        }
    });
    document.getElementById('quick-wochentag-werktage')?.addEventListener('click', () => selectWeekdays(day => WORKDAYS.includes(day)));
    document.getElementById('quick-wochentag-alle')?.addEventListener('click', () => selectWeekdays(() => true));
    document.getElementById('quick-wochentag-keine')?.addEventListener('click', () => selectWeekdays(() => false));

    bindBreaks();
    bindRecurring(resetPreselection);
    bindEmployeeSelection();
}

/**
 * Opens the dialog with an empty form
 */
export function openQuickCreateModal() {
    const modal = document.getElementById('modal-quick-create-shift');
    bindDialog(modal);

    document.getElementById('form-quick-create-shift').reset();
    resetPreselection();
    resetQuickBreaks();
    resetRecurring();

    const areaSelect = document.getElementById('quick-bereich');
    areaSelect.innerHTML = '<option value="">' + tHtml('ui_planning.please_choose') + '</option>';
    data.areas.forEach(area => {
        const option = document.createElement('option');
        option.value = area.id;
        option.textContent = area.name;
        areaSelect.appendChild(option);
    });

    fillQualificationSelect(document.getElementById('quick-qualifikation'));
    renderWeekdayLabels();
    modal.classList.add('active');
}

export function closeQuickCreateModal() {
    document.getElementById('modal-quick-create-shift').classList.remove('active');
}

/**
 * Submits the form (bound to the submit event in app.js)
 */
export async function submitQuickCreateShift(e) {
    e.preventDefault();
    if (await saveQuickCreate()) {
        closeQuickCreateModal();
    }
}

export { updateQuickCreateMatchingEmployees };
