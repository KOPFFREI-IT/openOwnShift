/**
 * Quick creation: preselect employees
 *
 * Matching employees and leads for the new shift with conflict hints;
 * preselected employees are assigned after creation
 */

import { data, currentWeek } from '../../../core/data.js';
import { WEEKDAYS, calculateEmployeeHours, calculateShiftHours, escapeAttr, escapeHtml, formatLocalDate, parseLocalDate } from '../../../core/utils.js';
import { selectedQualification } from '../../../modules/qualifikationen/qualifikationen.js';
import { getTeamEmployees, getLeadEmployees, checkAssignment } from '../../../modules/smartshifts/helpers.js';
import { t, tHtml } from '../../../core/i18n.js';
import { redrawKeepingFocus } from '../../tastatur.js';


let preselected = [];

/**
 * Ids of the preselected team employees
 */
export function preselectedEmployees() {
    return [...preselected];
}

/**
 * Chosen lead (or null); none without "needs lead"
 */
export function selectedLead() {
    if (!document.getElementById('quick-needs-lead')?.checked) return null;
    return document.getElementById('quick-lead-dropdown')?.value || null;
}

/**
 * Discards all preselections and redraws the list without them
 */
export function resetPreselection() {
    preselected = [];
    const leadDropdown = document.getElementById('quick-lead-dropdown');
    if (leadDropdown) leadDropdown.value = '';
    updatePreselectedDisplay();
    updateQuickCreateMatchingEmployees();
}

function togglePreselection(employeeId) {
    const index = preselected.indexOf(employeeId);
    if (index > -1) {
        preselected.splice(index, 1);
    } else {
        preselected.push(employeeId);
    }
    updatePreselectedDisplay();
    updateQuickCreateMatchingEmployees();
}

function updatePreselectedDisplay() {
    const container = document.getElementById('quick-zugewiesene-mitarbeiter');
    const list = document.getElementById('quick-zugewiesene-mitarbeiter-liste');
    const count = document.getElementById('quick-zugewiesene-count');
    if (!container || !list || !count) return;

    container.hidden = preselected.length === 0;
    if (preselected.length === 0) return;

    count.textContent = t('ui_planning.count_in_parens', { count: preselected.length });
    list.innerHTML = preselected.map(employeeId => {
        const emp = data.employees.find(m => m.id === employeeId);
        if (!emp) return '';
        return `
            <div class="vorgemerkt-chip">
                <span>${escapeHtml(emp.name)}</span>
                <button type="button" data-employee-id="${escapeAttr(employeeId)}" class="vorgemerkt-entfernen" title="${tHtml('ui_planning.remove')}" aria-label="${tHtml('ui_planning.remove')}">×</button>
            </div>
        `;
    }).join('');
}

const belongsToArea = (emp, areaId) => Array.isArray(emp.area_ids) && emp.area_ids.includes(areaId);

/**
 * Hints of an employee for the chosen weekdays of the shown week, per day by
 * the same rules as the planner (checkAssignment): 🚫 Mo = blocked on that
 * day, ⚠️ Mo = notice. Plus the overtime across all new shifts.
 */
function checkEmployee(emp, tempShift, weekdays, asLead) {
    const icons = new Set();
    const warnings = [];

    weekdays.forEach(weekday => {
        const index = weekday - 1;
        if (index < 0 || index > 6) return;

        const day = parseLocalDate(currentWeek.dates[0].date);
        day.setDate(day.getDate() + index);
        // Local date: toISOString() would move to the previous day in Berlin
        const date = formatLocalDate(day);
        const check = checkAssignment(emp, tempShift, date, asLead);
        const short = WEEKDAYS[index].substr(0, 2);
        // There are no exceptions when creating (only in the planner)
        if (check.hard.length > 0) {
            icons.add('🚫');
            warnings.push(t('ui_planning.qc_day_blocked', { day: short }));
        } else if (check.softCodes.some(code => code !== 'overtime')) {
            icons.add('⚠️');
            warnings.push(t('ui_planning.qc_day_hint', { day: short }));
        }
    });

    // Overtime: weekly hours already planned plus the new shifts, measured
    // against the contract hours as in the planner (checkAssignment)
    const totalHours = calculateEmployeeHours(emp.id) +
        calculateShiftHours(tempShift.start_time, tempShift.end_time) * weekdays.length;
    if (totalHours > (parseFloat(emp.weekly_hours) || 0)) {
        icons.add('⏱️');
        warnings.push(t('ui_planning.hours_value', { hours: totalHours.toFixed(1) }));
    }

    return {
        employee: emp,
        icons: [...icons],
        warnings,
        hasConflicts: icons.size > 0,
        blocked: icons.has('🚫')
    };
}

function employeeCard(info) {
    const emp = info.employee;
    const isAssigned = preselected.includes(emp.id);
    let state = '';
    if (isAssigned) state = ' ist-zugewiesen';
    else if (info.hasConflicts) state = ' hat-konflikt';

    let statusText = t('ui_planning.qc_status_available');
    let statusClass = 'ma-status-frei';
    if (isAssigned) {
        statusText = t('ui_planning.qc_status_assigned');
    } else if (info.hasConflicts) {
        statusText = info.icons.join(' ') + ' ' + info.warnings.join(', ');
        statusClass = 'ma-status-hinweis';
    }

    return `
        <div class="ma-karte quick-ma-karte${state}" data-employee-id="${escapeAttr(emp.id)}" role="button" tabindex="0">
            <div class="ma-karte-kopf">
                <strong class="ma-karte-name">${escapeHtml(emp.name)}</strong>
                <span class="ma-karte-status ${statusClass}">${escapeHtml(statusText)}</span>
            </div>
        </div>
    `;
}

function fillLeadSelect(leads, check, showAllLeads) {
    const leadDropdown = document.getElementById('quick-lead-dropdown');
    const leadsFilterInfo = document.getElementById('quick-leads-filter-info');
    if (leadsFilterInfo) leadsFilterInfo.hidden = showAllLeads;

    if (leads.length === 0) {
        leadDropdown.innerHTML = '<option value="">' + tHtml('ui_planning.qc_no_leads') + '</option>';
        leadDropdown.disabled = true;
        return;
    }

    const previous = leadDropdown.value;
    leadDropdown.innerHTML = '<option value="">' + tHtml('ui_planning.qc_no_lead_option') + '</option>';
    leads.forEach(lead => {
        const option = document.createElement('option');
        option.value = lead.id;
        const info = check(lead);
        option.textContent = info.hasConflicts
            ? t('ui_planning.qc_lead_with_conflicts', { name: lead.name, icons: info.icons.join(' '), warnings: info.warnings.join(', ') })
            : lead.name;
        if (info.hasConflicts) option.className = 'option-hinweis';
        // Keep the previous selection
        option.selected = lead.id === previous;
        leadDropdown.appendChild(option);
    });
    leadDropdown.disabled = false;
}

/**
 * Updates the list of matching employees and the lead selection
 */
export function updateQuickCreateMatchingEmployees() {
    const areaId = document.getElementById('quick-bereich').value;
    const startTime = document.getElementById('quick-von').value;
    const endTime = document.getElementById('quick-bis').value;
    const needsLead = document.getElementById('quick-needs-lead').checked;
    const weekdays = Array.from(document.querySelectorAll('.quick-wochentag:checked')).map(cb => Number(cb.value));

    const employeeList = document.getElementById('quick-passende-mitarbeiter-liste');
    const leadsSection = document.getElementById('quick-leads-section');

    if (!areaId || !startTime || !endTime || weekdays.length === 0) {
        if (employeeList) {
            employeeList.innerHTML = '<div class="quick-liste-leer">' + tHtml('ui_planning.qc_choose_first') + '</div>';
        }
        if (leadsSection) leadsSection.hidden = true;
        return;
    }
    if (!data.areas.some(b => b.id === areaId)) return;

    const showAllLeads = document.getElementById('quick-leads-show-all')?.checked || false;
    const showAllEmployees = document.getElementById('quick-mitarbeiter-show-all')?.checked || false;

    const tempShift = {
        id: 'temp-quick',
        area_id: areaId,
        start_time: startTime,
        end_time: endTime,
        name: t('ui_planning.new_shift'),
        required_staff: 1,
        needs_lead: 0,
        qualification_id: selectedQualification(document.getElementById('quick-qualifikation'))
    };
    const check = (emp) => checkEmployee(emp, tempShift, weekdays, false);
    const checkLead = (emp) => checkEmployee(emp, tempShift, weekdays, true);

    // Lead: without "show all leads" only those belonging to the area
    if (needsLead && leadsSection) {
        leadsSection.hidden = false;
        const leads = getLeadEmployees().filter(emp => showAllLeads || belongsToArea(emp, areaId));
        fillLeadSelect(leads, checkLead, showAllLeads);
    } else if (leadsSection) {
        leadsSection.hidden = true;
    }

    if (!employeeList) return;

    const employeeFilterInfo = document.getElementById('quick-mitarbeiter-filter-info');
    if (employeeFilterInfo) {
        employeeFilterInfo.hidden = showAllEmployees;
    }

    // Team: without "show all employees" only those of the area; conflicts last
    const team = getTeamEmployees()
        .filter(emp => showAllEmployees || belongsToArea(emp, areaId))
        .map(check)
        .sort((a, b) => {
            if (a.hasConflicts !== b.hasConflicts) return a.hasConflicts ? 1 : -1;
            return a.employee.name.localeCompare(b.employee.name);
        });

    // After toggling by keyboard the focus stays on the same card
    redrawKeepingFocus(employeeList, 'data-employee-id', () => {
        employeeList.innerHTML = team.length === 0
            ? '<div class="quick-liste-leer">' + tHtml('ui_planning.no_employees_found') + '</div>'
            : team.map(employeeCard).join('');
    });
}

/**
 * Listeners of the employee lists (once)
 */
export function bindEmployeeSelection() {
    // Hovering a card is highlighted via CSS (.ma-karte:hover)
    document.getElementById('quick-passende-mitarbeiter-liste')?.addEventListener('click', (e) => {
        const card = e.target.closest('.quick-ma-karte');
        if (card) togglePreselection(card.dataset.employeeId);
    });

    document.getElementById('quick-zugewiesene-mitarbeiter-liste')?.addEventListener('click', (e) => {
        const button = e.target.closest('button[data-employee-id]');
        if (button) {
            e.stopPropagation();
            togglePreselection(button.dataset.employeeId);
        }
    });

    ['quick-leads-show-all', 'quick-mitarbeiter-show-all'].forEach(id => {
        document.getElementById(id)?.addEventListener('change', updateQuickCreateMatchingEmployees);
    });
}
