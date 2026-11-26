/**
 * Leave management: requestable absence types
 */

import { api } from '../../core/api.js';
import { t, tHtml } from '../../core/i18n.js';
import { escapeHtml, escapeAttr, safeColor } from '../../core/utils.js';
import { showConfirm } from '../../ui/dialogs.js';
import { ICON_EDIT, ICON_DELETE, delegate, showNotification } from './gemeinsam.js';
import { ROLE_GROUPS, applyRoles, hasRole } from '../../core/rollen.js';
import { loadAbsenceTypes } from '../../core/laden.js';

// Built-in types that cannot be deleted
const PROTECTED_TYPES = ['vacation', 'special_leave', 'company_holiday'];

let cachedAbsenceTypes = [];

export function initAbsenceTypes() {
    document.getElementById('btn-neuer-typ').addEventListener('click', () => showCreateTypeModal());
    document.getElementById('btn-cancel-typ').addEventListener('click', () => closeTypeModal());
    document.getElementById('form-abwesenheitstyp').addEventListener('submit', saveAbsenceType);
    document.getElementById('typ-kontingent').addEventListener('change', showAllowanceDays);

    delegate(document.getElementById('abwesenheitstypen-list'), 'click', (target) => {
        const id = target.dataset.typId;
        switch (target.dataset.action) {
            case 'typ-beantragbar': toggleRequestable(id, Number(target.dataset.neuerWert)); break;
            case 'typ-bearbeiten': editType(id); break;
            case 'typ-loeschen': deleteType(id); break;
        }
    });
}

export async function loadAbsenceTypesConfig() {
    // The absence dialogs of the other tabs should know changed types
    loadAbsenceTypes();
    try {
        cachedAbsenceTypes = await api.get('/leave/admin/absence-types');
        renderAbsenceTypesTable();
    } catch (error) {
        console.error('Failed to load absence types:', error);
        document.getElementById('abwesenheitstypen-list').innerHTML =
            `<div class="u-danger">${tHtml('ui_leave.load_failed')}</div>`;
    }
}

function renderAbsenceTypesTable() {
    const container = document.getElementById('abwesenheitstypen-list');
    if (!container) return;

    if (cachedAbsenceTypes.length === 0) {
        container.innerHTML = `<div class="u-muted">${tHtml('ui_leave.no_absence_types')}</div>`;
        return;
    }

    let html = `
        <table class="data-table u-w-full">
            <thead>
                <tr>
                    <th class="u-text-left">${tHtml('ui_leave.type')}</th>
                    <th class="urlaub-col-mittel">${tHtml('ui_leave.col_requestable')}</th>
                    <th class="urlaub-col-schmal">${tHtml('ui_leave.actions')}</th>
                </tr>
            </thead>
            <tbody>
    `;

    // Admins and planners may change (leave managers only see the list)
    const canEdit = hasRole(ROLE_GROUPS.PLANNER_ROLES);
    cachedAbsenceTypes.forEach(type => {
        const isProtected = PROTECTED_TYPES.includes(type.id);
        const canToggle = type.id !== 'vacation'; // vacation is always requestable
        const id = escapeAttr(type.id);
        html += `
            <tr>
                <td>
                    <span class="abw-farbpunkt abw-farbpunkt-mittig" data-style-background-color="${escapeAttr(safeColor(type.color, '#6b7280'))}"></span>
                    ${escapeHtml(type.name)}
                </td>
                <td class="u-text-center">
                    ${canToggle ? `
                        <button class="btn btn-small urlaub-toggle${type.requestable_by_employee ? ' ist-aktiv' : ''}"
                                data-action="typ-beantragbar" data-typ-id="${id}" data-neuer-wert="${type.requestable_by_employee ? 0 : 1}"
                                ${canEdit ? '' : 'disabled'}>
                            ${type.requestable_by_employee ? tHtml('ui_leave.toggle_active') : tHtml('ui_leave.toggle_inactive')}
                        </button>
                    ` : `
                        <span class="abw-ok">${tHtml('ui_leave.always_active')}</span>
                    `}
                </td>
                <td class="u-text-center">
                    <div class="urlaub-aktionen">
                        <button class="btn-icon" data-action="typ-bearbeiten" data-rollen="admin planner" data-typ-id="${id}" title="${tHtml('ui_leave.edit')}">
                            ${ICON_EDIT}
                        </button>
                        ${!isProtected ? `
                            <button class="btn-icon btn-icon-danger" data-action="typ-loeschen" data-rollen="admin planner" data-typ-id="${id}" title="${tHtml('ui_leave.delete')}">
                                ${ICON_DELETE}
                            </button>
                        ` : ''}
                    </div>
                </td>
            </tr>
        `;
    });

    html += '</tbody></table>';
    container.innerHTML = html;
    applyRoles(container);
}

function showCreateTypeModal() {
    document.getElementById('modal-typ-title').textContent = t('ui_leave.absence_type_create_title');
    document.getElementById('typ-id').value = '';
    document.getElementById('typ-name').value = '';
    document.getElementById('typ-name').disabled = false;
    document.getElementById('typ-farbe').value = '#6b7280';
    document.getElementById('typ-beantragbar').checked = true;
    fillTypeFields({ lead_time_days: 0, requires_approval: 1 });

    document.getElementById('modal-edit-abwesenheitstyp').classList.add('active');
}

/** Fill the dialog with the settings of a type */
function fillTypeFields(type) {
    const field = (id) => document.getElementById(id);
    field('typ-vorlaufzeit').value = type.lead_time_days || 0;
    field('typ-genehmigung').checked = Number(type.requires_approval) === 1;
    field('typ-halbe-tage').checked = Number(type.half_days_allowed) === 1;
    field('typ-vertretung').checked = Number(type.requires_substitute) === 1;
    field('typ-kontingent').checked = Number(type.has_allowance) === 1;
    field('typ-jahreskontingent').value = type.annual_allowance ?? '';
    field('typ-max-bereich').value = type.max_concurrent_per_area ?? '';
    field('typ-max-global').value = type.max_concurrent_total ?? '';
    // Vacation: always with an allowance, entitlement from the leave settings
    const isVacation = type.id === 'vacation';
    field('typ-kontingent').disabled = isVacation;
    showAllowanceDays();
    field('typ-jahreskontingent').disabled = isVacation;
}

function showAllowanceDays() {
    document.getElementById('typ-kontingent-tage-gruppe').hidden =
        !document.getElementById('typ-kontingent').checked;
}

function editType(id) {
    const type = cachedAbsenceTypes.find(entry => entry.id === id);
    if (!type) return;

    document.getElementById('modal-typ-title').textContent = t('ui_leave.edit_named', { name: type.name });
    document.getElementById('typ-id').value = type.id;
    document.getElementById('typ-name').value = type.name;
    document.getElementById('typ-name').disabled = true; // the name is fixed
    document.getElementById('typ-farbe').value = type.color;
    document.getElementById('typ-beantragbar').checked = type.requestable_by_employee == 1;
    document.getElementById('typ-beantragbar').disabled = id === 'vacation'; // vacation stays requestable
    fillTypeFields(type);

    document.getElementById('modal-edit-abwesenheitstyp').classList.add('active');
}

function closeTypeModal() {
    document.getElementById('modal-edit-abwesenheitstyp').classList.remove('active');
    document.getElementById('typ-beantragbar').disabled = false;
    document.getElementById('typ-name').disabled = false;
}

async function toggleRequestable(typeId, newValue) {
    try {
        await api.put(`/leave/admin/absence-types/${typeId}`, {
            requestable_by_employee: newValue
        });
        showNotification(newValue ? t('ui_leave.type_now_requestable') : t('ui_leave.type_no_longer_requestable'), 'success');
        await loadAbsenceTypesConfig();
    } catch (error) {
        if (!error.alreadyShown) showNotification(t('ui_leave.error', { detail: error.error || error.message }), 'error');
    }
}

async function deleteType(typeId) {
    const type = cachedAbsenceTypes.find(entry => entry.id === typeId);
    if (!type) return;

    if (!await showConfirm(t('ui_leave.absence_type_delete_confirm', { name: type.name }))) {
        return;
    }

    try {
        await api.delete(`/leave/admin/absence-types/${typeId}`);
        showNotification(t('ui_leave.absence_type_deleted'), 'success');
        await loadAbsenceTypesConfig();
    } catch (error) {
        if (!error.alreadyShown) showNotification(t('ui_leave.error', { detail: error.error || error.message }), 'error');
    }
}

async function saveAbsenceType(event) {
    event.preventDefault();

    const id = document.getElementById('typ-id').value;
    const data = {
        name: document.getElementById('typ-name').value,
        color: document.getElementById('typ-farbe').value,
        requestable_by_employee: document.getElementById('typ-beantragbar').checked,
        lead_time_days: parseInt(document.getElementById('typ-vorlaufzeit').value) || 0,
        requires_approval: document.getElementById('typ-genehmigung').checked,
        half_days_allowed: document.getElementById('typ-halbe-tage').checked,
        requires_substitute: document.getElementById('typ-vertretung').checked,
        has_allowance: id === 'vacation' || document.getElementById('typ-kontingent').checked,
        annual_allowance: id === 'vacation' ? null : document.getElementById('typ-jahreskontingent').value,
        max_concurrent_per_area: document.getElementById('typ-max-bereich').value,
        max_concurrent_total: document.getElementById('typ-max-global').value
    };

    try {
        if (id) {
            await api.put(`/leave/admin/absence-types/${id}`, data);
            showNotification(t('ui_leave.absence_type_updated'), 'success');
        } else {
            await api.post('/leave/admin/absence-types', data);
            showNotification(t('ui_leave.absence_type_created'), 'success');
        }

        closeTypeModal();
        await loadAbsenceTypesConfig();
    } catch (error) {
        if (!error.alreadyShown) showNotification(t('ui_leave.error', { detail: error.error || error.message }), 'error');
    }
}
