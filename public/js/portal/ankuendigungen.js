/**
 * Employee portal: announcements (unread ones after start, counter in the tab,
 * archive)
 */

import { api } from '../core/api.js';
import { escapeHtml, formatDateTime } from '../core/utils.js';
import { tHtml } from '../core/i18n.js';

// Colors per category: classes announcement-<category> in employee.css
const CATEGORIES = {
    info: tHtml('ui_portal.category_info'),
    appointment: tHtml('ui_portal.category_appointment'),
    important: tHtml('ui_portal.category_important'),
    warning: tHtml('ui_portal.category_warning')
};

function category(a) {
    return CATEGORIES[a.category]
        ? { cssClass: `announcement-${a.category}`, name: CATEGORIES[a.category] }
        : { cssClass: 'announcement-info', name: tHtml('ui_portal.category_other') };
}

export function initAnnouncements() {
    document.getElementById('btn-ankuendigungen-schliessen').addEventListener('click', closeAnnouncements);
    document.getElementById('btn-ankuendigungen-verstanden').addEventListener('click', closeAnnouncements);
}

export async function checkUnreadAnnouncements() {
    try {
        const unread = await api.get('messages/unread', { showErrors: false });
        updateAnnouncementBadge(unread.length);
        if (unread.length > 0) {
            showAnnouncements(unread);
        }
    } catch (error) {
        if (error.status) return;
        console.error('Failed to check for unread announcements:', error);
    }
}

function updateAnnouncementBadge(count) {
    for (const badge of [document.getElementById('ankuendigungen-badge'), document.getElementById('ankuendigungen-badge-mobile')]) {
        if (!badge) continue;
        if (count > 0) badge.textContent = count > 9 ? '9+' : count;
        badge.hidden = count <= 0;
    }
}

function showAnnouncements(announcements) {
    document.getElementById('ankuendigungen-modal-content').innerHTML = announcements.map(a => {
        const c = category(a);
        return `
            <div class="ankuendigung-item announcement-item ${c.cssClass}">
                <div class="announcement-head">
                    <span class="announcement-badge">${c.name}</span>
                    <span class="announcement-time">${formatDateTime(a.created_at)}</span>
                </div>
                <h4 class="announcement-title">${escapeHtml(a.title)}</h4>
                ${a.body ? `<div class="announcement-body">${escapeHtml(a.body)}</div>` : ''}
            </div>
        `;
    }).join('');

    document.getElementById('modal-ankuendigungen').hidden = false;
}

// Closing marks all announcements as read
async function closeAnnouncements() {
    document.getElementById('modal-ankuendigungen').hidden = true;

    try {
        await api.post('messages/read-all', undefined, { showErrors: false });
        updateAnnouncementBadge(0);
    } catch (error) {
        console.error('Failed to mark the announcements as read:', error);
    }
}

export async function loadAnnouncementArchive() {
    const container = document.getElementById('ankuendigungen-archiv-list');
    container.innerHTML = `<div class="loading"><div class="spinner"></div><div class="loading-text">${tHtml('ui_portal.announcements_loading')}</div></div>`;

    try {
        const announcements = await api.get('messages/archive', { showErrors: false });

        if (announcements.length === 0) {
            container.innerHTML = `<div class="no-shifts"><div class="no-shifts-icon">📭</div><div>${tHtml('ui_portal.no_announcements')}</div></div>`;
            return;
        }

        container.innerHTML = announcements.map(a => {
            const c = category(a);
            return `
                <div class="ankuendigung-archiv-item announcement-item ${c.cssClass}${a.is_read ? '' : ' is-unread'}">
                    <div class="announcement-head">
                        <span class="announcement-badge">${c.name}</span>
                        <div class="u-flex u-items-center u-gap-8">
                            ${!a.is_read ? '<span class="announcement-unread-dot"></span>' : ''}
                            <span class="announcement-time">${formatDateTime(a.created_at)}</span>
                        </div>
                    </div>
                    <h4 class="announcement-title">${escapeHtml(a.title)}</h4>
                    ${a.body ? `<div class="announcement-body">${escapeHtml(a.body)}</div>` : ''}
                </div>
            `;
        }).join('');

        // Announcements shown in the archive count as read
        announcements.filter(a => !a.is_read).forEach(a => {
            api.post(`messages/${a.id}/read`, undefined, { showErrors: false })
                .catch(e => console.error('Failed to mark the announcement as read:', e));
        });

        setTimeout(() => updateAnnouncementBadge(0), 500);
    } catch (error) {
        if (error.status === 401) return;
        console.error('Failed to load announcements:', error);
        container.innerHTML = `<div class="no-shifts"><div class="no-shifts-icon">⚠️</div><div>${tHtml('ui_portal.announcements_error')}</div></div>`;
    }
}
