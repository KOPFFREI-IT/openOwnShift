/**
 * Public holidays: helpers
 *
 * - holidays loaded per year and holidayOn()
 * - settings for work on holidays and the state
 * - short badge for the day header of the planner
 */

import { api } from '../../core/api.js';
import { escapeHtml, escapeAttr, getMondayOfWeek } from '../../core/utils.js';
import { t } from '../../core/i18n.js';

// Loaded holidays (date => holiday), loaded per year
let holidayCache = {};
const loadedYears = new Set();

// Global setting: is there work on public holidays?
let workOnHolidays = true;
// Global setting: state for regional holidays
let configuredState = null;
// Start of the free half of a half public holiday (setting shifts.half_holiday_free_from)
let halfHolidayFreeFrom = '12:00';

/**
 * Sets the global setting for work on public holidays
 * @param {boolean} enabled - whether there is work on public holidays
 */
export function updateWorkOnHolidaysConfig(enabled) {
    workOnHolidays = enabled;
}

/**
 * Returns the global setting for work on public holidays
 * @returns {boolean} whether there is work on public holidays
 */
export function getWorkOnHolidaysConfig() {
    return workOnHolidays;
}

/**
 * Sets the start of the free half of a half public holiday
 * @param {string} time - HH:MM; empty keeps the default 12:00
 */
export function updateHalfHolidayFreeFrom(time) {
    halfHolidayFreeFrom = time || '12:00';
}

/**
 * Whether the holiday rules apply to a shift starting at `startTime`: always on
 * a full holiday, on a half holiday only from its free half on (same rule as
 * PublicHolidayService::appliesToShift on the server)
 * @param {Object} holiday - entry from holidayOn()
 * @param {string} startTime - HH:MM or HH:MM:SS
 * @returns {boolean}
 */
export function holidayAppliesToShift(holiday, startTime) {
    return !holiday.half_day || String(startTime || '').slice(0, 5) >= halfHolidayFreeFrom;
}

/**
 * Sets the configured state
 * @param {string|null} state - state code (e.g. "BY", "NW")
 * @param {boolean} clearCache - clear the cache (default false on the first load)
 */
export function updateStateConfig(state, clearCache = false) {
    const hasChanged = configuredState !== state;
    configuredState = state;
    // Clear the cache only if asked to and the value really changed (not on the first load)
    if (clearCache && hasChanged) {
        clearHolidayCache();
    }
}

/**
 * Loads the holidays of a year into the cache (once per year)
 * @param {number} year
 */
async function loadYear(year) {
    if (loadedYears.has(year)) return;
    try {
        // The server applies the state itself
        const result = await api.get(`public-holidays/range?from=${year}-01-01&to=${year}-12-31`);
        if (result?.by_date) {
            holidayCache = { ...holidayCache, ...result.by_date };
            loadedYears.add(year);
        }
    } catch (error) {
        console.error('Failed to load public holidays:', error);
    }
}

/**
 * Loads the holidays for a calendar week (both years if it spans the turn of the year)
 * @param {number} year - ISO year
 * @param {number} week - calendar week
 */
export async function loadHolidaysForWeek(year, week) {
    const monday = getMondayOfWeek(year, week);
    const sunday = new Date(monday);
    sunday.setDate(sunday.getDate() + 6);
    await loadYear(monday.getFullYear());
    await loadYear(sunday.getFullYear());
}

/**
 * Loads the holidays of the calendar years `fromYear` to `toYear`
 */
export async function loadHolidaysForYears(fromYear, toYear) {
    for (let year = fromYear; year <= toYear; year++) {
        await loadYear(year);
    }
}

/**
 * The public holiday on a date (synchronous, from the cache)
 * @param {string} date - date (YYYY-MM-DD)
 * @returns {Object|null} holiday or null
 */
export function holidayOn(date) {
    return holidayCache[date] || null;
}

/** After changes to holidays or the state: reload on the next access */
export function clearHolidayCache() {
    holidayCache = {};
    loadedYears.clear();
}

/**
 * Shorter holiday badge for the day header
 * @param {Object} holiday - public holiday
 * @returns {string} HTML
 */
export function formatHolidayBadgeShort(holiday) {
    if (!holiday) return '';

    // Shorten the name for display
    let shortName = holiday.name;
    if (shortName.length > 15) {
        // Short forms of long holiday names. The keys are not interface texts
        // but stored data: the names as seeded by migrations/001_schema.sql and
        // delivered by feiertage-api.de (public_holidays has no other stable key).
        // A name that is not listed (renamed, other language) is cut off instead.
        const abbrevs = {
            'Christi Himmelfahrt': t('ui_holidays.short_ascension'),
            'Tag der Deutschen Einheit': t('ui_holidays.short_unity_day'),
            'Heilige Drei Könige': t('ui_holidays.short_epiphany'),
            'Mariä Himmelfahrt': t('ui_holidays.short_assumption'),
            '1. Weihnachtstag': t('ui_holidays.short_christmas_1'),
            '2. Weihnachtstag': t('ui_holidays.short_christmas_2')
        };
        shortName = abbrevs[holiday.name] || holiday.name.substring(0, 12) + '...';
    }

    const badgeClass = holiday.half_day ? 'feiertag-badge-small feiertag-halb' : 'feiertag-badge-small';
    return `<span class="${badgeClass}" title="${escapeAttr(holiday.name)}">${escapeHtml(shortName)}</span>`;
}
