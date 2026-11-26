/**
 * Entry point of the settings module
 *
 * Each settings section lives in its own module. This file re-exports what
 * app.js and other modules need and loads the sections that attach
 * themselves to their forms on load. The "My account" dialog has no entry
 * of its own in index.php and is therefore loaded from here as well.
 */

import './einstellungen.js';
import '../../ui/mein-konto.js';

export { loadSMTPConfig } from './smtp.js';
export { loadLeadLabels } from './rollen.js';
export {
    loadSpecialShiftConfigData,
    isWeekendShiftClient,
    isNightShiftClient
} from './spezialschichten.js';
export {
    loadWorkingTimeConfig,
    validateBreakRequirement
} from './arbeitszeit.js';
