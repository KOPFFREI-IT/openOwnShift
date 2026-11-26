/**
 * Settings: navigation between the sub-tabs. Opening a sub-tab loads its
 * data; data cleanup and audit log are loaded lazily.
 */

import { initDisplayConfig } from './display.js';
import { loadWorkingTimeConfig } from './arbeitszeit.js';
import { loadBrandingConfig } from './branding.js';
import { loadSecurity } from './sicherheit.js';
import { loadSpecialShiftConfig } from './spezialschichten.js';
import './backup.js';

const ON_OPEN = {
    schichten: loadSpecialShiftConfig,
    display: initDisplayConfig,
    arbeitszeit: loadWorkingTimeConfig,
    branding: loadBrandingConfig,
    sicherheit: loadSecurity,
    datenpflege: () => import('../data-cleanup/data-cleanup.js')
        .then(mod => mod.initDataCleanup())
        .catch(err => console.error('Failed to load the data cleanup module:', err)),
    protokoll: () => import('../audit-log/audit-log.js')
        .then(mod => mod.initAuditLog())
        .catch(err => console.error('Failed to load the audit log module:', err))
};

function showSubtab(tab) {
    const target = tab.dataset.subtab;

    document.querySelectorAll('.settings-subtab').forEach(t => {
        t.classList.toggle('active', t === tab);
    });

    document.querySelectorAll('.settings-subtab-content').forEach(content => {
        content.hidden = content.id !== 'settings-subtab-' + target;
    });

    ON_OPEN[target]?.();
}

document.querySelector('.settings-subtabs')?.addEventListener('click', (e) => {
    const tab = e.target.closest('.settings-subtab');
    if (tab) showSubtab(tab);
});
