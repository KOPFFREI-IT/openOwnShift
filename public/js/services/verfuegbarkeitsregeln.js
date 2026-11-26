/**
 * Evaluates an employee's availability rules for a shift. Same rules as the
 * server (api/services/AvailabilityRules.php); the other checks of an
 * assignment are in smartshifts/helpers.js.
 */

import { data } from '../core/data.js';
import { parseLocalDate, weekdayIndex, weekdayName } from '../core/utils.js';
import { t } from '../core/i18n.js';

/**
 * Readable summary of a rule
 */
export function getRuleSummary(rule) {
    let summary = '';

    const weekdayList = rule.weekdays ? rule.weekdays.split(',').map(w => w.trim()) : [];
    const weekdayNames = weekdayList.map(wt => (/^[1-7]$/.test(wt) ? weekdayName(wt) : undefined)).join(', ');

    if (rule.kind === 'weekday') {
        summary = weekdayNames;
    } else if (rule.kind === 'time_window') {
        summary = t('ui_rules.summary_time_window', { days: weekdayNames, from: rule.start_time, to: rule.end_time });
    }

    return summary;
}

const DAY = 1440;

/** "HH:MM" as minutes since midnight, empty = null */
function minutes(time) {
    const parts = /^(\d{1,2}):(\d{2})/.exec(String(time ?? ''));
    return parts ? Number(parts[1]) * 60 + Number(parts[2]) : null;
}

/** [start, end) in minutes since midnight; the end may fall on the next day */
function interval(from, to) {
    const start = minutes(from);
    const end = minutes(to);
    if (start === null || end === null) return null;
    return [start, end <= start ? end + DAY : end];
}

/** ISO weekday (1-7) `offset` days after `day` */
const weekdayWithOffset = (day, offset) => (day - 1 + offset + 7) % 7 + 1;

/**
 * Time windows of the rule on the previous day, the shift day and the next
 * day, as far as these are rule days, on the shift day's time axis (merged,
 * sorted)
 */
function windows(rule, days, day) {
    const w = interval(rule.start_time, rule.end_time);
    if (!w) return [];
    const result = [];
    for (const offset of [-1, 0, 1]) {
        if (!days.includes(weekdayWithOffset(day, offset))) continue;
        const shifted = [w[0] + offset * DAY, w[1] + offset * DAY];
        const last = result[result.length - 1];
        if (last && shifted[0] <= last[1]) last[1] = Math.max(last[1], shifted[1]);
        else result.push(shifted);
    }
    return result;
}

/** Does the shift overlap one of the time windows? */
function overlapsWindow(shift, list) {
    return list.some(([start, end]) => shift[0] < end && shift[1] > start);
}

/** Does the part of the shift that falls on rule days lie entirely within the time windows? */
function onlyWithinWindows(shift, list, days, day) {
    return [0, 1].every(offset => {
        if (!days.includes(weekdayWithOffset(day, offset))) return true;
        const start = Math.max(shift[0], offset * DAY);
        const end = Math.min(shift[1], (offset + 1) * DAY);
        return start >= end || list.some(([from, to]) => start >= from && end <= to);
    });
}

/**
 * Checks availability rules for a shift on a date. Times lie on an axis
 * starting at midnight of the shift day: shifts and time windows across
 * midnight reach into the next day. All-day rules (kind 'weekday') apply to
 * the day the shift starts.
 * @returns {{hard: string[], soft: string[]}} messages of the violated rules
 */
function checkRules(rules, date, timeFrom, timeTo) {
    const violations = { hard: [], soft: [] };
    const day = weekdayIndex(parseLocalDate(date)) + 1;
    const shift = interval(timeFrom, timeTo);

    rules
        .filter(r => r.active == 1)
        .filter(r => !(r.valid_from && date < r.valid_from) && !(r.valid_until && date > r.valid_until))
        .forEach(rule => {
            const days = rule.weekdays ? String(rule.weekdays).split(',').map(w => parseInt(w.trim(), 10)) : [];
            const only = rule.only_available == 1;

            let violated = false;
            if (rule.kind === 'weekday') {
                violated = days.includes(day) ? !only : only;
            } else if (rule.kind === 'time_window' && shift) {
                const list = windows(rule, days, day);
                violated = only ? !onlyWithinWindows(shift, list, days, day) : overlapsWindow(shift, list);
            }

            if (violated) {
                const message = `${getRuleSummary(rule)}${rule.description ? ' (' + rule.description + ')' : ''}`;
                violations[rule.strictness === 'hard' ? 'hard' : 'soft'].push(message);
            }
        });

    return violations;
}

/**
 * Checks an employee's availability rules (synchronous, from the local cache)
 * @returns {Object} { hard: [], soft: [] }
 */
export function checkAvailabilityViolationsSync(employeeId, date, timeFrom, timeTo) {
    return checkRules(data.availabilityRules[employeeId] || [], date, timeFrom, timeTo);
}
