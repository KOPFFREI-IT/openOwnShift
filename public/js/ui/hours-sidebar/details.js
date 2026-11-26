/**
 * Hours sidebar: employee details
 *
 * Dialog with weekly and monthly hours of an employee, their shifts of the
 * week (with conflicts, removable one by one) and the other shifts of the month
 */

import { api } from '../../core/api.js';
import { data, currentWeek } from '../../core/data.js';
import { bindOnce, calculateEmployeeHours, escapeAttr, escapeHtml, parseLocalDate, WEEKDAYS_SHORT, weekdayIndex } from '../../core/utils.js';
import { showAlert, showConfirm } from '../dialogs.js';
import {
    getWeekTarget,
    daysText,
    utilizationText,
    calculateUtilization,
    getUtilizationClass,
    getMonthlyColor,
    getMonthlyIcon,
    getMonthName,
    weekShiftsWithConflicts
} from './berechnung.js';
import { sidebarState, getMonthlyStatsForEmployee } from './zustand.js';
import { renderHoursSidebar } from '../hours-sidebar.js';
import { renderSmartShifts } from '../../modules/smartshifts/rendering.js';
import { assignLeadToShiftSmart, removeTeamAssignment } from '../../modules/smartshifts/assignments.js';
import { t, tHtml } from '../../core/i18n.js';
import { readableColor } from '../../core/branding.js';


const UTILIZATION_COLORS = {
    'utilization-low': '#22c55e',
    'utilization-normal': '#eab308',
    'utilization-over': '#f97316',
    'utilization-critical': '#ef4444'
};

function closeEmployeeDetailsModal() {
    const modal = document.getElementById('modal-employee-details');
    if (modal) modal.classList.remove('active');
}

function bindDialog(modal) {
    if (!bindOnce(modal)) return;

    modal.querySelector('.modal-close')?.addEventListener('click', closeEmployeeDetailsModal);
    modal.querySelector('#employee-details-shifts')?.addEventListener('click', (e) => {
        const button = e.target.closest('[data-action="zuweisung-entfernen"]');
        if (button) {
            removeShiftFromModal(button.dataset.rolle, button.dataset.date, button.dataset.schichtId, button.dataset.employeeId);
        }
    });
}

function shortDate(date) {
    const day = parseLocalDate(date);
    return {
        dayName: WEEKDAYS_SHORT[weekdayIndex(day)],
        dateStr: day.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit' })
    };
}

// Role of an assignment ('Lead' or 'Team', the server uses the same values) as text
const roleText = (role) => ({ Lead: t('ui_employees.role_lead'), Team: t('ui_employees.role_team') })[role] ?? role;

// Row of an hours card; color (utilization) is a dynamic value
const row = (label, value, { strong = false, color = null } = {}) => `
    <div class="details-row">
        <span class="details-label">${label}</span>
        <span class="details-value${strong ? ' is-strong' : ''}"${color ? ` data-style-color="${escapeAttr(readableColor(color))}"` : ''}>${value}</span>
    </div>`;

// Role of an assignment as a badge
const roleHtml = (role) => `
    <div class="details-role ${role === 'Lead' ? 'is-lead' : 'is-team'}">
        ${escapeHtml(roleText(role))}
    </div>`;

function weekCardHtml(employee) {
    const planned = calculateEmployeeHours(employee.id);
    const weekTarget = getWeekTarget(employee);
    const utilization = calculateUtilization(employee.id);
    const color = UTILIZATION_COLORS[getUtilizationClass(utilization)] || '#6b7280';
    const weekDiff = planned - weekTarget.target;
    const weekDiffText = weekDiff >= 0 ? `+${weekDiff.toFixed(1)}h` : `${weekDiff.toFixed(1)}h`;

    // Deductions from the contract as in the sidebar tooltip: public holidays and absences
    const deductionsHtml = (weekTarget.holiday_hours > 0
        ? row(weekTarget.holiday_days > 1 ? tHtml('ui_employees.details_holidays') : tHtml('ui_employees.details_holiday'), `-${weekTarget.holiday_hours.toFixed(1)}h (${escapeHtml(daysText(weekTarget.holiday_days))})`)
        : '') + (weekTarget.absence_hours > 0
        ? row(tHtml('ui_employees.details_absent'), `-${weekTarget.absence_hours.toFixed(1)}h (${escapeHtml(daysText(weekTarget.absence_days))})`)
        : '') + (weekTarget.target !== weekTarget.contract_hours
        ? row(tHtml('ui_employees.details_target_effective'), `${weekTarget.target.toFixed(1)}h`, { strong: true })
        : '');

    return `
        <div class="details-card">
            <div class="details-card-head">
                <div class="details-card-title">📅 ${tHtml('ui_employees.sidebar_week', { week: currentWeek.week, year: currentWeek.year })}</div>
                <div class="details-card-figure" data-style-color="${escapeAttr(readableColor(color))}">${utilizationText(utilization)}</div>
            </div>
            ${row(tHtml('ui_employees.details_planned'), `${planned.toFixed(1)}h`, { strong: true, color })}
            ${row(tHtml('ui_employees.details_target_contract'), tHtml('ui_employees.areas_hours_per_week', { hours: weekTarget.contract_hours.toFixed(1) }))}
            ${deductionsHtml}
            <div class="details-row is-diff">
                <span class="details-label">${tHtml('ui_employees.details_difference')}</span>
                <span class="details-value is-strong" data-style-color="${escapeAttr(readableColor(color))}">${weekDiffText}</span>
            </div>
        </div>
    `;
}

function monthCardHtml(employee, monthName) {
    const monthlyStats = getMonthlyStatsForEmployee(employee.id);
    if (!monthlyStats) {
        return `
        <div class="details-note u-mb-12">
            ${tHtml('ui_employees.details_month_loading')}
        </div>
        `;
    }

    const monthlyColor = getMonthlyColor(monthlyStats.utilization_percent);
    const monthDiff = monthlyStats.actual_hours - monthlyStats.target_hours;
    const monthDiffText = monthDiff >= 0 ? `+${monthDiff.toFixed(0)}h` : `${monthDiff.toFixed(0)}h`;

    return `
        <div class="details-card is-month">
            <div class="details-card-head">
                <div class="details-card-title">📆 ${escapeHtml(monthName)} ${sidebarState.monthlyDataYear}</div>
                <div class="details-card-figure" data-style-color="${escapeAttr(readableColor(monthlyColor))}">${monthlyStats.utilization_percent.toFixed(0)}% ${getMonthlyIcon(monthlyStats.utilization_percent)}</div>
            </div>
            ${row(tHtml('ui_employees.details_planned'), `${monthlyStats.actual_hours.toFixed(0)}h`, { strong: true, color: monthlyColor })}
            ${row(tHtml('ui_employees.details_target_available'), `${monthlyStats.target_hours.toFixed(0)}h`)}
            ${monthlyStats.absence_hours > 0 ? row(tHtml('ui_employees.details_absent'), `${monthlyStats.absence_hours.toFixed(0)}h`) : ''}
            <div class="details-row is-diff">
                <span class="details-label">${tHtml('ui_employees.details_difference')}</span>
                <span class="details-value is-strong" data-style-color="${escapeAttr(readableColor(monthlyColor))}">${monthDiffText}</span>
            </div>
            <div class="details-calculation">
                <strong>${tHtml('ui_employees.details_calculation')}</strong> ${tHtml('ui_employees.details_calculation_text', {
                    days: monthlyStats.working_day_count ?? '?',
                    per_day: monthlyStats.hours_per_day?.toFixed(1) || '?',
                    hours: monthlyStats.contract_hours?.toFixed(1) || '?'
                })}
            </div>
        </div>
    `;
}

function weekShiftHtml(entry, employeeId) {
    const { dayName, dateStr } = shortDate(entry.date);
    const areaName = data.areas.find(b => b.id === entry.shift.area_id)?.name || '?';
    const from = entry.shift.start_time || '?';
    const to = entry.shift.end_time || '?';
    const hasConflicts = entry.conflicts.length > 0;

    const conflictHtml = hasConflicts ? `
        <div class="details-conflicts">
            ${entry.conflicts.map(c => `
                <div class="details-conflict">
                    ${c.icon} ${escapeHtml(c.message)}
                </div>
            `).join('')}
        </div>
    ` : '';

    return `
        <div class="employee-detail-item ${hasConflicts ? 'has-conflict' : ''}">
            <div class="details-shift-head">
                <div class="u-grow">
                    <strong>${dayName}, ${dateStr}</strong>
                    <span class="details-time">${escapeHtml(from)} - ${escapeHtml(to)}</span>
                    ${hasConflicts ? '<span class="details-warning">⚠️</span>' : ''}
                </div>
                <div class="u-flex u-gap-6 u-items-center">
                    ${roleHtml(entry.role)}
                    <button type="button" class="details-remove" data-action="zuweisung-entfernen" data-rolle="${entry.role}" data-date="${escapeAttr(entry.date)}"
                            data-schicht-id="${escapeAttr(entry.shift.id)}" data-employee-id="${escapeAttr(employeeId)}"
                            title="${tHtml('ui_employees.details_remove_assignment')}" aria-label="${tHtml('ui_employees.details_remove_assignment')}">
                        ×
                    </button>
                </div>
            </div>
            <div class="details-shift-meta">
                ${escapeHtml(areaName)}: ${escapeHtml(entry.shift.name)}
                <span class="details-hours">${entry.hours.toFixed(1)}h</span>
            </div>
            ${conflictHtml}
        </div>
    `;
}

function weekShiftsHtml(employeeId) {
    const shifts = weekShiftsWithConflicts(employeeId);
    if (shifts.length === 0) {
        return `
            <h4 class="details-heading">${tHtml('ui_employees.details_current_week', { week: currentWeek.week })}</h4>
            <div class="details-note">
                ${tHtml('ui_employees.details_no_shifts_week')}
            </div>
        `;
    }

    const conflictCount = shifts.filter(s => s.conflicts.length > 0).length;
    const conflictWarning = conflictCount > 0
        ? `<span class="details-heading-warning">${conflictCount > 1 ? tHtml('ui_employees.details_conflicts', { count: conflictCount }) : tHtml('ui_employees.details_conflict_one', { count: conflictCount })}</span>`
        : '';

    return `
        <h4 class="details-heading">${tHtml('ui_employees.details_current_week_count', { week: currentWeek.week, count: shifts.length })}${conflictWarning}</h4>
        ${shifts.map(shift => weekShiftHtml(shift, employeeId)).join('')}
    `;
}

export async function openEmployeeDetailsModal(employeeId) {
    const employee = data.employees.find(m => m.id === employeeId);
    if (!employee) return;

    const modal = document.getElementById('modal-employee-details');
    bindDialog(modal);

    const firstDayWeek = currentWeek.dates[0].date;
    const lastDayWeek = currentWeek.dates[6].date;
    const month = sidebarState.monthlyDataMonth || Number(firstDayWeek.slice(5, 7));
    const year = sidebarState.monthlyDataYear || Number(firstDayWeek.slice(0, 4));
    const monthName = getMonthName(month);

    document.getElementById('employee-details-name').textContent = employee.name;
    document.getElementById('employee-details-kw').textContent = currentWeek.week;
    document.getElementById('employee-details-hours').innerHTML = weekCardHtml(employee) + monthCardHtml(employee, monthName);
    document.getElementById('employee-details-shifts').innerHTML = weekShiftsHtml(employeeId) + `
        <div id="month-shifts-section">
            <h4 class="details-heading is-month">${tHtml('ui_employees.details_more_shifts', { month: monthName })}</h4>
            <div class="details-note is-plain">
                ${tHtml('ui_employees.details_month_loading_short')}
            </div>
        </div>
    `;

    // Show first, then load the month's shifts
    modal.classList.add('active');
    loadMonthShiftsForModal(employeeId, month, year, monthName, firstDayWeek, lastDayWeek);
}

function monthShiftHtml(shift) {
    const { dayName, dateStr } = shortDate(shift.date);
    const hours = parseFloat(shift.hours) || 0;

    return `
        <div class="employee-detail-item is-other-month">
            <div class="details-shift-head">
                <div class="u-grow">
                    <strong>${dayName}, ${dateStr}</strong>
                    <span class="details-time">${escapeHtml(shift.start_time || '?')} - ${escapeHtml(shift.end_time || '?')}</span>
                </div>
                ${roleHtml(shift.role)}
            </div>
            <div class="details-shift-meta">
                ${escapeHtml(shift.area_name || '?')}: ${escapeHtml(shift.shift_name)}
                <span class="details-hours">${hours.toFixed(1)}h</span>
            </div>
        </div>
    `;
}

/**
 * Loads the other shifts of the month (outside the week shown)
 */
async function loadMonthShiftsForModal(employeeId, month, year, monthName, firstDayWeek, lastDayWeek) {
    const section = document.getElementById('month-shifts-section');
    const heading = (count) => `<h4 class="details-heading is-month">${count ? tHtml('ui_employees.details_more_shifts_count', { month: monthName, count }) : tHtml('ui_employees.details_more_shifts', { month: monthName })}</h4>`;

    try {
        const response = await api.get(`employees/${employeeId}/monthly-shifts?month=${month}&year=${year}`);
        if (!response?.shifts || !section) return;

        const monthShifts = response.shifts.filter(s => s.date < firstDayWeek || s.date > lastDayWeek);

        section.innerHTML = monthShifts.length > 0
            ? `${heading(monthShifts.length)}
                <div class="details-month-list">
                    ${monthShifts.map(monthShiftHtml).join('')}
                </div>`
            : `${heading()}
                <div class="details-note">
                    ${tHtml('ui_employees.details_no_more_shifts')}
                </div>`;
    } catch (error) {
        console.error('Failed to load monthly shifts:', error);
        if (section) {
            section.innerHTML = `${heading()}
                <div class="details-note is-plain is-error">
                    ${tHtml('ui_employees.details_month_error', { error: String(error.message || error) })}
                </div>`;
        }
    }
}

/**
 * Removes an assignment from the details, like the X buttons of the planner
 */
async function removeShiftFromModal(role, date, shiftId, employeeId) {
    try {
        const employeeName = data.employees.find(m => m.id === employeeId)?.name || t('ui_employees.role_employee');
        const shiftName = data.shifts.find(s => String(s.id) === String(shiftId))?.name || t('ui_employees.shift_fallback');

        const confirmed = await showConfirm(t('ui_employees.details_remove_confirm', { name: employeeName, shift: shiftName }));
        if (!confirmed) return;

        // Same path as the planner: clear the lead or delete the single assignment
        if (role === 'Lead') {
            await assignLeadToShiftSmart(shiftId, date, '');
        } else {
            await removeTeamAssignment(employeeId, shiftId, date);
        }

        openEmployeeDetailsModal(employeeId);
        renderHoursSidebar();
        await renderSmartShifts();
    } catch (error) {
        console.error('Error removing assignment:', error);
        if (!error.alreadyShown) await showAlert(t('ui_employees.details_remove_error'));
    }
}
