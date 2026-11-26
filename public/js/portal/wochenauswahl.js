/**
 * Employee portal: week picker with previous/next, "today" and a dropdown by month.
 * Used by "my shifts" and the team schedule.
 */

import { addWeeks, formatDayMonth, getMondayOfWeek, getWeeksInYear, isoWeek, MONTH_NAMES } from '../core/utils.js';
import { t, tHtml } from '../core/i18n.js';

/**
 * Binds a week picker to the elements `${prefix}prev-week`, `next-week`,
 * `current-week`, `week-display`, `week-display-text` and `week-dropdown`.
 * `onChange` runs after every change of the week.
 */
export function createWeekPicker(prefix, onChange) {
    const el = (id) => document.getElementById(prefix + id);
    const dropdown = el('week-dropdown');
    // .week-selector: display button and dropdown
    const picker = dropdown.parentElement;

    const current = { year: 0, week: 0 };
    // Year browsed in the dropdown; the selected week only changes on selection
    let dropdownYear = 0;

    function setToday() {
        const { year, week } = isoWeek(new Date());
        current.year = year;
        current.week = week;
    }

    function step(direction) {
        Object.assign(current, addWeeks(current.year, current.week, direction));
        onChange();
    }

    /** Centered below the button, but not beyond the edge of the screen */
    function keepInView() {
        dropdown.style.transform = 'translateX(-50%)';
        const margin = 8;
        const r = dropdown.getBoundingClientRect();
        const shift = r.left < margin ? margin - r.left
            : r.right > window.innerWidth - margin ? window.innerWidth - margin - r.right : 0;
        if (shift) dropdown.style.transform = `translateX(calc(-50% + ${shift}px))`;
    }

    function renderDropdown() {
        let html = `
            <div class="week-dropdown-year">
                <button class="week-dropdown-step" data-jahr-schritt="-1" aria-label="${tHtml('ui_portal.previous_year')}">◀</button>
                <span class="week-dropdown-year-label">${dropdownYear}</span>
                <button class="week-dropdown-step" data-jahr-schritt="1" aria-label="${tHtml('ui_portal.next_year')}">▶</button>
            </div>
        `;

        // The Thursday decides the month of a calendar week (ISO 8601)
        const weeksByMonth = {};
        for (let week = 1; week <= getWeeksInYear(dropdownYear); week++) {
            const start = getMondayOfWeek(dropdownYear, week);
            const thursday = new Date(start);
            thursday.setDate(start.getDate() + 3);
            const end = new Date(start);
            end.setDate(start.getDate() + 6);

            const month = thursday.getMonth();
            (weeksByMonth[month] ||= []).push({
                week,
                label: `${formatDayMonth(start)} - ${formatDayMonth(end)}`
            });
        }

        for (let month = 0; month < 12; month++) {
            if (!weeksByMonth[month]) continue;

            html += `
                <div class="week-dropdown-month">
                    ${MONTH_NAMES[month]}
                </div>
            `;

            weeksByMonth[month].forEach(entry => {
                const active = entry.week === current.week && dropdownYear === current.year;
                html += `
                    <div class="week-dropdown-item${active ? ' is-active' : ''}" data-week="${entry.week}" role="button" tabindex="0"${active ? ' aria-current="true"' : ''}>
                        <span class="week-dropdown-week">${tHtml('ui_portal.week_short', { week: entry.week })}</span>
                        <span class="week-dropdown-range">${entry.label}</span>
                    </div>
                `;
            });
        }

        dropdown.innerHTML = html;

        setTimeout(() => {
            dropdown.querySelector(`[data-week="${current.week}"]`)?.scrollIntoView({ block: 'center', behavior: 'instant' });
        }, 10);
    }

    el('prev-week').addEventListener('click', () => step(-1));
    el('next-week').addEventListener('click', () => step(1));
    el('current-week').addEventListener('click', () => {
        setToday();
        onChange();
    });

    el('week-display').addEventListener('click', () => {
        if (dropdown.hidden) {
            dropdownYear = current.year;
            renderDropdown();
            dropdown.hidden = false;
            keepInView();
        } else {
            dropdown.hidden = true;
        }
    });

    dropdown.addEventListener('click', (event) => {
        const yearButton = event.target.closest('[data-jahr-schritt]');
        if (yearButton) {
            dropdownYear += Number(yearButton.dataset.jahrSchritt);
            renderDropdown();
            return;
        }
        const entry = event.target.closest('[data-week]');
        if (entry) {
            current.year = dropdownYear;
            current.week = Number(entry.dataset.week);
            dropdown.hidden = true;
            onChange();
        }
    });

    // composedPath instead of contains: a click on the year arrows re-renders
    // the dropdown, so the clicked element is no longer in the DOM afterwards.
    document.addEventListener('click', (event) => {
        if (!event.composedPath().includes(picker)) {
            dropdown.hidden = true;
        }
    });

    setToday();

    return {
        current,
        updateDisplay() {
            el('week-display-text').textContent = t('ui_portal.week_display', { week: current.week, year: current.year });
        }
    };
}
