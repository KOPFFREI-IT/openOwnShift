/**
 * Directory protection check
 *
 * Database, backups, logs and keys live outside the web root or are blocked
 * via .htaccess. If the web server ignores .htaccess (no Apache,
 * AllowOverride None), they would be reachable without anyone noticing.
 * Admins therefore see a warning after login when the probe file
 * data/schutz-pruefung.txt is served. It deliberately has no leading dot:
 * most servers block .htaccess itself even when they ignore its contents.
 */

import { showAlert } from '../ui/dialogs.js';
import { t } from '../core/i18n.js';

const CHECKED_KEY = 'ownshift_verzeichnisschutz_geprueft';

/** Whether the server serves the probe file in the data directory (next to or above the web root) */
async function probeFileReachable() {
    for (const path of ['data/schutz-pruefung.txt', '../data/schutz-pruefung.txt']) {
        try {
            const response = await fetch(new URL(path, location.href), { cache: 'no-store' });
            // Only the probe file's content counts, not any page answering with 200
            if (response.ok && (await response.text()).startsWith('OwnShift-Schutzpruefung')) {
                return true;
            }
        } catch {
            // Unreachable means protected here
        }
    }
    return false;
}

/** Check once per browser session and warn when the data directory is exposed */
export async function checkDirectoryProtection() {
    try {
        if (sessionStorage.getItem(CHECKED_KEY)) return;
        sessionStorage.setItem(CHECKED_KEY, '1');
    } catch {
        // Without session storage the check runs on every start
    }
    if (await probeFileReachable()) {
        await showAlert(t('ui_settings.directory_protection_warning'));
    }
}
