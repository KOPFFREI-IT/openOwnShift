/**
 * Planner: notes
 *
 * Loads day and week notes and events (tab Communication) and shows them in
 * the planner.
 */

import { api } from '../../core/api.js';
import { escapeAttr, escapeHtml, timeRangeText } from '../../core/utils.js';
import { longHexColor } from './farben.js';

let cachedNotes = {
    week: null,
    year: null,
    data: []
};

/**
 * Clears the cached notes, e.g. when switching to the planner (notes are
 * created in the Communication tab)
 */
export function clearNotesCache() {
    cachedNotes = { week: null, year: null, data: [] };
}

/**
 * Loads the notes of a week
 */
export async function loadNotesForWeek(week, year) {
    if (cachedNotes.week === week && cachedNotes.year === year) {
        return cachedNotes.data;
    }

    try {
        const notes = await api.get(`/messages/schedule?week=${week}&year=${year}`);
        cachedNotes = { week, year, data: notes };
        return notes;
    } catch (error) {
        console.error('Failed to load notes:', error);
        return [];
    }
}

export function getWeekNotes(notes) {
    return notes.filter(n => n.kind === 'week_note');
}

export function getDayNotes(notes, date) {
    return notes.filter(n => n.kind === 'day_note' && n.date === date);
}

export function getEvents(notes, date) {
    return notes.filter(n => n.kind === 'event' && n.date === date);
}

/**
 * HTML of the week notes banner
 */
export function renderWeekNotesBanner(weekNotes) {
    if (!weekNotes || weekNotes.length === 0) return '';

    return `
        <div class="smartshifts-wochennotizen">
            <span class="wochennotizen-symbol">📋</span>
            <div class="wochennotizen-liste">
                ${weekNotes.map(n => `
                    <div class="wochennotiz">
                        <strong class="wochennotiz-titel">${escapeHtml(n.title)}</strong>
                        ${n.body ? `<span class="wochennotiz-text">${escapeHtml(n.body)}</span>` : ''}
                    </div>
                `).join('')}
            </div>
        </div>
    `;
}

/**
 * HTML of a day note for the day column
 */
export function renderDayNote(note) {
    const color = longHexColor(note.color) || '#f59e0b';

    return `
        <div class="smartshifts-tagesnotiz" data-style-background-color="${escapeAttr(color)}20" data-style-border-left-color="${escapeAttr(color)}">
            <strong class="tagesnotiz-titel">${escapeHtml(note.title)}</strong>
            ${note.body ? `<div class="tagesnotiz-text u-mt-4">${escapeHtml(note.body)}</div>` : ''}
        </div>
    `;
}

/**
 * HTML of an event
 */
export function renderEvent(event) {
    const timeInfo = timeRangeText(event.event_start_time, event.event_end_time);

    return `
        <div class="smartshifts-event">
            <div class="event-kopf">
                <strong class="event-titel">🎉 ${escapeHtml(event.title)}</strong>
                ${timeInfo ? `<span class="event-zeit">${escapeHtml(timeInfo)}</span>` : ''}
            </div>
            ${event.event_location ? `<div class="event-text u-mt-4">📍 ${escapeHtml(event.event_location)}</div>` : ''}
            ${event.body ? `<div class="event-text u-mt-4">${escapeHtml(event.body)}</div>` : ''}
        </div>
    `;
}
