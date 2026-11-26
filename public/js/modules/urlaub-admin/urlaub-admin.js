/**
 * Leave admin module
 * Entry of the leave management: tab switching and initialising the
 * sub-modules (requests, allowances, blackouts, company holidays, settings,
 * absence types, special leave reasons).
 */

import { refreshRequests, initOpenRequests, loadOpenRequests } from './antraege.js';
import { initDecidedRequests, loadDecidedRequests } from './bearbeitete.js';
import { initAllowances, loadAllowances } from './kontingente.js';
import { initBlackouts, loadBlackouts } from './sperren.js';
import { initCompanyHolidays, loadCompanyHolidays } from './betriebsferien.js';
import { initLeaveSettings, loadLeaveSettings } from './einstellungen.js';
import { initAbsenceTypes, loadAbsenceTypesConfig } from './abwesenheitstypen.js';
import { initSpecialLeaveReasons, loadSpecialLeaveReasons } from './sonderurlaub-gruende.js';

let initialized = false;

/** First opening of the tab: register listeners and load requests */
export async function initLeaveAdmin() {
    if (!initialized) {
        initialized = true;

        // Fill the year selects before the first load
        initAllowances();
        initDecidedRequests();
        initOpenRequests();
        initBlackouts();
        initCompanyHolidays();
        initLeaveSettings();
        initAbsenceTypes();
        initSpecialLeaveReasons();

        document.querySelectorAll('[data-urlaub-tab]').forEach(btn => {
            btn.addEventListener('click', () => switchTab(btn.dataset.urlaubTab));
        });
    }

    await refreshRequests();
}

/** Later openings of the tab: reload requests and badge */
export const refreshLeaveAdmin = refreshRequests;

async function switchTab(tab) {
    document.querySelectorAll('[data-urlaub-tab]').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.urlaubTab === tab);
    });
    document.querySelectorAll('.urlaub-tab-content').forEach(content => {
        content.hidden = content.dataset.urlaubContent !== tab;
    });

    switch (tab) {
        case 'antraege':
            await loadOpenRequests();
            await loadDecidedRequests();
            break;
        case 'kontingente':
            await loadAllowances();
            break;
        case 'sperren':
            await loadBlackouts();
            break;
        case 'betriebsferien':
            await loadCompanyHolidays();
            break;
        case 'einstellungen':
            await loadLeaveSettings();
            await loadAbsenceTypesConfig();
            await loadSpecialLeaveReasons();
            break;
    }
}
