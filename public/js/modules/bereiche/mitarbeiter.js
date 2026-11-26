/**
 * Areas: assigning employees in the area dialog
 */

import { loadAreaEmployeesAPI, bulkAssignEmployees } from './api.js';
import { escapeAttr, escapeHtml, formatHours } from '../../core/utils.js';
import { t, tHtml } from '../../core/i18n.js';

/**
 * @param {number} areaId
 * @param {Object} modalState - state of the area dialog
 */
export async function loadAreaEmployees(areaId, modalState) {
    try {
        const response = await loadAreaEmployeesAPI(areaId);
        modalState.employees = response;

        // Remember the original assignment to compare on save
        modalState.originalAssignments = {};
        modalState.employees.forEach(m => {
            modalState.originalAssignments[m.id] = m.is_assigned;
        });

        renderAreaEmployeeList(modalState);
        updateAreaEmployeeCount(modalState);
        updateAreaAssignmentCount(modalState);
    } catch (error) {
        console.error('Failed to load employees:', error);
        throw error;
    }
}

/**
 * @param {Object} modalState
 * @returns {Array} employees matching the dialog's filters
 */
function filterAreaEmployees(modalState) {
    let filtered = [...modalState.employees];

    if (modalState.filter.status === 'assigned') {
        filtered = filtered.filter(m => m.is_assigned === 1);
    } else if (modalState.filter.status === 'unassigned') {
        filtered = filtered.filter(m => m.is_assigned === 0);
    }

    if (modalState.filter.search) {
        const search = modalState.filter.search.toLowerCase();
        filtered = filtered.filter(m =>
            m.name.toLowerCase().includes(search) ||
            (m.email && m.email.toLowerCase().includes(search))
        );
    }

    return filtered;
}

/**
 * @param {Object} modalState
 */
function renderAreaEmployeeList(modalState) {
    const container = document.getElementById('bereich-mitarbeiter-list');
    const filtered = filterAreaEmployees(modalState);

    if (filtered.length === 0) {
        container.innerHTML = `<p class="ma-empty">${tHtml('ui_employees.areas_no_employees')}</p>`;
        return;
    }

    container.innerHTML = filtered.map(m => {
        const changed = modalState.originalAssignments[m.id] !== m.is_assigned;
        const changedClass = changed ? 'changed' : '';

        return `
            <div class="mitarbeiter-checkbox-item ${changedClass}">
                <label>
                    <input type="checkbox"
                           data-employee-id="${escapeAttr(m.id)}"
                           ${m.is_assigned ? 'checked' : ''}>
                    <span><strong>${escapeHtml(m.name)}</strong></span>
                    <span class="mitarbeiter-meta">
                        <span>${tHtml('ui_employees.areas_hours_per_week', { hours: formatHours(m.weekly_hours) })}</span>
                        ${m.can_lead ? `<span class="lead-tag">${tHtml('ui_employees.lead_short')}</span>` : ''}
                    </span>
                </label>
            </div>
        `;
    }).join('');

    container.querySelectorAll('input[type="checkbox"]').forEach(cb => {
        cb.addEventListener('change', (e) => {
            const mid = e.target.dataset.employeeId;
            const employee = modalState.employees.find(m => m.id === mid);
            if (employee) {
                employee.is_assigned = e.target.checked ? 1 : 0;
                renderAreaEmployeeList(modalState);
                updateAreaAssignmentCount(modalState);
            }
        });
    });
}

/**
 * Binds search, status filter and "select all" of the employee tab
 * @param {Object} modalState
 */
export function initializeAreaEmployeeFilters(modalState) {
    const searchInput = document.getElementById('bereich-mitarbeiter-search');
    if (searchInput) {
        searchInput.value = '';
        let debounceTimer;
        const newInput = searchInput.cloneNode(true);
        searchInput.parentNode.replaceChild(newInput, searchInput);

        newInput.addEventListener('input', (e) => {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(() => {
                modalState.filter.search = e.target.value;
                renderAreaEmployeeList(modalState);
            }, 300);
        });
    }

    const statusFilter = document.getElementById('bereich-mitarbeiter-filter');
    if (statusFilter) {
        statusFilter.value = 'all';
        const newFilter = statusFilter.cloneNode(true);
        statusFilter.parentNode.replaceChild(newFilter, statusFilter);

        newFilter.addEventListener('change', (e) => {
            modalState.filter.status = e.target.value;
            renderAreaEmployeeList(modalState);
        });
    }

    // Toggles: selects all shown employees, or clears them when all are selected
    const selectAllBtn = document.getElementById('select-all-mitarbeiter');
    if (selectAllBtn) {
        const newBtn = selectAllBtn.cloneNode(true);
        selectAllBtn.parentNode.replaceChild(newBtn, selectAllBtn);

        newBtn.addEventListener('click', () => {
            const filtered = filterAreaEmployees(modalState);
            const allChecked = filtered.every(m => m.is_assigned === 1);

            filtered.forEach(m => {
                m.is_assigned = allChecked ? 0 : 1;
            });

            renderAreaEmployeeList(modalState);
            updateAreaAssignmentCount(modalState);
        });
    }
}

/**
 * Binds the bulk buttons (all leads, all full-time employees)
 * @param {Object} modalState
 */
export function initializeAreaBulkActions(modalState) {
    const leadBtn = document.getElementById('bulk-assign-lead');
    if (leadBtn) {
        const newBtn = leadBtn.cloneNode(true);
        leadBtn.parentNode.replaceChild(newBtn, leadBtn);

        newBtn.addEventListener('click', () => {
            modalState.employees.forEach(m => {
                if (m.can_lead) {
                    m.is_assigned = 1;
                }
            });
            renderAreaEmployeeList(modalState);
            updateAreaAssignmentCount(modalState);
        });
    }

    const fullTimeBtn = document.getElementById('bulk-assign-vollzeit');
    if (fullTimeBtn) {
        const newBtn = fullTimeBtn.cloneNode(true);
        fullTimeBtn.parentNode.replaceChild(newBtn, fullTimeBtn);

        newBtn.addEventListener('click', () => {
            modalState.employees.forEach(m => {
                if (m.weekly_hours > 30) {
                    m.is_assigned = 1;
                }
            });
            renderAreaEmployeeList(modalState);
            updateAreaAssignmentCount(modalState);
        });
    }
}

/**
 * Badge with the number of assigned employees on the tab
 * @param {Object} modalState
 */
function updateAreaEmployeeCount(modalState) {
    const badge = document.getElementById('bereich-mitarbeiter-count');
    if (badge) {
        const assigned = modalState.employees.filter(m => m.is_assigned === 1).length;
        badge.textContent = `(${assigned})`;
        badge.hidden = assigned === 0;
    }
}

/**
 * @param {Object} modalState
 */
function updateAreaAssignmentCount(modalState) {
    updateAreaEmployeeCount(modalState);

    const countSpan = document.getElementById('bereich-assignment-count');
    if (countSpan) {
        const assigned = modalState.employees.filter(m => m.is_assigned === 1).length;
        const total = modalState.employees.length;
        countSpan.textContent = t('ui_employees.areas_selected_count', { count: assigned, total });
    }
}

/**
 * Saves only the changed assignments
 * @param {number} areaId
 * @param {Object} modalState
 */
export async function saveEmployeeAssignments(areaId, modalState) {
    const toAdd = [];
    const toRemove = [];

    modalState.employees.forEach(m => {
        const wasAssigned = modalState.originalAssignments[m.id];
        const isAssigned = m.is_assigned;

        if (wasAssigned === 0 && isAssigned === 1) {
            toAdd.push(m.id);
        } else if (wasAssigned === 1 && isAssigned === 0) {
            toRemove.push(m.id);
        }
    });

    if (toAdd.length > 0 || toRemove.length > 0) {
        await bulkAssignEmployees(areaId, toAdd, toRemove);
    }
}
