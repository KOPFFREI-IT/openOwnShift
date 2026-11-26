/**
 * Public holidays module
 *
 * Managing public holidays:
 * - create, edit, delete
 * - import from an external API
 * - table rendering
 */

import { api } from '../../core/api.js';
import { showAlert, showConfirm } from '../../ui/dialogs.js';
import { escapeAttr, escapeHtml, fillYearSelect, parseLocalDate, WEEKDAYS_SHORT, weekdayIndex } from '../../core/utils.js';
import { updateWorkOnHolidaysConfig, updateStateConfig, updateHalfHolidayFreeFrom, clearHolidayCache } from './utils.js';
import { loadWeekAbsences } from '../../core/laden.js';
import { t, tHtml } from '../../core/i18n.js';

// State
let currentEditId = null;
// Year and state of the import preview shown; only exactly this one is imported
let importPreview = null;

/**
 * Loads the public holidays and shows them in the settings table
 */
export async function loadHolidays() {
    // The list reloads after every change: planning then reloads the holidays as well
    clearHolidayCache();
    const year = document.getElementById('filter-feiertage-jahr')?.value || new Date().getFullYear();
    const state = document.getElementById('filter-feiertage-bundesland')?.value || '';
    
    try {
        let url = `public-holidays?year=${year}`;
        if (state) {
            url += `&state=${state}`;
        }
        
        const holidays = await api.get(url);
        renderHolidayTable(holidays);
        showHolidayCheck();
        
        const countEl = document.getElementById('feiertage-count');
        if (countEl) {
            countEl.textContent = state
                ? t('ui_holidays.count_state', { count: holidays.length, year, state })
                : t('ui_holidays.count', { count: holidays.length, year });
        }
    } catch (error) {
        console.error('Failed to load public holidays:', error);
        const tbody = document.getElementById('feiertage-tbody');
        if (tbody) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="6" class="feiertage-leer feiertage-fehler">
                        ${tHtml('ui_holidays.load_error')}
                    </td>
                </tr>
            `;
        }
    }
}

/**
 * Warns if the selected state has no regional holidays entered for the
 * current or next year (year not imported)
 */
async function showHolidayCheck() {
    const hint = document.getElementById('feiertage-pruefung');
    if (!hint) return;
    try {
        const { state, years_without_regional: years } = await api.get('public-holidays/check');
        hint.hidden = years.length === 0;
        if (years.length > 0) {
            hint.textContent = t('ui_holidays.check_missing', { state, years: years.join(t('ui_holidays.year_separator')) });
        }
    } catch (error) {
        // The list stays usable, the hint is an extra
        console.error('Public holiday check failed:', error);
        hint.hidden = true;
    }
}

function renderHolidayTable(holidays) {
    const tbody = document.getElementById('feiertage-tbody');
    if (!tbody) return;
    
    if (holidays.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="6" class="feiertage-leer">
                    ${tHtml('ui_holidays.none_found_hint')}
                </td>
            </tr>
        `;
        return;
    }
    
    tbody.innerHTML = holidays.map(f => {
        const dateFormatted = formatHolidayDate(f.date);
        const stateDisplay = f.state || t('ui_holidays.nationwide');
        
        return `
            <tr>
                <td>
                    ${dateFormatted}
                </td>
                <td>
                    ${escapeHtml(f.name)}
                    ${f.half_day ? `<span class="feiertage-zusatz">${tHtml('ui_holidays.half_day')}</span>` : ''}
                </td>
                <td>
                    <span class="u-text-12 u-muted">${escapeHtml(stateDisplay)}</span>
                </td>
                <td class="u-text-center">
                    ${f.recurring ? `<span class="abw-ok">${tHtml('ui_holidays.yes')}</span>` : `<span class="u-muted">${tHtml('ui_holidays.no')}</span>`}
                </td>
                <td class="u-text-center">
                    ${f.active ? `<span class="abw-ok">${tHtml('ui_holidays.active')}</span>` : `<span class="u-danger">${tHtml('ui_holidays.inactive')}</span>`}
                </td>
                <td class="u-text-right">
                    <button class="btn-secondary btn-small feiertage-bearbeiten" data-action="feiertag-bearbeiten" data-id="${escapeAttr(f.id)}">${tHtml('ui_holidays.edit')}</button>
                    <button class="btn-danger btn-small" data-action="feiertag-loeschen" data-id="${escapeAttr(f.id)}">${tHtml('ui_holidays.delete')}</button>
                </td>
            </tr>
        `;
    }).join('');
}

function formatHolidayDate(date) {
    const [year, month, day] = date.split('-');
    const weekday = WEEKDAYS_SHORT[weekdayIndex(parseLocalDate(date))];
    return `${weekday}, ${day}.${month}.${year}`;
}

/**
 * Opens the dialog to create or edit a public holiday
 */
function openHolidayModal(holiday = null) {
    currentEditId = holiday?.id || null;
    
    const modal = document.getElementById('modal-feiertag');
    if (!modal) {
        console.error('Dialog not found');
        return;
    }
    
    const title = modal.querySelector('h3');
    if (title) {
        title.textContent = holiday ? t('ui_holidays.dialog_edit') : t('ui_holidays.add');
    }
    
    // Clear or fill the form
    document.getElementById('feiertag-datum').value = holiday?.date || '';
    document.getElementById('feiertag-name').value = holiday?.name || '';
    document.getElementById('feiertag-bundesland').value = holiday?.state || '';
    document.getElementById('feiertag-wiederkehrend').checked = holiday?.recurring || false;
    document.getElementById('feiertag-halber-tag').checked = holiday?.half_day || false;
    document.getElementById('feiertag-aktiv').checked = holiday?.active !== false;
    
    modal.classList.add('active');
}

function closeHolidayModal() {
    const modal = document.getElementById('modal-feiertag');
    if (modal) {
        modal.classList.remove('active');
    }
    currentEditId = null;
}

/**
 * Saves the public holiday (create or change)
 */
async function saveHoliday(e) {
    e.preventDefault();
    
    const data = {
        date: document.getElementById('feiertag-datum').value,
        name: document.getElementById('feiertag-name').value,
        state: document.getElementById('feiertag-bundesland').value || null,
        recurring: document.getElementById('feiertag-wiederkehrend').checked,
        half_day: document.getElementById('feiertag-halber-tag').checked,
        active: document.getElementById('feiertag-aktiv').checked
    };
    
    try {
        if (currentEditId) {
            const response = await api.put(`public-holidays/${currentEditId}`, data);
            await showAlert(t('ui_holidays.updated') + recalculatedHint(response));
        } else {
            const response = await api.post('public-holidays', data);
            await showAlert(t('ui_holidays.created') + recalculatedHint(response));
        }
        
        closeHolidayModal();
        await loadHolidays();
    } catch (error) {
        console.error('Failed to save:', error);
        if (!error.alreadyShown) await showAlert(t('ui_holidays.save_error'));
    }
}

/** Hint when leave days of existing absences were recounted */
function recalculatedHint(response) {
    const count = response?.recalculated || 0;
    return count > 0 ? `\n\n${t('ui_holidays.recalculated', { count })}` : '';
}

async function editHoliday(id) {
    try {
        const holiday = await api.get(`public-holidays/${id}`);
        openHolidayModal(holiday);
    } catch (error) {
        console.error('Failed to load the public holiday:', error);
        if (!error.alreadyShown) await showAlert(t('ui_holidays.load_one_error'));
    }
}

async function deleteHoliday(id) {
    const confirmed = await showConfirm(t('ui_holidays.delete_confirm'));
    if (!confirmed) return;
    
    try {
        const response = await api.delete(`public-holidays/${id}`);
        const hint = recalculatedHint(response);
        if (hint) await showAlert(hint.trim());
        await loadHolidays();
    } catch (error) {
        console.error('Failed to delete:', error);
        if (!error.alreadyShown) await showAlert(t('ui_holidays.delete_error'));
    }
}

function openImportModal() {
    const modal = document.getElementById('modal-feiertage-import');
    if (!modal) {
        console.error('Import dialog not found');
        return;
    }
    
    // Previous year to three years ahead, current year preselected
    const yearSelect = document.getElementById('import-jahr');
    const currentYear = new Date().getFullYear();
    yearSelect.replaceChildren(...[-1, 0, 1, 2, 3].map((offset) => Object.assign(document.createElement('option'), { value: String(currentYear + offset), textContent: String(currentYear + offset) })));
    yearSelect.value = String(currentYear);
    document.getElementById('import-bundesland').value = '';
    discardImportPreview();
    
    modal.classList.add('active');
}

/** After a changed selection (year, state) a preview shown no longer applies */
function discardImportPreview() {
    importPreview = null;
    document.getElementById('import-preview-container').hidden = true;
    document.getElementById('import-preview-list').innerHTML = '';
    document.getElementById('btn-import-execute').hidden = true;
}

function closeImportModal() {
    const modal = document.getElementById('modal-feiertage-import');
    if (modal) {
        modal.classList.remove('active');
    }
}

/**
 * Loads the preview of the holidays to import
 */
async function loadImportPreview() {
    const year = document.getElementById('import-jahr').value;
    const state = document.getElementById('import-bundesland').value || null;
    
    const previewContainer = document.getElementById('import-preview-container');
    const previewList = document.getElementById('import-preview-list');
    const executeBtn = document.getElementById('btn-import-execute');
    discardImportPreview();
    
    previewList.innerHTML = `<p class="feiertag-import-status">${tHtml('ui_holidays.preview_loading')}</p>`;
    previewContainer.hidden = false;
    
    try {
        const result = await api.post('public-holidays/import-preview', { 
            year: parseInt(year), 
            state 
        });
        // Selection changed meanwhile: do not show this preview any more
        if (document.getElementById('import-jahr').value !== year
            || (document.getElementById('import-bundesland').value || null) !== state) return;
        
        if (!result.holidays || result.holidays.length === 0) {
            previewList.innerHTML = `<p class="feiertag-import-status">${tHtml('ui_holidays.none_found')}</p>`;
            executeBtn.hidden = true;
            return;
        }
        
        // A holiday with a note from the API applies only in part (some
        // municipalities, only schools): shown with the note, not preselected.
        previewList.innerHTML = result.holidays.map(f => `
            <div class="feiertag-import-eintrag">
                <input type="checkbox" class="import-checkbox" data-date="${escapeAttr(f.date)}" data-name="${escapeAttr(f.name)}" ${f.already_exists ? 'disabled' : (f.note ? '' : 'checked')}>
                <span class="u-grow">
                    ${formatHolidayDate(f.date)} - <strong>${escapeHtml(f.name)}</strong>
                    ${f.already_exists ? `<span class="feiertag-import-vorhanden">${tHtml('ui_holidays.already_exists')}</span>` : ''}
                    ${f.note ? `<small class="holiday-import-note">${tHtml('ui_holidays.import_note', { note: f.note })}</small>` : ''}
                </span>
            </div>
        `).join('');
        
        const countInfo = document.getElementById('import-count-info');
        if (countInfo) {
            countInfo.textContent = t('ui_holidays.import_count', { new: result.count_new, existing: result.count_total - result.count_new });
        }
        
        importPreview = { year: result.year, state: result.state };
        executeBtn.hidden = !(result.count_new > 0);
        
    } catch (error) {
        console.error('Failed to load the preview:', error);
        previewList.innerHTML = `<p class="feiertag-import-status u-danger">${tHtml('ui_holidays.preview_error')}</p>`;
        executeBtn.hidden = true;
    }
}

async function executeImport() {
    if (!importPreview) {
        await showAlert(t('ui_holidays.preview_first'));
        return;
    }
    const { year, state } = importPreview;

    // Import only the holidays selected (checked) in the preview.
    const datesOnly = Array.from(document.querySelectorAll('.import-checkbox:checked'))
        .map(cb => cb.dataset.date);

    try {
        const result = await api.post('public-holidays/import', {
            year,
            state,
            dates_only: datesOnly
        });
        
        await showAlert(t('ui_holidays.imported', { imported: result.imported, skipped: result.skipped }) + recalculatedHint(result));
        closeImportModal();
        await loadHolidays();
        
    } catch (error) {
        console.error('Import failed:', error);
        if (!error.alreadyShown) await showAlert(t('ui_holidays.import_error'));
    }
}

/**
 * Loads the global holiday settings (state, work_on_holidays, holidays_reduce_target,
 * half_holiday_free_from)
 */
export async function loadWorkOnHolidaysConfig() {
    const checkbox = document.getElementById('config-feiertage-arbeit');
    const stateSelect = document.getElementById('config-bundesland');
    const targetCheckbox = document.getElementById('config-feiertage-soll-reduzieren');
    const halfDayInput = document.getElementById('config-halber-feiertag-ab');
    
    try {
        const config = await api.get('settings/shifts');
        
        // Settings arrive as text ('0'/'1')
        if (checkbox) {
            checkbox.checked = config.work_on_holidays !== '0';
        }

        if (stateSelect) {
            stateSelect.value = config.state || '';
            stateSelect.dataset.previousValue = stateSelect.value;
        }

        if (targetCheckbox) {
            targetCheckbox.checked = config.holidays_reduce_target === '1';
        }

        if (halfDayInput) {
            halfDayInput.value = config.half_holiday_free_from;
            halfDayInput.dataset.previousValue = halfDayInput.value;
        }
        
        // Update the cached values
        updateWorkOnHolidaysConfig(config.work_on_holidays !== '0');
        updateStateConfig(config.state || null);
        updateHalfHolidayFreeFrom(config.half_holiday_free_from);
    } catch (error) {
        console.error('Failed to load the holiday settings:', error);
        if (checkbox) checkbox.checked = true;
        if (stateSelect) stateSelect.value = '';
        if (targetCheckbox) targetCheckbox.checked = false;
    }
}

/**
 * Saves the global setting for work on public holidays
 */
async function saveWorkOnHolidaysConfig(event) {
    const checkbox = event.target;
    
    try {
        await api.put('settings/shifts', { work_on_holidays: checkbox.checked ? 1 : 0 });
        
        // Update the cached value in utils
        updateWorkOnHolidaysConfig(checkbox.checked);
    } catch (error) {
        console.error('Failed to save the holiday settings:', error);
        // Reset the checkbox on failure
        checkbox.checked = !checkbox.checked;
    }
}

/**
 * Saves the global setting for reducing target hours on public holidays
 */
async function saveHolidaysReduceTargetConfig(event) {
    const checkbox = event.target;
    
    try {
        await api.put('settings/shifts', { holidays_reduce_target: checkbox.checked ? 1 : 0 });
        
        // The planner's weekly target depends on this setting
        await loadWeekAbsences();
    } catch (error) {
        console.error('Failed to save the holiday target setting:', error);
        // Reset the checkbox on failure
        checkbox.checked = !checkbox.checked;
    }
}

/**
 * Saves the start of the free half of half public holidays; an empty or
 * rejected value restores the previous one
 */
async function saveHalfHolidayFreeFrom(event) {
    const input = event.target;
    const previousValue = input.dataset.previousValue || '12:00';
    if (!input.value) {
        input.value = previousValue;
        return;
    }
    try {
        await api.put('settings/shifts', { half_holiday_free_from: input.value });
        input.dataset.previousValue = input.value;
        updateHalfHolidayFreeFrom(input.value);
        await showAlert(t('ui_holidays.half_day_free_from_saved'));
    } catch (error) {
        console.error('Failed to save the time for half public holidays:', error);
        input.value = previousValue;
    }
}

/**
 * Saves the global state
 */
async function saveStateConfig(event) {
    const select = event.target;
    const previousValue = select.dataset.previousValue || '';
    
    try {
        const response = await api.put('settings/shifts', { state: select.value });
        
        // Update the cached value in utils (clear the cache, changed by the user)
        updateStateConfig(select.value || null, true);
        
        // Remember the new value as the previous one
        select.dataset.previousValue = select.value;
        
        // Reload the holiday table so the new state filter applies
        await loadHolidays();
        
        await showAlert(t('ui_holidays.state_saved') + recalculatedHint(response));
    } catch (error) {
        console.error('Failed to save the state:', error);
        // Reset on failure
        select.value = previousValue;
    }
}

export function initHolidayEventListeners() {
    // Fill the year select (IMPORTANT: before loading the data!)
    fillYearSelect(document.getElementById('filter-feiertage-jahr'), { selected: new Date().getFullYear() });
    
    // Global setting: work on public holidays
    const configCheckbox = document.getElementById('config-feiertage-arbeit');
    if (configCheckbox) {
        configCheckbox.addEventListener('change', saveWorkOnHolidaysConfig);
    }
    
    // Global setting: state
    const stateSelect = document.getElementById('config-bundesland');
    if (stateSelect) {
        stateSelect.dataset.previousValue = stateSelect.value;
        stateSelect.addEventListener('change', saveStateConfig);
    }
    
    // Global setting: start of the free half of half public holidays
    document.getElementById('config-halber-feiertag-ab')?.addEventListener('change', saveHalfHolidayFreeFrom);

    // Global setting: reduce target hours on public holidays
    const targetCheckbox = document.getElementById('config-feiertage-soll-reduzieren');
    if (targetCheckbox) {
        targetCheckbox.addEventListener('change', saveHolidaysReduceTargetConfig);
    }
    
    const btnAdd = document.getElementById('btn-feiertag-add');
    if (btnAdd) {
        btnAdd.addEventListener('click', () => openHolidayModal());
    }
    
    const btnImport = document.getElementById('btn-feiertage-import');
    if (btnImport) {
        btnImport.addEventListener('click', openImportModal);
    }
    
    // Filters: apply on change
    const filterYear = document.getElementById('filter-feiertage-jahr');
    if (filterYear) {
        filterYear.addEventListener('change', loadHolidays);
    }
    
    const filterState = document.getElementById('filter-feiertage-bundesland');
    if (filterState) {
        filterState.addEventListener('change', loadHolidays);
    }
    
    // Reset to the current year and all states
    const btnReset = document.getElementById('btn-feiertage-reset');
    if (btnReset) {
        btnReset.addEventListener('click', () => {
            if (filterYear) filterYear.value = new Date().getFullYear().toString();
            if (filterState) filterState.value = '';
            loadHolidays();
        });
    }
    
    const form = document.getElementById('form-feiertag');
    if (form) {
        form.addEventListener('submit', saveHoliday);
    }
    
    const closeBtn = document.getElementById('close-feiertag-modal');
    if (closeBtn) {
        closeBtn.addEventListener('click', closeHolidayModal);
    }
    
    const cancelBtn = document.getElementById('cancel-feiertag');
    if (cancelBtn) {
        cancelBtn.addEventListener('click', closeHolidayModal);
    }
    
    // Import dialog
    const closeImportBtn = document.getElementById('close-import-modal');
    if (closeImportBtn) {
        closeImportBtn.addEventListener('click', closeImportModal);
    }
    
    const cancelImportBtn = document.getElementById('cancel-import');
    if (cancelImportBtn) {
        cancelImportBtn.addEventListener('click', closeImportModal);
    }
    
    document.getElementById('import-jahr')?.addEventListener('change', discardImportPreview);
    document.getElementById('import-bundesland')?.addEventListener('change', discardImportPreview);

    const previewBtn = document.getElementById('btn-import-preview');
    if (previewBtn) {
        previewBtn.addEventListener('click', loadImportPreview);
    }
    
    const executeBtn = document.getElementById('btn-import-execute');
    if (executeBtn) {
        executeBtn.addEventListener('click', executeImport);
    }
    
    // Buttons in the holiday table
    document.getElementById('feiertage-tbody')?.addEventListener('click', (e) => {
        const button = e.target.closest('[data-action]');
        if (!button) return;
        if (button.dataset.action === 'feiertag-bearbeiten') editHoliday(button.dataset.id);
        if (button.dataset.action === 'feiertag-loeschen') deleteHoliday(button.dataset.id);
    });
}
