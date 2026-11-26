/**
 * Data cleanup
 *
 * Lets admins review, export and delete old operational data.
 * Audit log and master data are always kept.
 */

import { api } from '../../core/api.js';
import { downloadBackup } from '../../core/exports.js';
import { escapeHtml, formatDate, formatLocalDate, formatDateTime } from '../../core/utils.js';
import { showConfirm, showNotification, showPrompt } from '../../ui/dialogs.js';
import { t, tHtml } from '../../core/i18n.js';

// ============================================================================
// State
// ============================================================================

let isLoaded = false;
let currentPreview = null;
let selectedCategories = new Set();

// Category icons
const CATEGORY_ICONS = {
    'schedule': '📅',
    'absences': '🏖️',
    'allowances': '📊',
    'messages': '💬',
    'release_changes': '📆',
};

// ============================================================================
// Init
// ============================================================================

export function initDataCleanup() {
    if (isLoaded) return;
    isLoaded = true;
    
    setupEventListeners();
    loadStats();
    loadRetention();
}

// ============================================================================
// Event listeners
// ============================================================================

function setupEventListeners() {
    const previewBtn = document.getElementById('cleanup-preview-btn');
    if (previewBtn) {
        previewBtn.addEventListener('click', loadPreview);
    }

    const saveRetentionBtn = document.getElementById('cleanup-save-retention');
    if (saveRetentionBtn) {
        saveRetentionBtn.addEventListener('click', saveRetention);
    }

    const exportBtn = document.getElementById('cleanup-export-btn');
    if (exportBtn) {
        exportBtn.addEventListener('click', exportData);
    }

    const executeBtn = document.getElementById('cleanup-execute-btn');
    if (executeBtn) {
        executeBtn.addEventListener('click', executeCleanup);
    }

    const backupBtn = document.getElementById('cleanup-backup-btn');
    if (backupBtn) {
        backupBtn.addEventListener('click', backupBeforeCleanup);
    }
}

// ============================================================================
// API calls
// ============================================================================

async function loadStats() {
    try {
        const data = await api.get('/admin/data-cleanup/stats');
        
        const dbSize = document.getElementById('cleanup-stat-db-size');
        if (dbSize) dbSize.textContent = data.db_size_human || '-';

        const oldest = document.getElementById('cleanup-stat-oldest');
        if (oldest) {
            oldest.textContent = data.oldest_assignment 
                ? (formatDate(data.oldest_assignment) || '-')
                : t('ui_settings.cleanup_no_data');
        }

        const last = document.getElementById('cleanup-stat-last');
        if (last) {
            last.textContent = data.last_cleanup 
                ? formatDateTime(data.last_cleanup)
                : t('ui_settings.cleanup_never');
        }
    } catch (err) {
        console.error('Failed to load the statistics:', err);
    }
}

async function loadRetention() {
    try {
        const data = await api.get('/admin/data-cleanup/retention');
        const select = document.getElementById('cleanup-retention-months');
        if (select && data.retention_months) {
            select.value = String(data.retention_months);
        }
    } catch (err) {
        console.error('Failed to load the retention period:', err);
    }
}

async function saveRetention() {
    const select = document.getElementById('cleanup-retention-months');
    if (!select) return;

    const months = parseInt(select.value);
    try {
        await api.put('/admin/data-cleanup/retention', { retention_months: months }, { showErrors: false });
        showNotification(t('ui_settings.cleanup_retention_saved'), 'success');
    } catch (err) {
        showNotification(t('ui_settings.cleanup_save_failed', { error: err.message || err }), 'error');
    }
}

async function loadPreview() {
    const monthsSelect = document.getElementById('cleanup-months-select');
    if (!monthsSelect) return;

    const months = parseInt(monthsSelect.value);
    const previewBtn = document.getElementById('cleanup-preview-btn');
    
    if (previewBtn) {
        previewBtn.disabled = true;
        previewBtn.textContent = t('ui_settings.cleanup_loading');
    }

    try {
        const data = await api.get(`/admin/data-cleanup/preview?months=${months}`);
        currentPreview = data;
        renderPreview(data);
    } catch (err) {
        showNotification(t('ui_settings.cleanup_preview_failed', { error: err.message || err }), 'error');
    } finally {
        if (previewBtn) {
            previewBtn.disabled = false;
            previewBtn.textContent = t('ui_settings.cleanup_preview');
        }
    }
}

function renderPreview(data) {
    const resultDiv = document.getElementById('cleanup-preview-result');
    const totalCount = document.getElementById('cleanup-total-count');
    const cutoffDate = document.getElementById('cleanup-cutoff-date');
    const categoriesDiv = document.getElementById('cleanup-categories');

    if (!resultDiv || !categoriesDiv) return;

    resultDiv.hidden = false;
    if (totalCount) totalCount.textContent = data.total_count.toLocaleString('de-DE');
    if (cutoffDate) cutoffDate.textContent = (formatDate(data.cutoff_date) || '-');

    selectedCategories.clear();
    categoriesDiv.innerHTML = '';

    for (const [key, cat] of Object.entries(data.categories)) {
        const icon = CATEGORY_ICONS[key] || '📁';
        const hasData = cat.count > 0;

        const div = document.createElement('div');
        div.className = hasData ? 'cleanup-category' : 'cleanup-category cleanup-category-empty';

        div.innerHTML = `
            <input type="checkbox" id="cleanup-cat-${escapeHtml(key)}" 
                   data-category="${escapeHtml(key)}" 
                   ${hasData ? '' : 'disabled'}>
            <span class="cleanup-category-icon">${icon}</span>
            <div class="u-grow">
                <div class="u-bold u-text-14">${escapeHtml(cat.label)}</div>
                <div class="u-text-12 u-muted">${escapeHtml(cat.description)}</div>
            </div>
            <div class="cleanup-category-count">
                <div class="cleanup-category-number">
                    ${cat.count.toLocaleString('de-DE')}
                </div>
                <div class="u-text-11 u-muted">${tHtml('ui_settings.cleanup_entries')}</div>
            </div>
        `;

        const checkbox = div.querySelector('input[type="checkbox"]');
        if (checkbox && hasData) {
            checkbox.addEventListener('change', () => {
                if (checkbox.checked) {
                    selectedCategories.add(key);
                } else {
                    selectedCategories.delete(key);
                }
                updateActionButtons();
            });
        }

        categoriesDiv.appendChild(div);
    }

    updateActionButtons();
}

function updateActionButtons() {
    const exportBtn = document.getElementById('cleanup-export-btn');
    const executeBtn = document.getElementById('cleanup-execute-btn');
    const hasSelection = selectedCategories.size > 0;

    if (exportBtn) exportBtn.disabled = !hasSelection;
    if (executeBtn) executeBtn.disabled = !hasSelection;
}

async function backupBeforeCleanup() {
    const backupBtn = document.getElementById('cleanup-backup-btn');
    const originalText = backupBtn?.innerHTML;

    if (backupBtn) {
        backupBtn.disabled = true;
        backupBtn.innerHTML = `
            <svg width="16" height="16" viewBox="0 0 16 16" fill="currentColor" class="settings-spin"><path d="M8 1a7 7 0 1 0 0 14A7 7 0 0 0 8 1zm0 12.5A5.5 5.5 0 1 1 8 2.5a5.5 5.5 0 0 1 0 11z" opacity="0.3"/><path d="M8 1v2a5 5 0 0 1 5 5h2A7 7 0 0 0 8 1z"/></svg>
            ${tHtml('ui_settings.cleanup_backup_creating')}
        `;
    }

    try {
        await downloadBackup();
        showNotification(t('ui_settings.cleanup_backup_downloaded'), 'success');
    } catch (err) {
        // api.download already shows server errors as a message
        if (!err.alreadyShown) showNotification(t('ui_settings.cleanup_backup_failed', { error: err.message || err }), 'error');
    } finally {
        if (backupBtn) {
            backupBtn.disabled = false;
            backupBtn.innerHTML = originalText;
        }
    }
}

async function exportData() {
    if (!currentPreview || selectedCategories.size === 0) return;

    const months = currentPreview.older_than_months;
    
    // One file per selected category; success only if all of them arrived
    let failed = 0;
    for (const catKey of selectedCategories) {
        try {
            await api.download(
                `admin/data-cleanup/export?months=${months}&category=${catKey}`,
                `datenbereinigung_${catKey}_${formatLocalDate(new Date())}.csv`
            );
        } catch (err) {
            failed++;
            if (!err.alreadyShown) showNotification(t('ui_settings.cleanup_export_failed', { category: catKey, error: err.message }), 'error');
        }
    }

    if (failed === 0) showNotification(t('ui_settings.cleanup_export_done'), 'success');
}

async function executeCleanup() {
    if (!currentPreview || selectedCategories.size === 0) return;

    const months = currentPreview.older_than_months;
    const categories = Array.from(selectedCategories);

    let totalToDelete = 0;
    const catNames = [];
    for (const catKey of categories) {
        if (currentPreview.categories[catKey]) {
            totalToDelete += currentPreview.categories[catKey].count;
            catNames.push(currentPreview.categories[catKey].label);
        }
    }

    const confirmMsg = t('ui_settings.cleanup_confirm', {
        count: totalToDelete.toLocaleString('de-DE'),
        categories: catNames.map(n => '  • ' + n).join('\n'),
        date: formatDate(currentPreview.cutoff_date) || '-'
    });

    if (!await showConfirm(confirmMsg)) return;

    // Second confirmation: the deletion cannot be undone
    const confirmWord = t('ui_settings.cleanup_confirm_word');
    const confirmMsg2 = t('ui_settings.cleanup_confirm_last', { count: totalToDelete.toLocaleString('de-DE'), word: confirmWord });

    const userInput = await showPrompt(confirmMsg2);
    if (userInput !== confirmWord) {
        showNotification(t('ui_settings.cleanup_cancelled'), 'info');
        return;
    }

    const executeBtn = document.getElementById('cleanup-execute-btn');
    if (executeBtn) {
        executeBtn.disabled = true;
        executeBtn.textContent = t('ui_settings.cleanup_executing');
    }

    try {
        const result = await api.post('/admin/data-cleanup/execute', {
            months: months,
            categories: categories,
            confirm: true,
        }, { showErrors: false });

        showNotification(t('ui_settings.cleanup_done', { count: result?.total_deleted || 0 }), 'success');

        currentPreview = null;
        selectedCategories.clear();
        document.getElementById('cleanup-preview-result').hidden = true;
        await loadStats();
    } catch (err) {
        showNotification(t('ui_settings.cleanup_failed', { error: err.message || err }), 'error');
    } finally {
        if (executeBtn) {
            executeBtn.disabled = false;
            executeBtn.textContent = t('ui_settings.cleanup_execute');
        }
    }
}

