/**
 * Leave management: show, create and edit leave allowances, carry-over from
 * the previous year (derived or by hand) and expired remaining vacation
 */

import { api } from '../../core/api.js';
import { t, tHtml } from '../../core/i18n.js';
import { escapeAttr, escapeHtml, fillYearSelect, formatDays, safeColor } from '../../core/utils.js';
import { showAlert } from '../../ui/dialogs.js';
import {
    ICON_EDIT, delegate, selectedAllowanceYear, showNotification
} from './gemeinsam.js';
import { readableColor } from '../../core/branding.js';

// Leave settings for the expiry display (loaded once)
let cachedSettings = null;

/** After the settings were saved, fetch them again on the next load */
export function clearSettingsCache() {
    cachedSettings = null;
}

/** Fill the year select and register the tab's buttons */
export function initAllowances() {
    const currentYear = new Date().getFullYear();
    fillYearSelect(document.getElementById('kontingente-jahr'), { selected: currentYear });
    fillYearSelect(document.getElementById('kontingent-jahr-neu'), { selected: currentYear });

    document.getElementById('kontingente-jahr').addEventListener('change', () => loadAllowances());

    // New allowance
    document.getElementById('btn-add-kontingent').addEventListener('click', () => showAddAllowanceForm());
    document.getElementById('btn-save-kontingent').addEventListener('click', () => saveNewAllowance());
    document.getElementById('btn-cancel-kontingent').addEventListener('click', () => hideAddAllowanceForm());

    // Edit allowance
    document.getElementById('btn-cancel-edit-kontingent').addEventListener('click', () => closeEditAllowanceModal());
    document.getElementById('btn-save-edit-kontingent').addEventListener('click', () => saveEditAllowance());
    const editModal = document.getElementById('modal-edit-kontingent');
    editModal.addEventListener('click', (e) => {
        if (e.target === editModal) closeEditAllowanceModal();
    });


    // Expired carry-overs
    document.getElementById('btn-show-verfallene-uebertraege').addEventListener('click', () => showExpiredCarryOvers());

    delegate(document.getElementById('kontingente-container'), 'click', (target) => {
        if (target.dataset.action === 'kontingent-bearbeiten') editAllowance(target.dataset.kontingentId);
    });
}

export async function loadAllowances() {
    try {
        const year = selectedAllowanceYear();
        const allowances = await api.get(`/leave/admin/allowances?year=${year}`);

        renderAllowances(allowances);
        await updateExpiryDisplay(parseInt(year), allowances);
    } catch (error) {
        console.error('[LeaveAdmin] Failed to load allowances:', error);
        if (!error.alreadyShown) showNotification(t('ui_leave.allowances_load_error', { detail: error.message }), 'error');
    }
}

/**
 * In the current year, after the expiry deadline, shows a hint about
 * remaining vacation that expired automatically (not in mode "manual").
 */
async function updateExpiryDisplay(selectedYear, allowances) {
    const expirySection = document.getElementById('uebertrag-verfall-bereich');
    if (!expirySection) return;

    expirySection.hidden = true;

    if (!cachedSettings) {
        try {
            cachedSettings = await api.get('/settings/leave');
        } catch (error) {
            console.error('[LeaveAdmin] Failed to load the settings:', error);
            return;
        }
    }

    const currentYear = new Date().getFullYear();
    const currentMonth = new Date().getMonth() + 1;
    const expiryMonths = parseInt(cachedSettings.carry_over_expiry_months, 10);
    const carryOverMode = cachedSettings.carry_over_mode || 'expire';

    // Only in the current year and not in mode "manual"
    if (selectedYear !== currentYear || carryOverMode === 'manual') {
        return;
    }

    const withExpiry = allowances.filter(k => (k.expired_days || 0) > 0);
    if (currentMonth > expiryMonths && withExpiry.length > 0) {
        expirySection.hidden = false;

        const infoText = document.getElementById('uebertrag-verfall-info');
        if (infoText) {
            const total = withExpiry.reduce((sum, k) => sum + k.expired_days, 0);
            infoText.innerHTML = tHtml('ui_leave.expired_info', { year: currentYear - 1 })
                .replace('{employees}', `<strong>${tHtml('ui_leave.expired_info_employees', { count: withExpiry.length })}</strong>`)
                .replace('{days}', `<strong>${tHtml('ui_leave.expired_info_days', { days: formatDays(total) })}</strong>`);
        }
    }
}

/**
 * Note in the carry-over column: leave taken in advance (negative carry-over),
 * frozen or set by hand (otherwise the remaining vacation of the previous year)
 */
function carryOverNote(k) {
    const advance = Number(k.carry_over) < 0
        ? ` <span class="uebertrag-hinweis" title="${tHtml('ui_leave.carry_over_advance_title', { year: Number(k.year) - 1 })}">${tHtml('ui_leave.advance')}</span>`
        : '';
    if (Number(k.carry_over_frozen) === 1) {
        return `${advance} <span class="uebertrag-hinweis" title="${tHtml('ui_leave.carry_over_frozen_title')}">${tHtml('ui_leave.frozen')}</span>`;
    }
    if (Number(k.carry_over_manual) === 1) {
        return `${advance} <span class="uebertrag-hinweis" title="${tHtml('ui_leave.carry_over_manual_title')}">${tHtml('ui_leave.by_hand')}</span>`;
    }
    return advance;
}

function renderAllowances(allowances) {
    const container = document.getElementById('kontingente-container');
    if (!container) return;

    if (allowances.length === 0) {
        container.innerHTML = `<div class="empty-state"><p>${tHtml('ui_leave.no_allowances')}</p></div>`;
        return;
    }

    // Group by employee
    const grouped = {};
    allowances.forEach(k => {
        if (!grouped[k.employee_id]) {
            grouped[k.employee_id] = { name: k.employee_name, allowances: [] };
        }
        grouped[k.employee_id].allowances.push(k);
    });

    let html = '<div class="kontingente-table-container"><table class="kontingente-table">';
    html += '<thead><tr>';
    html += `<th>${tHtml('ui_leave.employee')}</th>`;
    html += `<th>${tHtml('ui_leave.type')}</th>`;
    html += `<th>${tHtml('ui_leave.col_entitlement')}</th>`;
    html += `<th>${tHtml('ui_leave.col_carry_over')}</th>`;
    html += `<th>${tHtml('ui_leave.col_taken')}</th>`;
    html += `<th>${tHtml('ui_leave.col_planned')}</th>`;
    html += `<th>${tHtml('ui_leave.col_available')}</th>`;
    html += `<th>${tHtml('ui_leave.actions')}</th>`;
    html += '</tr></thead><tbody>';

    Object.values(grouped).forEach(employee => {
        employee.allowances.forEach((k, idx) => {
            html += '<tr>';
            if (idx === 0) {
                html += `<td rowspan="${employee.allowances.length}"><strong>${escapeHtml(employee.name)}</strong></td>`;
            }
            html += `<td><span data-style-color="${escapeAttr(readableColor(safeColor(k.type_color, 'inherit')))}">${escapeHtml(k.type_name)}</span></td>`;
            html += `<td>${formatDays(k.entitlement)}</td>`;
            html += `<td>${formatDays(k.carry_over)}${carryOverNote(k)}</td>`;
            html += `<td>${formatDays(k.taken)}</td>`;
            html += `<td>${formatDays(k.planned)}</td>`;
            html += `<td><strong>${formatDays(k.available)}</strong></td>`;
            // Own account that the setting leave.self_approval keeps for a second person
            const locked = k.can_edit === false
                ? ` disabled title="${tHtml('ui_leave.self_approval_allowance_blocked')}" aria-label="${tHtml('ui_leave.edit')}"`
                : ` title="${tHtml('ui_leave.edit')}"`;
            html += `<td><button class="btn-icon btn-icon-edit" data-action="kontingent-bearbeiten" data-kontingent-id="${escapeAttr(k.id)}"${locked}>
                ${ICON_EDIT}
            </button></td>`;
            html += '</tr>';
        });
    });

    html += '</tbody></table></div>';
    container.innerHTML = html;
}

async function showAddAllowanceForm() {
    const form = document.getElementById('add-kontingent-form');
    const employeeSelect = document.getElementById('kontingent-mitarbeiter');

    try {
        const employees = await api.get('/employees');
        employeeSelect.innerHTML = `<option value="">${tHtml('ui_leave.please_choose')}</option>`;
        employees.forEach(m => {
            if (m.active) {
                const opt = document.createElement('option');
                opt.value = m.id;
                opt.textContent = m.name;
                employeeSelect.appendChild(opt);
            }
        });
    } catch (error) {
        console.error('Failed to load employees:', error);
    }

    document.getElementById('kontingent-jahr-neu').value = selectedAllowanceYear();
    form.hidden = false;
}

function hideAddAllowanceForm() {
    document.getElementById('add-kontingent-form').hidden = true;
}

async function saveNewAllowance() {
    const employeeId = document.getElementById('kontingent-mitarbeiter').value;
    const year = document.getElementById('kontingent-jahr-neu').value;
    const days = document.getElementById('kontingent-tage').value;

    if (!employeeId) {
        showNotification(t('ui_leave.choose_employee'), 'error');
        return;
    }

    try {
        const result = await api.post('/leave/admin/allowances', {
            employee_id: employeeId,
            year: parseInt(year),
            entitlement: parseFloat(days)
        });

        const msg = result.action === 'updated'
            ? t('ui_leave.allowance_updated')
            : t('ui_leave.allowance_created');
        showNotification(msg, 'success');
        hideAddAllowanceForm();
        await loadAllowances();
    } catch (error) {
        console.error('[LeaveAdmin] Failed to save:', error);
        if (!error.alreadyShown) showNotification(t('ui_leave.error', { detail: error.error || error.message || t('ui_leave.unknown_error') }), 'error');
    }
}

async function editAllowance(id) {
    const modal = document.getElementById('modal-edit-kontingent');
    if (!modal) return;

    try {
        // Load the current state instead of the list shown last
        const allowances = await api.get(`/leave/admin/allowances?year=${selectedAllowanceYear()}`);
        const allowance = allowances.find(k => String(k.id) === String(id));

        if (!allowance) {
            showNotification(t('ui_leave.allowance_not_found'), 'error');
            return;
        }

        document.getElementById('edit-kontingent-id').value = id;
        document.getElementById('edit-kontingent-info').textContent =
            `${allowance.employee_name} - ${allowance.type_name} (${allowance.year})`;
        document.getElementById('edit-kontingent-anspruch').value = allowance.entitlement || 0;
        document.getElementById('edit-kontingent-uebertrag').value = allowance.carry_over || 0;
        document.getElementById('edit-kontingent-manuell').checked = allowance.entitlement_manual == 1;
        document.getElementById('edit-kontingent-uebertrag-manuell').checked = Number(allowance.carry_over_manual) === 1;

        modal.classList.add('active');
    } catch (error) {
        console.error('[LeaveAdmin] Failed to load the allowance:', error);
        if (!error.alreadyShown) showNotification(t('ui_leave.load_error', { detail: error.message }), 'error');
    }
}

function closeEditAllowanceModal() {
    document.getElementById('modal-edit-kontingent').classList.remove('active');
}

async function saveEditAllowance() {
    const id = document.getElementById('edit-kontingent-id').value;
    const entitlement = parseFloat(document.getElementById('edit-kontingent-anspruch').value) || 0;
    const carryOver = parseFloat(document.getElementById('edit-kontingent-uebertrag').value) || 0;
    const manual = document.getElementById('edit-kontingent-manuell').checked;

    try {
        await api.put(`/leave/admin/allowances/${id}`, {
            entitlement: entitlement,
            carry_over: carryOver,
            entitlement_manual: manual ? 1 : 0,
            carry_over_manual: document.getElementById('edit-kontingent-uebertrag-manuell').checked ? 1 : 0
        });

        showNotification(t('ui_leave.allowance_saved'), 'success');
        closeEditAllowanceModal();
        await loadAllowances();
    } catch (error) {
        console.error('[LeaveAdmin] Failed to save:', error);
        if (!error.alreadyShown) showNotification(t('ui_leave.error', { detail: error.message }), 'error');
    }
}

async function showExpiredCarryOvers() {
    const year = selectedAllowanceYear();

    try {
        const allowances = await api.get(`/leave/admin/allowances?year=${year}`);
        const withExpiry = allowances.filter(k => (k.expired_days || 0) > 0);

        if (withExpiry.length === 0) {
            showAlert(t('ui_leave.no_expired'));
            return;
        }

        let message = t('ui_leave.expired_list_title', { year: parseInt(year) - 1 }) + '\n\n';
        withExpiry.forEach(k => {
            message += t('ui_leave.expired_list_line', {
                name: k.employee_name, expired: formatDays(k.expired_days), carry_over: formatDays(k.carry_over)
            }) + '\n';
        });

        const total = withExpiry.reduce((sum, k) => sum + k.expired_days, 0);
        message += '\n─────────────────\n' + t('ui_leave.expired_list_total', { days: formatDays(total) });

        showAlert(message);
    } catch (error) {
        if (!error.alreadyShown) showNotification(t('ui_leave.load_error', { detail: error.message }), 'error');
    }
}

