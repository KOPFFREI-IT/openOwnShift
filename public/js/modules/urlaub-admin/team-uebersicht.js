/**
 * Leave management: team overview below an open request
 * (shifts of the requester and absences of colleagues in the period)
 */

import { api } from '../../core/api.js';
import { tHtml } from '../../core/i18n.js';
import { escapeAttr, escapeHtml, isAbsenceEffective, parseLocalDate, safeColor } from '../../core/utils.js';
import { statusText } from '../../core/abwesenheitsstatus.js';

// Selected range (+/- days) per request
const offsetPerRequest = {};

/**
 * Loads the team overview into a request's container. The container has
 * data-antrag-id, data-employee-id, data-von and data-bis.
 */
export async function loadTeamOverview(container) {
    const { antragId: requestId, employeeId, von: from, bis: to } = container.dataset;
    const offsetDays = offsetPerRequest[requestId] ?? 3;

    container.innerHTML = `<div class="urlaub-team-status u-muted">${tHtml('ui_leave.loading_short')}</div>`;

    try {
        const params = new URLSearchParams({
            employee_id: employeeId,
            start_date: from,
            end_date: to,
            exclude_id: requestId,
            offset_days: offsetDays
        });
        const data = await api.get(`/leave/admin/area-absences?${params}`);
        renderTeamOverview(container, data);
    } catch (error) {
        console.error('[LeaveAdmin] Failed to load the team overview:', error);
        container.innerHTML = `<div class="urlaub-team-status u-danger">${tHtml('ui_leave.team_load_error')}</div>`;
    }
}

/** New range from the selection in the overview */
export function switchTeamRange(select) {
    const container = select.closest('.bereich-uebersicht');
    if (!container) return;
    offsetPerRequest[container.dataset.antragId] = parseInt(select.value);
    loadTeamOverview(container);
}

function renderTeamOverview(container, data) {
    const weekdays = ['', tHtml('weekdays.short_1'), tHtml('weekdays.short_2'), tHtml('weekdays.short_3'), tHtml('weekdays.short_4'),
        tHtml('weekdays.short_5'), tHtml('weekdays.short_6'), tHtml('weekdays.short_7')];

    let html = '<div class="urlaub-team">';

    // Header with range selection
    html += `
        <div class="u-flex u-justify-between u-items-center u-mb-12 u-wrap u-gap-8">
            <div class="u-text-13 u-secondary">
                <strong>${tHtml('ui_leave.team_overview')}</strong>
                ${data.area_names.length > 0 ? ` · ${tHtml('ui_leave.team_areas', { areas: data.area_names.join(', ') })}` : ''}
            </div>
            <div class="u-flex u-items-center u-gap-8 u-text-12">
                <span class="u-muted">${tHtml('ui_leave.period_label')}</span>
                <select data-action="team-zeitraum" class="urlaub-team-select" aria-label="${tHtml('ui_leave.period_label')}">
                    ${[0, 3, 7, 14].map(v => `<option value="${v}" ${data.offset_days === v ? 'selected' : ''}>${tHtml('ui_leave.team_offset_option', { days: v })}</option>`).join('')}
                </select>
            </div>
        </div>
    `;

    const colleagueCount = data.colleague_count;
    const otherCount = data.total_count - colleagueCount;

    // Shift conflicts of the requester
    if (data.shift_count > 0) {
        const shiftDetails = data.planned_shifts.map(s =>
            `${escapeHtml(s.date)}: ${escapeHtml(s.shift_name)}`
        ).join('<br>');

        html += `<div class="urlaub-team-konflikt">
            <div class="urlaub-team-konflikt-titel">
                ${data.shift_count > 1 ? tHtml('ui_leave.team_shifts_planned', { count: data.shift_count }) : tHtml('ui_leave.team_shift_planned', { count: data.shift_count })}
            </div>
            <div class="urlaub-team-konflikt-text">
                ${tHtml('ui_leave.team_shifts_replan')}
            </div>
            <details>
                <summary>${tHtml('ui_leave.show_details')}</summary>
                <div class="urlaub-team-konflikt-schichten">
                    ${shiftDetails}
                </div>
            </details>
        </div>`;
    } else {
        html += `<div class="urlaub-team-ok u-mb-8">
            ${tHtml('ui_leave.team_no_shifts')}
        </div>`;
    }

    // Absences of colleagues
    if (data.total_count === 0) {
        html += `<div class="urlaub-team-ok u-mb-12">
            ${tHtml('ui_leave.team_no_absences')}
        </div>`;
    } else {
        const summaryParts = [];
        if (colleagueCount > 0) {
            const colleagues = colleagueCount > 1
                ? tHtml('ui_leave.team_colleagues', { count: colleagueCount })
                : tHtml('ui_leave.team_colleague', { count: colleagueCount });
            summaryParts.push(tHtml('ui_leave.team_same_area_count').replace('{colleagues}', `<strong class="u-danger">${colleagues}</strong>`));
        }
        if (otherCount > 0) summaryParts.push(tHtml('ui_leave.team_others', { count: otherCount }));

        html += `<div class="u-text-13 u-mb-12">
            ${tHtml('ui_leave.team_absent').replace('{list}', summaryParts.join(', '))}
        </div>`;
    }

    html += renderCalendar(data, weekdays);

    // Legend
    html += `
        <div class="urlaub-team-legende">
            <div class="u-flex u-items-center u-gap-4">
                <span class="urlaub-team-legende-antrag"></span>
                ${tHtml('ui_leave.legend_requested_period')}
            </div>
            <div class="u-flex u-items-center u-gap-4">
                <span class="u-danger">●</span> ${tHtml('ui_leave.same_area')}
            </div>
            <div class="u-flex u-items-center u-gap-4">
                <span class="u-muted">○</span> ${tHtml('ui_leave.other_area')}
            </div>
        </div>
    `;

    html += '</div>';
    container.innerHTML = html;
    // The column count depends on the range (set via CSSOM, not as an inline style)
    const grid = container.querySelector('.urlaub-team-raster');
    if (grid) grid.style.gridTemplateColumns = `140px repeat(${data.calendar_days.length}, minmax(28px, 1fr))`;
}

/** Calendar grid: one row per absent employee, one column per day */
function renderCalendar(data, weekdays) {
    // Highlight request period and weekends: classes ist-antrag, ist-wochenende (css/modules/urlaub.css)
    const dayClasses = (day) => (day.in_request_range ? ' ist-antrag' : (day.weekday >= 6 ? ' ist-wochenende' : ''));

    let html = '<div class="urlaub-scroll-x"><div class="urlaub-team-raster">';

    // Header row: days
    html += '<div class="urlaub-team-kopf">' + tHtml('ui_leave.employee') + '</div>';
    data.calendar_days.forEach(day => {
        const d = parseLocalDate(day.date);

        html += `
            <div class="urlaub-team-tag${dayClasses(day)}">
                <div class="urlaub-team-wt">${weekdays[day.weekday]}</div>
                <div>${d.getDate()}.${d.getMonth() + 1}</div>
            </div>
        `;
    });

    const employeeMap = new Map();
    data.absences.forEach(a => {
        if (!employeeMap.has(a.employee_id)) {
            employeeMap.set(a.employee_id, {
                name: a.employee_name,
                is_colleague: a.is_colleague,
                absences: []
            });
        }
        employeeMap.get(a.employee_id).absences.push(a);
    });

    // Colleagues first, then by name
    const sortedEmployees = Array.from(employeeMap.values()).sort((a, b) => {
        if (a.is_colleague && !b.is_colleague) return -1;
        if (!a.is_colleague && b.is_colleague) return 1;
        return a.name.localeCompare(b.name);
    });

    sortedEmployees.forEach(employee => {
        html += `
            <div class="urlaub-team-name">
                ${employee.is_colleague ? `<span title="${tHtml('ui_leave.same_area')}" class="u-danger">●</span>` : '<span class="u-muted">○</span>'}
                ${escapeHtml(employee.name)}
            </div>
        `;

        data.calendar_days.forEach(day => {
            const absence = employee.absences.find(a => day.date >= a.start_date && day.date <= a.end_date);

            if (absence) {
                // Effective ones solid, open requests faint; overlap with the request period: border
                const classes = (isAbsenceEffective(absence) ? '' : ' ist-offen') + (day.in_request_range ? ' ist-antrag' : '');
                html += `
                    <div class="urlaub-team-abw${classes}" data-style-background-color="${escapeAttr(safeColor(absence.type_color, '#6b7280'))}"
                         title="${tHtml('ui_leave.team_cell_title', { name: employee.name, type: absence.type_name, status: statusText(absence) })}">
                    </div>
                `;
            } else {
                html += `<div class="urlaub-team-leer${dayClasses(day)}"></div>`;
            }
        });
    });

    html += '</div></div>';
    return html;
}
