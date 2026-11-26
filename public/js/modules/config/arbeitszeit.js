/**
 * Settings: working time rules (breaks, rest period, maximum hours under the ArbZG)
 */

import { api } from '../../core/api.js';
import { showConfirm } from '../../ui/dialogs.js';
import { showStatus } from './status.js';
import { workingTimeRules } from '../../core/data.js';
import { t } from '../../core/i18n.js';

// Loaded rules live in core/data.js, where core/utils.js reads them
const DEFAULTS = { ...workingTimeRules };

// Toggles (setting, field, detail section) and number fields (setting, field) per rule
const TOGGLES = [
    ['breaks_check', 'arbzeit-pausen-aktiv', 'pausen-details'],
    ['rest_period_check', 'arbzeit-ruhezeit-aktiv', 'ruhezeit-details'],
    ['max_daily_hours_check', 'arbzeit-max-tag-aktiv', 'max-tag-details'],
    ['max_weekly_hours_check', 'arbzeit-max-woche-aktiv', 'max-woche-details']
];
const NUMBERS = [
    ['break_after_6h', 'arbzeit-pause-6h'],
    ['break_after_9h', 'arbzeit-pause-9h'],
    ['rest_period_hours', 'arbzeit-ruhezeit-min'],
    ['max_daily_hours', 'arbzeit-max-tag'],
    ['max_weekly_hours', 'arbzeit-max-woche']
];
const FIELDS = new Map([...TOGGLES, ...NUMBERS].map(([key, id]) => [key, id]));

const field = (key) => document.getElementById(FIELDS.get(key));

function fillForm(values) {
    for (const [key] of TOGGLES) field(key).checked = values[key];
    for (const [key] of NUMBERS) field(key).value = values[key];
    toggleWorkingTimeDetails();
}

export async function loadWorkingTimeConfig() {
    try {
        const configs = await api.get('settings/general');

        for (const [key] of TOGGLES) {
            workingTimeRules[key] = configs[key] !== '0';
        }
        // 0 is a valid value (e.g. no break), only missing values fall back to the default
        for (const [key] of NUMBERS) {
            const value = parseInt(configs[key], 10);
            workingTimeRules[key] = Number.isNaN(value) ? DEFAULTS[key] : value;
        }

        if (field('breaks_check')) {
            fillForm(workingTimeRules);
        }
    } catch (error) {
        console.error('Failed to load the working time rules:', error);
    }
}

function toggleWorkingTimeDetails() {
    for (const [key, , detailsId] of TOGGLES) {
        const details = document.getElementById(detailsId);
        details?.classList.toggle('settings-detail-off', !field(key).checked);
    }
}

async function saveWorkingTimeConfig(e) {
    e.preventDefault();

    const configData = {};
    for (const [key] of TOGGLES) configData[key] = field(key).checked ? '1' : '0';
    for (const [key] of NUMBERS) configData[key] = field(key).value;

    try {
        await api.put('settings/general', configData, { showErrors: false });
        await loadWorkingTimeConfig();
        showStatus('arbeitszeit-status', 'success', t('ui_settings.wt_saved'));
    } catch (error) {
        console.error('Failed to save the working time rules:', error);
        showStatus('arbeitszeit-status', 'error', error.message || t('ui_settings.wt_save_failed'));
    }
}

async function resetWorkingTimeConfig() {
    if (!await showConfirm(t('ui_settings.wt_reset_confirm'))) {
        return;
    }

    fillForm(DEFAULTS);
    showStatus('arbeitszeit-status', 'info', t('ui_settings.wt_reset_loaded'), { keepInfo: true });
}

/**
 * Checks whether the configured minimum break is met
 * @param {number} shiftMinutes - length of the shift in minutes
 * @param {number} breakMinutes - total breaks in minutes
 * @returns {Object} { ok: boolean, warning: string|null, minimumBreak: number }
 */
export function validateBreakRequirement(shiftMinutes, breakMinutes) {
    if (!workingTimeRules.breaks_check) {
        return { ok: true, warning: null, minimumBreak: 0 };
    }

    const hours = shiftMinutes / 60;
    let minimumBreak = 0;

    if (hours > 9) {
        minimumBreak = workingTimeRules.break_after_9h;
    } else if (hours > 6) {
        minimumBreak = workingTimeRules.break_after_6h;
    }

    if (breakMinutes < minimumBreak) {
        return {
            ok: false,
            warning: t('ui_settings.wt_break_missing', { hours: hours.toFixed(1), minutes: minimumBreak }),
            minimumBreak,
            met: false
        };
    }

    return {
        ok: true,
        warning: minimumBreak > 0 ? t('ui_settings.wt_break_ok', { minutes: minimumBreak }) : null,
        minimumBreak,
        met: true
    };
}

document.getElementById('form-arbeitszeit-config')?.addEventListener('submit', saveWorkingTimeConfig);
document.getElementById('btn-arbzeit-reset')?.addEventListener('click', resetWorkingTimeConfig);
for (const [key] of TOGGLES) {
    field(key)?.addEventListener('change', toggleWorkingTimeDetails);
}
