/**
 * Leave management: company holidays and closing periods
 */

import { api } from '../../core/api.js';
import { fetchAreaList } from '../../core/laden.js';
import { t, tHtml } from '../../core/i18n.js';
import { escapeAttr, escapeHtml, formatDate, formatDays } from '../../core/utils.js';
import { showAlert, showConfirm, showWarningConfirm } from '../../ui/dialogs.js';
import { ICON_EDIT, ICON_DELETE, delegate, showNotification } from './gemeinsam.js';

let cachedEmployeeList = null;

export function initCompanyHolidays() {
    document.getElementById('btn-neue-betriebsferien').addEventListener('click', () => showCompanyHolidayModal());
    delegate(document.getElementById('betriebsferien-container'), 'click', (target) => {
        const id = target.dataset.betriebsferienId;
        if (target.dataset.action === 'betriebsferien-bearbeiten') showCompanyHolidayModal(id);
        if (target.dataset.action === 'betriebsferien-loeschen') deleteCompanyHoliday(id);
    });
}

export async function loadCompanyHolidays() {
    try {
        const list = await api.get('/company-holidays');
        renderCompanyHolidays(list);
    } catch (error) {
        console.error('[LeaveAdmin] Failed to load company holidays:', error);
        if (!error.alreadyShown) showNotification(t('ui_leave.company_holidays_load_error', { detail: error.message }), 'error');
    }
}

function renderCompanyHolidays(list) {
    const container = document.getElementById('betriebsferien-container');
    if (!container) return;

    if (list.length === 0) {
        container.innerHTML = `<div class="empty-state"><p>${tHtml('ui_leave.no_company_holidays')}</p></div>`;
        return;
    }

    let html = `<table class="sperren-table"><thead><tr><th>${tHtml('ui_leave.period')}</th><th>${tHtml('ui_leave.label')}</th><th>${tHtml('ui_leave.col_deducts_leave')}</th><th>${tHtml('ui_leave.employee')}</th><th>${tHtml('ui_leave.actions')}</th></tr></thead><tbody>`;

    list.forEach(companyHoliday => {
        const from = formatDate(companyHoliday.start_date);
        const to = formatDate(companyHoliday.end_date);
        const leaveBadge = companyHoliday.deducts_leave == 1
            ? `<span class="badge badge-warning">${tHtml('ui_leave.yes')}</span>`
            : `<span class="badge badge-success">${tHtml('ui_leave.no')}</span>`;
        const employeeText = companyHoliday.applies_to_all == 1 ? tHtml('ui_leave.all') : tHtml('ui_leave.employee_count_short', { count: companyHoliday.employee_count || 0 });
        const id = escapeAttr(companyHoliday.id);

        html += '<tr>';
        html += `<td>${from} – ${to}</td>`;
        html += `<td>${escapeHtml(companyHoliday.label)}</td>`;
        html += `<td>${leaveBadge}</td>`;
        html += `<td>${employeeText}</td>`;
        html += `<td class="urlaub-zelle-knoepfe">`;
        html += `<button class="btn-icon" data-action="betriebsferien-bearbeiten" data-betriebsferien-id="${id}" title="${tHtml('ui_leave.edit')}">
            ${ICON_EDIT}
        </button>`;
        html += `<button class="btn-icon btn-icon-danger" data-action="betriebsferien-loeschen" data-betriebsferien-id="${id}" title="${tHtml('ui_leave.delete')}">
            ${ICON_DELETE}
        </button>`;
        html += `</td>`;
        html += '</tr>';
    });

    html += '</tbody></table>';
    container.innerHTML = html;
}

/** Active employees, reloaded on every opening of the dialog (newly created ones belong to it) */
async function loadEmployeeList() {
    cachedEmployeeList = (await api.get('/employees')).sort((a, b) => a.name.localeCompare(b.name));
    return cachedEmployeeList;
}

async function showCompanyHolidayModal(editId = null) {
    const employeeList = await loadEmployeeList();
    const areas = await fetchAreaList();

    let editData = null;
    if (editId) {
        editData = await api.get(`/company-holidays/${editId}`);
    }

    const modal = document.createElement('div');
    modal.className = 'modal active';
    modal.id = 'betriebsferien-modal';
    if (editId) modal.dataset.editId = editId;

    const employeeCheckboxes = employeeList.map(m => {
        const checked = editData && !editData.applies_to_all && editData.employee_ids?.includes(m.id) ? 'checked' : '';
        const names = (m.area_ids || []).map(id => areas.find(b => b.id === id)?.name).filter(Boolean);
        const areaInfo = names.length ? ` <small class="u-muted">(${escapeHtml(names.join(', '))})</small>` : '';
        return `<label class="urlaub-bf-ma"><input type="checkbox" class="bf-ma-checkbox" value="${escapeAttr(m.id)}" ${checked}>${escapeHtml(m.name)}${areaInfo}</label>`;
    }).join('');

    const areaButtons = areas.map(b =>
        `<button type="button" class="btn-sm urlaub-bf-bereich" data-action="bereich" data-area-id="${escapeAttr(b.id)}">${escapeHtml(b.name)}</button>`
    ).join(' ');

    modal.innerHTML = `
        <div class="modal-content modal-w-560">
            <h3 class="dialog-title">${editId ? tHtml('ui_leave.company_holiday_edit_title') : tHtml('ui_leave.company_holiday_new_title')}</h3>
            <div class="form-group">
                <label for="bf-bezeichnung">${tHtml('ui_leave.label')}</label>
                <input type="text" id="bf-bezeichnung" class="form-input" placeholder="${tHtml('ui_leave.company_holiday_label_placeholder')}" value="${escapeAttr(editData?.label || '')}" required>
            </div>
            <div class="u-flex u-gap-12">
                <div class="form-group u-grow">
                    <label for="bf-von">${tHtml('ui_leave.from')}</label>
                    <input type="date" id="bf-von" class="form-input" value="${escapeAttr(editData?.start_date || '')}" required>
                </div>
                <div class="form-group u-grow">
                    <label for="bf-bis">${tHtml('ui_leave.to')}</label>
                    <input type="date" id="bf-bis" class="form-input" value="${escapeAttr(editData?.end_date || '')}" required>
                </div>
            </div>
            <div class="form-group">
                <label class="check-inline">
                    <input type="checkbox" id="bf-zieht-urlaub" ${(!editData || editData.deducts_leave == 1) ? 'checked' : ''}>
                    ${tHtml('ui_leave.company_holiday_deducts_leave')}
                </label>
            </div>
            <div class="form-group">
                <label class="check-inline">
                    <input type="checkbox" id="bf-gilt-alle" ${(!editData || editData.applies_to_all == 1) ? 'checked' : ''}>
                    ${tHtml('ui_leave.company_holiday_applies_to_all')}
                </label>
            </div>
            <div id="bf-ma-auswahl" ${editData && !editData.applies_to_all ? '' : 'hidden'}>
                <div class="u-flex u-gap-6 u-mb-8 u-wrap">
                    <button type="button" class="btn-sm" data-action="alle">${tHtml('ui_leave.all')}</button>
                    <button type="button" class="btn-sm" data-action="keine">${tHtml('ui_leave.none')}</button>
                    ${areaButtons}
                </div>
                <div class="urlaub-bf-liste">
                    ${employeeCheckboxes}
                </div>
            </div>
            <div id="bf-vorschau" class="urlaub-bf-vorschau" role="status" hidden>
                <div id="bf-vorschau-text" class="u-bold"></div>
            </div>
            <div id="bf-minus" class="urlaub-warnbox urlaub-bf-minus" role="alert" hidden>
                <p>${tHtml('ui_leave.company_holiday_overdrawn_title')}</p>
                <ul id="bf-minus-liste"></ul>
            </div>
            <div class="modal-actions dialog-actions-compact">
                <button type="button" class="btn" data-action="abbrechen">${tHtml('ui_leave.cancel')}</button>
                <button type="button" class="btn btn-primary" data-action="speichern">${editId ? tHtml('ui_leave.save') : tHtml('ui_leave.create')}</button>
            </div>
        </div>
    `;

    document.body.appendChild(modal);

    modal.addEventListener('click', (e) => {
        if (e.target === modal) {
            modal.remove();
            return;
        }
        const button = e.target.closest('[data-action]');
        switch (button?.dataset.action) {
            case 'abbrechen': modal.remove(); break;
            case 'speichern': submitCompanyHoliday(modal, editId); break;
            case 'alle': bfSelectAll(true); break;
            case 'keine': bfSelectAll(false); break;
            case 'bereich': toggleAreaEmployees(button.dataset.areaId); break;
        }
    });

    const fromInput = document.getElementById('bf-von');
    const toInput = document.getElementById('bf-bis');
    fromInput.addEventListener('change', () => {
        if (fromInput.value && (!toInput.value || toInput.value < fromInput.value)) {
            toInput.value = fromInput.value;
        }
        bfUpdatePreview();
    });
    toInput.addEventListener('change', bfUpdatePreview);
    // With deduction the preview also shows vacation accounts below zero
    document.getElementById('bf-zieht-urlaub').addEventListener('change', bfUpdatePreview);
    document.getElementById('bf-gilt-alle').addEventListener('change', (e) => {
        document.getElementById('bf-ma-auswahl').hidden = e.target.checked;
        bfUpdatePreview();
    });
    // Single checks in the employee selection change the preview as well
    document.getElementById('bf-ma-auswahl').addEventListener('change', (e) => {
        if (e.target.classList.contains('bf-ma-checkbox')) bfUpdatePreview();
    });

    if (editData) bfUpdatePreview();
}

/** Lines "name: vacation account year overdrawn by x day(s)" from allowance_overdrawn */
function overdrawnLines(accounts) {
    return accounts.flatMap(employee => employee.years.map(account => t('ui_leave.company_holiday_overdrawn_line', {
        name: employee.name, year: account.year, days: formatDays(Math.abs(account.available)),
    })));
}

/** Vacation accounts the company holidays take below zero, under the preview (empty: hidden) */
function showOverdrawn(accounts) {
    const box = document.getElementById('bf-minus');
    if (!box) return;
    const lines = overdrawnLines(accounts || []);
    document.getElementById('bf-minus-liste').innerHTML = lines.map(line => `<li>${escapeHtml(line)}</li>`).join('');
    box.hidden = lines.length === 0;
}

// Counts the preview requests: an outdated response shows nothing any more
let previewRequest = 0;

async function bfUpdatePreview() {
    const request = ++previewRequest;
    const from = document.getElementById('bf-von')?.value;
    const to = document.getElementById('bf-bis')?.value;
    const appliesToAll = document.getElementById('bf-gilt-alle')?.checked;
    const deductsLeave = document.getElementById('bf-zieht-urlaub')?.checked;
    const editId = document.getElementById('betriebsferien-modal')?.dataset.editId;
    const previewDiv = document.getElementById('bf-vorschau');
    const previewText = document.getElementById('bf-vorschau-text');
    if (!from || !to || !previewDiv) return;

    let url = `/company-holidays/preview?from=${from}&to=${to}&applies_to_all=${appliesToAll ? '1' : '0'}&deducts_leave=${deductsLeave ? '1' : '0'}`;
    if (editId) url += `&id=${encodeURIComponent(editId)}`;
    if (!appliesToAll) {
        const selectedIds = selectedEmployees();
        if (selectedIds.length === 0) {
            previewDiv.hidden = false;
            previewText.textContent = t('ui_leave.no_employees_selected');
            showOverdrawn([]);
            return;
        }
        url += `&employee_ids=${selectedIds.map(encodeURIComponent).join(',')}`;
    }

    try {
        const result = await api.get(url, { showErrors: false });
        if (request !== previewRequest) return;
        previewDiv.hidden = false;
        previewText.textContent = t('ui_leave.company_holiday_preview', {
            count: result.employee_count,
            average: formatDays(result.total_days / Math.max(1, result.employee_count)),
            total: formatDays(result.total_days)
        });
        showOverdrawn(result.allowance_overdrawn);
    } catch (error) {
        // No silent gap without a preview: the reason shows in its place (e.g. period too long)
        if (request === previewRequest) {
            previewDiv.hidden = false;
            previewText.textContent = t('ui_leave.company_holiday_preview_failed', { message: error.message });
            showOverdrawn([]);
        }
    }
}

function selectedEmployees() {
    return Array.from(document.querySelectorAll('.bf-ma-checkbox:checked')).map(cb => cb.value);
}

function bfSelectAll(checked) {
    document.querySelectorAll('.bf-ma-checkbox').forEach(cb => { cb.checked = checked; });
    bfUpdatePreview();
}

/** Toggles all employees of an area together */
function toggleAreaEmployees(areaId) {
    if (!cachedEmployeeList) return;
    const employeesInArea = cachedEmployeeList
        .filter(m => (m.area_ids || []).includes(areaId))
        .map(m => m.id);

    const checkboxes = Array.from(document.querySelectorAll('.bf-ma-checkbox'));
    const allChecked = employeesInArea.every(id => {
        const cb = checkboxes.find(c => c.value === id);
        return cb && cb.checked;
    });

    checkboxes.forEach(cb => {
        if (employeesInArea.includes(cb.value)) {
            cb.checked = !allChecked;
        }
    });
    bfUpdatePreview();
}

async function submitCompanyHoliday(modal, editId) {
    const label = document.getElementById('bf-bezeichnung')?.value?.trim();
    const from = document.getElementById('bf-von')?.value;
    const to = document.getElementById('bf-bis')?.value;
    const deductsLeave = document.getElementById('bf-zieht-urlaub')?.checked;
    const appliesToAll = document.getElementById('bf-gilt-alle')?.checked;

    if (!label || !from || !to) {
        showNotification(t('ui_leave.required_fields'), 'error');
        return;
    }

    const data = {
        label,
        start_date: from,
        end_date: to,
        deducts_leave: deductsLeave ? 1 : 0,
        applies_to_all: appliesToAll ? 1 : 0,
        employee_ids: appliesToAll ? [] : selectedEmployees()
    };

    const save = () => editId ? api.put(`/company-holidays/${editId}`, data) : api.post('/company-holidays', data);
    try {
        let result;
        try {
            result = await save();
        } catch (error) {
            // Vacation accounts go below zero: not blocked, only after confirmation
            if (error.code !== 'allowance_overdrawn') throw error;
            const confirmed = await showWarningConfirm({
                title: t('ui_leave.company_holiday_overdrawn_title'),
                warnings: overdrawnLines(error.details?.employees || []),
                question: t('ui_leave.company_holiday_overdrawn_confirm'),
            });
            if (!confirmed) return;
            data.confirm_overdrawn = true;
            result = await save();
        }
        showNotification(editId ? t('ui_leave.company_holiday_updated') : t('ui_leave.company_holiday_created'), 'success');
        // Employees with an existing absence in the period were skipped
        // (no double deduction from the leave allowance)
        if (result?.skipped?.length > 0) {
            const names = result.skipped.map(m => m.name).join(', ');
            showAlert(t('ui_leave.company_holiday_skipped', { count: result.skipped.length, names: names }));
        }
        modal.remove();
        await loadCompanyHolidays();
    } catch (error) {
        if (!error.alreadyShown) showNotification(t('ui_leave.error', { detail: error.error || error.message }), 'error');
    }
}

async function deleteCompanyHoliday(id) {
    if (!await showConfirm(t('ui_leave.company_holiday_delete_confirm'))) return;
    try {
        await api.delete(`/company-holidays/${id}`);
        showNotification(t('ui_leave.company_holiday_deleted'), 'success');
        await loadCompanyHolidays();
    } catch (error) {
        if (!error.alreadyShown) showNotification(t('ui_leave.error', { detail: error.error || error.message }), 'error');
    }
}
