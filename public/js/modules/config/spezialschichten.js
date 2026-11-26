/**
 * Settings: weekend and night shift detection
 */

import { api } from '../../core/api.js';
import { data } from '../../core/data.js';
import { showStatus } from './status.js';
import { t } from '../../core/i18n.js';

export async function loadSpecialShiftConfig() {
    try {
        const config = await api.get('settings/shifts');

        document.getElementById('spez-aktiv').checked = config.special_shifts_enabled != 0;
        document.getElementById('spez-we-samstag').checked = config.weekend_saturday == 1;
        document.getElementById('spez-we-sonntag').checked = config.weekend_sunday == 1;
        document.getElementById('spez-we-samstag-ab').value = config.weekend_saturday_from || '';
        document.getElementById('spez-nacht-startet-nach').value = config.night_starts_after || '20:00';
        document.getElementById('spez-nacht-endet-vor').value = config.night_ends_before || '06:00';
    } catch (error) {
        console.error('Failed to load the special shift settings:', error);
    }
}

async function saveSpecialShiftConfig(e) {
    e.preventDefault();

    const config = {
        special_shifts_enabled: document.getElementById('spez-aktiv').checked ? 1 : 0,
        weekend_saturday: document.getElementById('spez-we-samstag').checked ? 1 : 0,
        weekend_sunday: document.getElementById('spez-we-sonntag').checked ? 1 : 0,
        weekend_saturday_from: document.getElementById('spez-we-samstag-ab').value || null,
        night_starts_after: document.getElementById('spez-nacht-startet-nach').value,
        night_ends_before: document.getElementById('spez-nacht-endet-vor').value
    };

    try {
        await api.put('settings/shifts', config, { showErrors: false });
        // The planner shows weekend and night badges according to the new rules
        await loadSpecialShiftConfigData();
        showStatus('spezialschicht-status', 'success', t('ui_settings.settings_saved'));
    } catch (error) {
        console.error('Failed to save the special shift settings:', error);
        showStatus('spezialschicht-status', 'error', error.message || t('ui_settings.settings_save_failed'));
    }
}

export async function loadSpecialShiftConfigData() {
    try {
        data.specialShiftConfig = await api.get('settings/shifts');
    } catch (error) {
        console.error('Failed to load the special shift settings:', error);
    }
}

export function isWeekendShiftClient(date, start_time) {
    if (!data.specialShiftConfig || data.specialShiftConfig.special_shifts_enabled == 0) return false;

    const config = data.specialShiftConfig;
    const weekday = new Date(date + 'T00:00:00').getDay(); // 0 = Sunday, 6 = Saturday

    if (weekday === 6 && config.weekend_saturday == 1) {
        if (config.weekend_saturday_from) {
            return start_time >= config.weekend_saturday_from;
        }
        return true;
    }

    return weekday === 0 && config.weekend_sunday == 1;
}

/** Same as the server-side night shift check; an empty boundary does not apply */
export function isNightShiftClient(start_time, end_time) {
    if (!data.specialShiftConfig || data.specialShiftConfig.special_shifts_enabled == 0) return false;

    const after = data.specialShiftConfig.night_starts_after || '';
    const before = data.specialShiftConfig.night_ends_before || '';
    if (after && start_time >= after) return true;
    // Ends by the boundary: across midnight or entirely after midnight
    const crossesMidnight = end_time < start_time;
    if (before && end_time <= before && (crossesMidnight || start_time < before)) return true;
    // Spans the whole night between both boundaries across midnight (19:00-07:00)
    return !!after && !!before && crossesMidnight && start_time < after && end_time > before;
}

document.getElementById('form-spezialschicht-config')?.addEventListener('submit', saveSpecialShiftConfig);
