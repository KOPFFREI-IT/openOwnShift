/**
 * Portal: events in the schedule and under "my shifts". If the planner asks
 * for a response, employees accept or decline until the day of the event.
 */

import { api } from '../core/api.js';
import { escapeAttr, escapeHtml, formatLocalDate, parseLocalDate, timeRangeText } from '../core/utils.js';
import { tHtml } from '../core/i18n.js';

const RESPONSES = [
    ['accepted', tHtml('ui_portal.response_accept')],
    ['maybe', tHtml('ui_portal.response_maybe')],
    ['declined', tHtml('ui_portal.response_decline')]
];

function responseHtml(event) {
    if (!event.ask_response || event.date < formatLocalDate(new Date())) return '';
    const buttons = RESPONSES.map(([status, text]) => {
        const selected = event.my_response === status;
        return `<button type="button" class="event-rueckmeldung-knopf${selected ? ' gewaehlt' : ''}" data-teilnahme="${status}" aria-pressed="${selected}">${text}</button>`;
    }).join('');
    return `<div class="event-rueckmeldung" data-event-id="${escapeAttr(event.id)}">${buttons}</div>`;
}

export function renderEvent(event) {
    const time = timeRangeText(event.event_start_time, event.event_end_time);
    return `
        <div class="portal-event">
            <div class="portal-event-kopf">
                <strong>${escapeHtml(event.title)}</strong>
                ${time ? `<span class="portal-event-zeit">${escapeHtml(time)}</span>` : ''}
            </div>
            ${event.event_location ? `<div class="portal-event-text">📍 ${escapeHtml(event.event_location)}</div>` : ''}
            ${event.body ? `<div class="portal-event-text">${escapeHtml(event.body)}</div>` : ''}
            ${responseHtml(event)}
        </div>
    `;
}

/**
 * Events of a week that is not released yet: the schedule stays hidden, but
 * events are shown so that employees can respond early
 */
export function renderEventsWithoutRelease(notes) {
    const events = (notes || []).filter(n => n.kind === 'event' && n.show_in_portal);
    if (events.length === 0) return '';
    const dayFormat = { weekday: 'long', day: '2-digit', month: '2-digit', year: 'numeric' };
    return `
        <div class="day-section">
            <div class="day-header"><div class="day-date">${tHtml('ui_portal.events_this_week')}</div></div>
            <div class="shift-list">
                ${events.map(e => `
                    <div class="portal-event-datum">${parseLocalDate(e.date).toLocaleDateString('de-DE', dayFormat)}</div>
                    ${renderEvent(e)}
                `).join('')}
            </div>
        </div>
    `;
}

/** Accept and decline in a container that shows events (bind once) */
export function bindResponses(container) {
    container?.addEventListener('click', async (e) => {
        const button = e.target.closest('[data-teilnahme]');
        if (!button) return;
        const box = button.closest('[data-event-id]');
        try {
            await api.post(`messages/${box.dataset.eventId}/response`, { status: button.dataset.teilnahme });
            box.querySelectorAll('[data-teilnahme]').forEach((b) => {
                b.classList.toggle('gewaehlt', b === button);
                b.setAttribute('aria-pressed', String(b === button));
            });
        } catch (error) {
            console.error('Failed to save the response:', error);
        }
    });
}
