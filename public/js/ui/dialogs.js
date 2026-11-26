/**
 * App dialogs: notice, question, input, warning, block, info and choice, plus
 * short toasts. Planning and employee portal use the same dialogs (styles in
 * css/components/dialoge.css); the module creates the markup itself on the
 * first call.
 */

import { escapeHtml } from '../core/utils.js';
import { t, tHtml } from '../core/i18n.js';
import { initDialogs, registerDialog } from './modale.js';

const MARKUP = `
<div id="custom-alert" class="custom-dialog" role="alertdialog" aria-modal="true">
    <div class="custom-dialog-content">
        <div class="custom-dialog-icon">ℹ️</div>
        <div class="custom-dialog-message" id="custom-alert-message"></div>
        <div class="custom-dialog-actions">
            <button type="button" id="custom-alert-ok" class="btn-primary">${tHtml('ui_app.ok')}</button>
        </div>
    </div>
</div>
<div id="custom-confirm" class="custom-dialog" role="alertdialog" aria-modal="true">
    <div class="custom-dialog-content">
        <div class="custom-dialog-icon">❓</div>
        <div class="custom-dialog-message" id="custom-confirm-message"></div>
        <div class="custom-dialog-actions">
            <button type="button" id="custom-confirm-cancel" class="btn-secondary">${tHtml('ui_app.cancel')}</button>
            <button type="button" id="custom-confirm-ok" class="btn-primary">${tHtml('ui_app.ok')}</button>
        </div>
    </div>
</div>
<div id="custom-prompt" class="custom-dialog" role="dialog" aria-modal="true">
    <div class="custom-dialog-content">
        <div class="custom-dialog-message" id="custom-prompt-message"></div>
        <input type="text" id="custom-prompt-input" class="custom-prompt-input" autocomplete="off" aria-labelledby="custom-prompt-message">
        <div class="custom-dialog-actions">
            <button type="button" id="custom-prompt-cancel" class="btn-secondary">${tHtml('ui_app.cancel')}</button>
            <button type="button" id="custom-prompt-ok" class="btn-primary">${tHtml('ui_app.ok')}</button>
        </div>
    </div>
</div>
<div id="custom-warning" class="custom-dialog" role="alertdialog" aria-modal="true">
    <div class="custom-dialog-content custom-warning-content">
        <div class="custom-warning-header">
            <span id="custom-warning-icon" class="custom-warning-icon">⚠️</span>
            <h3 id="custom-warning-title" class="custom-warning-title">${tHtml('ui_app.warning_title')}</h3>
        </div>
        <ul id="custom-warning-list" class="custom-warning-list"></ul>
        <p id="custom-warning-question" class="custom-warning-question"></p>
        <div class="custom-dialog-actions">
            <button type="button" id="custom-warning-cancel" class="btn-secondary">${tHtml('ui_app.no')}</button>
            <button type="button" id="custom-warning-ok" class="btn-primary">${tHtml('ui_app.yes')}</button>
        </div>
    </div>
</div>
<div id="custom-error" class="custom-dialog" role="alertdialog" aria-modal="true">
    <div class="custom-dialog-content custom-error-content">
        <div class="custom-error-header">
            <span class="custom-error-icon">🚫</span>
            <h3 id="custom-error-title" class="custom-error-title">${tHtml('ui_app.blocked_title')}</h3>
        </div>
        <ul id="custom-error-list" class="custom-warning-list error-list"></ul>
        <p class="custom-error-footer">${tHtml('ui_app.blocked_footer')}</p>
        <div class="custom-dialog-actions">
            <button type="button" id="custom-error-ok" class="btn-primary">${tHtml('ui_app.understood')}</button>
        </div>
    </div>
</div>
<div id="custom-info-confirm" class="custom-dialog" role="dialog" aria-modal="true">
    <div class="custom-dialog-content custom-info-content">
        <div class="custom-info-header">
            <span id="custom-info-icon" class="custom-info-icon">ℹ️</span>
            <h3 id="custom-info-title" class="custom-info-title">${tHtml('ui_app.confirmation_title')}</h3>
        </div>
        <p id="custom-info-message" class="custom-info-message"></p>
        <div id="custom-info-details" class="custom-info-details"></div>
        <div class="custom-dialog-actions">
            <button type="button" id="custom-info-cancel" class="btn-secondary">${tHtml('ui_app.cancel')}</button>
            <button type="button" id="custom-info-ok" class="btn-primary">${tHtml('ui_app.ok')}</button>
        </div>
    </div>
</div>`;

/** Element of a dialog; the first call creates all dialogs */
function el(id) {
    if (!document.getElementById('custom-alert')) {
        document.body.insertAdjacentHTML('beforeend', MARKUP);
        initDialogs();
    }
    return document.getElementById(id);
}

// Open dialogs of this module; keys belong to the topmost (stack in modale.js)
const open = [];
// Running number for the heading of each choice dialog
let choiceNumber = 0;

/**
 * Registers a dialog as opened; modale.js handles role, name and returning
 * the focus on closing
 * @param {HTMLElement} dialog
 * @returns {{isTop: () => boolean, close: () => void}}
 */
function openDialog(dialog) {
    const entry = registerDialog(dialog);
    open.push(dialog);
    return {
        isTop: entry.isTop,
        close: () => {
            open.splice(open.indexOf(dialog), 1);
            entry.close();
        }
    };
}

/**
 * Shows a dialog until OK or Cancel is chosen. Escape cancels (without a
 * cancel button: closes), Enter confirms. With several stacked dialogs only
 * the topmost reacts; Enter only confirms it when the focus is inside it or no
 * other dialog is open.
 * @param {string} id - ID of the dialog
 * @param {string} buttons - prefix of the buttons `${buttons}-ok` and `${buttons}-cancel`
 * @param {HTMLElement} [focus] - element that gets the focus (default: OK)
 * @returns {Promise<boolean>} true on OK
 */
function show(id, buttons = id, focus = null) {
    const dialog = el(id);
    const ok = el(`${buttons}-ok`);
    const cancel = el(`${buttons}-cancel`);
    const withCancel = cancel && !cancel.hidden;
    const handle = openDialog(dialog);
    dialog.classList.add('active');
    (focus || ok).focus();

    return new Promise((resolve) => {
        const close = (result) => {
            dialog.classList.remove('active');
            ok.removeEventListener('click', confirm);
            cancel?.removeEventListener('click', dismiss);
            document.removeEventListener('keydown', onKey);
            handle.close();
            resolve(result);
        };
        const confirm = () => close(true);
        const dismiss = () => close(false);
        const onKey = (e) => {
            if (!handle.isTop()) return;
            if (e.key === 'Escape') {
                close(!withCancel);
            } else if (e.key === 'Enter') {
                const inDialog = dialog.contains(e.target);
                // A button in the dialog (e.g. Cancel) handles Enter itself
                if (inDialog && e.target.tagName === 'BUTTON') return;
                if (!inDialog && open.length > 1) return;
                e.preventDefault();
                confirm();
            }
        };
        ok.addEventListener('click', confirm);
        cancel?.addEventListener('click', dismiss);
        document.addEventListener('keydown', onKey);
    });
}

/**
 * Short feedback: success and info fade in at the top right and out again,
 * errors and warnings appear as a notice to confirm
 * @param {string} message
 * @param {'success'|'info'|'warning'|'error'} [kind]
 * @returns {Promise<void>}
 */
export function showNotification(message, kind = 'info') {
    if (kind === 'error' || kind === 'warning') {
        return showAlert(message);
    }
    const toast = document.createElement('div');
    toast.className = `dialog-einblendung dialog-einblendung-${kind}`;
    toast.setAttribute('role', 'status');
    toast.textContent = message;
    document.body.appendChild(toast);
    setTimeout(() => {
        toast.classList.add('ausblenden');
        setTimeout(() => toast.remove(), 300);
    }, 3000);
    return Promise.resolve();
}

/**
 * Notice with OK
 * @param {string} message - text, line breaks are kept
 * @returns {Promise<void>}
 */
export async function showAlert(message) {
    el('custom-alert-message').textContent = message;
    await show('custom-alert');
}

/**
 * Question with OK and Cancel
 * @param {string} message
 * @returns {Promise<boolean>} true on OK
 */
export function showConfirm(message) {
    el('custom-confirm-message').textContent = message;
    return show('custom-confirm');
}

/**
 * Text input
 * @param {string} message - question above the input field
 * @param {{value?: string, placeholder?: string}} [options]
 * @returns {Promise<string|null>} input (trimmed) or null on Cancel
 */
export async function showPrompt(message, { value = '', placeholder = '' } = {}) {
    el('custom-prompt-message').textContent = message;
    const input = el('custom-prompt-input');
    input.value = value;
    input.placeholder = placeholder;
    return (await show('custom-prompt', 'custom-prompt', input)) ? input.value.trim() : null;
}

/**
 * Warnings as a list with a yes/no question
 * @param {Object} options
 * @param {string} options.title - title (e.g. name of the person)
 * @param {string[]} options.warnings
 * @param {string} [options.question] - question at the end
 * @param {'warning'|'error'} [options.type] - 'error' shows the warning as a block (red)
 * @returns {Promise<boolean>} true on yes
 */
export function showWarningConfirm(options) {
    const { title, warnings, question = t('ui_app.warning_question'), type = 'warning' } = options;
    const dialog = el('custom-warning');
    const icon = el('custom-warning-icon');
    const isError = type === 'error';
    icon.textContent = isError ? '🚫' : '⚠️';
    dialog.classList.toggle('error-type', isError);
    dialog.classList.toggle('warning-type', !isError);
    el('custom-warning-title').textContent = title;
    el('custom-warning-list').innerHTML = warnings.map(w => `<li>${escapeHtml(w)}</li>`).join('');
    el('custom-warning-question').textContent = question;
    return show('custom-warning');
}

/**
 * Block of an assignment with its reasons
 * @param {Object} options
 * @param {string} options.title - title (e.g. "Adrian Lange kann nicht eingeteilt werden")
 * @param {string[]} options.reasons
 * @returns {Promise<void>}
 */
export async function showErrorAlert(options) {
    const { title, reasons } = options;
    el('custom-error-title').textContent = title;
    el('custom-error-list').innerHTML = reasons.map(r => `<li>${escapeHtml(r)}</li>`).join('');
    await show('custom-error');
}

/**
 * Confirmation with title and optional details
 * @param {Object} options
 * @param {string} options.title
 * @param {string} options.message - text (no HTML)
 * @param {string} [options.details] - details as HTML.
 *   SECURITY: user data in it MUST go through escapeHtml()!
 * @param {string} [options.icon]
 * @param {string} [options.okText]
 * @param {string|null} [options.cancelText] - null hides Cancel
 * @returns {Promise<boolean>} true on OK
 */
export function showInfoConfirm(options) {
    const { title, message, details = '', icon = 'ℹ️', okText = t('ui_app.ok'), cancelText = t('ui_app.cancel') } = options;
    el('custom-info-icon').textContent = icon;
    el('custom-info-title').textContent = title;
    el('custom-info-message').textContent = message;
    const detailsEl = el('custom-info-details');
    detailsEl.innerHTML = details;
    detailsEl.hidden = !details;
    el('custom-info-ok').textContent = okText;
    const cancel = el('custom-info-cancel');
    cancel.textContent = cancelText ?? '';
    cancel.hidden = cancelText === null;
    return show('custom-info-confirm', 'custom-info');
}

/**
 * Choice dialog with several options
 * @param {Object} options
 * @param {string} options.title
 * @param {string} options.message - main message (set as innerHTML, may contain HTML).
 *   SECURITY: user data in it MUST go through escapeHtml()!
 * @param {Array<{label: string, value: string, variant?: string}>} options.choices
 *        variant: 'primary' | 'danger' | 'secondary' (default: 'secondary')
 * @param {string} [options.icon] - icon (default: none)
 * @returns {Promise<string|null>} the chosen value, or null on Cancel
 */
export function showChoiceDialog(options) {
    const {
        title,
        message,
        choices,
        icon = ''
    } = options;

    return new Promise((resolve) => {
        const overlay = document.createElement('div');
        overlay.className = 'dialog-overlay active';

        const dialog = document.createElement('div');
        dialog.className = 'dialog-box';
        dialog.setAttribute('role', 'dialog');
        dialog.setAttribute('aria-modal', 'true');

        const header = document.createElement('div');
        header.className = 'dialog-box-header';
        if (icon) {
            const iconEl = document.createElement('div');
            iconEl.className = 'dialog-box-icon';
            iconEl.textContent = icon;
            header.appendChild(iconEl);
        }
        const titleEl = document.createElement('h3');
        titleEl.className = 'dialog-box-title';
        titleEl.id = `dialog-box-titel-${++choiceNumber}`;
        titleEl.textContent = title;
        dialog.setAttribute('aria-labelledby', titleEl.id);
        header.appendChild(titleEl);
        dialog.appendChild(header);

        const messageEl = document.createElement('p');
        messageEl.className = 'dialog-box-message';
        messageEl.innerHTML = message;
        dialog.appendChild(messageEl);

        const buttonsContainer = document.createElement('div');
        buttonsContainer.className = 'dialog-box-choices';

        const handle = openDialog(overlay);
        const cleanup = () => {
            overlay.remove();
            document.removeEventListener('keydown', handleEsc);
            handle.close();
        };

        choices.forEach(choice => {
            const btn = document.createElement('button');
            btn.textContent = choice.label;
            const variant = ['primary', 'danger'].includes(choice.variant) ? choice.variant : 'secondary';
            btn.className = `dialog-box-choice dialog-box-choice-${variant}`;
            btn.addEventListener('click', () => {
                cleanup();
                resolve(choice.value);
            });
            buttonsContainer.appendChild(btn);
        });

        const cancelBtn = document.createElement('button');
        cancelBtn.textContent = t('ui_app.cancel');
        cancelBtn.className = 'dialog-box-cancel';
        cancelBtn.addEventListener('click', () => {
            cleanup();
            resolve(null);
        });
        buttonsContainer.appendChild(cancelBtn);

        dialog.appendChild(buttonsContainer);
        overlay.appendChild(dialog);
        document.body.appendChild(overlay);
        buttonsContainer.querySelector('button').focus();

        function handleEsc(e) {
            if (e.key === 'Escape' && handle.isTop()) {
                cleanup();
                resolve(null);
            }
        }
        document.addEventListener('keydown', handleEsc);

        // A click outside closes

        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) {
                cleanup();
                resolve(null);
            }
        });
    });
}
