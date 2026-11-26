/**
 * Colors of the planner (areas, notes): hex values in long form and contrast.
 * Short forms like "#abc" are valid input; additions such as transparency
 * ("…20") and the brightness check need "#rrggbb".
 */

/**
 * Hex color as "#rrggbb" (from #rgb, #rgba, #rrggbb or #rrggbbaa), otherwise null
 * @param {string} color
 * @returns {string|null}
 */
export function longHexColor(color) {
    const hex = /^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i.exec(String(color ?? ''))?.[1];
    if (!hex) return null;
    const rgb = hex.length <= 4 ? [...hex.slice(0, 3)].map(z => z + z).join('') : hex.slice(0, 6);
    return `#${rgb.toLowerCase()}`;
}

/**
 * Is the color light (dark text on it)? Invalid colors count as light.
 * @param {string} color
 */
function isLightColor(color) {
    const long = longHexColor(color);
    if (!long) return true;
    const [r, g, b] = [1, 3, 5].map(i => parseInt(long.slice(i, i + 2), 16));
    return (r * 299 + g * 587 + b * 114) / 1000 > 150;
}

/** Text color with good contrast on the color */
export function textColorOn(color) {
    return isLightColor(color) ? '#000' : '#fff';
}
