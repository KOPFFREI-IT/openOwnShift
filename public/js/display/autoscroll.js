/**
 * Automatic scrolling in the main area of the display when the content does
 * not fit on the screen: after five seconds without interaction slowly down,
 * wait briefly at the end, then back up. Any interaction stops it.
 */

const IDLE_MS = 5000;
const TICK_MS = 50;

let settings = { enabled: false, speed: 50, pause: 3 };
let ticker = null;
let idleTimer = null;
let ready = false;

function mainArea() {
    return document.getElementById('display-main');
}

function stop() {
    clearInterval(ticker);
    ticker = null;
}

function start() {
    if (ticker) return;
    const main = mainArea();
    let position = main.scrollTop;
    let direction = 1;
    let waiting = false;
    ticker = setInterval(() => {
        if (waiting) return;
        const max = main.scrollHeight - main.clientHeight;
        if (max <= 0) return;
        position += direction * settings.speed * TICK_MS / 1000;
        if (position >= max || position <= 0) {
            position = Math.min(Math.max(position, 0), max);
            waiting = true;
            setTimeout(() => {
                direction = position >= max ? -1 : 1;
                waiting = false;
            }, settings.pause * 1000);
        }
        main.scrollTop = position;
    }, TICK_MS);
}

function startWhenIdle() {
    clearTimeout(idleTimer);
    if (settings.enabled) idleTimer = setTimeout(start, IDLE_MS);
}

function onInteraction() {
    stop();
    startWhenIdle();
}

/**
 * Call after rendering: starts or stops scrolling depending on the settings
 * and the content
 * @param {Record<string, string>} config display settings
 */
export function checkAutoScroll(config) {
    settings = {
        enabled: config.auto_scroll === '1',
        speed: parseInt(config.scroll_speed) || 50,
        pause: parseInt(config.scroll_pause) || 3,
    };
    const main = mainArea();
    if (!settings.enabled || main.scrollHeight <= main.clientHeight) {
        stop();
        clearTimeout(idleTimer);
        return;
    }
    if (!ready) {
        ready = true;
        ['wheel', 'mousedown', 'touchstart'].forEach(type => main.addEventListener(type, onInteraction));
        document.addEventListener('keydown', (e) => {
            if (['ArrowUp', 'ArrowDown', 'PageUp', 'PageDown', 'Home', 'End'].includes(e.key)) onInteraction();
        });
    }
    if (!ticker) startWhenIdle();
}
