/**
 * Break editor for shift dialogs
 *
 * List of concrete breaks with duration, summary (gross, breaks, net) and a
 * notice about the minimum break under the German Working Hours Act. Used by
 * the shift details in the employee selection.
 */

import { validateBreakRequirement } from '../../modules/config/config.js';
import { durationMinutes, escapeAttr, formatHours, minutesToTime, breakMinutes, timeToMinutes } from '../../core/utils.js';
import { t, tHtml } from '../../core/i18n.js';


const formatHoursText = (hours) => t('ui_planning.hours_value', { hours: formatHours(hours) });

/**
 * @param {Object} ids - ids of the elements: list, add, from, to, summary,
 *                       gross, total, net, notice
 */
export function createBreakEditor(ids) {
    let breaks = [];
    const el = (key) => document.getElementById(ids[key]);

    function render() {
        const container = el('list');
        if (!container) return;

        if (breaks.length === 0) {
            container.innerHTML = '<span class="u-muted u-text-13">' + tHtml('ui_planning.breaks_none') + '</span>';
            return;
        }

        container.innerHTML = breaks.map((entry, index) => `
            <div class="pause-row">
                <input type="time" class="pause-von" data-index="${index}" aria-label="${tHtml('ui_planning.break_start_label')}" value="${escapeAttr(entry.start_time)}">
                <span class="u-muted">${tHtml('ui_planning.break_until')}</span>
                <input type="time" class="pause-bis" data-index="${index}" aria-label="${tHtml('ui_planning.break_end_label')}" value="${escapeAttr(entry.end_time)}">
                <span class="pause-dauer">${tHtml('ui_planning.break_duration', { minutes: durationMinutes(entry.start_time, entry.end_time) })}</span>
                <button type="button" class="btn-remove-pause" data-index="${index}" title="${tHtml('ui_planning.break_remove')}" aria-label="${tHtml('ui_planning.break_remove')}">&times;</button>
            </div>
        `).join('');
    }

    function summarize() {
        const summaryDiv = el('summary');
        const noticeDiv = el('notice');
        const startTime = el('from')?.value;
        const endTime = el('to')?.value;

        if (!startTime || !endTime) {
            if (summaryDiv) summaryDiv.hidden = true;
            if (noticeDiv) noticeDiv.hidden = true;
            return;
        }

        const grossMinutes = durationMinutes(startTime, endTime);
        const breakTotal = breakMinutes(breaks);

        if (summaryDiv) {
            summaryDiv.hidden = breaks.length === 0;
            el('gross').textContent = formatHoursText(grossMinutes / 60);
            el('total').textContent = t('ui_planning.minutes_value', { minutes: breakTotal });
            el('net').textContent = formatHoursText((grossMinutes - breakTotal) / 60);
        }

        if (!noticeDiv) return;
        const validation = validateBreakRequirement(grossMinutes, breakTotal);
        if (validation.minimumBreak <= 0) {
            noticeDiv.hidden = true;
            return;
        }
        noticeDiv.hidden = false;
        noticeDiv.classList.toggle('ist-ok', validation.ok);
        noticeDiv.classList.toggle('ist-warnung', !validation.ok);
        noticeDiv.textContent = validation.ok
            ? t('ui_planning.break_hint_ok', { warning: validation.warning })
            : t('ui_planning.break_hint_warning', { warning: validation.warning });
    }

    function refresh() {
        render();
        summarize();
    }

    // New break: 30 minutes in the middle of the shift
    function add() {
        let from = '12:00';
        let to = '12:30';
        const startTime = el('from')?.value;
        const endTime = el('to')?.value;
        if (startTime && endTime) {
            // Middle of the shift, also across midnight (22:00-06:00: 02:00)
            const middle = timeToMinutes(startTime) + Math.floor(durationMinutes(startTime, endTime) / 2);
            from = minutesToTime(middle);
            to = minutesToTime(middle + 30);
        }
        breaks.push({ start_time: from, end_time: to });
        refresh();
    }

    let bound = false;

    return {
        /** Takes over the breaks of a shift and binds the listeners on the first call */
        set(newBreaks) {
            if (!bound) {
                bound = true;
                el('add')?.addEventListener('click', add);
                el('from')?.addEventListener('change', summarize);
                el('to')?.addEventListener('change', summarize);

                const list = el('list');
                list?.addEventListener('change', (e) => {
                    const index = parseInt(e.target.dataset.index, 10);
                    if (e.target.classList.contains('pause-von')) breaks[index].start_time = e.target.value;
                    else if (e.target.classList.contains('pause-bis')) breaks[index].end_time = e.target.value;
                    else return;
                    refresh();
                });
                list?.addEventListener('click', (e) => {
                    const button = e.target.closest('.btn-remove-pause');
                    if (!button) return;
                    breaks.splice(parseInt(button.dataset.index, 10), 1);
                    refresh();
                });
            }
            breaks = newBreaks ? newBreaks.map(p => ({ ...p })) : [];
            refresh();
        },

        /** Breaks with complete times */
        breaks() {
            return breaks.filter(p => p.start_time && p.end_time);
        }
    };
}
