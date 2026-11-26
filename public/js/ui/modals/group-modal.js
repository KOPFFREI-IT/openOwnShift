/**
 * Dialog for shift groups (time variants)
 *
 * Edits all variants of a shift group at once. Uses the same modal pattern
 * as the rest of the app (class="modal", visible with "active").
 */

import { api } from '../../core/api.js';
import { data } from '../../core/data.js';
import { calculateShiftHours, escapeHtml, escapeAttr } from '../../core/utils.js';
import { showAlert, showConfirm } from '../dialogs.js';
import { renderSmartShifts } from '../../modules/smartshifts/rendering.js';
import { addVariantToGroup, addVariantToShift } from '../../modules/smartshifts/assignments.js';
import { updateShift } from '../../modules/smartshifts/helpers.js';
import { longHexColor } from '../../modules/smartshifts/farben.js';
import { reloadWeek } from '../../core/laden.js';
import { t, tHtml } from '../../core/i18n.js';

let activeGroup = null;

function ensureModalElement() {
    let modal = document.getElementById('modal-group-edit');
    if (modal) return modal;

    modal = document.createElement('div');
    modal.id = 'modal-group-edit';
    modal.className = 'modal';
    modal.addEventListener('click', (e) => {
        if (e.target === modal) closeGroupModal();
    });
    modal.innerHTML = '<div class="modal-content"></div>';
    document.body.appendChild(modal);
    return modal;
}

export function openGroupEditModal(group, date) {
    activeGroup = group;

    const modal = ensureModalElement();
    const content = modal.querySelector('.modal-content');
    content.innerHTML = renderGroupForm(group, date);
    modal.classList.add('active');

    // Escape closes via the × in the header (ui/modale.js), open questions take precedence
    setupGroupFormEvents(content);
}

function closeGroupModal() {
    const modal = document.getElementById('modal-group-edit');
    modal?.classList.remove('active');
    activeGroup = null;
}

/** Color of the area (default of a shift without its own color) */
function areaColor(areaId) {
    return longHexColor(data.areas.find(b => b.id === areaId)?.color) || '#3b82f6';
}

function renderGroupForm(group) {
    const parent = group[0];
    const groupName = parent.group_name || parent.name || '';
    const areas = data.areas || [];

    const areaOptions = areas.map(b =>
        `<option value="${escapeAttr(b.id)}" ${b.id === parent.area_id ? 'selected' : ''}>${escapeHtml(b.name)}</option>`
    ).join('');

    const variantsHTML = group.map((shift, idx) => `
        <div class="group-variant-edit" data-schicht-id="${escapeAttr(shift.id)}" data-index="${idx}">
            <div class="u-flex u-justify-between u-items-center u-mb-8">
                <strong class="u-text-13">${tHtml('ui_planning.group_variant', { number: idx + 1 })}</strong>
                ${group.length > 1 ? `<button type="button" class="btn-remove-variant" data-schicht-id="${escapeAttr(shift.id)}" title="${tHtml('ui_planning.group_variant_remove')}" aria-label="${tHtml('ui_planning.group_variant_remove')}">&times;</button>` : ''}
            </div>
            <div class="group-variant-felder">
                <div class="form-group planung-feld">
                    <label for="variant-name-${idx}">${tHtml('ui_planning.group_name_label')} <span class="planung-feld-hinweis">${tHtml('ui_planning.group_name_hint')}</span></label>
                    <input type="text" id="variant-name-${idx}" class="variant-name" data-idx="${idx}" value="${escapeAttr(shift.name)}">
                </div>
                <div class="u-flex u-gap-8">
                    <div class="form-group planung-feld u-grow">
                        <label for="variant-von-${idx}">${tHtml('ui_planning.from')}</label>
                        <input type="time" id="variant-von-${idx}" class="variant-von" data-idx="${idx}" value="${escapeAttr(shift.start_time)}">
                    </div>
                    <div class="form-group planung-feld u-grow">
                        <label for="variant-bis-${idx}">${tHtml('ui_planning.to')}</label>
                        <input type="time" id="variant-bis-${idx}" class="variant-bis" data-idx="${idx}" value="${escapeAttr(shift.end_time)}">
                    </div>
                    <div class="form-group planung-feld u-grow">
                        <label for="variant-stunden-${idx}">${tHtml('ui_planning.group_hours')}</label>
                        <input type="number" id="variant-stunden-${idx}" class="variant-stunden" data-idx="${idx}" value="${shift.hours}" step="0.25" min="0" readonly>
                    </div>
                </div>
                <div class="u-flex u-gap-8 u-items-center">
                    <div class="form-group planung-feld u-grow">
                        <label for="variant-soll-${idx}">${tHtml('ui_planning.group_target')}</label>
                        <input type="number" id="variant-soll-${idx}" class="variant-soll" data-idx="${idx}" value="${shift.required_staff}" min="0">
                    </div>
                    <label class="group-variant-lead">
                        <input type="checkbox" class="variant-lead" data-idx="${idx}" ${shift.needs_lead ? 'checked' : ''}>
                        ${tHtml('ui_planning.needs_lead')}
                    </label>
                </div>
                <div class="variant-pausen-container" data-idx="${idx}">
                    <label>${tHtml('ui_planning.group_breaks')}</label>
                    ${(shift.breaks && shift.breaks.length > 0) ? shift.breaks.map((p, pIdx) => `
                        <div class="variant-pause-row">
                            <input type="time" class="variant-pause-von" data-idx="${idx}" data-pidx="${pIdx}" aria-label="${tHtml('ui_planning.break_start_label')}" value="${(p.start_time || '').substring(0, 5)}">
                            <span>–</span>
                            <input type="time" class="variant-pause-bis" data-idx="${idx}" data-pidx="${pIdx}" aria-label="${tHtml('ui_planning.break_end_label')}" value="${(p.end_time || '').substring(0, 5)}">
                            <button type="button" class="btn-remove-pause" data-idx="${idx}" data-pidx="${pIdx}" aria-label="${tHtml('ui_planning.break_remove')}">&times;</button>
                        </div>
                    `).join('') : ''}
                    <button type="button" class="btn-add-pause" data-idx="${idx}">${tHtml('ui_planning.group_break_add')}</button>
                </div>
            </div>
        </div>
    `).join('<hr class="planung-trenner planung-trenner-gestrichelt">');

    return `
        <div class="planung-dialog-kopf">
            <h3>${tHtml('ui_planning.group_title')}</h3>
            <button type="button" id="btn-close-group-modal" class="planung-dialog-schliessen" data-dialog-close aria-label="${tHtml('ui_app.close')}">&times;</button>
        </div>
        <form id="group-edit-form">
            <div class="form-group group-name-feld">
                <label for="group-name">${tHtml('ui_planning.group_group_name')} <span class="planung-feld-hinweis">${tHtml('ui_planning.group_group_name_hint')}</span></label>
                <input type="text" id="group-name" value="${escapeAttr(groupName)}" placeholder="${tHtml('ui_planning.group_group_name_placeholder')}">
            </div>
            <div class="u-flex u-gap-12 u-mb-16">
                <div class="form-group planung-feld planung-feld-doppelt">
                    <label for="group-bereich">${tHtml('ui_planning.group_area')}</label>
                    <select id="group-bereich">${areaOptions}</select>
                </div>
                <div class="form-group planung-feld u-grow">
                    <label for="group-farbe">${tHtml('ui_planning.group_color')}</label>
                    <input type="color" id="group-farbe" value="${escapeAttr(longHexColor(parent.color) || areaColor(parent.area_id))}">
                </div>
            </div>
            <hr class="planung-trenner planung-trenner-weit">
            <div id="group-variants-container">
                ${variantsHTML}
            </div>
            <button type="button" id="btn-group-add-variant">${tHtml('ui_planning.group_add_variant')}</button>
            <hr class="planung-trenner planung-trenner-weit">
            <div class="modal-actions">
                <button type="button" id="btn-group-cancel" class="btn-secondary">${tHtml('ui_planning.cancel')}</button>
                <button type="submit" class="btn-primary">${tHtml('ui_planning.save')}</button>
            </div>
        </form>
    `;
}

function setupGroupFormEvents(container) {
    container.querySelector('#btn-close-group-modal').addEventListener('click', closeGroupModal);
    container.querySelector('#btn-group-cancel').addEventListener('click', closeGroupModal);

    function recalcHours(idx) {
        const from = container.querySelector(`.variant-von[data-idx="${idx}"]`).value;
        const to = container.querySelector(`.variant-bis[data-idx="${idx}"]`).value;
        if (from && to) {
            container.querySelector(`.variant-stunden[data-idx="${idx}"]`).value = calculateShiftHours(from, to);
        }
    }

    container.querySelectorAll('.variant-von, .variant-bis').forEach(input => {
        input.addEventListener('change', () => recalcHours(input.dataset.idx));
    });

    container.querySelectorAll('.btn-remove-variant').forEach(btn => {
        btn.addEventListener('click', async () => {
            const shiftId = btn.dataset.schichtId;
            const confirmed = await showConfirm(t('ui_planning.group_variant_remove_confirm'));
            if (!confirmed) return;

            try {
                await api.delete(`shifts/${shiftId}`);
                await reloadAndRerender();
                closeGroupModal();
            } catch (e) {
                console.error('Failed to remove the variant:', e);
                if (!e.alreadyShown) await showAlert(t('ui_planning.group_variant_remove_error'));
            }
        });
    });

    container.querySelectorAll('.btn-add-pause').forEach(btn => {
        btn.addEventListener('click', () => {
            const idx = btn.dataset.idx;
            const breaksContainer = container.querySelector(`.variant-pausen-container[data-idx="${idx}"]`);
            const rows = breaksContainer.querySelectorAll('.variant-pause-row');
            const pIdx = rows.length;
            const row = document.createElement('div');
            row.className = 'variant-pause-row';
            row.innerHTML = `
                <input type="time" class="variant-pause-von" data-idx="${idx}" data-pidx="${pIdx}" aria-label="${tHtml('ui_planning.break_start_label')}">
                <span>–</span>
                <input type="time" class="variant-pause-bis" data-idx="${idx}" data-pidx="${pIdx}" aria-label="${tHtml('ui_planning.break_end_label')}">
                <button type="button" class="btn-remove-pause" data-idx="${idx}" data-pidx="${pIdx}" aria-label="${tHtml('ui_planning.break_remove')}">&times;</button>
            `;
            breaksContainer.insertBefore(row, btn);
            row.querySelector('.btn-remove-pause').addEventListener('click', () => { row.remove(); });
        });
    });

    container.querySelectorAll('.btn-remove-pause').forEach(btn => {
        btn.addEventListener('click', () => {
            btn.closest('.variant-pause-row').remove();
        });
    });

    container.querySelector('#btn-group-add-variant').addEventListener('click', () => {
        if (!activeGroup || activeGroup.length === 0) return;
        const first = activeGroup[0];
        closeGroupModal();
        if (first.group_id) {
            addVariantToGroup(first.group_id);
        } else {
            addVariantToShift(first.id);
        }
    });

    container.querySelector('#group-edit-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        await saveGroupChanges(container);
    });
}

async function reloadAndRerender() {
    await reloadWeek();
    await renderSmartShifts();
}

async function saveGroupChanges(container) {
    if (!activeGroup) return;

    const areaId = container.querySelector('#group-bereich').value;
    // The color of the area is not an own color of the shifts
    const chosen = container.querySelector('#group-farbe').value;
    const color = chosen.toLowerCase() === areaColor(areaId) ? null : chosen;
    const groupName = container.querySelector('#group-name').value.trim();
    const submitBtn = container.querySelector('button[type="submit"]');

    try {
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = t('ui_planning.saving');
        }

        for (let idx = 0; idx < activeGroup.length; idx++) {
            const shift = activeGroup[idx];
            const nameEl = container.querySelector(`.variant-name[data-idx="${idx}"]`);
            const fromEl = container.querySelector(`.variant-von[data-idx="${idx}"]`);
            const toEl = container.querySelector(`.variant-bis[data-idx="${idx}"]`);
            const requiredEl = container.querySelector(`.variant-soll[data-idx="${idx}"]`);
            const leadEl = container.querySelector(`.variant-lead[data-idx="${idx}"]`);

            if (!nameEl || !fromEl || !toEl) continue;

            const breaks = [];
            const breaksContainer = container.querySelector(`.variant-pausen-container[data-idx="${idx}"]`);
            if (breaksContainer) {
                breaksContainer.querySelectorAll('.variant-pause-row').forEach(row => {
                    const breakFrom = row.querySelector('.variant-pause-von')?.value;
                    const breakTo = row.querySelector('.variant-pause-bis')?.value;
                    if (breakFrom && breakTo) {
                        breaks.push({ start_time: breakFrom, end_time: breakTo });
                    }
                });
            }

            const hours = calculateShiftHours(fromEl.value, toEl.value);

            const saved = await updateShift(shift.id, {
                weekday: shift.weekday,
                area_id: areaId,
                name: nameEl.value,
                start_time: fromEl.value,
                end_time: toEl.value,
                hours,
                required_staff: parseInt(requiredEl?.value || 1),
                needs_lead: leadEl?.checked ? 1 : 0,
                color: color,
                group_name: groupName || null,
                breaks
            });
            if (!saved) {
                // Variants saved before have changed: the planner shows the state of the server
                await reloadAndRerender();
                return;
            }
        }

        await reloadAndRerender();
        closeGroupModal();
    } catch (error) {
        console.error('Failed to save the group:', error);
        if (!error.alreadyShown) await showAlert(t('ui_planning.save_error'));
        await reloadAndRerender();
    } finally {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = t('ui_planning.save');
        }
    }
}
