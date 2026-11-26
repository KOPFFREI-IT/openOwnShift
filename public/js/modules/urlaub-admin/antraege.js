/**
 * Leave management: approve or reject open requests and cancellations
 */

import { api } from '../../core/api.js';
import { t, tHtml } from '../../core/i18n.js';
import { escapeAttr, escapeHtml, formatDate, formatDateTime, withUnit, safeColor } from '../../core/utils.js';
import { showAlert, showConfirm, showPrompt } from '../../ui/dialogs.js';
import { delegate, showNotification } from './gemeinsam.js';
import { loadDecidedRequests } from './bearbeitete.js';
import { loadTeamOverview, switchTeamRange } from './team-uebersicht.js';
import { updateLeaveBadge } from './badge.js';
import { readableColor } from '../../core/branding.js';

/** Extra details of a request: half days, special leave reason with proof, substitute */
function requestDetails(request) {
    const parts = [];
    if (Number(request.half_day_start)) parts.push(tHtml('ui_leave.first_day_half'));
    if (Number(request.half_day_end)) parts.push(tHtml('ui_leave.last_day_half'));
    if (request.special_leave_reason) {
        parts.push(tHtml('ui_leave.reason', { reason: request.special_leave_reason })
            + (Number(request.requires_proof) ? ` ${tHtml('ui_leave.proof_required')}` : ''));
    }
    if (request.substitute_name) parts.push(tHtml('ui_leave.substitute', { name: request.substitute_name }));
    return parts.length ? `<div class="u-text-13 u-secondary u-mt-4">${parts.join(' • ')}</div>` : '';
}

/** Registers the buttons of the request cards (once, by delegation) */
export function initOpenRequests() {
    const container = document.getElementById('offene-antraege-container');
    delegate(container, 'click', (target) => {
        const id = target.dataset.antragId;
        switch (target.dataset.action) {
            case 'genehmigen': approveRequest(id); break;
            case 'ablehnen': rejectRequest(id); break;
            case 'storno-genehmigen': approveCancellation(id); break;
            case 'storno-ablehnen': rejectCancellation(id); break;
        }
    });
    delegate(container, 'change', (target) => {
        if (target.dataset.action === 'team-zeitraum') switchTeamRange(target);
    });
}

export async function loadOpenRequests() {
    try {
        // Normal and cancellation requests of all types (otherwise e.g. special
        // leave requests would stay invisible although the header badge counts them)
        const requests = await api.get('/leave/admin/requests?status=requested,cancel_requested');
        renderOpenRequests(requests);
    } catch (error) {
        console.error('[LeaveAdmin] Failed to load requests:', error);
        document.getElementById('offene-antraege-container').innerHTML =
            `<div class="u-danger">${tHtml('ui_leave.load_failed')}</div>`;
    }
}

function renderOpenRequests(requests) {
    const container = document.getElementById('offene-antraege-container');
    if (!container) return;

    if (requests.length === 0) {
        container.innerHTML = `<div class="urlaub-empty">${tHtml('ui_leave.no_open_requests')}</div>`;
        return;
    }

    let html = '<div class="u-grid u-gap-16">';

    requests.forEach(request => {
        const fromDate = formatDate(request.start_date);
        const toDate = formatDate(request.end_date);
        const isCancellation = request.status === 'cancel_requested';
        const id = escapeAttr(request.id);
        // Own request that the setting leave.self_approval keeps for a second person
        const lockHintId = `antrag-gesperrt-${id}`;
        const locked = request.can_decide === false ? ` disabled aria-describedby="${lockHintId}"` : '';

        html += `
            <div class="urlaub-antrag${isCancellation ? ' urlaub-antrag-storno' : ''}">
                <div class="urlaub-antrag-kopf">
                    <div class="u-grow">
                        <div class="u-flex u-items-center u-gap-12 u-mb-4">
                            <div class="urlaub-antrag-name">${escapeHtml(request.employee_name || t('ui_leave.employee'))}</div>
                            <div class="urlaub-pill urlaub-pill-warning">
                                ${isCancellation ? tHtml('ui_leave.status_cancellation') : tHtml('ui_leave.status_open')}
                            </div>
                            ${request.type_name ? `<div class="urlaub-pill" data-style-background-color="${escapeAttr(readableColor(safeColor(request.type_color)))}">
                                ${escapeHtml(request.type_name)}
                            </div>` : ''}
                        </div>
                        <div class="u-text-14 u-secondary u-mb-4">
                            <strong>${fromDate} - ${toDate}</strong> • ${withUnit(request.days, tHtml('ui_leave.day'), tHtml('ui_leave.days'))}
                        </div>
                        ${requestDetails(request)}
                        ${request.note ? `<div class="urlaub-antrag-notiz">"${escapeHtml(request.note)}"</div>` : ''}
                        ${request.cancellation_reason ? `<div class="u-text-13 urlaub-warn-text u-mt-4"><strong>${tHtml('ui_leave.cancellation_reason_label')}</strong> ${escapeHtml(request.cancellation_reason)}</div>` : ''}
                        ${request.requested_at ? `<div class="u-text-12 u-muted u-mt-4">
                            ${tHtml('ui_leave.requested_at', { time: formatDateTime(request.requested_at) })}
                        </div>` : ''}
                    </div>
                    <div class="urlaub-antrag-knoepfe">
                        ${isCancellation ? `
                            <button class="btn-success btn-small" data-action="storno-genehmigen" data-antrag-id="${id}"${locked}>
                                ${tHtml('ui_leave.cancellation_approve')}
                            </button>
                            <button class="btn-secondary btn-small" data-action="storno-ablehnen" data-antrag-id="${id}"${locked}>
                                ${tHtml('ui_leave.cancellation_reject')}
                            </button>
                        ` : `
                            <button class="btn-success btn-small" data-action="genehmigen" data-antrag-id="${id}"${locked}>
                                ${tHtml('ui_leave.approve')}
                            </button>
                            <button class="btn-secondary btn-small" data-action="ablehnen" data-antrag-id="${id}"${locked}>
                                ${tHtml('ui_leave.reject')}
                            </button>
                        `}
                        ${request.can_decide === false ? `<p id="${lockHintId}" class="urlaub-antrag-sperre u-text-12 u-muted">${tHtml('ui_leave.self_approval_blocked')}</p>` : ''}
                    </div>
                </div>
                <div id="bereich-uebersicht-${id}" class="bereich-uebersicht" data-antrag-id="${id}" data-employee-id="${escapeAttr(request.employee_id)}" data-von="${escapeAttr(request.start_date)}" data-bis="${escapeAttr(request.end_date)}"></div>
            </div>
        `;
    });

    html += '</div>';
    container.innerHTML = html;

    // Load the team overviews right away
    container.querySelectorAll('.bereich-uebersicht').forEach(loadTeamOverview);
}

/** After a decision: reload open and decided requests and the counter on the tab */
export async function refreshRequests() {
    await loadOpenRequests();
    await loadDecidedRequests();
    await updateLeaveBadge();
}

/**
 * Reports a failed decision. If someone else decided the request meanwhile
 * (409), with the server's message and reloaded lists.
 */
async function decisionFailed(error, key) {
    if (error.status === 409) {
        await showAlert(error.error || t('ui_leave.request_already_decided'));
        await refreshRequests();
        return;
    }
    if (!error.alreadyShown) showNotification(t(key, { detail: error.error || error.message }), 'error');
}

async function approveRequest(id) {
    if (!await showConfirm(t('ui_leave.approve_confirm'))) return;

    try {
        const result = await api.post(`/leave/admin/requests/${id}/approve`);

        if (result.warning && result.warning.kind === 'shift_conflict') {
            const warning = result.warning;
            const weekList = warning.affected_weeks.join(', ');

            showAlert(t('ui_leave.shift_conflict_alert', {
                message: warning.message, weeks: weekList, count: warning.shift_count
            }));

            showNotification(
                t('ui_leave.approved_with_shift_conflict', { count: warning.shift_count, weeks: weekList }),
                'warning'
            );
        } else {
            showNotification(t('ui_leave.request_approved'), 'success');
        }

        if (result.allowance_warning) {
            showNotification(`⚠️ ${result.allowance_warning.message}`, 'warning');
        }

        await refreshRequests();
    } catch (error) {
        await decisionFailed(error, 'ui_leave.approve_error');
    }
}

async function rejectRequest(id) {
    const reason = await showPrompt(t('ui_leave.reject_reason_prompt'));
    if (reason === null) return; // cancelled

    try {
        await api.post(`/leave/admin/requests/${id}/reject`, { reason: reason });
        showNotification(t('ui_leave.request_rejected'), 'success');
        await refreshRequests();
    } catch (error) {
        await decisionFailed(error, 'ui_leave.reject_error');
    }
}

async function approveCancellation(id) {
    if (!await showConfirm(t('ui_leave.cancellation_approve_confirm'))) return;

    try {
        const response = await api.post(`/leave/admin/requests/${id}/cancel-approve`);
        showNotification(response.message || t('ui_leave.cancellation_approved'), 'success');
        await refreshRequests();
    } catch (error) {
        await decisionFailed(error, 'ui_leave.cancellation_approve_error');
    }
}

async function rejectCancellation(id) {
    const reason = await showPrompt(t('ui_leave.cancellation_reject_reason_prompt'));
    if (reason === null) return; // cancelled

    try {
        await api.post(`/leave/admin/requests/${id}/cancel-reject`, { reason: reason });
        showNotification(t('ui_leave.cancellation_rejected'), 'success');
        await refreshRequests();
    } catch (error) {
        await decisionFailed(error, 'ui_leave.cancellation_reject_error');
    }
}
