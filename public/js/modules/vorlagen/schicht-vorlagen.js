/**
 * Shift templates: recurring single shifts and the dialog that generates
 * shifts from them. Templates are created in the shift dialog (checkbox
 * "recurring") or here when generating with "save as template".
 */

import { api } from '../../core/api.js';
import { showAlert, showConfirm } from '../../ui/dialogs.js';
import { addWeeks, bindOnce, escapeAttr, escapeHtml, formatDate, getWeeksInYear, isoWeek, safeColor, WEEKDAYS_SHORT } from '../../core/utils.js';
import { data } from '../../core/data.js';
import { reloadWeek } from '../../core/laden.js';
import { fillQualificationSelect, selectedQualification, qualificationById } from '../qualifikationen/qualifikationen.js';
import { t, tHtml } from '../../core/i18n.js';
import { readableColor } from '../../core/branding.js';

let templates = [];
let selectedTemplateId = null;

export async function initShiftTemplates() {
    bindList();
    await loadTemplates();
    renderTemplates();
}

/**
 * The "generate shifts" button and the actions of the template list (bound once)
 */
function bindList() {
    const container = document.getElementById('schichtvorlagen-list');
    if (!bindOnce(container)) return;

    document.getElementById('btn-schichten-generieren')?.addEventListener('click', openManualGenerate);

    container.addEventListener('click', (e) => {
        const button = e.target.closest('button[data-action]');
        if (!button) return;
        const id = parseInt(button.dataset.id);
        if (button.dataset.action === 'weiter-generieren') generateMore(id);
        else if (button.dataset.action === 'umschalten') toggleTemplate(id);
        else if (button.dataset.action === 'loeschen') deleteTemplate(id);
    });
}

/**
 * Controls of the generate dialog (bound once)
 */
function bindGenerateDialog(modal) {
    if (!bindOnce(modal)) return;

    modal.addEventListener('click', (e) => {
        const button = e.target.closest('[data-action]');
        if (!button) return;
        switch (button.dataset.action) {
            case 'schliessen': closeGenerateModal(); break;
            case 'zeitraum': setQuickRange(button.dataset.zeitraum); break;
            case 'vorschau': updatePreview(); break;
            case 'generieren': executeGenerate(); break;
        }
    });

    document.getElementById('gen-vorlage-select')?.addEventListener('change', onTemplateSelect);

    // Update the preview on every change of period, weekdays and recurrence
    const fields = [
        ...['gen-von-kw', 'gen-von-jahr', 'gen-bis-kw', 'gen-bis-jahr', 'gen-intervall', 'gen-monatstag'].map(id => document.getElementById(id)),
        ...modal.querySelectorAll('.gen-wochentag, input[name="gen-wiederholung"]')
    ];
    fields.forEach(el => el?.addEventListener('change', updatePreview));
}

async function loadTemplates() {
    try {
        templates = (await api.get('/shift-templates')) || [];
    } catch (error) {
        console.error('Error loading shift templates:', error);
        templates = [];
    }
}

function renderTemplates() {
    const container = document.getElementById('schichtvorlagen-list');
    const emptyState = document.getElementById('schichtvorlagen-empty');

    if (!container) return;

    if (templates.length === 0) {
        container.hidden = true;
        if (emptyState) emptyState.hidden = false;
        return;
    }

    container.hidden = false;
    if (emptyState) emptyState.hidden = true;

    container.innerHTML = templates.map(v => `
        <div class="schichtvorlage-item ${v.active ? '' : 'inactive'}">
            <div class="schichtvorlage-status ${v.active ? 'active' : 'inactive'}"></div>

            <div class="schichtvorlage-info">
                <div class="schichtvorlage-name">${escapeHtml(v.name)}${v.is_night_shift ? ` <span class="badge badge-night" title="${tHtml('ui_templates.night_shift_hint')}">${tHtml('ui_templates.night_shift')}</span>` : ''}${v.qualification_id && qualificationById(v.qualification_id) ? ` <span class="badge" title="${tHtml('ui_templates.qualification_required')}">${escapeHtml(qualificationById(v.qualification_id).name)}</span>` : ''}</div>
                <div class="schichtvorlage-details">
                    <span data-style-color="${escapeAttr(readableColor(safeColor(v.area_color, '#94a3b8')))}">${escapeHtml(v.area_name || v.area_id)}</span>
                    <span>•</span>
                    <span>${escapeHtml(v.start_time)} - ${escapeHtml(v.end_time)}</span>
                    <span>•</span>
                    <span>${getRecurrenceText(v)}</span>
                    <span>•</span>
                    <span>${tHtml('ui_templates.valid_until', { date: formatDate(v.valid_until) || t('ui_templates.unlimited') })}</span>
                    ${v.last_generated_at ? `<span>•</span>
                    <span title="${tHtml('ui_templates.last_generated_at', { date: formatDate(v.last_generated_at.slice(0, 10)) })}">${tHtml('ui_templates.generated_until', { week: v.last_to_week, year: v.last_to_year })}</span>` : ''}
                </div>
            </div>

            <div class="schichtvorlage-actions">
                <button type="button" data-action="weiter-generieren" data-id="${escapeAttr(v.id)}" class="btn-primary btn-generate"
                        ${v.active ? '' : `disabled title="${tHtml('ui_templates.inactive_no_shifts')}"`}>
                    ${tHtml('ui_templates.generate_more')}
                </button>
                <button type="button" data-action="umschalten" data-id="${escapeAttr(v.id)}">
                    ${v.active ? tHtml('ui_templates.deactivate') : tHtml('ui_templates.activate')}
                </button>
                <button type="button" data-action="loeschen" data-id="${escapeAttr(v.id)}" class="action-delete">
                    ${tHtml('ui_templates.delete')}
                </button>
            </div>
        </div>
    `).join('');
}

/**
 * Opens the generate dialog without a template (manual generation)
 */
function openManualGenerate() {
    selectedTemplateId = null;

    const modal = document.getElementById('modal-weiter-generieren');
    if (!modal) {
        console.error('Generate dialog not found');
        return;
    }
    bindGenerateDialog(modal);

    document.getElementById('gen-modal-title').textContent = t('ui_templates.generate_shifts');

    // Template selection instead of the template info
    document.getElementById('gen-vorlage-auswahl').hidden = false;
    document.getElementById('gen-vorlage-info').hidden = true;

    // "Save as template" only in manual mode
    const saveTemplateOption = document.getElementById('gen-save-vorlage-option');
    if (saveTemplateOption) {
        saveTemplateOption.hidden = false;
        document.getElementById('gen-save-as-vorlage').checked = false;
    }

    fillTemplateDropdown();
    fillAreaDropdown();
    resetForm();

    setQuickRange('naechste-12');

    modal.classList.add('active');
    updatePreview();
}

/**
 * Opens the generate dialog for an existing template
 */
function generateMore(id) {
    const template = templates.find(v => v.id === id);
    if (!template) return;

    selectedTemplateId = id;

    const modal = document.getElementById('modal-weiter-generieren');
    if (!modal) {
        console.error('Generate dialog not found');
        return;
    }
    bindGenerateDialog(modal);

    document.getElementById('gen-modal-title').textContent = t('ui_templates.generate_more_title');

    // Template info instead of the template selection
    document.getElementById('gen-vorlage-auswahl').hidden = true;
    document.getElementById('gen-vorlage-info').hidden = false;

    // "Save as template" is hidden: the template already exists
    const saveTemplateOption = document.getElementById('gen-save-vorlage-option');
    if (saveTemplateOption) {
        saveTemplateOption.hidden = true;
    }

    document.getElementById('gen-vorlage-name').textContent = template.name;
    document.getElementById('gen-vorlage-details').textContent =
        `${template.area_name || template.area_id} • ${template.start_time} - ${template.end_time} • ${getRecurrenceText(template)}`;

    fillAreaDropdown();
    fillFormFromTemplate(template);

    setQuickRange('naechste-12');

    modal.classList.add('active');
    updatePreview();
}

/**
 * A template was chosen in the dropdown
 */
function onTemplateSelect() {
    const select = document.getElementById('gen-vorlage-select');
    const id = parseInt(select.value);

    // "Save as template" only without a chosen template (otherwise it exists already)
    const saveOption = document.getElementById('gen-save-vorlage-option');
    if (saveOption) saveOption.hidden = Boolean(id);
    document.getElementById('gen-save-as-vorlage').checked = false;

    if (!id) {
        // Without a template: manual generation
        selectedTemplateId = null;
        resetForm();
        return;
    }

    const template = templates.find(v => v.id === id);
    if (template) {
        selectedTemplateId = id;
        fillFormFromTemplate(template);
        updatePreview();
    }
}

function fillTemplateDropdown() {
    const select = document.getElementById('gen-vorlage-select');
    if (!select) return;

    // Deactivated templates do not create shifts
    select.innerHTML = `<option value="">${tHtml('ui_templates.choose_template_optional')}</option>` +
        templates.filter(v => v.active).map(v => `
            <option value="${escapeAttr(v.id)}">${escapeHtml(v.name)} (${escapeHtml(v.area_name || v.area_id)})</option>
        `).join('');
}

function fillAreaDropdown() {
    const select = document.getElementById('gen-bereich');
    if (!select) return;

    const areas = data.areas || [];

    select.innerHTML = areas.map(b => `
        <option value="${escapeAttr(b.id)}">${escapeHtml(b.name)}</option>
    `).join('');
}

function fillFormFromTemplate(template) {
    const areaSelect = document.getElementById('gen-bereich');
    if (areaSelect) {
        areaSelect.value = template.area_id;
    }

    document.getElementById('gen-name').value = template.name || '';

    document.getElementById('gen-von-zeit').value = template.start_time || '';
    document.getElementById('gen-bis-zeit').value = template.end_time || '';
    fillQualificationSelect(document.getElementById('gen-qualifikation'), template.qualification_id);

    resetWeekdays();
    if (template.weekdays) {
        template.weekdays.split(',').forEach(day => {
            const checkbox = document.getElementById(`gen-tag-${day}`);
            if (checkbox) checkbox.checked = true;
        });
    }

    const recurrence = template.recurrence || 'weekly';
    const interval = template.recurrence_interval || 1;

    const weeklyRadio = document.querySelector('input[name="gen-wiederholung"][value="weekly"]');
    const everyXWeeksRadio = document.querySelector('input[name="gen-wiederholung"][value="every_x_weeks"]');
    const intervalSelect = document.getElementById('gen-intervall');

    if (recurrence === 'every_x_weeks' && everyXWeeksRadio) {
        everyXWeeksRadio.checked = true;
        if (intervalSelect) intervalSelect.value = String(interval);
    } else if (recurrence === 'monthly') {
        document.querySelector('input[name="gen-wiederholung"][value="monthly"]').checked = true;
        document.getElementById('gen-monatstag').value = template.day_of_month || 1;
    } else if (weeklyRadio) {
        weeklyRadio.checked = true;
    }
}

function resetForm() {
    document.getElementById('gen-vorlage-select').value = '';
    document.getElementById('gen-bereich').selectedIndex = 0;
    document.getElementById('gen-name').value = '';
    document.getElementById('gen-von-zeit').value = '08:00';
    document.getElementById('gen-bis-zeit').value = '16:00';
    fillQualificationSelect(document.getElementById('gen-qualifikation'));
    resetWeekdays();
    // Monday to Friday by default
    for (let i = 1; i <= 5; i++) {
        const cb = document.getElementById(`gen-tag-${i}`);
        if (cb) cb.checked = true;
    }
    const weeklyRadio = document.querySelector('input[name="gen-wiederholung"][value="weekly"]');
    if (weeklyRadio) weeklyRadio.checked = true;
    const intervalSelect = document.getElementById('gen-intervall');
    if (intervalSelect) intervalSelect.value = '2';
}

function resetWeekdays() {
    for (let i = 1; i <= 7; i++) {
        const cb = document.getElementById(`gen-tag-${i}`);
        if (cb) cb.checked = false;
    }
}

function closeGenerateModal() {
    const modal = document.getElementById('modal-weiter-generieren');
    if (modal) {
        modal.classList.remove('active');
    }
    selectedTemplateId = null;
}

/**
 * Period starting with the week after today (not after the week shown in
 * the planner): next 12 weeks, rest of the year or next year
 */
function setQuickRange(kind) {
    const today = isoWeek(new Date());
    const nextWeek = addWeeks(today.year, today.week, 1);
    const lastWeekOf = (year) => ({ year, week: getWeeksInYear(year) });

    let from, to;
    switch (kind) {
        case 'rest-jahr':
            // If the current week is the last of the year: the whole next year
            from = nextWeek;
            to = lastWeekOf(from.year);
            break;
        case 'naechstes-jahr':
            from = { year: today.year + 1, week: 1 };
            to = lastWeekOf(today.year + 1);
            break;
        case 'naechste-12':
        default:
            from = nextWeek;
            to = addWeeks(today.year, today.week, 12);
            break;
    }

    document.getElementById('gen-von-kw').value = from.week;
    document.getElementById('gen-von-jahr').value = from.year;
    document.getElementById('gen-bis-kw').value = to.week;
    document.getElementById('gen-bis-jahr').value = to.year;

    updatePreview();
}

function updatePreview() {
    const fromWeek = parseInt(document.getElementById('gen-von-kw').value) || 1;
    const fromYear = parseInt(document.getElementById('gen-von-jahr').value) || new Date().getFullYear();
    const toWeek = parseInt(document.getElementById('gen-bis-kw').value) || 52;
    const toYear = parseInt(document.getElementById('gen-bis-jahr').value) || fromYear;

    const recurrenceRadio = document.querySelector('input[name="gen-wiederholung"]:checked');
    const recurrence = recurrenceRadio ? recurrenceRadio.value : 'weekly';
    const interval = recurrence === 'every_x_weeks'
        ? parseInt(document.getElementById('gen-intervall').value) || 2
        : 1;

    // Number of weeks, across year boundaries with 52 or 53 weeks per year
    let totalWeeks = 0;
    if (toYear === fromYear) {
        totalWeeks = toWeek - fromWeek + 1;
    } else {
        totalWeeks = (getWeeksInYear(fromYear) - fromWeek + 1) + toWeek;
        for (let year = fromYear + 1; year < toYear; year++) {
            totalWeeks += getWeeksInYear(year);
        }
    }

    if (totalWeeks < 0) totalWeeks = 0;

    // "Every X weeks" generates only every X-th week
    const effectiveWeeks = Math.ceil(totalWeeks / interval);

    let weekdayCount = 0;
    for (let i = 1; i <= 7; i++) {
        const cb = document.getElementById(`gen-tag-${i}`);
        if (cb && cb.checked) weekdayCount++;
    }

    // Monthly: about one occurrence per month in the period
    const monthly = recurrence === 'monthly';
    const shiftCount = monthly ? Math.max(1, Math.round(totalWeeks / 4.35)) : effectiveWeeks * weekdayCount;

    const previewText = document.getElementById('gen-vorschau-text');
    const countHtml = tHtml('ui_templates.generate_preview_count').replace('{count}', `<strong>~${shiftCount}</strong>`);
    const range = { from_week: fromWeek, from_year: fromYear, to_week: toWeek, to_year: toYear };
    if (previewText && monthly) {
        previewText.innerHTML = `
            ${countHtml}
            <br>
            <span class="gen-preview-range">${tHtml('ui_templates.generate_range_monthly', { ...range, day: parseInt(document.getElementById('gen-monatstag').value) || '?' })}</span>
        `;
    } else if (previewText) {
        const scope = { ...range, weeks: effectiveWeeks, total: totalWeeks, days: weekdayCount };
        previewText.innerHTML = `
            ${countHtml}
            <br>
            <span class="gen-preview-range">
                ${recurrence === 'every_x_weeks'
                    ? tHtml('ui_templates.generate_range_every_x', { ...scope, interval })
                    : tHtml('ui_templates.generate_range_weekly', scope)}
            </span>
        `;
    }
}

async function executeGenerate() {
    const areaId = document.getElementById('gen-bereich').value;
    const name = document.getElementById('gen-name').value.trim();
    const startTime = document.getElementById('gen-von-zeit').value;
    const endTime = document.getElementById('gen-bis-zeit').value;
    const fromWeek = parseInt(document.getElementById('gen-von-kw').value);
    const fromYear = parseInt(document.getElementById('gen-von-jahr').value);
    const toWeek = parseInt(document.getElementById('gen-bis-kw').value);
    const toYear = parseInt(document.getElementById('gen-bis-jahr').value);
    const skipExisting = document.getElementById('gen-skip-existing').checked;
    const saveAsTemplate = document.getElementById('gen-save-as-vorlage')?.checked || false;

    const recurrenceRadio = document.querySelector('input[name="gen-wiederholung"]:checked');
    const recurrence = recurrenceRadio ? recurrenceRadio.value : 'weekly';
    const interval = recurrence === 'every_x_weeks'
        ? parseInt(document.getElementById('gen-intervall').value) || 2
        : 1;
    const monthly = recurrence === 'monthly';
    const dayOfMonth = parseInt(document.getElementById('gen-monatstag').value) || 0;

    const weekdays = [];
    for (let i = 1; i <= 7; i++) {
        const cb = document.getElementById(`gen-tag-${i}`);
        if (cb && cb.checked) weekdays.push(i);
    }

    if (!areaId) {
        showAlert(t('ui_templates.choose_area'));
        return;
    }
    if (!startTime || !endTime) {
        showAlert(t('ui_templates.enter_times'));
        return;
    }
    if (!monthly && weekdays.length === 0) {
        showAlert(t('ui_templates.choose_weekday'));
        return;
    }
    if (monthly && (dayOfMonth < 1 || dayOfMonth > 31)) {
        showAlert(t('ui_templates.enter_day_of_month'));
        return;
    }
    if (!fromWeek || !fromYear || !toWeek || !toYear) {
        showAlert(t('ui_templates.fill_period'));
        return;
    }
    if (fromYear > toYear || (fromYear === toYear && fromWeek > toWeek)) {
        showAlert(t('ui_templates.start_before_end'));
        return;
    }

    // Saving as a template needs a name
    if (saveAsTemplate && !name) {
        showAlert(t('ui_templates.name_for_template'));
        return;
    }

    try {
        let response;

        if (selectedTemplateId) {
            // Existing template, possibly with values changed in the dialog
            response = await api.post('/shift-templates/generate', {
                template_ids: [selectedTemplateId],
                from_week: fromWeek,
                from_year: fromYear,
                to_week: toWeek,
                to_year: toYear,
                skip_existing: skipExisting,
                override_name: name,
                override_area_id: areaId,
                override_start_time: startTime,
                override_end_time: endTime,
                override_weekdays: weekdays.join(','),
                override_recurrence: recurrence,
                override_recurrence_interval: interval,
                override_day_of_month: monthly ? dayOfMonth : '',
                override_qualification_id: selectedQualification(document.getElementById('gen-qualifikation'))
            });
        } else {
            response = await api.post('/shift-templates/generate-manual', {
                area_id: areaId,
                // Without a name the server uses the name from the language file
                name,
                start_time: startTime,
                end_time: endTime,
                weekdays: weekdays.join(','),
                recurrence,
                recurrence_interval: interval,
                day_of_month: monthly ? dayOfMonth : null,
                from_week: fromWeek,
                from_year: fromYear,
                to_week: toWeek,
                to_year: toYear,
                skip_existing: skipExisting,
                save_as_template: saveAsTemplate,
                qualification_id: selectedQualification(document.getElementById('gen-qualifikation'))
            });
        }

        const count = response.generated_count || 0;
        const skipped = response.skipped_count || 0;
        const templateCreated = response.template_created || false;

        // Without new shifts the server explains why
        let message = count === 0 && skipped === 0
            ? (response.message || t('ui_templates.nothing_generated'))
            : t('ui_templates.generated', { count });
        if (skipped > 0) {
            message += ` ${t('ui_templates.skipped', { count: skipped })}`;
        }
        if (templateCreated) {
            message += `\n${t('ui_templates.saved_as_template')}`;
        }
        if (response.valid_until_extended_to) {
            message += `\n${t('ui_templates.valid_until_extended', { date: response.valid_until_extended_to.split('-').reverse().join('.') })}`;
        }

        showAlert(message);
        closeGenerateModal();

        // Reload the templates and the planner's week (it may have new shifts)
        await loadTemplates();
        renderTemplates();
        await reloadWeek();
    } catch (error) {
        console.error('Error generating:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.error_generating_shifts'));
    }
}

/**
 * Switches a template active or inactive
 */
async function toggleTemplate(id) {
    try {
        const response = await api.post(`/shift-templates/${id}/toggle`, {});
        showAlert(response.message || t('ui_templates.status_changed'));
        await loadTemplates();
        renderTemplates();
    } catch (error) {
        console.error('Error toggling:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.error_toggling'));
    }
}

async function deleteTemplate(id) {
    const template = templates.find(v => v.id === id);
    if (!template) return;

    const confirmed = await showConfirm(
        t('ui_templates.confirm_delete_shift_template', { name: template.name })
    );

    if (!confirmed) return;

    try {
        await api.delete(`/shift-templates/${id}`);
        showAlert(t('ui_templates.shift_template_deleted'));
        await loadTemplates();
        renderTemplates();
    } catch (error) {
        console.error('Error deleting:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.error_deleting'));
    }
}

/**
 * Text describing the recurrence
 */
function getRecurrenceText(v) {
    const dayNames = () => v.weekdays.split(',').map(n => {
        const idx = parseInt(n) - 1;
        return idx >= 0 && idx < 7 ? WEEKDAYS_SHORT[idx] : '';
    }).filter(day => day).join(', ');

    if (v.recurrence === 'weekly') {
        if (!v.weekdays) return t('ui_templates.weekly');
        return t('ui_templates.weekly_on', { days: dayNames() });
    } else if (v.recurrence === 'every_x_weeks') {
        const interval = v.recurrence_interval || 2;
        if (!v.weekdays) return t('ui_templates.every_x_weeks', { interval });
        return t('ui_templates.every_x_weeks_on', { interval, days: dayNames() });
    } else if (v.recurrence === 'monthly') {
        return t('ui_templates.monthly_on_day', { day: v.day_of_month || '?' });
    }
    return v.recurrence || '-';
}
