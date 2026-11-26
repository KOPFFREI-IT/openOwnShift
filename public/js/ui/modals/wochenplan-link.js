/**
 * Team link dialog: creates the team link (woche.html#<token>), copies it,
 * shows it as a QR code, renews or switches it off. The server keeps only
 * the hash of the token, so the link is shown only right after it is created.
 */

import { api } from '../../core/api.js';
import { showConfirm } from '../dialogs.js';
import { t } from '../../core/i18n.js';
import { copyToClipboard } from '../../core/utils.js';

const $ = (id) => document.getElementById(id);
let initialized = false;

const linkUrl = (token) => new URL(`woche.html#${token}`, window.location.href).href;

/**
 * @param {boolean} active is a link switched on?
 * @param {string|null} token the new token, only right after creating it
 */
function render(active, token = null) {
    $('wpl-aus').hidden = active;
    $('wpl-an').hidden = !active;
    $('wpl-verborgen').hidden = !active || !!token;
    $('wpl-neu-erzeugt').hidden = !token;
    $('wpl-oeffnen').hidden = !token;
    $('wpl-status').textContent = '';
    const qr = $('wpl-qr');
    qr.innerHTML = '';
    $('wpl-adresse').value = '';
    $('wpl-oeffnen').removeAttribute('href');
    if (!token) return;
    const link = linkUrl(token);
    $('wpl-adresse').value = link;
    $('wpl-oeffnen').href = link;
    if (window.QRCode) {
        new window.QRCode(qr, { text: link, width: 180, height: 180, correctLevel: window.QRCode.CorrectLevel.M, useSVG: true });
    }
}

function setup() {
    if (initialized) return;
    initialized = true;
    const dialog = $('modal-wochenplan-link');
    dialog.addEventListener('click', (e) => {
        if (e.target.closest('[data-action="schliessen"]')) close();
    });
    $('wpl-erzeugen').addEventListener('click', renew);
    $('wpl-neu').addEventListener('click', async () => {
        if (await showConfirm(t('ui_templates.team_link_confirm_renew'))) renew();
    });
    $('wpl-abschalten').addEventListener('click', async () => {
        if (!await showConfirm(t('ui_templates.team_link_confirm_disable'))) return;
        await api.delete('team-link');
        render(false);
    });
    $('wpl-kopieren').addEventListener('click', async () => {
        if (await copyToClipboard($('wpl-adresse').value)) {
            $('wpl-status').textContent = t('ui_templates.team_link_copied');
        } else {
            $('wpl-adresse').select();
            $('wpl-status').textContent = t('ui_templates.team_link_copy_manually');
        }
    });
}

async function renew() {
    const response = await api.post('team-link', {});
    render(true, response.token);
}

function close() {
    $('modal-wochenplan-link').classList.remove('active');
}

export async function openTeamLink() {
    setup();
    const { active } = await api.get('team-link');
    render(active);
    $('modal-wochenplan-link').classList.add('active');
}
