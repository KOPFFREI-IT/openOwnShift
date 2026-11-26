/**
 * Status messages below the settings forms
 */

const KINDS = ['success', 'error', 'info'];

/**
 * Shows a coloured message in the element `elementId` and hides it again
 * after five seconds (messages of type "info" stay when `keepInfo` is set).
 */
export function showStatus(elementId, type, message, { keepInfo = false } = {}) {
    const statusDiv = document.getElementById(elementId);
    if (!statusDiv) return;

    const kind = KINDS.includes(type) ? type : 'info';
    statusDiv.classList.remove(...KINDS.map(k => `settings-status-${k}`));
    statusDiv.classList.add(`settings-status-${kind}`);
    statusDiv.hidden = false;
    statusDiv.textContent = message;

    // An earlier message in the same element must not hide the new one early
    clearTimeout(statusDiv.hideTimer);
    if (keepInfo && type === 'info') return;
    statusDiv.hideTimer = setTimeout(() => {
        statusDiv.hidden = true;
    }, 5000);
}

/**
 * Short inline message next to a save button ("✓ Gespeichert" / "✗ Fehler").
 */
export function showInlineStatus(element, type, message) {
    if (!element) return;
    element.textContent = message;
    element.classList.toggle('inline-status-success', type === 'success');
    element.classList.toggle('inline-status-error', type === 'error');
}
