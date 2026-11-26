/**
 * Installation warnings for admins (GET system/warnings), for example an
 * encryption key that went missing after an update or a move to a new
 * server. Shown once per browser session after sign-in.
 */

import { api } from '../core/api.js';
import { showAlert } from '../ui/dialogs.js';

const CHECKED_KEY = 'ownshift_system_warnings_checked';

export async function checkSystemWarnings() {
    try {
        if (sessionStorage.getItem(CHECKED_KEY)) return;
        sessionStorage.setItem(CHECKED_KEY, '1');
    } catch {
        // Without session storage the check runs on every start
    }
    let warnings;
    try {
        warnings = await api.get('system/warnings', { showErrors: false });
    } catch {
        return;
    }
    for (const warning of warnings || []) {
        await showAlert(warning.message);
    }
}
