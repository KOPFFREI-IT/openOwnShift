/**
 * Auto planner: rendering
 *
 * Area selection, proposal table and hours forecast. auto-assignment.js
 * handles the events of the table and the area selection by delegation.
 */

import { WEEKDAYS_SHORT, escapeAttr, escapeHtml, formatDayMonth, parseLocalDate, safeColor, shiftHours, weekdayIndex } from '../../../core/utils.js';
import { textColorOn } from '../../../modules/smartshifts/farben.js';
import { t, tHtml } from '../../../core/i18n.js';

/**
 * Area selection as colored chips; no selection = all areas
 */
export function renderAreaFilter(areas, selectedAreaIds) {
    const container = document.getElementById('auto-assignment-bereich-filter');
    if (!container) return;

    const allSelected = selectedAreaIds.length === 0;
    container.innerHTML = areas.map(b => {
        const isSelected = allSelected || selectedAreaIds.includes(b.id);
        return `
            <div class="bereich-filter-chip ${isSelected ? 'selected' : ''}"
                 data-area-id="${escapeAttr(b.id)}"
                 data-style-background="${escapeAttr(safeColor(b.color))}" data-style-color="${escapeAttr(textColorOn(b.color))}">
                ${escapeHtml(b.name)}
            </div>
        `;
    }).join('');
}

function percentAfter(actual, target, extra) {
    return target > 0 ? Math.round(((actual + extra) / target) * 100) : 0;
}

function candidateHtml(proposal) {
    const pos = proposal.position;
    if (proposal.candidate) {
        const emp = proposal.candidate;
        const stats = proposal.statsBefore;
        const hours = shiftHours(pos.shift);

        // Month utilization first, week utilization below
        const monthBefore = stats?.monthUtilization || 0;
        const monthAfter = percentAfter(stats?.monthActualHours, stats?.monthTargetHours, hours);
        const weekBefore = stats?.utilization || 0;
        const weekAfter = percentAfter(stats?.actualHours, stats?.targetHours, hours);

        return `
            <div>
                <strong>${escapeHtml(emp.name)}</strong>
                <div class="utilization-change" title="${tHtml('ui_planning.aa_month_utilization')}">📅 ${monthBefore}% <span class="arrow">→</span> ${monthAfter}%</div>
                <div class="utilization-change utilization-woche" title="${tHtml('ui_planning.aa_week_utilization')}">📆 ${weekBefore}% → ${weekAfter}%</div>
                ${proposal.warnings.length > 0 ? `<div class="vorschlag-warnung">⚠️ ${escapeHtml(proposal.warnings[0])}</div>` : ''}
            </div>
        `;
    }
    return `<span class="vorschlag-fehlt">-- ${escapeHtml(proposal.blockReason || t('ui_planning.aa_no_proposal'))} --</span>`;
}

function statusOf(proposal) {
    if (proposal.blocked) return ['status-blocked', tHtml('ui_planning.aa_status_conflict')];
    if (proposal.warnings.length > 0) return ['status-warning', tHtml('ui_planning.aa_status_warning')];
    if (!proposal.accepted) return ['status-skipped', tHtml('ui_planning.aa_status_skipped')];
    return ['status-ok', tHtml('ui_planning.aa_status_ok')];
}

/**
 * Table of the proposals with accept/skip per row
 */
export function renderProposalsTable(proposals) {
    const tbody = document.getElementById('proposals-table-body');
    if (!tbody) return;

    tbody.innerHTML = proposals.map((proposal, index) => {
        const pos = proposal.position;
        const date = parseLocalDate(pos.date);
        const shiftTime = `${pos.shift.start_time?.substring(0, 5) || ''}-${pos.shift.end_time?.substring(0, 5) || ''}`;
        const [statusClass, statusText] = statusOf(proposal);

        const actionsHtml = proposal.candidate ? `
            <div class="proposal-actions">
                <button class="btn-accept ${proposal.accepted ? 'active' : ''}" data-index="${index}" title="${tHtml('ui_planning.aa_accept')}" aria-label="${tHtml('ui_planning.aa_accept')}">✓</button>
                <button class="btn-skip ${!proposal.accepted ? 'active' : ''}" data-index="${index}" title="${tHtml('ui_planning.aa_skip')}" aria-label="${tHtml('ui_planning.aa_skip')}">✗</button>
            </div>
        ` : `
            <div class="proposal-actions">
                <button class="btn-skip active" data-index="${index}" title="${tHtml('ui_planning.aa_skip')}" disabled aria-label="${tHtml('ui_planning.aa_skip')}">✗</button>
            </div>
        `;

        return `
            <tr class="${!proposal.accepted ? 'skipped' : ''}" data-index="${index}">
                <td><strong>${WEEKDAYS_SHORT[weekdayIndex(date)]}</strong> ${formatDayMonth(date)}</td>
                <td>${escapeHtml(pos.shift.name || shiftTime)}</td>
                <td><span class="vorschlag-bereich" data-style-background="${escapeAttr(safeColor(pos.area.color))}" data-style-color="${escapeAttr(textColorOn(pos.area.color))}">${escapeHtml(pos.area.name)}</span></td>
                <td><span class="type-badge type-${pos.type}">${pos.type === 'lead' ? tHtml('ui_planning.aa_type_lead') : tHtml('ui_planning.aa_type_team')}</span></td>
                <td>${candidateHtml(proposal)}</td>
                <td><span class="status-badge ${statusClass}">${statusText}</span></td>
                <td>${actionsHtml}</td>
            </tr>
        `;
    }).join('');

    const acceptedCount = proposals.filter(p => p.accepted && p.candidate).length;
    document.getElementById('proposals-count').textContent = t('ui_planning.aa_count_of', { count: acceptedCount, total: proposals.length });
}

/**
 * Forecast of the hours per category (under-, well and overplanned)
 */
export function renderHoursBalance(categories) {
    for (const [category, items] of Object.entries(categories)) {
        const countEl = document.getElementById(`balance-${category}-count`);
        const contentEl = document.getElementById(`balance-${category}-content`);

        if (countEl) countEl.textContent = items.length;
        if (!contentEl) continue;

        contentEl.innerHTML = items.map(stats => {
            // Month hours first, without month data the week hours
            const hasMonthData = stats.monthTargetHours > 0;
            const barWidth = Math.min(100, hasMonthData ? stats.monthUtilization : stats.utilization);
            return `
                <div class="balance-item">
                    <span class="balance-item-name">${escapeHtml(stats.employee.name)}</span>
                    <span class="balance-item-hours">
                        ${hasMonthData
                            ? tHtml('ui_planning.aa_balance_month', { actual: stats.monthActualHours.toFixed(0), target: stats.monthTargetHours.toFixed(0), percent: stats.monthUtilization })
                            : tHtml('ui_planning.aa_balance_week', { actual: stats.actualHours.toFixed(1), target: stats.targetHours, percent: stats.utilization })
                        }
                    </span>
                    <div class="balance-item-bar">
                        <div class="balance-item-bar-fill" data-style-width="${barWidth}%"></div>
                    </div>
                </div>
            `;
        }).join('') || '<div class="balance-leer">' + tHtml('ui_planning.aa_balance_empty') + '</div>';
    }
}
