/**
 * Absences module
 *
 * Managing absences (vacation, sickness, etc.)
 * with filters, sorting and editing
 */

import { api } from '../../core/api.js';
import { data } from '../../core/data.js';
import { showAlert, showConfirm } from '../../ui/dialogs.js';
import { absenceStatus, absenceDays, escapeAttr, escapeHtml, formatDate, formatLocalDate, formatDays, isAbsenceEffective, withUnit, parseLocalDate, safeColor } from '../../core/utils.js';
import { statusBadge } from '../../core/abwesenheitsstatus.js';
import { t, tHtml } from '../../core/i18n.js';
import { loadAbsences, loadWeekAbsences, loadWeekLeads } from '../../core/laden.js';

// State
let currentAbsenceId = null;
let previewRequestId = 0;
let previewListenersInitialized = false;

// Filter state
export let absenceFilter = {
    employee: 'all',
    type: 'all',
    range: 'all',
    status: 'all',
    requestStatus: 'active', // 'active' = approved/requested/cancel_requested
    customFrom: null,
    customTo: null,
    sortBy: 'date-asc'
};

// Statuses listed by default (effective or open)
const ACTIVE_STATUSES = ['approved', 'cancel_requested', 'requested'];

// Filter setters (module exports cannot be reassigned from outside)
export function setFilterEmployee(value) {
    absenceFilter.employee = value;
}
export function setFilterType(value) {
    absenceFilter.type = value;
}
export function setFilterRange(value) {
    absenceFilter.range = value;
}
export function setFilterStatus(value) {
    absenceFilter.status = value;
}
export function setFilterRequestStatus(value) {
    absenceFilter.requestStatus = value;
}
export function setFilterSortBy(value) {
    absenceFilter.sortBy = value;
}
export function setFilterCustomFrom(value) {
    absenceFilter.customFrom = value;
}
export function setFilterCustomTo(value) {
    absenceFilter.customTo = value;
}

// Helpers for the date filters

function isInCurrentWeek(from, to) {
    const today = new Date();
    today.setHours(0, 0, 0, 0);

    // Monday of the current week
    const weekStart = new Date(today);
    const day = weekStart.getDay();
    const diff = day === 0 ? -6 : 1 - day; // Sunday belongs to the week from the previous Monday
    weekStart.setDate(weekStart.getDate() + diff);

    const weekEnd = new Date(weekStart);
    weekEnd.setDate(weekEnd.getDate() + 6);

    return !(to < weekStart || from > weekEnd);
}

function isInCurrentMonth(from, to) {
    const today = new Date();
    const monthStart = new Date(today.getFullYear(), today.getMonth(), 1);
    const monthEnd = new Date(today.getFullYear(), today.getMonth() + 1, 0);

    return !(to < monthStart || from > monthEnd);
}

function isInCustomRange(from, to, customFrom, customTo) {
    if (!customFrom || !customTo) return true;
    const rangeFrom = parseLocalDate(customFrom);
    const rangeTo = parseLocalDate(customTo);

    return !(to < rangeFrom || from > rangeTo);
}

function filterAbsences() {
    let filtered = [...data.absences];
    const today = new Date();
    today.setHours(0, 0, 0, 0);

    // Employee filter
    if (absenceFilter.employee !== 'all') {
        const filterEmployeeId = String(absenceFilter.employee);
        filtered = filtered.filter(a => String(a.employee_id) === filterEmployeeId);
    }

    // Type filter
    if (absenceFilter.type !== 'all') {
        const filterTypeId = String(absenceFilter.type);
        filtered = filtered.filter(a => String(a.type_id) === filterTypeId);
    }

    // Range filter
    if (absenceFilter.range !== 'all') {
        filtered = filtered.filter(a => {
            const from = parseLocalDate(a.start_date);
            const to = parseLocalDate(a.end_date);

            switch(absenceFilter.range) {
                case 'current-week':
                    return isInCurrentWeek(from, to);
                case 'current-month':
                    return isInCurrentMonth(from, to);
                case 'past':
                    return to < today;
                case 'future':
                    return from > today;
                case 'custom':
                    return isInCustomRange(from, to,
                        absenceFilter.customFrom,
                        absenceFilter.customTo);
                default:
                    return true;
            }
        });
    }

    // Request status filter (rejected/cancelled hidden by default)
    if (absenceFilter.requestStatus !== 'all') {
        if (absenceFilter.requestStatus === 'active') {
            filtered = filtered.filter(a => ACTIVE_STATUSES.includes(absenceStatus(a)));
        } else {
            filtered = filtered.filter(a => absenceStatus(a) === absenceFilter.requestStatus);
        }
    }

    // Status filter
    if (absenceFilter.status !== 'all') {
        filtered = filtered.filter(a => {
            const from = parseLocalDate(a.start_date);
            const to = parseLocalDate(a.end_date);

            switch(absenceFilter.status) {
                case 'laufend':
                    return from <= today && to >= today;
                case 'geplant':
                    return from > today;
                case 'abgelaufen':
                    return to < today;
                default:
                    return true;
            }
        });
    }

    return filtered;
}

function calendarDays(startDate, endDate) {
    return Math.round((parseLocalDate(endDate) - parseLocalDate(startDate)) / (1000 * 60 * 60 * 24)) + 1;
}

function formatDateLong(dateStr) {
    return parseLocalDate(dateStr).toLocaleDateString('de-DE', {
        weekday: 'long',
        day: '2-digit',
        month: 'long',
        year: 'numeric'
    });
}

function resetPreview() {
    previewRequestId++;

    const previewEl = document.getElementById('abwesenheit-preview');
    const daysEl = document.getElementById('abwesenheit-preview-tage');
    const detailsEl = document.getElementById('abwesenheit-preview-details');

    if (previewEl) previewEl.hidden = true;
    if (daysEl) daysEl.textContent = '';
    if (detailsEl) detailsEl.innerHTML = '';
}

function setPreview(daysText, detailsLines = [], isError = false) {
    const previewEl = document.getElementById('abwesenheit-preview');
    const daysEl = document.getElementById('abwesenheit-preview-tage');
    const detailsEl = document.getElementById('abwesenheit-preview-details');

    if (!previewEl || !daysEl || !detailsEl) return;

    previewEl.hidden = false;
    daysEl.textContent = daysText;
    daysEl.classList.toggle('abw-vorschau-fehler', isError);
    detailsEl.innerHTML = detailsLines.join('<br>');
}

async function updatePreview() {
    const employeeId = document.getElementById('input-abw-mitarbeiter')?.value;
    const startDate = document.getElementById('input-abw-von')?.value;
    const endDate = document.getElementById('input-abw-bis')?.value;

    if (!employeeId && !startDate && !endDate) {
        resetPreview();
        return;
    }

    const details = [];
    if (startDate) details.push(tHtml('ui_absences.preview_from', { date: formatDateLong(startDate) }));
    if (endDate) details.push(tHtml('ui_absences.preview_to', { date: formatDateLong(endDate) }));

    if (!employeeId || !startDate || !endDate) {
        setPreview(t('ui_absences.preview_incomplete'), details);
        return;
    }

    if (endDate < startDate) {
        setPreview(t('ui_absences.preview_check_date'), [
            ...details,
            tHtml('ui_absences.preview_end_before_start')
        ], true);
        return;
    }

    const requestId = ++previewRequestId;
    setPreview(t('ui_absences.preview_calculating'), details);

    try {
        let checkUrl = `absences/check?${new URLSearchParams({
            employee_id: employeeId, start_date: startDate, end_date: endDate,
            type_id: document.getElementById('input-abw-typ')?.value || '', ...halfDayValues(),
        })}`;
        if (currentAbsenceId) {
            checkUrl += `&exclude_id=${encodeURIComponent(currentAbsenceId)}`;
        }
        const result = await api.get(checkUrl);

        if (requestId !== previewRequestId) return;

        const days = Number(result?.days ?? 0);
        const calendarDayCount = calendarDays(startDate, endDate);

        const previewDetails = [
            ...details,
            tHtml('ui_absences.preview_calendar_period', { days: withUnit(calendarDayCount, t('ui_absences.day'), t('ui_absences.days')) }),
            tHtml('ui_absences.preview_basis')
        ];

        if (result?.overlap) {
            // Escape (type_name is maintained by admins) and make clear that saving is
            // blocked here (the backend rejects with 400).
            const overlapDetails = result.overlap.details.join(', ');
            previewDetails.unshift(`<strong class="u-danger">${tHtml('ui_absences.preview_overlap_with', { details: overlapDetails })}</strong>`);
            setPreview(t('ui_absences.preview_overlap'), previewDetails, true);
        } else {
            setPreview(t('ui_absences.preview_days', { days: formatDays(days) }), previewDetails);
        }
    } catch {
        if (requestId !== previewRequestId) return;

        setPreview(t('ui_absences.preview_failed'), details, true);
    }
}

/** Offer half days only if the selected type allows them */
function showHalfDays() {
    const type = data.absence_types.find(entry => entry.id === document.getElementById('input-abw-typ')?.value);
    const allowed = Number(type?.half_days_allowed) === 1;
    document.getElementById('abw-halbe-tage-gruppe').hidden = !allowed;
    if (!allowed) {
        document.getElementById('input-abw-halb-start').checked = false;
        document.getElementById('input-abw-halb-ende').checked = false;
    }
}

function halfDayValues() {
    return {
        half_day_start: document.getElementById('input-abw-halb-start')?.checked ? 1 : 0,
        half_day_end: document.getElementById('input-abw-halb-ende')?.checked ? 1 : 0,
    };
}

function ensurePreviewListeners() {
    if (previewListenersInitialized) return;

    document.getElementById('input-abw-typ')?.addEventListener('change', () => {
        showHalfDays();
        updatePreview();
    });
    ['input-abw-mitarbeiter', 'input-abw-von', 'input-abw-bis', 'input-abw-halb-start', 'input-abw-halb-ende'].forEach(id => {
        const element = document.getElementById(id);
        element?.addEventListener('change', updatePreview);
        element?.addEventListener('input', updatePreview);
    });

    const fromInput = document.getElementById('input-abw-von');
    const toInput = document.getElementById('input-abw-bis');
    if (fromInput && toInput) {
        fromInput.addEventListener('change', () => {
            if (fromInput.value && (!toInput.value || toInput.value < fromInput.value)) {
                toInput.value = fromInput.value;
                updatePreview();
            }
        });
    }

    previewListenersInitialized = true;
}

function sortAbsences(absences) {
    const sorted = [...absences];

    switch(absenceFilter.sortBy) {
        case 'date-asc':
            sorted.sort((a, b) => a.start_date.localeCompare(b.start_date));
            break;
        case 'date-desc':
            sorted.sort((a, b) => b.start_date.localeCompare(a.start_date));
            break;
        case 'mitarbeiter':
            sorted.sort((a, b) => a.employee_name.localeCompare(b.employee_name));
            break;
        case 'typ':
            sorted.sort((a, b) => a.type_name.localeCompare(b.type_name));
            break;
        case 'dauer':
            sorted.sort((a, b) => absenceDays(b) - absenceDays(a));
            break;
    }

    return sorted;
}

// Only effective absences (approved/cancel_requested) count in the totals;
// rejected, cancelled and still open requests would distort the numbers
function calculateAbsenceStats(absences) {
    const stats = {
        total: absences.length,
        totalDays: 0,
        byType: {}
    };

    absences.filter(isAbsenceEffective).forEach(a => {
        const days = absenceDays(a);

        stats.totalDays += days;

        const typeName = a.type_name;
        if (!stats.byType[typeName]) {
            stats.byType[typeName] = {
                days: 0,
                count: 0,
                color: a.type_color
            };
        }
        stats.byType[typeName].days += days;
        stats.byType[typeName].count += 1;
    });

    return stats;
}

function updateAbsenceStats() {
    const filtered = filterAbsences();
    const stats = calculateAbsenceStats(filtered);

    const filterCountEl = document.getElementById('filter-count-text');
    const totalDaysEl = document.getElementById('total-days-text');

    if (filterCountEl) {
        filterCountEl.textContent = t('ui_absences.filter_count', { shown: filtered.length, total: data.absences.length });
    }
    if (totalDaysEl) {
        totalDaysEl.textContent = t('ui_absences.total_days', { days: withUnit(stats.totalDays, t('ui_absences.day'), t('ui_absences.days')) });
    }

    const container = document.getElementById('stat-cards-container');
    if (!container) return;

    container.innerHTML = '';

    // Show stat cards only if there are absences
    if (Object.keys(stats.byType).length > 0) {
        Object.entries(stats.byType).forEach(([typeName, typeStats]) => {
            const card = document.createElement('div');
            card.className = 'abwesenheit-stat-card';
            // Name and color are maintained by admins: escape, hex colors only
            card.innerHTML = `
                <span class="abw-farbpunkt abw-farbpunkt-klein" data-style-background-color="${escapeAttr(safeColor(typeStats.color))}"></span>
                <strong>${escapeHtml(typeName)}:</strong> ${tHtml('ui_absences.stat_card', { days: withUnit(typeStats.days, t('ui_absences.day'), t('ui_absences.days')), count: typeStats.count })}
            `;
            container.appendChild(card);
        });
        container.hidden = false;
    } else {
        container.hidden = true;
    }
}

export function populateAbsenceFilters() {
    // Fill the employee dropdown
    const employeeSelect = document.getElementById('filter-abwesenheit-mitarbeiter');
    employeeSelect.innerHTML = `<option value="all">${tHtml('ui_absences.filter_all_employees')}</option>`;
    data.employees.forEach(m => {
        const option = document.createElement('option');
        option.value = m.id;
        option.textContent = m.name;
        employeeSelect.appendChild(option);
    });

    // Fill the type dropdown
    const typeSelect = document.getElementById('filter-abwesenheit-typ');
    typeSelect.innerHTML = `<option value="all">${tHtml('ui_absences.filter_all_types')}</option>`;
    data.absence_types.forEach(type => {
        const option = document.createElement('option');
        option.value = type.id;
        option.textContent = type.name;
        typeSelect.appendChild(option);
    });

    keepSelection(employeeSelect, 'employee');
    keepSelection(typeSelect, 'type');
}

/**
 * After the list is rebuilt, shows the filtered selection again; if it no
 * longer exists, "all" applies again
 */
function keepSelection(select, key) {
    select.value = absenceFilter[key];
    if (select.value !== absenceFilter[key]) {
        select.value = 'all';
        absenceFilter[key] = 'all';
    }
}

export function resetAbsenceFilter() {
    absenceFilter = {
        employee: 'all',
        type: 'all',
        range: 'all',
        status: 'all',
        requestStatus: 'active',
        customFrom: null,
        customTo: null,
        sortBy: 'date-asc'
    };

    document.getElementById('filter-abwesenheit-mitarbeiter').value = 'all';
    document.getElementById('filter-abwesenheit-typ').value = 'all';
    document.getElementById('filter-abwesenheit-zeitraum').value = 'all';
    document.getElementById('filter-abwesenheit-status').value = 'all';
    const requestStatusSelect = document.getElementById('filter-abwesenheit-antragsstatus');
    if (requestStatusSelect) requestStatusSelect.value = 'active';
    document.getElementById('sort-abwesenheiten').value = 'date-asc';
    document.getElementById('custom-von').value = '';
    document.getElementById('custom-bis').value = '';
    document.getElementById('custom-date-range').hidden = true;

    renderAbsences();
}

export function renderAbsences() {
    const tbody = document.getElementById('abwesenheiten-list');
    if (!tbody) return;

    tbody.innerHTML = '';

    const filtered = filterAbsences();
    const sorted = sortAbsences(filtered);

    updateAbsenceStats();

    if (sorted.length === 0) {
        const tr = document.createElement('tr');
        if (data.absences.length === 0) {
            tr.innerHTML = `<td colspan="8" class="abw-leer">${tHtml('ui_absences.none_recorded')}</td>`;
        } else {
            tr.innerHTML = `<td colspan="8" class="abw-leer">${tHtml('ui_absences.none_found')} <a href="#" data-action="filter-zuruecksetzen">${tHtml('ui_absences.reset_filter')}</a></td>`;
            tr.querySelector('[data-action="filter-zuruecksetzen"]').addEventListener('click', (e) => {
                e.preventDefault();
                resetAbsenceFilter();
            });
        }
        tbody.appendChild(tr);
        return;
    }

    sorted.forEach(absence => {
        const tr = document.createElement('tr');
        const dayCount = absenceDays(absence);

        // Show ineffective absences (rejected/cancelled) greyed out
        if (!isAbsenceEffective(absence) && absenceStatus(absence) !== 'requested') {
            tr.classList.add('abw-inaktiv');
        }

        tr.innerHTML = `
            <td>${escapeHtml(absence.employee_name)}</td>
            <td><span class="abw-farbpunkt" data-style-background-color="${escapeAttr(safeColor(absence.type_color, '#6b7280'))}"></span>${escapeHtml(absence.type_name)}</td>
            <td>${formatDate(absence.start_date)}</td>
            <td>${formatDate(absence.end_date)}</td>
            <td>${formatDays(dayCount)}</td>
            <td>${statusBadge(absence)}</td>
            <td>${escapeHtml(absence.note || '-')}</td>
        `;

        const tdActions = document.createElement('td');
        tdActions.className = 'u-nowrap';

        const btnEdit = document.createElement('button');
        btnEdit.className = 'btn-icon';
        btnEdit.title = t('ui_absences.edit');
        btnEdit.innerHTML = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/>
            <path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/>
        </svg>`;
        btnEdit.addEventListener('click', () => openAbsenceModal(absence.id));

        tdActions.appendChild(btnEdit);

        tdActions.appendChild(document.createTextNode(' '));
        const btnDelete = document.createElement('button');
        btnDelete.className = 'btn-icon btn-icon-danger';
        btnDelete.title = t('ui_absences.delete');
        btnDelete.innerHTML = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <polyline points="3 6 5 6 21 6"/>
            <path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/>
            <line x1="10" y1="11" x2="10" y2="17"/>
            <line x1="14" y1="11" x2="14" y2="17"/>
        </svg>`;
        // Context for the delete confirmation (name, type, period)
        const deleteContext = t('ui_absences.delete_context', {
            employee: absence.employee_name, type: absence.type_name, from: formatDate(absence.start_date), to: formatDate(absence.end_date)
        });
        btnDelete.addEventListener('click', () => deleteAbsence(absence.id, deleteContext));

        tdActions.appendChild(btnDelete);
        tr.appendChild(tdActions);

        tbody.appendChild(tr);
    });
}

export function openAbsenceModal(id = null, employeeId = null) {
    currentAbsenceId = id;
    const modal = document.getElementById('modal-abwesenheit');
    const title = document.getElementById('modal-abwesenheit-title');
    const employeeSelect = document.getElementById('input-abw-mitarbeiter');
    const typeSelect = document.getElementById('input-abw-typ');

    // Fill the employee dropdown
    employeeSelect.innerHTML = '';
    data.employees.forEach(m => {
        const option = document.createElement('option');
        option.value = m.id;
        option.textContent = m.name;
        employeeSelect.appendChild(option);
    });

    // Fill the type dropdown
    typeSelect.innerHTML = '';
    data.absence_types.forEach(type => {
        const option = document.createElement('option');
        option.value = type.id;
        option.textContent = type.name;
        typeSelect.appendChild(option);
    });

    if (id) {
        title.textContent = t('ui_absences.dialog_edit');
        const absence = data.absences.find(a => a.id === id);
        if (absence) {
            // Absences of inactive employees: they are not in the selection
            if (!data.employees.some(m => String(m.id) === String(absence.employee_id))) {
                const option = document.createElement('option');
                option.value = absence.employee_id;
                option.textContent = t('ui_absences.employee_inactive', { name: absence.employee_name });
                employeeSelect.appendChild(option);
            }
            document.getElementById('input-abw-mitarbeiter').value = absence.employee_id;
            document.getElementById('input-abw-typ').value = absence.type_id;
            document.getElementById('input-abw-von').value = absence.start_date;
            document.getElementById('input-abw-bis').value = absence.end_date;
            document.getElementById('input-abw-notiz').value = absence.note || '';
            document.getElementById('input-abw-halb-start').checked = Number(absence.half_day_start) === 1;
            document.getElementById('input-abw-halb-ende').checked = Number(absence.half_day_end) === 1;
        }
    } else {
        title.textContent = t('ui_absences.add');
        document.getElementById('form-abwesenheit').reset();
        // Today (local time) as the default
        const today = formatLocalDate(new Date());
        document.getElementById('input-abw-von').value = today;
        document.getElementById('input-abw-bis').value = today;

        // Preselect the employee if given
        if (employeeId) {
            document.getElementById('input-abw-mitarbeiter').value = employeeId;
        }
    }

    ensurePreviewListeners();
    showHalfDays();
    updatePreview();
    modal.classList.add('active');
}

export function closeAbsenceModal() {
    const modal = document.getElementById('modal-abwesenheit');
    modal.classList.remove('active');
    modal.style.zIndex = '';
    currentAbsenceId = null;
    resetPreview();
}

export async function saveAbsence(e) {
    e.preventDefault();

    const absence = {
        employee_id: document.getElementById('input-abw-mitarbeiter').value,
        type_id: document.getElementById('input-abw-typ').value,
        start_date: document.getElementById('input-abw-von').value,
        end_date: document.getElementById('input-abw-bis').value,
        note: document.getElementById('input-abw-notiz').value,
        ...halfDayValues()
    };

    try {
        let result;
        if (currentAbsenceId) {
            result = await api.put(`absences/${currentAbsenceId}`, absence);
        } else {
            result = await api.post('absences', absence);
        }

        // Close the dialog first
        closeAbsenceModal();
        
        // Reload the data
        await loadAbsences();
        await loadWeekAbsences();
        await loadWeekLeads();
        renderAbsences();
        
        // Check for shift conflicts and show a warning
        if (result && result.warning && result.warning.kind === 'shift_conflict') {
            const warning = result.warning;
            const weekList = warning.affected_weeks.join(', ');
            
            // Show a detailed warning
            await showAlert(t('ui_absences.shift_conflict', {
                message: warning.message, weeks: weekList, count: warning.shift_count
            }));
        }
    } catch (error) {
        console.error('Failed to save the absence:', error);
        // No second, generic dialog if the api layer already showed the specific
        // backend message (e.g. an overlap).
        if (!error?.alreadyShown) {
            await showAlert(t('ui_absences.save_error'));
        }
    }
}

async function deleteAbsence(id, context = '') {
    // Include the context (employee/period) in the question
    const question = context
        ? t('ui_absences.delete_confirm_context', { context: context })
        : t('ui_absences.delete_confirm');
    if (!await showConfirm(question)) return;

    try {
        await api.delete(`absences/${id}`);

        await loadAbsences();
        await loadWeekAbsences();
        await loadWeekLeads();
        renderAbsences();
    } catch (error) {
        console.error('Failed to delete:', error);
        if (!error.alreadyShown) await showAlert(t('ui_absences.delete_error'));
    }
}



