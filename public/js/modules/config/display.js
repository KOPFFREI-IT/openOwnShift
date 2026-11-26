/**
 * Settings: display view (access, layout, kiosk tokens)
 */

import { api } from '../../core/api.js';
import { showAlert, showConfirm, showPrompt } from '../../ui/dialogs.js';
import { escapeAttr, escapeHtml, copyToClipboard, parseUtc } from '../../core/utils.js';
import { showStatus } from './status.js';
import { t, tHtml } from '../../core/i18n.js';

const MODE_TITLES = {
    'in_house': t('ui_settings.display_mode_in_house'),
    'today': t('ui_settings.display_mode_today'),
    'week': t('ui_settings.display_mode_week')
};

// Form fields and their keys in the display settings
const SELECT_FIELDS = [
    ['display-default-modus', 'default_mode', 'in_house'],
    ['display-theme', 'theme', 'auto'],
    ['display-refresh', 'refresh_interval', '300'],
    ['display-rotation', 'rotation_interval', '0'],
    ['display-auto-scroll', 'auto_scroll', '1'],
    ['display-scroll-speed', 'scroll_speed', '50'],
    ['display-scroll-pause', 'scroll_pause', '3'],
    ['display-abwesende-modus', 'absences_mode', 'names_only']
];
const WIDGETS = [
    ['display-widget-uhr', 'widget_clock'],
    ['display-widget-datum', 'widget_date'],
    ['display-widget-geburtstage', 'widget_birthdays'],
    ['display-widget-feiertag', 'widget_holiday_countdown'],
    ['display-widget-abwesende', 'widget_absences']
];

/**
 * Loads settings and tokens when the sub-tab is opened.
 */
export async function initDisplayConfig() {
    const urlInput = document.getElementById('display-url');
    if (urlInput) {
        urlInput.value = new URL('display.html', window.location.href).href;
    }

    await loadDisplayConfig();
    await loadDisplayTokens();
}

async function loadDisplayConfig() {
    try {
        const config = await api.get('settings/display');

        // Empty field = no PIN (no default that saving would store)
        const pin = document.getElementById('display-pin');
        if (pin) pin.value = config.pin || '';
        const ips = document.getElementById('display-allowed-ips');
        if (ips) ips.value = config.allowed_ips || '';

        for (const [id, key, fallback] of SELECT_FIELDS) {
            const field = document.getElementById(id);
            if (field) field.value = config[key] || fallback;
        }
        for (const [id, key] of WIDGETS) {
            const field = document.getElementById(id);
            if (field) field.checked = config[key] === '1';
        }

        updatePinField();
        updateScrollDetails();
    } catch (error) {
        console.error('Failed to load the display settings:', error);
    }
}

async function saveDisplayAccess(e) {
    e.preventDefault();

    const pin = document.getElementById('display-pin').value;
    const allowedIps = document.getElementById('display-allowed-ips')?.value || '';

    // A PIN is only allowed together with an IP restriction
    if (pin && !allowedIps.trim()) {
        showStatus('display-access-status', 'error',
            t('ui_settings.display_error_pin_needs_ip'));
        return;
    }

    if (pin && !/^\d{6,8}$/.test(pin)) {
        showStatus('display-access-status', 'error', t('ui_settings.display_error_pin_digits'));
        return;
    }

    try {
        await api.put('settings/display', { pin: pin, allowed_ips: allowedIps }, { showErrors: false });
        showStatus('display-access-status', 'success', t('ui_settings.display_access_saved'));
    } catch (error) {
        console.error('Failed to save the display access:', error);
        showStatus('display-access-status', 'error', error.message || t('ui_settings.display_save_failed'));
    }
}

async function saveDisplayConfig(e) {
    e.preventDefault();

    const config = {};
    for (const [id, key] of SELECT_FIELDS) {
        config[key] = document.getElementById(id).value;
    }
    for (const [id, key] of WIDGETS) {
        config[key] = document.getElementById(id).checked ? '1' : '0';
    }

    try {
        await api.put('settings/display', config, { showErrors: false });
        showStatus('display-config-status', 'success', t('ui_settings.display_config_saved'));
    } catch (error) {
        console.error('Failed to save the display settings:', error);
        showStatus('display-config-status', 'error', error.message || t('ui_settings.settings_save_failed'));
    }
}

async function loadDisplayTokens() {
    try {
        renderDisplayTokens(await api.get('display/tokens'));
    } catch (error) {
        console.error('Failed to load the display tokens:', error);
    }
}

function dateFromUtc(ts) {
    const d = ts ? parseUtc(ts) : null;
    return d && !isNaN(d.getTime()) ? d : null;
}

function renderDisplayTokens(tokens) {
    const tbody = document.getElementById('display-tokens-tbody');
    if (!tbody) return;

    if (!tokens || tokens.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="6" class="settings-table-empty">
                    ${tHtml('ui_settings.display_no_tokens')}
                </td>
            </tr>
        `;
        return;
    }

    tbody.innerHTML = tokens.map(token => {
        const modeTitle = MODE_TITLES[token.mode] || token.mode;
        const created = dateFromUtc(token.created_at);
        const lastUsed = dateFromUtc(token.last_used);
        const statusBadge = token.active
            ? `<span class="settings-badge settings-badge-on">${tHtml('ui_settings.display_token_active')}</span>`
            : `<span class="settings-badge settings-badge-off">${tHtml('ui_settings.display_disabled')}</span>`;
        const tokenAttr = escapeAttr(token.id);

        return `
            <tr>
                <td>${escapeHtml(token.name)}</td>
                <td>${escapeHtml(modeTitle)}</td>
                <td>${created ? created.toLocaleDateString('de-DE') : '-'}</td>
                <td>${lastUsed ? lastUsed.toLocaleDateString('de-DE') : tHtml('ui_settings.display_never')}</td>
                <td class="u-text-center">${statusBadge}</td>
                <td class="u-text-right">
                    ${token.active
                        ? `<button type="button" class="btn-secondary btn-small" data-action="token-deaktivieren" data-token="${tokenAttr}" title="${tHtml('ui_settings.display_deactivate')}">${tHtml('ui_settings.display_deactivate')}</button>`
                        : `<button type="button" class="btn-secondary btn-small" data-action="token-aktivieren" data-token="${tokenAttr}" title="${tHtml('ui_settings.display_activate')}">${tHtml('ui_settings.display_activate')}</button>`
                    }
                </td>
            </tr>
        `;
    }).join('');
}

async function createDisplayToken() {
    const name = await showPrompt(t('ui_settings.display_token_name_prompt'));
    if (!name) return;

    try {
        const result = await api.post('display/tokens', { name });

        const copied = await copyToClipboard(result.url);
        if (copied) {
            showAlert(t('ui_settings.display_token_created_copied', { url: result.url }), 'success');
        } else {
            showAlert(t('ui_settings.display_token_created_copy', { url: result.url }), 'success');
        }
        loadDisplayTokens();
    } catch (error) {
        console.error('Failed to create the display token:', error);
        if (!error.alreadyShown) showAlert(t('ui_settings.display_token_create_failed'), 'error');
    }
}

async function deactivateDisplayToken(token) {
    if (!await showConfirm(t('ui_settings.display_token_deactivate_confirm'))) return;

    try {
        await api.delete('display/tokens/' + encodeURIComponent(token));
        loadDisplayTokens();
    } catch (error) {
        console.error('Failed to deactivate the display token:', error);
        if (!error.alreadyShown) showAlert(t('ui_settings.display_deactivate_failed'), 'error');
    }
}

async function activateDisplayToken(token) {
    try {
        await api.put('display/tokens/' + encodeURIComponent(token), { active: 1 });
        loadDisplayTokens();
    } catch (error) {
        console.error('Failed to activate the display token:', error);
        if (!error.alreadyShown) showAlert(t('ui_settings.display_activate_failed'), 'error');
    }
}

const TOKEN_ACTIONS = {
    'token-deaktivieren': deactivateDisplayToken,
    'token-aktivieren': activateDisplayToken
};

// Auto scroll: show the details only while scrolling is enabled
function updateScrollDetails() {
    const autoScroll = document.getElementById('display-auto-scroll');
    const details = document.getElementById('scroll-details');
    if (autoScroll && details) {
        details.hidden = autoScroll.value !== '1';
    }
}

// Enable the PIN field only with an IP restriction
function updatePinField() {
    const ips = document.getElementById('display-allowed-ips');
    const pin = document.getElementById('display-pin');
    if (!ips || !pin) return;

    const hasIps = ips.value.trim().length > 0;
    pin.disabled = !hasIps;
    if (hasIps) {
        pin.placeholder = t('ui_settings.display_pin_placeholder');
    } else {
        pin.value = '';
        pin.placeholder = t('ui_settings.display_pin_needs_ip_placeholder');
    }
}

document.getElementById('btn-copy-display-url')?.addEventListener('click', async () => {
    const url = document.getElementById('display-url').value;
    if (await copyToClipboard(url)) {
        showAlert(t('ui_settings.display_url_copied'), 'success');
    } else {
        showAlert(t('ui_settings.display_url_copy_manually', { url }), 'info');
    }
});
document.getElementById('form-display-access')?.addEventListener('submit', saveDisplayAccess);
document.getElementById('form-display-config')?.addEventListener('submit', saveDisplayConfig);
document.getElementById('display-auto-scroll')?.addEventListener('change', updateScrollDetails);
document.getElementById('display-allowed-ips')?.addEventListener('input', updatePinField);
document.getElementById('btn-display-token-add')?.addEventListener('click', createDisplayToken);
document.getElementById('display-tokens-tbody')?.addEventListener('click', (e) => {
    const button = e.target.closest('[data-action]');
    const action = button && TOKEN_ACTIONS[button.dataset.action];
    if (action) action(button.dataset.token);
});
