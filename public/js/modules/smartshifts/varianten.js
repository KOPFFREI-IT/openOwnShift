/**
 * Planner: time variants
 *
 * Picker for another time variant of a shift (presets like "1 hour later"
 * or own times). The variant forms a shift group with the shift.
 */

import { api } from '../../core/api.js';
import { durationMinutes, escapeHtml, minutesToTime, timeToMinutes } from '../../core/utils.js';
import { showAlert } from '../../ui/dialogs.js';
import { renderSmartShifts } from './rendering.js';
import { loadWeekShifts } from '../../core/laden.js';
import { t, tHtml } from '../../core/i18n.js';


/**
 * Moves a time by `offsetMinutes`, across midnight
 * (23:30 + 60 min. gives 00:30; shifts across midnight are allowed)
 */
function shiftTime(timeStr, offsetMinutes) {
    return minutesToTime(timeToMinutes(timeStr) + offsetMinutes);
}

function formatHoursShort(from, to) {
    const diff = durationMinutes(from, to) / 60;
    return diff > 0 ? t('ui_planning.hours_value', { hours: diff.toFixed(diff % 1 === 0 ? 0 : 1) }) : '';
}

function presetGroups(from, to) {
    return [
        {
            title: t('ui_planning.var_group_move'),
            presets: [
                { label: t('ui_planning.var_30_earlier'), from: shiftTime(from, -30), to: shiftTime(to, -30) },
                { label: t('ui_planning.var_30_later'), from: shiftTime(from, 30), to: shiftTime(to, 30) },
                { label: t('ui_planning.var_60_earlier'), from: shiftTime(from, -60), to: shiftTime(to, -60) },
                { label: t('ui_planning.var_60_later'), from: shiftTime(from, 60), to: shiftTime(to, 60) },
            ]
        },
        {
            title: t('ui_planning.var_group_extend_both'),
            presets: [
                { label: t('ui_planning.var_extend_15'), from: shiftTime(from, -15), to: shiftTime(to, 15) },
                { label: t('ui_planning.var_extend_30'), from: shiftTime(from, -30), to: shiftTime(to, 30) },
                { label: t('ui_planning.var_extend_45'), from: shiftTime(from, -45), to: shiftTime(to, 45) },
            ]
        },
        {
            title: t('ui_planning.var_group_extend_one'),
            presets: [
                { label: t('ui_planning.var_start_30_earlier'), from: shiftTime(from, -30), to },
                { label: t('ui_planning.var_end_30_later'), from, to: shiftTime(to, 30) },
                { label: t('ui_planning.var_start_60_earlier'), from: shiftTime(from, -60), to },
                { label: t('ui_planning.var_end_60_later'), from, to: shiftTime(to, 60) },
            ]
        },
        {
            title: t('ui_planning.var_group_shorten'),
            presets: [
                { label: t('ui_planning.var_start_30_later'), from: shiftTime(from, 30), to },
                { label: t('ui_planning.var_end_30_earlier'), from, to: shiftTime(to, -30) },
            ]
        },
        {
            title: t('ui_planning.var_group_more'),
            presets: [
                { label: t('ui_planning.var_half_day'), from, to: shiftTime(from, Math.round(durationMinutes(from, to) / 2)) },
            ]
        }
    ];
}

function presetsHtml(groups) {
    let index = 0;
    return groups.map(group => {
        const buttons = group.presets.map(p => `
            <button type="button" class="variante-preset-btn" data-index="${index++}">
                <span>${escapeHtml(p.label)}</span>
                <span class="variante-zeit">${tHtml('ui_planning.var_times_value', { from: p.from, to: p.to, hours: formatHoursShort(p.from, p.to) })}</span>
            </button>
        `).join('');
        return `
            <div class="u-mb-4">
                <div class="variante-gruppe-titel">${escapeHtml(group.title)}</div>
                <div class="variante-liste">${buttons}</div>
            </div>
        `;
    }).join('');
}

// The dialog is created on first opening; the current request is kept here
let current = { parentShift: null, presets: [] };

function close() {
    const modal = document.getElementById('modal-variante-picker');
    modal?.classList.remove('active');
}

function getDialog() {
    let modal = document.getElementById('modal-variante-picker');
    if (modal) return modal;

    modal = document.createElement('div');
    modal.id = 'modal-variante-picker';
    modal.className = 'modal';
    document.body.appendChild(modal);

    modal.addEventListener('click', async (e) => {
        if (e.target === modal || e.target.closest('[data-action="schliessen"]')) {
            close();
            return;
        }
        const presetButton = e.target.closest('.variante-preset-btn');
        if (presetButton) {
            const preset = current.presets[parseInt(presetButton.dataset.index, 10)];
            close();
            await createVariant(current.parentShift, preset.from, preset.to);
            return;
        }
        if (e.target.closest('#variante-custom-btn')) {
            const customFrom = modal.querySelector('#variante-custom-von').value;
            const customTo = modal.querySelector('#variante-custom-bis').value;
            if (!customFrom || !customTo) {
                await showAlert(t('ui_planning.var_times_required'));
                return;
            }
            close();
            await createVariant(current.parentShift, customFrom, customTo);
        }
    });

    // The presets are highlighted on hover (CSS). Escape closes via the shared
    // helper (ui/modale.js), which serves an open question first

    return modal;
}

/**
 * Opens the picker for a time variant of `parentShift`
 */
export function showVariantModal(parentShift) {
    const from = parentShift.start_time?.substring(0, 5) || '08:00';
    const to = parentShift.end_time?.substring(0, 5) || '16:00';
    const groups = presetGroups(from, to);
    current = { parentShift, presets: groups.flatMap(g => g.presets) };

    const modal = getDialog();
    modal.innerHTML = `
        <div class="modal-content">
            <div class="planung-dialog-kopf">
                <h3>${tHtml('ui_planning.var_title')}</h3>
                <button type="button" data-action="schliessen" class="planung-dialog-schliessen" data-dialog-close aria-label="${tHtml('ui_app.close')}">&times;</button>
            </div>
            <p class="variante-basis">
                ${tHtml('ui_planning.var_base')} <strong>${escapeHtml(parentShift.name)}</strong> ${from}–${to}
            </p>
            <div class="variante-gruppen">
                ${presetsHtml(groups)}
            </div>
            <hr class="planung-trenner">
            <p class="variante-eigene-titel">${tHtml('ui_planning.var_custom')}</p>
            <div class="variante-eigene">
                <div class="form-group planung-feld u-grow">
                    <label for="variante-custom-von">${tHtml('ui_planning.from')}</label>
                    <input type="time" id="variante-custom-von" value="${from}">
                </div>
                <div class="form-group planung-feld u-grow">
                    <label for="variante-custom-bis">${tHtml('ui_planning.to')}</label>
                    <input type="time" id="variante-custom-bis" value="${to}">
                </div>
                <button type="button" id="variante-custom-btn" class="btn-primary">${tHtml('ui_planning.var_create')}</button>
            </div>
            <div class="modal-actions u-mt-16">
                <button type="button" class="btn-secondary" data-action="schliessen">${tHtml('ui_planning.cancel')}</button>
            </div>
        </div>
    `;
    modal.classList.add('active');
}

async function createVariant(parentShift, startTime, endTime) {
    try {
        await api.post('shifts/variant', {
            parent_shift_id: parentShift.id,
            name: parentShift.name,
            start_time: startTime,
            end_time: endTime,
            hours: durationMinutes(startTime, endTime) / 60,
            required_staff: 1,
            needs_lead: 0
        });

        await loadWeekShifts();
        await renderSmartShifts();
    } catch (error) {
        console.error('Failed to add the variant:', error);
        if (!error.alreadyShown) await showAlert(t('ui_planning.var_add_error'));
    }
}
