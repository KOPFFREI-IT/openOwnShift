/**
 * Communication: management of announcements, notes and events
 */

import { api } from '../../core/api.js';
import { fetchAreaList } from '../../core/laden.js';
import { showAlert, showConfirm, showInfoConfirm } from '../../ui/dialogs.js';
import { escapeAttr, escapeHtml, formatDate, formatLocalDate, formatDateTime, isoWeek } from '../../core/utils.js';
import { t, tHtml } from '../../core/i18n.js';

let allMessages = [];
let areas = [];

// Filter state
let filters = {
    kind: 'all',
    area: 'all',
    visibility: 'all',
    search: ''
};

/**
 * Initialises the communication tab
 */
export async function init() {
    // Buttons work right away, not only after the areas have loaded
    setupEventListeners();

    await loadAreaOptions();
    await loadMessages();
}

/**
 * Loads the areas for the dropdowns (filter and dialog)
 */
async function loadAreaOptions() {
    areas = await fetchAreaList();
    const options = areas.map(a => `<option value="${escapeAttr(a.id)}">${escapeHtml(a.name)}</option>`).join('');
    const filterSelect = document.getElementById('filter-nachricht-bereich');
    if (filterSelect) filterSelect.innerHTML = `<option value="all">${tHtml('ui_messages.all_areas')}</option>${options}`;
    const modalSelect = document.getElementById('nachricht-bereich');
    if (modalSelect) modalSelect.innerHTML = `<option value="">${tHtml('ui_messages.all_areas')}</option>${options}`;
}

function setupEventListeners() {
    // Filter: kind
    document.getElementById('filter-nachricht-typ')?.addEventListener('change', (e) => {
        filters.kind = e.target.value;
        renderMessages();
    });

    // Filter: area
    document.getElementById('filter-nachricht-bereich')?.addEventListener('change', (e) => {
        filters.area = e.target.value;
        renderMessages();
    });

    // Filter: visibility
    document.getElementById('filter-nachricht-sichtbarkeit')?.addEventListener('change', (e) => {
        filters.visibility = e.target.value;
        renderMessages();
    });

    // Filter: search
    document.getElementById('filter-nachricht-search')?.addEventListener('input', (e) => {
        filters.search = e.target.value.toLowerCase();
        renderMessages();
    });

    // Filter: reset
    document.getElementById('reset-nachricht-filter')?.addEventListener('click', () => {
        filters = { kind: 'all', area: 'all', visibility: 'all', search: '' };
        document.getElementById('filter-nachricht-typ').value = 'all';
        document.getElementById('filter-nachricht-bereich').value = 'all';
        document.getElementById('filter-nachricht-sichtbarkeit').value = 'all';
        document.getElementById('filter-nachricht-search').value = '';
        renderMessages();
    });

    // New message
    document.getElementById('add-nachricht')?.addEventListener('click', () => {
        openMessageModal();
    });

    document.getElementById('form-nachricht')?.addEventListener('submit', (e) => {
        e.preventDefault();
        saveMessage();
    });

    // Kind changed in the form
    document.getElementById('nachricht-typ')?.addEventListener('change', updateFormFields);

    // Cancel in the dialog
    document.getElementById('modal-nachricht')?.addEventListener('click', (e) => {
        if (e.target.closest('[data-action="nachricht-schliessen"]')) closeMessageModal();
    });

    // Edit and delete in the table
    document.getElementById('nachrichten-list')?.addEventListener('click', (e) => {
        const button = e.target.closest('[data-action]');
        if (!button) return;
        if (button.dataset.action === 'nachricht-bearbeiten') editMessage(button.dataset.id);
        if (button.dataset.action === 'nachricht-loeschen') deleteMessage(button.dataset.id);
        if (button.dataset.action === 'event-teilnehmer') showResponses(button.dataset.id);
    });
}

const RESPONSE_LABELS = {
    accepted: t('ui_messages.response_accepted'),
    maybe: t('ui_messages.response_maybe'),
    declined: t('ui_messages.response_declined'),
    open: t('ui_messages.response_open')
};

/** Responses to an event, grouped by status */
async function showResponses(id) {
    const event = allMessages.find(n => String(n.id) === String(id));
    try {
        const { responses, counts } = await api.get(`/messages/${id}/responses`);
        const details = Object.keys(RESPONSE_LABELS).map(status => {
            const people = responses.filter(person => person.status === status);
            if (people.length === 0) return '';
            const items = people.map(person => `<li>${escapeHtml(person.name)}${person.comment ? ` <span class="u-secondary">– ${escapeHtml(person.comment)}</span>` : ''}</li>`).join('');
            return `<h4 class="teilnahme-titel">${escapeHtml(RESPONSE_LABELS[status])} (${counts[status]})</h4><ul class="teilnahme-liste">${items}</ul>`;
        }).join('');
        await showInfoConfirm({
            title: t('ui_messages.responses_title', { title: event?.title ?? t('ui_messages.responses_event_fallback') }),
            message: t('ui_messages.responses_summary', { accepted: counts.accepted, maybe: counts.maybe, declined: counts.declined, open: counts.open }),
            details: details || `<p>${tHtml('ui_messages.responses_nobody')}</p>`,
            icon: '📋',
            okText: t('ui_messages.close'),
            cancelText: null
        });
    } catch (error) {
        console.error('Failed to load the event responses:', error);
    }
}

export async function loadMessages() {
    try {
        allMessages = await api.get('/messages');
        renderMessages();
    } catch (error) {
        console.error('Failed to load messages:', error);
        if (!error.alreadyShown) showAlert(t('ui_messages.load_failed'));
    }
}

function getFilteredMessages() {
    return allMessages.filter(n => {
        if (filters.kind !== 'all' && n.kind !== filters.kind) return false;

        // Area IDs are strings (e.g. 'b_02f1f8d0…')
        if (filters.area !== 'all') {
            if (String(n.area_id) !== String(filters.area)) return false;
        }

        if (filters.visibility !== 'all') {
            switch (filters.visibility) {
                case 'portal': if (!n.show_in_portal) return false; break;
                case 'display': if (!n.show_on_display) return false; break;
                case 'modal': if (!n.show_as_modal) return false; break;
            }
        }

        if (filters.search) {
            const searchIn = `${n.title} ${n.body || ''}`.toLowerCase();
            if (!searchIn.includes(filters.search)) return false;
        }

        return true;
    });
}

function renderMessages() {
    const tbody = document.getElementById('nachrichten-list');
    if (!tbody) return;

    const filtered = getFilteredMessages();

    const countEl = document.getElementById('nachricht-filter-count');
    if (countEl) {
        countEl.textContent = t('ui_messages.filter_count', { shown: filtered.length, total: allMessages.length });
    }

    if (filtered.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="8" class="nachrichten-leer">
                    ${tHtml('ui_messages.none_found')}
                </td>
            </tr>
        `;
        return;
    }

    tbody.innerHTML = filtered.map(n => {
        const kindNames = {
            'announcement': t('ui_messages.kind_announcement'),
            'day_note': t('ui_messages.kind_day_note'),
            'week_note': t('ui_messages.kind_week_note'),
            'event': t('ui_messages.kind_event')
        };

        const categoryNames = {
            'info': t('ui_messages.category_info'),
            'appointment': t('ui_messages.category_appointment'),
            'important': t('ui_messages.category_important'),
            'warning': t('ui_messages.category_warning')
        };

        // Date, week or category
        let dateInfo = '';
        if (n.kind === 'announcement') {
            dateInfo = n.category ? `<span class="kategorie-badge kategorie-${escapeAttr(n.category)}">${escapeHtml(categoryNames[n.category] || n.category)}</span>` : '-';
        } else if (n.kind === 'day_note' || n.kind === 'event') {
            dateInfo = n.date ? formatDate(n.date) : '-';
            // Without a count the user may not see the responses
            if (n.ask_response && n.accepted_count !== null) {
                dateInfo += `<div><button type="button" class="nachricht-teilnahme-link" data-action="event-teilnehmer" data-id="${escapeAttr(n.id)}" title="${tHtml('ui_messages.responses_show')}">${Number(n.accepted_count) === 1 ? tHtml('ui_messages.acceptances_one', { count: n.accepted_count }) : tHtml('ui_messages.acceptances_other', { count: n.accepted_count })}</button></div>`;
            }
        } else if (n.kind === 'week_note') {
            dateInfo = tHtml('ui_messages.week_label', { week: n.week, year: n.year });
        }

        // Visibility icons
        const displayIcon = n.show_on_display ? 'active' : '';
        const portalIcon = n.show_in_portal ? 'active' : '';
        const modalIcon = n.show_as_modal ? 'active' : '';

        // Area (escaped: ends up in the table as is)
        const areaName = escapeHtml(n.area_name || t('ui_messages.area_all'));

        return `
            <tr data-id="${escapeAttr(n.id)}">
                <td class="u-text-center">
                    ${n.pinned ? `<span class="pinned-indicator" title="${tHtml('ui_messages.pinned')}">📌</span>` : ''}
                </td>
                <td>
                    <span class="nachricht-typ-badge nachricht-typ-${escapeAttr(n.kind)}">${escapeHtml(kindNames[n.kind] || n.kind)}</span>
                </td>
                <td>
                    <strong>${escapeHtml(n.title)}</strong>
                    ${n.body ? `<div class="nachricht-vorschau">${escapeHtml(n.body.substring(0, 50))}${n.body.length > 50 ? '...' : ''}</div>` : ''}
                </td>
                <td>${dateInfo}</td>
                <td>${areaName}</td>
                <td>
                    <div class="sichtbarkeit-icons">
                        <span class="sichtbarkeit-icon ${displayIcon}" title="${tHtml('ui_messages.visibility_display')}">🖥️</span>
                        <span class="sichtbarkeit-icon ${portalIcon}" title="${tHtml('ui_messages.visibility_portal')}">👤</span>
                        ${n.kind === 'announcement' ? `<span class="sichtbarkeit-icon ${modalIcon}" title="${tHtml('ui_messages.visibility_modal')}">💬</span>` : ''}
                    </div>
                </td>
                <td class="nachricht-erstellt">${(formatDateTime(n.created_at) || '-')}</td>
                <td>
                    <div class="u-flex u-gap-8">
                        <button class="btn-icon" data-action="nachricht-bearbeiten" data-id="${escapeAttr(n.id)}" title="${tHtml('ui_messages.edit')}" aria-label="${tHtml('ui_messages.edit')}">✏️</button>
                        <button class="btn-icon btn-danger-icon" data-action="nachricht-loeschen" data-id="${escapeAttr(n.id)}" title="${tHtml('ui_messages.delete')}" aria-label="${tHtml('ui_messages.delete')}">🗑️</button>
                    </div>
                </td>
            </tr>
        `;
    }).join('');
}

/**
 * Opens the message dialog (new or edit)
 */
function openMessageModal(message = null) {
    const modal = document.getElementById('modal-nachricht');
    const form = document.getElementById('form-nachricht');
    const title = document.getElementById('modal-nachricht-titel');

    if (!modal || !form) return;

    form.reset();
    document.getElementById('nachricht-id').value = '';

    if (message) {
        title.textContent = t('ui_messages.dialog_edit');
        document.getElementById('nachricht-id').value = message.id;
        document.getElementById('nachricht-typ').value = message.kind;
        document.getElementById('nachricht-titel-input').value = message.title;
        document.getElementById('nachricht-inhalt').value = message.body || '';
        document.getElementById('nachricht-kategorie').value = message.category || 'info';
        document.getElementById('nachricht-farbe').value = message.color || '#3b82f6';
        document.getElementById('nachricht-gueltig-ab').value = message.valid_from ? message.valid_from.replace(' ', 'T').substring(0, 16) : '';
        document.getElementById('nachricht-gueltig-bis').value = message.valid_until ? message.valid_until.replace(' ', 'T').substring(0, 16) : '';
        document.getElementById('nachricht-zeige-modal').checked = message.show_as_modal;
        document.getElementById('nachricht-datum').value = message.date || '';
        document.getElementById('nachricht-kw').value = message.week || '';
        document.getElementById('nachricht-jahr').value = message.year || '';
        document.getElementById('event-datum').value = message.date || '';
        document.getElementById('event-zeit-von').value = message.event_start_time || '';
        document.getElementById('event-zeit-bis').value = message.event_end_time || '';
        document.getElementById('event-ort').value = message.event_location || '';
        document.getElementById('event-teilnahme').checked = message.ask_response;
        document.getElementById('nachricht-bereich').value = message.area_id || '';
        document.getElementById('nachricht-zeige-display').checked = message.show_on_display;
        document.getElementById('nachricht-zeige-portal').checked = message.show_in_portal;
        document.getElementById('nachricht-pinned').checked = message.pinned;
        document.getElementById('nachricht-prioritaet').value = message.priority || 0;
    } else {
        title.textContent = t('ui_messages.dialog_new');

        // Preset week and year
        const now = new Date();
        const week = isoWeek(now);
        document.getElementById('nachricht-kw').value = week.week;
        document.getElementById('nachricht-jahr').value = week.year;
        // Local date (not UTC)
        document.getElementById('nachricht-datum').value = formatLocalDate(now);
        document.getElementById('event-datum').value = formatLocalDate(now);
    }

    updateFormFields();

    modal.classList.add('active');
}

/**
 * Shows the form fields that belong to the selected kind
 */
function updateFormFields() {
    const kind = document.getElementById('nachricht-typ').value;

    const FIELDS = {
        announcement: 'ankuendigung-fields',
        day_note: 'tagesnotiz-fields',
        week_note: 'wochennotiz-fields',
        event: 'event-fields'
    };
    document.querySelectorAll('.conditional-fields').forEach(el => {
        el.hidden = el.id !== FIELDS[kind];
    });
}

function closeMessageModal() {
    const modal = document.getElementById('modal-nachricht');
    if (modal) modal.classList.remove('active');
}

async function saveMessage() {
    const id = document.getElementById('nachricht-id').value;
    const kind = document.getElementById('nachricht-typ').value;

    const data = {
        kind,
        title: document.getElementById('nachricht-titel-input').value,
        body: document.getElementById('nachricht-inhalt').value || null,
        category: document.getElementById('nachricht-kategorie').value,
        color: document.getElementById('nachricht-farbe').value,
        valid_from: document.getElementById('nachricht-gueltig-ab').value || null,
        valid_until: document.getElementById('nachricht-gueltig-bis').value || null,
        // Only announcements can pop up after login
        show_as_modal: kind === 'announcement' && document.getElementById('nachricht-zeige-modal').checked,
        date: null,
        week: null,
        year: null,
        event_start_time: null,
        event_end_time: null,
        event_location: null,
        area_id: document.getElementById('nachricht-bereich').value || null,
        show_on_display: document.getElementById('nachricht-zeige-display').checked,
        show_in_portal: document.getElementById('nachricht-zeige-portal').checked,
        pinned: document.getElementById('nachricht-pinned').checked,
        priority: parseInt(document.getElementById('nachricht-prioritaet').value) || 0
    };

    // Kind-specific fields
    switch (kind) {
        case 'day_note':
            data.date = document.getElementById('nachricht-datum').value;
            break;
        case 'week_note':
            data.week = parseInt(document.getElementById('nachricht-kw').value);
            data.year = parseInt(document.getElementById('nachricht-jahr').value);
            break;
        case 'event':
            data.date = document.getElementById('event-datum').value;
            data.event_start_time = document.getElementById('event-zeit-von').value || null;
            data.event_end_time = document.getElementById('event-zeit-bis').value || null;
            data.event_location = document.getElementById('event-ort').value || null;
            data.ask_response = document.getElementById('event-teilnahme').checked;
            break;
    }

    try {
        if (id) {
            await api.put(`/messages/${id}`, data);
            showAlert(t('ui_messages.updated'));
        } else {
            await api.post('/messages', data);
            showAlert(t('ui_messages.created'));
        }

        closeMessageModal();
        await loadMessages();
    } catch (error) {
        console.error('Failed to save message:', error);
        if (!error.alreadyShown) showAlert(t('ui_messages.save_failed', { error: error.message || t('ui_messages.unknown_error') }));
    }
}

function editMessage(id) {
    const message = allMessages.find(n => String(n.id) === String(id));
    if (message) {
        openMessageModal(message);
    }
}

async function deleteMessage(id) {
    if (!await showConfirm(t('ui_messages.delete_confirm'))) return;

    try {
        await api.delete(`/messages/${id}`);
        showAlert(t('ui_messages.deleted'));
        await loadMessages();
    } catch (error) {
        console.error('Failed to delete message:', error);
        if (!error.alreadyShown) showAlert(t('ui_messages.delete_failed'));
    }
}

