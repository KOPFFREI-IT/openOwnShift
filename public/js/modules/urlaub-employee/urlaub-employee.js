/**
 * Leave module for employees
 * Employee portal for leave requests
 */

import { api } from '../../core/api.js';
import { absenceStatus, escapeAttr, escapeHtml, formatDate, formatLocalDate, formatDays, withUnit, safeColor } from '../../core/utils.js';
import { statusBadge } from '../../core/abwesenheitsstatus.js';
import { readableColor } from '../../core/branding.js';
import { showAlert, showConfirm, showNotification } from '../../ui/dialogs.js';
import { t, tHtml } from '../../core/i18n.js';

let currentYear = new Date().getFullYear();
let allowances = [];
let allowancesNextYear = [];
let requests = [];
let initialized = false;
let deadlineStatus = null;
let requestableTypes = [];
let specialLeaveReasons = [];
let requestOptionsLoaded = Promise.resolve(); // types and special leave reasons for the request dialog
// What the portal offers (from the leave settings, see /leave/allowance)
let portalSettings = { team_calendar: true, cancellation: true, cancellation_deadline_days: 0 };

/** Shows or hides an element of the portal (hidden attribute) */
function show(element, visible) {
    if (!element) return;
    element.hidden = !visible;
}

/** Opens or closes a portal dialog (hidden attribute; .modal needs display: flex to show) */
function showDialog(modal, open) {
    if (!modal) return;
    modal.hidden = !open;
    modal.style.display = open ? 'flex' : '';
}

const isVisible = (element) => Boolean(element) && !element.hidden;

/**
 * Initialisation
 */
export async function init() {
    try {
        currentYear = new Date().getFullYear();

        const yearElement = document.getElementById('urlaub-jahr');
        if (yearElement) {
            yearElement.textContent = currentYear;
        }

        // Register event listeners only once
        if (!initialized) {
            setupEventListeners();
            initialized = true;
        }

        // Load the options for the request dialog in parallel; the dialog waits for
        // them so it does not open with an empty type selection
        requestOptionsLoaded = Promise.all([loadRequestableTypes(), loadSpecialLeaveReasons(), loadSubstitutes()]);

        await loadAllowances();
        await loadAllowancesNextYear();
        await loadMyRequests();
        await checkDeadlineStatus();
        await requestOptionsLoaded;
    } catch (error) {
        console.error('Failed to initialise the leave module:', error);
        throw error;
    }
}

/**
 * Checks the request deadline and points it out in advance (the backend
 * rejects late requests). The button stays active: requests for later years
 * are allowed after the deadline as well.
 */
async function checkDeadlineStatus() {
    const deadlineHint = document.getElementById('deadline-hinweis');

    try {
        deadlineStatus = await api.get('leave/deadline-status');
    } catch (error) {
        console.error('Failed to load the deadline status:', error);
        deadlineStatus = null;
    }

    if (deadlineHint) {
        if (deadlineStatus && deadlineStatus.active && deadlineStatus.allowed === false) {
            deadlineHint.textContent = t('ui_leave_employee.deadline_hint', {
                message: deadlineStatus.message || t('ui_leave_employee.deadline_expired'),
            });
            show(deadlineHint, true);
        } else {
            show(deadlineHint, false);
        }
    }
}

function setupEventListeners() {
    // Request leave
    const btnRequest = document.getElementById('btn-urlaub-beantragen');
    if (btnRequest) {
        btnRequest.addEventListener('click', async () => {
            await requestOptionsLoaded;
            openLeaveRequestModal();
        });
    }
    
    // Team calendar
    const btnTeamCalendar = document.getElementById('btn-team-kalender');
    if (btnTeamCalendar) {
        btnTeamCalendar.addEventListener('click', () => openTeamCalendarModal());
    }
    
    // Dialog: leave request
    const modalLeaveRequest = document.getElementById('modal-urlaubsantrag');
    const btnCancelRequest = document.getElementById('btn-cancel-urlaubsantrag');
    const formRequest = document.getElementById('form-urlaubsantrag');
    
    if (modalLeaveRequest) {
        modalLeaveRequest.addEventListener('click', (e) => {
            if (e.target === modalLeaveRequest) closeLeaveRequestModal();
        });
    }
    
    if (btnCancelRequest) {
        btnCancelRequest.addEventListener('click', () => closeLeaveRequestModal());
    }
    
    if (formRequest) {
        formRequest.addEventListener('submit', (e) => {
            e.preventDefault();
            submitLeaveRequest();
        });
        
        // Flatpickr handles date changes in openLeaveRequestModal()
    }

    document.getElementById('urlaub-typ')?.addEventListener('change', (e) => handleTypeChange(e.target.value));
    document.getElementById('urlaub-sonderurlaub-grund')?.addEventListener('change', (e) => handleSpecialLeaveReasonChange(e.target.value));
    for (const id of ['urlaub-halb-start', 'urlaub-halb-ende', 'urlaub-vertretung']) {
        document.getElementById(id)?.addEventListener('change', () => checkLeaveRequest());
    }
    
    // Dialog: team calendar
    const modalTeamCalendar = document.getElementById('modal-team-kalender');
    const btnCloseTeamCalendar = document.getElementById('btn-close-team-kalender');
    
    if (modalTeamCalendar) {
        modalTeamCalendar.addEventListener('click', (e) => {
            if (e.target === modalTeamCalendar) closeTeamCalendarModal();
        });
    }
    
    if (btnCloseTeamCalendar) {
        btnCloseTeamCalendar.addEventListener('click', () => closeTeamCalendarModal());
    }

    // Buttons of the request cards (the list is rebuilt on every load)
    const requestList = document.getElementById('meine-antraege-list');
    if (requestList) {
        requestList.addEventListener('click', (e) => {
            const button = e.target.closest('[data-action]');
            if (!button) return;
            const id = Number(button.dataset.antragId);
            if (button.dataset.action === 'antrag-zurueckziehen') withdrawRequest(id);
            if (button.dataset.action === 'storno-beantragen') showCancellationModal(id);
        });
    }
}

/**
 * Loads the allowances
 */
async function loadAllowances() {
    try {
        const response = await api.get(`/leave/allowance?year=${currentYear}`);
        allowances = response.allowances || [];
        portalSettings = response.portal || portalSettings;
        // Team calendar only if leave management has enabled it
        const button = document.getElementById('btn-team-kalender');
        show(button, Boolean(portalSettings.team_calendar));
        renderAllowanceCards();
    } catch (error) {
        document.getElementById('kontingent-cards').innerHTML = 
            '<div class="u-danger">' + tHtml('ui_leave_employee.load_allowances_error', { error: error.message || t('ui_leave_employee.unknown') }) + '</div>';
        throw error; // init() stops; the message is already shown in the allowance area
    }
}

/**
 * Loads the allowances for next year
 */
async function loadAllowancesNextYear() {
    try {
        const nextYear = currentYear + 1;
        const response = await api.get(`/leave/allowance?year=${nextYear}`);
        allowancesNextYear = response.allowances || [];
        renderNextYearPreview();
    } catch (error) {
        // Failing to load next year is not critical
        console.warn('Allowances for next year not available yet:', error);
        allowancesNextYear = [];
        renderNextYearPreview();
    }
}

/**
 * Loads the requestable absence types
 */
async function loadRequestableTypes() {
    try {
        requestableTypes = await api.get('/leave/types/requestable');
    } catch (error) {
        console.error('Failed to load requestable types:', error);
        requestableTypes = [{ id: 'vacation', name: t('ui_leave_employee.vacation'), has_allowance: 1 }];
    }
}

/** Possible substitutes (colleagues from the same areas) for the request dialog */
async function loadSubstitutes() {
    const select = document.getElementById('urlaub-vertretung');
    if (!select) return;
    try {
        const colleagues = await api.get('/leave/substitutes', { showErrors: false });
        select.innerHTML = `<option value="">${tHtml('ui_leave_employee.substitute_none')}</option>` +
            colleagues.map(k => `<option value="${escapeAttr(k.id)}">${escapeHtml(k.name)}</option>`).join('');
    } catch (error) {
        console.warn('Failed to load substitutes:', error);
    }
}

/** Selected half days, special leave reason and substitute as fields for preview and request */
function extraFields() {
    const fields = {};
    const reason = document.getElementById('urlaub-sonderurlaub-grund')?.value;
    if (document.getElementById('urlaub-typ')?.value === 'special_leave' && reason) {
        fields.special_leave_reason_id = parseInt(reason);
    }
    if (isVisible(document.getElementById('urlaub-halbe-tage-group'))) {
        if (document.getElementById('urlaub-halb-start')?.checked) fields.half_day_start = 1;
        if (document.getElementById('urlaub-halb-ende')?.checked) fields.half_day_end = 1;
    }
    const substitute = document.getElementById('urlaub-vertretung')?.value;
    if (substitute) fields.substitute_id = substitute;
    return fields;
}

/** Loads the special leave reasons */
async function loadSpecialLeaveReasons() {
    try {
        specialLeaveReasons = await api.get('/leave/special-leave-reasons');
    } catch (error) {
        console.error('Failed to load special leave reasons:', error);
        specialLeaveReasons = [];
    }
}

/** Leave taken in advance in the previous year (negative carry-over), already deducted from the total */
function advanceNote(k) {
    if (!(Number(k.carry_over) < 0)) return '';
    return `<span>${tHtml('ui_leave_employee.advance_from', { year: Number(k.year) - 1, days: withUnit(Math.abs(Number(k.carry_over)), t('ui_leave_employee.day'), t('ui_leave_employee.days')) })}</span>`;
}

function renderAllowanceCards() {
    const container = document.getElementById('kontingent-cards');
    if (!container) return;
    
    if (allowances.length === 0) {
        container.innerHTML = `<div class="u-secondary">${tHtml('ui_leave_employee.no_allowances')}</div>`;
        return;
    }
    
    let html = '';
    allowances.forEach(k => {
        // Use the values computed by the backend (including carry-over expiry), fallback if the total is missing
        const total = k.total ?? ((k.entitlement || 0) + (k.carry_over || 0));
        const requested = k.requested || 0;
        const available = k.available ?? (total - (k.taken || 0) - (k.planned || 0));
        const stillRequestable = k.available_after_requests ?? (available - requested);
        const percent = total > 0 ? Math.min(100, Math.max(0, Math.round((stillRequestable / total) * 100))) : 0;

        // Bar color: good (above 50 %), medium (above 20 %), otherwise low
        const barClass = percent > 50 ? 'balken-gut' : percent > 20 ? 'balken-mittel' : '';

        const color = safeColor(k.type_color, '#3b82f6');

        html += `
            <div class="stat-card" data-style-background="${escapeAttr(`linear-gradient(135deg, ${color}15 0%, white 100%)`)}">
                <div class="urlaub-portal-kontingent">
                    <div class="urlaub-portal-typ">${escapeHtml(k.type_name)}</div>
                    <div class="urlaub-portal-zahl" data-style-color="${escapeAttr(readableColor(color))}">${formatDays(stillRequestable)}</div>
                    <div class="u-text-13 u-secondary">${tHtml('ui_leave_employee.of_days_requestable', { total: formatDays(total) })}</div>
                </div>

                <div class="urlaub-portal-balken">
                    <div class="${barClass}" data-style-width="${percent}%"></div>
                </div>

                <div class="urlaub-portal-zeile">
                    <span>${tHtml('ui_leave_employee.taken', { days: formatDays(k.taken) })}</span>
                    <span>${tHtml('ui_leave_employee.planned', { days: formatDays(k.planned) })}</span>
                    ${requested > 0 ? `<span>${tHtml('ui_leave_employee.requested', { days: formatDays(requested) })}</span>` : ''}
                    ${advanceNote(k)}
                </div>
            </div>
        `;
    });
    
    container.innerHTML = html;
}

/**
 * Renders the preview for next year
 */
function renderNextYearPreview() {
    const container = document.getElementById('next-year-preview');
    if (!container) return;
    
    const nextYear = currentYear + 1;
    
    if (allowancesNextYear.length === 0) {
        container.innerHTML = '';
        return;
    }
    
    let previewHtml = '<div class="urlaub-portal-vorschau">';
    previewHtml += `<div class="urlaub-portal-vorschau-titel">${tHtml('ui_leave_employee.preview_year', { year: nextYear })}</div>`;
    previewHtml += '<div class="u-flex u-gap-16 u-wrap">';
    
    allowancesNextYear.forEach(k => {
        // Use the values computed by the backend (including carry-over expiry), fallback if the total is missing
        const total = k.total ?? ((k.entitlement || 0) + (k.carry_over || 0));
        const requested = k.requested || 0;
        const available = k.available ?? (total - (k.taken || 0) - (k.planned || 0));
        const stillRequestable = k.available_after_requests ?? (available - requested);

        previewHtml += `
            <div class="urlaub-portal-vorschau-typ">
                <div class="urlaub-portal-vorschau-name">${escapeHtml(k.type_name)}</div>
                <div class="urlaub-portal-vorschau-zahl" data-style-color="${escapeAttr(readableColor(safeColor(k.type_color, '#3b82f6')))}">${formatDays(stillRequestable)} <span class="urlaub-portal-vorschau-von">${tHtml('ui_leave_employee.of_days', { total: formatDays(total) })}</span></div>
                <div class="urlaub-portal-vorschau-zeile">
                    <span>${tHtml('ui_leave_employee.taken', { days: formatDays(k.taken) })}</span>
                    <span>${tHtml('ui_leave_employee.planned', { days: formatDays(k.planned) })}</span>
                    ${requested > 0 ? `<span>${tHtml('ui_leave_employee.requested', { days: formatDays(requested) })}</span>` : ''}
                    ${advanceNote(k)}
                </div>
            </div>
        `;
    });
    
    previewHtml += '</div></div>';
    container.innerHTML = previewHtml;
}

/**
 * Loads the own requests
 */
async function loadMyRequests() {
    try {
        requests = await api.get('/leave/requests/mine');
        renderMyRequests();
    } catch (error) {
        console.error('Failed to load requests:', error);
        document.getElementById('meine-antraege-list').innerHTML = 
            '<div class="u-danger">' + tHtml('ui_leave_employee.load_requests_error', { error: error.message || t('ui_leave_employee.unknown') }) + '</div>';
        throw error;
    }
}

function renderMyRequests() {
    const container = document.getElementById('meine-antraege-list');
    if (!container) return;

    if (requests.length === 0) {
        container.innerHTML = `<div class="urlaub-portal-leer">${tHtml('ui_leave_employee.no_requests')}</div>`;
        return;
    }

    let html = '<div class="u-grid u-gap-12">';

    requests.forEach(a => {
        const effectiveStatus = absenceStatus(a);
        const fromDate = formatDate(a.start_date);
        const toDate = formatDate(a.end_date);
        // Compared as text with today's date in local time (cancellation until the last day)
        const todayLocal = formatLocalDate(new Date());
        const isPast = a.end_date < todayLocal;
        const enteredByPlanner = a.entered_by_planner == 1 || !a.requested_by;
        const isInactive = effectiveStatus === 'cancelled' || effectiveStatus === 'rejected';

        html += `
            <div class="urlaub-antrag-card${isInactive ? ' urlaub-antrag-inaktiv' : ''}">
                <div class="urlaub-antrag-info">
                    <div class="urlaub-antrag-kopfzeile">
                        <span class="u-bold" data-style-color="${escapeAttr(readableColor(safeColor(a.type_color, 'inherit')))}">${escapeHtml(a.type_name)}</span>
                        ${statusBadge(a)}
                        ${enteredByPlanner ? `<span class="urlaub-pill-planer">${tHtml('ui_leave_employee.entered_by_planner')}</span>` : ''}
                    </div>
                    <div class="u-text-14 u-secondary">
                        ${fromDate} - ${toDate} (${withUnit(a.days, tHtml('ui_leave_employee.day'), tHtml('ui_leave_employee.days'))})
                    </div>
                    ${a.note ? `<div class="u-text-13 u-muted u-mt-4">${escapeHtml(a.note)}</div>` : ''}
                    ${a.rejection_reason ? `<div class="u-text-13 u-danger u-mt-4">${tHtml('ui_leave_employee.rejection_reason', { reason: a.rejection_reason })}</div>` : ''}
                    ${a.cancellation_reason ? `<div class="u-text-13 abw-warn u-mt-4">${tHtml('ui_leave_employee.cancellation_reason', { reason: a.cancellation_reason })}</div>` : ''}
                </div>
                <div class="urlaub-antrag-actions">
                    ${effectiveStatus === 'requested' ? `
                        <button class="btn-secondary btn-small" data-action="antrag-zurueckziehen" data-antrag-id="${escapeAttr(a.id)}">
                            ${tHtml('ui_leave_employee.cancel')}
                        </button>
                    ` : ''}
                    ${effectiveStatus === 'approved' && !isPast && !a.company_holiday_id && !Number(a.entered_by_planner) && cancellationPossible(a) ? `
                        <button class="btn-secondary btn-small" data-action="storno-beantragen" data-antrag-id="${escapeAttr(a.id)}">
                            ${tHtml('ui_leave_employee.request_cancellation')}
                        </button>
                    ` : ''}
                    ${effectiveStatus === 'cancel_requested' ? `
                        <span class="urlaub-portal-wartet">${tHtml('ui_leave_employee.awaiting_confirmation')}</span>
                    ` : ''}
                </div>
            </div>
        `;
    });

    html += '</div>';
    container.innerHTML = html;
}

// Flatpickr instances
let fromPicker = null;
let toPicker = null;

/**
 * Opens the leave request dialog
 */
function openLeaveRequestModal() {
    const modal = document.getElementById('modal-urlaubsantrag');
    if (!modal) return;

    const fromInput = document.getElementById('urlaub-von');
    const toInput = document.getElementById('urlaub-bis');
    const typeSelect = document.getElementById('urlaub-typ');
    const reasonSelect = document.getElementById('urlaub-sonderurlaub-grund');

    // Reset the form
    document.getElementById('form-urlaubsantrag').reset();
    show(document.getElementById('urlaub-check-result'), false);
    show(document.getElementById('sonderurlaub-grund-group'), false);
    show(document.getElementById('urlaub-bis-group'), true);
    document.getElementById('modal-antrag-title').textContent = t('ui_leave_employee.dialog_title');
    
    // Comment required for vacation (default)
    const noteRequired = document.getElementById('urlaub-notiz-required');
    show(noteRequired, true);
    const noteInput = document.getElementById('urlaub-notiz');
    if (noteInput) noteInput.placeholder = t('ui_leave_employee.note_placeholder_required');
    
    // Fill the type dropdown
    if (typeSelect) {
        typeSelect.innerHTML = requestableTypes.map(type => 
            `<option value="${escapeHtml(type.id)}" data-hat-kontingent="${type.has_allowance}">${escapeHtml(type.name)}</option>`
        ).join('');
    }
    
    // Fill the special leave reasons
    if (reasonSelect) {
        reasonSelect.innerHTML = `<option value="">${tHtml('ui_leave_employee.please_choose')}</option>` +
            specialLeaveReasons.map(g => 
                `<option value="${escapeHtml(String(g.id))}" data-tage="${escapeHtml(String(g.days))}" data-nachweis="${Number(g.requires_proof) ? 1 : 0}">${tHtml(g.days !== 1 ? 'ui_leave_employee.reason_option_days' : 'ui_leave_employee.reason_option_day', { label: g.label, days: String(g.days) })}</option>`
            ).join('');
    }

    // Remove old pickers, if any
    if (fromPicker) fromPicker.destroy();
    if (toPicker) toPicker.destroy();

    // Earliest date: today plus the lead time of the selected type
    const today = earliestDay(document.getElementById('urlaub-typ')?.value || 'vacation');

    // Shared Flatpickr options
    const pickerConfig = {
        locale: 'de',
        dateFormat: 'Y-m-d',
        altInput: true,
        altFormat: 'd.m.Y',
        minDate: today,
        disableMobile: true,
        appendTo: document.body,
        onOpen: function() {
            // Do not scroll the background while the picker is open
            document.body.classList.add('urlaub-picker-offen');
        },
        onClose: function() {
            document.body.classList.remove('urlaub-picker-offen');
        }
    };

    // From picker
    fromPicker = flatpickr(fromInput, {
        ...pickerConfig,
        onChange: function(selectedDates) {
            if (selectedDates.length > 0) {
                // Adjust minDate of the to picker
                toPicker.set('minDate', selectedDates[0]);
                toInput.placeholder = t('ui_leave_employee.choose_date');

                // If to is before from, clear to
                const toDate = toPicker.selectedDates[0];
                if (toDate && toDate < selectedDates[0]) {
                    toPicker.clear();
                }
                
                // Special leave: compute the end date
                const typeId = document.getElementById('urlaub-typ')?.value;
                if (typeId === 'special_leave') {
                    computeSpecialLeaveEnd(formatLocalDate(selectedDates[0]));
                }

                checkLeaveRequest();
            }
        }
    });

    // To picker
    toPicker = flatpickr(toInput, {
        ...pickerConfig,
        onChange: function() {
            checkLeaveRequest();
        }
    });

    // Fields depending on the preselected type (half days, substitute, earliest date)
    if (typeSelect) handleTypeChange(typeSelect.value);
    showDialog(modal, true);
}

/** Is cancellation possible per the settings (allowed and within the deadline before the start)? */
function cancellationPossible(request) {
    if (!portalSettings.cancellation) return false;
    const deadlineDays = portalSettings.cancellation_deadline_days || 0;
    if (deadlineDays <= 0) return true;
    const latest = new Date();
    latest.setDate(latest.getDate() + deadlineDays);
    return request.start_date >= formatLocalDate(latest);
}

/** Earliest selectable date: today plus the type's lead time */
function earliestDay(typeId) {
    const day = new Date();
    day.setHours(0, 0, 0, 0);
    day.setDate(day.getDate() + (Number(requestableTypes.find(entry => entry.id === typeId)?.lead_time_days) || 0));
    return day;
}

/** Reacts to a type change in the dialog */
function handleTypeChange(typeId) {
    fromPicker?.set('minDate', earliestDay(typeId));
    toPicker?.set('minDate', earliestDay(typeId));
    const type = requestableTypes.find(entry => entry.id === typeId);
    // Half days and required substitute depending on the type
    show(document.getElementById('urlaub-halbe-tage-group'), Boolean(Number(type?.half_days_allowed)));
    document.getElementById('urlaub-halb-start').checked = false;
    document.getElementById('urlaub-halb-ende').checked = false;
    const substituteRequired = Number(type?.requires_substitute) === 1;
    show(document.getElementById('urlaub-vertretung-required'), substituteRequired);
    document.getElementById('urlaub-vertretung').required = substituteRequired;
    const reasonGroup = document.getElementById('sonderurlaub-grund-group');
    const toGroup = document.getElementById('urlaub-bis-group');
    const toInput = document.getElementById('urlaub-bis');
    const daysInfo = document.getElementById('sonderurlaub-tage-info');
    const noteRequired = document.getElementById('urlaub-notiz-required');
    const noteInput = document.getElementById('urlaub-notiz');
    
    // Comment required for normal vacation only
    show(noteRequired, typeId === 'vacation');
    if (noteInput) {
        noteInput.placeholder = typeId === 'vacation' 
            ? t('ui_leave_employee.note_placeholder_required')
            : t('ui_leave_employee.note_placeholder_optional');
    }
    
    if (typeId === 'special_leave') {
        // Special leave: show the reason dropdown
        show(reasonGroup, true);
        
        // Reset the reason dropdown
        document.getElementById('urlaub-sonderurlaub-grund').value = '';
        daysInfo.textContent = '';
        
        // The to field is computed, but only after a reason is selected
        show(toGroup, true);
        toInput.disabled = true;
        toInput.placeholder = t('ui_leave_employee.calculated_automatically');
        if (toPicker) toPicker.clear();
    } else {
        // Other types: hide the reason dropdown
        show(reasonGroup, false);
        toInput.disabled = false;
        toInput.placeholder = t('ui_leave_employee.choose_date');
    }
    // Flatpickr shows its replacement field (altInput), it has to follow
    if (toPicker?.altInput) {
        toPicker.altInput.disabled = toInput.disabled;
        toPicker.altInput.placeholder = toInput.placeholder;
    }
    
    // Update the check
    checkLeaveRequest();
}

/**
 * Reacts to a change of the special leave reason
 */
function handleSpecialLeaveReasonChange(reasonId) {
    const option = document.querySelector(`#urlaub-sonderurlaub-grund option[value="${reasonId}"]`);
    const daysInfo = document.getElementById('sonderurlaub-tage-info');
    
    if (option && reasonId) {
        const days = parseFloat(option.dataset.tage);
        const entitlement = t(days !== 1 ? 'ui_leave_employee.entitlement_days' : 'ui_leave_employee.entitlement_day', { days: days });
        daysInfo.textContent = option.dataset.nachweis === '1'
            ? t('ui_leave_employee.entitlement_with_proof', { entitlement: entitlement })
            : entitlement;
        
        // Check the from date and compute the end date
        const fromInput = document.getElementById('urlaub-von');
        if (fromInput.value) {
            computeSpecialLeaveEnd(fromInput.value);
        }
    } else {
        daysInfo.textContent = '';
    }
}

/**
 * Sets the end date of special leave: the server counts the employee's leave
 * days from `from` (YYYY-MM-DD) on, as when counting the request.
 */
async function computeSpecialLeaveEnd(from) {
    const reasonId = document.getElementById('urlaub-sonderurlaub-grund')?.value;
    if (!reasonId || !toPicker) return;
    try {
        const { end_date: to } = await api.get(`/leave/special-leave-end?start_date=${from}&reason_id=${encodeURIComponent(reasonId)}`, { showErrors: false });
        toPicker.setDate(to);
        checkLeaveRequest();
    } catch (error) {
        console.warn('Failed to compute the end of special leave:', error);
    }
}

function closeLeaveRequestModal() {
    showDialog(document.getElementById('modal-urlaubsantrag'), false);
}

// Counts the preview requests: an outdated response shows nothing any more
let checkRequestCounter = 0;

/**
 * A single day is at most half a day: then only one checkbox ("half day
 * only"), otherwise one for the first and one for the last day
 */
function adjustHalfDays(from, to) {
    const singleDay = Boolean(from) && from === to;
    document.getElementById('urlaub-halb-start-text').textContent = t(singleDay ? 'ui_leave_employee.half_day_only' : 'ui_leave_employee.first_day_half');
    show(document.getElementById('urlaub-halb-ende-label'), !singleDay);
    if (singleDay) document.getElementById('urlaub-halb-ende').checked = false;
}

/** Live check of the leave request */
async function checkLeaveRequest() {
    const from = document.getElementById('urlaub-von').value;
    const to = document.getElementById('urlaub-bis').value;
    adjustHalfDays(from, to);
    const typeId = document.getElementById('urlaub-typ')?.value || 'vacation';
    const resultDiv = document.getElementById('urlaub-check-result');
    const requestNumber = ++checkRequestCounter;

    if (!from || !to) {
        show(resultDiv, false);
        return;
    }
    
    try {
        const params = new URLSearchParams({ start_date: from, end_date: to, type_id: typeId, ...extraFields() });
        const result = await api.get(`/leave/check?${params}`);
        if (requestNumber !== checkRequestCounter) return;

        show(resultDiv, true);
        resultDiv.classList.toggle('urlaub-pruefung-ok', Boolean(result.ok));
        resultDiv.classList.toggle('urlaub-pruefung-warnung', !result.ok);

        let html = `
            <div class="urlaub-pruefung-tage">${withUnit(result.days, tHtml('ui_leave_employee.working_day'), tHtml('ui_leave_employee.working_days'))}</div>
        `;

        // Allowance info only if the type has an allowance
        const type = requestableTypes.find(entry => entry.id === typeId);
        if (type?.has_allowance && result.still_requestable != null) {
            html += `<div class="u-text-13">${tHtml('ui_leave_employee.still_available', { days: withUnit(result.still_requestable, t('ui_leave_employee.day'), t('ui_leave_employee.days')) })}</div>`;
            if (result.requested > 0) {
                html += `<div class="u-text-12 u-muted u-mt-4">${tHtml('ui_leave_employee.in_open_requests', { days: withUnit(result.requested, t('ui_leave_employee.day'), t('ui_leave_employee.days')) })}</div>`;
            }
        }

        if (result.error) {
            html += `<div class="u-danger u-text-13 u-mt-8">${escapeHtml(result.error)}</div>`;
        }

        if (result.warnings && result.warnings.length > 0) {
            html += '<ul class="urlaub-pruefung-warnungen">';
            result.warnings.forEach(w => html += `<li>${escapeHtml(w.text || w)}</li>`);
            html += '</ul>';
        }

        // Hint for a request across the turn of the year: each year carries its part
        const fromYear = parseInt(from.substring(0, 4), 10);
        const toYear = parseInt(to.substring(0, 4), 10);
        if (type?.has_allowance && toYear > fromYear) {
            html += `<div class="u-text-13 u-mt-8 u-muted">
                ${tHtml('ui_leave_employee.across_year_end', { from_year: fromYear, to_year: toYear })}
            </div>`;
        }

        resultDiv.innerHTML = html;
        
    } catch {
        if (requestNumber === checkRequestCounter) show(resultDiv, false);
    }
}

/**
 * Submits the absence request
 */
async function submitLeaveRequest() {
    const from = document.getElementById('urlaub-von').value;
    const to = document.getElementById('urlaub-bis').value;
    const typeId = document.getElementById('urlaub-typ')?.value || 'vacation';
    const note = document.getElementById('urlaub-notiz').value;
    const specialLeaveReasonId = document.getElementById('urlaub-sonderurlaub-grund')?.value || null;
    
    if (!from || !to) {
        showAlert(t('ui_leave_employee.dates_required'));
        return;
    }
    
    // Comment validation for normal vacation only (at least 3 characters)
    if (typeId === 'vacation' && (!note || note.trim().length < 3)) {
        showAlert(t('ui_leave_employee.comment_required'));
        return;
    }
    
    // Special leave: reason required
    if (typeId === 'special_leave' && !specialLeaveReasonId) {
        showAlert(t('ui_leave_employee.special_reason_required'));
        return;
    }
    
    const payload = {
        start_date: from,
        end_date: to,
        type_id: typeId,
        note: note.trim(),
        ...extraFields()
    };

    try {
        await api.post('/leave/requests', payload);
        
        // Find the type name for the notification
        const typeName = requestableTypes.find(entry => entry.id === typeId)?.name || t('ui_leave_employee.absence');
        showNotification(t('ui_leave_employee.request_submitted', { type: typeName }), 'success');
        closeLeaveRequestModal();
        
        // Reload the data (a request may fall into next year: refresh its preview too)
        await Promise.all([loadAllowances(), loadAllowancesNextYear(), loadMyRequests()]);
        
    } catch (error) {
        // api.js already handles the error (alert dialog)
        console.error('Failed to submit the request:', error);
    }
}

/**
 * Opens the team calendar dialog
 */
async function openTeamCalendarModal() {
    const modal = document.getElementById('modal-team-kalender');
    if (!modal) return;
    
    showDialog(modal, true);
    
    const container = document.getElementById('team-kalender-content');
    container.innerHTML = `<div class="loading">${tHtml('ui_leave_employee.loading')}</div>`;
    
    try {
        const calendar = await api.get('/leave/team-calendar');
        renderTeamCalendar(calendar);
    } catch {
        container.innerHTML = `<div class="u-danger">${tHtml('ui_leave_employee.load_error')}</div>`;
    }
}

function renderTeamCalendar(calendar) {
    const container = document.getElementById('team-kalender-content');
    if (!container) return;
    
    if (calendar.length === 0) {
        container.innerHTML = `<div class="u-text-center u-p-20 u-secondary">${tHtml('ui_leave_employee.no_team_leave')}</div>`;
        return;
    }
    
    let html = '<div class="u-grid u-gap-12">';
    calendar.forEach(k => {
        const fromDate = formatDate(k.start_date);
        const toDate = formatDate(k.end_date);
        
        html += `
            <div class="urlaub-team-eintrag">
                <div>
                    <div class="u-bold u-mb-4">${escapeHtml(k.employee_name)}</div>
                    <div class="u-text-13 u-secondary">${fromDate} - ${toDate}</div>
                </div>
                <div class="urlaub-team-typ" data-style-background-color="${escapeAttr(readableColor(safeColor(k.type_color, '#6b7280')))}">
                    ${escapeHtml(k.type_name)}
                </div>
            </div>
        `;
    });
    html += '</div>';
    
    container.innerHTML = html;
}

function closeTeamCalendarModal() {
    showDialog(document.getElementById('modal-team-kalender'), false);
}

/**
 * Withdraws an open request (status: requested)
 */
async function withdrawRequest(requestId) {
    if (!await showConfirm(t('ui_leave_employee.confirm_cancel'))) {
        return;
    }
    
    try {
        await api.delete(`/leave/requests/${requestId}`);
        showNotification(t('ui_leave_employee.cancelled'), 'success');
        await Promise.all([loadAllowances(), loadAllowancesNextYear(), loadMyRequests()]);
    } catch (error) {
        console.error('Failed to withdraw:', error);
        await reportError(error, t('ui_leave_employee.cancel_error'));
    }
}

/**
 * Reports a failed action on a request. If leave management has handled it
 * meanwhile (409), shows the message and reloads the list.
 */
async function reportError(error, text) {
    if (error.status === 409) {
        await showAlert(error.error || t('ui_leave_employee.already_processed'));
        await Promise.all([loadAllowances(), loadAllowancesNextYear(), loadMyRequests()]);
        return;
    }
    if (!error.alreadyShown) showAlert(t('ui_leave_employee.error_with_detail', { action: text, error: error.error || error.message }));
}

/**
 * Requests cancellation of approved leave
 */
function showCancellationModal(requestId) {
    const request = requests.find(a => a.id === requestId);
    if (!request) {
        showAlert(t('ui_leave_employee.request_not_found'));
        return;
    }
    
    const fromDate = formatDate(request.start_date);
    const toDate = formatDate(request.end_date);
    
    const modal = document.createElement('div');
    modal.className = 'modal urlaub-dialog-offen';
    modal.innerHTML = `
        <div class="modal-content modal-w-500">
            <h3 class="dialog-title">${tHtml('ui_leave_employee.request_cancellation')}</h3>
            
            <p class="u-mb-16 u-secondary">
                ${tHtml('ui_leave_employee.cancellation_intro')}
            </p>
            
            <div class="urlaub-storno-antrag">
                <div class="u-bold u-mb-4" data-style-color="${escapeAttr(readableColor(safeColor(request.type_color, 'inherit')))}">${escapeHtml(request.type_name)}</div>
                <div class="u-text-14">${fromDate} - ${toDate} (${withUnit(request.days, tHtml('ui_leave_employee.day'), tHtml('ui_leave_employee.days'))})</div>
            </div>
            
            <div class="form-group">
                <label for="storno-grund">${tHtml('ui_leave_employee.cancellation_reason_label')}</label>
                <textarea id="storno-grund" class="form-input" rows="3" placeholder="${tHtml('ui_leave_employee.cancellation_reason_placeholder')}"></textarea>
            </div>
            
            <p class="urlaub-storno-hinweis">
                ${tHtml('ui_leave_employee.cancellation_needs_approval')}
            </p>
            
            <div class="modal-actions dialog-actions-compact">
                <button type="button" class="btn-secondary" data-action="abbrechen">${tHtml('ui_leave_employee.abort')}</button>
                <button type="button" class="btn-primary" data-action="absenden">${tHtml('ui_leave_employee.request_cancellation')}</button>
            </div>
        </div>
    `;
    
    document.body.appendChild(modal);
    
    modal.addEventListener('click', (e) => {
        // A click on the background closes
        if (e.target === modal) {
            modal.remove();
            return;
        }
        const action = e.target.closest('[data-action]')?.dataset.action;
        if (action === 'abbrechen') modal.remove();
        if (action === 'absenden') submitCancellationRequest(modal, requestId);
    });
}

/**
 * Submits the cancellation request
 */
async function submitCancellationRequest(modal, requestId) {
    const reason = modal.querySelector('#storno-grund').value || null;
    
    try {
        await api.post(`/leave/requests/${requestId}/cancel-request`, { reason: reason });
        
        // Close only this dialog, not the built-in ones of the portal
        modal.remove();
        
        showNotification(t('ui_leave_employee.cancellation_requested'), 'success');
        
        await loadMyRequests();
        
    } catch (error) {
        console.error('Failed to request the cancellation:', error);
        if (error.status === 409) modal.remove();
        await reportError(error, t('ui_leave_employee.error'));
    }
}
