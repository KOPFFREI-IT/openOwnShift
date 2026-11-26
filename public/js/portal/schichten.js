/**
 * Employee portal: my shifts (week, monthly hours, next shift) and the
 * absences tab with the availability rules
 */

import { api } from '../core/api.js';
import { MONTH_NAMES, absenceStatus, escapeAttr, escapeHtml, formatDate, formatLocalDate, formatDays, getMondayOfWeek, isoWeek, isAbsenceEffective, withUnit } from '../core/utils.js';
import { escapeJoin, leadLabel, renderWeekNotesBannerHTML, renderDayNoteHTML, safeColor } from './hilfen.js';
import { createWeekPicker } from './wochenauswahl.js';
import { statusBadge } from '../core/abwesenheitsstatus.js';
import { bindResponses, renderEvent, renderEventsWithoutRelease } from './events.js';
import { t, tHtml } from '../core/i18n.js';

let weekPicker = null;
let weekAbsences = [];
// Count the requests when the week changes: responses for a week already left are dropped
let shiftsRequest = 0;
let hoursRequest = 0;

export function initShifts() {
    weekPicker = createWeekPicker('', () => {
        loadShifts();
        loadMonthlyHours();
    });
    bindResponses(document.getElementById('shifts-container'));
    loadNextShift();
}

/**
 * Next own shift from now on, independent of the displayed week: from this
 * and the next calendar week, as far as released
 */
async function loadNextShift() {
    const today = new Date();
    const inOneWeek = new Date(today.getTime() + 7 * 24 * 60 * 60 * 1000);
    try {
        const weeks = await Promise.all([today, inOneWeek].map(isoWeek).map(({ year, week }) =>
            api.get(`portal/shifts?year=${year}&week=${week}`, { showErrors: false })
        ));
        updateNextShift(weeks.flatMap((w) => (w.is_released ? w.shifts : [])));
    } catch (error) {
        if (error.status !== 401) console.error('Failed to load the next shift:', error);
    }
}

export async function loadShifts() {
    const container = document.getElementById('shifts-container');
    container.innerHTML = `<div class="loading"><div class="spinner"></div><div class="loading-text">${tHtml('ui_portal.shifts_loading')}</div></div>`;
    const request = ++shiftsRequest;

    weekPicker.updateDisplay();
    const { year, week } = weekPicker.current;
    const now = isoWeek(new Date());
    document.getElementById('week-stats-label').textContent =
        year === now.year && week === now.week ? t('ui_portal.this_week') : t('ui_portal.week_label', { week, year });

    // Own absences of the displayed week, past ones included
    const monday = getMondayOfWeek(year, week);
    const sunday = new Date(monday);
    sunday.setDate(sunday.getDate() + 6);
    const weekAbsencesUrl = `leave/requests/mine?from=${formatLocalDate(monday)}&to=${formatLocalDate(sunday)}`;

    try {
        // Absences and notes are extras: errors there do not block the shifts
        const [weekInfo, absences, data, notes] = await Promise.all([
            api.get(`weeks/${year}/${week}`, { showErrors: false }),
            api.get(weekAbsencesUrl, { showErrors: false }).catch(() => null),
            api.get(`portal/shifts?year=${year}&week=${week}`, { showErrors: false }),
            api.get(`messages/schedule?year=${year}&week=${week}`, { showErrors: false }).catch(() => [])
        ]);
        if (request !== shiftsRequest) return;

        // Only effective absences mark days (getAbsenceForDate)
        weekAbsences = absences ? absences.filter(isAbsenceEffective) : [];

        if (!data.is_released) {
            document.getElementById('hours-week').textContent = '-';
            document.getElementById('shifts-week').textContent = '-';

            container.innerHTML = renderWeekNotesBannerHTML(notes) + `
                <div class="no-shifts">
                    <div class="no-shifts-icon">🔒</div>
                    <div class="no-shifts-title">${tHtml('ui_portal.week_not_released')}</div>
                    <div class="u-muted">${tHtml('ui_portal.week_not_published')}</div>
                </div>
            ` + renderEventsWithoutRelease(notes);
            return;
        }

        document.getElementById('hours-week').textContent = t('ui_portal.hours', { hours: data.total_hours.toFixed(1) });
        document.getElementById('shifts-week').textContent = withUnit(data.shifts.length, t('ui_portal.shift_singular'), t('ui_portal.shift_plural'));

        // The days of the week come from the backend
        renderShifts(data.shifts, weekInfo.dates, notes);
    } catch (error) {
        if (error.status === 401 || request !== shiftsRequest) return;
        console.error('Failed to load shifts:', error);
        container.innerHTML = `<div class="no-shifts"><div class="no-shifts-icon">⚠️</div><div>${tHtml('ui_portal.shifts_error')}</div></div>`;
    }
}

export async function loadMonthlyHours() {
    const monthLabel = document.getElementById('month-stats-label');
    const hoursMonth = document.getElementById('hours-month');
    const monthDetail = document.getElementById('month-stats-detail');
    const monthCard = document.getElementById('month-stats-card');
    const request = ++hoursRequest;

    try {
        // The Thursday of the displayed calendar week decides the month
        const { year: weekYear, week } = weekPicker.current;
        const thursday = getMondayOfWeek(weekYear, week);
        thursday.setDate(thursday.getDate() + 3);
        const month = thursday.getMonth() + 1;
        const year = thursday.getFullYear();

        monthLabel.textContent = MONTH_NAMES[month - 1];

        const data = await api.get(`portal/monthly-stats?month=${month}&year=${year}`, { showErrors: false });
        if (request !== hoursRequest) return;

        const utilization = data.utilization_percent || 0;
        hoursMonth.textContent = t('ui_portal.hours', { hours: data.actual_hours?.toFixed(1) || 0 });

        const diff = (data.actual_hours || 0) - (data.target_hours || 0);
        const diffText = t('ui_portal.hours', { hours: diff >= 0 ? `+${diff.toFixed(1)}` : diff.toFixed(1) });
        monthDetail.textContent = t('ui_portal.month_detail', { target: data.target_hours?.toFixed(1) || 0, diff: diffText });

        let level = 'utilization-ok';
        if (utilization < 85 || utilization > 115) {
            level = 'utilization-off';
        } else if (utilization < 95 || utilization > 105) {
            level = 'utilization-warn';
        }
        hoursMonth.classList.remove('utilization-ok', 'utilization-warn', 'utilization-off');
        hoursMonth.classList.add(level);

        const hours = (value) => t('ui_portal.hours', { hours: formatDays(value) });
        // Target = contract hours of the month − absences − public holidays
        monthCard.title = `${t('ui_portal.month_tooltip_title', { month: MONTH_NAMES[month - 1], year })}\n` +
            `${t('ui_portal.month_tooltip_planned', { hours: hours(data.actual_hours) })}\n` +
            `${t('ui_portal.month_tooltip_contract', {
                days: formatDays(data.working_day_count), per_day: hours(data.hours_per_day), hours: hours(data.contract_hours)
            })}\n` +
            (data.absence_hours > 0 ? `${t('ui_portal.month_tooltip_absent', { hours: hours(data.absence_hours) })}\n` : '') +
            (data.holiday_hours > 0 ? `${t('ui_portal.month_tooltip_holidays', { hours: hours(data.holiday_hours) })}\n` : '') +
            `${t('ui_portal.month_tooltip_target', { hours: hours(data.target_hours) })}\n` +
            `${t('ui_portal.month_tooltip_utilization', { percent: formatDays(utilization) })}\n\n` +
            t('ui_portal.month_tooltip_hint');
    } catch (error) {
        if (error.status === 401 || request !== hoursRequest) return;
        console.error('Failed to load the monthly hours:', error);
        hoursMonth.textContent = '-';
        monthDetail.textContent = t('ui_portal.not_available');
    }
}

// Only effective absences mark a day as absent
function getAbsenceForDate(dateStr) {
    return weekAbsences.find(absence => isAbsenceEffective(absence) &&
        dateStr >= absence.start_date && dateStr <= absence.end_date);
}

function renderShifts(shifts, weekDates, notes = []) {
    const container = document.getElementById('shifts-container');

    const portalNotes = notes.filter(n => n.show_in_portal);

    if (shifts.length === 0 && weekAbsences.length === 0 && portalNotes.length === 0) {
        container.innerHTML = `<div class="no-shifts"><div class="no-shifts-icon">🗓️</div><div>${tHtml('ui_portal.no_shifts_week')}</div></div>`;
        return;
    }

    const shiftsByDate = {};
    shifts.forEach(shift => {
        (shiftsByDate[shift.date] ||= []).push(shift);
    });

    let html = renderWeekNotesBannerHTML(notes);

    for (let i = 0; i < 7; i++) {
        const dayInfo = weekDates[i];
        const dateStr = dayInfo.date;
        const dayShifts = shiftsByDate[dateStr] || [];
        const absence = getAbsenceForDate(dateStr);
        const dayNotes = notes.filter(n => n.kind === 'day_note' && n.date === dateStr && n.show_in_portal);
        const dayEvents = notes.filter(n => n.kind === 'event' && n.date === dateStr && n.show_in_portal);

        html += `
            <div class="day-section">
                <div class="day-header${absence ? ' is-absent' : ''}">
                    <div>
                        <div class="day-date">${escapeHtml(dayInfo.date_short)}</div>
                        <div class="day-name">${escapeHtml(dayInfo.weekday_name)}</div>
                    </div>
                    ${dayShifts.length > 0 ? `<div class="shift-badge">${dayShifts.length > 1
                        ? tHtml('ui_portal.shift_count_many', { count: dayShifts.length })
                        : tHtml('ui_portal.shift_count_one', { count: dayShifts.length })}</div>` : ''}
                </div>
                <div class="shift-list">
        `;

        html += dayNotes.map(note => renderDayNoteHTML(note)).join('');

        html += dayEvents.map(renderEvent).join('');

        if (absence) {
            html += `
                <div class="day-absence" data-style-border-left-color="${escapeAttr(safeColor(absence.type_color))}">
                    <div class="day-absence-type">
                        ${escapeHtml(absence.type_name)}
                    </div>
                    <div class="day-absence-dates">
                        ${formatDate(absence.start_date)} - ${formatDate(absence.end_date)}
                    </div>
                    ${absence.note ? `<div class="day-absence-note">${escapeHtml(absence.note)}</div>` : ''}
                </div>
            `;
        }

        if (dayShifts.length === 0) {
            if (!absence) {
                html += `<div class="day-no-shift">${tHtml('ui_portal.no_shift')}</div>`;
            }
        } else {
            html += renderDayShifts(dayShifts, absence);
        }

        html += `
                </div>
            </div>
        `;
    }

    container.innerHTML = html;
}

function renderDayShifts(dayShifts, absence) {
    let html = '';
    const rendered = new Set();
    dayShifts.forEach(shift => {
        if (rendered.has(shift.shift_id)) return;
        rendered.add(shift.shift_id);

        if (shift.group_id && shift.other_variants && shift.other_variants.length > 0) {
            html += renderShiftGroup(shift, absence);
            return;
        }

        let teamInfo = '';
        if (Number(shift.as_lead)) {
            teamInfo += `<div class="shift-team">
                <strong class="shift-team-lead">${tHtml('ui_portal.you_are_lead', { lead: leadLabel() })}</strong>
            </div>`;
        } else if (shift.lead_name) {
            teamInfo += `<div class="shift-team u-muted">
                <strong class="shift-team-lead">${tHtml('ui_portal.lead_label', { lead: leadLabel() })}</strong> ${escapeHtml(shift.lead_name)}
            </div>`;
        }
        if (shift.colleagues && shift.colleagues.length > 0) {
            teamInfo += `<div class="shift-team u-muted">
                <strong>${tHtml('ui_portal.with')}</strong> ${escapeJoin(shift.colleagues)}
            </div>`;
        }

        html += `
            <div class="shift-item${absence ? ' is-absent' : ''}">
                <div class="shift-info">
                    <div class="shift-time">${escapeHtml(shift.start_time)} - ${escapeHtml(shift.end_time)}</div>
                    <div class="shift-details">
                        <span>${escapeHtml(shift.name)}</span>
                        <span>•</span>
                        <span>${escapeHtml(shift.area_name)}</span>
                        <span>•</span>
                        <span>${tHtml('ui_portal.hours', { hours: shift.hours })}</span>
                    </div>
                    ${teamInfo}
                </div>
            </div>
        `;
    });
    return html;
}

// Shift group: the own variant together with the other variants of the group
function renderShiftGroup(shift, absence) {
    const allVariants = [
        { name: shift.name, start_time: shift.start_time, end_time: shift.end_time, lead: shift.lead_name, employees: shift.colleagues || [], isOwn: true },
        ...shift.other_variants.map(v => ({ ...v, isOwn: false }))
    ].sort((a, b) => a.start_time.localeCompare(b.start_time));

    const times = allVariants.map(v => `${v.start_time}–${v.end_time}`).join(' / ');

    let html = `
        <div class="shift-item shift-group${absence ? ' is-absent' : ''}">
            <div class="shift-group-header">
                <div class="shift-group-title">⊟ ${escapeHtml(shift.group_name || shift.name)} <span class="group-times">${escapeHtml(times)}</span></div>
                <div class="shift-details">
                    <span>${escapeHtml(shift.area_name)}</span>
                    <span>•</span>
                    <span>${tHtml('ui_portal.hours', { hours: shift.hours })}</span>
                </div>
            </div>
    `;

    allVariants.forEach(v => {
        const leadHtml = v.lead ? `<div class="shift-variant-line"><strong class="shift-team-lead">${tHtml('ui_portal.lead_label', { lead: leadLabel() })}</strong> ${escapeHtml(v.lead)}</div>` : '';
        const employeeNames = v.employees || [];
        const employeesHtml = employeeNames.length > 0 ? `<div class="shift-variant-line"><strong>${tHtml('ui_portal.with')}</strong> ${escapeJoin(employeeNames)}</div>` : '';
        const ownMarker = v.isOwn ? ` <span class="own-variant-marker">${tHtml('ui_portal.own_variant')}</span>` : '';
        const varName = v.name ? `<div class="variant-name">${escapeHtml(v.name)}</div>` : '';

        html += `
            <div class="shift-variant${v.isOwn ? ' is-own' : ''}">
                ${varName}
                <div class="shift-variant-time">${escapeHtml(v.start_time)} – ${escapeHtml(v.end_time)}${ownMarker}</div>
                ${leadHtml}
                ${employeesHtml}
            </div>
        `;
    });

    return html + '</div>';
}

function updateNextShift(shifts) {
    const now = new Date();
    // Local date (not UTC)
    const today = formatLocalDate(now);
    const currentTime = now.getHours() * 60 + now.getMinutes();

    let nextShift = null;
    for (const shift of shifts) {
        const [hours, minutes] = shift.start_time.split(':').map(Number);
        const shiftTime = hours * 60 + minutes;

        if (shift.date > today || (shift.date === today && shiftTime > currentTime)) {
            if (!nextShift || shift.date < nextShift.date) {
                nextShift = shift;
            }
        }
    }

    if (nextShift) {
        document.getElementById('next-shift-time').textContent = nextShift.start_time;
        document.getElementById('next-shift-date').textContent = `${formatDate(nextShift.date)} • ${nextShift.area_name}`;
    } else {
        document.getElementById('next-shift-time').textContent = '-';
        document.getElementById('next-shift-date').textContent = t('ui_portal.no_upcoming_shift');
    }
}

export async function loadAbsences() {
    const container = document.getElementById('absence-list');
    container.innerHTML = `<div class="loading"><div class="spinner"></div><div class="loading-text">${tHtml('ui_portal.absences_loading')}</div></div>`;

    loadAvailabilityRules();

    try {
        const absences = await api.get('portal/absences', { showErrors: false });

        if (absences.length === 0) {
            container.innerHTML = `<div class="no-shifts"><div class="no-shifts-icon">✅</div><div>${tHtml('ui_portal.no_absences')}</div></div>`;
            return;
        }

        container.innerHTML = absences.map(absence => {
            // Approved ones without a badge, pending and cancellation requests with one
            const badge = absenceStatus(absence) === 'approved' ? '' : `<span class="absence-status">${statusBadge(absence)}</span>`;
            return `
                <div class="absence-card">
                    <div class="absence-indicator" data-style-background-color="${escapeAttr(safeColor(absence.type_color))}"></div>
                    <div class="absence-content">
                        <div class="absence-type">${escapeHtml(absence.type_name)}${badge}</div>
                        <div class="absence-dates">
                            ${formatDate(absence.start_date)} - ${formatDate(absence.end_date)}
                        </div>
                        ${absence.note ? `<div class="absence-note">${escapeHtml(absence.note)}</div>` : ''}
                    </div>
                </div>
            `;
        }).join('');
    } catch (error) {
        if (error.status === 401) return;
        console.error('Failed to load absences:', error);
        container.innerHTML = `<div class="no-shifts"><div class="no-shifts-icon">⚠️</div><div>${tHtml('ui_portal.absences_error')}</div></div>`;
    }
}

async function loadAvailabilityRules() {
    const container = document.getElementById('employee-regeln-list');

    try {
        const rules = await api.get('portal/availability-rules', { showErrors: false });

        if (rules.length === 0) {
            container.innerHTML = `<div class="no-shifts is-compact"><div class="no-shifts-icon">✓</div><div>${tHtml('ui_portal.no_rules')}</div></div>`;
            return;
        }

        container.innerHTML = rules.map(rule => {
            const isHard = rule.strictness === 'hard';
            const icon = isHard ? '⚠️' : 'ℹ️';
            const availabilityIcon = rule.only_available ? '✅' : '❌';
            const availabilityText = rule.only_available ? tHtml('ui_portal.rule_only_available') : tHtml('ui_portal.rule_not_available');

            let validityText = t('ui_portal.rule_unlimited');
            if (rule.valid_from || rule.valid_until) {
                const from = rule.valid_from ? formatDate(rule.valid_from) : '∞';
                const until = rule.valid_until ? formatDate(rule.valid_until) : '∞';
                validityText = `${from} - ${until}`;
            }

            let timeText = '';
            if (rule.kind === 'time_window' && rule.start_time && rule.end_time) {
                timeText = ` · ${rule.start_time}-${rule.end_time}`;
            }

            return `
                <div class="rule-card ${isHard ? 'is-hard' : 'is-soft'}">
                    <div class="rule-title">
                        ${icon} ${escapeHtml(rule.description || t('ui_portal.rule_default_name'))}
                        <span class="rule-strictness">(${isHard ? tHtml('ui_portal.rule_hard') : tHtml('ui_portal.rule_soft')})</span>
                    </div>
                    <div class="rule-detail">
                        ${escapeHtml(rule.weekdays_display)}${escapeHtml(timeText)} · ${availabilityIcon} ${availabilityText}
                    </div>
                    <div class="rule-validity">
                        ${tHtml('ui_portal.rule_valid', { period: validityText })}
                    </div>
                </div>
            `;
        }).join('');
    } catch (error) {
        if (error.status === 401) return;
        console.error('Failed to load availability rules:', error);
        container.innerHTML = `<div class="no-shifts is-compact"><div class="no-shifts-icon">⚠️</div><div>${tHtml('ui_portal.rules_error')}</div></div>`;
    }
}
