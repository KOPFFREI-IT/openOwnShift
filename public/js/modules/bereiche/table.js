/**
 * Areas: table with filters and sorting
 */

import { data } from '../../core/data.js';
import { showAlert, showConfirm } from '../../ui/dialogs.js';
import { deleteAreaAPI, loadAreas } from './api.js';
import { loadEmployees } from '../../core/laden.js';
import { openAreaModal } from './modal.js';
import { canLead } from '../../core/rollen.js';
import { t, tHtml } from '../../core/i18n.js';

let areaFilter = {
    employees: 'all', // 'all', 'none', 'some'
    minCount: null, // number or null: only areas with more than X employees
    lead: 'all', // 'all', 'with-lead', 'without-lead'
    sort: 'name-asc', // 'name-asc', 'name-desc', 'count-asc', 'count-desc'
    search: ''
};

/**
 * @param {number} areaId
 * @returns {number} number of employees assigned to the area
 */
function getAreaEmployeeCount(areaId) {
    return data.employees.filter(m => {
        if (!m.area_ids) return false;
        return m.area_ids.some(bid => bid == areaId || bid === areaId);
    }).length;
}

/**
 * @param {number} areaId
 * @returns {boolean} true if at least one assigned employee can lead
 */
function areaHasLead(areaId) {
    return data.employees.some(m => {
        if (!m.area_ids) return false;
        const isInArea = m.area_ids.some(bid => bid == areaId || bid === areaId);
        const isLead = canLead(m);
        return isInArea && isLead;
    });
}

/**
 * @returns {Array} areas matching the current filter
 */
function filterAreas() {
    let filtered = [...data.areas];

    if (areaFilter.employees === 'none') {
        filtered = filtered.filter(b => getAreaEmployeeCount(b.id) === 0);
    } else if (areaFilter.employees === 'some') {
        filtered = filtered.filter(b => getAreaEmployeeCount(b.id) > 0);
    }

    // "More than X employees"
    if (areaFilter.minCount !== null && areaFilter.minCount !== '') {
        const minCount = parseInt(areaFilter.minCount);
        if (!isNaN(minCount)) {
            filtered = filtered.filter(b => {
                const count = getAreaEmployeeCount(b.id);
                return count > minCount;
            });
        }
    }

    if (areaFilter.lead !== 'all') {
        filtered = filtered.filter(b => {
            const hasLead = areaHasLead(b.id);

            if (areaFilter.lead === 'with-lead') {
                return hasLead;
            } else if (areaFilter.lead === 'without-lead') {
                return !hasLead;
            }
            return true;
        });
    }

    if (areaFilter.search) {
        const search = areaFilter.search.toLowerCase();
        filtered = filtered.filter(b =>
            b.name.toLowerCase().includes(search)
        );
    }

    return filtered;
}

/**
 * @param {Array} areas
 * @returns {Array} areas in the current sort order
 */
function sortAreas(areas) {
    const sorted = [...areas];

    if (areaFilter.sort === 'name-asc') {
        sorted.sort((a, b) => a.name.localeCompare(b.name));
    } else if (areaFilter.sort === 'name-desc') {
        sorted.sort((a, b) => b.name.localeCompare(a.name));
    } else if (areaFilter.sort === 'count-asc') {
        sorted.sort((a, b) => {
            const countA = getAreaEmployeeCount(a.id);
            const countB = getAreaEmployeeCount(b.id);
            return countA - countB;
        });
    } else if (areaFilter.sort === 'count-desc') {
        sorted.sort((a, b) => {
            const countA = getAreaEmployeeCount(a.id);
            const countB = getAreaEmployeeCount(b.id);
            return countB - countA;
        });
    }

    return sorted;
}

/**
 * @param {number} filtered - number of areas shown
 * @param {number} total - number of all areas
 */
function updateAreaFilterCount(filtered, total) {
    const countElement = document.getElementById('bereiche-filter-count');
    if (countElement) {
        countElement.innerHTML = tHtml('ui_employees.areas_filter_count')
            .replace('{shown}', `<strong>${filtered}</strong>`)
            .replace('{total}', `<strong>${total}</strong>`);
    }
}

export function initializeAreaFilters() {
    // initAreas runs on every switch to the tab, bind the listeners only once
    const bar = document.getElementById('tab-bereiche');
    if (!bar || bar.dataset.filterGebunden) return;
    bar.dataset.filterGebunden = '1';

    const searchInput = document.getElementById('bereiche-search');
    if (searchInput) {
        let debounceTimer;
        searchInput.addEventListener('input', (e) => {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(() => {
                areaFilter.search = e.target.value;
                renderAreas();
            }, 300);
        });
    }

    const employeeFilter = document.getElementById('filter-bereiche-mitarbeiter');
    if (employeeFilter) {
        employeeFilter.addEventListener('change', (e) => {
            areaFilter.employees = e.target.value;
            renderAreas();
        });
    }

    const countInput = document.getElementById('filter-bereiche-count');
    if (countInput) {
        let debounceTimer;
        countInput.addEventListener('input', (e) => {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(() => {
                areaFilter.minCount = e.target.value;
                renderAreas();
            }, 300);
        });
    }

    const leadFilter = document.getElementById('filter-bereiche-lead');
    if (leadFilter) {
        leadFilter.addEventListener('change', (e) => {
            areaFilter.lead = e.target.value;
            renderAreas();
        });
    }

    const sortSelect = document.getElementById('sort-bereiche');
    if (sortSelect) {
        sortSelect.addEventListener('change', (e) => {
            areaFilter.sort = e.target.value;
            renderAreas();
        });
    }

    const resetButton = document.getElementById('reset-bereiche-filter');
    if (resetButton) {
        resetButton.addEventListener('click', () => {
            areaFilter = {
                employees: 'all',
                minCount: null,
                lead: 'all',
                sort: 'name-asc',
                search: ''
            };

            if (searchInput) searchInput.value = '';
            if (employeeFilter) employeeFilter.value = 'all';
            if (countInput) countInput.value = '';
            if (leadFilter) leadFilter.value = 'all';
            if (sortSelect) sortSelect.value = 'name-asc';

            renderAreas();
        });
    }
}

export function renderAreas() {
    const tbody = document.getElementById('bereiche-list');
    tbody.innerHTML = '';

    let filteredAreas = filterAreas();

    filteredAreas = sortAreas(filteredAreas);

    updateAreaFilterCount(filteredAreas.length, data.areas.length);

    filteredAreas.forEach(b => {
        const tr = document.createElement('tr');

        // Clicking the name opens the dialog
        const tdName = document.createElement('td');
        tdName.textContent = b.name;
        tdName.className = 'area-name-link';
        tdName.tabIndex = 0;
        tdName.dataset.tastatur = '';
        tdName.addEventListener('click', () => openAreaModal(b.id));
        tr.appendChild(tdName);

        const tdEmployees = document.createElement('td');
        const assignedCount = getAreaEmployeeCount(b.id);
        const totalCount = data.employees.length;

        const badge = document.createElement('span');
        badge.className = 'area-count-badge';
        badge.setAttribute('role', 'button');
        badge.tabIndex = 0;
        badge.textContent = t('ui_employees.areas_assigned_of', { count: assignedCount, total: totalCount });
        badge.addEventListener('click', () => {
            openAreaModal(b.id, 'mitarbeiter');
        });

        tdEmployees.appendChild(badge);

        if (assignedCount > 0) {
            const namesSpan = document.createElement('span');
            namesSpan.className = 'area-details-link';
            namesSpan.setAttribute('role', 'button');
            namesSpan.tabIndex = 0;
            namesSpan.textContent = t('ui_employees.areas_show_details');
            namesSpan.addEventListener('click', () => {
                openAreaModal(b.id, 'mitarbeiter');
            });
            tdEmployees.appendChild(namesSpan);
        }

        tr.appendChild(tdEmployees);

        const tdActions = document.createElement('td');
        tdActions.className = 'u-nowrap';

        const btnEdit = document.createElement('button');
        btnEdit.className = 'btn-icon';
        btnEdit.title = t('ui_employees.edit');
        btnEdit.innerHTML = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/>
            <path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/>
        </svg>`;
        btnEdit.addEventListener('click', () => openAreaModal(b.id));

        tdActions.appendChild(btnEdit);

        tdActions.appendChild(document.createTextNode(' '));
        const btnDelete = document.createElement('button');
        btnDelete.className = 'btn-icon btn-icon-danger';
        btnDelete.title = t('ui_employees.delete');
        btnDelete.innerHTML = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <polyline points="3 6 5 6 21 6"/>
            <path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/>
            <line x1="10" y1="11" x2="10" y2="17"/>
            <line x1="14" y1="11" x2="14" y2="17"/>
        </svg>`;
        btnDelete.addEventListener('click', () => deleteArea(b.id));

        tdActions.appendChild(btnDelete);
        tr.appendChild(tdActions);

        tbody.appendChild(tr);
    });
}

async function deleteArea(id) {
    if (await showConfirm(t('ui_employees.areas_delete_confirm'))) {
        try {
            await deleteAreaAPI(id);
            // Employees too: the server removed their assignment to the area
            await Promise.all([loadAreas(), loadEmployees()]);
            renderAreas();
        } catch (error) {
            console.error('Failed to delete area:', error);
            // The server names the reason of a conflict (e.g. shifts still planned)
            if (!error.alreadyShown) await showAlert(error.code === 'in_use' ? error.message : t('ui_employees.areas_delete_error'));
        }
    }
}
