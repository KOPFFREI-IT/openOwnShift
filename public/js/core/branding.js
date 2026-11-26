/**
 * Branding of the pages (planning, portal, login, password, display):
 * primary color with a darker hover color, and the logo.
 */

import { t } from './i18n.js';

const toHex = (channels) => '#' + channels.map(value => value.toString(16).padStart(2, '0')).join('');

/** Relative luminance per WCAG 2.1 */
function luminance(channels) {
    const [r, g, b] = channels.map((value) => {
        const share = value / 255;
        return share <= 0.03928 ? share / 12.92 : ((share + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

// Lightest surface the primary color appears on as text (--bg-secondary)
const LIGHT_SURFACE = luminance([0xf1, 0xf5, 0xf9]);

/** Channels of a color (#rrggbb), darkened as far as readableColor does */
function readable(color) {
    const chosen = [1, 3, 5].map(i => parseInt(color.slice(i, i + 2), 16));
    let channels = chosen;
    // Contrast: (luminance of the surface + 0.05) / (luminance + 0.05) >= 4.5
    for (let factor = 0.99; luminance(channels) > (LIGHT_SURFACE + 0.05) / 4.5 - 0.05; factor -= 0.01) {
        channels = chosen.map(value => Math.floor(value * factor));
    }
    return channels;
}

/**
 * A freely chosen color as text color: a color that is too light is darkened
 * until it reaches a contrast ratio of 4.5:1 on white and light grey surfaces
 * (and white text on it) (WCAG 2.1 AA). Notations other than #rrggbb stay
 * unchanged.
 */
export function readableColor(color) {
    return /^#[0-9a-f]{6}$/i.test(color) ? toHex(readable(color)) : color;
}

/** Sets the primary color, readable like readableColor; the hover color is 15 % darker */
export function setPrimaryColor(color) {
    const channels = readable(color);
    const darker = channels.map(value => Math.max(0, Math.floor(value * 0.85)));
    document.documentElement.style.setProperty('--primary-color', toHex(channels));
    document.documentElement.style.setProperty('--primary-hover', toHex(darker));
}

/**
 * Puts the address of the source code into all links with data-quelltext
 * (link next to the license notice, AGPL section 13). Without a valid address
 * they disappear.
 */
export function showSourceLink(url) {
    const valid = typeof url === 'string' && /^https?:\/\//i.test(url);
    document.querySelectorAll('a[data-quelltext]').forEach((link) => {
        link.hidden = !valid;
        if (valid) link.href = url;
    });
}

/** Shows the logo instead of the placeholder in an element */
export function showLogo(element, url) {
    if (!element || !url) return;
    const image = document.createElement('img');
    image.src = url;
    image.alt = t('common.logo_alt');
    element.textContent = '';
    element.appendChild(image);
    // The image fills the box (.logo img), without background and rounding
    element.classList.add('logo-plain', 'logo-custom');
}
