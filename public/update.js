/**
 * Update assistant: runs database migrations through the interface.
 * Requires a valid session; visitors without one are sent to the login
 * page.
 */

import { errorOf, responseData } from './js/core/api.js';
import { showAlert } from './js/ui/dialogs.js';
import { escapeHtml } from './js/core/utils.js';
import { showSourceLink } from './js/core/branding.js';
import { t, tHtml, translatePage } from './js/core/i18n.js';

const API_URL = 'api.php';

let pendingMigrations = [];
let backupDownloaded = false;
let versionInfo = null;

const statusChecking = document.getElementById('status-checking');
const statusPending = document.getElementById('status-pending');
const statusRunning = document.getElementById('status-running');
const statusSuccess = document.getElementById('status-success');
const statusError = document.getElementById('status-error');
const statusUptodate = document.getElementById('status-uptodate');
const statusMaintenance = document.getElementById('status-wartung');

const pendingCount = document.getElementById('pending-count');
const migrationList = document.getElementById('migration-list');
const migrationResultsSuccess = document.getElementById('migration-results-success');
const errorMessage = document.getElementById('error-message');
const errorDetails = document.getElementById('error-details');
const currentMigration = document.getElementById('current-migration');

const btnRunUpdate = document.getElementById('btn-run-update');
const btnContinue = document.getElementById('btn-continue');
const btnContinueUptodate = document.getElementById('btn-continue-uptodate');
const btnRetry = document.getElementById('btn-retry');
const btnContactSupport = document.getElementById('btn-contact-support');
const btnDownloadBackup = document.getElementById('btn-download-backup');
const updateReady = document.getElementById('update-ready');

btnRunUpdate?.addEventListener('click', runUpdate);
btnContinue?.addEventListener('click', continueToApp);
btnContinueUptodate?.addEventListener('click', continueToApp);
btnRetry?.addEventListener('click', checkMigrations);
btnContactSupport?.addEventListener('click', contactSupport);
btnDownloadBackup?.addEventListener('click', downloadBackup);
document.getElementById('btn-wartung-erneut')?.addEventListener('click', () => window.location.reload());

translatePage();

initWithAuthCheck();
loadSourceLink();

/** Address of the source code for the footer notice (reachable while an update is pending) */
async function loadSourceLink() {
    try {
        const response = await fetch(`${API_URL}/settings/branding`);
        if (response.ok) showSourceLink(responseData(await response.json()).source_url);
    } catch {
        // Without a response the link stays hidden
    }
}

/**
 * Checks for a valid auth token and redirects to login.html without one.
 */
async function initWithAuthCheck() {
    const token = getAuthToken();
    if (!token) {
        // Without a token: login; after it redirectBasedOnRole() sends the
        // user to update.html while migrations are pending
        window.location.href = 'login.html';
        return;
    }

    // Validate the token through the API (quick check)
    try {
        const response = await fetch(`${API_URL}/auth/me`, {
            headers: { 'Authorization': `Bearer ${token}` }
        });
        if (!response.ok) {
            // Token invalid or expired: login
            window.location.href = 'login.html';
            return;
        }
        const userRole = responseData(await response.json())?.user?.role;
        // Only admins run updates (with a backup). Everyone else sees a notice
        // while the update is pending (otherwise they would be redirected in circles).
        if (userRole !== 'admin') {
            await showMaintenanceOrContinue();
            return;
        }
    } catch (e) {
        // Network error: try anyway (offline or broken database)
        console.warn('Auth check failed, trying anyway:', e);
    }

    await init();
}

/**
 * Start: check pending migrations and load the version info
 */
async function init() {
    await loadVersionInfo();
    await checkMigrations();
}

function getAuthHeaders() {
    const token = getAuthToken();
    const headers = {};
    if (token) {
        headers['Authorization'] = `Bearer ${token}`;
    }
    return headers;
}

async function loadVersionInfo() {
    try {
        const response = await fetch(`${API_URL}/system/version`, {
            headers: getAuthHeaders()
        });
        if (response.ok) {
            versionInfo = responseData(await response.json());
            displayVersionInfo();
        }
    } catch {
        // The version display is optional, the update works without it
    }
}

function displayVersionInfo() {
    if (!versionInfo) return;
    
    const footerVersion = document.getElementById('footer-version');
    if (footerVersion && versionInfo.current_version) {
        footerVersion.textContent = `v${versionInfo.current_version}`;
    }
    
    // Version change (from → to)
    const versionInfoEl = document.getElementById('version-info');
    const versionFrom = document.getElementById('version-from');
    const versionTo = document.getElementById('version-to');
    
    if (versionInfoEl && versionFrom && versionTo) {
        // Show the version change only if both versions are known and different
        if (versionInfo.installed_version && 
            versionInfo.current_version && 
            versionInfo.installed_version !== versionInfo.current_version) {
            
            versionFrom.textContent = `v${versionInfo.installed_version}`;
            versionTo.textContent = `v${versionInfo.current_version}`;
            versionInfoEl.hidden = false;
        } else if (versionInfo.current_version) {
            versionFrom.textContent = '';
            versionTo.textContent = `v${versionInfo.current_version}`;
            versionInfoEl.hidden = false;
            document.querySelector('.version-arrow').hidden = true;
        }
    }
}

async function checkMigrations() {
    showStatus('checking');
    
    try {
        const response = await fetch(`${API_URL}/system/migrations`, {
            headers: getAuthHeaders()
        });
        const body = await response.json().catch(() => null);
        if (!response.ok) {
            throw new Error(errorOf(body).message || t('ui_update.check_failed'));
        }
        const data = responseData(body);
        
        pendingMigrations = data.pending || [];
        
        const subtitle = document.getElementById('update-subtitle');

        if (data.has_pending) {
            pendingCount.textContent = data.pending_count;
            renderMigrationList(pendingMigrations);
            if (subtitle) subtitle.textContent = t('ui_update.subtitle_required');
            showStatus('pending');
        } else {
            if (subtitle) subtitle.textContent = t('ui_update.subtitle_not_required');
            showStatus('uptodate');
        }
        
    } catch (error) {
        console.error('Error checking migrations:', error);
        showError(t('ui_update.check_updates_failed'), error.message);
    }
}

function renderMigrationList(migrations) {
    if (!migrationList) return;
    
    migrationList.innerHTML = '';
    
    if (migrations.length === 0) {
        migrationList.innerHTML = `<p class="no-migrations">${tHtml('ui_update.no_pending')}</p>`;
        return;
    }
    
    const list = document.createElement('ul');
    list.className = 'migration-items';
    
    migrations.forEach(migration => {
        const item = document.createElement('li');
        item.className = 'migration-item';
        
        // Use the description, otherwise prettify the name
        const displayName = migration.description || formatMigrationName(migration.name);
        
        item.innerHTML = `
            <span class="migration-version">${escapeHtml(migration.version)}</span>
            <span class="migration-name">${escapeHtml(displayName)}</span>
        `;
        list.appendChild(item);
    });
    
    migrationList.appendChild(list);
}

function formatMigrationName(name) {
    // snake_case or kebab-case to capitalized words
    return name
        .replace(/[-_]/g, ' ')
        .split(' ')
        .map(word => word.charAt(0).toUpperCase() + word.slice(1))
        .join(' ');
}

/**
 * Auth token from localStorage or sessionStorage
 */
function getAuthToken() {
    return localStorage.getItem('auth_token') || sessionStorage.getItem('auth_token');
}

/**
 * Downloads a backup before the update
 */
async function downloadBackup() {
    if (!btnDownloadBackup) return;

    const token = getAuthToken();
    if (!token) {
        await showAlert(t('ui_update.login_required'));
        window.location.href = 'login.html';
        return;
    }

    const originalText = btnDownloadBackup.innerHTML;
    btnDownloadBackup.innerHTML = `<span class="btn-icon">⏳</span> ${tHtml('ui_update.backup_creating')}`;
    btnDownloadBackup.disabled = true;

    try {
        // Download through the API, token in the header
        const response = await fetch(`${API_URL}/system/backup`, {
            headers: {
                'Authorization': `Bearer ${token}`
            }
        });

        if (!response.ok) {
            const { message } = errorOf(await response.json().catch(() => ({})));
            throw new Error(message || t('ui_update.backup_failed'));
        }

        // File name from the header, otherwise the default name
        const contentDisposition = response.headers.get('Content-Disposition');
        let filename = 'dienstplan-backup.db';
        if (contentDisposition) {
            const match = contentDisposition.match(/filename="?([^";\n]+)"?/);
            if (match) {
                filename = match[1];
            }
        }

        const blob = await response.blob();
        const url = window.URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        window.URL.revokeObjectURL(url);
        document.body.removeChild(a);

        backupDownloaded = true;

        btnDownloadBackup.innerHTML = `<span class="btn-icon">✓</span> ${tHtml('ui_update.backup_downloaded_button')}`;
        btnDownloadBackup.classList.add('backup-done');

        // Enable the update button only now
        if (btnRunUpdate) {
            btnRunUpdate.disabled = false;
            btnRunUpdate.classList.add('ready');
        }

        if (updateReady) {
            updateReady.hidden = false;
        }

    } catch (error) {
        console.error('Backup download failed:', error);
        btnDownloadBackup.innerHTML = originalText;
        btnDownloadBackup.disabled = false;
        showAlert(t('ui_update.backup_failed_with_reason', { reason: error.message }));
    }
}

async function runUpdate() {
    // Downloading the backup is mandatory
    if (!backupDownloaded) {
        showAlert(t('ui_update.backup_first'));
        return;
    }

    if (pendingMigrations.length === 0) {
        return;
    }
    
    showStatus('running');
    currentMigration.textContent = t('ui_update.running_count', { count: pendingMigrations.length });
    
    try {
        const response = await fetch(`${API_URL}/system/migrations/run`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                ...getAuthHeaders()
            },
            body: JSON.stringify({
                dry_run: false
            })
        });
        
        const body = await response.json().catch(() => null);
        if (!response.ok) {
            // Cause of the failed migration (visible to admins only)
            const { message, details } = errorOf(body);
            const cause = details?.failed?.[0]?.error;
            const text = message || t('ui_update.run_failed');
            throw new Error(cause ? `${text}\n${cause}` : text);
        }

        renderSuccessResults(responseData(body).executed);
        await checkSession();
        showStatus('success');
        
    } catch (error) {
        console.error('Error running migrations:', error);
        showError(t('ui_update.run_updates_failed'), error.message);
    }
}

function renderSuccessResults(executed) {
    if (!migrationResultsSuccess) return;

    migrationResultsSuccess.innerHTML = '';

    if (executed.length === 0) {
        return;
    }
    
    const list = document.createElement('ul');
    list.className = 'result-list';
    
    executed.forEach(migration => {
        const item = document.createElement('li');
        item.className = 'result-item success';
        item.innerHTML = `
            <span class="result-icon">✓</span>
            <span class="result-name">${escapeHtml(migration.description || formatMigrationName(migration.name))}</span>
            <span class="result-time">${migration.execution_time_ms}ms</span>
        `;
        list.appendChild(item);
    });
    
    migrationResultsSuccess.appendChild(list);
}

function showError(title, message) {
    errorMessage.textContent = title;
    
    if (errorDetails) {
        errorDetails.innerHTML = `
            <div class="error-message-detail">
                <p><strong>${tHtml('ui_update.error_message_label')}</strong></p>
                <pre>${escapeHtml(message)}</pre>
            </div>
            <div class="error-help">
                <p><strong>${tHtml('ui_update.help_title')}</strong></p>
                <ul>
                    <li>${tHtml('ui_update.help_retry')}</li>
                    <li>${tHtml('ui_update.help_admin')}</li>
                    <li>${tHtml('ui_update.help_logs')}</li>
                </ul>
            </div>
        `;
    }
    
    showStatus('error');
}

function showStatus(status) {
    [statusChecking, statusPending, statusRunning, statusSuccess, statusError, statusUptodate, statusMaintenance].forEach(el => {
        if (el) el.hidden = true;
    });
    
    switch (status) {
        case 'checking':
            if (statusChecking) statusChecking.hidden = false;
            break;
        case 'pending':
            if (statusPending) statusPending.hidden = false;
            break;
        case 'running':
            if (statusRunning) statusRunning.hidden = false;
            break;
        case 'success':
            if (statusSuccess) statusSuccess.hidden = false;
            break;
        case 'error':
            if (statusError) statusError.hidden = false;
            break;
        case 'uptodate':
            if (statusUptodate) statusUptodate.hidden = false;
            break;
        case 'wartung':
            if (statusMaintenance) statusMaintenance.hidden = false;
            break;
    }
}

/**
 * For users without update permission: show a notice while migrations are
 * pending, otherwise back to the application.
 */
async function showMaintenanceOrContinue() {
    try {
        const response = await fetch(`${API_URL}/system/migrations`);
        const data = response.ok ? responseData(await response.json()) : null;
        if (data?.has_pending) {
            showStatus('wartung');
            return;
        }
    } catch {
        showStatus('wartung');
        return;
    }
    continueToApp();
}

// Some updates end all sessions (e.g. 043: tokens stored only as hash)
let sessionEnded = false;

async function checkSession() {
    try {
        const response = await fetch(`${API_URL}/auth/me`, { headers: getAuthHeaders() });
        sessionEnded = response.status === 401;
    } catch {
        sessionEnded = false;
    }
    if (sessionEnded) {
        document.getElementById('neu-anmelden-hinweis').hidden = false;
        document.getElementById('btn-continue-text').textContent = t('ui_update.continue_to_login');
    }
}

function continueToApp() {
    if (sessionEnded) {
        localStorage.removeItem('auth_token');
        sessionStorage.removeItem('auth_token');
        window.location.href = 'login.html';
        return;
    }
    window.location.href = 'index.php';
}

/**
 * Contact support (placeholder)
 */
function contactSupport() {
    showAlert(t('ui_update.restore_info'));
}

