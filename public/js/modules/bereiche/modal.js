/**
 * Areas: dialog for creating and editing an area
 */

import { data } from '../../core/data.js';
import { showAlert } from '../../ui/dialogs.js';
import { t } from '../../core/i18n.js';
import { generateId } from '../../core/utils.js';
import { createArea, updateArea, loadAreas } from './api.js';
import { renderAreas } from './table.js';
import {
    loadAreaEmployees,
    initializeAreaEmployeeFilters,
    initializeAreaBulkActions,
    saveEmployeeAssignments
} from './mitarbeiter.js';
import * as Pools from './pools.js';
import { loadEmployees } from '../../core/laden.js';

let areaModalState = {
    areaId: null,
    employees: [],
    originalAssignments: {},
    currentTab: 'grunddaten',
    filter: {
        search: '',
        status: 'all'
    }
};

/**
 * @param {number|null} id - area to edit, null to create one
 * @param {string} tab - tab to show when editing, e.g. 'mitarbeiter'
 */
export async function openAreaModal(id = null, tab = 'grunddaten') {
    const modal = document.getElementById('modal-bereich');
    const form = document.getElementById('form-bereich');
    form.reset();
    form.dataset.editId = id || '';

    areaModalState = {
        areaId: id,
        employees: [],
        originalAssignments: {},
        currentTab: 'grunddaten',
        filter: {
            search: '',
            status: 'all'
        }
    };

    Pools.resetPoolState();

    switchAreaTab('grunddaten');

    if (id) {
        const area = data.areas.find(b => b.id === id);
        document.getElementById('modal-bereich-title').textContent = t('ui_employees.areas_dialog_edit');
        document.getElementById('input-bereichname').value = area.name;
        document.getElementById('input-bereich-farbe').value = area.color || '#3b82f6';

        await loadAreaEmployees(id, areaModalState);
        // Pick the tab before showing the dialog so that focus lands in it
        if (tab !== 'grunddaten') switchAreaTab(tab);
    } else {
        document.getElementById('modal-bereich-title').textContent = t('ui_employees.areas_add');
        document.getElementById('input-bereich-farbe').value = '#3b82f6';
        // A new area has no employees or pools yet
        document.querySelector('[data-bereich-tab="mitarbeiter"]').hidden = true;
        document.querySelector('[data-bereich-tab="wochenend-pool"]').hidden = true;
        document.querySelector('[data-bereich-tab="nacht-pool"]').hidden = true;
    }

    modal.classList.add('active');

    initializeAreaTabs();
}

export function closeAreaModal() {
    document.getElementById('modal-bereich').classList.remove('active');

    // Show the tabs again that were hidden for a new area
    document.querySelector('[data-bereich-tab="mitarbeiter"]').hidden = false;
    document.querySelector('[data-bereich-tab="wochenend-pool"]').hidden = false;
    document.querySelector('[data-bereich-tab="nacht-pool"]').hidden = false;
}

/**
 * @param {string} tabName - grunddaten, mitarbeiter, wochenend-pool, nacht-pool
 */
function switchAreaTab(tabName) {
    areaModalState.currentTab = tabName;

    document.querySelectorAll('.modal-tab[data-bereich-tab]').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.bereichTab === tabName);
    });

    document.querySelectorAll('.bereich-tab-content').forEach(content => {
        content.classList.toggle('active', content.id === `bereich-tab-${tabName}`);
    });

    // Pools are loaded only when their tab is opened
    const poolKind = { 'wochenend-pool': 'weekend', 'nacht-pool': 'night' }[tabName];
    if (poolKind && areaModalState.areaId) {
        Pools.loadPool(poolKind, areaModalState.areaId).catch(async (error) => {
            console.error('Failed to load pool:', error);
            if (!error.alreadyShown) await showAlert(t('ui_employees.areas_pool_load_error'));
        });
    }
}

function initializeAreaTabs() {
    // Replace the buttons to drop listeners from earlier openings
    document.querySelectorAll('.modal-tab[data-bereich-tab]').forEach(btn => {
        const newBtn = btn.cloneNode(true);
        btn.parentNode.replaceChild(newBtn, btn);
    });

    document.querySelectorAll('.modal-tab[data-bereich-tab]').forEach(btn => {
        btn.addEventListener('click', () => {
            switchAreaTab(btn.dataset.bereichTab);
        });
    });

    if (areaModalState.areaId) {
        initializeAreaEmployeeFilters(areaModalState);
        initializeAreaBulkActions(areaModalState);
    }
}

/**
 * Saves the area (create or update), its employees and its pools
 * @param {Event} e - submit event of the form
 */
export async function saveArea(e) {
    e.preventDefault();
    const form = e.target;
    const editId = form.dataset.editId;

    const area = {
        id: editId || generateId(),
        name: document.getElementById('input-bereichname').value.trim(),
        color: document.getElementById('input-bereich-farbe').value
    };

    if (!area.name) {
        await showAlert(t('ui_employees.areas_name_required'));
        return;
    }

    try {
        if (editId) {
            await updateArea(editId, area);
        } else {
            await createArea(area);
        }

        if (editId && areaModalState.employees.length > 0) {
            await saveEmployeeAssignments(editId, areaModalState);
        }

        if (editId) {
            await Pools.savePools(editId);
        }

        await loadAreas();
        await loadEmployees(); // picks up the changed assignments
        renderAreas();
        closeAreaModal();
    } catch (error) {
        console.error('Failed to save area:', error);
        if (!error.alreadyShown) await showAlert(t('ui_employees.areas_save_error', { error: error.message }));
    }
}
