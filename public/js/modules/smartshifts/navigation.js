/**
 * Planner: navigation
 *
 * Year and week selection, week bar and day bar with staffing status, week
 * switch with loading of the week data.
 */

import { data, currentWeek } from '../../core/data.js';
import { smartShiftsState } from '../../core/state.js';
import { bindOnce, escapeAttr, escapeHtml, formatLocalDate, getCompanyHoliday, getMondayOfWeek, getWeeksInYear, isoWeek, isoWeekday, parseLocalDate, WEEKDAYS_SHORT } from '../../core/utils.js';
import { holidayOn } from '../feiertage/utils.js';
import { renderSmartShifts } from './rendering.js';
import { getCellStatus } from './cells.js';
import { saveSmartShiftsState } from './zustand.js';
import { switchToWeekOf, awaitWeekSwitch } from '../../core/laden.js';
import { tHtml } from '../../core/i18n.js';

/**
 * Switches to the week starting on `targetMonday` and sets the shown day to
 * its Monday. Redrawn with afterSwitch().
 */
async function switchToWeek(targetMonday) {
    await switchToWeekOf(targetMonday);
    if (currentWeek.dates && currentWeek.dates.length > 0) {
        smartShiftsState.currentDate = parseLocalDate(currentWeek.dates[0].date);
    }
}

/**
 * Redraws the planner (with the navigation) and saves the state
 */
async function afterSwitch() {
    await renderSmartShifts();
    saveSmartShiftsState();
}

/**
 * Compact year dropdown: ISO year of today ±2 and the shown year
 */
function renderYearDropdown() {
    const dropdown = document.getElementById('smartshifts-year-dropdown');
    if (!dropdown) return;

    const today = isoWeek(new Date()).year;
    const years = [];
    for (let y = Math.min(today - 2, currentWeek.year); y <= Math.max(today + 2, currentWeek.year); y++) {
        years.push(y);
    }
    dropdown.innerHTML = years.map(year =>
        `<option value="${year}" ${year === currentWeek.year ? 'selected' : ''}>${year}</option>`
    ).join('');
}

/**
 * Week dropdown for jumping quickly
 */
function renderWeekDropdown() {
    const dropdown = document.getElementById('smartshifts-kw-dropdown');
    if (!dropdown) return;

    const html = [];
    for (let week = 1; week <= getWeeksInYear(currentWeek.year); week++) {
        const selected = week === currentWeek.week ? 'selected' : '';
        html.push(`<option value="${week}" ${selected}>${week}</option>`);
    }
    dropdown.innerHTML = html.join('');
}

async function weekFromDropdown(targetWeek) {
    await switchToWeek(getMondayOfWeek(currentWeek.year, targetWeek));
    await afterSwitch();
}

/**
 * Year change: in the current ISO year to today's week, otherwise to week 1
 */
async function changeYear(year) {
    const today = isoWeek(new Date());
    const targetWeek = year === today.year ? today.week : 1;
    await switchToWeek(getMondayOfWeek(year, targetWeek));
    await afterSwitch();
}

async function weekChosen(week, year) {
    await switchToWeek(getMondayOfWeek(year, week));
    await afterSwitch();
}

/**
 * Day chosen: day view for this day
 */
async function dayChosen(dateStr) {
    // A week switch still running would otherwise reset the day to Monday
    await awaitWeekSwitch();
    smartShiftsState.currentView = 'day';
    smartShiftsState.currentDate = parseLocalDate(dateStr);

    const toggle = document.getElementById('smartshifts-weekly-mode');
    if (toggle) toggle.checked = false;

    renderDayList();
    await afterSwitch();
}

/**
 * Jumps to the current week and today
 */
async function toToday() {
    const now = new Date();
    await switchToWeek(now);

    smartShiftsState.currentDate = now;
    await afterSwitch();

    // Short feedback on the button
    const btn = document.getElementById('jump-to-today-btn');
    if (btn) {
        const originalText = btn.textContent;
        btn.textContent = '✓';
        btn.classList.add('is-bestaetigt');
        setTimeout(() => {
            btn.textContent = originalText;
            btn.classList.remove('is-bestaetigt');
        }, 800);
    }
}

/**
 * Week bar of the shown ISO year with buttons for the previous and next year
 */
function renderWeekList() {
    const container = document.getElementById('smartshifts-kw-list');
    if (!container) return;

    const year = currentWeek.year;
    const prevYearButton = `
        <button class="kw-year-nav" data-year="${year - 1}" title="${tHtml('ui_planning.nav_to_year', { year: year - 1 })}">
            ◀ ${year - 1}
        </button>
    `;

    const weekItems = [];
    for (let week = 1; week <= getWeeksInYear(year); week++) {
        const isActive = week === currentWeek.week;

        // Statistics only for the active week (data.schedule only holds the loaded week)
        let statusClass = '';
        let tooltip = tHtml('ui_planning.nav_week', { week });
        if (isActive) {
            const stats = getWeekStats();
            statusClass = getStatusClass(stats);
            tooltip = tHtml('ui_planning.nav_planned', { filled: stats.filled, total: stats.total });
        }

        weekItems.push(`
            <button class="kw-item ${isActive ? 'active' : ''} ${statusClass}"
                    data-week="${week}"
                    data-year="${year}"
                    title="${tooltip}">
                ${tHtml('ui_planning.nav_week', { week })}
            </button>
        `);
    }

    const nextYearButton = `
        <button class="kw-year-nav" data-year="${year + 1}" title="${tHtml('ui_planning.nav_to_year', { year: year + 1 })}">
            ${year + 1} ▶
        </button>
    `;

    container.innerHTML = prevYearButton + weekItems.join('') + nextYearButton;

    updateWeekScrollButtons();
    setTimeout(() => scrollToActiveWeek(), 100);
}

/**
 * Number of shifts of the shown week in total and fully staffed
 */
function getWeekStats() {
    let total = 0;
    let filled = 0;

    for (const { date } of currentWeek.dates || []) {
        const dayStats = getDayStats(date);
        total += dayStats.total;
        filled += dayStats.filled;
    }

    return { total, filled, percentage: total > 0 ? (filled / total * 100) : 0 };
}

function getStatusClass(stats) {
    if (stats.total === 0) return 'status-neutral';
    if (stats.filled === 0) return 'status-empty';
    if (stats.percentage < 50) return 'status-low';
    if (stats.percentage < 100) return 'status-medium';
    return 'status-complete';
}

/**
 * Day bar of the active week with staffing status, public and company holidays
 */
function renderDayList() {
    const container = document.getElementById('smartshifts-day-list');
    if (!container || !currentWeek.dates || currentWeek.dates.length === 0) return;

    // Local date (toISOString would be on the UTC day at night)
    const currentDateStr = formatLocalDate(smartShiftsState.currentDate);

    container.innerHTML = currentWeek.dates.map((dateObj, index) => {
        const isActive = dateObj.date === currentDateStr;
        const stats = getDayStats(dateObj.date);
        const statusText = `${stats.filled}/${stats.total}`;

        const holiday = holidayOn(dateObj.date);
        const companyHoliday = getCompanyHoliday(dateObj.date);
        const special = holiday ? holiday.name : companyHoliday?.label;
        const holidayClass = holiday ? ' feiertag' : (companyHoliday ? ' betriebsferien' : '');
        const holidayTitle = special ? ` - ${escapeHtml(special)}` : '';
        const holidayAttr = special ? ` data-feiertag="${escapeAttr(special)}"` : '';

        // Format: "Mo, 17.11 - 30/73"
        const date = parseLocalDate(dateObj.date);
        const dayLabel = `${WEEKDAYS_SHORT[index]}, ${date.getDate()}.${date.getMonth() + 1} - ${statusText}`;

        return `
            <button class="day-item ${isActive ? 'active' : ''} ${getStatusClass(stats)}${holidayClass}"
                    data-date="${dateObj.date}"${holidayAttr}
                    title="${tHtml('ui_planning.nav_planned', { filled: stats.filled, total: stats.total })}${holidayTitle}">
                ${dayLabel}
            </button>
        `;
    }).join('');
}

/**
 * Statistics of a day: fully staffed shifts (green like the cell,
 * getCellStatus) / all shifts
 */
function getDayStats(date) {
    const weekday = isoWeekday(date);
    const shifts = (data.shifts || []).filter(s => s.weekday === weekday);
    const filled = shifts.filter(shift => getCellStatus(shift, date) === 'green').length;
    const total = shifts.length;
    return { total, filled, percentage: total > 0 ? (filled / total * 100) : 0 };
}

/**
 * Scrolls the week bar horizontally to the active week. Not scrollIntoView:
 * that also scrolls the page and jumps to the top after every redraw.
 */
function scrollToActiveWeek() {
    const container = document.getElementById('smartshifts-kw-list');
    const activeItem = container?.querySelector('.kw-item.active');
    if (activeItem) {
        const offset = activeItem.getBoundingClientRect().left - container.getBoundingClientRect().left;
        const center = container.scrollLeft + offset - (container.clientWidth - activeItem.offsetWidth) / 2;
        container.scrollTo({ left: Math.max(0, center), behavior: 'smooth' });
    }
}

/**
 * Shows or hides the scroll buttons of the week bar depending on the scroll position
 */
function updateWeekScrollButtons() {
    const container = document.getElementById('smartshifts-kw-list');
    const leftBtn = document.getElementById('kw-scroll-left');
    const rightBtn = document.getElementById('kw-scroll-right');
    if (!container || !leftBtn || !rightBtn) return;

    const atStart = container.scrollLeft <= 0;
    const atEnd = container.scrollLeft >= container.scrollWidth - container.clientWidth - 1;
    leftBtn.hidden = atStart;
    rightBtn.hidden = atEnd;
}

/**
 * Registers the listeners of the navigation (once)
 */
function bindNavigation() {
    const weekList = document.getElementById('smartshifts-kw-list');
    if (!bindOnce(weekList)) return;

    // A failed week switch is already reported (api.js); the planner stays on the previous week
    const safe = (action) => (...args) => action(...args)
        .catch(error => console.error('Switching the week failed:', error));
    const onYearChange = safe(changeYear);
    const onWeekClick = safe(weekChosen);
    const onWeekChange = safe(weekFromDropdown);
    const onDayClick = safe(dayChosen);
    const jumpToToday = safe(toToday);

    weekList.addEventListener('click', (e) => {
        const yearButton = e.target.closest('.kw-year-nav');
        if (yearButton) {
            onYearChange(parseInt(yearButton.dataset.year, 10));
            return;
        }
        const weekButton = e.target.closest('.kw-item');
        if (weekButton) {
            onWeekClick(parseInt(weekButton.dataset.week, 10), parseInt(weekButton.dataset.year, 10));
        }
    });
    weekList.addEventListener('scroll', updateWeekScrollButtons);

    const scrollAmount = 600; // pixels per click
    document.getElementById('kw-scroll-left')?.addEventListener('click', () => {
        weekList.scrollBy({ left: -scrollAmount, behavior: 'smooth' });
    });
    document.getElementById('kw-scroll-right')?.addEventListener('click', () => {
        weekList.scrollBy({ left: scrollAmount, behavior: 'smooth' });
    });

    document.getElementById('smartshifts-day-list')?.addEventListener('click', (e) => {
        const day = e.target.closest('.day-item');
        if (day) onDayClick(day.dataset.date);
    });

    document.getElementById('smartshifts-year-dropdown')?.addEventListener('change', (e) => {
        onYearChange(parseInt(e.target.value, 10));
    });
    document.getElementById('smartshifts-kw-dropdown')?.addEventListener('change', (e) => {
        onWeekChange(parseInt(e.target.value, 10));
    });

    document.getElementById('jump-to-today-btn')?.addEventListener('click', jumpToToday);
}

/**
 * Year and week selection, week bar and day bar matching the shown week
 */
function renderNavigation() {
    renderYearDropdown();
    renderWeekDropdown();
    renderWeekList();
    renderDayList();
}

export function initializeNavigation() {
    bindNavigation();
    renderNavigation();
}

export { renderNavigation, renderDayList };
