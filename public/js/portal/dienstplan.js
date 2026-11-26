/**
 * Employee portal: team schedule of the week
 */

import { api } from '../core/api.js';
import { escapeAttr, escapeHtml, formatDate } from '../core/utils.js';
import { tHtml } from '../core/i18n.js';
import { leadLabel, renderWeekNotesBannerHTML, renderDayNoteHTML, safeColor } from './hilfen.js';
import { createWeekPicker } from './wochenauswahl.js';
import { bindResponses, renderEvent, renderEventsWithoutRelease } from './events.js';

let weekPicker = null;
// Counts the requests when the week changes: responses for a week already left are dropped
let requestCount = 0;

export function initSchedule() {
    weekPicker = createWeekPicker('dp-', loadSchedule);
    bindResponses(document.getElementById('dienstplan-container'));
}

export async function loadSchedule() {
    const container = document.getElementById('dienstplan-container');
    container.innerHTML = `<div class="loading"><div class="spinner"></div><div class="loading-text">${tHtml('ui_portal.schedule_loading')}</div></div>`;

    weekPicker.updateDisplay();
    const { year, week } = weekPicker.current;
    const request = ++requestCount;

    try {
        const [data, notes] = await Promise.all([
            api.get(`portal/schedule?year=${year}&week=${week}`, { showErrors: false }),
            api.get(`messages/schedule?year=${year}&week=${week}`, { showErrors: false }).catch(() => [])
        ]);
        if (request !== requestCount) return;

        if (!data.is_released) {
            container.innerHTML = `
                <div class="no-shifts">
                    <div class="no-shifts-icon">🔒</div>
                    <div class="no-shifts-title">${tHtml('ui_portal.week_not_released')}</div>
                    <div class="u-muted">${tHtml('ui_portal.week_not_published')}</div>
                </div>
            ` + renderEventsWithoutRelease(notes);
            return;
        }

        renderSchedule(data, notes);
    } catch (error) {
        if (error.status === 401 || request !== requestCount) return;
        console.error('Failed to load the schedule:', error);
        container.innerHTML = `<div class="no-shifts"><div class="no-shifts-icon">⚠️</div><div>${tHtml('ui_portal.schedule_error')}</div></div>`;
    }
}

function renderEmployees(shift) {
    let html = '';
    if (shift.employees.length < (shift.required_staff || 0)) {
        html += `<div class="dp-ma dp-nicht-besetzt">${tHtml('ui_portal.not_staffed')}</div>`;
    }
    shift.employees.forEach(employee => {
        const ownClass = employee.is_own ? 'dp-ma-own' : '';
        const ownMarker = employee.is_own ? '<span class="dp-own-marker">★</span>' : '';
        html += `<div class="dp-ma ${ownClass}">${ownMarker}${escapeHtml(employee.name)}</div>`;
    });
    return html;
}

function renderShiftCard(shift) {
    const teamMissing = shift.employees.length < (shift.required_staff || 0);
    const leadMissing = shift.needs_lead && !shift.lead;
    const isUnstaffed = teamMissing || leadMissing;
    return `
        <div class="dp-schicht${isUnstaffed ? ' dp-schicht-unbesetzt' : ''}">
            <div class="dp-schicht-info">
                <div class="dp-schicht-name">${escapeHtml(shift.shift_name)}</div>
                <div class="dp-schicht-zeit">${escapeHtml(shift.start_time)} - ${escapeHtml(shift.end_time)}</div>
            </div>
            <div class="dp-mitarbeiter-list">
                ${shift.lead ? `<div class="dp-lead">${tHtml('ui_portal.lead_line', { lead: leadLabel(), name: shift.lead })}</div>` : ''}
                ${renderEmployees(shift)}
            </div>
        </div>
    `;
}

// Variants of a shift group as one block
function renderShiftGroup(shifts) {
    const name = shifts[0].group_name || shifts[0].shift_name;
    const times = shifts.map(s => `${s.start_time}–${s.end_time}`).join(' / ');
    let html = `
        <div class="dp-schicht-gruppe">
            <div class="dp-gruppe-header">
                ⊟ ${escapeHtml(name)} <span class="group-times">${escapeHtml(times)}</span>
            </div>
    `;
    shifts.forEach(shift => {
        const variantName = shift.shift_name ? `<div class="variant-name">${escapeHtml(shift.shift_name)}</div>` : '';
        html += `
            <div class="dp-variante">
                ${variantName}
                <div class="dp-variante-zeit-row">
                    <span class="dp-variante-zeit">${escapeHtml(shift.start_time)} – ${escapeHtml(shift.end_time)}</span>
                </div>
                <div class="dp-mitarbeiter-list">
                    ${shift.lead ? `<div class="dp-lead">${tHtml('ui_portal.lead_line', { lead: leadLabel(), name: shift.lead })}</div>` : ''}
                    ${renderEmployees(shift)}
                </div>
            </div>
        `;
    });
    return html + '</div>';
}

// Shifts of the same group as one block, single shifts as a card
function renderShiftsGrouped(shifts) {
    let out = '';
    const rendered = new Set();
    shifts.forEach(shift => {
        if (rendered.has(shift.shift_id)) return;
        if (shift.group_id) {
            const group = shifts.filter(s => s.group_id === shift.group_id);
            if (group.length > 1) {
                out += renderShiftGroup(group);
                group.forEach(s => rendered.add(s.shift_id));
                return;
            }
        }
        out += renderShiftCard(shift);
        rendered.add(shift.shift_id);
    });
    return out;
}

// One area with the columns early (before 12:00) and late
function renderArea(area) {
    const earlyShifts = area.shifts.filter(s => s.start_time < '12:00');
    const lateShifts = area.shifts.filter(s => s.start_time >= '12:00');

    let html = `
        <div class="dp-bereich">
            <div class="dp-bereich-header" data-style-border-left-color="${escapeAttr(safeColor(area.color, '#6b7280'))}">
                ${escapeHtml(area.name)}
            </div>
            <div class="dp-zeitslots">
    `;

    if (earlyShifts.length > 0 || lateShifts.length > 0) {
        html += '<div class="dp-zeitslot">';
        if (earlyShifts.length > 0) {
            html += `<div class="dp-zeitslot-label">${tHtml('ui_portal.early')}</div>`;
            html += renderShiftsGrouped(earlyShifts);
        }
        html += '</div>';
    }

    if (lateShifts.length > 0) {
        html += '<div class="dp-zeitslot">';
        html += `<div class="dp-zeitslot-label">${tHtml('ui_portal.late')}</div>`;
        html += renderShiftsGrouped(lateShifts);
        html += '</div>';
    }

    return html + `
            </div>
        </div>
    `;
}

function renderSchedule(data, notes = []) {
    const container = document.getElementById('dienstplan-container');
    const portalNotes = notes.filter(n => n.show_in_portal);
    const noShifts = data.shifts_by_day.length === 0 || data.shifts_by_day.every(day => day.areas.length === 0);

    let html = `
        <div class="dp-week-header">
            <div class="dp-week-title">${tHtml('ui_portal.schedule_title', { week: data.week, year: data.year })}</div>
            <div class="dp-week-dates">${formatDate(data.week_start)} - ${formatDate(data.week_end)}</div>
        </div>
    `;

    html += renderWeekNotesBannerHTML(notes);

    if (noShifts && portalNotes.length === 0) {
        html += `<div class="no-shifts"><div class="no-shifts-icon">🗓️</div><div>${tHtml('ui_portal.no_shifts_week')}</div></div>`;
        container.innerHTML = html;
        return;
    }

    data.shifts_by_day.forEach(day => {
        const dayNotes = notes.filter(n => n.kind === 'day_note' && n.date === day.date && n.show_in_portal);
        const events = notes.filter(n => n.kind === 'event' && n.date === day.date && n.show_in_portal);

        // Skip days without shifts and without notes
        if (day.areas.length === 0 && dayNotes.length === 0 && events.length === 0) return;

        html += `
            <div class="dp-day-section">
                <div class="dp-day-header">
                    <span class="dp-day-name">${escapeHtml(day.weekday_name)}</span>
                    <span class="dp-day-date">${escapeHtml(day.date_short)}</span>
                </div>
                ${dayNotes.map(note => renderDayNoteHTML(note, '📝 ')).join('')}
                ${events.map(renderEvent).join('')}
                <div class="dp-day-content">
                    ${day.areas.map(renderArea).join('')}
                </div>
            </div>
        `;
    });

    container.innerHTML = html;
}
