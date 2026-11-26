/**
 * Leave management: reasons for special leave with a fixed entitlement
 */

import { api } from '../../core/api.js';
import { t, tHtml } from '../../core/i18n.js';
import { escapeHtml, escapeAttr, formatDays } from '../../core/utils.js';
import { showConfirm } from '../../ui/dialogs.js';
import { ICON_EDIT, ICON_DELETE, delegate, showNotification } from './gemeinsam.js';
import { applyRoles } from '../../core/rollen.js';

let cachedSpecialLeaveReasons = [];

export function initSpecialLeaveReasons() {
    document.getElementById('btn-neuer-grund').addEventListener('click', () => showCreateReasonModal());
    document.getElementById('btn-cancel-grund').addEventListener('click', () => closeReasonModal());
    document.getElementById('form-sonderurlaub-grund').addEventListener('submit', saveSpecialLeaveReason);

    delegate(document.getElementById('sonderurlaub-gruende-list'), 'click', (target) => {
        const id = target.dataset.grundId;
        if (target.dataset.action === 'grund-bearbeiten') editReason(id);
        if (target.dataset.action === 'grund-loeschen') deleteReason(id);
    });
}

export async function loadSpecialLeaveReasons() {
    try {
        cachedSpecialLeaveReasons = await api.get('/leave/admin/special-leave-reasons');
        renderSpecialLeaveReasonsTable();
    } catch (error) {
        console.error('Failed to load special leave reasons:', error);
        document.getElementById('sonderurlaub-gruende-list').innerHTML =
            `<div class="u-danger">${tHtml('ui_leave.load_failed')}</div>`;
    }
}

function renderSpecialLeaveReasonsTable() {
    const container = document.getElementById('sonderurlaub-gruende-list');
    if (!container) return;

    if (cachedSpecialLeaveReasons.length === 0) {
        container.innerHTML = `<div class="u-muted">${tHtml('ui_leave.no_special_reasons')}</div>`;
        return;
    }

    let html = `
        <table class="data-table u-w-full">
            <thead>
                <tr>
                    <th class="u-text-left">${tHtml('ui_leave.label')}</th>
                    <th class="urlaub-col-schmal">${tHtml('ui_leave.days_label')}</th>
                    <th class="urlaub-col-schmal">${tHtml('ui_leave.active')}</th>
                    <th class="urlaub-col-schmal">${tHtml('ui_leave.actions')}</th>
                </tr>
            </thead>
            <tbody>
    `;

    cachedSpecialLeaveReasons.forEach(reason => {
        const id = escapeAttr(reason.id);
        html += `
            <tr>
                <td>${escapeHtml(reason.label)}</td>
                <td class="u-text-center">${formatDays(reason.days)}</td>
                <td class="u-text-center">
                    ${reason.active ? '<span class="abw-ok">✓</span>' : '<span class="u-muted">✗</span>'}
                </td>
                <td class="u-text-center">
                    <div class="urlaub-aktionen">
                        <button class="btn-icon" data-action="grund-bearbeiten" data-rollen="admin planner" data-grund-id="${id}" title="${tHtml('ui_leave.edit')}">
                            ${ICON_EDIT}
                        </button>
                        <button class="btn-icon btn-icon-danger" data-action="grund-loeschen" data-rollen="admin planner" data-grund-id="${id}" title="${tHtml('ui_leave.delete')}">
                            ${ICON_DELETE}
                        </button>
                    </div>
                </td>
            </tr>
        `;
    });

    html += '</tbody></table>';
    container.innerHTML = html;
    applyRoles(container);
}

function showCreateReasonModal() {
    document.getElementById('modal-grund-title').textContent = t('ui_leave.special_reason_create_title');
    document.getElementById('grund-id').value = '';
    document.getElementById('grund-bezeichnung').value = '';
    document.getElementById('grund-tage').value = 1;
    document.getElementById('grund-aktiv').checked = true;
    document.getElementById('grund-beantragbar').checked = true;
    document.getElementById('grund-nachweis').checked = false;

    document.getElementById('modal-edit-sonderurlaub-grund').classList.add('active');
}

function editReason(id) {
    const reason = cachedSpecialLeaveReasons.find(g => String(g.id) === id);
    if (!reason) return;

    document.getElementById('modal-grund-title').textContent = t('ui_leave.edit_named', { name: reason.label });
    document.getElementById('grund-id').value = reason.id;
    document.getElementById('grund-bezeichnung').value = reason.label;
    document.getElementById('grund-tage').value = reason.days;
    document.getElementById('grund-aktiv').checked = reason.active == 1;
    document.getElementById('grund-beantragbar').checked = reason.requestable_by_employee == 1;
    document.getElementById('grund-nachweis').checked = reason.requires_proof == 1;

    document.getElementById('modal-edit-sonderurlaub-grund').classList.add('active');
}

function closeReasonModal() {
    document.getElementById('modal-edit-sonderurlaub-grund').classList.remove('active');
}

async function saveSpecialLeaveReason(event) {
    event.preventDefault();

    const id = document.getElementById('grund-id').value;
    const data = {
        label: document.getElementById('grund-bezeichnung').value,
        days: parseFloat(document.getElementById('grund-tage').value),
        active: document.getElementById('grund-aktiv').checked,
        requestable_by_employee: document.getElementById('grund-beantragbar').checked ? 1 : 0,
        requires_proof: document.getElementById('grund-nachweis').checked ? 1 : 0
    };

    try {
        if (id) {
            await api.put(`/leave/admin/special-leave-reasons/${id}`, data);
            showNotification(t('ui_leave.special_reason_updated'), 'success');
        } else {
            await api.post('/leave/admin/special-leave-reasons', data);
            showNotification(t('ui_leave.special_reason_created'), 'success');
        }

        closeReasonModal();
        await loadSpecialLeaveReasons();
    } catch (error) {
        if (!error.alreadyShown) showNotification(t('ui_leave.error', { detail: error.error || error.message }), 'error');
    }
}

async function deleteReason(id) {
    if (!await showConfirm(t('ui_leave.special_reason_delete_confirm'))) {
        return;
    }

    try {
        await api.delete(`/leave/admin/special-leave-reasons/${id}`);
        showNotification(t('ui_leave.special_reason_deleted'), 'success');
        await loadSpecialLeaveReasons();
    } catch (error) {
        if (!error.alreadyShown) showNotification(t('ui_leave.error', { detail: error.error || error.message }), 'error');
    }
}
