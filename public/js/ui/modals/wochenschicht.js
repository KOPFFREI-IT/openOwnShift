/**
 * Deletes a week shift (from the employee selection).
 */

import { api } from '../../core/api.js';
import { showAlert } from '../dialogs.js';
import { renderSmartShifts } from '../../modules/smartshifts/rendering.js';
import { loadWeekShifts } from '../../core/laden.js';
import { t } from '../../core/i18n.js';

export async function deleteWeekShift(id) {
    try {
        await api.delete(`shifts/${id}`);

        await loadWeekShifts();
        await renderSmartShifts();
    } catch (error) {
        console.error('Failed to delete:', error);
        if (!error.alreadyShown) await showAlert(t('ui_planning.delete_error'));
    }
}
