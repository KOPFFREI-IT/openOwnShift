// ============================================================================
// Module imports
// ============================================================================
import { api } from './js/core/api.js';
import { data, currentWeek } from './js/core/data.js';
import {
    loadEmployees,
    loadAbsenceTypes,
    loadAbsences,
    loadAvailabilityRules,
    loadWeekAbsences,
    loadWeekLeads,
    loadWeekShifts,
    loadSchedule,
    loadWeekInfo
} from './js/core/laden.js';
import { escapeHtml, parseUtc } from './js/core/utils.js';
import { showConfirm } from './js/ui/dialogs.js';
import { t, tHtml } from './js/core/i18n.js';
import {
    closeQuickCreateModal,
    submitQuickCreateShift
} from './js/ui/modals/quick-create.js';
import * as Reports from './js/modules/berichte/berichte.js';
import * as Rules from './js/modules/regeln/regeln.js';
import * as Absences from './js/modules/abwesenheiten/abwesenheiten.js';
import Employees from './js/modules/mitarbeiter/mitarbeiter.js';
import * as Config from './js/modules/config/config.js';
import * as Templates from './js/modules/vorlagen/vorlagen.js';
import * as SmartShifts from './js/modules/smartshifts/smartshifts.js';
import * as Areas from './js/modules/bereiche/bereiche.js';
import { loadQualifications } from './js/modules/qualifikationen/qualifikationen.js';
import * as Holidays from './js/modules/feiertage/feiertage.js';
import { loadHolidaysForWeek, updateWorkOnHolidaysConfig, updateStateConfig, updateHalfHolidayFreeFrom } from './js/modules/feiertage/utils.js';
import * as Calendar from './js/modules/kalender/kalender.js';
import * as LeaveAdmin from './js/modules/urlaub-admin/urlaub-admin.js';
import * as Communication from './js/modules/kommunikation/kommunikation.js';
import * as EmployeeSelection from './js/ui/modals/mitarbeiter-auswahl.js';
import * as PasswordReset from './js/ui/modals/password-reset.js';
import { openMyAccountModal } from './js/ui/mein-konto.js';
import { updateLeaveBadge } from './js/modules/urlaub-admin/badge.js';
import { ROLE_GROUPS, applyRoles } from './js/core/rollen.js';
import { showPasswordRules } from './js/core/passwortregeln.js';
import { setPrimaryColor, showSourceLink } from './js/core/branding.js';
import { initDialogs } from './js/ui/modale.js';
import { enableKeyboardClicks } from './js/ui/tastatur.js';
import { initSetupButton } from './js/modules/einrichtung/einrichtung.js';
import { checkDirectoryProtection } from './js/services/verzeichnisschutz.js';
import { checkSystemWarnings } from './js/services/system-warnings.js';
import { watchDataStyles } from './js/core/data-styles.js';

// Dynamic colors and widths without inline styles (CSP)
watchDataStyles();

// ============================================================================

// If someone picks a tab while starting up, the start does not open its own
let tabChosen = false;
// Last chosen tab; an earlier one still waiting for the start no longer opens
let lastChosenTab = null;

// Fulfilled once the start has loaded employees, areas and the other shared data
let startDataLoaded;
const startData = new Promise((resolve) => { startDataLoaded = resolve; });

// Tabs that load everything themselves and do not wait for the start data
const TABS_WITHOUT_START_DATA = ['urlaub-admin', 'kommunikation'];

// Tabs set up on first opening
let leaveAdminInitialized = false;
let communicationInitialized = false;
let holidaysInitialized = false;

// === Initialization ===

document.addEventListener('DOMContentLoaded', async () => {
    await initializeApp();
});

async function initializeApp() {
    try {
        const isAuthenticated = await auth.checkSession();
        if (!isAuthenticated) {
            window.location.href = 'login.html';
            return;
        }

        // Check for pending migrations on every page load
        const hasPendingMigrations = await auth.checkForPendingMigrations();
        if (hasPendingMigrations) {
            window.location.href = 'update.html';
            return;
        }

        // Admins, planners, leave managers and area managers may enter the main app
        // (the last two only see some of the tabs through applyPermissions())
        const user = auth.getUser();
        if (!ROLE_GROUPS.MANAGING_ROLES.includes(user?.role)) {
            // Redirect by role (employee → employee.html etc.)
            auth.redirectBasedOnRole();
            return;
        }

        // Hide tabs and buttons by role before the page becomes visible
        applyPermissions();

        // Tabs accept clicks at once; those that need the start data open as soon
        // as it is loaded (switchTab)
        document.querySelectorAll('.nav-btn').forEach(btn => {
            btn.addEventListener('click', () => switchTab(btn.dataset.tab));
        });

        // Load the branding (logo, app name, simple mode) before showing the page,
        // otherwise hidden tabs flash briefly
        await loadHeaderBranding();

        // Signed in: show the body (hidden so the layout does not flicker)
        document.body.classList.remove('app-loading');
        initDialogs();
        enableKeyboardClicks();

        await checkVersionAndShowBanner();

        // Reminder about data cleanup (admin only)
        await checkDataCleanupReminder();

        displayUserInfo();

        setupEventListeners();
        
        const currentUser = auth.getUser();
        const isLeaveManager = currentUser?.role === 'leave_manager';
        
        // Leave managers: restricted initialization (only leave management data)
        if (isLeaveManager) {
            // Only employees (for leave requests)
            try {
                data.employees = await api.get('employees?active_only=1');
            } catch (e) {
                console.warn('Failed to load employees:', e);
                data.employees = [];
            }
            
            startDataLoaded();

            updateLeaveBadge();
            
            // Refresh the badge every 2 minutes
            setInterval(() => updateLeaveBadge(), 120000);
            
            // Straight to leave management
            if (!tabChosen) switchTab('urlaub-admin');
        } else {
            // Full initialization for admins and planners
            await loadCurrentWeek();
            await loadAllData();
            await loadWeekAbsences();
            await loadWeekLeads();
            await loadWeekShifts();
            await Config.loadSpecialShiftConfigData();
            // Load the working time configuration at start, otherwise the break, rest
            // and maximum checks would use hard-coded defaults instead of the saved
            // values until the working time tab is first opened.
            await Config.loadWorkingTimeConfig();
            // Take the holiday configuration from the special shift configuration (BEFORE loading the holidays)
            if (data.specialShiftConfig) {
                updateWorkOnHolidaysConfig(data.specialShiftConfig.work_on_holidays !== '0');
                updateStateConfig(data.specialShiftConfig.state || null, false); // false = keep the cache at start
                updateHalfHolidayFreeFrom(data.specialShiftConfig.half_holiday_free_from);
            }
            
            // Preload the holidays of the current week (AFTER the state config, BEFORE navigation)
            await loadHolidaysForWeek(currentWeek.year, currentWeek.week);
            
            await Config.loadLeadLabels();
            renderAll();
            startDataLoaded();

            updateLeaveBadge();
            
            // Refresh the badge every 2 minutes
            setInterval(() => updateLeaveBadge(), 120000);

            if (!tabChosen) switchTab(localStorage.getItem('activeTab') || 'smartshifts');

            // Setup wizard as a widget in the settings until it has run once
            if (currentUser?.role === 'admin') {
                initSetupButton();
                checkDirectoryProtection().then(checkSystemWarnings);
            }
        }
        
        setupModalScrollReset();

    } catch (error) {
        console.error('Error during initialization:', error);
        // Do not let tabs chosen early wait forever
        startDataLoaded();
        throw error;
    }
}

/**
 * Resets the scroll position when a modal opens, so modals always start at
 * the top
 */
function setupModalScrollReset() {
    // Reacts as soon as a modal becomes visible
    const observer = new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
            if (mutation.type === 'attributes' && 
                ['style', 'class', 'hidden'].includes(mutation.attributeName)) {
                const modal = mutation.target;
                if (modal.classList.contains('modal')) {
                    if (modal.getClientRects().length > 0) {
                        const modalBody = modal.querySelector('.modal-body');
                        if (modalBody) {
                            modalBody.scrollTop = 0;
                        }
                        // Also reset modal-content in case it scrolls itself
                        const modalContent = modal.querySelector('.modal-content');
                        if (modalContent) {
                            modalContent.scrollTop = 0;
                        }
                    }
                }
            }
        });
    });
    
    document.querySelectorAll('.modal').forEach(modal => {
        observer.observe(modal, { 
            attributes: true, 
            attributeFilter: ['style', 'class', 'hidden']
        });
    });
    
    // Also watch modals created later
    const bodyObserver = new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
            mutation.addedNodes.forEach((node) => {
                if (node.nodeType === 1 && node.classList?.contains('modal')) {
                    observer.observe(node, { 
                        attributes: true, 
                        attributeFilter: ['style', 'class', 'hidden']
                    });
                }
            });
        });
    });
    bodyObserver.observe(document.body, { childList: true });
}

async function loadHeaderBranding() {
    try {
        const branding = await api.get('settings/branding');
        document.documentElement.dataset.ansicht = branding.simple_mode ? 'einfach' : 'voll';
        showSourceLink(branding.source_url);

        if (branding.app_name) {
            const headerAppName = document.getElementById('header-app-name');
            if (headerAppName) {
                headerAppName.textContent = branding.app_name;
            }
            document.title = branding.app_name;
        }

        if (branding.app_logo) {
            const headerLogo = document.getElementById('header-logo');
            const headerLogoImg = document.getElementById('header-logo-img');
            if (headerLogo && headerLogoImg) {
                headerLogoImg.src = branding.app_logo;
                headerLogo.hidden = false;
            }
        }

        if (branding.primary_color) {
            setPrimaryColor(branding.primary_color);
        }
    } catch (error) {
        console.error('Failed to load header branding:', error);
    }
}

async function displayUserInfo() {
    const user = auth.getUser();
    const userMenu = document.getElementById('user-menu');
    if (userMenu && !userMenu.querySelector('#logout-btn')) {
        // Link to the employee portal only for managing roles with an employee_id
        const showEmployeePortalLink = user.employee_id &&
            (user.role === 'admin' || user.role === 'planner' || user.role === 'area_manager' || user.role === 'leave_manager');

        userMenu.innerHTML = `
            <button type="button" id="user-account-btn" class="kopf-knopf">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                    <circle cx="12" cy="7" r="4"></circle>
                </svg>
                ${escapeHtml(user.employee_name || user.username)}
            </button>
            ${showEmployeePortalLink ? `
            <a href="employee.html" id="employee-portal-link" class="kopf-knopf">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                    <circle cx="8.5" cy="7" r="4"></circle>
                    <polyline points="17 11 19 13 23 9"></polyline>
                </svg>
                ${tHtml('ui_app.employee_portal_link')}
            </a>
            ` : ''}
            <button id="logout-btn" class="btn-logout btn-small btn-logout-danger">
                ${tHtml('ui_app.logout')}
            </button>
        `;

        document.getElementById('user-account-btn').addEventListener('click', () => {
            openMyAccountModal();
        });

        document.getElementById('logout-btn').addEventListener('click', async () => {
            if (await showConfirm(t('ui_app.logout_confirm'))) {
                auth.logout();
            }
        });
    }
}

/**
 * Which tabs and buttons a role sees is set on the elements themselves
 * (data-rollen, e.g. in layout/header.html); the backend checks the permission
 */
function applyPermissions() {
    applyRoles();
    showPasswordRules();
}

function setupEventListeners() {
    // Add the listener only if the element exists
    const safeAddListener = (id, event, handler) => {
        const element = document.getElementById(id);
        if (element) {
            element.addEventListener(event, handler);
        } else {
            console.warn(`Element not found: #${id}`);
        }
    };

    // Areas modal
    safeAddListener('add-bereich', 'click', () => Areas.openAreaModal());
    safeAddListener('cancel-bereich', 'click', () => Areas.closeAreaModal());
    safeAddListener('close-bereich-modal', 'click', () => Areas.closeAreaModal());
    safeAddListener('form-bereich', 'submit', (e) => Areas.saveArea(e));

    // Employee modal
    safeAddListener('add-mitarbeiter', 'click', () => Employees.openEmployeeModal());
    safeAddListener('cancel-mitarbeiter', 'click', () => Employees.closeEmployeeModal());
    safeAddListener('close-mitarbeiter-modal', 'click', () => Employees.closeEmployeeModal());
    safeAddListener('form-mitarbeiter', 'submit', (e) => Employees.saveEmployee(e));

    // Show inactive employees
    safeAddListener('show-inactive-toggle', 'change', async () => {
        await loadEmployees();
        Employees.renderEmployees();
    });

    // Employee selection modal
    safeAddListener('cancel-ma-auswahl', 'click', () => EmployeeSelection.closeEmployeeSelectionModal());
    safeAddListener('close-ma-modal', 'click', () => EmployeeSelection.closeEmployeeSelectionModal());
    safeAddListener('prev-schicht-btn', 'click', () => EmployeeSelection.navigateShift(-1));
    safeAddListener('next-schicht-btn', 'click', () => EmployeeSelection.navigateShift(1));
    safeAddListener('save-schicht-details', 'click', EmployeeSelection.saveShiftDetailsFromModal);

    // Absences
    safeAddListener('add-abwesenheit', 'click', () => Absences.openAbsenceModal());
    safeAddListener('cancel-abwesenheit', 'click', () => Absences.closeAbsenceModal());
    safeAddListener('form-abwesenheit', 'submit', (e) => Absences.saveAbsence(e));

    // Absence filters
    safeAddListener('filter-abwesenheit-mitarbeiter', 'change', (e) => {
        Absences.setFilterEmployee(e.target.value);
        Absences.renderAbsences();
    });

    safeAddListener('filter-abwesenheit-typ', 'change', (e) => {
        Absences.setFilterType(e.target.value);
        Absences.renderAbsences();
    });

    safeAddListener('filter-abwesenheit-zeitraum', 'change', (e) => {
        Absences.setFilterRange(e.target.value);
        // Show or hide the custom period
        const customRange = document.getElementById('custom-date-range');
        if (customRange) customRange.hidden = e.target.value !== 'custom';
        Absences.renderAbsences();
    });

    safeAddListener('filter-abwesenheit-status', 'change', (e) => {
        Absences.setFilterStatus(e.target.value);
        Absences.renderAbsences();
    });

    safeAddListener('filter-abwesenheit-antragsstatus', 'change', (e) => {
        Absences.setFilterRequestStatus(e.target.value);
        Absences.renderAbsences();
    });

    safeAddListener('sort-abwesenheiten', 'change', (e) => {
        Absences.setFilterSortBy(e.target.value);
        Absences.renderAbsences();
    });

    safeAddListener('custom-von', 'change', (e) => {
        Absences.setFilterCustomFrom(e.target.value);
        if (Absences.absenceFilter.range === 'custom') {
            Absences.renderAbsences();
        }
    });

    safeAddListener('custom-bis', 'change', (e) => {
        Absences.setFilterCustomTo(e.target.value);
        if (Absences.absenceFilter.range === 'custom') {
            Absences.renderAbsences();
        }
    });

    safeAddListener('reset-abwesenheit-filter', 'click', () => Absences.resetAbsenceFilter());

    // Availability rules
    safeAddListener('add-regel', 'click', () => Rules.openCreateRuleModal());
    safeAddListener('filter-regel-mitarbeiter', 'change', (e) => {
        Rules.ruleFilter.employee = e.target.value;
        Rules.renderRules();
    });
    safeAddListener('filter-regel-typ', 'change', (e) => {
        Rules.ruleFilter.kind = e.target.value;
        Rules.renderRules();
    });
    safeAddListener('filter-regel-haerte', 'change', (e) => {
        Rules.ruleFilter.strictness = e.target.value;
        Rules.renderRules();
    });
    safeAddListener('filter-regel-status', 'change', (e) => {
        Rules.ruleFilter.status = e.target.value;
        Rules.renderRules();
    });
    safeAddListener('filter-regel-search', 'input', (e) => {
        Rules.ruleFilter.search = e.target.value;
        Rules.renderRules();
    });
    safeAddListener('filter-regel-gueltig', 'change', (e) => {
        Rules.ruleFilter.onlyValid = e.target.checked;
        Rules.renderRules();
    });
    safeAddListener('reset-regel-filter', 'click', () => Rules.resetRuleFilter());

    // Quick create modal (planner shift creation)
    safeAddListener('close-quick-create', 'click', closeQuickCreateModal);
    safeAddListener('cancel-quick-create', 'click', closeQuickCreateModal);
    safeAddListener('form-quick-create-shift', 'submit', submitQuickCreateShift);
}

async function loadCurrentWeek() {
    try {
        const weekData = await api.get('weeks/current');
        currentWeek.year = weekData.year;
        currentWeek.week = weekData.week;
        await loadWeekInfo();
    } catch (error) {
        console.error('Failed to load the current week:', error);
    }
}

// === Loading data ===

async function loadAllData() {
    await Promise.all([
        Areas.loadAreas(),
        loadEmployees(),
        loadSchedule(),
        loadAbsenceTypes(),
        loadAbsences(),
        loadAvailabilityRules(),
        loadQualifications()
    ]);
}

// === Switching tabs ===

async function switchTab(tabName) {
    tabChosen = true;
    lastChosenTab = tabName;

    // Chosen during the start: open only once its data is there, and only
    // if no other tab was chosen meanwhile
    if (!TABS_WITHOUT_START_DATA.includes(tabName)) {
        await startData;
        if (lastChosenTab !== tabName) return;
    }

    // Unknown tabs or tabs hidden for the role (e.g. from localStorage of an
    // older version or another account) lead to the first allowed tab
    const isAllowed = (name) => document.getElementById(`tab-${name}`)
        && document.querySelector(`.nav-btn[data-tab="${name}"]:not([data-rolle-verborgen])`);
    if (!isAllowed(tabName)) {
        tabName = document.querySelector('.nav-btn[data-tab]:not([data-rolle-verborgen])')?.dataset.tab || 'smartshifts';
    }

    document.querySelectorAll('.nav-btn').forEach(btn => btn.classList.remove('active'));
    document.querySelectorAll('.tab-content').forEach(tab => tab.classList.remove('active'));

    const navBtn = document.querySelector(`[data-tab="${tabName}"]`);
    const tabContent = document.getElementById(`tab-${tabName}`);

    if (navBtn) navBtn.classList.add('active');
    if (tabContent) tabContent.classList.add('active');

    localStorage.setItem('activeTab', tabName);

    // Sidebar class and toggle only in the planner tab
    // When switching to other tabs remove sidebar-open so the space is not reserved
    const sidebarToggle = document.getElementById('hours-sidebar-toggle-btn');
    if (tabName !== 'smartshifts') {
        document.body.classList.remove('sidebar-open');
        if (sidebarToggle) sidebarToggle.style.display = 'none';
    } else {
        if (sidebarToggle) sidebarToggle.style.display = '';
    }

    if (tabName === 'bereiche') {
        Areas.initAreas();
    } else if (tabName === 'mitarbeiter') {
        Employees.showEmployeesWithAccounts();
    } else if (tabName === 'abwesenheiten') {
        // Reload data on every tab switch
        await Promise.all([loadAbsences(), loadAbsenceTypes()]);
        Absences.populateAbsenceFilters();
        Absences.renderAbsences();
    } else if (tabName === 'urlaub-admin') {
        // Set up leave management on the first call, afterwards only refresh
        if (!leaveAdminInitialized) {
            LeaveAdmin.initLeaveAdmin();
            leaveAdminInitialized = true;
        } else {
            LeaveAdmin.refreshLeaveAdmin();
        }
    } else if (tabName === 'regeln') {
        Rules.populateRuleFilters();
        Rules.renderRules();
    } else if (tabName === 'kommunikation') {
        if (!communicationInitialized) {
            Communication.init();
            communicationInitialized = true;
        } else {
            Communication.loadMessages();
        }
    } else if (tabName === 'email') {
        Config.loadSMTPConfig();
        Config.loadLeadLabels();
        // Init guard: otherwise the listeners pile up on every tab switch and
        // trigger repeated PUTs (e.g. on the holiday work toggle).
        if (!holidaysInitialized) {
            Holidays.initHolidayEventListeners();
            holidaysInitialized = true;
        }
        Holidays.loadHolidays();
        Holidays.loadWorkOnHolidaysConfig();
        Calendar.initCalendarModule();
    } else if (tabName === 'berichte') {
        Reports.initializeMonthlyReports();
        Reports.loadMonthlyReport();
    } else if (tabName === 'vorlagen') {
        Templates.initTemplates();
    } else if (tabName === 'smartshifts') {
        SmartShifts.initializeSmartShifts();
        // Make sure the data is loaded before rendering
        if (data.areas.length === 0 || data.shifts.length === 0) {
            await loadAllData();
            await loadWeekShifts();
        }
        // Always reload absences (needed for conflict detection)
        await loadWeekAbsences();
        // Force a re-render so the current module code applies
        await SmartShifts.renderSmartShifts();
        // Templates dropdown only AFTER rendering (the buttons must exist);
        // longer timeout so the planner DOM is ready
        setTimeout(() => {
            Templates.initPlannerTemplates();
        }, 300);
    }
}

// === RENDER EVERYTHING ===

function renderAll() {
    Areas.renderAreas();
    Employees.renderEmployees();
    Absences.renderAbsences();
}

PasswordReset.initializePasswordResetModal();

// ============================================================================
// Versions and changelog
// ============================================================================

let versionData = null;

/**
 * Whether to show the admin a reminder about data cleanup
 */
async function checkDataCleanupReminder() {
    try {
        const user = auth.getUser();
        if (!user || user.role !== 'admin') return;

        // Cooldown: not shown again for 24 h after dismissing
        const dismissedAt = localStorage.getItem('cleanup_reminder_dismissed_at');
        if (dismissedAt) {
            const hoursSinceDismiss = (Date.now() - parseInt(dismissedAt, 10)) / (1000 * 60 * 60);
            if (hoursSinceDismiss < 24) return;
            localStorage.removeItem('cleanup_reminder_dismissed_at');
        }

        const data = await api.get('/admin/data-cleanup/check');
        if (!data.cleanup_needed) return;

        // Remove an old banner if still present
        document.getElementById('data-cleanup-banner')?.remove();

        const banner = document.createElement('div');
        banner.id = 'data-cleanup-banner';
        banner.className = 'data-cleanup-banner';
        banner.innerHTML = `
            <div class="u-flex u-items-center u-gap-10">
                <span class="data-cleanup-banner-icon">🧹</span>
                <span>
                    <strong>${tHtml('ui_app.cleanup_title')}</strong>
                    ${tHtml('ui_app.cleanup_text', { count: data.old_data_count.toLocaleString('de-DE'), months: data.retention_months })}
                    <a href="#" id="cleanup-banner-link" class="data-cleanup-banner-link">${tHtml('ui_app.cleanup_link')}</a>
                </span>
            </div>
            <button id="cleanup-banner-close" class="data-cleanup-banner-close" aria-label="${tHtml('ui_app.close')}">&times;</button>
        `;

        // Insert after the header
        const header = document.querySelector('header');
        if (header && header.nextSibling) {
            header.parentNode.insertBefore(banner, header.nextSibling);
        } else {
            document.body.prepend(banner);
        }

        document.getElementById('cleanup-banner-close')?.addEventListener('click', () => {
            banner.remove();
            localStorage.setItem('cleanup_reminder_dismissed_at', Date.now().toString());
        });

        document.getElementById('cleanup-banner-link')?.addEventListener('click', (e) => {
            e.preventDefault();
            banner.remove();
            localStorage.setItem('cleanup_reminder_dismissed_at', Date.now().toString());
            // Switch to the settings tab and open the data cleanup subtab
            const emailTab = document.querySelector('[data-tab="email"]');
            if (emailTab) emailTab.click();
            setTimeout(() => {
                const dataCleanupTab = document.querySelector('[data-subtab="datenpflege"]');
                if (dataCleanupTab) dataCleanupTab.click();
            }, 100);
        });

    } catch {
        // Not critical, ignored
    }
}

/**
 * Checks for a new version and shows the "What's new?" banner if needed
 */
async function checkVersionAndShowBanner() {
    try {
        versionData = await api.get('system/version');
        
        // Banner for this version already closed?
        const dismissedVersion = localStorage.getItem('ownshift_dismissed_version');

        if (wasUpdated(versionData) && (versionData.is_new_version ||
            (versionData.current_version && dismissedVersion !== versionData.current_version))) {
            showWhatsNewBanner(versionData.current_version);
        }
        
        setupVersionClickHandlers();
    } catch {
        // The new version notice is optional
    }
}

/**
 * Did the running version come by update? An update shows by an earlier
 * version recorded at least one hour before; a fresh install only has its
 * own entry.
 */
function wasUpdated({ history = [], current_version: current }) {
    const entry = history.find(e => e.version === current);
    if (!entry) return false;
    const cutoff = parseUtc(entry.installed_at).getTime() - 60 * 60 * 1000;
    return history.some(e => e !== entry && parseUtc(e.installed_at).getTime() < cutoff);
}

function showWhatsNewBanner(version) {
    const banner = document.getElementById('whats-new-banner');
    const versionSpan = document.getElementById('whats-new-version');
    
    if (!banner || !versionSpan) return;
    
    versionSpan.textContent = version;
    banner.hidden = false;
    
    const closeBtn = document.getElementById('whats-new-close');
    if (closeBtn) {
        closeBtn.onclick = () => dismissWhatsNewBanner(version);
    }
    
    const changelogLink = document.getElementById('whats-new-link');
    if (changelogLink) {
        changelogLink.onclick = (e) => {
            e.preventDefault();
            openChangelogModal();
            dismissWhatsNewBanner(version);
        };
    }
}

function dismissWhatsNewBanner(version) {
    const banner = document.getElementById('whats-new-banner');
    if (banner) {
        banner.hidden = true;
    }
    
    // Remember that the user has seen this version
    localStorage.setItem('ownshift_dismissed_version', version);
}

function setupVersionClickHandlers() {
    const footerLink = document.getElementById('footer-version-link');
    if (footerLink) {
        footerLink.onclick = (e) => {
            e.preventDefault();
            openChangelogModal();
        };
    }
}

async function openChangelogModal() {
    const modal = document.getElementById('modal-changelog');
    const content = document.getElementById('changelog-modal-content');
    
    if (!modal || !content) return;
    
    modal.classList.add('active');
    content.innerHTML = `<div class="loading">${tHtml('ui_app.changelog_loading')}</div>`;
    
    // Closing by button and outside click; ui/modale.js handles Escape
    setupChangelogModalHandlers();

    try {
        // Use cached data or load it
        if (!versionData) {
            versionData = await api.get('system/version');
        }
        
        if (versionData && versionData.history && versionData.history.length > 0) {
            content.innerHTML = renderChangelogContent(versionData.history, versionData.current_version);
        } else {
            content.innerHTML = `<p class="changelog-empty">${tHtml('ui_app.changelog_empty')}</p>`;
        }
        
    } catch (error) {
        console.error('Error loading changelog:', error);
        content.innerHTML = `<p class="changelog-empty">${tHtml('ui_app.changelog_error')}</p>`;
    }
}

function renderChangelogContent(history, currentVersion) {
    return history.map((entry) => {
        const date = entry.installed_at ? parseUtc(entry.installed_at).toLocaleDateString('de-DE', {
            year: 'numeric',
            month: 'long',
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        }) : '';
        
        const isCurrent = entry.version === currentVersion;
        
        const formattedChangelog = formatChangelog(entry.changelog);
        
        return `
            <div class="changelog-version-entry">
                <div class="changelog-version-header">
                    <span class="changelog-version-number">v${escapeHtml(entry.version)}</span>
                    ${isCurrent ? `<span class="changelog-version-current">${tHtml('ui_app.changelog_current')}</span>` : ''}
                    <span class="changelog-version-date">${date}</span>
                </div>
                <div class="changelog-content">
                    ${formattedChangelog || `<span class="changelog-empty">${tHtml('ui_app.changelog_no_details')}</span>`}
                </div>
                ${entry.migrations_run?.length ? `<div class="changelog-empty">${tHtml('ui_app.changelog_db_updates', { list: entry.migrations_run.join(', ') })}</div>` : ''}
            </div>
        `;
    }).join('');
}

/**
 * Formats the changelog text: removes emojis, bold headings, keeps the structure
 */
function formatChangelog(text) {
    if (!text) return '';
    
    // Remove emojis, keep bullet points (•)
    let cleaned = text.replace(/[\u{1F300}-\u{1F9FF}]|[\u{2600}-\u{26FF}]|[\u{2700}-\u{27BF}]|[\u{1F600}-\u{1F64F}]|[\u{1F680}-\u{1F6FF}]|[\u{1F1E0}-\u{1F1FF}]|[\u{1F900}-\u{1F9FF}]|[\u{1FA00}-\u{1FA6F}]|[\u{1FA70}-\u{1FAFF}]|✨|🎉|🐛|📅|👤|🔧|⚠️|✓/gu, '');
    
    const lines = cleaned.split('\n');
    let html = '';
    let inList = false;
    
    for (const line of lines) {
        const trimmed = line.trim();
        if (!trimmed) {
            if (inList) {
                html += '</ul>';
                inList = false;
            }
            continue;
        }
        
        // Bullet lines
        if (trimmed.startsWith('•')) {
            if (!inList) {
                html += '<ul class="changelog-list">';
                inList = true;
            }
            html += `<li>${escapeHtml(trimmed.substring(1).trim())}</li>`;
            continue;
        }
        
        // Close an open list
        if (inList) {
            html += '</ul>';
            inList = false;
        }
        
        // Lines ending with ":" are section headings
        if (trimmed.endsWith(':')) {
            html += `<div class="changelog-heading">${escapeHtml(trimmed)}</div>`;
            continue;
        }
        
        // Skip the "Release v..." line, the version is already in the header
        if (trimmed.match(/^Release v[\d.]+$/i) || trimmed.match(/^Bugfix-Release v[\d.]+$/i)) {
            continue;
        }
        
        html += `<div>${escapeHtml(trimmed)}</div>`;
    }
    
    if (inList) {
        html += '</ul>';
    }
    
    return html;
}

function closeChangelogModal() {
    const modal = document.getElementById('modal-changelog');
    if (modal) {
        modal.classList.remove('active');
    }
}

/**
 * Closing the changelog modal by button and outside click
 */
function setupChangelogModalHandlers() {
    const modal = document.getElementById('modal-changelog');
    if (!modal || modal.dataset.handlersSetup) return;

    document.getElementById('btn-close-changelog')?.addEventListener('click', closeChangelogModal);

    // A click outside closes
    modal.addEventListener('click', (e) => {
        if (e.target === modal) {
            closeChangelogModal();
        }
    });
    
    modal.dataset.handlersSetup = 'true';
}

