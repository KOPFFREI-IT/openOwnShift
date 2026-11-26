/**
 * Rules tab: availability rules of all employees
 */

import { api } from '../../core/api.js';
import { data } from '../../core/data.js';
import { WEEKDAYS_SHORT, formatDate, formatLocalDate } from '../../core/utils.js';
import { t, tHtml } from '../../core/i18n.js';
import { showAlert, showConfirm } from '../../ui/dialogs.js';
import { openAvailabilityModal, editAvailabilityRule } from '../../ui/modals/verfuegbarkeiten.js';
import { loadAvailabilityRules } from '../../core/laden.js';

export let ruleFilter = {
    employee: 'all',
    kind: 'all',
    strictness: 'all',
    status: 'all',
    search: '',
    onlyValid: false
};

/**
 * Fills the employee select (on every switch to the tab) and shows the
 * remembered filter state in all filter fields
 */
export function populateRuleFilters() {
    const employeeSelect = document.getElementById('filter-regel-mitarbeiter');
    if (!employeeSelect) return;

    employeeSelect.innerHTML = `<option value="all">${tHtml('ui_rules.filter_all_employees')}</option>`;
    [...data.employees]
        .sort((a, b) => a.name.localeCompare(b.name))
        .forEach(m => {
            const option = document.createElement('option');
            option.value = m.id;
            option.textContent = m.name;
            employeeSelect.appendChild(option);
        });
    // An employee who no longer exists (e.g. deleted) stops filtering
    if (![...employeeSelect.options].some(o => o.value === ruleFilter.employee)) {
        ruleFilter.employee = 'all';
    }

    employeeSelect.value = ruleFilter.employee;
    document.getElementById('filter-regel-typ').value = ruleFilter.kind;
    document.getElementById('filter-regel-haerte').value = ruleFilter.strictness;
    document.getElementById('filter-regel-status').value = ruleFilter.status;
    document.getElementById('filter-regel-search').value = ruleFilter.search;
    document.getElementById('filter-regel-gueltig').checked = ruleFilter.onlyValid;
}

function getAllRulesWithNames() {
    const allRules = [];

    for (const employeeId in data.availabilityRules) {
        const employee = data.employees.find(m => m.id === employeeId);
        if (!employee) continue;

        data.availabilityRules[employeeId].forEach(rule => {
            allRules.push({
                ...rule,
                employee_name: employee.name
            });
        });
    }

    return allRules;
}

function filterRules() {
    let filtered = getAllRulesWithNames();

    if (ruleFilter.employee !== 'all') {
        filtered = filtered.filter(r => r.employee_id === ruleFilter.employee);
    }

    if (ruleFilter.kind !== 'all') {
        filtered = filtered.filter(r => r.kind === ruleFilter.kind);
    }

    if (ruleFilter.strictness !== 'all') {
        filtered = filtered.filter(r => r.strictness === ruleFilter.strictness);
    }

    if (ruleFilter.status !== 'all') {
        if (ruleFilter.status === 'active') {
            filtered = filtered.filter(r => r.active == 1);
        } else {
            filtered = filtered.filter(r => r.active == 0);
        }
    }

    // Search in the description
    if (ruleFilter.search) {
        const searchLower = ruleFilter.search.toLowerCase();
        filtered = filtered.filter(r =>
            (r.description || '').toLowerCase().includes(searchLower)
        );
    }

    if (ruleFilter.onlyValid) {
        // Local date: toISOString() returns the previous day between 0 and 2 am
        const today = formatLocalDate(new Date());
        filtered = filtered.filter(r => {
            const from = r.valid_from || '1900-01-01';
            const until = r.valid_until || '2999-12-31';
            return today >= from && today <= until;
        });
    }

    return filtered;
}

export function resetRuleFilter() {
    ruleFilter = {
        employee: 'all',
        kind: 'all',
        strictness: 'all',
        status: 'all',
        search: '',
        onlyValid: false
    };

    document.getElementById('filter-regel-mitarbeiter').value = 'all';
    document.getElementById('filter-regel-typ').value = 'all';
    document.getElementById('filter-regel-haerte').value = 'all';
    document.getElementById('filter-regel-status').value = 'all';
    document.getElementById('filter-regel-search').value = '';
    document.getElementById('filter-regel-gueltig').checked = false;

    renderRules();
}

export function renderRules() {
    const tbody = document.getElementById('regeln-list');
    if (!tbody) return;

    tbody.innerHTML = '';

    const filtered = filterRules();

    const allCount = getAllRulesWithNames().length;
    document.getElementById('regel-filter-count-text').textContent = t('ui_rules.filter_count', { shown: filtered.length, total: allCount });

    if (filtered.length === 0) {
        const tr = document.createElement('tr');
        if (allCount === 0) {
            tr.innerHTML = `<td colspan="10" class="ma-empty is-roomy">${tHtml('ui_rules.none')} <a href="#" id="link-erste-regel">${tHtml('ui_rules.create_first')}</a></td>`;
            tbody.appendChild(tr);
            document.getElementById('link-erste-regel')?.addEventListener('click', (e) => {
                e.preventDefault();
                openCreateRuleModal();
            });
        } else {
            tr.innerHTML = `<td colspan="10" class="ma-empty">${tHtml('ui_rules.none_found')} <a href="#" id="link-filter-reset">${tHtml('ui_rules.reset_filter')}</a></td>`;
            tbody.appendChild(tr);
            document.getElementById('link-filter-reset')?.addEventListener('click', (e) => {
                e.preventDefault();
                resetRuleFilter();
            });
        }
        return;
    }

    filtered.forEach(rule => {
        const tr = document.createElement('tr');

        const tdEmployee = document.createElement('td');
        tdEmployee.className = 'u-medium';
        tdEmployee.textContent = rule.employee_name;
        tr.appendChild(tdEmployee);

        const tdKind = document.createElement('td');
        const kindBadge = document.createElement('span');
        if (rule.kind === 'weekday') {
            kindBadge.className = 'rule-tag is-weekday';
            kindBadge.textContent = t('ui_rules.type_weekday');
        } else {
            kindBadge.className = 'rule-tag is-time-window';
            kindBadge.textContent = t('ui_rules.type_time_window');
        }
        tdKind.appendChild(kindBadge);
        tr.appendChild(tdKind);

        const tdWeekdays = document.createElement('td');
        const weekdayList = rule.weekdays ? rule.weekdays.split(',').map(w => w.trim()) : [];
        const weekdayNames = weekdayList.map(wt => (/^[1-7]$/.test(wt) && WEEKDAYS_SHORT[Number(wt) - 1]) || wt).join(', ');
        tdWeekdays.textContent = weekdayNames || '-';
        tr.appendChild(tdWeekdays);

        const tdTimeRange = document.createElement('td');
        if (rule.kind === 'time_window' && rule.start_time && rule.end_time) {
            tdTimeRange.textContent = `${rule.start_time} - ${rule.end_time}`;
        } else {
            tdTimeRange.textContent = '-';
        }
        tr.appendChild(tdTimeRange);

        const tdStrictness = document.createElement('td');
        const strictnessBadge = document.createElement('span');
        if (rule.strictness === 'hard') {
            strictnessBadge.className = 'rule-tag is-hard';
            strictnessBadge.textContent = t('ui_rules.strictness_hard');
        } else {
            strictnessBadge.className = 'rule-tag is-soft';
            strictnessBadge.textContent = t('ui_rules.strictness_soft');
        }
        tdStrictness.appendChild(strictnessBadge);
        tr.appendChild(tdStrictness);

        const tdAvailability = document.createElement('td');
        const availabilityBadge = document.createElement('span');
        // Time window rules read "at this time"
        const isTimeWindow = rule.kind === 'time_window';
        if (rule.only_available == 0) {
            availabilityBadge.className = 'rule-availability is-unavailable';
            availabilityBadge.textContent = isTimeWindow ? t('ui_rules.not_at_this_time') : t('ui_rules.not_available');
        } else {
            availabilityBadge.className = 'rule-availability is-available';
            availabilityBadge.textContent = isTimeWindow ? t('ui_rules.only_at_this_time') : t('ui_rules.only_these_days');
        }
        tdAvailability.appendChild(availabilityBadge);
        tr.appendChild(tdAvailability);

        const tdDescription = document.createElement('td');
        tdDescription.textContent = rule.description || '-';
        tdDescription.className = 'rule-description';
        if (rule.description) {
            tdDescription.title = rule.description;
        }
        tr.appendChild(tdDescription);

        const tdValidity = document.createElement('td');
        if (rule.valid_from || rule.valid_until) {
            const from = rule.valid_from ? formatDate(rule.valid_from) : '∞';
            const until = rule.valid_until ? formatDate(rule.valid_until) : '∞';
            tdValidity.textContent = `${from} - ${until}`;
            tdValidity.className = 'u-text-12';
        } else {
            tdValidity.textContent = t('ui_rules.unlimited');
            tdValidity.className = 'u-muted';
        }
        tr.appendChild(tdValidity);

        const tdStatus = document.createElement('td');
        const toggleBtn = document.createElement('button');
        toggleBtn.className = 'rule-status-toggle';
        if (rule.active == 1) {
            toggleBtn.classList.add('is-active');
            toggleBtn.textContent = t('ui_rules.toggle_active');
        } else {
            toggleBtn.textContent = t('ui_rules.toggle_inactive');
        }
        toggleBtn.addEventListener('click', () => toggleRuleStatus(rule.id));
        tdStatus.appendChild(toggleBtn);
        tr.appendChild(tdStatus);

        const tdActions = document.createElement('td');
        tdActions.className = 'u-nowrap';

        const btnEdit = document.createElement('button');
        btnEdit.className = 'btn-icon';
        btnEdit.title = t('ui_rules.edit');
        btnEdit.innerHTML = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/>
            <path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/>
        </svg>`;
        btnEdit.addEventListener('click', () => openEditRuleModal(rule.id));
        tdActions.appendChild(btnEdit);

        tdActions.appendChild(document.createTextNode(' '));
        const btnDelete = document.createElement('button');
        btnDelete.className = 'btn-icon btn-icon-danger';
        btnDelete.title = t('ui_rules.delete');
        btnDelete.innerHTML = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <polyline points="3 6 5 6 21 6"/>
            <path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/>
            <line x1="10" y1="11" x2="10" y2="17"/>
            <line x1="14" y1="11" x2="14" y2="17"/>
        </svg>`;
        btnDelete.addEventListener('click', () => deleteRuleFromTab(rule.id, rule.employee_name || ''));
        tdActions.appendChild(btnDelete);

        tr.appendChild(tdActions);
        tbody.appendChild(tr);
    });
}

async function toggleRuleStatus(ruleId) {
    try {
        await api.put(`availability-rules/${ruleId}/toggle`);
        await loadAvailabilityRules();
        renderRules();
    } catch (error) {
        console.error('Failed to toggle rule:', error);
        if (!error.alreadyShown) await showAlert(t('ui_rules.toggle_error'));
    }
}

async function deleteRuleFromTab(ruleId, context = '') {
    // The employee name goes into the confirmation
    const question = context
        ? `${t('ui_rules.delete_confirm')}\n\n${context}`
        : t('ui_rules.delete_confirm');
    if (!await showConfirm(question)) {
        return;
    }

    try {
        await api.delete(`availability-rules/${ruleId}`);
        await loadAvailabilityRules();
        renderRules();
    } catch (error) {
        console.error('Failed to delete rule:', error);
        if (!error.alreadyShown) await showAlert(t('ui_rules.delete_error'));
    }
}

export function openCreateRuleModal() {
    openAvailabilityModal(null, null, true);
}

async function openEditRuleModal(ruleId) {
    for (const employeeId in data.availabilityRules) {
        const rule = data.availabilityRules[employeeId].find(r => r.id == ruleId);
        if (rule) {
            const employee = data.employees.find(m => m.id === employeeId);
            if (employee) {
                // Edit the rule only once the dialog has loaded
                await openAvailabilityModal(employeeId, employee.name, true);
                editAvailabilityRule(rule);
            }
            break;
        }
    }
}
