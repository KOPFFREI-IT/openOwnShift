/**
 * Audit log (admins only)
 *
 * Filtering, pagination, CSV export and controlled purging.
 */

import { api } from '../../core/api.js';
import { escapeHtml, formatLocalDate, formatDateTime } from '../../core/utils.js';
import { showAlert, showConfirm, showNotification } from '../../ui/dialogs.js';
import { t, tHtml } from '../../core/i18n.js';

// ============================================================================
// State
// ============================================================================

let currentPage = 1;
let totalPages = 1;
let isLoaded = false;
// Pagination of the last loaded list (total and export limit)
let lastPagination = null;

// Action labels
const ACTION_LABELS = {
    // Auth
    'login_success': t('ui_settings.audit_action_login_success'),
    'login_failed': t('ui_settings.audit_action_login_failed'),
    'login_2fa_failed': t('ui_settings.audit_action_login_2fa_failed'),
    'login_2fa_locked': t('ui_settings.audit_action_login_2fa_locked'),
    'sessions_ended': t('ui_settings.audit_action_sessions_ended'),
    'logout': t('ui_settings.audit_action_logout'),
    'password_change': t('ui_settings.audit_action_password_change'),
    'password_change_failed': t('ui_settings.audit_action_password_change_failed'),
    'password_reset': t('ui_settings.audit_action_password_reset'),
    
    // 2FA
    '2fa_enabled': t('ui_settings.audit_action_2fa_enabled'),
    '2fa_disabled': t('ui_settings.audit_action_2fa_disabled'),
    '2fa_admin_reset': t('ui_settings.audit_action_2fa_admin_reset'),
    
    // Users
    'user_create': t('ui_settings.audit_action_user_create'),
    'user_update': t('ui_settings.audit_action_user_update'),
    'user_delete': t('ui_settings.audit_action_user_delete'),
    'user_invitation': t('ui_settings.audit_action_user_invitation'),
    
    // Employees
    'employee_create': t('ui_settings.audit_action_employee_create'),
    'employee_update': t('ui_settings.audit_action_employee_update'),
    'employee_update_self': t('ui_settings.audit_action_employee_update_self'),
    'employee_delete': t('ui_settings.audit_action_employee_delete'),
    'employee_anonymize': t('ui_settings.audit_action_employee_anonymize'),
    
    // Settings
    'settings_general_update': t('ui_settings.audit_action_settings_general_update'),
    'settings_mail_update': t('ui_settings.audit_action_settings_mail_update'),
    'settings_leave_update': t('ui_settings.audit_action_settings_leave_update'),
    'settings_branding_update': t('ui_settings.audit_action_settings_branding_update'),
    'settings_mail_notifications_update': t('ui_settings.audit_action_settings_mail_notifications_update'),
    'settings_display_update': t('ui_settings.audit_action_settings_display_update'),
    'settings_portal_update': t('ui_settings.audit_action_settings_portal_update'),
    'settings_shifts_update': t('ui_settings.audit_action_settings_shifts_update'),
    'settings_lead_labels_update': t('ui_settings.audit_action_settings_lead_labels_update'),
    'area_pool_update': t('ui_settings.audit_action_area_pool_update'),
    
    // Areas
    'area_create': t('ui_settings.audit_action_area_create'),
    'area_update': t('ui_settings.audit_action_area_update'),
    'area_delete': t('ui_settings.audit_action_area_delete'),
    'area_employees_update': t('ui_settings.audit_action_area_employees_update'),

    // Qualifications and planning
    'qualification_create': t('ui_settings.audit_action_qualification_create'),
    'qualification_update': t('ui_settings.audit_action_qualification_update'),
    'qualification_delete': t('ui_settings.audit_action_qualification_delete'),
    'assignment_exception': t('ui_settings.audit_action_assignment_exception'),
    'assignment_exception_self': t('ui_settings.audit_action_assignment_exception_self'),
    'availability_rule_create': t('ui_settings.audit_action_availability_rule_create'),
    'availability_rule_create_self': t('ui_settings.audit_action_availability_rule_create_self'),
    'availability_rule_update': t('ui_settings.audit_action_availability_rule_update'),
    'availability_rule_update_self': t('ui_settings.audit_action_availability_rule_update_self'),
    'availability_rule_delete': t('ui_settings.audit_action_availability_rule_delete'),
    'availability_rule_delete_self': t('ui_settings.audit_action_availability_rule_delete_self'),
    'week_shifts_delete': t('ui_settings.audit_action_week_shifts_delete'),
    'week_release': t('ui_settings.audit_action_week_release'),
    'week_release_edit': t('ui_settings.audit_action_week_release_edit'),
    'week_re_release': t('ui_settings.audit_action_week_re_release'),
    'export_download': t('ui_settings.audit_action_export_download'),
    'mail_bulk_send': t('ui_settings.audit_action_mail_bulk_send'),
    
    // Absences and allowances ("_self": concerns the acting user's own employee)
    'request_approve': t('ui_settings.audit_action_request_approve'),
    'request_approve_self': t('ui_settings.audit_action_request_approve_self'),
    'request_reject': t('ui_settings.audit_action_request_reject'),
    'request_reject_self': t('ui_settings.audit_action_request_reject_self'),
    'cancellation_approve': t('ui_settings.audit_action_cancellation_approve'),
    'cancellation_approve_self': t('ui_settings.audit_action_cancellation_approve_self'),
    'cancellation_reject': t('ui_settings.audit_action_cancellation_reject'),
    'cancellation_reject_self': t('ui_settings.audit_action_cancellation_reject_self'),
    'absence_create': t('ui_settings.audit_action_absence_create'),
    'absence_create_self': t('ui_settings.audit_action_absence_create_self'),
    'absence_update': t('ui_settings.audit_action_absence_update'),
    'absence_update_self': t('ui_settings.audit_action_absence_update_self'),
    'absence_delete': t('ui_settings.audit_action_absence_delete'),
    'absence_delete_self': t('ui_settings.audit_action_absence_delete_self'),
    'allowance_update': t('ui_settings.audit_action_allowance_update'),
    'absences_recalculate': t('ui_settings.audit_action_absences_recalculate'),
    'leave_rules_keep': t('ui_settings.audit_action_leave_rules_keep'),
    'allowance_update_self': t('ui_settings.audit_action_allowance_update_self'),
    'request_auto_approve': t('ui_settings.audit_action_request_auto_approve'),
    'request_withdraw': t('ui_settings.audit_action_request_withdraw'),
    'cancellation_request': t('ui_settings.audit_action_cancellation_request'),

    // Leave rules and calendar
    'leave_blackout_create': t('ui_settings.audit_action_leave_blackout_create'),
    'leave_blackout_delete': t('ui_settings.audit_action_leave_blackout_delete'),
    'company_holiday_create': t('ui_settings.audit_action_company_holiday_create'),
    'company_holiday_update': t('ui_settings.audit_action_company_holiday_update'),
    'company_holiday_delete': t('ui_settings.audit_action_company_holiday_delete'),
    'public_holiday_create': t('ui_settings.audit_action_public_holiday_create'),
    'public_holiday_update': t('ui_settings.audit_action_public_holiday_update'),
    'public_holiday_delete': t('ui_settings.audit_action_public_holiday_delete'),
    'public_holidays_import': t('ui_settings.audit_action_public_holidays_import'),
    'absence_type_create': t('ui_settings.audit_action_absence_type_create'),
    'absence_type_update': t('ui_settings.audit_action_absence_type_update'),
    'absence_type_delete': t('ui_settings.audit_action_absence_type_delete'),
    'special_leave_reason_create': t('ui_settings.audit_action_special_leave_reason_create'),
    'special_leave_reason_update': t('ui_settings.audit_action_special_leave_reason_update'),
    'special_leave_reason_delete': t('ui_settings.audit_action_special_leave_reason_delete'),

    // Communication
    'message_create': t('ui_settings.audit_action_message_create'),
    'message_update': t('ui_settings.audit_action_message_update'),
    'message_delete': t('ui_settings.audit_action_message_delete'),

    // Tokens
    'display_token_create': t('ui_settings.audit_action_display_token_create'),
    'display_token_delete': t('ui_settings.audit_action_display_token_delete'),
    'display_token_update': t('ui_settings.audit_action_display_token_update'),
    'calendar_token_revoke': t('ui_settings.audit_action_calendar_token_revoke'),
    'calendar_token_regenerate': t('ui_settings.audit_action_calendar_token_regenerate'),
    'calendar_access_update': t('ui_settings.audit_action_calendar_access_update'),

    // System
    'backup_download': t('ui_settings.audit_action_backup_download'),
    'logo_upload': t('ui_settings.audit_action_logo_upload'),
    'logo_delete': t('ui_settings.audit_action_logo_delete'),
    'team_link_create': t('ui_settings.audit_action_team_link_create'),
    'display_pin_failed': t('ui_settings.audit_action_display_pin_failed'),
    'team_link_delete': t('ui_settings.audit_action_team_link_delete'),
    
    // Audit
    'audit_log_purge': t('ui_settings.audit_action_audit_log_purge'),
    'audit_log_export': t('ui_settings.audit_action_audit_log_export'),
    'audit_retention_update': t('ui_settings.audit_action_audit_retention_update'),
    'data_retention_update': t('ui_settings.audit_action_data_retention_update'),
    'data_cleanup_export': t('ui_settings.audit_action_data_cleanup_export'),
    'data_cleanup_execute': t('ui_settings.audit_action_data_cleanup_execute')
};

// ============================================================================
// Init
// ============================================================================

/**
 * Registers listeners on first open; reloads on every open so new entries
 * appear
 */
export function initAuditLog() {
    if (!isLoaded) {
        isLoaded = true;
        setupEventListeners();
    }
    loadStats();
    loadAuditLog();
}

function setupEventListeners() {
    const periodSelect = document.getElementById('audit-filter-period');
    if (periodSelect) {
        periodSelect.addEventListener('change', () => {
            const customDates = document.getElementById('audit-custom-dates');
            if (customDates) {
                customDates.hidden = periodSelect.value !== 'custom';
            }
        });
    }

    const filterBtn = document.getElementById('audit-filter-apply');
    if (filterBtn) {
        filterBtn.addEventListener('click', () => {
            currentPage = 1;
            loadAuditLog();
        });
    }

    // Search on Enter
    const searchInput = document.getElementById('audit-filter-search');
    if (searchInput) {
        searchInput.addEventListener('keypress', (e) => {
            if (e.key === 'Enter') {
                currentPage = 1;
                loadAuditLog();
            }
        });
    }

    const exportBtn = document.getElementById('audit-export-csv');
    if (exportBtn) {
        exportBtn.addEventListener('click', exportCSV);
    }

    // Paging
    const prevBtn = document.getElementById('audit-page-prev');
    const nextBtn = document.getElementById('audit-page-next');
    if (prevBtn) prevBtn.addEventListener('click', () => { if (currentPage > 1) { currentPage--; loadAuditLog(); } });
    if (nextBtn) nextBtn.addEventListener('click', () => { if (currentPage < totalPages) { currentPage++; loadAuditLog(); } });

    const saveRetentionBtn = document.getElementById('audit-save-retention');
    if (saveRetentionBtn) {
        saveRetentionBtn.addEventListener('click', saveRetention);
    }

    const purgeBtn = document.getElementById('audit-purge-btn');
    if (purgeBtn) {
        purgeBtn.addEventListener('click', purgeAuditLog);
    }
}

// ============================================================================
// Loading
// ============================================================================

function getFilterParams() {
    const params = new URLSearchParams();
    
    const period = document.getElementById('audit-filter-period')?.value || '';
    const now = new Date();
    
    // Period presets use the local date (not toISOString/UTC)
    if (period === 'today') {
        params.set('date_from', formatLocalDate(now));
        params.set('date_to', formatLocalDate(now));
    } else if (period === '7days') {
        const from = new Date(now);
        from.setDate(from.getDate() - 7);
        params.set('date_from', formatLocalDate(from));
    } else if (period === '30days') {
        const from = new Date(now);
        from.setDate(from.getDate() - 30);
        params.set('date_from', formatLocalDate(from));
    } else if (period === '90days') {
        const from = new Date(now);
        from.setDate(from.getDate() - 90);
        params.set('date_from', formatLocalDate(from));
    } else if (period === 'custom') {
        const from = document.getElementById('audit-filter-from')?.value;
        const to = document.getElementById('audit-filter-to')?.value;
        if (from) params.set('date_from', from);
        if (to) params.set('date_to', to);
    }

    const action = document.getElementById('audit-filter-action')?.value || '';
    if (action) params.set('action', action);

    const search = document.getElementById('audit-filter-search')?.value?.trim() || '';
    if (search) params.set('search', search);

    return params;
}

async function loadStats() {
    try {
        const stats = await api.get('admin/audit-log/stats');
        
        const totalEl = document.getElementById('audit-stat-total');
        const todayEl = document.getElementById('audit-stat-today');
        const weekEl = document.getElementById('audit-stat-week');
        const monthEl = document.getElementById('audit-stat-month');
        
        if (totalEl) totalEl.textContent = stats.total?.toLocaleString('de-DE') || '0';
        if (todayEl) todayEl.textContent = stats.today?.toLocaleString('de-DE') || '0';
        if (weekEl) weekEl.textContent = stats.last_7_days?.toLocaleString('de-DE') || '0';
        if (monthEl) monthEl.textContent = stats.last_30_days?.toLocaleString('de-DE') || '0';

        // Fill the action filter
        const actionSelect = document.getElementById('audit-filter-action');
        if (actionSelect && stats.available_actions) {
            // Keep the first option ("Alle Aktionen")
            while (actionSelect.options.length > 1) {
                actionSelect.remove(1);
            }
            stats.available_actions.forEach(action => {
                const opt = document.createElement('option');
                opt.value = action;
                opt.textContent = ACTION_LABELS[action] || action;
                actionSelect.appendChild(opt);
            });
        }

        // Retention period and toggle
        const settings = await api.get('admin/audit-log/retention');
        const retentionSelect = document.getElementById('audit-retention-months');
        if (retentionSelect) retentionSelect.value = String(settings.retention_months);
        const active = document.getElementById('audit-aktiv');
        if (active) active.checked = settings.active;
    } catch (error) {
        console.error('Failed to load the audit statistics:', error);
    }
}

async function loadAuditLog() {
    const tbody = document.getElementById('audit-log-tbody');
    if (!tbody) return;

    tbody.innerHTML = `<tr><td colspan="6" class="settings-table-empty">${tHtml('ui_settings.audit_loading')}</td></tr>`;

    try {
        const params = getFilterParams();
        params.set('page', String(currentPage));
        params.set('per_page', '50');

        const result = await api.get('admin/audit-log?' + params.toString());
        
        if (!result || !result.items) {
            tbody.innerHTML = `<tr><td colspan="6" class="settings-table-empty">${tHtml('ui_settings.audit_no_entries')}</td></tr>`;
            return;
        }

        const entries = result.items;
        const pagination = result.pagination;
        lastPagination = pagination;
        totalPages = pagination?.total_pages || 1;

        if (entries.length === 0) {
            tbody.innerHTML = `<tr><td colspan="6" class="settings-table-empty">${tHtml('ui_settings.audit_no_entries_period')}</td></tr>`;
        } else {
            tbody.innerHTML = entries.map(entry => renderRow(entry)).join('');
        }

        updatePagination(pagination);
    } catch (error) {
        console.error('Failed to load the audit log:', error);
        tbody.innerHTML = `<tr><td colspan="6" class="settings-table-empty">${tHtml('ui_settings.audit_load_failed')}</td></tr>`;
    }
}

// ============================================================================
// Rendering
// ============================================================================

function renderRow(entry) {
    const timestamp = formatTimestamp(entry.timestamp);
    const actionLabel = ACTION_LABELS[entry.action] || entry.action;
    const actionClass = getActionClass(entry.action);
    const details = renderDetails(entry);

    return `<tr class="audit-row">
        <td class="audit-cell-muted u-nowrap">${escapeHtml(timestamp)}</td>
        <td>${escapeHtml(entry.username || '-')}</td>
        <td><span class="audit-action audit-action-${actionClass}">${escapeHtml(actionLabel)}</span></td>
        <td>${escapeHtml(entry.entity_name || entry.entity_id || '-')}</td>
        <td class="audit-cell-muted audit-details" title="${escapeHtml(details)}">${escapeHtml(details)}</td>
        <td class="audit-cell-muted">${escapeHtml(entry.ip_address || '-')}</td>
    </tr>`;
}

function formatTimestamp(ts) {
    return formatDateTime(ts, { withTime: true, withSeconds: true }) || '-';
}

/** Colour of the action (class audit-action-…) */
function getActionClass(action) {
    // Highlight decisions about one's own employee record
    if (action?.endsWith('_self')) return 'self';
    if (action?.includes('failed') || action?.includes('delete') || action === 'audit_log_purge') return 'danger';
    if (action?.includes('create') || action?.includes('success') || action?.includes('enabled')) return 'success';
    if (action?.includes('update') || action?.includes('change')) return 'change';
    return 'neutral';
}

/** Compact data of an entry; the old data when there is no new data (e.g. deletions) */
function renderDetails(entry) {
    const data = entry.new_data ?? entry.old_data;
    if (!data) return '';

    if (typeof data === 'object') {
        const parts = [];

        if (data.changes) {
            for (const [key, val] of Object.entries(data.changes)) {
                if (typeof val === 'object' && val.old !== undefined) {
                    parts.push(`${key}: ${val.old} → ${val.new}`);
                } else {
                    parts.push(`${key}: ${val}`);
                }
            }
        } else {
            for (const [key, val] of Object.entries(data)) {
                if (val !== null && val !== undefined && key !== 'password') {
                    parts.push(`${key}: ${typeof val === 'object' ? JSON.stringify(val) : val}`);
                }
            }
        }
        return parts.join(', ');
    }
    
    return String(data);
}

function updatePagination(pagination) {
    const infoEl = document.getElementById('audit-pagination-info');
    const prevBtn = document.getElementById('audit-page-prev');
    const nextBtn = document.getElementById('audit-page-next');

    if (pagination && infoEl) {
        const from = ((pagination.page - 1) * pagination.per_page) + 1;
        const to = Math.min(pagination.page * pagination.per_page, pagination.total);
        infoEl.textContent = t('ui_settings.audit_pagination', { from, to, total: pagination.total.toLocaleString('de-DE') });
    }

    if (prevBtn) prevBtn.disabled = currentPage <= 1;
    if (nextBtn) nextBtn.disabled = currentPage >= totalPages;
}

// ============================================================================
// Actions
// ============================================================================

async function exportCSV() {
    try {
        const params = getFilterParams();
        if (lastPagination && lastPagination.total > lastPagination.export_limit && !await showConfirm(
            t('ui_settings.audit_export_limited', {
                limit: lastPagination.export_limit.toLocaleString('de-DE'),
                total: lastPagination.total.toLocaleString('de-DE')
            }))) {
            return;
        }
        await api.download(`admin/audit-log/export?${params.toString()}`, `audit-log-export-${formatLocalDate(new Date())}.csv`);
    } catch (error) {
        console.error('CSV export failed:', error);
        if (!error.alreadyShown) await showAlert(t('ui_settings.audit_export_failed'));
    }
}

async function saveRetention() {
    const select = document.getElementById('audit-retention-months');
    if (!select) return;

    const months = parseInt(select.value, 10);
    const active = document.getElementById('audit-aktiv')?.checked ?? true;
    if (!active && !await showConfirm(t('ui_settings.audit_disable_confirm'))) {
        return;
    }

    try {
        await api.put('admin/audit-log/retention', { retention_months: months, active });
        await showAlert(active
            ? t('ui_settings.audit_saved_on', { months })
            : t('ui_settings.audit_saved_off', { months }));
    } catch (error) {
        console.error('Failed to save the audit log settings:', error);
        if (!error.alreadyShown) await showAlert(t('ui_settings.audit_save_failed'));
    }
}

async function purgeAuditLog() {
    const select = document.getElementById('audit-retention-months');
    if (!select) return;

    const months = parseInt(select.value, 10);

    try {
        // Preview first
        const preview = await api.post('admin/audit-log/purge', { older_than_months: months, confirm: false });
        
        if (!preview?.affected_count) {
            showAlert(t('ui_settings.audit_nothing_to_purge'));
            return;
        }

        const confirmed = await showConfirm(
            t('ui_settings.audit_purge_confirm', { count: preview.affected_count, months, date: preview.cutoff_date })
        );

        if (!confirmed) return;

        const result = await api.post('admin/audit-log/purge', { older_than_months: months, confirm: true });
        
        showNotification(t('ui_settings.audit_purged', { count: result?.deleted_count || 0 }), 'success');
        
        loadStats();
        loadAuditLog();
    } catch (error) {
        console.error('Audit log purge failed:', error);
        if (!error.alreadyShown) showAlert(t('ui_settings.audit_purge_failed'));
    }
}
