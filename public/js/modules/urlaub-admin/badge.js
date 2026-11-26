/**
 * Leave management: number of open requests (requests and cancellation
 * requests) in the header and on the tab
 */

import { api } from '../../core/api.js';

export async function updateLeaveBadge() {
    let count = 0;
    try {
        count = (await api.get('/leave/admin/count')).count || 0;
    } catch {
        return; // e.g. no permission
    }
    for (const id of ['header-urlaub-badge', 'urlaub-badge']) {
        const badge = document.getElementById(id);
        if (badge) {
            badge.textContent = count > 99 ? '99+' : count;
            badge.hidden = count <= 0;
        }
    }
}
