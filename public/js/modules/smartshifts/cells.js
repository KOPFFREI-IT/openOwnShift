/**
 * Planner: cells
 *
 * Rendering of single shift cells and shift groups with their status. The
 * controls carry data-action attributes; zellen-aktionen.js handles the
 * events by delegation on the planner container.
 */

import { data, currentWeek } from '../../core/data.js';
import { smartShiftsState } from '../../core/state.js';
import { escapeHtml, escapeAttr, safeColor, formatLocalDate, parseLocalDate, breakMinutes, isoWeekday } from '../../core/utils.js';
import {
    checkClass,
    compareByCheckClass,
    getAssignmentsForShift,
    getLeadForShift,
    getTeamEmployees,
    getEmployeeWarningsForShift,
    getLeadWarningsForShift,
    getLeadEmployees,
    getShiftAbsenceConflicts
} from './helpers.js';
import {
    isWeekendShiftClient,
    isNightShiftClient
} from '../config/config.js';
import { qualificationById } from '../qualifikationen/qualifikationen.js';
import { renderDayList } from './navigation.js';
import { updateWeekReleaseButton } from './freigabe.js';
import { t, tHtml } from '../../core/i18n.js';

/**
 * Builds an index group_id → [shift, ...], lead variants first, then by
 * start_time. Called once per render pass from renderSmartShifts().
 */
function buildGroupIndex(shifts) {
    const idx = {};
    for (const s of shifts) {
        if (s.group_id) {
            if (!idx[s.group_id]) idx[s.group_id] = [];
            idx[s.group_id].push(s);
        }
    }
    for (const arr of Object.values(idx)) {
        arr.sort((a, b) => (b.needs_lead || 0) - (a.needs_lead || 0) || (a.start_time || '').localeCompare(b.start_time || ''));
    }
    return idx;
}

/**
 * Renders the shifts of a day; grouped shifts are combined into one block.
 */
function renderDayShifts(shifts, date) {
    const rendered = new Set();
    const groupIndex = smartShiftsState.groupIndex || {};
    let html = '';

    for (const shift of shifts) {
        if (rendered.has(String(shift.id))) continue;

        const group = shift.group_id ? groupIndex[shift.group_id] : null;
        if (group && group.length > 1) {
            html += renderShiftGroup(group, date);
            group.forEach(s => rendered.add(String(s.id)));
        } else {
            html += renderShiftCell(shift, date);
            rendered.add(String(shift.id));
        }
    }

    return html;
}

// ============================================
// BUILDING BLOCKS OF THE CELLS
// ============================================

/**
 * Breaks: exact times if defined, otherwise only the minutes
 */
function breaksHtml(shift) {
    if (shift.breaks && shift.breaks.length > 0) {
        const totalMinutes = shift.break_minutes || breakMinutes(shift.breaks);
        const breakTimes = shift.breaks.map(p => `${p.start_time.substring(0, 5)}-${p.end_time.substring(0, 5)}`);
        const breakText = t('ui_planning.cell_break_list', { times: breakTimes.join(', ') });
        return `<span class="cell-pause" title="${tHtml('ui_planning.cell_break_title', { minutes: totalMinutes })}">${escapeHtml(breakText)}</span>`;
    }
    if (shift.break_minutes && shift.break_minutes > 0) {
        return `<span class="cell-pause">${tHtml('ui_planning.cell_break_minutes', { minutes: shift.break_minutes })}</span>`;
    }
    return '';
}

/**
 * Conflict badge (absences, deactivated employees) with details in the tooltip
 */
function conflictBadgeHtml(conflicts) {
    if (conflicts.length === 0) return '';
    const details = conflicts.map(k => `${k.employee_name}: ${k.reason}`).join('\n');
    return `<span class="badge badge-konflikt" title="${escapeAttr(details)}">⚠️ ${conflicts.length}</span>`;
}

/**
 * Option for an employee who is no longer active (deactivated or
 * anonymized) but still assigned
 */
function ghostOption(employeeId) {
    const info = data.scheduleEmployees?.[employeeId];
    const ghostName = info?.name || t('ui_planning.cell_unknown_employee', { id: employeeId });
    const label = info?.anonymized
        ? t('ui_planning.cell_anonymized', { name: ghostName })
        : t('ui_planning.cell_deactivated', { name: ghostName });
    return `<option value="${escapeAttr(employeeId)}" selected class="option-blocked">${escapeHtml(label)}</option>`;
}

// By class (fitting first, blocked last), with the same class those belonging to the area first
function compareBySuitability(a, b) {
    return checkClass(a.info).rank - checkClass(b.info).rank
        || Number(b.info.isQualified) - Number(a.info.isQualified)
        || a.emp.name.localeCompare(b.emp.name);
}

// Last pool assignment before the planned day (later, already planned ones do not count)
const lastAssignmentBefore = (emp, date) => (emp.assignment_dates || []).find(d => d < date) || null;

// Pool: blocked ones last, without an assignment first, then the one longest ago
function comparePool(date) {
    return (a, b) => {
        const rank = Number(checkClass(a.info).rank >= 2) - Number(checkClass(b.info).rank >= 2);
        if (rank) return rank;
        const lastA = lastAssignmentBefore(a.emp, date);
        const lastB = lastAssignmentBefore(b.emp, date);
        if (!lastA && lastB) return -1;
        if (lastA && !lastB) return 1;
        if (!lastA && !lastB) return a.emp.name.localeCompare(b.emp.name);
        return lastA.localeCompare(lastB);
    };
}

function poolInfoText(emp, date, poolKind) {
    const last = lastAssignmentBefore(emp, date);
    if (!last) return poolKind === 'we' ? t('ui_planning.cell_pool_never_weekend') : t('ui_planning.cell_pool_never_night');
    // Distance of the last pool assignment to THIS shift
    const daysAgo = Math.round((parseLocalDate(date) - parseLocalDate(last)) / (1000 * 60 * 60 * 24));
    return t('ui_planning.cell_pool_days_ago', { days: daysAgo });
}

/**
 * Which pool applies to the shift: 'we' for weekend, 'nacht' for night shifts, otherwise null
 */
function poolKindOfShift(shift, date) {
    if (isWeekendShiftClient(date, shift.start_time)) return 'we';
    if (isNightShiftClient(shift.start_time, shift.end_time)) return 'nacht';
    return null;
}

/**
 * Sorted candidates of a shift for the team dropdowns, computed once per
 * cell. For weekend and night shifts the matching pool of the area comes
 * first, then the others.
 */
function teamCandidates(shift, date, poolKind) {
    const allEmployees = smartShiftsState.cachedTeamEmployees || getTeamEmployees();
    const withInfo = (list) => list.map(emp => ({ emp, info: getEmployeeWarningsForShift(emp, shift, date) }));

    if (!poolKind) {
        return { allEmployees, pool: [], others: withInfo(allEmployees).sort(compareBySuitability) };
    }
    const pool = smartShiftsState.poolCache[poolKind][shift.area_id] || [];
    const poolIds = pool.map(m => m.id);
    return {
        allEmployees,
        pool: withInfo(pool).sort(comparePool(date)),
        others: withInfo(allEmployees.filter(emp => !poolIds.includes(emp.id))).sort(compareBySuitability)
    };
}

/**
 * Option of a team dropdown. Icons follow the name so that keyboard
 * navigation in the dropdown works by the first letter.
 */
function teamOption({ emp, info }, slot, poolKind, date) {
    const isAssignedElsewhere = slot.alreadyAssigned.includes(emp.id) && emp.id !== slot.assignedId;
    const icons = isAssignedElsewhere ? '🔄 ' + info.icons : info.icons;
    const warningText = info.warnings.length > 0 ? ' (' + info.warnings.join('; ') + ')' : '';
    const poolInfo = poolKind ? poolInfoText(emp, date, poolKind) : '';
    const displayText = `${emp.name} ${icons}${poolInfo}${warningText}`.trim();

    let cssClass = checkClass(info).cssClass;
    if (isAssignedElsewhere) cssClass = 'option-disabled';
    else if (cssClass === 'option-info' && !poolKind && !info.isQualified) cssClass = 'option-warning';

    const selected = slot.assignedId === emp.id ? 'selected' : '';
    const disabled = isAssignedElsewhere ? 'disabled' : '';
    return `<option value="${escapeAttr(emp.id)}" ${selected} ${disabled} class="${cssClass}">${escapeHtml(displayText)}</option>`;
}

/**
 * Team dropdowns of a shift: at least one, at least the required staff,
 * otherwise the assignments plus a free one
 * @param {string} separatorText - separator line between the pool and the other employees
 */
function teamDropdownsHtml(shift, date, assignments, poolKind, separatorText) {
    const candidates = teamCandidates(shift, date, poolKind);
    const dropdownCount = Math.max(1, shift.required_staff || 0, assignments.length + 1);
    const alreadyAssigned = assignments.map(z => z.employee_id);

    const dropdowns = [];
    for (let i = 0; i < dropdownCount; i++) {
        const assignedId = assignments[i] ? assignments[i].employee_id : null;
        const slot = { assignedId, alreadyAssigned };

        let options = candidates.pool.map(k => teamOption(k, slot, poolKind, date)).join('');
        const others = candidates.others.map(k => teamOption(k, slot, null, date)).join('');
        if (candidates.pool.length && others) {
            options += `<option disabled>${separatorText}</option>`;
        }
        options += others;

        const isGhostAssignment = assignedId && !candidates.allEmployees.some(m => m.id === assignedId);
        if (isGhostAssignment) {
            options = ghostOption(assignedId) + options;
        }

        const removeButton = assignedId
            ? `<button class="btn-remove-assignment" data-action="zuweisung-entfernen" data-slot="${i}" title="${tHtml('ui_planning.cell_remove_assignment')}" aria-label="${tHtml('ui_planning.cell_remove_assignment')}">×</button>`
            : '';

        dropdowns.push(`
            <div class="team-dropdown-wrapper${isGhostAssignment ? ' ghost-assignment' : ''}">
                ${removeButton}
                <select class="team-select${isGhostAssignment ? ' conflict-select' : ''}" data-slot="${i}" aria-label="${tHtml('ui_planning.cell_slot_label', { slot: i + 1 })}">
                    <option value="">${tHtml('ui_planning.cell_choose')}</option>
                    ${options}
                </select>
            </div>
        `);
    }

    return {
        html: dropdowns.join('') || `<span class="zelle-kein-bedarf">${tHtml('ui_planning.cell_no_staff_needed')}</span>`,
        dropdownCount
    };
}

/**
 * Lead part of a shift that needs a lead
 */
function leadHtml(shift, date, lead) {
    if (!shift.needs_lead) return '';

    const leadEmployees = getLeadEmployees();
    const sorted = leadEmployees
        .map(emp => ({ emp, info: getLeadWarningsForShift(emp, shift, date) }))
        .sort(compareByCheckClass);

    let options = sorted.map(({ emp, info }) => {
        const selected = lead && lead.employee_id === emp.id ? 'selected' : '';
        const warningText = info.warnings.length > 0 ? ' (' + info.warnings.join('; ') + ')' : '';
        const displayText = `${emp.name} ${info.icons}${warningText}`.trim();
        return `<option value="${escapeAttr(emp.id)}" ${selected} class="${checkClass(info).cssClass}">${escapeHtml(displayText)}</option>`;
    }).join('');

    const leadGhost = !!(lead && lead.employee_id && !leadEmployees.some(m => m.id === lead.employee_id));
    if (leadGhost) {
        options = ghostOption(lead.employee_id) + options;
    }

    const removeLeadButton = (lead && lead.employee_id)
        ? `<button class="btn-remove-assignment" data-action="lead-entfernen" title="${tHtml('ui_planning.cell_remove_lead')}" aria-label="${tHtml('ui_planning.cell_remove_lead')}">×</button>`
        : '';

    return `
        <div class="cell-lead">
            <div class="cell-section-divider">${tHtml('ui_planning.cell_lead_divider')}</div>
            <div class="lead-dropdown-wrapper${leadGhost ? ' ghost-assignment' : ''}">
                ${removeLeadButton}
                <select class="lead-select${leadGhost ? ' conflict-select' : ''}" aria-label="${tHtml('ui_planning.cell_lead_label')}">
                    <option value="">${tHtml('ui_planning.cell_choose')}</option>
                    ${options}
                </select>
            </div>
        </div>
    `;
}

/**
 * Staffing texts "MA: x/y" and "Lead: x/1". Without required staff the
 * number of dropdowns without the free one counts.
 */
function staffingTexts(shift, assignments, lead, dropdownCount) {
    const required = shift.required_staff || 0;
    const shownTarget = required > 0 ? required : Math.max(dropdownCount - 1, assignments.length);
    return {
        teamText: tHtml('ui_planning.cell_staff_count', { count: assignments.length, target: shownTarget }),
        leadText: shift.needs_lead ? tHtml('ui_planning.cell_lead_count', { count: lead ? '1' : '0' }) : ''
    };
}

// ============================================
// CELLS AND GROUPS
// ============================================

/**
 * Color dot of a shift with its own color (different from the area, e.g.
 * chosen in the group dialog)
 */
function colorDot(shift) {
    const color = String(shift.color || '');
    const area = data.areas.find(b => b.id === shift.area_id);
    if (!/^#[0-9a-fA-F]{3,8}$/.test(color) || color.toLowerCase() === String(area?.color || '').toLowerCase()) {
        return '';
    }
    return `<span class="schicht-farbpunkt" data-style-background="${escapeAttr(safeColor(color))}" aria-hidden="true"></span>`;
}

/** Qualification required by the shift as a hint in the cell (not deactivated ones) */
function qualificationHint(shift) {
    const q = shift.qualification_id ? qualificationById(shift.qualification_id) : null;
    if (!q?.active) return '';
    return `<span class="cell-besetzung" title="${q.required ? tHtml('ui_planning.cell_qualification_title_required') : tHtml('ui_planning.cell_qualification_title')}">🎓 ${escapeHtml(q.name)}</span>`;
}

function renderShiftCell(shift, date) {
    const assignments = getAssignmentsForShift(shift.id, date);
    const lead = getLeadForShift(shift.id, date);
    const status = getCellStatus(shift, date);

    const absenceConflicts = getShiftAbsenceConflicts(shift.id, date);
    const hasConflict = absenceConflicts.length > 0;

    const isWeekend = isWeekendShiftClient(date, shift.start_time);
    const isNight = isNightShiftClient(shift.start_time, shift.end_time);
    const badgesHTML = `
        ${conflictBadgeHtml(absenceConflicts)}
        ${isWeekend ? `<span class="badge">${tHtml('ui_planning.cell_weekend_badge')}</span>` : ''}
        ${isNight ? '<span class="badge">🌙</span>' : ''}
    `;

    const breaks = breaksHtml(shift);
    const team = teamDropdownsHtml(shift, date, assignments, poolKindOfShift(shift, date), tHtml('ui_planning.cell_other_employees'));
    const { teamText, leadText } = staffingTexts(shift, assignments, lead, team.dropdownCount);
    const conflictClass = hasConflict ? ' shift-cell-konflikt' : '';

    return `
        <div class="shift-cell shift-cell-${status}${conflictClass}" data-schicht-id="${escapeAttr(shift.id)}" data-date="${date}" data-hat-konflikt="${hasConflict}">
            <div class="cell-header">
                <div class="cell-header-top">
                    <div class="cell-header-main">
                        <strong>${colorDot(shift)}${escapeHtml(shift.name)}</strong>
                        <span class="cell-time">${shift.start_time}-${shift.end_time}${breaks ? ' ' + breaks : ''}</span>
                    </div>
                    <div class="cell-header-actions">
                        <button class="btn-icon-variant" data-nur-voll data-action="variante-schicht" title="${tHtml('ui_planning.cell_add_variant_title')}" aria-label="${tHtml('ui_planning.cell_add_variant_title')}">⊕</button>
                        <button class="btn-icon-edit" data-action="mitarbeiter-auswahl" title="${tHtml('ui_planning.cell_assign_title')}" aria-label="${tHtml('ui_planning.cell_assign_title')}">✏️</button>
                        <button class="btn-icon-delete" data-action="schicht-loeschen" title="${tHtml('ui_planning.cell_delete_title')}" aria-label="${tHtml('ui_planning.cell_delete_title')}">🗑️</button>
                    </div>
                </div>
                <div class="cell-besetzung-row">
                    <span class="cell-besetzung">${teamText}</span>
                    ${leadText ? `<span class="cell-besetzung">${leadText}</span>` : ''}
                    ${qualificationHint(shift)}
                </div>
                ${badgesHTML ? `<div class="cell-badges">${badgesHTML}</div>` : ''}
            </div>
            <div class="cell-content">
                ${leadHtml(shift, date, lead)}
                <div class="cell-team">
                    <div class="cell-section-divider">${tHtml('ui_planning.cell_team_divider')}</div>
                    <div class="team-dropdowns">
                        ${team.html}
                    </div>
                </div>
            </div>
            <div class="cell-footer">
                <span class="footer-info">${tHtml('ui_planning.cell_area', { area: shift.area_id })}</span>
            </div>
        </div>
    `;
}

function getCellStatus(shift, date) {
    const assigned = getAssignmentsForShift(shift.id, date).length;
    const needsLead = shift.needs_lead;
    const hasLead = getLeadForShift(shift.id, date) !== null;

    // Without required staff the number of assignments counts as required (as in the staffing text)
    const required = (shift.required_staff || 0) > 0 ? shift.required_staff : assigned;

    // Completely empty (no team and no lead) → red, even if no lead is needed
    if (assigned === 0 && !hasLead) return 'red';
    // Team there, lead missing → orange
    if (needsLead && !hasLead && assigned > 0) return 'orange';
    // Understaffed → orange
    if (assigned < required) return 'orange';
    // Exactly staffed → green
    if (assigned === required && (!needsLead || hasLead)) return 'green';
    // Overstaffed → orange
    if (assigned > required) return 'orange';

    return 'grey';
}

function getGroupStatus(shifts, date) {
    const statuses = shifts.map(s => getCellStatus(s, date));
    if (statuses.includes('red')) return 'red';
    if (statuses.includes('orange')) return 'orange';
    if (statuses.every(s => s === 'green')) return 'green';
    return 'grey';
}

/**
 * Shift group as a container with fully usable variant cells
 */
function renderShiftGroup(group, date) {
    const groupName = group[0].group_name || group[0].name;
    const groupId = group[0].group_id;
    const overallStatus = getGroupStatus(group, date);

    // Conflicts of all variants, each employee only once
    const conflicts = [];
    const seen = new Set();
    for (const k of group.flatMap(s => getShiftAbsenceConflicts(s.id, date))) {
        if (!seen.has(k.employee_id)) {
            seen.add(k.employee_id);
            conflicts.push(k);
        }
    }
    const hasConflict = conflicts.length > 0;
    const conflictBadge = conflictBadgeHtml(conflicts);

    const firstTime = group[0].start_time;
    const lastTime = group[group.length - 1].end_time;
    const conflictClass = hasConflict ? ' shift-group-konflikt' : '';

    return `
        <div class="shift-group shift-cell-${overallStatus}${conflictClass}" data-gruppe-id="${escapeAttr(groupId)}" data-date="${date}" data-hat-konflikt="${hasConflict}">
            <div class="group-header">
                <div class="group-header-top">
                    <div class="group-header-main">
                        <span class="group-label">⊟ ${escapeHtml(groupName)}</span>
                        <span class="group-time">${escapeHtml(firstTime)}–${escapeHtml(lastTime)}</span>
                    </div>
                    <div class="group-header-actions">
                        <button class="btn-icon-edit" data-action="gruppe-bearbeiten" title="${tHtml('ui_planning.group_edit_title')}" aria-label="${tHtml('ui_planning.group_edit_title')}">✏️</button>
                        <button class="btn-icon-variant" data-action="variante-gruppe" title="${tHtml('ui_planning.group_add_variant_title')}" aria-label="${tHtml('ui_planning.group_add_variant_title')}">⊕</button>
                        <button class="btn-icon-delete" data-action="gruppe-loeschen" title="${tHtml('ui_planning.group_delete_title')}" aria-label="${tHtml('ui_planning.group_delete_title')}">🗑️</button>
                    </div>
                </div>
                ${conflictBadge ? `<div class="cell-badges">${conflictBadge}</div>` : ''}
            </div>
            <div class="group-variants-interactive">
                ${group.map(shift => renderVariantCell(shift, date)).join('')}
            </div>
        </div>
    `;
}

/**
 * Single variant within a group with all dropdowns
 */
function renderVariantCell(shift, date) {
    const assignments = getAssignmentsForShift(shift.id, date);
    const lead = getLeadForShift(shift.id, date);
    const status = getCellStatus(shift, date);
    const team = teamDropdownsHtml(shift, date, assignments, poolKindOfShift(shift, date), tHtml('ui_planning.cell_more'));
    const { teamText, leadText } = staffingTexts(shift, assignments, lead, team.dropdownCount);
    const breaks = breaksHtml(shift);
    const variantLabel = shift.name ? `<div class="variant-cell-name">${colorDot(shift)}${escapeHtml(shift.name)}</div>` : '';

    return `
        <div class="group-variant-cell variant-status-${status}" data-schicht-id="${escapeAttr(shift.id)}" data-date="${date}">
            ${variantLabel}
            <div class="variant-cell-header">
                <span class="variant-cell-time">${shift.start_time}–${shift.end_time}${breaks ? ' ' + breaks : ''}</span>
                <span class="variant-cell-besetzung">${teamText}${leadText ? ' · ' + leadText : ''}</span>
            </div>
            ${leadHtml(shift, date, lead)}
            <div class="cell-team">
                <div class="cell-section-divider">${tHtml('ui_planning.cell_team_divider')}</div>
                <div class="team-dropdowns">
                    ${team.html}
                </div>
            </div>
        </div>
    `;
}

// ============================================
// PARTIAL DOM UPDATES
// ============================================

function replaceElement(element, html) {
    const temp = document.createElement('div');
    temp.innerHTML = html;
    element.replaceWith(temp.firstElementChild);
}

/**
 * Updates a single shift cell in the DOM (without a full re-render)
 * @param {string} shiftId
 * @param {string} date - YYYY-MM-DD
 */
function updateShiftCell(shiftId, date) {
    const shift = data.shifts.find(s => String(s.id) === String(shiftId));
    if (!shift) {
        console.warn('Shift not found for update:', shiftId);
        return false;
    }

    const existingCell = document.querySelector(`.shift-cell[data-schicht-id="${shiftId}"][data-date="${date}"]`);
    if (!existingCell) {
        console.warn('Cell element not found:', shiftId, date);
        return false;
    }

    replaceElement(existingCell, renderShiftCell(shift, date));
    return true;
}

/**
 * Updates a shift group in the DOM without a full re-render
 */
function updateShiftGroup(groupId, date) {
    const el = document.querySelector(`.shift-group[data-gruppe-id="${groupId}"][data-date="${date}"]`);
    if (!el) return false;

    const group = (smartShiftsState.groupIndex || {})[groupId];
    if (!group || group.length === 0) return false;

    replaceElement(el, renderShiftGroup(group, date));
    return true;
}

/**
 * Updates the cells and groups of the given elements
 */
function updateElements(cells, groups) {
    let updatedCount = 0;
    cells.forEach(cell => {
        if (updateShiftCell(cell.dataset.schichtId, cell.dataset.date)) updatedCount++;
    });
    groups.forEach(group => {
        if (updateShiftGroup(group.dataset.gruppeId, group.dataset.date)) updatedCount++;
    });
    return updatedCount;
}

/**
 * Updates ALL shift cells of the current week, needed for checks spanning
 * the week (max. weekly working time, overtime, rest period across days),
 * plus the staffing counters of the day bar
 */
function updateAllShiftCellsForWeek() {
    renderDayList();
    const updatedCount = updateElements(
        document.querySelectorAll('.shift-cell[data-schicht-id][data-date]'),
        document.querySelectorAll('.shift-group[data-gruppe-id][data-date]')
    );

    if (updatedCount === 0) {
        console.warn('No shift cells or groups found');
        return false;
    }

    updateAreaStatusBadges();
    updateFilterBar();
    // A change puts a released week into draft mode
    updateWeekReleaseButton();
    return true;
}

/**
 * Status badges (number OK/warning/error) of an area
 */
function statusBadgesHtml(statuses) {
    const count = (status) => statuses.filter(s => s === status).length;
    const ok = count('green');
    const warning = count('orange');
    const error = count('red');
    return `
        ${ok > 0 ? `<span class="badge badge-green">${tHtml('ui_planning.badge_ok', { count: ok })}</span>` : ''}
        ${warning > 0 ? `<span class="badge badge-orange">${warning} ⚠️</span>` : ''}
        ${error > 0 ? `<span class="badge badge-red">${error} ❌</span>` : ''}
    `;
}

/**
 * Updates the status badges in the headers of the area cards after cell updates
 */
function updateAreaStatusBadges() {
    document.querySelectorAll('.bereich-card[data-area-id]').forEach(card => {
        const badgesContainer = card.querySelector('.status-badges');
        if (!badgesContainer) return;

        const statuses = [];
        card.querySelectorAll('.shift-cell[data-schicht-id][data-date], .group-variant-cell[data-schicht-id][data-date]').forEach(cell => {
            const shift = data.shifts.find(s => String(s.id) === String(cell.dataset.schichtId));
            if (shift) statuses.push(getCellStatus(shift, cell.dataset.date));
        });

        badgesContainer.innerHTML = statusBadgesHtml(statuses);
    });
}

/**
 * Conditions of the cell filters; the planner filters with them, the filter bar counts with them
 */
const CELL_FILTERS = {
    filterUnderstaffed: (shift, date) => getCellStatus(shift, date) !== 'green',
    filterNoLead: (shift, date) => !!shift.needs_lead && !getLeadForShift(shift.id, date),
    filterConflict: (shift, date) => getShiftAbsenceConflicts(shift.id, date).length > 0
};

const FILTER_BAR = [
    { field: 'filterUnderstaffed', id: 'smartshifts-filter-unterbesetzt', text: t('ui_planning.filter_understaffed'), none: t('ui_planning.filter_understaffed_none') },
    { field: 'filterNoLead', id: 'smartshifts-filter-ohne-lead', text: t('ui_planning.filter_without_lead'), none: t('ui_planning.filter_without_lead_none') },
    { field: 'filterConflict', id: 'smartshifts-filter-konflikt', text: t('ui_planning.filter_conflicts'), none: t('ui_planning.filter_conflicts_none'), warning: true }
];

/** Counts per filter the shifts of the shown days and areas, regardless of the set filter */
function countFilterMatches() {
    const ids = smartShiftsState.selectedAreaIds;
    const days = smartShiftsState.currentView === 'day'
        ? [formatLocalDate(smartShiftsState.currentDate)]
        : (currentWeek.dates || []).map(d => d.date);
    const count = { filterUnderstaffed: 0, filterNoLead: 0, filterConflict: 0 };
    for (const date of days) {
        const weekday = isoWeekday(date);
        for (const shift of data.shifts || []) {
            if (shift.weekday !== weekday || (ids.length > 0 && !ids.includes(shift.area_id))) continue;
            for (const field of Object.keys(count)) {
                if (CELL_FILTERS[field](shift, date)) count[field]++;
            }
        }
    }
    return count;
}

/**
 * Filter bar: shows the count per filter; a filter without matches is
 * greyed out and not selectable (a set one stays deselectable)
 */
function updateFilterBar() {
    const count = countFilterMatches();
    for (const filter of FILTER_BAR) {
        const checkbox = document.getElementById(filter.id);
        const label = checkbox?.closest('label');
        const text = label?.querySelector('span');
        if (!checkbox || !label || !text) continue;
        const n = count[filter.field];
        const empty = n === 0 && !checkbox.checked;
        checkbox.disabled = empty;
        label.classList.toggle('filter-leer', empty);
        label.classList.toggle('filter-warnung', !!filter.warning && n > 0);
        text.textContent = t('ui_planning.filter_with_count', { filter: filter.text, count: n });
        label.title = empty ? filter.none : t('ui_planning.filter_only_these', { count: n });
    }
}

export {
    buildGroupIndex,
    poolKindOfShift,
    renderDayShifts,
    getCellStatus,
    statusBadgesHtml,
    updateAllShiftCellsForWeek,
    updateFilterBar,
    CELL_FILTERS
};
