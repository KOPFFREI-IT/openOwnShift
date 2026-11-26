/**
 * Dialog: copy shifts from another week or day into the displayed week
 */

import { api } from '../../../core/api.js';
import { showAlert } from '../../../ui/dialogs.js';
import { addWeeks, bindOnce, formatDate, getWeeksInYear } from '../../../core/utils.js';
import { currentWeek } from '../../../core/data.js';
import { reloadWeek } from '../../../core/laden.js';
import { renderSmartShifts } from '../../smartshifts/rendering.js';
import { t } from '../../../core/i18n.js';

export function openImportModal() {
    const modal = document.getElementById('modal-import-week');
    if (!modal) {
        console.error('Modal not found: modal-import-week');
        return;
    }

    bindDialog(modal);
    document.getElementById('form-import-week').reset();

    initializeDefaults();
    // After the reset "last week" is selected; disable the fields accordingly
    updateFormState();

    modal.classList.add('active');
}

function closeImportModal() {
    const modal = document.getElementById('modal-import-week');
    if (modal) {
        modal.classList.remove('active');
    }
}

function initializeDefaults() {
    const targetDisplay = document.getElementById('import-target-display');
    if (targetDisplay) {
        targetDisplay.textContent = t('ui_templates.week_of_year', { week: currentWeek.week, year: currentWeek.year });
    }

    const lastWeekInfo = document.getElementById('letzte-woche-info');
    if (lastWeekInfo) {
        const prevWeek = addWeeks(currentWeek.year, currentWeek.week, -1);
        lastWeekInfo.textContent = t('ui_templates.week_of_year', { week: prevWeek.week, year: prevWeek.year });
    }

    // Preset the source: the week before the displayed one (also across
    // year boundaries and in years with 53 weeks)
    const prevWeekDefault = addWeeks(currentWeek.year, currentWeek.week, -1);
    const sourceYear = document.getElementById('quelle-jahr');
    const sourceWeek = document.getElementById('quelle-kw');

    if (sourceYear) sourceYear.value = prevWeekDefault.year;
    if (sourceWeek) sourceWeek.value = prevWeekDefault.week;

    document.getElementById('import-nur-struktur').checked = true;
    document.getElementById('import-mit-mitarbeitern').checked = false;
    document.getElementById('import-vorhandene-loeschen').checked = false;
}

/**
 * Close buttons, form, source selection and options (bound once)
 */
function bindDialog(modal) {
    if (!bindOnce(modal)) return;

    modal.addEventListener('click', (e) => {
        if (e.target.closest('[data-action="schliessen"]')) closeImportModal();
    });
    document.getElementById('form-import-week')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        await handleSubmit();
    });

    const radios = modal.querySelectorAll('input[name="quelle-typ"]');
    radios.forEach(radio => {
        radio.addEventListener('change', updateFormState);
    });

    // The two checkboxes exclude each other
    const structureOnly = document.getElementById('import-nur-struktur');
    const withEmployees = document.getElementById('import-mit-mitarbeitern');

    if (structureOnly && withEmployees) {
        structureOnly.addEventListener('change', () => {
            if (structureOnly.checked) withEmployees.checked = false;
        });
        withEmployees.addEventListener('change', () => {
            if (withEmployees.checked) structureOnly.checked = false;
        });
    }
}

/**
 * Enables the fields that belong to the selected source
 */
function updateFormState() {
    const selectedType = document.querySelector('input[name="quelle-typ"]:checked').value;

    const weekInput = document.getElementById('quelle-kw');
    const yearInput = document.getElementById('quelle-jahr');
    const dateInput = document.getElementById('quelle-datum');
    const targetDaySection = document.getElementById('ziel-tag-section');
    const targetDateInput = document.getElementById('ziel-datum');

    if (selectedType === 'week') {
        weekInput.disabled = false;
        yearInput.disabled = false;
        dateInput.disabled = true;
        if (targetDaySection) targetDaySection.hidden = true;
        if (targetDateInput) targetDateInput.value = '';
    } else if (selectedType === 'day') {
        weekInput.disabled = true;
        yearInput.disabled = true;
        dateInput.disabled = false;
        // Copying a day: the target day can be chosen
        if (targetDaySection) targetDaySection.hidden = false;
    } else {
        weekInput.disabled = true;
        yearInput.disabled = true;
        dateInput.disabled = true;
        if (targetDaySection) targetDaySection.hidden = true;
        if (targetDateInput) targetDateInput.value = '';
    }
}

async function handleSubmit() {
    const sourceType = document.querySelector('input[name="quelle-typ"]:checked').value;
    const structureOnly = document.getElementById('import-nur-struktur').checked;
    const withEmployees = document.getElementById('import-mit-mitarbeitern').checked;
    const deleteExisting = document.getElementById('import-vorhandene-loeschen').checked;

    const requestData = {
        source_type: sourceType,
        target_week: currentWeek.week,
        target_year: currentWeek.year,
        options: {
            structure_only: structureOnly,
            with_employees: withEmployees,
            delete_existing: deleteExisting
        }
    };

    // "last_week" needs no further source data, the server determines the week
    if (sourceType === 'week') {
        const week = parseInt(document.getElementById('quelle-kw').value);
        const year = parseInt(document.getElementById('quelle-jahr').value);

        if (!week || !year || week < 1 || week > getWeeksInYear(year)) {
            showAlert(year
                ? t('ui_templates.invalid_week_with_year', { year, weeks: getWeeksInYear(year) })
                : t('ui_templates.invalid_week'));
            return;
        }

        requestData.source_week = week;
        requestData.source_year = year;
    } else if (sourceType === 'day') {
        const date = document.getElementById('quelle-datum').value;

        if (!date) {
            showAlert(t('ui_templates.choose_source_date'));
            return;
        }

        requestData.source_date = date;

        // Optional target date; without one the server uses the same weekday in the target week
        const targetDate = document.getElementById('ziel-datum')?.value;
        if (targetDate) {
            requestData.target_date = targetDate;
        }
    }

    try {
        const response = await api.post('/import/shifts', requestData);

        const count = response.created_count;
        const deleted = response.deleted_count || 0;

        let message = t('ui_templates.import_done', { count });
        if (deleted > 0) {
            message += `\n${t('ui_templates.import_deleted', { count: deleted })}`;
        }
        const skipped = response.skipped_assignments || [];
        if (skipped.length > 0) {
            message += `\n\n${t('ui_templates.import_skipped', { count: skipped.length })}\n`
                + skipped.map(u => t('ui_templates.import_skipped_entry', { name: u.name, date: formatDate(u.date), reasons: u.reasons.join('; ') })).join('\n');
        }

        showAlert(message);
        closeImportModal();

        // Reload and redraw shifts, assignments and leads
        await reloadWeek();

        await renderSmartShifts();
    } catch (error) {
        console.error('Error importing:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.import_failed'));
    }
}
