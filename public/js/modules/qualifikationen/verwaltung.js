/**
 * Managing qualifications (areas tab): list, create, edit, delete
 */

import { api } from '../../core/api.js';
import { data } from '../../core/data.js';
import { escapeHtml, escapeAttr } from '../../core/utils.js';
import { t, tHtml } from '../../core/i18n.js';
import { showAlert, showConfirm } from '../../ui/dialogs.js';
import { loadQualifications } from './qualifikationen.js';

const field = (id) => document.getElementById(id);

export function renderQualifications() {
    const tbody = field('qualifikationen-list');
    if (!tbody) return;
    if (data.qualifications.length === 0) {
        tbody.innerHTML = `<tr><td colspan="4" class="u-text-center u-muted">${tHtml('ui_employees.qualifications_none')}</td></tr>`;
        return;
    }
    tbody.innerHTML = data.qualifications.map(q => `
        <tr${q.active ? '' : ' class="is-inactive"'}>
            <td>
                <strong>${escapeHtml(q.name)}</strong>${q.active ? '' : ` <span class="badge">${tHtml('ui_employees.qualification_inactive')}</span>`}
                ${q.description ? `<div class="qualification-description">${escapeHtml(q.description)}</div>` : ''}
            </td>
            <td>${q.required ? tHtml('ui_employees.qualification_required_yes') : tHtml('ui_employees.qualification_required_no')}</td>
            <td>${q.employee_count}</td>
            <td>
                <button class="btn-icon" data-action="qualifikation-bearbeiten" data-id="${escapeAttr(q.id)}" title="${tHtml('ui_employees.edit')}" aria-label="${tHtml('ui_employees.edit')}">✏️</button>
                <button class="btn-icon btn-danger-icon" data-action="qualifikation-loeschen" data-id="${escapeAttr(q.id)}" title="${tHtml('ui_employees.delete')}" aria-label="${tHtml('ui_employees.delete')}">🗑️</button>
            </td>
        </tr>
    `).join('');
}

function openDialog(q = null) {
    field('modal-qualifikation-titel').textContent = q ? t('ui_employees.qualification_edit') : t('ui_employees.qualification_add');
    field('qualifikation-id').value = q ? q.id : '';
    field('qualifikation-name').value = q ? q.name : '';
    field('qualifikation-beschreibung').value = q?.description || '';
    field('qualifikation-zwingend').checked = q ? q.required : false;
    field('qualifikation-aktiv').checked = q ? q.active : true;
    field('modal-qualifikation').classList.add('active');
    field('qualifikation-name').focus();
}

function closeDialog() {
    field('modal-qualifikation').classList.remove('active');
}

async function save(e) {
    e.preventDefault();
    const id = field('qualifikation-id').value;
    const values = {
        name: field('qualifikation-name').value,
        description: field('qualifikation-beschreibung').value,
        required: field('qualifikation-zwingend').checked,
        active: field('qualifikation-aktiv').checked
    };
    try {
        if (id) {
            await api.put(`qualifications/${id}`, values);
        } else {
            await api.post('qualifications', values);
        }
        closeDialog();
        await loadQualifications();
        renderQualifications();
    } catch (error) {
        console.error('Failed to save qualification:', error);
        if (!error.alreadyShown) await showAlert(error.message || t('ui_employees.qualification_save_error'));
    }
}

async function remove(id) {
    const q = data.qualifications.find(x => x.id === Number(id));
    if (!q || !await showConfirm(t('ui_employees.qualification_delete_confirm', { name: q.name, count: q.employee_count }))) {
        return;
    }
    try {
        await api.delete(`qualifications/${id}`);
        await loadQualifications();
        renderQualifications();
    } catch (error) {
        console.error('Failed to delete qualification:', error);
        if (!error.alreadyShown) await showAlert(error.message || t('ui_employees.qualification_delete_error'));
    }
}

field('add-qualifikation')?.addEventListener('click', () => openDialog());
field('form-qualifikation')?.addEventListener('submit', save);
field('modal-qualifikation')?.addEventListener('click', (e) => {
    if (e.target.closest('[data-action="qualifikation-schliessen"]')) closeDialog();
});
field('qualifikationen-list')?.addEventListener('click', (e) => {
    const button = e.target.closest('[data-action]');
    if (!button) return;
    if (button.dataset.action === 'qualifikation-bearbeiten') openDialog(data.qualifications.find(q => q.id === Number(button.dataset.id)));
    if (button.dataset.action === 'qualifikation-loeschen') remove(button.dataset.id);
});
