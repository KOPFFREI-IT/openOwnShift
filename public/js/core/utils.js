/**
 * Core: helper functions used throughout the application
 */

import { data, workingTimeRules } from './data.js';
import { t } from './i18n.js';

export { escapeHtml } from './escape.js';

/**
 * Escapes a string for use in HTML attributes (title, data-*, etc.):
 * double quotes and HTML special characters.
 */
export function escapeAttr(text) {
    if (!text) return '';
    return String(text)
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

/** Time "HH:MM" in minutes since midnight (empty: 0) */
export function timeToMinutes(time) {
    if (!time) return 0;
    const [hours, minutes] = time.split(':').map(Number);
    return hours * 60 + minutes;
}

/** Minutes since midnight as time "HH:MM", across midnight (1470 and -30 give "00:30" and "23:30") */
export function minutesToTime(minutes) {
    const day = 24 * 60;
    const withinDay = ((minutes % day) + day) % day;
    return `${String(Math.floor(withinDay / 60)).padStart(2, '0')}:${String(withinDay % 60).padStart(2, '0')}`;
}

/** Hours for display: whole hours without, otherwise with two decimals ("8", "27,75", "7,50") */
export function formatHours(hours) {
    if (hours % 1 === 0) return String(hours);
    return hours.toFixed(2).replace('.', ',');
}

/** Text of a time range ("09:00 - 12:00"); without end only the start, without start empty */
export function timeRangeText(start, end) {
    if (!start) return '';
    return end ? `${start} - ${end}` : start;
}

/** Duration in minutes, counted on across midnight (22:00-06:00 gives 480) */
export function durationMinutes(start, end) {
    if (!start || !end) return 0;
    const difference = timeToMinutes(end) - timeToMinutes(start);
    return difference < 0 ? difference + 24 * 60 : difference;
}

/** Sum of the breaks in minutes (breaks across midnight included) */
export function breakMinutes(breaks) {
    return (breaks || []).reduce((sum, p) => sum + durationMinutes(p.start_time, p.end_time), 0);
}

/**
 * Hours between two times, safe across midnight: 22:00-06:00 gives +8 h,
 * not -16 h.
 */
export function calculateShiftHours(startTime, endTime) {
    return durationMinutes(startTime, endTime) / 60;
}

/**
 * Formats a Date as local ISO date (YYYY-MM-DD).
 * Do NOT use toISOString(): it returns the UTC date and moves local midnight
 * to the previous day in UTC+1/+2.
 */
export function formatLocalDate(date) {
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

/**
 * Reads 'YYYY-MM-DD' as local midnight. new Date('YYYY-MM-DD') reads UTC and
 * lands on the previous day west of Greenwich.
 */
export function parseLocalDate(date) {
    const [y, m, d] = String(date).split('-').map(Number);
    return new Date(y, m - 1, d);
}

/**
 * Formats a date the German way (DD.MM.YYYY). Date texts of the API
 * ('2026-10-11' or '2026-10-11 14:00:00') are split directly: no time zone
 * offset, and also in Safari, which does not read timestamps with a space.
 */
export function formatDate(dateStr) {
    if (!dateStr) return '';
    const parts = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(dateStr));
    if (parts) return `${parts[3]}.${parts[2]}.${parts[1]}`;
    return new Date(dateStr).toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' });
}

/** Day and month short without leading zeros ("6.10."); Date or 'YYYY-MM-DD' as local date */
export function formatDayMonth(date) {
    const d = date instanceof Date ? date : parseLocalDate(date);
    return `${d.getDate()}.${d.getMonth() + 1}.`;
}

/**
 * Database timestamp ("YYYY-MM-DD HH:MM:SS", UTC) as Date; other formats are
 * passed to Date unchanged
 */
export function parseUtc(timestamp) {
    const text = String(timestamp ?? '');
    return new Date(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(text) ? text.replace(' ', 'T') + 'Z' : text);
}

/**
 * UTC timestamp of the database in local time: "DD.MM.YYYY" or with time
 * "DD.MM.YYYY, HH:MM"; empty for a missing or invalid value
 */
export function formatDateTime(timestamp, { withTime = false, withSeconds = false } = {}) {
    if (!timestamp) return '';
    const d = parseUtc(timestamp);
    if (isNaN(d.getTime())) return '';
    const date = d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' });
    if (!withTime) return date;
    return `${date}, ${d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit', ...(withSeconds ? { second: '2-digit' } : {}) })}`;
}

/** Display names of the weekdays Monday to Sunday; stored are ISO numbers 1 (Monday) to 7 (Sunday) */
export const WEEKDAYS = [t('weekdays.1'), t('weekdays.2'), t('weekdays.3'), t('weekdays.4'), t('weekdays.5'), t('weekdays.6'), t('weekdays.7')];
/** Short forms Monday to Sunday */
export const WEEKDAYS_SHORT = WEEKDAYS.map(day => day.slice(0, 2));
export const MONTH_NAMES = [t('ui_app.month_1'), t('ui_app.month_2'), t('ui_app.month_3'), t('ui_app.month_4'),
    t('ui_app.month_5'), t('ui_app.month_6'), t('ui_app.month_7'), t('ui_app.month_8'),
    t('ui_app.month_9'), t('ui_app.month_10'), t('ui_app.month_11'), t('ui_app.month_12')];

/** Index Monday=0 … Sunday=6 of a Date (getDay counts from Sunday) */
export const weekdayIndex = (date) => (date.getDay() + 6) % 7;

/**
 * Weekday name of a date: Date, 'YYYY-MM-DD' or 'DD.MM.YYYY'. Texts count as
 * local date (new Date('YYYY-MM-DD') would be the previous day west of UTC).
 */
export function getWeekdayNameFromDate(date) {
    return getWeekdayName(toDate(date));
}

/** ISO weekday 1 (Monday) to 7 (Sunday) of a date: Date, 'YYYY-MM-DD' or 'DD.MM.YYYY' */
export function isoWeekday(date) {
    return weekdayIndex(toDate(date)) + 1;
}

/** Display name of an ISO weekday (1 = Monday) */
export const weekdayName = (weekday) => WEEKDAYS[Number(weekday) - 1] ?? '';

function toDate(date) {
    if (date instanceof Date) return date;
    const german = /^(\d{1,2})\.(\d{1,2})\.(\d{4})$/.exec(String(date));
    return german
        ? new Date(Number(german[3]), Number(german[2]) - 1, Number(german[1]))
        : parseLocalDate(String(date).slice(0, 10));
}

/** Weekday name of a Date */
export function getWeekdayName(date) {
    return WEEKDAYS[weekdayIndex(date)];
}

/**
 * Net working hours of an employee in the current week: team and lead
 * assignments, net_hours (after breaks) if available, otherwise gross
 */
export function calculateEmployeeHours(employeeId) {
    return assignmentsOf(employeeId).reduce((sum, e) => sum + shiftHours(e.shift), 0);
}

let _shiftIndex = null;
let _shiftIndexSource = null;
function _getShiftIndex() {
    if (_shiftIndex && _shiftIndexSource === data.shifts) return _shiftIndex;
    _shiftIndex = {};
    for (const s of (data.shifts || [])) {
        _shiftIndex[String(s.id)] = s;
    }
    _shiftIndexSource = data.shifts;
    return _shiftIndex;
}

/**
 * Whether an absence is effective, i.e. the employee is actually absent.
 * Rejected or cancelled requests and open requests ('requested') do not
 * block planning. A missing status counts as approved.
 */
export function isAbsenceEffective(absence) {
    return ['approved', 'cancel_requested'].includes(absenceStatus(absence));
}

/** Status of an absence; without status it counts as approved */
export function absenceStatus(absence) {
    return absence?.status || 'approved';
}

/**
 * Days of an absence: the stored number, without one the working days
 * Monday to Friday of the period
 */
export function absenceDays(absence) {
    const raw = absence?.days;
    const days = Number(raw);
    if (raw !== null && raw !== undefined && raw !== '' && Number.isFinite(days)) {
        return days;
    }
    let workingDays = 0;
    const end = new Date(absence.end_date + 'T00:00:00');
    for (let d = new Date(absence.start_date + 'T00:00:00'); d <= end; d.setDate(d.getDate() + 1)) {
        if (d.getDay() >= 1 && d.getDay() <= 5) workingDays++;
    }
    return workingDays;
}

/** Number of days for display: whole days without, otherwise with one decimal ("2,5") */
export function formatDays(days) {
    const number = Math.round(Number(days) * 10) / 10;
    if (!Number.isFinite(number)) return '0';
    return Number.isInteger(number) ? String(number) : number.toLocaleString('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
}

/** Count with unit in singular or plural: "1 Tag", "2,5 Tage", "3 Schichten" */
export function withUnit(count, singular, plural) {
    return `${formatDays(count)} ${Number(count) === 1 ? singular : plural}`;
}

/**
 * Text to the clipboard; without the Clipboard API (no HTTPS, no focus)
 * through an invisible text field
 * @returns {Promise<boolean>} copied?
 */
export async function copyToClipboard(text) {
    try {
        // eslint-disable-next-line no-restricted-properties -- the one guarded use, with the fallback below
        if (navigator.clipboard && window.isSecureContext) {
            // eslint-disable-next-line no-restricted-properties
            await navigator.clipboard.writeText(text);
            return true;
        }
    } catch { /* fallback below */ }
    const field = document.createElement('textarea');
    field.value = text;
    field.style.position = 'fixed';
    field.style.opacity = '0';
    document.body.appendChild(field);
    field.focus();
    field.select();
    try {
        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        field.remove();
    }
}

/** Safe color value for style attributes (hex only, otherwise the fallback) */
export function safeColor(value, fallback = '#3b82f6') {
    return /^#[0-9a-fA-F]{3,8}$/.test(String(value || '')) ? value : fallback;
}

/**
 * Whether an employee is absent on a date (effective absences only, see
 * isAbsenceEffective)
 * @returns the absence or null
 */
export function hasAbsenceConflict(employeeId, date) {
    return data.weekAbsences.find(a => a.employee_id === employeeId && isAbsenceEffective(a)
        && date >= a.start_date && date <= a.end_date) || null;
}

/**
 * Company holidays on a date
 * @returns the company holiday or null
 */
export function getCompanyHoliday(date) {
    if (!data.weekCompanyHolidays || data.weekCompanyHolidays.length === 0) return null;
    return data.weekCompanyHolidays.find(bf => date >= bf.start_date && date <= bf.end_date) || null;
}

const DAY_MINUTES = 24 * 60;

/** Net hours of a shift (after breaks), otherwise gross from start and end */
export function shiftHours(shift) {
    return parseFloat(shift.net_hours ?? shift.hours)
        || calculateShiftHours(shift.start_time, shift.end_time)
        || 0;
}

/** Date "YYYY-MM-DD" moved by days */
function shiftedDate(date, days) {
    const [year, month, day] = date.split('-').map(Number);
    return formatLocalDate(new Date(year, month - 1, day + days));
}

/**
 * Start and end of a shift on a day in minutes since 1.1.1970, extended
 * across midnight (like AssignmentCheck in the backend)
 */
function timeSpan(date, shift) {
    const [year, month, day] = date.split('-').map(Number);
    const midnight = Date.UTC(year, month - 1, day) / 60000;
    const start = timeToMinutes(shift.start_time);
    let end = timeToMinutes(shift.end_time);
    if (end <= start) end += DAY_MINUTES;
    return { start: midnight + start, end: midnight + end };
}

/**
 * Assignments of a person (team and shift lead), once per shift and day
 * @param {string} personId
 * @param {{schedule?: Object, leads?: Object}} [pending] assignments not saved
 *   yet, in the format of data.schedule / data.scheduleLeads
 * @returns {Array<{date: string, shift: Object, start: number, end: number, team: boolean, lead: boolean}>}
 */
export function assignmentsOf(personId, pending = {}) {
    const index = _getShiftIndex();
    const assignments = new Map();
    const add = (date, shiftId, role) => {
        const shift = index[String(shiftId)];
        if (!shift) return;
        const key = `${date}|${shiftId}`;
        if (!assignments.has(key)) {
            assignments.set(key, { date, shift, ...timeSpan(date, shift), team: false, lead: false });
        }
        assignments.get(key)[role] = true;
    };
    for (const plan of [data.schedule, pending.schedule]) {
        (plan?.[personId] || []).forEach(e => add(e.date, e.shift_id, 'team'));
    }
    for (const leads of [data.scheduleLeads, pending.leads]) {
        Object.entries(leads || {}).forEach(([date, shifts]) => {
            Object.entries(shifts).forEach(([shiftId, leadId]) => {
                if (String(leadId) === String(personId)) add(date, shiftId, 'lead');
            });
        });
    }
    return [...assignments.values()];
}

/** Assignments except the shift being checked on this day */
function otherAssignments(personId, shift, date, pending) {
    return assignmentsOf(personId, pending)
        .filter(e => !(e.date === date && String(e.shift.id) === String(shift.id)));
}

/**
 * Shift that overlaps in time with the new one (team and lead, also across
 * midnight into the previous or next day), otherwise null
 * @param {{schedule?: Object, leads?: Object}} [pending] see assignmentsOf
 */
export function timeConflict(personId, shift, date, pending = {}) {
    if (!shift?.id) return null;
    const span = timeSpan(date, shift);
    return otherAssignments(personId, shift, date, pending)
        .find(e => e.start < span.end && e.end > span.start)?.shift || null;
}

/**
 * Checks the minimum rest period (German working hours act § 5) to the last
 * assignment of the previous day and the first of the next day
 * @returns {Object|null} {violated, actualRestHours, minRestHours, conflictShift, conflictDate, direction}
 */
export function checkRestPeriodViolation(employeeId, newShift, date) {
    if (!workingTimeRules.rest_period_check) return null;
    const minimum = Number(workingTimeRules.rest_period_hours) || 11;
    const span = timeSpan(date, newShift);
    const others = otherAssignments(employeeId, newShift, date);

    const violation = (assignment, gap, direction) => (assignment && gap / 60 < minimum ? {
        violated: true,
        actualRestHours: Math.max(0, gap / 60),
        minRestHours: minimum,
        conflictShift: assignment.shift,
        conflictDate: assignment.date,
        direction
    } : null);

    const previousDay = shiftedDate(date, -1);
    const last = others.filter(e => e.date === previousDay).sort((a, b) => b.end - a.end)[0];
    const nextDay = shiftedDate(date, 1);
    const first = others.filter(e => e.date === nextDay).sort((a, b) => a.start - b.start)[0];
    return violation(last, span.start - last?.end, 'previous')
        || violation(first, first?.start - span.end, 'next');
}

/**
 * Checks the maximum daily working time (German working hours act § 3) with
 * all assignments of the day
 * @returns {Object|null} {violated, actualHours, maxHours, date}
 */
export function checkMaxDailyHours(employeeId, newShift, date) {
    if (!workingTimeRules.max_daily_hours_check) return null;
    const max = workingTimeRules.max_daily_hours || 10;
    const hours = otherAssignments(employeeId, newShift, date)
        .filter(e => e.date === date)
        .reduce((sum, e) => sum + shiftHours(e.shift), shiftHours(newShift));
    return hours > max ? { violated: true, actualHours: hours, maxHours: max, date } : null;
}

/**
 * Checks the maximum weekly working time (German working hours act § 3)
 * @param {Object} [newShift] shift that would be added (preview); does not
 *   count twice if the person already has it on that day
 * @param {string} [date] day of the new shift
 * @returns {Object|null} {violated, actualHours, maxHours}
 */
export function checkMaxWeeklyHours(employeeId, newShift = null, date = null) {
    if (!workingTimeRules.max_weekly_hours_check) return null;
    const max = workingTimeRules.max_weekly_hours || 48;
    const assignments = newShift && date
        ? otherAssignments(employeeId, newShift, date)
        : assignmentsOf(employeeId);
    const hours = assignments.reduce((sum, e) => sum + shiftHours(e.shift), newShift ? shiftHours(newShift) : 0);
    return hours > max ? { violated: true, actualHours: hours, maxHours: max } : null;
}

/**
 * Fills a year selection with the years around the current one
 * @param {HTMLSelectElement|null} select
 * @param {{before?: number, after?: number, selected?: number, append?: boolean}} [options]
 *   years before and after, preselected year; append keeps the existing
 *   options (e.g. "all years") and appends
 */
export function fillYearSelect(select, { before = 2, after = 2, selected, append = false } = {}) {
    if (!select) return;
    const currentYear = new Date().getFullYear();
    if (!append) select.innerHTML = '';
    for (let year = currentYear - before; year <= currentYear + after; year++) {
        const option = document.createElement('option');
        option.value = year;
        option.textContent = year;
        if (year === selected) option.selected = true;
        select.appendChild(option);
    }
}

/**
 * Binds the listeners of an element only once: true on the first call per
 * element (remembered in data-gebunden), false afterwards
 */
export function bindOnce(element) {
    if (!element || element.dataset.gebunden) return false;
    element.dataset.gebunden = '1';
    return true;
}

/** Writes text into a message element and shows it */
export function showText(element, text) {
    element.textContent = text;
    element.hidden = false;
}

/**
 * Generates a unique ID
 * @returns {string} unique ID of the form 'id_timestamp_random'
 */
export function generateId() {
    return 'id_' + Date.now() + '_' + Math.random().toString(36).substr(2, 9);
}

/**
 * Number of ISO calendar weeks of a year (52 or 53): the week of 28 December,
 * which is always in the last week of the year
 */
export function getWeeksInYear(year) {
    return getWeekNumber(new Date(year, 11, 28));
}

/**
 * Calendar week of a date
 */
function getWeekNumber(date) {
    const tempDate = new Date(date.getTime());
    tempDate.setHours(0, 0, 0, 0);
    tempDate.setDate(tempDate.getDate() + 3 - (tempDate.getDay() + 6) % 7);
    const week1 = new Date(tempDate.getFullYear(), 0, 4);
    return 1 + Math.round(((tempDate - week1) / 86400000 - 3 + (week1.getDay() + 6) % 7) / 7);
}

/**
 * ISO calendar week of a date with its year, the year of its Thursday (like
 * PHP date('o')): 01.01.2027 belongs to week 53/2026
 * @returns {{year: number, week: number}}
 */
export function isoWeek(date) {
    const thursday = new Date(date.getFullYear(), date.getMonth(), date.getDate() + 3 - (date.getDay() + 6) % 7);
    return { year: thursday.getFullYear(), week: getWeekNumber(thursday) };
}

/**
 * ISO week moved by `count` weeks (negative: back), across year boundaries
 * and 53-week years
 * @returns {{year: number, week: number}}
 */
export function addWeeks(year, week, count) {
    let y = year;
    let w = week + count;
    while (w < 1) {
        y--;
        w += getWeeksInYear(y);
    }
    while (w > getWeeksInYear(y)) {
        w -= getWeeksInYear(y);
        y++;
    }
    return { year: y, week: w };
}

/**
 * Monday of a calendar week
 */
export function getMondayOfWeek(year, week) {
    const simple = new Date(year, 0, 1 + (week - 1) * 7);
    const dow = simple.getDay();
    const ISOweekStart = simple;
    if (dow <= 4)
        ISOweekStart.setDate(simple.getDate() - simple.getDay() + 1);
    else
        ISOweekStart.setDate(simple.getDate() + 8 - simple.getDay());
    return ISOweekStart;
}
