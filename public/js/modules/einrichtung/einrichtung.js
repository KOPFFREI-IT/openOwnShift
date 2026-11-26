/**
 * Setup wizard: business name, areas and employees (with their own weekly
 * hours). Starts only on request from the "Erste Schritte" widget at the top
 * of the settings, and only once: after setup general.setup_completed
 * remembers it and the widget disappears.
 *
 * Nothing is created before the last step, and then only through the
 * existing API endpoints.
 */

import { api } from '../../core/api.js';
import { data } from '../../core/data.js';
import { escapeAttr, escapeHtml, generateId, showText } from '../../core/utils.js';
import { t, tHtml } from '../../core/i18n.js';

const LAST_STEP = 4;
const DEFAULT_HOURS = 20;
const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

let step = 1;
let built = false;
let setupDone = false;

const $ = (id) => document.getElementById(id);
const modal = () => $('modal-einrichtung');

/** "Erste Schritte" widget in the settings: only visible until setup has run */
export async function initSetupButton() {
    const button = $('einrichtung-starten');
    const box = button?.closest('.einrichtung-start');
    if (!button || !box) return;
    try {
        const branding = await api.get('settings/branding', { showErrors: false });
        box.hidden = !!branding.setup_completed;
    } catch {
        box.hidden = true;
    }
    button.addEventListener('click', openWizard);
}

function openWizard() {
    const dialog = modal();
    if (!dialog) return;
    build();
    fillDefaults();
    showStep(1);
    dialog.classList.add('active');
    $('einrichtung-name').focus();
}

function close() {
    modal().classList.remove('active');
    // Only a reload shows the new name, areas and employees everywhere
    if (setupDone) location.reload();
}

// ---- Building the dialog ----

function build() {
    if (built) return;
    built = true;

    modal().addEventListener('click', (e) => {
        if (e.target.closest('[data-action="schliessen"]')) close();
        const remove = e.target.closest('[data-action="zeile-entfernen"]');
        if (remove) remove.closest('.einrichtung-zeile').remove();
    });
    $('einrichtung-zurueck').addEventListener('click', () => showStep(step - 1));
    $('einrichtung-weiter').addEventListener('click', () => {
        const error = validateStep(step);
        if (error) return showText($('einrichtung-fehler'), error);
        showStep(step + 1);
    });
    $('einrichtung-anlegen').addEventListener('click', create);
    $('einrichtung-fertig').addEventListener('click', close);
    $('einrichtung-bereich-neu').addEventListener('click', () => addAreaRow('').querySelector('input').focus());
    $('einrichtung-mitarbeiter-neu').addEventListener('click', () => addEmployeeRow().querySelector('.em-name').focus());
}

function fillDefaults() {
    setupDone = false;
    $('einrichtung-fehler').hidden = true;
    $('einrichtung-ergebnis').hidden = true;
    $('einrichtung-zusammenfassung').hidden = false;
    $('einrichtung-name').value = '';
    const year = new Date().getFullYear();
    $('einrichtung-jahre').textContent = t('ui_settings.setup_years', { first: year, second: year + 1 });
    const rules = data.specialShiftConfig || {};
    $('einrichtung-bundesland').value = rules.state || '';
    const work = rules.work_on_holidays === '1' ? '1' : '0';
    modal().querySelector(`input[name="einrichtung-feiertage-arbeit"][value="${work}"]`).checked = true;
    $('einrichtung-bereiche').innerHTML = '';
    addAreaRow(existingAreas().length ? '' : 'Team');
    $('einrichtung-mitarbeiter').innerHTML = '';
    for (let i = 0; i < 3; i++) addEmployeeRow();
}

function addAreaRow(name) {
    const row = document.createElement('div');
    row.className = 'einrichtung-zeile';
    row.innerHTML = `
        <input type="text" class="eb-name" maxlength="100" placeholder="${tHtml('ui_settings.setup_area_name')}" aria-label="${tHtml('ui_settings.setup_area_name')}">
        <button type="button" class="btn-icon-delete" data-action="zeile-entfernen" title="${tHtml('ui_settings.setup_remove')}" aria-label="${tHtml('ui_settings.setup_remove_area')}">&times;</button>`;
    row.querySelector('input').value = name;
    $('einrichtung-bereiche').appendChild(row);
    return row;
}

function addEmployeeRow() {
    const row = document.createElement('div');
    row.className = 'einrichtung-zeile einrichtung-mitarbeiter';
    row.innerHTML = `
        <input type="text" class="em-name" maxlength="100" placeholder="${tHtml('ui_settings.setup_employee_name_placeholder')}" aria-label="${tHtml('ui_settings.setup_column_name')}">
        <input type="number" class="em-stunden" min="0" max="80" step="0.5" value="${DEFAULT_HOURS}" aria-label="${tHtml('ui_settings.setup_weekly_hours')}">
        <input type="email" class="em-email" placeholder="name@example.org" aria-label="${tHtml('ui_settings.setup_column_email')}">
        <select class="em-bereich" aria-label="${tHtml('ui_settings.setup_column_area')}"></select>
        <button type="button" class="btn-icon-delete" data-action="zeile-entfernen" title="${tHtml('ui_settings.setup_remove')}" aria-label="${tHtml('ui_settings.setup_remove_employee')}">&times;</button>`;
    $('einrichtung-mitarbeiter').appendChild(row);
    fillAreaSelect(row);
    return row;
}

/**
 * Area per employee: "Alle Bereiche" or a single one; hidden when there is
 * only one area. A choice already made is kept.
 */
function fillAreaSelect(row) {
    const select = row.querySelector('.em-bereich');
    const previous = select.value;
    const names = allAreaNames();
    select.innerHTML = `<option value="">${tHtml('ui_settings.setup_all_areas')}</option>`
        + names.map(name => `<option value="${escapeAttr(name)}">${escapeHtml(name)}</option>`).join('');
    select.value = names.includes(previous) ? previous : '';
    select.hidden = names.length < 2;
}

// ---- Reading the input ----

const existingAreas = () => data.areas || [];
const newAreas = () => [...new Set([...$('einrichtung-bereiche').querySelectorAll('.eb-name')]
    .map(i => i.value.trim()).filter(Boolean))]
    .filter(name => !existingAreas().some(a => a.name.toLowerCase() === name.toLowerCase()));
const allAreaNames = () => [...existingAreas().map(a => a.name), ...newAreas()];

function employees() {
    const singleArea = allAreaNames().length < 2;
    return [...$('einrichtung-mitarbeiter').querySelectorAll('.einrichtung-zeile')]
        .map(row => ({
            name: row.querySelector('.em-name').value.trim(),
            hours: row.querySelector('.em-stunden').value,
            email: row.querySelector('.em-email').value.trim(),
            areas: singleArea || !row.querySelector('.em-bereich').value
                ? allAreaNames()
                : [row.querySelector('.em-bereich').value]
        }))
        .filter(e => e.name);
}

const state = () => $('einrichtung-bundesland').value;
const workOnHolidays = () => modal().querySelector('input[name="einrichtung-feiertage-arbeit"]:checked')?.value || '0';
const stateName = () => $('einrichtung-bundesland').selectedOptions[0]?.textContent || '';

function validateStep(nr) {
    if (nr === 2 && allAreaNames().length === 0) return t('ui_settings.setup_error_no_area');
    if (nr === 3) {
        for (const e of employees()) {
            const hours = Number(e.hours);
            if (e.hours === '' || !(hours >= 0 && hours <= 80)) return t('ui_settings.setup_error_hours', { name: e.name });
            if (e.email && !EMAIL.test(e.email)) return t('ui_settings.setup_error_email', { name: e.name });
        }
    }
    return null;
}

// ---- Navigation ----

function showStep(nr) {
    step = Math.min(Math.max(nr, 1), LAST_STEP);
    $('einrichtung-fehler').hidden = true;
    modal().querySelectorAll('.einrichtung-seite').forEach(s => { s.hidden = Number(s.dataset.schritt) !== step; });
    modal().querySelectorAll('.einrichtung-schritte li').forEach(li => {
        const n = Number(li.dataset.schritt);
        li.classList.toggle('aktiv', n === step);
        li.classList.toggle('erledigt', n < step || setupDone);
    });
    $('einrichtung-zurueck').hidden = step === 1 || setupDone;
    $('einrichtung-weiter').hidden = step === LAST_STEP;
    $('einrichtung-anlegen').hidden = step !== LAST_STEP || setupDone;
    $('einrichtung-fertig').hidden = !setupDone;
    if (step === 3) {
        $('einrichtung-kopf-bereiche').hidden = allAreaNames().length < 2;
        $('einrichtung-mitarbeiter').querySelectorAll('.einrichtung-zeile').forEach(fillAreaSelect);
    }
    if (step === LAST_STEP && !setupDone) showSummary();
}

function showSummary() {
    const list = employees();
    $('einrichtung-zusammenfassung').innerHTML = `
        <dl class="einrichtung-liste">
            <dt>${tHtml('ui_settings.setup_summary_business')}</dt><dd>${escapeHtml($('einrichtung-name').value.trim() || t('ui_settings.setup_summary_name_kept'))}</dd>
            <dt>${tHtml('ui_settings.setup_summary_holidays')}</dt><dd>${state()
                ? `${escapeHtml(stateName())}${$('einrichtung-feiertage-import').checked ? tHtml('ui_settings.setup_summary_import', { years: $('einrichtung-jahre').textContent }) : ''}`
                : tHtml('ui_settings.setup_summary_no_state')}; ${workOnHolidays() === '1' ? tHtml('ui_settings.setup_summary_holidays_work') : tHtml('ui_settings.setup_summary_holidays_closed')}</dd>
            <dt>${tHtml('ui_settings.setup_summary_areas')}</dt><dd>${allAreaNames().map(escapeHtml).join(', ')}</dd>
            <dt>${tHtml('ui_settings.setup_summary_employees')}</dt><dd>${list.length
                ? list.map(e => tHtml('ui_settings.setup_summary_employee', { name: e.name, hours: e.hours })).join(', ')
                : tHtml('ui_settings.setup_summary_no_employees')}</dd>
        </dl>
        <p class="einrichtung-hinweis">${tHtml('ui_settings.setup_summary_hint')}</p>`;
}

// ---- Creating ----

async function create() {
    const button = $('einrichtung-anlegen');
    button.disabled = true;
    $('einrichtung-zurueck').disabled = true;
    $('einrichtung-fehler').hidden = true;
    const done = [];

    try {
        const name = $('einrichtung-name').value.trim();
        if (name) {
            await api.put('settings/branding', { app_name: name }, { showErrors: false });
            done.push(t('ui_settings.setup_done_name'));
        }

        await api.put('settings/shifts', {
            work_on_holidays: workOnHolidays(),
            ...(state() ? { state: state() } : {})
        }, { showErrors: false });
        done.push(workOnHolidays() === '1' ? t('ui_settings.setup_done_holidays_work') : t('ui_settings.setup_done_holidays_closed'));

        if (state() && $('einrichtung-feiertage-import').checked) {
            const year = new Date().getFullYear();
            let imported = 0;
            const failed = [];
            // Holidays with a note (only some municipalities, only schools) are
            // left out by the import; name them so they can be added by hand.
            const leftOut = new Set();
            for (const y of [year, year + 1]) {
                try {
                    const response = await api.post('public-holidays/import', { year: y, state: state() }, { showErrors: false });
                    imported += Number(response?.imported) || 0;
                    (response?.holidays || []).filter(h => h.status === 'needs_review').forEach(h => leftOut.add(h.name));
                } catch {
                    failed.push(y);
                }
            }
            done.push(failed.length
                ? t('ui_settings.setup_done_holidays_failed', {
                    years: failed.length === 2
                        ? t('ui_settings.setup_years', { first: failed[0], second: failed[1] })
                        : failed[0]
                })
                : t('ui_settings.setup_done_holidays_imported', { count: imported }));
            if (leftOut.size) {
                done.push(t('ui_settings.setup_done_holidays_left_out', { names: [...leftOut].join(', ') }));
            }
        }

        const ids = new Map(existingAreas().map(a => [a.name, a.id]));
        const created = newAreas();
        for (const area of created) {
            ids.set(area, (await api.post('areas', { name: area }, { showErrors: false })).id);
        }
        if (created.length) {
            done.push(created.length === 1
                ? t('ui_settings.setup_done_areas_one', { count: created.length })
                : t('ui_settings.setup_done_areas_other', { count: created.length }));
        }

        const list = employees();
        for (const e of list) {
            await api.post('employees', {
                id: generateId(), name: e.name, email: e.email || null, weekly_hours: Number(e.hours),
                area_ids: e.areas.map(a => ids.get(a)), active: 1,
                skip_user_creation: true, confirm_duplicate_name: true
            }, { showErrors: false });
        }
        if (list.length) done.push(t('ui_settings.setup_done_employees', { count: list.length }));

        await api.put('settings/branding', { setup_completed: 1 }, { showErrors: false });
        setupDone = true;
        const result = $('einrichtung-ergebnis');
        result.innerHTML = `<p><strong>${tHtml('ui_settings.setup_finished')}</strong></p><ul>${done.map(entry => `<li>${escapeHtml(entry)}</li>`).join('')}</ul>
            <p>${tHtml('ui_settings.setup_next_steps')}</p>`;
        result.hidden = false;
        $('einrichtung-zusammenfassung').hidden = true;
    } catch (error) {
        const sofar = done.length ? ` ${t('ui_settings.setup_already_done', { list: done.join(', ') })}` : '';
        showText($('einrichtung-fehler'), `${error.message || t('ui_settings.setup_failed')}${sofar}`);
    } finally {
        button.disabled = false;
        $('einrichtung-zurueck').disabled = false;
        showStep(LAST_STEP);
    }
}
