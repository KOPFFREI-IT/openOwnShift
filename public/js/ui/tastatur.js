/**
 * Click targets that are not buttons (headers that expand and collapse,
 * cards, table cells) carry role="button" or data-tastatur and tabindex="0".
 * Enter and Space trigger the same click on them as the mouse, so modules
 * only need their click handling.
 */

const CLICK_TARGET = '[role="button"]:not(button, a, input, select, textarea), [data-tastatur]';

let initialized = false;

/** Sets up keyboard operation (calling it more than once has no effect) */
export function enableKeyboardClicks() {
    if (initialized) return;
    initialized = true;
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        if (e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey) return;
        if (typeof e.target?.matches !== 'function' || !e.target.matches(CLICK_TARGET)) return;
        e.preventDefault();
        e.target.click();
    });
}

/**
 * Redraws a list (draw replaces its content) and afterwards gives the focus
 * back to the element with the same identifier in the attribute `attribute`,
 * if it was in the list before. Otherwise it would get lost with the old
 * element when toggling by keyboard.
 * @param {HTMLElement} container
 * @param {string} attribute e.g. 'data-employee-id'
 * @param {() => void} draw
 */
export function redrawKeepingFocus(container, attribute, draw) {
    const active = document.activeElement;
    const key = active && container.contains(active) ? active.closest(`[${attribute}]`)?.getAttribute(attribute) : null;
    draw();
    if (key === null || key === undefined) return;
    [...container.querySelectorAll(`[${attribute}]`)].find(element => element.getAttribute(attribute) === key)?.focus();
}
