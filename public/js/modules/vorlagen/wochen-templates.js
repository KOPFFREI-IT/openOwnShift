/**
 * Week templates: list, preview, favorite and delete
 */

import { api } from '../../core/api.js';
import { showAlert, showConfirm } from '../../ui/dialogs.js';
import { bindOnce, escapeAttr, escapeHtml, safeColor, weekdayName } from '../../core/utils.js';
import { openTemplateLoadModal } from './modals/load-template.js';
import { t, tHtml } from '../../core/i18n.js';
import { readableColor } from '../../core/branding.js';

let templates = [];

export async function initWeekTemplates() {
    bindList();
    await refresh();
}

/**
 * Actions of the template list and the preview dialog (bound once)
 */
function bindList() {
    const container = document.getElementById('wochen-templates-list');
    if (!bindOnce(container)) return;

    container.addEventListener('click', (e) => {
        const button = e.target.closest('button[data-action]');
        if (!button) return;
        const id = parseInt(button.dataset.id);
        switch (button.dataset.action) {
            case 'anwenden': openTemplateLoadModal(id); break;
            case 'vorschau': viewTemplate(id); break;
            case 'favorit': toggleFavorite(id, button.dataset.favorit === '1'); break;
            case 'loeschen': deleteTemplate(id); break;
        }
    });

    const preview = document.getElementById('modal-template-vorschau');
    preview?.addEventListener('click', (e) => {
        const button = e.target.closest('[data-action]');
        if (!button) return;
        if (button.dataset.action === 'schliessen') closePreviewModal();
        else if (button.dataset.action === 'anwenden') applyFromPreview();
    });
}

async function loadTemplates() {
    try {
        templates = await api.get('/week-templates');
    } catch (error) {
        console.error('Error loading templates:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.error_loading_templates'));
    }
}

/**
 * Renders the template list (in the same style as the shift templates)
 */
function renderTemplates() {
    const container = document.getElementById('wochen-templates-list');
    const emptyState = document.getElementById('wochen-templates-empty');

    if (!container) return;

    if (templates.length === 0) {
        container.hidden = true;
        if (emptyState) emptyState.hidden = false;
        return;
    }

    container.hidden = false;
    if (emptyState) emptyState.hidden = true;

    container.innerHTML = templates.map(template => `
        <div class="wochen-template-item ${template.is_favorite ? 'favorit' : ''}" data-id="${escapeAttr(template.id)}">
            <div class="wochen-template-status ${template.is_favorite ? 'favorit' : ''}"></div>

            <div class="wochen-template-info">
                <div class="wochen-template-name">${escapeHtml(template.name)}</div>
                <div class="wochen-template-details">
                    <span>${tHtml('ui_templates.shift_count').replace('{count}', `<strong>${template.shift_count || 0}</strong>`)}</span>
                    <span>•</span>
                    <span>${tHtml('ui_templates.list_hours_total').replace('{hours}', `<strong>${template.total_hours || 0}h</strong>`)}</span>
                    ${template.source_week ? `<span>•</span><span>${tHtml('ui_templates.week_of_year', { week: template.source_week, year: template.source_year })}</span>` : ''}
                    ${template.description ? `<span>•</span><span class="wochen-template-description">${escapeHtml(template.description)}</span>` : ''}
                </div>
            </div>

            <div class="wochen-template-actions">
                <button type="button" class="btn-primary" data-action="anwenden" data-id="${escapeAttr(template.id)}">
                    ${tHtml('ui_templates.apply')}
                </button>
                <button type="button" data-action="vorschau" data-id="${escapeAttr(template.id)}">
                    ${tHtml('ui_templates.preview')}
                </button>
                <button type="button" data-action="favorit" data-id="${escapeAttr(template.id)}" data-favorit="${template.is_favorite ? '0' : '1'}">
                    ${template.is_favorite ? tHtml('ui_templates.no_favorite') : tHtml('ui_templates.favorite')}
                </button>
                <button type="button" data-action="loeschen" data-id="${escapeAttr(template.id)}" class="action-delete">
                    ${tHtml('ui_templates.delete')}
                </button>
            </div>
        </div>
    `).join('');
}

let currentPreviewTemplateId = null;

// Color for shifts of a deleted area
const COLOR_WITHOUT_AREA = '#94a3b8';

/**
 * Shows the details of a template in the preview dialog
 */
async function viewTemplate(templateId) {
    try {
        const template = await api.get(`/week-templates/${templateId}`);
        currentPreviewTemplateId = templateId;

        const shifts = template.shifts || [];
        const totalHours = shifts.reduce((sum, s) => sum + (s.hours || 0), 0);
        const totalStaff = shifts.reduce((sum, s) => sum + (Number(s.required_staff) || 0), 0);
        const leadsCount = shifts.filter(s => s.needs_lead).length;

        document.getElementById('vorschau-template-name').textContent = template.name;
        document.getElementById('vorschau-schichten-count').textContent = shifts.length;
        document.getElementById('vorschau-stunden').textContent = Math.round(totalHours * 100) / 100 + 'h';
        document.getElementById('vorschau-ma-count').textContent = totalStaff;
        document.getElementById('vorschau-leads-count').textContent = leadsCount;
        document.getElementById('vorschau-beschreibung').textContent = template.description || '-';

        const grouped = {};
        shifts.forEach(s => {
            const areaKey = s.area_id || 'unknown';
            if (!grouped[areaKey]) {
                grouped[areaKey] = {
                    name: s.area_name || t('ui_templates.unknown'),
                    color: s.area_color || COLOR_WITHOUT_AREA,
                    shifts: []
                };
            }
            grouped[areaKey].shifts.push(s);
        });

        // Within each area by weekday and time
        Object.values(grouped).forEach(area => {
            area.shifts.sort((a, b) => {
                const dayDiff = a.weekday - b.weekday;
                if (dayDiff !== 0) return dayDiff;
                return a.start_time.localeCompare(b.start_time);
            });
        });

        const container = document.getElementById('vorschau-schichten-container');
        let html = '';

        Object.values(grouped).forEach(area => {
            const areaShifts = area.shifts;
            const areaHours = areaShifts.reduce((sum, s) => sum + (s.hours || 0), 0);
            const areaStaff = areaShifts.reduce((sum, s) => sum + (Number(s.required_staff) || 0), 0);
            const leadsNeeded = areaShifts.filter(s => s.needs_lead).length;

            html += `
                <div class="vorschau-bereich">
                    <div class="vorschau-bereich-header" data-style-border-left-color="${escapeAttr(safeColor(area.color, COLOR_WITHOUT_AREA))}">
                        <div class="vorschau-bereich-title">
                            <span class="u-bold" data-style-color="${escapeAttr(readableColor(safeColor(area.color, COLOR_WITHOUT_AREA)))}">${escapeHtml(area.name)}</span>
                        </div>
                        <div class="vorschau-bereich-stats">
                            <span>${tHtml('ui_templates.shift_count', { count: areaShifts.length })}</span>
                            <span>•</span>
                            <span>${Math.round(areaHours * 10) / 10}h</span>
                            <span>•</span>
                            <span>${tHtml('ui_templates.staff_count', { count: areaStaff })}</span>
                            ${leadsNeeded > 0 ? `<span>•</span><span class="vorschau-bereich-leads">${tHtml('ui_templates.lead_count', { count: leadsNeeded })}</span>` : ''}
                        </div>
                    </div>
                    <div class="vorschau-bereich-schichten">
                        ${areaShifts.map(s => `
                            <div class="vorschau-schicht">
                                <div class="vorschau-schicht-tag-short">${weekdayName(s.weekday).substring(0, 2)}</div>
                                <div class="vorschau-schicht-zeit">${escapeHtml(s.start_time)} - ${escapeHtml(s.end_time)}</div>
                                <div class="vorschau-schicht-name">${escapeHtml(s.name)}</div>
                                <div class="vorschau-schicht-details">
                                    <span>${Math.round((s.hours || 0) * 100) / 100}h</span>
                                    <span class="vorschau-schicht-ma">${tHtml('ui_templates.staff_count', { count: Number(s.required_staff) || 0 })}</span>
                                    ${s.needs_lead ? `<span class="vorschau-schicht-lead">${tHtml('ui_templates.lead')}</span>` : ''}
                                </div>
                            </div>
                        `).join('')}
                    </div>
                </div>
            `;
        });

        if (html === '') {
            html = `<div class="vorschau-leer">${tHtml('ui_templates.no_shifts_in_template')}</div>`;
        }

        container.innerHTML = html;

        document.getElementById('modal-template-vorschau').classList.add('active');
    } catch (error) {
        console.error('Error loading template:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.error_loading_template'));
    }
}

function closePreviewModal() {
    document.getElementById('modal-template-vorschau').classList.remove('active');
    currentPreviewTemplateId = null;
}

function applyFromPreview() {
    if (currentPreviewTemplateId) {
        const templateId = currentPreviewTemplateId; // closing the dialog resets it
        closePreviewModal();
        openTemplateLoadModal(templateId);
    }
}

async function toggleFavorite(templateId, isFavorite) {
    try {
        await api.put(`/week-templates/${templateId}`, {
            is_favorite: isFavorite
        });

        await refresh();
    } catch (error) {
        console.error('Error toggling favorite:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.error_updating'));
    }
}

async function deleteTemplate(templateId) {
    const template = templates.find(entry => entry.id === templateId);
    if (!template) return;

    const confirmed = await showConfirm(
        t('ui_templates.confirm_delete_template', { name: template.name })
    );

    if (!confirmed) return;

    try {
        await api.delete(`/week-templates/${templateId}`);
        showAlert(t('ui_templates.template_deleted'));
        await refresh();
    } catch (error) {
        console.error('Error deleting template:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.error_deleting'));
    }
}

/**
 * Reloads the templates, e.g. after a week was saved as a template
 */
export async function refresh() {
    await loadTemplates();
    renderTemplates();
}
