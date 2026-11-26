/**
 * Settings: download a database backup
 */

import { downloadBackup } from '../../core/exports.js';
import { t, tHtml } from '../../core/i18n.js';

async function createBackup() {
    const btn = document.getElementById('btn-download-backup');
    const statusSpan = document.getElementById('backup-status');

    const originalText = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = `
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="settings-spin">
            <circle cx="12" cy="12" r="10"></circle>
            <path d="M12 6v6l4 2"></path>
        </svg>
        ${tHtml('ui_settings.backup_creating')}
    `;

    if (statusSpan) {
        statusSpan.textContent = '';
        statusSpan.classList.remove('backup-status-success', 'backup-status-error');
    }

    try {
        await downloadBackup();

        if (statusSpan) {
            statusSpan.textContent = t('ui_settings.backup_downloaded');
            statusSpan.classList.add('backup-status-success');
        }
    } catch (error) {
        console.error('Backup failed:', error);
        // api.download already shows server errors as a message
        if (statusSpan && !error.alreadyShown) {
            statusSpan.textContent = t('ui_settings.backup_failed', { error: error.message });
            statusSpan.classList.add('backup-status-error');
        }
    } finally {
        btn.disabled = false;
        btn.innerHTML = originalText;
    }
}

document.getElementById('btn-download-backup')?.addEventListener('click', createBackup);
