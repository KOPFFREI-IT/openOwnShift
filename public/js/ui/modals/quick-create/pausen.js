/**
 * Quick creation: breaks
 *
 * List of breaks with a summary (gross, breaks, net) and a notice about the
 * minimum break under the German Working Hours Act §4
 */

import { validateBreakRequirement } from '../../../modules/config/config.js';
import { durationMinutes, escapeAttr, breakMinutes } from '../../../core/utils.js';
import { t, tHtml } from '../../../core/i18n.js';

let quickBreaks = [];


function formatMinutesAsHours(minutes) {
    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;
    return rest > 0 ? t('ui_planning.hours_minutes_value', { hours, minutes: rest }) : t('ui_planning.hours_value', { hours });
}

/**
 * Breaks with complete times, for saving
 */
export function getQuickBreaks() {
    return quickBreaks.filter(p => p.start_time && p.end_time);
}

export function resetQuickBreaks() {
    quickBreaks = [];
    renderQuickBreaks();
    updateQuickBreaksSummary();
}

function renderQuickBreaks() {
    const container = document.getElementById('quick-pausen-liste');
    if (!container) return;

    container.innerHTML = quickBreaks.map((entry, index) => `
        <div class="pause-row">
            <input type="time" class="quick-pause-von" data-index="${index}" aria-label="${tHtml('ui_planning.break_start_label')}" value="${escapeAttr(entry.start_time)}">
            <span>${tHtml('ui_planning.break_until')}</span>
            <input type="time" class="quick-pause-bis" data-index="${index}" aria-label="${tHtml('ui_planning.break_end_label')}" value="${escapeAttr(entry.end_time)}">
            <button type="button" data-action="pause-entfernen" data-index="${index}" class="pause-entfernen" title="${tHtml('ui_planning.break_remove')}" aria-label="${tHtml('ui_planning.break_remove')}">×</button>
        </div>
    `).join('');
}

/**
 * Updates the summary and the working hours notice
 */
export function updateQuickBreaksSummary() {
    const summaryDiv = document.getElementById('quick-pausen-summary');
    const lawNotice = document.getElementById('quick-arbzg-hinweis');
    const startTime = document.getElementById('quick-von')?.value;
    const endTime = document.getElementById('quick-bis')?.value;

    if (!summaryDiv || !startTime || !endTime) {
        if (summaryDiv) summaryDiv.hidden = true;
        if (lawNotice) lawNotice.hidden = true;
        return;
    }

    const grossMinutes = durationMinutes(startTime, endTime);
    const breakTotal = breakMinutes(getQuickBreaks());

    document.getElementById('quick-brutto-zeit').textContent = formatMinutesAsHours(grossMinutes);
    document.getElementById('quick-pausen-summe').textContent = t('ui_planning.minutes_value', { minutes: breakTotal });
    document.getElementById('quick-netto-zeit').textContent = formatMinutesAsHours(grossMinutes - breakTotal);
    summaryDiv.hidden = !(quickBreaks.length > 0 || grossMinutes > 0);

    if (!lawNotice) return;

    // Notice whenever a minimum break is required
    const validation = validateBreakRequirement(grossMinutes, breakTotal);
    if (!validation || validation.minimumBreak <= 0) {
        lawNotice.hidden = true;
        return;
    }

    lawNotice.hidden = false;
    // Colors per state: ist-info, ist-ok, ist-warnung (planung-dialoge.css)
    const show = (state, text) => {
        lawNotice.classList.remove('ist-info', 'ist-ok', 'ist-warnung');
        lawNotice.classList.add(state);
        lawNotice.innerHTML = `<span>${text}</span>`;
    };
    if (breakTotal === 0) {
        show('ist-info', tHtml('ui_planning.qc_break_info', { hours: (grossMinutes / 60).toFixed(1), minimum: validation.minimumBreak }));
    } else if (validation.ok) {
        show('ist-ok', tHtml('ui_planning.qc_break_ok', { minimum: validation.minimumBreak }));
    } else {
        show('ist-warnung', tHtml('ui_planning.qc_break_missing', { missing: validation.minimumBreak - breakTotal, minimum: validation.minimumBreak }));
    }
}

/**
 * Listeners for adding, changing and removing breaks (once)
 */
export function bindBreaks() {
    document.getElementById('btn-quick-pause-add')?.addEventListener('click', () => {
        quickBreaks.push({ start_time: '', end_time: '' });
        renderQuickBreaks();
        updateQuickBreaksSummary();
    });

    const list = document.getElementById('quick-pausen-liste');
    list?.addEventListener('change', (e) => {
        const index = parseInt(e.target.dataset.index, 10);
        if (e.target.classList.contains('quick-pause-von')) {
            quickBreaks[index].start_time = e.target.value;
        } else if (e.target.classList.contains('quick-pause-bis')) {
            quickBreaks[index].end_time = e.target.value;
        } else {
            return;
        }
        updateQuickBreaksSummary();
    });
    list?.addEventListener('click', (e) => {
        const button = e.target.closest('[data-action="pause-entfernen"]');
        if (!button) return;
        quickBreaks.splice(parseInt(button.dataset.index, 10), 1);
        renderQuickBreaks();
        updateQuickBreaksSummary();
    });
}
