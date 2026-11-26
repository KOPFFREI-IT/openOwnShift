/**
 * Status of absences and requests in the interface: the same texts and
 * colors for absences, leave management and portal
 */

import { absenceStatus, escapeHtml } from './utils.js';
import { t } from './i18n.js';

// Colors per status: classes abwesenheit-status-<status> in css/modules/abwesenheiten.css
const STATUS = {
    approved: { text: t('ui_absences.status_approved'), cssClass: 'abwesenheit-status-approved' },
    requested: { text: t('ui_absences.status_requested'), cssClass: 'abwesenheit-status-requested' },
    cancel_requested: { text: t('ui_absences.status_cancel_requested'), cssClass: 'abwesenheit-status-cancel_requested' },
    rejected: { text: t('ui_absences.status_rejected'), cssClass: 'abwesenheit-status-rejected' },
    cancelled: { text: t('ui_absences.status_cancelled'), cssClass: '' }
};

const status = (absence) => {
    const s = absenceStatus(absence);
    return STATUS[s] || { text: s, cssClass: '' };
};

/** Status text of an absence, e.g. "Storno angefragt" */
export function statusText(absence) {
    return status(absence).text;
}

/** Badge with the status of an absence (without status: approved) */
export function statusBadge(absence) {
    const s = status(absence);
    return `<span class="abwesenheit-status ${s.cssClass}">${escapeHtml(s.text)}</span>`;
}
