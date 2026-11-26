/**
 * Leave management: leave blackouts (periods with a block or a warning)
 */

import { api } from '../../core/api.js';
import { fetchAreaList } from '../../core/laden.js';
import { t, tHtml } from '../../core/i18n.js';
import { escapeAttr, escapeHtml, formatDate } from '../../core/utils.js';
import { showConfirm } from '../../ui/dialogs.js';
import { ICON_DELETE, delegate, showNotification } from './gemeinsam.js';

export function initBlackouts() {
    document.getElementById('btn-neue-sperre').addEventListener('click', () => showCreateBlackoutModal());
    delegate(document.getElementById('sperren-container'), 'click', (target) => {
        if (target.dataset.action === 'sperre-loeschen') deleteBlackout(target.dataset.sperreId);
    });
}

export async function loadBlackouts() {
    try {
        const blackouts = await api.get('/leave/admin/blackouts');
        renderBlackouts(blackouts);
    } catch (error) {
        console.error('[LeaveAdmin] Failed to load blackouts:', error);
        if (!error.alreadyShown) showNotification(t('ui_leave.blackouts_load_error', { detail: error.message }), 'error');
    }
}

function renderBlackouts(blackouts) {
    const container = document.getElementById('sperren-container');
    if (!container) return;

    if (blackouts.length === 0) {
        container.innerHTML = `<div class="empty-state"><p>${tHtml('ui_leave.no_blackouts')}</p></div>`;
        return;
    }

    let html = '<table class="sperren-table">';
    html += `<thead><tr><th>${tHtml('ui_leave.period')}</th><th>${tHtml('ui_leave.label')}</th><th>${tHtml('ui_leave.area')}</th><th>${tHtml('ui_leave.type')}</th><th>${tHtml('ui_leave.actions')}</th></tr></thead><tbody>`;

    blackouts.forEach(s => {
        const from = formatDate(s.start_date);
        const to = formatDate(s.end_date);
        html += '<tr>';
        html += `<td>${from} - ${to}</td>`;
        html += `<td>${escapeHtml(s.label)}</td>`;
        html += `<td>${escapeHtml(s.area_name || t('ui_leave.all'))}</td>`;
        html += `<td><span class="badge badge-${s.kind === 'block' ? 'danger' : 'warning'}">${s.kind === 'block' ? tHtml('ui_leave.blackout_block') : tHtml('ui_leave.blackout_warning')}</span></td>`;
        html += `<td><button class="btn-icon btn-icon-danger" data-action="sperre-loeschen" data-sperre-id="${escapeAttr(s.id)}" title="${tHtml('ui_leave.delete')}">
            ${ICON_DELETE}
        </button></td>`;
        html += '</tr>';
    });

    html += '</tbody></table>';
    container.innerHTML = html;
}

async function showCreateBlackoutModal() {
    const areas = await fetchAreaList();
    const areaOptions = areas.map(b => `<option value="${escapeAttr(b.id)}">${escapeHtml(b.name)}</option>`).join('');

    const modal = document.createElement('div');
    modal.className = 'modal active';
    modal.innerHTML = `
        <div class="modal-content modal-w-500">
            <h3 class="dialog-title">${tHtml('ui_leave.blackout_create_title')}</h3>

            <form id="form-create-sperre">
                <div class="form-group">
                    <label for="sperre-von">${tHtml('ui_leave.date_from_required')}</label>
                    <input type="date" id="sperre-von" class="form-input" required>
                </div>

                <div class="form-group">
                    <label for="sperre-bis">${tHtml('ui_leave.date_to_required')}</label>
                    <input type="date" id="sperre-bis" class="form-input" required>
                </div>

                <div class="form-group">
                    <label for="sperre-bezeichnung">${tHtml('ui_leave.label_required')}</label>
                    <input type="text" id="sperre-bezeichnung" class="form-input" placeholder="${tHtml('ui_leave.blackout_label_placeholder')}" required>
                </div>

                <div class="form-group">
                    <label for="sperre-bereich">${tHtml('ui_leave.applies_to')}</label>
                    <select id="sperre-bereich" class="form-input">
                        <option value="">${tHtml('ui_leave.all_areas')}</option>
                        ${areaOptions}
                    </select>
                </div>

                <div class="form-group">
                    <label for="sperre-typ">${tHtml('ui_leave.type')}</label>
                    <select id="sperre-typ" class="form-input">
                        <option value="block">${tHtml('ui_leave.blackout_kind_block')}</option>
                        <option value="warning">${tHtml('ui_leave.blackout_kind_warning')}</option>
                    </select>
                </div>
            </form>

            <div class="modal-actions dialog-actions-compact">
                <button type="button" class="btn-secondary" data-action="abbrechen">${tHtml('ui_leave.cancel')}</button>
                <button type="button" class="btn-primary" data-action="erstellen">${tHtml('ui_leave.create')}</button>
            </div>
        </div>
    `;

    document.body.appendChild(modal);

    modal.addEventListener('click', (e) => {
        if (e.target === modal) {
            modal.remove();
            return;
        }
        const action = e.target.closest('[data-action]')?.dataset.action;
        if (action === 'abbrechen') modal.remove();
        if (action === 'erstellen') submitCreateBlackout(modal);
    });
}

async function submitCreateBlackout(modal) {
    const form = modal.querySelector('#form-create-sperre');
    if (!form.checkValidity()) {
        form.reportValidity();
        return;
    }

    const data = {
        start_date: modal.querySelector('#sperre-von').value,
        end_date: modal.querySelector('#sperre-bis').value,
        label: modal.querySelector('#sperre-bezeichnung').value,
        kind: modal.querySelector('#sperre-typ').value,
        area_id: modal.querySelector('#sperre-bereich').value || null
    };

    try {
        await api.post('/leave/admin/blackouts', data);
        // Close only this dialog, not the built-in ones of other tabs
        modal.remove();
        showNotification(t('ui_leave.blackout_created'), 'success');
        await loadBlackouts();
    } catch (error) {
        if (!error.alreadyShown) showNotification(t('ui_leave.create_error', { detail: error.error || error.message }), 'error');
    }
}

async function deleteBlackout(id) {
    if (!await showConfirm(t('ui_leave.blackout_delete_confirm'))) return;

    try {
        await api.delete(`/leave/admin/blackouts/${id}`);
        showNotification(t('ui_leave.blackout_deleted'), 'success');
        await loadBlackouts();
    } catch (error) {
        if (!error.alreadyShown) showNotification(t('ui_leave.delete_error', { detail: error.error || error.message }), 'error');
    }
}
