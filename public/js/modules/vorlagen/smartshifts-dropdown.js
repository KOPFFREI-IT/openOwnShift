/**
 * Template dropdown in the planner: save the week as a template, copy the
 * previous week, import a week and apply week templates directly while planning
 */

import { api } from '../../core/api.js';
import { addWeeks, bindOnce, escapeAttr, escapeHtml } from '../../core/utils.js';
import { t, tHtml } from '../../core/i18n.js';
import { currentWeek, data } from '../../core/data.js';
import { showAlert, showChoiceDialog, showConfirm } from '../../ui/dialogs.js';
import { openSaveTemplateModal } from './modals/save-template.js';
import { openImportModal } from './modals/import-week.js';
import { reloadWeek } from '../../core/laden.js';
import { renderSmartShifts } from '../smartshifts/rendering.js';

let templates = [];
let dropdownOpen = false;

export function initTemplatesDropdown() {
    const btn = document.getElementById('vorlagen-dropdown-btn');
    const menu = document.getElementById('vorlagen-dropdown-menu');

    if (!btn || !menu) {
        console.warn('Template dropdown not found');
        return;
    }

    // Called on every switch to the planner, so listeners are bound only once
    if (bindOnce(menu)) {
        setupDropdownToggle(btn, menu);
        setupActionButtons(menu);
    }
    loadTemplates();
}

function setupDropdownToggle(btn, menu) {
    btn.addEventListener('click', (e) => {
        e.preventDefault();
        e.stopPropagation();
        toggleDropdown();
    });

    // A click outside closes the menu
    document.addEventListener('click', (e) => {
        if (dropdownOpen && !menu.contains(e.target)) {
            closeDropdown();
        }
    });
}

function toggleDropdown() {
    const menu = document.getElementById('vorlagen-dropdown-menu');
    const btn = document.getElementById('vorlagen-dropdown-btn');

    if (!menu || !btn) return;

    if (dropdownOpen) {
        closeDropdown();
    } else {
        const rect = btn.getBoundingClientRect();
        menu.style.top = (rect.bottom + 4) + 'px';
        menu.style.left = rect.left + 'px';
        menu.hidden = false;
        dropdownOpen = true;

        loadTemplates();
    }
}

function closeDropdown() {
    const menu = document.getElementById('vorlagen-dropdown-menu');
    if (menu) {
        menu.hidden = true;
    }
    dropdownOpen = false;
}

function setupActionButtons(menu) {
    const saveBtn = document.getElementById('vorlagen-save-week');
    const copyLastBtn = document.getElementById('vorlagen-copy-last');
    const importBtn = document.getElementById('vorlagen-import-from');
    const manageBtn = document.getElementById('vorlagen-manage');

    if (saveBtn) {
        saveBtn.addEventListener('click', () => {
            closeDropdown();
            openSaveTemplateModal();
        });
    }

    if (copyLastBtn) {
        copyLastBtn.addEventListener('click', () => {
            closeDropdown();
            copyLastWeekQuick();
        });
    }

    if (importBtn) {
        importBtn.addEventListener('click', () => {
            closeDropdown();
            openImportModal();
        });
    }

    if (manageBtn) {
        manageBtn.addEventListener('click', () => {
            closeDropdown();
            // Switch to the templates tab like the navigation does
            document.querySelector('nav [data-tab="vorlagen"]')?.click();
        });
    }

    document.getElementById('vorlagen-templates-list')?.addEventListener('click', (e) => {
        const entry = e.target.closest('button[data-action="anwenden"]');
        if (entry && menu.contains(entry)) {
            applyTemplate(parseInt(entry.dataset.id));
        }
    });
}

async function loadTemplates() {
    try {
        templates = await api.get('/week-templates');
        renderTemplatesList();
    } catch (error) {
        console.error('Error loading templates:', error);
    }
}

function renderTemplatesList() {
    const container = document.getElementById('vorlagen-templates-list');
    const countEl = document.getElementById('vorlagen-count');

    if (!container) return;

    if (countEl) {
        countEl.textContent = `(${templates.length})`;
    }

    if (templates.length === 0) {
        container.innerHTML = `<div class="vorlagen-dropdown-leer">${tHtml('ui_templates.week_templates_empty_title')}</div>`;
        return;
    }

    // Favorites first
    const sortedTemplates = [...templates].sort((a, b) => {
        if (a.is_favorite && !b.is_favorite) return -1;
        if (!a.is_favorite && b.is_favorite) return 1;
        return a.name.localeCompare(b.name);
    });

    container.innerHTML = sortedTemplates.map(template => `
        <button type="button" class="dropdown-item vorlagen-dropdown-item" data-action="anwenden" data-id="${escapeAttr(template.id)}">
            <span>${template.is_favorite ? '⭐ ' : ''}${escapeHtml(template.name)}</span>
            <span class="vorlagen-dropdown-count">${tHtml('ui_templates.shift_count', { count: template.shift_count || 0 })}</span>
        </button>
    `).join('');
}

/**
 * Copies the previous week (quick action)
 */
async function copyLastWeekQuick() {
    const prevWeek = addWeeks(currentWeek.year, currentWeek.week, -1);
    const target = t('ui_templates.week_of_year', { week: currentWeek.week, year: currentWeek.year });
    const source = t('ui_templates.week_of_year', { week: prevWeek.week, year: prevWeek.year });
    const existing = getExistingShiftCount(currentWeek.year, currentWeek.week);

    // As when loading a template: do not double a filled week without asking
    let deleteExisting = false;
    if (existing > 0) {
        const choice = await showChoiceDialog({
            title: t('ui_templates.copy_last_title'),
            message: `${tHtml('ui_templates.week_contains', { target }).replace('{shifts}', `<strong>${tHtml('ui_templates.shift_count', { count: existing })}</strong>`)} ${tHtml('ui_templates.copy_last_without_staff', { source })}<br><br>${tHtml('ui_templates.how_to_continue')}`,
            icon: '📋',
            choices: [
                { label: t('ui_templates.add'), value: 'add', variant: 'primary' },
                { label: t('ui_templates.overwrite_delete', { count: existing }), value: 'overwrite', variant: 'danger' }
            ]
        });
        if (!choice) return;
        deleteExisting = choice === 'overwrite';
    } else if (!await showConfirm(t('ui_templates.copy_last_confirm', { source, target }))) {
        return;
    }

    try {
        const response = await api.post('/import/shifts', {
            source_type: 'last_week',
            target_week: currentWeek.week,
            target_year: currentWeek.year,
            options: {
                structure_only: true,
                delete_existing: deleteExisting
            }
        });

        showAlert(response.deleted_count > 0
            ? t('ui_templates.copied_with_deleted', { count: response.created_count, deleted: response.deleted_count })
            : t('ui_templates.copied', { count: response.created_count }));

        // Reload shifts, assignments and leads (when overwriting, the server
        // deletes the previous assignments)
        await reloadWeek();

        await renderSmartShifts();
    } catch (error) {
        console.error('Error copying:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.error_copying'));
    }
}

/**
 * Applies a template (from the dropdown)
 */
async function applyTemplate(templateId) {

    const template = templates.find(entry => entry.id === templateId);
    if (!template) return;

    const existingCount = getExistingShiftCount(currentWeek.year, currentWeek.week);

    let overwrite = false;

    if (existingCount > 0) {
        // The week already has shifts: the user chooses
        const choice = await showChoiceDialog({
            title: t('ui_templates.apply_title', { name: template.name }),
            message: `${tHtml('ui_templates.week_contains', { target: t('ui_templates.week_of_year', { week: currentWeek.week, year: currentWeek.year }) }).replace('{shifts}', `<strong>${tHtml('ui_templates.shift_count', { count: existingCount })}</strong>`)}<br><br>${tHtml('ui_templates.how_to_continue')}`,
            icon: '📋',
            choices: [
                { label: t('ui_templates.add_counts', { template: template.shift_count, existing: existingCount }), value: 'add', variant: 'primary' },
                { label: t('ui_templates.overwrite_counts', { existing: existingCount, template: template.shift_count }), value: 'overwrite', variant: 'danger' }
            ]
        });

        if (!choice) return; // cancelled

        overwrite = (choice === 'overwrite');
    } else {
        // Empty week: still the same dialog, with the shift count
        const choice = await showChoiceDialog({
            title: t('ui_templates.apply_title', { name: template.name }),
            message: tHtml('ui_templates.apply_to_week', { count: template.shift_count, target: t('ui_templates.week_of_year', { week: currentWeek.week, year: currentWeek.year }) }),
            icon: '📋',
            choices: [
                { label: t('ui_templates.load_template'), value: 'add', variant: 'primary' }
            ]
        });

        if (!choice) return; // cancelled
    }

    try {
        const response = await api.post(`/week-templates/${templateId}/apply`, {
            target_week: currentWeek.week,
            target_year: currentWeek.year,
            overwrite
        });

        showAlert(response.deleted_count > 0
            ? t('ui_templates.loaded_with_deleted', { count: response.created_count, deleted: response.deleted_count })
            : t('ui_templates.loaded', { count: response.created_count }));

        // Reload shifts, assignments and leads (when overwriting, the server
        // deletes the previous assignments)
        await reloadWeek();

        await renderSmartShifts();
    } catch (error) {
        console.error('Error applying template:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.error_loading_template'));
    }
}

/**
 * Number of existing shifts in the target week
 */
function getExistingShiftCount(year, week) {
    return data.shifts.filter(s => s.year === year && s.week === week).length;
}
