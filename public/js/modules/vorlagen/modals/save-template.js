/**
 * Dialog: save the displayed week as a week template
 */

import { api } from '../../../core/api.js';
import { showAlert } from '../../../ui/dialogs.js';
import { currentWeek, data } from '../../../core/data.js';
import { refresh as reloadTemplates } from '../wochen-templates.js';
import { t } from '../../../core/i18n.js';
import { bindOnce } from '../../../core/utils.js';

export function openSaveTemplateModal() {
    const modal = document.getElementById('modal-save-template');
    if (!modal) {
        console.error('Modal not found: modal-save-template');
        return;
    }
    bindDialog(modal);

    document.getElementById('form-save-template').reset();

    loadWeekPreview();

    modal.classList.add('active');
}

function closeSaveTemplateModal() {
    const modal = document.getElementById('modal-save-template');
    if (modal) {
        modal.classList.remove('active');
    }
}

/**
 * Close buttons and form (bound once)
 */
function bindDialog(modal) {
    if (!bindOnce(modal)) return;

    modal.addEventListener('click', (e) => {
        if (e.target.closest('[data-action="schliessen"]')) closeSaveTemplateModal();
    });
    document.getElementById('form-save-template')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        await handleSubmit();
    });
}

/**
 * Source week, number of shifts and hours of the displayed week
 */
function loadWeekPreview() {
    const sourceEl = document.getElementById('save-template-source');
    const countEl = document.getElementById('save-template-count');
    const hoursEl = document.getElementById('save-template-hours');

    if (!sourceEl || !countEl || !hoursEl) return;

    sourceEl.textContent = t('ui_templates.week_of_year', { week: currentWeek.week, year: currentWeek.year });

    const shifts = data.shifts.filter(s =>
        s.year === currentWeek.year && s.week === currentWeek.week
    );

    const totalHours = shifts.reduce((sum, s) => sum + (parseFloat(s.hours) || 0), 0);

    countEl.textContent = shifts.length;
    hoursEl.textContent = `${totalHours.toFixed(1)}h`;
}

async function handleSubmit() {
    const name = document.getElementById('template-name').value.trim();
    const description = document.getElementById('template-description').value.trim();
    const isFavorite = document.getElementById('template-favorit').checked;

    if (!name) {
        showAlert(t('ui_templates.enter_name'));
        return;
    }

    try {
        await api.post('/week-templates', {
            name: name,
            description: description || null,
            source_week: currentWeek.week,
            source_year: currentWeek.year,
            is_favorite: isFavorite
        });

        showAlert(t('ui_templates.template_saved', { name }));
        closeSaveTemplateModal();

        await reloadTemplates();
    } catch (error) {
        console.error('Error saving template:', error);
        if (!error.alreadyShown) {
            showAlert(error.code === 'name_taken'
                ? t('ui_templates.template_name_exists')
                : t('ui_templates.error_saving_template'));
        }
    }
}
