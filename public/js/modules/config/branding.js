/**
 * Settings: branding (app name, primary colour, logo, favicon)
 */

import { api } from '../../core/api.js';
import { showConfirm } from '../../ui/dialogs.js';
import { showStatus } from './status.js';
import { setPrimaryColor } from '../../core/branding.js';
import { t } from '../../core/i18n.js';

const DEFAULT_COLOR = '#3b82f6';

const showBrandingStatus = (type, message) => showStatus('branding-status', type, message);
const showLogoStatus = (type, message) => showStatus('logo-upload-status', type, message);

export async function loadBrandingConfig() {
    try {
        const config = await api.get('settings/branding');

        const appName = document.getElementById('branding-app-name');
        if (appName) appName.value = config.app_name || 'OwnShift';
        setColor(config.primary_color || DEFAULT_COLOR);
        const simpleMode = document.getElementById('branding-einfache-ansicht');
        if (simpleMode) simpleMode.checked = !!config.simple_mode;
        const sourceUrl = document.getElementById('branding-quelltext-url');
        if (sourceUrl) sourceUrl.value = config.source_url || '';

        updateLogoPreview(config.app_logo);
        updateBrandingPreview();
    } catch (error) {
        console.error('Failed to load the branding settings:', error);
    }
}

function setColor(color) {
    const picker = document.getElementById('branding-primary-color');
    const hex = document.getElementById('branding-primary-color-hex');
    if (picker) picker.value = color;
    if (hex) hex.value = color;
}

function updateLogoPreview(logoPath) {
    const preview = document.getElementById('logo-preview');
    const placeholder = document.getElementById('logo-placeholder');
    const removeBtn = document.getElementById('logo-remove-btn');
    const previewLogo = document.getElementById('preview-logo');
    const hasLogo = Boolean(logoPath && logoPath.trim());
    const src = hasLogo ? logoPath + '?t=' + Date.now() : ''; // cache busting

    if (preview) {
        if (hasLogo) preview.src = src;
        preview.hidden = !hasLogo;
    }
    if (placeholder) placeholder.hidden = hasLogo;
    if (removeBtn) removeBtn.hidden = !hasLogo;

    // Live preview: empty without a logo
    if (previewLogo) {
        previewLogo.textContent = '';
        if (hasLogo) {
            const img = document.createElement('img');
            img.src = src;
            img.alt = t('common.logo_alt');
            previewLogo.appendChild(img);
        }
    }
}

function updateBrandingPreview() {
    const appName = document.getElementById('branding-app-name')?.value || 'OwnShift';
    const primaryColor = document.getElementById('branding-primary-color')?.value || DEFAULT_COLOR;

    const previewName = document.getElementById('preview-app-name');
    if (previewName) previewName.textContent = appName;

    // Live preview across the whole UI (including the sample button); a colour
    // that is too light appears darkened exactly as it will apply later
    setPrimaryColor(primaryColor);
}

async function saveBrandingConfig(e) {
    e.preventDefault();

    const config = {
        app_name: document.getElementById('branding-app-name').value,
        primary_color: document.getElementById('branding-primary-color').value,
        source_url: document.getElementById('branding-quelltext-url').value.trim(),
        simple_mode: document.getElementById('branding-einfache-ansicht').checked ? 1 : 0
    };

    try {
        await api.put('settings/branding', config, { showErrors: false });
        showBrandingStatus('success', t('ui_settings.branding_saved'));

        setTimeout(() => {
            location.reload();
        }, 2000);
    } catch (error) {
        console.error('Failed to save the branding settings:', error);
        showBrandingStatus('error', error.message || t('ui_settings.branding_save_failed'));
    }
}

async function uploadLogo() {
    const fileInput = document.getElementById('logo-upload');
    const file = fileInput.files?.[0];
    if (!file) {
        showLogoStatus('error', t('ui_settings.branding_choose_file'));
        return;
    }

    if (file.size > 2 * 1024 * 1024) {
        showLogoStatus('error', t('ui_settings.branding_file_too_large'));
        return;
    }

    const allowedTypes = ['image/png', 'image/jpeg', 'image/jpg', 'image/svg+xml', 'image/webp'];
    if (!allowedTypes.includes(file.type)) {
        showLogoStatus('error', t('ui_settings.branding_invalid_format'));
        return;
    }

    const formData = new FormData();
    formData.append('logo', file);

    try {
        showLogoStatus('info', t('ui_settings.branding_logo_uploading'));
        const result = await api.upload('settings/logo', formData);
        updateLogoPreview(result.path);
        showLogoStatus('success', t('ui_settings.branding_logo_uploaded'));
        fileInput.value = '';
    } catch (error) {
        console.error('Logo upload failed:', error);
        // api.upload already shows server errors as a message
        if (error.alreadyShown) {
            document.getElementById('logo-upload-status').hidden = true;
        } else {
            showLogoStatus('error', t('ui_settings.branding_logo_upload_failed'));
        }
    }
}

async function removeLogo() {
    if (!await showConfirm(t('ui_settings.branding_logo_remove_confirm'))) return;

    try {
        await api.delete('settings/logo', null, { showErrors: false });
        updateLogoPreview('');
        showLogoStatus('success', t('ui_settings.branding_logo_removed'));
    } catch (error) {
        console.error('Failed to remove the logo:', error);
        showLogoStatus('error', error.message || t('ui_settings.branding_logo_remove_failed'));
    }
}

async function regenerateFavicon() {
    const btn = document.getElementById('favicon-regenerate-btn');
    const statusDiv = document.getElementById('favicon-status');

    btn.disabled = true;
    btn.textContent = t('ui_settings.branding_favicon_generating');

    try {
        const response = await api.post('settings/favicon', null, { showErrors: false });

        if (statusDiv) {
            statusDiv.classList.add('favicon-status-ok');
            statusDiv.classList.remove('favicon-status-error');
            statusDiv.hidden = false;
            statusDiv.textContent = t('ui_settings.branding_favicon_success', { message: response.message || t('ui_settings.branding_favicon_generated') });
        }

        // Bypass the browser cache for the favicon
        const link = document.querySelector("link[rel*='icon']") || document.createElement('link');
        link.rel = 'icon';
        link.href = 'favicon.ico?v=' + Date.now();
        document.head.appendChild(link);
    } catch (error) {
        console.error('Favicon generation failed:', error);
        if (statusDiv) {
            statusDiv.classList.add('favicon-status-error');
            statusDiv.classList.remove('favicon-status-ok');
            statusDiv.hidden = false;
            statusDiv.textContent = t('ui_settings.branding_favicon_error', { error: error.message || t('ui_settings.branding_favicon_failed') });
        }
    } finally {
        btn.disabled = false;
        btn.textContent = t('ui_settings.branding_favicon_regenerate');
    }
}

// Keep colour picker and hex field in sync
function syncColorInputs(source) {
    const colorPicker = document.getElementById('branding-primary-color');
    const hexInput = document.getElementById('branding-primary-color-hex');

    if (source === 'picker') {
        hexInput.value = colorPicker.value;
    } else if (/^#[0-9A-Fa-f]{6}$/.test(hexInput.value)) {
        colorPicker.value = hexInput.value;
    }

    updateBrandingPreview();
}

function resetPrimaryColor() {
    setColor(DEFAULT_COLOR);
    updateBrandingPreview();
}

document.getElementById('form-branding-config')?.addEventListener('submit', saveBrandingConfig);
document.getElementById('branding-primary-color')?.addEventListener('input', () => syncColorInputs('picker'));
const hexField = document.getElementById('branding-primary-color-hex');
hexField?.addEventListener('input', () => syncColorInputs('hex'));
hexField?.addEventListener('blur', () => syncColorInputs('hex'));
document.getElementById('branding-reset-color')?.addEventListener('click', resetPrimaryColor);
document.getElementById('branding-app-name')?.addEventListener('input', updateBrandingPreview);
document.getElementById('logo-upload-btn')?.addEventListener('click', () => document.getElementById('logo-upload').click());
document.getElementById('logo-upload')?.addEventListener('change', uploadLogo);
document.getElementById('logo-remove-btn')?.addEventListener('click', removeLogo);
document.getElementById('favicon-regenerate-btn')?.addEventListener('click', regenerateFavicon);
