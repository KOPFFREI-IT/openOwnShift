<?php
/**
 * API entry point: defines all routes and dispatches the request
 */

require_once __DIR__ . '/bootstrap.php';

$router = new Router();

$path = $_SERVER['PATH_INFO'] ?? '/';
$path = trim($path, '/');
$method = $_SERVER['REQUEST_METHOD'];

// While migrations are pending the schema does not match the code. Only what
// login and the update assistant need stays reachable (also "forgot password",
// in case the admin no longer knows theirs).
$withoutCurrentSchema = [
    'POST auth/login',
    'POST auth/logout',
    'GET auth/me',
    'POST auth/change-password',
    'POST auth/forgot-password',
    'POST auth/validate-reset-token',
    'POST auth/reset-password',
    'GET system/version',
    'GET settings/password-requirements',
    'GET settings/branding',
    'GET system/backup',   // backup before the update (admins only)
    'GET system/migrations',
    'POST system/migrations/run',
];
if (!in_array("$method $path", $withoutCurrentSchema, true) && Registry::get('migrations')->hasPendingMigrations()) {
    ApiResponse::error(t('common.update_running'), 503, 'update_required')->send();
    exit;
}

// === AUTH (without middleware) ===
$router->post('/auth/login', 'AuthController', 'login');
$router->post('/auth/logout', 'AuthController', 'logout');
$router->get('/auth/me', 'AuthController', 'me');
$router->post('/auth/change-password', 'AuthController', 'changePassword', ['AuthMiddleware']);
$router->get('/auth/sessions', 'AuthController', 'sessions', ['AuthMiddleware']);
$router->delete('/auth/sessions', 'AuthController', 'endSessions', ['AuthMiddleware']);
$router->delete('/auth/sessions/{id}', 'AuthController', 'endSessions', ['AuthMiddleware']);
$router->post('/auth/forgot-password', 'AuthController', 'forgotPassword');
$router->post('/auth/validate-reset-token', 'AuthController', 'validateResetToken');
$router->post('/auth/reset-password', 'AuthController', 'resetPassword');

// Two-factor authentication
$router->get('/auth/2fa/status', 'AuthController', 'get2FAStatus', ['AuthMiddleware']);
$router->post('/auth/2fa/setup', 'AuthController', 'setup2FA', ['AuthMiddleware']);
$router->post('/auth/2fa/verify-setup', 'AuthController', 'verifySetup2FA', ['AuthMiddleware']);
$router->post('/auth/2fa/disable', 'AuthController', 'disable2FA', ['AuthMiddleware']);
$router->post('/auth/2fa/regenerate-backup-codes', 'AuthController', 'regenerateBackupCodes', ['AuthMiddleware']);
$router->post('/auth/2fa/admin-reset', 'AuthController', 'adminReset2FA', ['AuthMiddleware']);
$router->get('/auth/2fa/users', 'AuthController', 'get2FAUsers', ['AuthMiddleware']);

// === USERS ===
$router->get('/users', 'UserController', 'list', ['AuthMiddleware']);
$router->post('/users', 'UserController', 'create', ['AuthMiddleware']);
$router->put('/users/{id}', 'UserController', 'update', ['AuthMiddleware']);
$router->delete('/users/{id}', 'UserController', 'delete', ['AuthMiddleware']);

// === AREAS ===
$router->get('/qualifications', 'QualificationsController', 'list', ['AuthMiddleware']);
$router->post('/qualifications', 'QualificationsController', 'create', ['AuthMiddleware']);
$router->put('/qualifications/{id}', 'QualificationsController', 'update', ['AuthMiddleware']);
$router->delete('/qualifications/{id}', 'QualificationsController', 'delete', ['AuthMiddleware']);
$router->get('/areas', 'AreasController', 'list', ['AuthMiddleware']);
$router->post('/areas', 'AreasController', 'create', ['AuthMiddleware']);
$router->put('/areas/{id}', 'AreasController', 'update', ['AuthMiddleware']);
$router->delete('/areas/{id}', 'AreasController', 'delete', ['AuthMiddleware']);
$router->get('/areas/{id}/employees', 'AreasController', 'getEmployees', ['AuthMiddleware']);
$router->post('/areas/{id}/employees/bulk', 'AreasController', 'bulkEmployees', ['AuthMiddleware']);
$router->get('/areas/{id}/pools/{kind}', 'AreasController', 'getPool', ['AuthMiddleware']);
$router->post('/areas/{id}/pools/{kind}', 'AreasController', 'updatePool', ['AuthMiddleware']);

// === EMPLOYEES ===
$router->get('/employees', 'EmployeesController', 'list', ['AuthMiddleware']);
$router->post('/employees', 'EmployeesController', 'create', ['AuthMiddleware']);
$router->get('/employees/{id}/monthly-shifts', 'EmployeesController', 'getMonthlyShifts', ['AuthMiddleware']);
$router->put('/employees/{id}', 'EmployeesController', 'update', ['AuthMiddleware']);
$router->post('/employees/{id}/send-invitation', 'EmployeesController', 'sendInvitation', ['AuthMiddleware']);
$router->post('/employees/{id}/create-user', 'EmployeesController', 'createUserAccount', ['AuthMiddleware']);
$router->post('/employees/{id}/recalculate-absences', 'EmployeesController', 'recalculateAbsences', ['AuthMiddleware']);
$router->get('/employees/{id}/future-assignments', 'EmployeesController', 'futureAssignments', ['AuthMiddleware']);
$router->post('/employees/{id}/anonymize', 'EmployeesController', 'anonymize', ['AuthMiddleware']);
$router->delete('/employees/{id}', 'EmployeesController', 'delete', ['AuthMiddleware']);

// === SHIFTS ===
// Specific routes first
$router->post('/shifts/variant', 'ShiftsController', 'createVariant', ['AuthMiddleware']);
$router->get('/shifts/{year}/{week}', 'ShiftsController', 'listByWeek', ['AuthMiddleware']);
$router->post('/shifts', 'ShiftsController', 'create', ['AuthMiddleware']);
$router->put('/shifts/{id}', 'ShiftsController', 'update', ['AuthMiddleware']);
$router->delete('/shifts/{id}', 'ShiftsController', 'delete', ['AuthMiddleware']);

// === ASSIGNMENTS ===
// Single assignments (one employee to one shift)
$router->post('/assignments', 'AssignmentsController', 'add', ['AuthMiddleware']);
$router->delete('/assignments', 'AssignmentsController', 'remove', ['AuthMiddleware']);
// Whole week
$router->get('/assignments/{year}/{week}', 'AssignmentsController', 'list', ['AuthMiddleware']);

// === WEEKS ===
$router->get('/weeks/current', 'AssignmentsController', 'getCurrentWeek', ['AuthMiddleware']);
$router->get('/weeks/{year}/{week}', 'AssignmentsController', 'getWeek', ['AuthMiddleware']);

// === SHIFT LEADS ===
// Like /assignments: year, week, shift, date and employee in the body
$router->get('/assignments/leads/{year}/{week}', 'AssignmentsController', 'listLeads', ['AuthMiddleware']);
$router->post('/assignments/lead', 'AssignmentsController', 'addLead', ['AuthMiddleware']);
$router->delete('/assignments/lead', 'AssignmentsController', 'removeLead', ['AuthMiddleware']);

// === ABSENCES ===
// Specific routes first (pattern matching)
$router->get('/absences/week/{year}/{week}', 'AbsencesController', 'listByWeek', ['AuthMiddleware']);
$router->get('/absences/check', 'AbsencesController', 'check', ['AuthMiddleware']);
$router->get('/absences', 'AbsencesController', 'list', ['AuthMiddleware']);
$router->post('/absences', 'AbsencesController', 'create', ['AuthMiddleware']);
$router->put('/absences/{id}', 'AbsencesController', 'update', ['AuthMiddleware']);
$router->delete('/absences/{id}', 'AbsencesController', 'delete', ['AuthMiddleware']);
$router->get('/absence-types', 'AbsencesController', 'listTypes', ['AuthMiddleware']);

// === AVAILABILITY RULES ===
$router->get('/availability-rules', 'AvailabilityRulesController', 'list', ['AuthMiddleware']);
$router->post('/availability-rules', 'AvailabilityRulesController', 'create', ['AuthMiddleware']);
$router->put('/availability-rules/{id}', 'AvailabilityRulesController', 'update', ['AuthMiddleware']);
$router->put('/availability-rules/{id}/toggle', 'AvailabilityRulesController', 'toggle', ['AuthMiddleware']);
$router->delete('/availability-rules/{id}', 'AvailabilityRulesController', 'delete', ['AuthMiddleware']);

// === EXPORTS ===
// Create an export token (must come before the GET routes)
$router->post('/export-token', 'ExportController', 'createExportToken', ['AuthMiddleware']);
// Specific routes first
$router->get('/export/ics-bulk/{year}/{week}', 'ExportController', 'exportICSBulk', ['AuthMiddleware']);
$router->get('/export/ics/{employee_id}', 'ExportController', 'exportICS', ['AuthMiddleware']);
$router->get('/export/employees/{year}/{week}', 'ExportController', 'exportEmployees', ['AuthMiddleware']);
$router->get('/export/areas/{year}/{week}', 'ExportController', 'exportAreas', ['AuthMiddleware']);
$router->get('/export/timeline/{year}/{week}', 'ExportController', 'exportTimeline', ['AuthMiddleware']);

// === REPORTS ===
$router->get('/reports/month', 'ReportsController', 'getMonthReport', ['AuthMiddleware']);
$router->get('/reports/week/{year}/{week}', 'ReportsController', 'getWeekTargets', ['AuthMiddleware']);


// === PUBLIC HOLIDAYS ===
$router->get('/public-holidays/range', 'PublicHolidaysController', 'range', ['AuthMiddleware']);
$router->get('/public-holidays/check', 'PublicHolidaysController', 'check', ['AuthMiddleware']);
$router->post('/public-holidays/import', 'PublicHolidaysController', 'import', ['AuthMiddleware']);
$router->post('/public-holidays/import-preview', 'PublicHolidaysController', 'importPreview', ['AuthMiddleware']);
$router->get('/public-holidays/{id}', 'PublicHolidaysController', 'get', ['AuthMiddleware']);
$router->get('/public-holidays', 'PublicHolidaysController', 'list', ['AuthMiddleware']);
$router->post('/public-holidays', 'PublicHolidaysController', 'create', ['AuthMiddleware']);
$router->put('/public-holidays/{id}', 'PublicHolidaysController', 'update', ['AuthMiddleware']);
$router->delete('/public-holidays/{id}', 'PublicHolidaysController', 'delete', ['AuthMiddleware']);

// === SYSTEM (version, backup, database updates) ===
$router->get('/system/version', 'SystemController', 'getVersion', []);
$router->get('/system/backup', 'SystemController', 'downloadBackup', ['AuthMiddleware']);
$router->get('/system/warnings', 'SystemController', 'warnings', ['AuthMiddleware']);
$router->get('/system/migrations', 'SystemController', 'migrations', []);
$router->post('/system/migrations/run', 'SystemController', 'runMigrations', ['AuthMiddleware']);

// === SETTINGS ===
// Public endpoints (without auth): branding, password requirements
$router->get('/settings/branding', 'SettingsController', 'getBranding', []);
$router->put('/settings/branding', 'SettingsController', 'updateBranding', ['AuthMiddleware']);
$router->post('/settings/logo', 'SettingsController', 'uploadLogo', ['AuthMiddleware']);
$router->delete('/settings/logo', 'SettingsController', 'deleteLogo', ['AuthMiddleware']);
$router->post('/settings/favicon', 'SettingsController', 'regenerateFavicon', ['AuthMiddleware']);
$router->get('/settings/mail', 'SettingsController', 'getMail', ['AuthMiddleware']);
$router->put('/settings/mail', 'SettingsController', 'updateMail', ['AuthMiddleware']);
$router->get('/settings/mail-notifications', 'SettingsController', 'getMailNotifications', ['AuthMiddleware']);
$router->put('/settings/mail-notifications', 'SettingsController', 'updateMailNotifications', ['AuthMiddleware']);
$router->get('/settings/lead-labels', 'SettingsController', 'getLeadLabels', ['AuthMiddleware']);
$router->put('/settings/lead-labels', 'SettingsController', 'updateLeadLabels', ['AuthMiddleware']);
// Without sign-in: the "reset password" page shows the rules
$router->get('/settings/password-requirements', 'SettingsController', 'getPasswordRequirements', []);
$router->get('/settings/general', 'SettingsController', 'getGeneral', ['AuthMiddleware']);
$router->put('/settings/general', 'SettingsController', 'updateGeneral', ['AuthMiddleware']);
$router->get('/settings/shifts', 'SettingsController', 'getShifts', ['AuthMiddleware']);
$router->put('/settings/shifts', 'SettingsController', 'updateShifts', ['AuthMiddleware']);

// === MAIL ===
$router->post('/email/send-ics', 'EmailController', 'sendIcs', ['AuthMiddleware']);
$router->post('/email/send-bulk', 'EmailController', 'sendBulk', ['AuthMiddleware']);
$router->post('/email/test', 'EmailController', 'sendTestEmail', ['AuthMiddleware']);

// === TEMPLATES ===
// Week templates
$router->get('/week-templates', 'WeekTemplatesController', 'list', ['AuthMiddleware']);
$router->get('/week-templates/{id}', 'WeekTemplatesController', 'get', ['AuthMiddleware']);
$router->post('/week-templates', 'WeekTemplatesController', 'create', ['AuthMiddleware']);
$router->put('/week-templates/{id}', 'WeekTemplatesController', 'update', ['AuthMiddleware']);
$router->delete('/week-templates/{id}', 'WeekTemplatesController', 'delete', ['AuthMiddleware']);
$router->post('/week-templates/{id}/apply', 'WeekTemplatesController', 'apply', ['AuthMiddleware']);

// Import and copy
$router->post('/import/shifts', 'ImportController', 'importShifts', ['AuthMiddleware']);

// Shift templates
$router->get('/shift-templates', 'ShiftTemplatesController', 'list', ['AuthMiddleware']);
$router->post('/shift-templates', 'ShiftTemplatesController', 'create', ['AuthMiddleware']);
$router->put('/shift-templates/{id}', 'ShiftTemplatesController', 'update', ['AuthMiddleware']);
$router->delete('/shift-templates/{id}', 'ShiftTemplatesController', 'delete', ['AuthMiddleware']);
$router->post('/shift-templates/{id}/toggle', 'ShiftTemplatesController', 'toggle', ['AuthMiddleware']);
$router->post('/shift-templates/generate', 'ShiftTemplatesController', 'generate', ['AuthMiddleware']);
$router->post('/shift-templates/generate-manual', 'ShiftTemplatesController', 'generateManual', ['AuthMiddleware']);

// === CALENDAR FEED ===
// Public ICS feed (protected by token, no sign-in)
$router->get('/calendar/{token}', 'CalendarController', 'getICSFeed', []);

// Portal settings
$router->get('/settings/portal', 'CalendarController', 'getSettings', ['AuthMiddleware']);
$router->put('/settings/portal', 'CalendarController', 'updateSettings', ['AuthMiddleware']);

// Week releases
$router->get('/week-releases/check/{year}/{week}', 'WeekReleasesController', 'check', ['AuthMiddleware']);
$router->get('/week-releases/warnings/{year}/{week}', 'WeekReleasesController', 'warnings', ['AuthMiddleware']);
$router->get('/week-releases/changes/{year}/{week}', 'WeekReleasesController', 'changes', ['AuthMiddleware']);
$router->post('/week-releases/re-release', 'WeekReleasesController', 'reRelease', ['AuthMiddleware']);
$router->get('/week-releases', 'WeekReleasesController', 'list', ['AuthMiddleware']);
$router->post('/week-releases', 'WeekReleasesController', 'create', ['AuthMiddleware']);
$router->delete('/week-releases/{year}/{week}', 'WeekReleasesController', 'delete', ['AuthMiddleware']);

// Token management (admin)
$router->get('/admin/calendar-tokens', 'CalendarController', 'getAdminTokens', ['AuthMiddleware']);
$router->post('/admin/calendar-tokens/{employee_id}/revoke', 'CalendarController', 'revokeToken', ['AuthMiddleware']);
$router->put('/admin/calendar-tokens/{employee_id}/toggle-access', 'CalendarController', 'toggleEmployeeAccess', ['AuthMiddleware']);

// === EMPLOYEE PORTAL ===
// Specific routes first
$router->get('/portal/calendar-token', 'CalendarController', 'getEmployeeTokenStatus', ['AuthMiddleware']);
$router->post('/portal/calendar-token', 'CalendarController', 'createEmployeeToken', ['AuthMiddleware']);
$router->get('/portal/schedule', 'PortalController', 'getSchedule', ['AuthMiddleware']);
$router->get('/portal/shifts', 'PortalController', 'getOwnShifts', ['AuthMiddleware']);
$router->get('/portal/absences', 'PortalController', 'getOwnAbsences', ['AuthMiddleware']);
$router->get('/portal/availability-rules', 'PortalController', 'getOwnAvailabilityRules', ['AuthMiddleware']);
$router->get('/portal/profile', 'PortalController', 'getOwnProfile', ['AuthMiddleware']);
$router->put('/portal/profile', 'PortalController', 'updateOwnProfile', ['AuthMiddleware']);
$router->get('/portal/monthly-stats', 'PortalController', 'getMonthlyStats', ['AuthMiddleware']);

// === LEAVE ===
// Employees
$router->get('/leave/allowance', 'LeaveController', 'allowance', ['AuthMiddleware']);
$router->get('/leave/requests/mine', 'LeaveController', 'myRequests', ['AuthMiddleware']);
$router->post('/leave/requests', 'LeaveController', 'request', ['AuthMiddleware']);
$router->delete('/leave/requests/{id}', 'LeaveController', 'withdraw', ['AuthMiddleware']);
$router->get('/leave/check', 'LeaveController', 'check', ['AuthMiddleware']);
$router->get('/leave/deadline-status', 'LeaveController', 'deadlineStatus', ['AuthMiddleware']);
$router->get('/leave/team-calendar', 'LeaveController', 'teamCalendar', ['AuthMiddleware']);
$router->get('/leave/types/requestable', 'LeaveController', 'requestableTypes', ['AuthMiddleware']);
$router->get('/leave/special-leave-reasons', 'LeaveController', 'specialLeaveReasons', ['AuthMiddleware']);
$router->get('/leave/special-leave-end', 'LeaveController', 'specialLeaveEnd', ['AuthMiddleware']);
$router->get('/leave/substitutes', 'LeaveController', 'substitutes', ['AuthMiddleware']);

// Managers
$router->get('/leave/admin/requests', 'LeaveAdminController', 'listRequests', ['AuthMiddleware']);
$router->post('/leave/admin/requests/{id}/approve', 'LeaveAdminController', 'approve', ['AuthMiddleware']);
$router->post('/leave/admin/requests/{id}/reject', 'LeaveAdminController', 'reject', ['AuthMiddleware']);
$router->get('/leave/admin/allowances', 'LeaveAllowancesController', 'list', ['AuthMiddleware']);
$router->post('/leave/admin/allowances', 'LeaveAllowancesController', 'create', ['AuthMiddleware']);
$router->get('/leave/admin/allowances/employee/{id}', 'LeaveAllowancesController', 'listForEmployee', ['AuthMiddleware']);
$router->put('/leave/admin/allowances/{id}', 'LeaveAllowancesController', 'update', ['AuthMiddleware']);
$router->get('/leave/admin/count', 'LeaveAdminController', 'countPending', ['AuthMiddleware']);
$router->get('/settings/leave', 'LeaveAdminController', 'getSettings', ['AuthMiddleware']);
$router->put('/settings/leave', 'LeaveAdminController', 'updateSettings', ['AuthMiddleware']);

// Absence types
$router->get('/leave/admin/absence-types', 'AbsenceTypesController', 'list', ['AuthMiddleware']);
$router->post('/leave/admin/absence-types', 'AbsenceTypesController', 'create', ['AuthMiddleware']);
$router->put('/leave/admin/absence-types/{id}', 'AbsenceTypesController', 'update', ['AuthMiddleware']);
$router->delete('/leave/admin/absence-types/{id}', 'AbsenceTypesController', 'delete', ['AuthMiddleware']);

// Special leave reasons
$router->get('/leave/admin/special-leave-reasons', 'AbsenceTypesController', 'listSpecialLeaveReasons', ['AuthMiddleware']);
$router->post('/leave/admin/special-leave-reasons', 'AbsenceTypesController', 'createSpecialLeaveReason', ['AuthMiddleware']);
$router->put('/leave/admin/special-leave-reasons/{id}', 'AbsenceTypesController', 'updateSpecialLeaveReason', ['AuthMiddleware']);
$router->delete('/leave/admin/special-leave-reasons/{id}', 'AbsenceTypesController', 'deleteSpecialLeaveReason', ['AuthMiddleware']);

// Area absences (team overview for a request)
$router->get('/leave/admin/area-absences', 'LeaveAdminController', 'areaAbsences', ['AuthMiddleware']);

// Leave blackouts
$router->get('/leave/admin/blackouts', 'LeaveAdminController', 'listBlackouts', ['AuthMiddleware']);
$router->post('/leave/admin/blackouts', 'LeaveAdminController', 'createBlackout', ['AuthMiddleware']);
$router->delete('/leave/admin/blackouts/{id}', 'LeaveAdminController', 'deleteBlackout', ['AuthMiddleware']);

// Company holidays
$router->get('/company-holidays/preview', 'CompanyHolidaysController', 'preview', ['AuthMiddleware']);
$router->get('/company-holidays/range', 'CompanyHolidaysController', 'range', ['AuthMiddleware']);
$router->get('/company-holidays/{id}', 'CompanyHolidaysController', 'get', ['AuthMiddleware']);
$router->get('/company-holidays', 'CompanyHolidaysController', 'list', ['AuthMiddleware']);
$router->post('/company-holidays', 'CompanyHolidaysController', 'create', ['AuthMiddleware']);
$router->put('/company-holidays/{id}', 'CompanyHolidaysController', 'update', ['AuthMiddleware']);
$router->delete('/company-holidays/{id}', 'CompanyHolidaysController', 'delete', ['AuthMiddleware']);

// Year end

// Cancellation
$router->post('/leave/requests/{id}/cancel-request', 'LeaveController', 'requestCancellation', ['AuthMiddleware']);
$router->post('/leave/admin/requests/{id}/cancel-approve', 'LeaveAdminController', 'approveCancellation', ['AuthMiddleware']);
$router->post('/leave/admin/requests/{id}/cancel-reject', 'LeaveAdminController', 'rejectCancellation', ['AuthMiddleware']);

// === MESSAGES ===
// Specific routes first
$router->get('/messages/unread', 'MessagesController', 'unread', ['AuthMiddleware']);
$router->get('/messages/archive', 'MessagesController', 'archive', ['AuthMiddleware']);
$router->get('/messages/schedule', 'MessagesController', 'schedule', ['AuthMiddleware']);
$router->post('/messages/read-all', 'MessagesController', 'markAllRead', ['AuthMiddleware']);
$router->post('/messages/{id}/read', 'MessagesController', 'markRead', ['AuthMiddleware']);
$router->post('/messages/{id}/response', 'MessagesController', 'respond', ['AuthMiddleware']);
$router->get('/messages/{id}/responses', 'MessagesController', 'responses', ['AuthMiddleware']);
$router->get('/messages', 'MessagesController', 'list', ['AuthMiddleware']);
$router->post('/messages', 'MessagesController', 'create', ['AuthMiddleware']);
$router->put('/messages/{id}', 'MessagesController', 'update', ['AuthMiddleware']);
$router->delete('/messages/{id}', 'MessagesController', 'delete', ['AuthMiddleware']);

// === DATA CLEANUP (admin only) ===
$router->get('/admin/data-cleanup/preview', 'DataCleanupController', 'preview', ['AuthMiddleware']);
$router->get('/admin/data-cleanup/stats', 'DataCleanupController', 'stats', ['AuthMiddleware']);
$router->get('/admin/data-cleanup/export', 'DataCleanupController', 'export', ['AuthMiddleware']);
$router->get('/admin/data-cleanup/check', 'DataCleanupController', 'check', ['AuthMiddleware']);
$router->get('/admin/data-cleanup/retention', 'DataCleanupController', 'getRetention', ['AuthMiddleware']);
$router->put('/admin/data-cleanup/retention', 'DataCleanupController', 'updateRetention', ['AuthMiddleware']);
$router->post('/admin/data-cleanup/execute', 'DataCleanupController', 'execute', ['AuthMiddleware']);

// === AUDIT LOG (admin only) ===
$router->get('/admin/audit-log/stats', 'AuditLogController', 'getStats', ['AuthMiddleware']);
$router->get('/admin/audit-log/export', 'AuditLogController', 'export', ['AuthMiddleware']);
$router->get('/admin/audit-log/retention', 'AuditLogController', 'getRetention', ['AuthMiddleware']);
$router->put('/admin/audit-log/retention', 'AuditLogController', 'updateRetention', ['AuthMiddleware']);
$router->post('/admin/audit-log/purge', 'AuditLogController', 'purge', ['AuthMiddleware']);
$router->get('/admin/audit-log', 'AuditLogController', 'list', ['AuthMiddleware']);

// === TEAM LINK AND DISPLAY ===
// Public (no AuthMiddleware; protected by token or PIN)
$router->get('/team-link', 'TeamLinkController', 'getLink', ['AuthMiddleware']);
$router->post('/team-link', 'TeamLinkController', 'renewLink', ['AuthMiddleware']);
$router->delete('/team-link', 'TeamLinkController', 'deleteLink', ['AuthMiddleware']);
$router->post('/team-link/view', 'TeamLinkController', 'publicWeek', []);

$router->get('/display/auth-info', 'DisplayController', 'getAuthInfo', []);
$router->post('/display/auth', 'DisplayController', 'authenticate', []);
$router->get('/display/data', 'DisplayController', 'getData', []);

// Display administration
$router->get('/settings/display', 'DisplayAdminController', 'getSettings', ['AuthMiddleware']);
$router->put('/settings/display', 'DisplayAdminController', 'updateSettings', ['AuthMiddleware']);
$router->get('/display/tokens', 'DisplayAdminController', 'getTokens', ['AuthMiddleware']);
$router->post('/display/tokens', 'DisplayAdminController', 'createToken', ['AuthMiddleware']);
$router->put('/display/tokens/{id}', 'DisplayAdminController', 'updateToken', ['AuthMiddleware']);
$router->delete('/display/tokens/{id}', 'DisplayAdminController', 'deleteToken', ['AuthMiddleware']);

// The ErrorHandler answers and logs unhandled errors
$router->dispatch($method, '/' . $path)->send();

