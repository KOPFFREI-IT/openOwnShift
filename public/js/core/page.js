/**
 * Shared parts of the single pages before sign-in (login, reset password):
 * loading the branding and the message above the form.
 */

import { responseData } from './api.js';
import { setPrimaryColor, showLogo, showSourceLink } from './branding.js';
import { t } from './i18n.js';

/**
 * Name, logo and color of the company from the settings, plus the link to the
 * source code; the window title names it through `titleKey` ({name})
 * @returns {Promise<object|null>} the branding, null if it could not be loaded
 */
export async function loadPageBranding(titleKey) {
    try {
        const response = await fetch('api.php/settings/branding');
        if (response.ok) {
            const branding = responseData(await response.json());
            if (branding.app_name) {
                document.getElementById('app-name').textContent = branding.app_name;
                document.title = t(titleKey, { name: branding.app_name });
            }
            showLogo(document.getElementById('app-logo'), branding.app_logo);
            showSourceLink(branding.source_url);
            if (branding.primary_color) {
                setPrimaryColor(branding.primary_color);
            }
            return branding;
        }
    } catch (error) {
        console.error('Failed to load branding:', error);
    }
    return null;
}

/** Message above the form ('error' or 'success') */
export function showPageAlert(element, message, type) {
    element.textContent = message;
    element.className = `alert alert-${type}`;
    element.hidden = false;
}
