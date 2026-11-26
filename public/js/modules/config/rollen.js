/**
 * Settings: lead labels (what the shift lead is called)
 */

import { api } from '../../core/api.js';
import { showStatus } from './status.js';
import { t } from '../../core/i18n.js';

// Labels come from the server (setting or its default), loaded at startup
let leadLabels = { singular: '', short: '', plural: '' };

function setLeadLabels(labels) {
    leadLabels = labels;
}

export function getLeadLabels() {
    return leadLabels;
}

export async function loadLeadLabels() {
    try {
        const labels = await api.get('settings/lead-labels');
        setLeadLabels(labels);

        // Fill the form when the settings tab is present
        if (document.getElementById('role-singular')) {
            document.getElementById('role-singular').value = labels.singular;
            document.getElementById('role-short').value = labels.short;
            document.getElementById('role-plural').value = labels.plural;
        }

        updateUIWithLeadLabels();
    } catch (error) {
        console.error('Failed to load the lead labels:', error);
    }
}

async function saveLeadLabels(e) {
    e.preventDefault();

    const labels = {
        singular: document.getElementById('role-singular').value,
        short: document.getElementById('role-short').value,
        plural: document.getElementById('role-plural').value
    };

    try {
        await api.put('settings/lead-labels', labels, { showErrors: false });
        setLeadLabels(labels);
        updateUIWithLeadLabels();
        showStatus('role-status', 'success', t('ui_settings.roles_saved'));

        // Reload so every label on the page picks up the new names
        setTimeout(() => {
            location.reload();
        }, 1500);
    } catch (error) {
        console.error('Failed to save the lead labels:', error);
        showStatus('role-status', 'error', error.message || t('ui_settings.roles_save_failed'));
    }
}

// Label element => text with the singular lead label
const SINGULAR_LABELS = {
    'label-ist-role': (role) => t('ui_settings.roles_label_is', { role }),
    'label-braucht-role': (role) => t('ui_settings.roles_label_needs', { role }),
    'label-edit-braucht-role': (role) => t('ui_settings.roles_label_needs', { role }),
    'label-ws-braucht-role': (role) => t('ui_settings.roles_label_needs', { role }),
    'label-quick-braucht-role': (role) => t('ui_settings.roles_label_needs', { role })
};

function updateUIWithLeadLabels() {
    for (const [id, text] of Object.entries(SINGULAR_LABELS)) {
        const el = document.getElementById(id);
        if (el) el.textContent = text(leadLabels.singular);
    }
}

document.getElementById('form-role-config')?.addEventListener('submit', saveLeadLabels);
