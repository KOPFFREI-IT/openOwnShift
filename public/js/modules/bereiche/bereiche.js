/**
 * Areas module, entry point
 */

import { loadAreas } from './api.js';
import { renderQualifications } from '../qualifikationen/verwaltung.js';
import { loadQualifications } from '../qualifikationen/qualifikationen.js';
import {
    renderAreas,
    initializeAreaFilters
} from './table.js';
import {
    openAreaModal,
    closeAreaModal,
    saveArea
} from './modal.js';

async function initAreas() {
    initializeAreaFilters();
    renderAreas();
    // The number of employees per qualification changes with every saved employee
    await loadQualifications();
    renderQualifications();
}

export {
    initAreas,
    loadAreas,
    renderAreas,
    openAreaModal,
    closeAreaModal,
    saveArea
};
