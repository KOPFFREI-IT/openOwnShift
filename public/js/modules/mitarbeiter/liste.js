/**
 * Employees: filters and table
 */

import { data } from '../../core/data.js';
import { getUsersData, accountOfEmployee, loadUsersData } from './zustand.js';
import { openEmployeeModal } from './dialog.js';
import { deleteEmployee } from './aktionen.js';
import { getLeadLabels } from '../config/rollen.js';
import { ROLE_NAMES, canLead, applyRoles } from '../../core/rollen.js';
import { WEEKDAYS, WEEKDAYS_SHORT, parseUtc, weekdayName } from '../../core/utils.js';
import { t, tHtml } from '../../core/i18n.js';

let employeeFilter = {
    area: 'all',
    lead: 'all',
    accountRole: 'all',
    hours: 'all',
    search: ''
};

function filterEmployees() {
    let filtered = [...data.employees];

    if (employeeFilter.area === 'none') {
        filtered = filtered.filter(m => !m.area_ids || m.area_ids.length === 0);
    } else if (employeeFilter.area !== 'all') {
        const areaId = employeeFilter.area;
        filtered = filtered.filter(m => {
            if (!m.area_ids) return false;
            // Loose comparison: IDs come as strings or numbers
            return m.area_ids.some(bid => bid == areaId || bid === areaId);
        });
    }

    if (employeeFilter.lead === 'lead') {
        filtered = filtered.filter(canLead);
    } else if (employeeFilter.lead === 'mitarbeiter') {
        filtered = filtered.filter(m => m.can_lead === false || m.can_lead === 0 || !m.can_lead);
    }

    // Role of the user account
    if (employeeFilter.accountRole !== 'all') {
        if (employeeFilter.accountRole === 'none') {
            filtered = filtered.filter(m => !getUsersData().some(u => u.employee_id === m.id));
        } else {
            filtered = filtered.filter(m => {
                const user = accountOfEmployee(m.id);
                return user && user.role === employeeFilter.accountRole;
            });
        }
    }

    if (employeeFilter.hours === 'vollzeit') {
        filtered = filtered.filter(m => m.weekly_hours > 30);
    } else if (employeeFilter.hours === 'teilzeit') {
        filtered = filtered.filter(m => m.weekly_hours <= 30);
    }

    if (employeeFilter.search) {
        const search = employeeFilter.search.toLowerCase();
        filtered = filtered.filter(m =>
            m.name.toLowerCase().includes(search) ||
            (m.email && m.email.toLowerCase().includes(search))
        );
    }

    return filtered;
}

function updateEmployeeFilterCount(filtered, total) {
    const countElement = document.getElementById('mitarbeiter-filter-count');
    if (countElement) {
        countElement.innerHTML = tHtml('ui_employees.filter_count')
            .replace('{shown}', `<strong>${filtered}</strong>`)
            .replace('{total}', `<strong>${total}</strong>`);
    }
}

/**
 * Fills the area select of the filter bar and binds the filters.
 * Called after every load of the user accounts; the listeners are bound only once.
 */
export function initializeEmployeeFilters() {
    // Keeps the selected option
    const areaSelect = document.getElementById('filter-bereich');
    if (areaSelect) {
        // Keep the first two options (all/none)
        while (areaSelect.options.length > 2) {
            areaSelect.remove(2);
        }

        data.areas.forEach(b => {
            const option = document.createElement('option');
            option.value = b.id;
            option.textContent = b.name;
            areaSelect.appendChild(option);
        });
        areaSelect.value = employeeFilter.area;
        if (!areaSelect.value) {
            areaSelect.value = 'all';
            employeeFilter.area = 'all';
        }
    }

    bindFilters();
}

function bindFilters() {
    const bar = document.getElementById('tab-mitarbeiter');
    if (!bar || bar.dataset.filterGebunden) return;
    bar.dataset.filterGebunden = '1';

    const searchInput = document.getElementById('mitarbeiter-search');
    if (searchInput) {
        let debounceTimer;
        searchInput.addEventListener('input', (e) => {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(() => {
                employeeFilter.search = e.target.value;
                renderEmployees();
            }, 300);
        });
    }

    const areaFilter = document.getElementById('filter-bereich');
    if (areaFilter) {
        areaFilter.addEventListener('change', (e) => {
            employeeFilter.area = e.target.value;
            renderEmployees();
        });
    }

    const leadFilter = document.getElementById('filter-ma-lead');
    if (leadFilter) {
        leadFilter.addEventListener('change', (e) => {
            employeeFilter.lead = e.target.value;
            renderEmployees();
        });
    }

    const accountRoleFilter = document.getElementById('filter-account-rolle');
    if (accountRoleFilter) {
        accountRoleFilter.addEventListener('change', (e) => {
            employeeFilter.accountRole = e.target.value;
            renderEmployees();
        });
    }

    const hoursFilter = document.getElementById('filter-stunden');
    if (hoursFilter) {
        hoursFilter.addEventListener('change', (e) => {
            employeeFilter.hours = e.target.value;
            renderEmployees();
        });
    }

    const resetButton = document.getElementById('reset-filter');
    if (resetButton) {
        resetButton.addEventListener('click', () => {
            employeeFilter = {
                area: 'all',
                lead: 'all',
                accountRole: 'all',
                hours: 'all',
                search: ''
            };

            if (searchInput) searchInput.value = '';
            if (areaFilter) areaFilter.value = 'all';
            if (leadFilter) leadFilter.value = 'all';
            if (accountRoleFilter) accountRoleFilter.value = 'all';
            if (hoursFilter) hoursFilter.value = 'all';

            renderEmployees();
        });
    }
}

export function renderEmployees() {
    const tbody = document.getElementById('mitarbeiter-list');
    tbody.innerHTML = '';

    const filteredEmployees = filterEmployees();

    updateEmployeeFilterCount(filteredEmployees.length, data.employees.length);

    filteredEmployees.forEach(m => {
        // An area manager only sees the number of areas managed by others
        const names = m.area_ids.map(bid => data.areas.find(b => b.id === bid)?.name).filter(Boolean);
        const others = m.area_ids.length - names.length;
        if (others > 0) names.push(others === 1 ? t('ui_employees.other_area_one') : t('ui_employees.other_areas', { count: others }));
        const areaNames = names.join(', ');
        
        const tr = document.createElement('tr');

        const tdName = document.createElement('td');
        tdName.textContent = m.name;
        if (m.can_lead) {
            const badge = document.createElement('span');
            badge.className = 'lead-tag in-name';
            badge.textContent = getLeadLabels().short || t('ui_employees.lead_short');
            tdName.appendChild(badge);
        }
        tr.appendChild(tdName);

        const tdHours = document.createElement('td');
        tdHours.textContent = m.weekly_hours;
        tr.appendChild(tdHours);

        const tdEmail = document.createElement('td');
        const emailSmall = document.createElement('small');
        emailSmall.textContent = m.email || '-';
        emailSmall.className = m.email ? 'employee-email' : 'employee-email is-empty';
        tdEmail.appendChild(emailSmall);
        tr.appendChild(tdEmail);

        const tdAreas = document.createElement('td');
        const small = document.createElement('small');
        small.textContent = areaNames || '-';
        tdAreas.appendChild(small);
        tr.appendChild(tdAreas);

        const tdWorkDays = document.createElement('td');
        const dayOrder = WEEKDAYS;

        // Consecutive days starting on Monday are shown as one range
        const dayNames = (m.work_days || []).map(weekdayName);
        const sortedDays = dayOrder.filter(day => dayNames.includes(day));
        const isConsecutive = sortedDays.length > 0 && sortedDays.every((day, idx) => {
            if (idx === 0) return dayOrder.indexOf(day) === 0;
            return dayOrder.indexOf(day) === dayOrder.indexOf(sortedDays[idx - 1]) + 1;
        });

        const isMonSun = sortedDays.length === 7;
        const isMonSat = sortedDays.length === 6 && isConsecutive;
        const isMonFri = sortedDays.length === 5 && isConsecutive;

        // tone is the weekday whose color the range badge takes
        const createRangeBadge = (text, tone, title) => {
            const badge = document.createElement('span');
            badge.textContent = text;
            badge.className = `workday-badge tone-${tone}`;
            badge.classList.toggle('is-strict', Boolean(m.work_days_strict));
            badge.title = t(m.work_days_strict ? 'ui_employees.work_days_title_strict' : 'ui_employees.work_days_title_soft', { days: title });
            return badge;
        };
        
        if (!m.work_days || m.work_days.length === 0 || isMonSun) {
            tdWorkDays.appendChild(createRangeBadge(t('ui_employees.days_mon_sun'), 1, t('ui_employees.days_all')));
        } else if (isMonSat) {
            tdWorkDays.appendChild(createRangeBadge(t('ui_employees.days_mon_sat'), 2, t('ui_employees.days_mon_sat_title')));
        } else if (isMonFri) {
            tdWorkDays.appendChild(createRangeBadge(t('ui_employees.days_mon_fri'), 4, t('ui_employees.days_workdays')));
        } else {
            // One badge per day, colored by weekday (mitarbeiter.css)
            const container = document.createElement('div');
            container.className = 'workday-badges';

            sortedDays.forEach(day => {
                const index = dayOrder.indexOf(day);
                const badge = document.createElement('span');
                badge.textContent = WEEKDAYS_SHORT[index] || day;
                badge.className = `workday-badge is-day tone-${index + 1}`;
                badge.classList.toggle('is-strict', Boolean(m.work_days_strict));
                container.appendChild(badge);
            });
            
            container.title = t(m.work_days_strict ? 'ui_employees.work_days_title_strict' : 'ui_employees.work_days_title_soft', { days: sortedDays.join(', ') });
            tdWorkDays.appendChild(container);
        }
        tr.appendChild(tdWorkDays);
        
        const user = accountOfEmployee(m.id);
        
        const tdUsername = document.createElement('td');
        if (user) {
            const strong = document.createElement('strong');
            strong.textContent = user.username;
            strong.className = 'u-text-13';
            tdUsername.appendChild(strong);
        } else {
            tdUsername.innerHTML = '<span class="u-muted">-</span>';
        }
        tr.appendChild(tdUsername);
        
        const tdRole = document.createElement('td');
        if (user) {
            tdRole.textContent = ROLE_NAMES[user.role] || user.role;
            tdRole.className = 'u-text-13';
        } else {
            tdRole.innerHTML = '<span class="u-muted">-</span>';
        }
        tr.appendChild(tdRole);
        
        const tdLoginStatus = document.createElement('td');
        tdLoginStatus.className = 'u-text-12';
        if (user && user.last_login) {
            // Calendar days in local time (11 pm yesterday is "yesterday", not "today")
            const lastLogin = parseUtc(user.last_login);
            const dayOf = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate());
            const daysDiff = Math.round((dayOf(new Date()) - dayOf(lastLogin)) / (1000 * 60 * 60 * 24));
            
            if (daysDiff === 0) {
                tdLoginStatus.innerHTML = `<span class="login-recent">${tHtml('ui_employees.login_today')}</span>`;
            } else if (daysDiff === 1) {
                tdLoginStatus.innerHTML = `<span class="login-recent">${tHtml('ui_employees.login_yesterday')}</span>`;
            } else if (daysDiff < 7) {
                tdLoginStatus.innerHTML = `<span class="login-week">${tHtml('ui_employees.login_days_ago', { days: daysDiff })}</span>`;
            } else {
                tdLoginStatus.innerHTML = `<span class="u-muted">${tHtml('ui_employees.login_days_ago', { days: daysDiff })}</span>`;
            }
        } else if (user) {
            tdLoginStatus.innerHTML = `<span class="u-muted">${tHtml('ui_employees.login_never')}</span>`;
        } else {
            tdLoginStatus.innerHTML = '<span class="u-muted">-</span>';
        }
        tr.appendChild(tdLoginStatus);

        const tdStatus = document.createElement('td');
        tdStatus.className = 'u-text-center';
        const statusBadge = document.createElement('span');
        statusBadge.className = m.active ? 'status-badge active' : 'status-badge inactive';
        statusBadge.textContent = m.active ? t('ui_employees.status_active') : t('ui_employees.status_inactive');
        tdStatus.appendChild(statusBadge);
        tr.appendChild(tdStatus);

        if (!m.active) {
            tr.classList.add('inactive-row');
        }

        const tdActions = document.createElement('td');
        tdActions.className = 'u-nowrap';

        const btnEdit = document.createElement('button');
        btnEdit.className = 'btn-icon';
        btnEdit.title = t('ui_employees.edit');
        btnEdit.innerHTML = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/>
            <path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/>
        </svg>`;
        btnEdit.addEventListener('click', () => openEmployeeModal(m.id));

        tdActions.appendChild(btnEdit);

        tdActions.appendChild(document.createTextNode(' '));
        const btnDelete = document.createElement('button');
        btnDelete.className = 'btn-icon btn-icon-danger';
        btnDelete.title = t('ui_employees.delete');
        btnDelete.dataset.rollen = 'admin planner';
        btnDelete.innerHTML = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <polyline points="3 6 5 6 21 6"/>
            <path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/>
            <line x1="10" y1="11" x2="10" y2="17"/>
            <line x1="14" y1="11" x2="14" y2="17"/>
        </svg>`;
        btnDelete.addEventListener('click', () => deleteEmployee(m.id));
        tdActions.appendChild(btnDelete);

        tr.appendChild(tdActions);
        
        tbody.appendChild(tr);
    });
    applyRoles(tbody);
}

/**
 * Loads the user accounts, fills the filters and renders the employee list.
 * The employees themselves are loaded by core/laden.js (loadEmployees).
 */
export async function showEmployeesWithAccounts() {
    try {
        // Accounts first: the list shows their data
        await loadUsersData();
    } catch (error) {
        console.error('Failed to load user accounts:', error);
    }
    initializeEmployeeFilters();
    renderEmployees();
}
