/**
 * Employee selection
 *
 * Dialog for a shift of the planner: edit the shift details (with breaks),
 * choose the lead, assign employees (list in
 * ui/modals/mitarbeiter-auswahl/liste.js) and page through the shifts of the day
 */

import { api } from '../../core/api.js';
import { data, currentWeek } from '../../core/data.js';
import { showAlert, showConfirm } from '../dialogs.js';
import { escapeHtml, isoWeekday } from '../../core/utils.js';
import { updateShift, confirmAssignment, getLeadWarningsForShift, getLeadEmployees } from '../../modules/smartshifts/helpers.js';
import { updateAllShiftCellsForWeek } from '../../modules/smartshifts/cells.js';
import { renderHoursSidebar } from '../hours-sidebar.js';
import { deleteWeekShift } from './wochenschicht.js';
import { createBreakEditor } from './pausen-editor.js';
import { renderEmployeeList } from './mitarbeiter-auswahl/liste.js';
import { getLeadLabels } from '../../modules/config/rollen.js';
import { loadWeekLeads, loadWeekShifts } from '../../core/laden.js';
import { fillQualificationSelect, selectedQualification } from '../../modules/qualifikationen/qualifikationen.js';
import { t, tHtml } from '../../core/i18n.js';

// Shift, date and all shifts of the weekday (for paging)
let currentModalContext = {
    shift: null,
    date: null,
    weekday: null,
    allShifts: []
};

const breakEditor = createBreakEditor({
    list: 'edit-schicht-pausen-liste',
    add: 'btn-edit-schicht-pause-add',
    from: 'edit-schicht-von',
    to: 'edit-schicht-bis',
    summary: 'edit-schicht-pausen-summary',
    gross: 'edit-schicht-brutto-zeit',
    total: 'edit-schicht-pausen-summe',
    net: 'edit-schicht-netto-zeit',
    notice: 'edit-schicht-arbzg-hinweis'
});

const isWeekShift = (shift) => data.shifts.some(ws => ws.id === shift.id);

/**
 * Button "delete shift" at the bottom of the dialog; deletes the shift shown
 */
function deleteButton() {
    let deleteBtn = document.getElementById('delete-schicht-btn-modal');
    if (!deleteBtn) {
        deleteBtn = document.createElement('button');
        deleteBtn.id = 'delete-schicht-btn-modal';
        deleteBtn.className = 'btn-danger';
        deleteBtn.textContent = t('ui_planning.ma_delete_shift');
        deleteBtn.addEventListener('click', async () => {
            const shift = currentModalContext.shift;
            if (await showConfirm(t('ui_planning.ma_delete_confirm', { name: shift.name }))) {
                await deleteWeekShift(shift.id);
                closeEmployeeSelectionModal();
            }
        });
        const actionsDiv = document.querySelector('#modal-mitarbeiter-auswahl .modal-actions');
        actionsDiv.insertBefore(deleteBtn, actionsDiv.firstChild);
    }
    return deleteBtn;
}

/**
 * Opens the employee selection for a shift
 * @param {Object} shift
 * @param {string} date - YYYY-MM-DD
 * @param {string} weekday - name of the weekday
 */
export async function openEmployeeSelectionModal(shift, date, weekday) {
    const modal = document.getElementById('modal-mitarbeiter-auswahl');
    if (!modal) {
        console.error('Modal not found');
        return;
    }

    // Shifts of the weekday for paging; shifts with a date (day view) get it too
    const dayNumber = isoWeekday(date);
    const shiftsOfDay = data.shifts
        .filter(s => s.weekday === dayNumber)
        .map(s => (shift.date ? { ...s, date } : s));

    currentModalContext = { shift, date, weekday, allShifts: shiftsOfDay };

    const startTime = shift.start_time;
    const endTime = shift.end_time;
    const currentIndex = shiftsOfDay.findIndex(s => s.id === shift.id);
    const area = data.areas.find(b => b.id === shift.area_id);

    const shiftInfo = document.getElementById('schicht-info');
    shiftInfo.innerHTML = `
        <div class="ma-info-raster">
            <strong>${tHtml('ui_planning.ma_info_weekday')}</strong> <span>${escapeHtml(weekday)}</span>
            <strong>${tHtml('ui_planning.ma_info_date')}</strong> <span>${escapeHtml(date)}</span>
            <strong>${tHtml('ui_planning.ma_info_area')}</strong> <span>${area ? escapeHtml(area.name) : '?'}</span>
            <strong>${tHtml('ui_planning.ma_info_shift')}</strong> <span>${escapeHtml(shift.name)} ${tHtml('ui_planning.ma_info_position', { current: currentIndex + 1, total: shiftsOfDay.length })}</span>
            <strong>${tHtml('ui_planning.ma_info_time')}</strong> <span>${tHtml('ui_planning.ma_info_time_value', { from: startTime, to: endTime, hours: shift.net_hours ?? shift.hours })}</span>
            <strong>${tHtml('ui_planning.ma_info_target')}</strong> <span>${tHtml('ui_planning.ma_info_persons', { count: shift.required_staff })}</span>
        </div>
    `;

    // Week shifts can be edited and deleted directly
    const editSection = document.getElementById('schicht-details-edit');
    if (isWeekShift(shift)) {
        document.getElementById('edit-schicht-name').value = shift.name;
        document.getElementById('edit-schicht-von').value = startTime;
        document.getElementById('edit-schicht-bis').value = endTime;
        document.getElementById('edit-schicht-soll').value = shift.required_staff;
        document.getElementById('edit-shift-needs-lead').checked = shift.needs_lead;
        fillQualificationSelect(document.getElementById('edit-schicht-qualifikation'), shift.qualification_id);
        breakEditor.set(shift.breaks);

        editSection.hidden = false;
        shiftInfo.hidden = true;
        deleteButton().hidden = false;
    } else {
        editSection.hidden = true;
        shiftInfo.hidden = false;
        const deleteBtn = document.getElementById('delete-schicht-btn-modal');
        if (deleteBtn) deleteBtn.hidden = true;
    }

    const leadSelectionContainer = document.getElementById('lead-selection');
    leadSelectionContainer.hidden = !shift.needs_lead;
    if (shift.needs_lead) renderLeadSelection(shift, date);

    await renderEmployeeList(shift, date);
    updateModalNavigationButtons();
    modal.classList.add('active');
}

export function closeEmployeeSelectionModal() {
    document.getElementById('modal-mitarbeiter-auswahl').classList.remove('active');
}

/**
 * Saves the edited shift details (week shifts only)
 */
export async function saveShiftDetailsFromModal() {
    const shift = currentModalContext.shift;
    if (!shift || !isWeekShift(shift)) return;

    const name = document.getElementById('edit-schicht-name').value.trim();
    const start_time = document.getElementById('edit-schicht-von').value;
    const end_time = document.getElementById('edit-schicht-bis').value;
    const required = parseInt(document.getElementById('edit-schicht-soll').value, 10);
    const needs_lead = document.getElementById('edit-shift-needs-lead').checked ? 1 : 0;

    if (!name || !start_time || !end_time || isNaN(required) || required < 0) {
        await showAlert(t('ui_planning.fill_all_fields'));
        return;
    }

    const shiftData = {
        year: shift.year,
        week: shift.week,
        weekday: shift.weekday,
        area_id: shift.area_id,
        name,
        start_time,
        end_time,
        required_staff: required,
        needs_lead,
        qualification_id: selectedQualification(document.getElementById('edit-schicht-qualifikation')),
        breaks: breakEditor.breaks()
    };

    try {
        if (!await updateShift(shift.id, shiftData)) return;

        // Reload: the server calculates hours and breaks (also across midnight)
        await loadWeekShifts();

        // Changed times affect the conflict check of all shifts of the week and the hours
        updateAllShiftCellsForWeek();
        renderHoursSidebar();

        closeEmployeeSelectionModal();
        await showAlert(t('ui_planning.ma_shift_updated'));
    } catch (error) {
        console.error('Failed to save:', error);
        if (!error.alreadyShown) await showAlert(t('ui_planning.ma_shift_save_error'));
    }
}

/**
 * Selection of the lead for the shift
 */
function renderLeadSelection(shift, date) {
    const container = document.getElementById('lead-selection');
    container.innerHTML = '';

    const header = document.createElement('h4');
    header.className = 'u-mb-10';
    header.textContent = t('ui_planning.ma_lead_heading', { role: getLeadLabels().singular });
    container.appendChild(header);

    const leads = getLeadEmployees();
    if (leads.length === 0) {
        container.innerHTML = `<p class="lead-auswahl-leer">${tHtml('ui_planning.ma_no_leads', { roles: getLeadLabels().plural, role: getLeadLabels().singular })}</p>`;
        return;
    }

    const assignedLeadId = data.scheduleLeads[date]?.[shift.id];

    const selectContainer = document.createElement('div');
    selectContainer.className = 'lead-auswahl';

    const select = document.createElement('select');
    select.id = 'lead-dropdown-select';

    const emptyOption = document.createElement('option');
    emptyOption.value = '';
    emptyOption.textContent = assignedLeadId
        ? t('ui_planning.ma_lead_remove', { role: getLeadLabels().singular })
        : t('ui_planning.ma_lead_none', { role: getLeadLabels().singular });
    select.appendChild(emptyOption);

    leads.forEach(lead => {
        const option = document.createElement('option');
        option.value = lead.id;
        option.textContent = lead.name;
        option.selected = lead.id === assignedLeadId;
        const check = lead.id !== assignedLeadId ? getLeadWarningsForShift(lead, shift, date) : null;
        if (check?.isBlocked) {
            option.textContent += t('ui_planning.ma_option_blocked', { reason: check.blocked[0] });
            option.className = 'option-gesperrt';
        } else if (check?.exception.length) {
            option.textContent += t('ui_planning.ma_option_exception', { reason: check.exception[0] });
            option.className = 'option-gesperrt';
        } else if (check?.soft.length) {
            option.textContent += t('ui_planning.ma_option_hint', { reason: check.soft[0] });
            option.className = 'option-hinweis';
        }
        select.appendChild(option);
    });

    select.addEventListener('change', () => changeLead(select.value, shift, date, leads));

    selectContainer.appendChild(select);
    container.appendChild(selectContainer);
}

/**
 * Sets the chosen lead or removes the current one; afterwards the selection
 * shows the state of the server
 */
async function changeLead(selectedLeadId, shift, date, leads) {
    // Current state, not the one at opening: the lead may have changed in between
    const assignedLeadId = data.scheduleLeads[date]?.[shift.id];
    const leadRequest = (leadId) => ({ year: currentWeek.year, week: currentWeek.week, shift_id: shift.id, date, employee_id: leadId });

    try {
        if (selectedLeadId) {
            // The same rules as in the planner: blocked, exception or notice
            const selectedLead = leads.find(a => a.id === selectedLeadId);
            const answer = await confirmAssignment(selectedLead.name, getLeadWarningsForShift(selectedLead, shift, date));
            if (!answer) {
                renderLeadSelection(shift, date);
                return;
            }
            // The server only replaces the previous lead once the new one is allowed
            await api.post('assignments/lead', { ...leadRequest(selectedLeadId), exception: answer.exception });
        } else if (assignedLeadId) {
            await api.delete('assignments/lead', leadRequest(assignedLeadId));
        }
    } catch (error) {
        console.error('Lead assignment failed:', error);
        if (!error.alreadyShown) await showAlert(error.message || t('ui_planning.ma_lead_error'));
    }

    await loadWeekLeads();
    renderLeadSelection(shift, date);
    updateAllShiftCellsForWeek();
    renderHoursSidebar();
}

/**
 * Pages to the previous (-1) or next (1) shift of the day
 */
export function navigateShift(direction) {
    const { allShifts, shift, date, weekday } = currentModalContext;
    const newIndex = allShifts.findIndex(s => s.id === shift.id) + direction;
    if (newIndex < 0 || newIndex >= allShifts.length) return;
    openEmployeeSelectionModal(allShifts[newIndex], date, weekday);
}

// Disabled buttons are greyed out via CSS (:disabled)
function setEnabled(button, active) {
    button.disabled = !active;
}

function updateModalNavigationButtons() {
    const { allShifts, shift } = currentModalContext;
    const currentIndex = allShifts.findIndex(s => s.id === shift.id);
    setEnabled(document.getElementById('prev-schicht-btn'), currentIndex > 0);
    setEnabled(document.getElementById('next-schicht-btn'), currentIndex < allShifts.length - 1);
}
