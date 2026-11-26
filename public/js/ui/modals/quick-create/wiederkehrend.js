/**
 * Quick creation: recurring shifts
 *
 * Recurrence pattern and period (week from/to) with a preview of the count
 */

import { currentWeek } from '../../../core/data.js';
import { addWeeks, formatLocalDate, getMondayOfWeek, getWeeksInYear } from '../../../core/utils.js';
import { holidayOn, loadHolidaysForYears, holidayAppliesToShift } from '../../../modules/feiertage/utils.js';
import { tHtml } from '../../../core/i18n.js';

// Longest period the server generates in one run
const MAX_WEEKS = 104;

// Counter of the preview calculations: only the latest one writes
let previewRequest = 0;

/**
 * Input of the "recurring" section; empty fields fall back to the given
 * defaults
 */
export function recurrence(defaults = {}) {
    const number = (id) => parseInt(document.getElementById(id)?.value, 10);
    const fromYear = number('quick-von-jahr') || defaults.fromYear || new Date().getFullYear();
    return {
        kind: document.querySelector('input[name="quick-wiederholung-typ"]:checked')?.value || 'weekly',
        interval: parseInt(document.getElementById('quick-intervall')?.value || 1, 10),
        fromWeek: number('quick-von-kw') || defaults.fromWeek || 1,
        fromYear,
        toWeek: number('quick-bis-kw') || defaults.toWeek || 52,
        toYear: number('quick-bis-jahr') || defaults.toYear || fromYear
    };
}

/**
 * Dates (YYYY-MM-DD) of the shifts for weekdays, period and recurrence, as
 * the server generates them; null if the period is too long
 */
function occurrences() {
    const days = Array.from(document.querySelectorAll('.quick-wochentag:checked')).map(cb => Number(cb.value) - 1);
    const { kind, interval, fromWeek, fromYear, toWeek, toYear } = recurrence();
    const first = getMondayOfWeek(fromYear, fromWeek);
    const last = getMondayOfWeek(toYear, toWeek);
    if ((last - first) / (7 * 24 * 60 * 60 * 1000) > MAX_WEEKS) return null;

    const step = kind === 'every_x_weeks' ? interval : 1;
    const dates = [];
    for (const monday = first; monday <= last; monday.setDate(monday.getDate() + 7 * step)) {
        for (const day of days) {
            const date = new Date(monday);
            date.setDate(monday.getDate() + day);
            dates.push(formatLocalDate(date));
        }
    }
    return dates;
}

/**
 * Preview of the count; with "exclude public holidays" without the holidays in the period
 */
export async function updateRecurringPreview() {
    const previewText = document.getElementById('quick-vorschau-text');
    if (!previewText) return;

    const request = ++previewRequest;
    const { kind, interval, fromWeek, fromYear, toWeek, toYear } = recurrence();
    const period = `<br><span class="vorschau-zeitraum">${tHtml('ui_planning.qc_period_summary', { from_week: fromWeek, from_year: fromYear, to_week: toWeek, to_year: toYear })}${kind === 'every_x_weeks' ? tHtml('ui_planning.qc_period_every', { interval }) : ''}</span>`;

    let dates = occurrences();
    if (dates === null) {
        previewText.innerHTML = `${tHtml('ui_planning.qc_period_too_long', { max: MAX_WEEKS })}${period}`;
        return;
    }
    const withoutHolidays = document.getElementById('quick-feiertage-ausschliessen')?.checked && dates.length > 0;
    if (withoutHolidays) {
        await loadHolidaysForYears(Number(dates[0].slice(0, 4)), Number(dates[dates.length - 1].slice(0, 4)));
        if (request !== previewRequest) return;
        // Half holidays only skip shifts starting in their free half (like generating on
        // the server); without a start time yet, every holiday counts as skipped
        const start = document.getElementById('quick-von')?.value || '';
        dates = dates.filter(date => !holidayOn(date) || (start !== '' && !holidayAppliesToShift(holidayOn(date), start)));
    }

    const count = dates.length;
    const text = count === 1 ? tHtml('ui_planning.qc_preview_one') : tHtml('ui_planning.qc_preview_many', { count });
    previewText.innerHTML = `${text}${withoutHolidays ? tHtml('ui_planning.qc_preview_without_holidays') : ''}${period}`;
}

/**
 * Sets the period from the shown week: rest of the year, next year or the
 * next 12 weeks
 */
function setQuickPeriod(kind) {
    const fields = ['quick-von-kw', 'quick-von-jahr', 'quick-bis-kw', 'quick-bis-jahr'].map(id => document.getElementById(id));
    if (fields.some(f => !f)) return;
    const [fromWeekEl, fromYearEl, toWeekEl, toYearEl] = fields;

    const week = currentWeek?.week || 1;
    const year = currentWeek?.year || new Date().getFullYear();
    fromWeekEl.value = week;
    fromYearEl.value = year;

    if (kind === 'rest-jahr') {
        toWeekEl.value = getWeeksInYear(year);
        toYearEl.value = year;
    } else if (kind === 'naechstes-jahr') {
        toWeekEl.value = getWeeksInYear(year + 1);
        toYearEl.value = year + 1;
    } else if (kind === 'naechste-12') {
        const to = addWeeks(year, week, 11);
        toWeekEl.value = to.week;
        toYearEl.value = to.year;
    }

    updateRecurringPreview();
}

/**
 * Resets the section when the dialog opens (collapsed)
 */
export function resetRecurring() {
    const checkbox = document.getElementById('quick-wiederkehrend');
    const section = document.getElementById('quick-wiederkehrend-section');
    const employeeSection = document.getElementById('quick-passende-mitarbeiter-section');
    if (checkbox) checkbox.checked = false;
    if (section) section.hidden = true;
    if (employeeSection) employeeSection.hidden = false;
}

/**
 * Listeners of the section (once)
 * @param {Function} onEnable - called when "recurring" is switched on
 */
export function bindRecurring(onEnable) {
    const checkbox = document.getElementById('quick-wiederkehrend');
    const section = document.getElementById('quick-wiederkehrend-section');
    const employeeSection = document.getElementById('quick-passende-mitarbeiter-section');

    checkbox?.addEventListener('change', () => {
        section.hidden = !checkbox.checked;
        // No employee assignment for recurring shifts
        if (employeeSection) employeeSection.hidden = checkbox.checked;
        if (checkbox.checked) {
            onEnable();
            setQuickPeriod('rest-jahr');
        }
    });

    document.querySelectorAll('input[name="quick-wiederholung-typ"]').forEach(r => {
        r.addEventListener('change', updateRecurringPreview);
    });
    ['quick-von', 'quick-intervall', 'quick-von-kw', 'quick-von-jahr', 'quick-bis-kw', 'quick-bis-jahr', 'quick-feiertage-ausschliessen'].forEach(id => {
        document.getElementById(id)?.addEventListener('change', updateRecurringPreview);
    });

    section?.addEventListener('click', (e) => {
        const button = e.target.closest('[data-zeitraum]');
        if (button) setQuickPeriod(button.dataset.zeitraum);
    });
}
