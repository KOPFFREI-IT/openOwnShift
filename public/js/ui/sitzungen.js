/**
 * Signed-in sessions of the own account (my account and portal profile):
 * device, address, last activity; end a single one or all others.
 */

import { api } from '../core/api.js';
import { bindOnce, escapeAttr, escapeHtml, formatDateTime } from '../core/utils.js';
import { tHtml } from '../core/i18n.js';

const timestamp = (utc) => formatDateTime(utc, { withTime: true });

function row(s) {
    const action = s.current
        ? `<span class="sitzung-dieses-geraet">${tHtml('ui_app.session_this_device')}</span>`
        : `<button type="button" class="btn-secondary" data-sitzung="${escapeAttr(s.id)}">${tHtml('ui_app.logout')}</button>`;
    return `
        <li class="sitzung">
            <div>
                <strong>${escapeHtml(s.device)}</strong>
                <div class="sitzung-info">
                    ${s.ip_address ? escapeHtml(s.ip_address) + ' · ' : ''}${tHtml('ui_app.session_activity', { last_activity: timestamp(s.last_activity), created: timestamp(s.created_at) })}
                </div>
            </div>
            ${action}
        </li>
    `;
}

/** Loads and shows the sessions in the container (clicks are bound once) */
export async function showSessions(container) {
    if (!container) return;
    if (bindOnce(container)) {
        container.addEventListener('click', async (e) => {
            const single = e.target.closest('[data-sitzung]');
            const all = e.target.closest('[data-action="andere-sitzungen-beenden"]');
            if (!single && !all) return;
            try {
                await api.delete(single ? `auth/sessions/${encodeURIComponent(single.dataset.sitzung)}` : 'auth/sessions');
            } catch (error) {
                console.error('Session not ended:', error);
            }
            showSessions(container);
        });
    }

    try {
        const sessions = await api.get('auth/sessions', { showErrors: false });
        const others = sessions.filter((s) => !s.current).length;
        container.innerHTML = `
            <ul class="sitzungen">${sessions.map(row).join('')}</ul>
            ${others > 1 ? `<button type="button" class="btn-secondary" data-action="andere-sitzungen-beenden">${tHtml('ui_app.session_logout_others')}</button>` : ''}
        `;
    } catch {
        container.innerHTML = `<p class="sitzung-info">${tHtml('ui_app.sessions_load_failed')}</p>`;
    }
}
