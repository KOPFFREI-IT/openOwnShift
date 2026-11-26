/**
 * Two-factor authentication of the own account: show the status, set up,
 * regenerate backup codes and disable. Planning ("my account") and the
 * employee portal (profile) use the same module; it creates the dialogs
 * itself on the first call. js/lib/qrcode.min.js draws the QR code.
 */

import { api } from '../core/api.js';
import { escapeHtml, copyToClipboard, showText } from '../core/utils.js';
import { showAlert, showNotification } from './dialogs.js';
import { t, tHtml } from '../core/i18n.js';

// The dialogs show errors themselves in the matching status field
const SILENT = { showErrors: false };

const CLOSE_BUTTON = `<button type="button" class="modal-close konto-schliessen" data-tf-action="schliessen" aria-label="${tHtml('ui_app.close')}">&times;</button>`;
// Input fields carry form-input (portal style); in planning .form-group applies
const STATUS_FIELD = (id) => `<div id="${id}" class="konto-status konto-status-fehler" role="alert" hidden></div>`;
const CODE_FIELDS = (prefix) => `
    <div class="form-group u-mb-12">
        <label for="${prefix}-password">${tHtml('ui_app.tf_password')}</label>
        <input type="password" id="${prefix}-password" class="form-input" required placeholder="${tHtml('ui_app.tf_password_placeholder')}" autocomplete="current-password">
    </div>
    <div class="form-group u-mb-16">
        <label for="${prefix}-code">${tHtml('ui_app.tf_code_label')}</label>
        <input type="text" id="${prefix}-code" class="form-input" required inputmode="numeric" autocomplete="one-time-code" placeholder="123456">
    </div>`;

const MARKUP = `
<div id="zf-einrichten" class="modal konto-modal" hidden>
    <div class="modal-content zf-dialog zf-dialog-einrichten">
        <div class="modal-header konto-kopf">
            <h3>${tHtml('ui_app.tf_setup_title')}</h3>
            ${CLOSE_BUTTON}
        </div>
        <div class="modal-body">
            <p class="zf-hinweis u-mb-16">
                ${tHtml('ui_app.tf_scan_hint')}
            </p>
            <div class="zf-qr-rahmen">
                <div id="zf-qr-code"></div>
            </div>
            <div class="zf-schluessel-kasten">
                <p class="u-muted u-text-12 u-mb-8">${tHtml('ui_app.tf_manual_key')}</p>
                <code id="zf-schluessel"></code>
            </div>
            <form id="zf-einrichten-form">
                <div class="form-group u-mb-16">
                    <label for="zf-einrichten-password">${tHtml('ui_app.tf_your_password')}</label>
                    <input type="password" id="zf-einrichten-password" class="form-input" required autocomplete="current-password">
                </div>
                <div class="form-group u-mb-16">
                    <label for="zf-einrichten-code">${tHtml('ui_app.tf_confirm_code')}</label>
                    <input type="text" id="zf-einrichten-code" class="form-input zf-code-eingabe" required placeholder="${tHtml('ui_app.tf_code_placeholder')}" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6">
                </div>
                <button type="submit" class="btn-primary u-w-full">${tHtml('ui_app.tf_activate')}</button>
            </form>
            ${STATUS_FIELD('zf-einrichten-status')}
        </div>
    </div>
</div>

<div id="zf-backup-codes" class="modal konto-modal" hidden>
    <div class="modal-content zf-dialog">
        <div class="modal-header">
            <h3 class="konto-titel">${tHtml('ui_app.tf_backup_codes_title')}</h3>
        </div>
        <div class="modal-body">
            <div class="zf-warnung">
                <p>
                    <strong>${tHtml('ui_app.tf_important')}</strong> ${tHtml('ui_app.tf_backup_codes_hint')}
                </p>
            </div>
            <div id="zf-backup-codes-liste" class="zf-codes"></div>
            <div class="u-flex u-gap-10">
                <button type="button" data-tf-action="codes-kopieren" class="btn-secondary u-grow">${tHtml('ui_app.tf_copy_codes')}</button>
                <button type="button" data-tf-action="fertig" class="btn-primary u-grow">${tHtml('ui_app.tf_done')}</button>
            </div>
        </div>
    </div>
</div>

<div id="zf-codes-neu" class="modal konto-modal" hidden>
    <div class="modal-content zf-dialog-schmal">
        <div class="modal-header konto-kopf">
            <h3>${tHtml('ui_app.tf_new_codes_title')}</h3>
            ${CLOSE_BUTTON}
        </div>
        <div class="modal-body">
            <p class="u-text-13 u-mb-16">${tHtml('ui_app.tf_new_codes_hint')}</p>
            <form id="zf-codes-neu-form">
                ${CODE_FIELDS('zf-codes-neu')}
                <button type="submit" class="btn-primary u-w-full">${tHtml('ui_app.tf_new_codes_submit')}</button>
            </form>
            ${STATUS_FIELD('zf-codes-neu-status')}
        </div>
    </div>
</div>

<div id="zf-abschalten" class="modal konto-modal" hidden>
    <div class="modal-content zf-dialog-schmal">
        <div class="modal-header konto-kopf">
            <h3>${tHtml('ui_app.tf_disable')}</h3>
            ${CLOSE_BUTTON}
        </div>
        <div class="modal-body">
            <div class="zf-warnung zf-warnung-gefahr">
                <p>
                    <strong>${tHtml('ui_app.tf_warning')}</strong> ${tHtml('ui_app.tf_disable_warning')}
                </p>
            </div>
            <form id="zf-abschalten-form">
                ${CODE_FIELDS('zf-abschalten')}
                <button type="submit" class="zf-abschalten-knopf">${tHtml('ui_app.tf_disable')}</button>
            </form>
            ${STATUS_FIELD('zf-abschalten-status')}
        </div>
    </div>
</div>`;

// The backup codes close only through "done" (not by Escape, × or the
// background), so nobody clicks them away unsaved by accident
const DIALOGS = ['zf-einrichten', 'zf-backup-codes', 'zf-codes-neu', 'zf-abschalten'];

// Container of the status where the module was shown last
let container = null;
let setupSecret = null;
let backupCodes = [];

const el = (id) => document.getElementById(id);
// ui/modale.js handles focus and Escape
const show = (id) => {
    el(id).hidden = false;
};
const hide = (id) => {
    el(id).hidden = true;
};

/**
 * Shows the 2FA status with the matching buttons in the container
 * @param {HTMLElement} target
 */
export async function showTwoFactor(target) {
    ensureMarkup();
    container = target;
    if (!target.dataset.tfBound) {
        target.dataset.tfBound = '1';
        target.addEventListener('click', (e) => {
            const button = e.target.closest('[data-tf-action]');
            if (button) ACTIONS[button.dataset.tfAction]?.();
        });
    }
    await loadStatus();
}

async function loadStatus() {
    if (!container) return;
    try {
        const data = await api.get('auth/2fa/status', SILENT);
        container.innerHTML = data.enabled ? `
            <p class="u-mb-12"><span class="zf-status zf-status-an">${tHtml('ui_app.tf_enabled')}</span></p>
            <p class="zf-hinweis u-mb-12">
                ${tHtml('ui_app.tf_enabled_hint')}
            </p>
            <p class="u-text-13 u-mb-16">
                <strong>${tHtml('ui_app.tf_remaining_codes')}</strong> ${escapeHtml(data.backup_codes_count)}
            </p>
            <div class="u-flex u-gap-10 u-wrap">
                <button type="button" data-tf-action="codes-neu" class="btn-secondary u-text-13">${tHtml('ui_app.tf_regenerate_codes')}</button>
                <button type="button" data-tf-action="abschalten" class="zf-abschalten-start">${tHtml('ui_app.tf_disable')}</button>
            </div>` : `
            <p class="u-mb-12"><span class="zf-status">${tHtml('ui_app.tf_not_enabled')}</span></p>
            <p class="zf-hinweis u-mb-16">
                ${tHtml('ui_app.tf_not_enabled_hint')}
            </p>
            <button type="button" data-tf-action="einrichten" class="btn-primary u-text-13">${tHtml('ui_app.tf_setup_title')}</button>`;
    } catch (error) {
        console.error('Failed to load the 2FA status:', error);
        container.innerHTML = `<p class="zf-fehler u-text-13">${tHtml('ui_app.tf_status_failed')}</p>`;
    }
}

async function startSetup() {
    let data;
    try {
        data = await api.post('auth/2fa/setup', undefined, SILENT);
    } catch (error) {
        console.error('Failed to start the 2FA setup:', error);
        showAlert(error.details?.message || t('ui_app.tf_setup_failed'));
        return;
    }
    setupSecret = data.secret;
    el('zf-schluessel').textContent = data.secret;

    const qr = el('zf-qr-code');
    qr.innerHTML = '';
    if (window.QRCode) {
        new window.QRCode(qr, {
            text: data.provisioning_uri,
            width: 256,
            height: 256,
            correctLevel: window.QRCode.CorrectLevel.L,
            // SVG instead of a table: the table colors every cell through a style attribute, which the CSP forbids
            useSVG: true
        });
    } else {
        qr.innerHTML = `<p class="zf-fehler">${tHtml('ui_app.tf_qr_failed')}</p>`;
    }

    el('zf-einrichten-form').reset();
    el('zf-einrichten-status').hidden = true;
    show('zf-einrichten');
    el('zf-einrichten-password').focus();
}

async function confirmSetup(e) {
    e.preventDefault();
    const codeField = el('zf-einrichten-code');
    try {
        const data = await api.post('auth/2fa/verify-setup', {
            secret: setupSecret,
            code: codeField.value.trim(),
            password: el('zf-einrichten-password').value
        }, SILENT);
        closeDialog('zf-einrichten');
        showBackupCodes(data.backup_codes);
        loadStatus();
    } catch (error) {
        console.error('2FA confirmation failed:', error);
        showText(el('zf-einrichten-status'), error.details?.message || t('ui_app.tf_invalid_code'));
        codeField.value = '';
        codeField.focus();
    }
}

function showBackupCodes(codes) {
    backupCodes = codes;
    el('zf-backup-codes-liste').innerHTML = codes.map(code => `
        <div class="zf-code">${escapeHtml(code)}</div>
    `).join('');
    show('zf-backup-codes');
    el('zf-backup-codes').querySelector('[data-tf-action="codes-kopieren"]').focus();
}

async function copyCodes() {
    if (await copyToClipboard(backupCodes.join('\n'))) {
        showNotification(t('ui_app.tf_codes_copied'), 'success');
    } else {
        showAlert(t('ui_app.tf_copy_failed'));
    }
}

function openWithCode(id) {
    el(`${id}-form`).reset();
    el(`${id}-status`).hidden = true;
    show(id);
    el(`${id}-password`).focus();
}

async function regenerateCodes(e) {
    e.preventDefault();
    try {
        const data = await api.post('auth/2fa/regenerate-backup-codes', {
            password: el('zf-codes-neu-password').value,
            code: el('zf-codes-neu-code').value.trim()
        }, SILENT);
        closeDialog('zf-codes-neu');
        showBackupCodes(data.backup_codes);
        loadStatus();
    } catch (error) {
        console.error('Failed to regenerate the backup codes:', error);
        showText(el('zf-codes-neu-status'), error.details?.message || t('ui_app.tf_regenerate_failed'));
    }
}

async function disable(e) {
    e.preventDefault();
    try {
        await api.post('auth/2fa/disable', {
            password: el('zf-abschalten-password').value,
            code: el('zf-abschalten-code').value.trim()
        }, SILENT);
        closeDialog('zf-abschalten');
        loadStatus();
        showNotification(t('ui_app.tf_disabled'), 'success');
    } catch (error) {
        console.error('Failed to disable 2FA:', error);
        showText(el('zf-abschalten-status'), error.details?.message || t('ui_app.tf_disable_failed'));
    }
}

function closeDialog(id) {
    hide(id);
    if (id === 'zf-einrichten') {
        setupSecret = null;
        el('zf-einrichten-form').reset();
    }
    if (id === 'zf-backup-codes') backupCodes = [];
}

const ACTIONS = {
    'einrichten': startSetup,
    'codes-neu': () => openWithCode('zf-codes-neu'),
    'abschalten': () => openWithCode('zf-abschalten'),
    'codes-kopieren': copyCodes,
    'fertig': () => closeDialog('zf-backup-codes')
};

/** Creates the dialogs on the first call */
function ensureMarkup() {
    if (el('zf-einrichten')) return;
    document.body.insertAdjacentHTML('beforeend', MARKUP);
    el('zf-einrichten-form').addEventListener('submit', confirmSetup);
    el('zf-codes-neu-form').addEventListener('submit', regenerateCodes);
    el('zf-abschalten-form').addEventListener('submit', disable);
    for (const id of DIALOGS) {
        el(id).addEventListener('click', (e) => {
            // A click on the background or "close" closes the dialog
            const button = e.target.closest('[data-tf-action]');
            const backdrop = e.target === e.currentTarget && id !== 'zf-backup-codes';
            if (backdrop || button?.dataset.tfAction === 'schliessen') {
                closeDialog(id);
            } else if (button) {
                ACTIONS[button.dataset.tfAction]?.();
            }
        });
    }
}
