/**
 * Display views as HTML: in house, today, week, plus notes, header widgets
 * and the footer. The data comes from /display/data.
 */

import { escapeAttr, escapeHtml, formatLocalDate, safeColor } from '../core/utils.js';
import { t, tHtml } from '../core/i18n.js';

function empty(icon, text) {
    return `
        <div class="empty-state">
            <div class="empty-state-icon">${icon}</div>
            <div class="empty-state-text">${text}</div>
        </div>
    `;
}

/** Announcements, week notes and today's day notes above the view */
export function notesBanner(notes) {
    const todayDate = formatLocalDate(new Date());
    const announcements = notes.filter(n => n.kind === 'announcement');
    const weekNotes = notes.filter(n => n.kind === 'week_note');
    const dayNotes = notes.filter(n => n.kind === 'day_note' && n.date === todayDate);
    if (!announcements.length && !weekNotes.length && !dayNotes.length) {
        return '';
    }

    const note = (n, cssClass, icon) => `
        <div class="display-notiz ${cssClass}">
            <span class="notiz-icon">${icon}</span>
            <span class="notiz-content"><strong>${escapeHtml(n.title)}</strong>${n.body ? tHtml('ui_display.note_separator') + escapeHtml(n.body) : ''}</span>
        </div>
    `;
    return '<div class="display-notizen-banner">'
        + announcements.map(n => note(n, 'ankuendigung', ['important', 'warning'].includes(n.category) ? '⚠️' : '📢')).join('')
        + weekNotes.map(n => note(n, 'wochennotiz', '📋')).join('')
        + dayNotes.map(n => note(n, 'tagesnotiz', '📝')).join('')
        + '</div>';
}

/** Birthdays, next event and next public holiday in the header */
export function widgets(data, config) {
    const dayMonth = (date) => {
        const [, month, day] = date.split('-');
        return `${day}.${month}.`;
    };
    let html = '';
    if (config.widget_birthdays === '1' && data.birthdays?.length > 0) {
        html += `<div class="widget-item highlight">${tHtml('ui_display.birthday', { names: data.birthdays.map(g => g.short_name).join(', ') })}</div>`;
    }
    const event = data.next_event;
    if (event) {
        const time = event.event_start_time ? ` ${event.event_start_time.substring(0, 5)}` : '';
        html += `<div class="widget-item event">${escapeHtml(event.title)} (${dayMonth(event.date)}${time})</div>`;
    }
    const holiday = data.next_holiday;
    if (config.widget_holiday_countdown === '1' && holiday) {
        html += `<div class="widget-item">${escapeHtml(holiday.name)} (${dayMonth(holiday.date)})</div>`;
    }
    return html;
}

/** Who is in the house right now: shift leads and employees in columns */
export function inHouse(data, config) {
    const { in_house: present } = data;
    if (!present || present.employees.length === 0) {
        return empty('🏢', tHtml('ui_display.nobody_in_house'));
    }
    const leadLabels = config.lead_labels || { plural: t('ui_display.leads_default') };
    const leads = present.employees.filter(e => e.as_lead);
    const employees = present.employees.filter(e => !e.as_lead);

    const person = (e, isLead) => `
        <div class="imhaus-person${isLead ? ' lead' : ''}">
            <div class="imhaus-name">${escapeHtml(e.short_name)}</div>
            <div class="imhaus-info">
                <span class="imhaus-schicht">${escapeHtml(e.shift_name)}</span>
                <span class="imhaus-zeit">${tHtml('ui_display.until', { time: e.end_time })}</span>
            </div>
        </div>
    `;
    const column = (title, people, cssClass = '') => `
        <div class="imhaus-column${cssClass}">
            <div class="imhaus-column-header">${title}</div>
            <div class="imhaus-column-content">${people}</div>
        </div>
    `;

    // At most eight employees per column
    const columns = [];
    for (let i = 0; i < employees.length; i += 8) {
        columns.push(employees.slice(i, i + 8));
    }

    return `
        <div class="imhaus-container">
            <div class="imhaus-header">
                <div class="imhaus-header-title">${tHtml('ui_display.in_house_now')}</div>
                <div class="imhaus-header-count">${present.count === 1
                    ? tHtml('ui_display.person_count_one', { count: present.count })
                    : tHtml('ui_display.person_count_many', { count: present.count })}</div>
            </div>
            <div class="imhaus-columns">
                ${leads.length ? column(escapeHtml(leadLabels.plural), leads.map(e => person(e, true)).join(''), ' leads') : ''}
                ${columns.map((c, i) => column(columns.length === 1 ? tHtml('ui_display.employees') : tHtml('ui_display.employees_column', { number: i + 1 }), c.map(e => person(e, false)).join(''))).join('')}
            </div>
        </div>
    `;
}

/** Variants of a shift group: shift lead first, then by start */
function sortVariants(variants) {
    return variants.sort((a, b) => (b.needs_lead || 0) - (a.needs_lead || 0) || (a.start_time || '').localeCompare(b.start_time || ''));
}

/**
 * Shifts of an area in blocks: a shift group with its variants ({ group }) or
 * a single shift ({ shift }). The blocks follow the order of the shifts (by
 * start), a group at the position of its first variant.
 */
function inBlocks(shifts) {
    const blocks = [];
    const groups = new Map();
    for (const shift of [...shifts].sort((a, b) => (a.start_time || '').localeCompare(b.start_time || ''))) {
        if (!shift.group_id) {
            blocks.push({ shift });
        } else if (groups.has(shift.group_id)) {
            groups.get(shift.group_id).push(shift);
        } else {
            const group = [shift];
            groups.set(shift.group_id, group);
            blocks.push({ group });
        }
    }
    blocks.forEach(block => block.group && sortVariants(block.group));
    return blocks;
}

/** Shift lead and team of a shift as HTML parts */
function staffing(shift, leadClass, employeeClass) {
    const parts = [];
    if (shift.lead) parts.push(`<span class="${leadClass}">${escapeHtml(shift.lead.short_name)}</span>`);
    shift.employees.forEach(e => parts.push(`<span class="${employeeClass}">${escapeHtml(e.short_name)}</span>`));
    return parts;
}

/** Today's shifts per area */
export function today(data) {
    const areas = data.today;
    if (!areas || areas.length === 0) {
        return empty('📋', tHtml('ui_display.no_shifts_today'));
    }

    const team = (shift) => {
        const parts = staffing(shift, 'team-lead', 'team-ma');
        return parts.length ? parts.join('<span class="team-sep">•</span>') : '<span class="team-leer">–</span>';
    };
    const areaCell = (area) =>
        `<div class="heute-bereich" data-style-border-left-color="${escapeAttr(safeColor(area.color))}">${escapeHtml(area.name)}</div>`;

    const rows = areas.flatMap(area => {
        return inBlocks(area.shifts).map(({ group, shift }) => group ? `
                <div class="heute-row heute-row-gruppe">
                    ${areaCell(area)}
                    <div class="heute-schicht">
                        <span class="schicht-name">${escapeHtml(group[0].group_name || group[0].name)}</span>
                    </div>
                    <div class="heute-team heute-team-gruppe">${group.map(v => `
                        <div class="gruppe-variante">
                            <span class="schicht-name-variante">${escapeHtml(v.name)}</span>
                            <span class="schicht-zeit">${escapeHtml(v.start_time)}–${escapeHtml(v.end_time)}</span>
                            <span class="gruppe-team">${team(v)}</span>
                        </div>
                    `).join('')}</div>
                </div>
            ` : `
                <div class="heute-row">
                    ${areaCell(area)}
                    <div class="heute-schicht">
                        <span class="schicht-name">${escapeHtml(shift.name)}</span>
                        <span class="schicht-zeit">${escapeHtml(shift.start_time)}–${escapeHtml(shift.end_time)}</span>
                    </div>
                    <div class="heute-team">${team(shift)}</div>
                </div>
            `);
    }).join('');

    return `<div class="heute-list">${rows}</div>`;
}

/** Hour grid of the week from the actual shift times */
function hourGrid(days) {
    let first = 24, last = 0;
    days.forEach(day => day.areas.forEach(area => area.shifts.forEach(s => {
        const start = parseInt(s.start_time.substring(0, 2), 10);
        const [endHour, endMinute] = s.end_time.split(':').map(Number);
        let end = endMinute > 0 ? endHour + 1 : endHour;
        if (end <= start) end = 24;
        first = Math.min(first, start);
        last = Math.max(last, end);
    })));
    if (first >= last) { first = 6; last = 22; }
    if (last - first < 4) { first = Math.max(0, first - 1); last = Math.min(24, last + 1); }
    return { first, last, columns: last - first };
}

/** Cell of a week table with shifts (groups with their variants) */
function weekCell(shifts) {
    const team = (shift) => {
        const parts = staffing(shift, 'woche-lead', 'woche-ma');
        const staffed = parts.length > 0 || (shift.required_staff === 0 && !shift.needs_lead);
        return staffed ? parts.join(', ') : '–';
    };
    return inBlocks(shifts).map(({ group, shift }) => group ? `
        <div class="woche-cell-gruppe">
            <div class="woche-cell-name">⊟ ${escapeHtml(group[0].group_name || group[0].name)} <span class="woche-cell-zeit">${group.map(v => `${escapeHtml(v.start_time)}–${escapeHtml(v.end_time)}`).join(' / ')}</span></div>
            ${group.map(v => `
                <div class="woche-cell-variante">
                    <div class="woche-cell-name-variante">${escapeHtml(v.name)}</div>
                    <div class="woche-cell-zeit">${escapeHtml(v.start_time)}–${escapeHtml(v.end_time)}</div>
                    <div class="woche-cell-team">${team(v)}</div>
                </div>
            `).join('')}
        </div>
    ` : `
        <div class="woche-cell-schicht">
            <div class="woche-cell-name">${escapeHtml(shift.name)} <span class="woche-cell-zeit">${escapeHtml(shift.start_time)}–${escapeHtml(shift.end_time)}</span></div>
            <div class="woche-cell-team">${team(shift)}</div>
        </div>
    `).join('');
}

/** Table of one day: per area one row per shift block on the hour grid */
function weekDay(day, grid, companyHolidays) {
    const { first, last, columns } = grid;
    const columnFrom = (time) => Math.max(0, Math.min(columns - 1, parseInt(time.substring(0, 2), 10) - first));
    const columnTo = (time, from) => {
        const [h, m] = time.split(':').map(Number);
        let column = (m === 0 ? h - 1 : h) - first;
        // Past midnight: up to the end of the grid
        if (h <= parseInt(from.substring(0, 2), 10) && h < 12) column = columns - 1;
        return Math.max(0, Math.min(columns - 1, column));
    };

    const classes = ['woche-tag-section'];
    if (day.is_today) classes.push('ist-heute');
    const holiday = day.date ? companyHolidays.find(ch => day.date >= ch.start_date && day.date <= ch.end_date) : null;
    if (holiday) classes.push('ist-betriebsferien');
    const title = `<div class="woche-tag-title">${day.weekday_name}, ${day.date_short}${holiday ? ` <span class="bf-badge-display">${escapeHtml(holiday.label)}</span>` : ''}</div>`;

    if (day.areas.length === 0) {
        return `
            <div class="${classes.join(' ')}">
                ${title}
                <div class="woche-leer">${holiday ? escapeHtml(holiday.label) : tHtml('ui_display.no_shifts')}</div>
            </div>
        `;
    }

    const rows = day.areas.map(area => {
        const blocks = inBlocks(area.shifts).map(({ group, shift }) => {
            const shifts = group || [shift];
            const from = shifts.reduce((min, s) => (s.start_time < min ? s.start_time : min), '99:99');
            const to = shifts.reduce((max, s) => (s.end_time > max ? s.end_time : max), '00:00');
            return { shifts, start: columnFrom(from), end: columnTo(to, from) };
        });

        const areaCell = (rowspan) => `<td class="woche-bereich"${rowspan > 1 ? ` rowspan="${rowspan}"` : ''} data-style-border-left-color="${escapeAttr(safeColor(area.color))}">${escapeHtml(area.name)}</td>`;
        const emptyCell = (count) => (count > 0 ? `<td class="woche-cell woche-cell-empty" colspan="${count}"></td>` : '');
        if (blocks.length === 0) {
            return `<tr>${areaCell(1)}${emptyCell(columns)}</tr>`;
        }
        return blocks.map((block, i) => {
            const width = block.end - block.start + 1;
            return '<tr>'
                + (i === 0 ? areaCell(blocks.length) : '')
                + emptyCell(block.start)
                + `<td class="woche-cell woche-cell-filled"${width > 1 ? ` colspan="${width}"` : ''}>${weekCell(block.shifts)}</td>`
                + emptyCell(columns - block.end - 1)
                + '</tr>';
        }).join('');
    }).join('');

    const timeSlots = [
        { label: tHtml('ui_display.slot_early'), from: 0, to: 10 },
        { label: tHtml('ui_display.slot_midday'), from: 10, to: 13 },
        { label: tHtml('ui_display.slot_late'), from: 13, to: 18 },
        { label: tHtml('ui_display.slot_evening'), from: 18, to: 22 },
        { label: tHtml('ui_display.slot_night'), from: 22, to: 24 },
    ].map(slot => {
        const count = Math.min(slot.to, last) - Math.max(slot.from, first);
        return count > 0 ? `<th class="woche-th-slot" colspan="${count}">${slot.label}</th>` : '';
    }).join('');

    return `
        <div class="${classes.join(' ')}">
            ${title}
            <table class="woche-table woche-table-timeline">
                <thead>
                    <tr>
                        <th class="woche-th-bereich" rowspan="2">${tHtml('ui_display.area')}</th>
                        ${timeSlots}
                    </tr>
                    <tr class="woche-hours-row">
                        ${Array.from({ length: columns }, (_, i) => `<th class="woche-th-hour">${first + i}</th>`).join('')}
                    </tr>
                </thead>
                <tbody>${rows}</tbody>
            </table>
        </div>
    `;
}

/**
 * Week view with navigation (buttons with data-action prev-week, next-week, today)
 * @param {{week: number, year: number, isCurrent: boolean}} shown
 */
export function week(data, shown) {
    const days = data.week_plan;
    if (!days || days.length === 0) {
        return empty('📅', tHtml('ui_display.no_week_data'));
    }
    const navigation = `
        <div class="woche-nav">
            <button class="woche-nav-btn" data-action="prev-week" title="${tHtml('ui_display.previous_week')}" aria-label="${tHtml('ui_display.previous_week')}">◀</button>
            <div class="woche-nav-info">
                <span class="woche-nav-kw">${tHtml('ui_display.calendar_week', { week: shown.week })}</span>
                <span class="woche-nav-jahr">${shown.year}</span>
            </div>
            <button class="woche-nav-btn" data-action="next-week" title="${tHtml('ui_display.next_week')}" aria-label="${tHtml('ui_display.next_week')}">▶</button>
            ${shown.isCurrent ? '' : `<button class="woche-nav-btn today" data-action="today" title="${tHtml('ui_display.current_week')}">${tHtml('ui_display.mode_today')}</button>`}
        </div>
    `;
    if (days[0].is_released === false) {
        return `
            <div class="woche-container">
                ${navigation}
                <div class="empty-state">
                    <div class="empty-state-icon">🔒</div>
                    <div class="empty-state-text">${tHtml('ui_display.week_not_released')}</div>
                </div>
            </div>
        `;
    }
    const grid = hourGrid(days);
    const companyHolidays = data.company_holidays_week || [];
    return `
        <div class="woche-container">
            ${navigation}
            <div class="woche-tage">${days.map(day => weekDay(day, grid, companyHolidays)).join('')}</div>
        </div>
    `;
}

/**
 * Footer: absent employees (depending on the settings), time of the data and
 * a notice if the last refresh failed
 * @param {string|null} error
 * @param {Date} dataTime time of the displayed data
 */
export function footer(data, config, error, dataTime) {
    let absent = '';
    if (config.widget_absences === '1' && data.absent?.length > 0) {
        if (config.absences_mode === 'with_type') {
            absent = `<div class="footer-abwesende">${data.absent.map(a => `${escapeHtml(a.short_name)} (${escapeHtml(a.type_name)})`).join(', ')}</div>`;
        } else if (config.absences_mode !== 'off') {
            absent = `<div class="footer-abwesende">${tHtml('ui_display.absent', { names: data.absent.map(a => a.short_name).join(', ') })}</div>`;
        }
    }
    const time = dataTime.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
    const status = error
        ? `<div class="footer-refresh footer-fehler">${tHtml('ui_display.refresh_failed', { reason: error, time })}</div>`
        : `<div class="footer-refresh">${tHtml('ui_display.refreshed', { time })}</div>`;
    return absent + status;
}
