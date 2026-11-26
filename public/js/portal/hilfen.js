/**
 * Employee portal: helpers shared by the portal modules
 */

import { api } from '../core/api.js';
import { escapeAttr, escapeHtml, safeColor } from '../core/utils.js';
import { t } from '../core/i18n.js';

// Configured label of the shift lead (e.g. "Schichtleitung" or "Teamleitung")
let lead = t('ui_portal.lead_default');

export async function loadLeadLabel() {
    try {
        lead = (await api.get('settings/lead-labels', { showErrors: false })).singular || lead;
    } catch {
        // Keep the default label
    }
}

export const leadLabel = () => lead;


export { safeColor };

export function escapeJoin(arr, sep = ', ') {
    return (arr || []).map(v => escapeHtml(v)).join(sep);
}

// Show the copy button green (copied) or red (failed) for two seconds
export function showCopyResult(btn, ok) {
    if (!btn) return;
    const originalText = btn.textContent;
    btn.textContent = ok ? t('ui_portal.copied') : t('ui_portal.copy_manually');
    const cssClass = ok ? 'copy-ok' : 'copy-failed';
    btn.classList.add(cssClass);
    setTimeout(() => {
        btn.textContent = originalText;
        btn.classList.remove(cssClass);
    }, 2000);
}

// Banner with the week notes (my shifts and team schedule)
export function renderWeekNotesBannerHTML(notes) {
    const weekNotes = (notes || []).filter(n => n.kind === 'week_note' && n.show_in_portal);
    if (weekNotes.length === 0) return '';

    return '<div class="week-notes-banner">'
        + '<span class="week-notes-icon">&#128203;</span>'
        + '<div class="week-notes-list">'
        + weekNotes.map(n =>
            '<div class="week-note">'
            + '<strong class="week-note-title">' + escapeHtml(n.title) + '</strong>'
            + (n.body ? '<span class="week-note-body">' + escapeHtml(n.body) + '</span>' : '')
            + '</div>'
        ).join('')
        + '</div>'
        + '</div>';
}

/** Day note with its own color (my shifts and team schedule) */
export function renderDayNoteHTML(note, titlePrefix = '') {
    const background = note.color ? `${safeColor(note.color, '#fef3c7')}20` : '#fef3c720';
    const border = safeColor(note.color, '#f59e0b');
    return `<div class="day-note" data-style-background-color="${escapeAttr(background)}" data-style-border-left-color="${escapeAttr(border)}">`
        + `<strong class="day-note-title">${titlePrefix}${escapeHtml(note.title)}</strong>`
        + (note.body ? `<div class="day-note-body">${escapeHtml(note.body)}</div>` : '')
        + '</div>';
}
