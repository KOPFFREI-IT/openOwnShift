/**
 * Shared handling of all dialogs (modals with class="modal", overlays,
 * notices and questions from dialogs.js), so no module rebuilds it:
 * - role and name: role="dialog", aria-modal="true", aria-labelledby on the
 *   heading of the dialog
 * - focus: into the dialog on opening (unless the module sets it), Tab stays
 *   in the topmost dialog, on closing back to the element that had it before;
 *   if that was redrawn meanwhile, to the same element in the redrawn part
 *   (or to that part)
 * - Escape closes the topmost modal or overlay (.modal-overlay) through its
 *   own close or cancel button, so the same logic runs as on a click on it.
 *   Notices and questions from dialogs.js, the choice dialog
 *   (showChoiceDialog) and the date picker handle Escape themselves and take
 *   precedence.
 * A MutationObserver detects opened dialogs by class and hidden attribute;
 * dialogs.js also registers its dialogs directly (registerDialog), so the
 * order of stacked dialogs is right.
 */

// Everything that lies above the page as a dialog
const DIALOG = '.modal, .modal-overlay, .custom-dialog, .dialog-overlay';

// The × of a dialog carries the class modal-close or the attribute data-dialog-close
const CLOSE_X = '.modal-close, [data-dialog-close]';

// Close buttons by precedence: first the × in the header, last Cancel
const CLOSE_BUTTONS = [
    CLOSE_X,
    '[id^="close-"], [id^="btn-close-"], [id$="-schliessen"]',
    '[data-action="schliessen"], [data-action$="-schliessen"], [data-tf-action="schliessen"]',
    '[id^="cancel-"], [id^="btn-cancel-"], [id$="-cancel"], [data-action="abbrechen"]'
];

// While one of these is open, Escape belongs to it
const PRECEDENCE = '.custom-dialog.active, .dialog-overlay, .flatpickr-calendar.open';

const FOCUSABLE = 'a[href], button, input:not([type="hidden"]), select, textarea, [tabindex]';

const visible = (element) => element.isConnected && element.getClientRects().length > 0;
const layer = (element) => parseInt(window.getComputedStyle(element).zIndex, 10) || 0;

/** The topmost visible modal or overlay; on the same layer the later one in the document is on top */
function topmostModal() {
    return [...document.querySelectorAll('.modal, .modal-overlay')]
        .filter(visible)
        .reduce((top, modal) => (!top || layer(modal) >= layer(top) ? modal : top), null);
}

function closeButton(modal) {
    for (const selector of CLOSE_BUTTONS) {
        const button = [...modal.querySelectorAll(selector)].find(b => visible(b) && !b.disabled);
        if (button) return button;
    }
    return null;
}

// ---- Focus ----

// Recently focused elements; null means "focus went nowhere" (click on text)
const focusHistory = [];
// Open dialogs in the order of opening: { element, returnTo, chain }
const stack = [];
let counter = 0;

function remember(element) {
    focusHistory.push(element);
    if (focusHistory.length > 20) focusHistory.shift();
}

/** Element that had the focus before `dialog` was opened (or null) */
function focusBefore(dialog) {
    const active = document.activeElement;
    if (active && active !== document.body && !dialog.contains(active)) return active;
    for (let i = focusHistory.length - 1; i >= 0; i--) {
        const element = focusHistory[i];
        if (element && dialog.contains(element)) continue;
        return element;
    }
    return null;
}

/** Focusable, visible elements of the dialog in tab order (without positive tabindex values) */
function focusTargets(dialog) {
    return [...dialog.querySelectorAll(FOCUSABLE)].filter(element =>
        !element.disabled && element.tabIndex >= 0 && visible(element) && !element.closest('[inert]'));
}

/** First sensible target on opening: an input field, otherwise a button other than close */
function firstTarget(dialog) {
    const targets = focusTargets(dialog);
    return targets.find(element => element.matches('[autofocus]'))
        || targets.find(element => element.matches('input, select, textarea')
            && !element.readOnly && !element.classList.contains('flatpickr-input'))
        || targets.find(element => !element.matches(CLOSE_X))
        || targets[0]
        || null;
}

/** Sets role, modality and name (the first heading) */
function label(dialog) {
    // With an overlay the box inside carries the role (showChoiceDialog)
    const box = dialog.matches('.dialog-overlay') ? dialog.querySelector('.dialog-box') : dialog;
    if (!box) return;
    if (!box.hasAttribute('role')) box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');
    if (box.hasAttribute('aria-labelledby') || box.hasAttribute('aria-label')) return;
    const heading = box.querySelector('h1, h2, h3, h4, .custom-dialog-message');
    if (!heading) return;
    if (!heading.id) heading.id = `dialog-titel-${++counter}`;
    box.setAttribute('aria-labelledby', heading.id);
}

/**
 * Selector that finds an element again after a redraw: id or its identifying
 * data attributes (without empty and true/false values, which change with the
 * state); null if it has none
 */
function identifier(element) {
    if (element.id) return `#${window.CSS.escape(element.id)}`;
    const attributes = [...element.attributes]
        .filter(a => a.name.startsWith('data-') && !['', 'true', 'false'].includes(a.value))
        .map(a => `[${a.name}="${window.CSS.escape(a.value)}"]`);
    return attributes.length > 0 ? element.tagName.toLowerCase() + attributes.join('') : null;
}

/** The triggering element and its ancestors (up to body) with their identifier */
function chainOf(element) {
    const chain = [];
    for (let e = element; e && e !== document.body && e !== document.documentElement; e = e.parentElement) {
        chain.push({ element: e, identifier: identifier(e) });
    }
    return chain;
}

/**
 * Focus target when the triggering element is no longer in the document
 * (planning redrawn): in the nearest ancestor that is still there or can be
 * found again by its identifier, the element with the same identifier,
 * otherwise that part itself
 */
function fallbackTarget(chain) {
    if (chain.length === 0) return null;
    const trigger = chain[0];
    for (const { element, identifier: selector } of chain.slice(1)) {
        let part = element.isConnected ? element : null;
        if (!part && selector) part = document.querySelector(selector);
        if (!part || !visible(part)) continue;
        const same = trigger.identifier
            && [...part.querySelectorAll(trigger.identifier)].find(e => visible(e) && !e.disabled);
        if (same) return same;
        if (!part.matches(FOCUSABLE)) part.setAttribute('tabindex', '-1');
        return part;
    }
    return null;
}

function closeEntry(entry) {
    const index = stack.indexOf(entry);
    if (index < 0) return;
    stack.splice(index, 1);
    const active = document.activeElement;
    const focusLost = !active || active === document.body || entry.element.contains(active);
    if (!focusLost || !entry.returnTo) return;
    const target = entry.returnTo.isConnected ? entry.returnTo : fallbackTarget(entry.chain);
    // Without scrolling: the page stays where it was on opening
    target?.focus({ preventScroll: true });
}

/**
 * Registers a dialog as opened (call before setting the focus). On closing,
 * the element that had the focus before opening gets it back.
 * @param {HTMLElement} dialog
 * @returns {{isTop: () => boolean, close: () => void}}
 */
export function registerDialog(dialog) {
    let entry = stack.find(e => e.element === dialog);
    if (!entry) {
        const returnTo = focusBefore(dialog);
        entry = { element: dialog, returnTo, chain: returnTo ? chainOf(returnTo) : [] };
        stack.push(entry);
        label(dialog);
        // If the module does not set the focus itself, it goes to the first field
        setTimeout(() => {
            if (stack.includes(entry) && visible(dialog) && !dialog.contains(document.activeElement)) {
                firstTarget(dialog)?.focus({ preventScroll: true });
            }
        }, 0);
    }
    return {
        isTop: () => stack.at(-1) === entry,
        close: () => closeEntry(entry)
    };
}

/** Matches the stack with the visible dialogs */
function sync() {
    for (const entry of [...stack]) {
        if (!visible(entry.element)) closeEntry(entry);
    }
    for (const dialog of document.querySelectorAll(DIALOG)) {
        if (visible(dialog) && !stack.some(e => e.element === dialog)) registerDialog(dialog);
    }
}

const affectsDialog = (mutation) => (mutation.type === 'attributes'
    ? mutation.target.matches(DIALOG)
    : [...mutation.addedNodes, ...mutation.removedNodes].some(node =>
        node.nodeType === Node.ELEMENT_NODE && (node.matches(DIALOG) || node.querySelector(DIALOG))));

/** Tab and Shift+Tab stay in the topmost dialog */
function trapFocus(e) {
    if (e.key !== 'Tab' || e.defaultPrevented) return;
    const top = stack.at(-1);
    if (!top || !visible(top.element)) return;
    const active = document.activeElement;
    // The date picker hangs outside the dialog on the document
    if (active?.closest('.flatpickr-calendar')) return;
    const targets = focusTargets(top.element);
    if (targets.length === 0) {
        e.preventDefault();
        return;
    }
    const first = targets[0];
    const last = targets.at(-1);
    if (!top.element.contains(active)) {
        e.preventDefault();
        (e.shiftKey ? last : first).focus();
    } else if (e.shiftKey && active === first) {
        e.preventDefault();
        last.focus();
    } else if (!e.shiftKey && active === last) {
        e.preventDefault();
        first.focus();
    }
}

let initialized = false;

/**
 * Sets up the shared handling of dialogs (planning, portal; calling it more
 * than once has no effect)
 */
export function initDialogs() {
    if (initialized) return;
    initialized = true;

    document.addEventListener('focusin', (e) => remember(e.target));
    document.addEventListener('focusout', (e) => {
        // A button that disables itself during a request stays the return target
        if (!e.relatedTarget && !e.target?.disabled) remember(null);
    });
    new MutationObserver((mutations) => {
        if (mutations.some(affectsDialog)) sync();
    }).observe(document.body, { attributes: true, attributeFilter: ['class', 'hidden'], childList: true, subtree: true });
    sync();

    document.addEventListener('keydown', trapFocus);
    // Capture phase: before the Escape handlers of single modals, which find nothing open afterwards
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape' || e.defaultPrevented || document.querySelector(PRECEDENCE)) return;
        const modal = topmostModal();
        const button = modal && closeButton(modal);
        if (button) {
            e.preventDefault();
            button.click();
        }
    }, true);
}
