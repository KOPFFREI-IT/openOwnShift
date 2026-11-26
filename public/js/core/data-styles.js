/**
 * Dynamic style values without inline style attributes (the CSP allows no
 * 'unsafe-inline' for styles). Markup carries the value in a data attribute,
 * e.g. <span data-style-background-color="${escapeAttr(farbe)}">, and this
 * module sets it through the CSSOM, which the CSP permits.
 *
 * Only values that cannot be a class (colors of areas and shifts, widths of
 * bars, positions in the timeline) belong here; everything static is a CSS
 * class. The allowed properties are listed below so the attribute cannot
 * become a general inline style again.
 */
const PROPERTIES = [
    'background-color', 'background', 'color', 'border-color', 'border-left-color', 'border-top-color',
    'width', 'height', 'left', 'top', 'grid-column', 'grid-row',
];
const SELECTOR = PROPERTIES.map((p) => `[data-style-${p}]`).join(',');

function apply(element) {
    for (const property of PROPERTIES) {
        const value = element.getAttribute(`data-style-${property}`);
        if (value !== null) {
            element.style.setProperty(property, value);
        }
    }
}

function applyWithin(root) {
    if (root.nodeType !== Node.ELEMENT_NODE) return;
    if (root.matches(SELECTOR)) apply(root);
    root.querySelectorAll(SELECTOR).forEach(apply);
}

/**
 * Applies the values in the document and to every element added or changed
 * later. Mutation observer callbacks run before the next paint, so no
 * unstyled frame is visible.
 */
export function watchDataStyles(root = document.body) {
    applyWithin(root);
    new MutationObserver((records) => {
        for (const record of records) {
            if (record.type === 'attributes') {
                apply(record.target);
            } else {
                record.addedNodes.forEach(applyWithin);
            }
        }
    }).observe(root, {
        subtree: true,
        childList: true,
        attributes: true,
        attributeFilter: PROPERTIES.map((p) => `data-style-${p}`),
    });
}
