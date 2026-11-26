/**
 * Dialog: apply a week template to a chosen calendar week (templates tab;
 * the planner's dropdown applies to the displayed week directly)
 */

import { api } from '../../../core/api.js';
import { showAlert } from '../../../ui/dialogs.js';
import { currentWeek } from '../../../core/data.js';
import { reloadWeek } from '../../../core/laden.js';
import { bindOnce, getWeeksInYear } from '../../../core/utils.js';
import { renderSmartShifts } from '../../smartshifts/rendering.js';
import { t, tHtml } from '../../../core/i18n.js';

let currentTemplateId = null;
let currentTemplate = null;

// Number of shifts per target week ("year-week") while the dialog is open
let shiftsPerWeek = new Map();
// Counter of hint requests: only the latest answer counts
let hintRequest = 0;

export async function openTemplateLoadModal(templateId) {
    const modal = document.getElementById('modal-template-laden');
    if (!modal) {
        console.error('Modal not found: modal-template-laden');
        return;
    }

    bindDialog(modal);
    currentTemplateId = templateId;
    shiftsPerWeek = new Map();

    await loadTemplateDetails(templateId);

    document.getElementById('load-target-kw').value = currentWeek.week;
    document.getElementById('load-target-jahr').value = currentWeek.year;
    document.getElementById('load-ueberschreiben').checked = false;

    updateHint();

    modal.classList.add('active');
}

function closeTemplateLoadModal() {
    const modal = document.getElementById('modal-template-laden');
    if (modal) {
        modal.classList.remove('active');
    }
    currentTemplateId = null;
    currentTemplate = null;
}

async function loadTemplateDetails(templateId) {
    try {
        currentTemplate = await api.get(`/week-templates/${templateId}`);

        document.getElementById('load-template-name').textContent = currentTemplate.name;
        document.getElementById('load-template-count').textContent = currentTemplate.shifts?.length || 0;

        const totalHours = (currentTemplate.shifts || []).reduce((sum, s) => sum + (parseFloat(s.hours) || 0), 0);
        document.getElementById('load-template-hours').textContent = totalHours.toFixed(1) + 'h';
    } catch (error) {
        console.error('Error loading template details:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.error_loading_template_details'));
    }
}

/**
 * Close buttons, form and the live hint (bound once)
 */
function bindDialog(modal) {
    if (!bindOnce(modal)) return;

    modal.addEventListener('click', (e) => {
        if (e.target.closest('[data-action="schliessen"]')) closeTemplateLoadModal();
    });
    document.getElementById('form-template-laden')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        await handleSubmit();
    });

    document.getElementById('load-target-kw')?.addEventListener('input', updateHint);
    document.getElementById('load-target-jahr')?.addEventListener('input', updateHint);
    document.getElementById('load-ueberschreiben')?.addEventListener('change', updateHint);
}

/**
 * Target week from the form, null for invalid input (also week 53 in a
 * year with 52 weeks)
 */
function targetWeek() {
    const week = parseInt(document.getElementById('load-target-kw').value, 10);
    const year = parseInt(document.getElementById('load-target-jahr').value, 10);
    if (!week || !year || week < 1 || week > getWeeksInYear(year)) return null;
    return { week, year };
}

async function handleSubmit() {
    const target = targetWeek();
    const overwrite = document.getElementById('load-ueberschreiben').checked;

    if (!target) {
        const year = parseInt(document.getElementById('load-target-jahr').value, 10);
        showAlert(year
            ? t('ui_templates.invalid_week_with_year', { year, weeks: getWeeksInYear(year) })
            : t('ui_templates.invalid_week'));
        return;
    }
    const { week, year } = target;

    try {
        const response = await api.post(`/week-templates/${currentTemplateId}/apply`, {
            target_week: week,
            target_year: year,
            overwrite
        });

        showAlert(t('ui_templates.template_applied', { count: response.created_count, week, year }));
        closeTemplateLoadModal();

        // Reload and redraw shifts, assignments and leads
        await reloadWeek();

        await renderSmartShifts();
    } catch (error) {
        console.error('Error applying template:', error);
        if (!error.alreadyShown) showAlert(t('ui_templates.error_loading_template'));
    }
}

/**
 * Number of existing shifts in a week (from the server, once per dialog)
 */
async function shiftsInWeek(year, week) {
    const key = `${year}-${week}`;
    if (!shiftsPerWeek.has(key)) {
        const shifts = await api.get(`shifts/${year}/${week}`, { showErrors: false });
        shiftsPerWeek.set(key, Array.isArray(shifts) ? shifts.length : 0);
    }
    return shiftsPerWeek.get(key);
}

/**
 * Color of the hint: danger (overwrite), warning (add to existing shifts)
 * or success (empty week); textDanger also highlights the text when
 * existing shifts get deleted
 */
function setHintKind(hint, kind, textDanger = false) {
    hint.classList.remove('load-hint--danger', 'load-hint--warning', 'load-hint--success');
    hint.classList.add(`load-hint--${kind}`);
    hint.classList.toggle('load-hint--text-danger', textDanger);
}

/**
 * Updates the hint for the target week and the checkbox
 */
async function updateHint() {
    const checkbox = document.getElementById('load-ueberschreiben');
    const hint = document.getElementById('load-hint');
    const hintTitle = document.getElementById('load-hint-title');
    const hintText = document.getElementById('load-hint-text');

    if (!checkbox || !hint) return;

    const request = ++hintRequest;
    const target = targetWeek();
    if (!target) {
        hint.hidden = true;
        return;
    }

    let existingShifts;
    try {
        existingShifts = await shiftsInWeek(target.year, target.week);
    } catch (error) {
        console.error('Loading the target week failed:', error);
        existingShifts = null;
    }
    // Another target week was entered in the meantime
    if (request !== hintRequest) return;
    if (existingShifts === null) {
        hint.hidden = true;
        return;
    }

    hint.hidden = false;
    const overwrite = checkbox.checked;

    if (overwrite) {
        setHintKind(hint, 'danger', Boolean(existingShifts));
        hintTitle.innerHTML = tHtml('ui_templates.load_hint_overwrite_title');

        if (existingShifts) {
            hintText.innerHTML = tHtml('ui_templates.load_hint_overwrite_text')
                .replace('{shifts}', `<strong>${tHtml('ui_templates.shift_count', { count: existingShifts })}</strong>`)
                .replace('{deleted}', `<strong>${tHtml('ui_templates.load_deleted')}</strong>`);
        } else {
            hintText.innerHTML = tHtml('ui_templates.load_hint_empty');
        }
    } else if (existingShifts) {
        setHintKind(hint, 'warning');
        hintTitle.innerHTML = tHtml('ui_templates.load_hint_add_title');
        hintText.innerHTML = tHtml('ui_templates.load_hint_add_existing')
            .replace('{shifts}', `<strong>${tHtml('ui_templates.shift_count', { count: existingShifts })}</strong>`)
            .replace('{added}', `<strong>${tHtml('ui_templates.load_added')}</strong>`);
    } else {
        setHintKind(hint, 'success');
        hintTitle.innerHTML = tHtml('ui_templates.load_hint_load_title');
        hintText.innerHTML = tHtml('ui_templates.load_hint_empty');
    }
}
