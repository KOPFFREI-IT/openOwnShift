/**
 * PIN entry of the display (keypad and keyboard)
 *
 * The PIN has 6 to 8 digits. OK (or Enter) submits it from six digits on, after
 * the eighth it is submitted at once; each entry only once. Until the answer
 * arrives, the field accepts nothing. Afterwards the entry starts over.
 */

const MIN_LENGTH = 6;
const MAX_LENGTH = 8;

/**
 * @param {(pin: string) => Promise<void>} submit logs in or shows the error
 * @param {() => boolean} isVisible is the PIN entry currently shown?
 */
export function setUpPinEntry(submit, isVisible) {
    const dots = document.querySelectorAll('.pin-dot');
    let pin = '';
    let busy = false;

    const show = () => dots.forEach((dot, i) => {
        dot.classList.toggle('filled', i < pin.length);
        dot.classList.remove('error');
    });

    const send = async () => {
        if (busy || pin.length < MIN_LENGTH) return;
        busy = true;
        try {
            await submit(pin);
        } finally {
            busy = false;
            pin = '';
            dots.forEach(dot => dot.classList.remove('filled'));
        }
    };

    const digit = (d) => {
        if (busy || pin.length >= MAX_LENGTH) return;
        pin += d;
        show();
        if (pin.length === MAX_LENGTH) send();
    };

    const erase = (all) => {
        if (busy) return;
        pin = all ? '' : pin.slice(0, -1);
        show();
    };

    document.querySelectorAll('.pin-key').forEach(key => {
        key.addEventListener('click', () => {
            const value = key.dataset.key;
            if (value === 'clear') erase(true);
            else if (value === 'ok') send();
            else digit(value);
        });
    });

    document.addEventListener('keydown', (e) => {
        if (!isVisible()) return;
        if (e.key >= '0' && e.key <= '9') digit(e.key);
        else if (e.key === 'Backspace') erase(false);
        else if (e.key === 'Enter') send();
    });
}

/** Shows the error of the PIN check on the dots and as a message */
export function showPinError(message) {
    const notice = document.getElementById('pin-alert');
    notice.textContent = message;
    notice.className = 'alert alert-error';
    notice.hidden = false;
    const dots = document.querySelectorAll('.pin-dot');
    dots.forEach(dot => dot.classList.add('error'));
    clearTimeout(notice.hideTimer);
    notice.hideTimer = setTimeout(() => {
        notice.hidden = true;
        dots.forEach(dot => dot.classList.remove('error'));
    }, 2000);
}
