/**
 * Leave management: helpers shared by the sub-modules
 */

/** Icon for edit buttons in tables */
export const ICON_EDIT = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/>
                <path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/>
            </svg>`;

/** Icon for delete buttons in tables */
export const ICON_DELETE = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <polyline points="3 6 5 6 21 6"/>
                <path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/>
            </svg>`;

export { showNotification } from '../../ui/dialogs.js';

/** Year selected in the allowances tab (default: the current year) */
export function selectedAllowanceYear() {
    return document.getElementById('kontingente-jahr')?.value || new Date().getFullYear();
}

/**
 * Registers a delegated listener on the container exactly once.
 * The handler gets the closest element with data-action and the event.
 */
export function delegate(container, eventType, handler) {
    if (!container) return;
    const key = `gebunden${eventType[0].toUpperCase()}${eventType.slice(1)}`;
    if (container.dataset[key]) return;
    container.dataset[key] = '1';
    container.addEventListener(eventType, (e) => {
        const target = e.target.closest('[data-action]');
        if (!target || !container.contains(target)) return;
        handler(target, e);
    });
}

