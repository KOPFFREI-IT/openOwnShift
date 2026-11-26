/**
 * Employee portal (employee.html): start, tabs, user, branding, logout.
 * auth.js (window.auth) is loaded as a classic script before this module.
 */

import { api } from '../core/api.js';
import { init as initLeave } from '../modules/urlaub-employee/urlaub-employee.js';
import { initAnnouncements, loadAnnouncementArchive, checkUnreadAnnouncements } from './ankuendigungen.js';
import { initSchedule, loadSchedule } from './dienstplan.js';
import { initProfile, loadProfile } from './profil.js';
import { initShifts, loadAbsences, loadMonthlyHours, loadShifts } from './schichten.js';
import { showTwoFactor } from '../ui/zwei-faktor.js';
import { loadLeadLabel } from './hilfen.js';
import { setPrimaryColor, showLogo, showSourceLink } from '../core/branding.js';
import { initDialogs } from '../ui/modale.js';
import { enableKeyboardClicks } from '../ui/tastatur.js';
import { t, tHtml, translatePage } from '../core/i18n.js';
import { watchDataStyles } from '../core/data-styles.js';
import { ROLE_GROUPS } from '../core/rollen.js';

watchDataStyles();

// Roles with access to the planning interface (index.php)
const PLANNING_ROLES = ROLE_GROUPS.MANAGING_ROLES;

// Tab chosen before the start has finished
let started = false;
let earlyTab = null;

function logout() {
    window.auth.logout();
}

async function loadUser() {
    try {
        const { user } = await api.get('auth/me', { showErrors: false });

        const name = user.employee_name || user.username;
        document.getElementById('user-name').textContent = name;
        document.getElementById('welcome-name').textContent = name;

        if (PLANNING_ROLES.includes(user.role)) {
            addPlanningLink();
        }
        return user;
    } catch (error) {
        // On 401 the API client already logs out
        if (error.status === 401) return null;
        console.error('Failed to load user data:', error);
        logout();
        return null;
    }
}

// "Zur Planung" for roles with access to the planning interface
function addPlanningLink() {
    const userMenu = document.querySelector('.user-menu');
    if (userMenu && !userMenu.querySelector('#planning-link')) {
        const planningLink = document.createElement('a');
        planningLink.id = 'planning-link';
        planningLink.href = 'index.php';
        planningLink.className = 'btn-planning';
        planningLink.innerHTML = `
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                <line x1="16" y1="2" x2="16" y2="6"></line>
                <line x1="8" y1="2" x2="8" y2="6"></line>
                <line x1="3" y1="10" x2="21" y2="10"></line>
            </svg>
            ${tHtml('ui_portal.to_planning')}
        `;
        userMenu.insertBefore(planningLink, userMenu.firstChild);
    }

    const mobileMenu = document.getElementById('mobile-menu');
    const divider = mobileMenu?.querySelector('.mobile-menu-divider');
    if (divider && !mobileMenu.querySelector('#planning-link-mobile')) {
        const planningLinkMobile = document.createElement('a');
        planningLinkMobile.id = 'planning-link-mobile';
        planningLinkMobile.href = 'index.php';
        planningLinkMobile.className = 'nav-tab planning-link-mobile';
        planningLinkMobile.textContent = t('ui_portal.to_planning');
        mobileMenu.insertBefore(planningLinkMobile, divider);
    }
}

async function loadBranding() {
    try {
        const branding = await api.get('settings/branding', { showErrors: false });
        document.documentElement.dataset.ansicht = branding.simple_mode ? 'einfach' : 'voll';
        showSourceLink(branding.source_url);
        if (branding.app_name) {
            document.getElementById('app-name').textContent = branding.app_name;
            document.title = t('ui_portal.title_with_name', { name: branding.app_name });
        }
        showLogo(document.getElementById('app-logo'), branding.app_logo);
        setPrimaryColor(branding.primary_color || '#3b82f6');
    } catch (error) {
        if (error.status) return;
        console.error('Failed to load branding:', error);
    }
}

function switchTab(tabName) {
    document.querySelectorAll('.nav-tab[data-tab]').forEach(tab => {
        tab.classList.toggle('active', tab.dataset.tab === tabName);
    });
    document.querySelectorAll('.tab-content').forEach(content => {
        content.classList.toggle('active', content.id === `tab-${tabName}`);
    });

    switch (tabName) {
        case 'shifts':
            loadShifts();
            break;
        case 'dienstplan':
            loadSchedule();
            break;
        case 'absences':
            loadAbsences();
            break;
        case 'urlaub':
            initLeave().catch(error => {
                console.error('Failed to initialize the leave tab:', error);
            });
            break;
        case 'ankuendigungen':
            loadAnnouncementArchive();
            break;
        case 'profile':
            loadProfile();
            showTwoFactor(document.getElementById('portal-2fa'));
            break;
    }
}

function setUpHeader() {
    document.getElementById('btn-logout').addEventListener('click', logout);
    document.getElementById('btn-logout-mobile').addEventListener('click', logout);

    const hamburgerBtn = document.getElementById('hamburger-btn');
    const mobileMenu = document.getElementById('mobile-menu');
    hamburgerBtn.addEventListener('click', () => {
        hamburgerBtn.classList.toggle('active');
        mobileMenu.classList.toggle('open');
    });

    // Tabs in the desktop and the mobile navigation. A click before the start
    // has finished is remembered and run afterwards.
    document.querySelectorAll('.nav-tab[data-tab]').forEach(tab => {
        tab.addEventListener('click', () => {
            if (started) {
                switchTab(tab.dataset.tab);
            } else {
                earlyTab = tab.dataset.tab;
            }
            hamburgerBtn.classList.remove('active');
            mobileMenu.classList.remove('open');
        });
    });
}

function showNoEmployee() {
    document.querySelectorAll('.nav-tab[data-tab], .stats-grid, .tab-content').forEach(el => {
        el.hidden = true;
    });
    document.querySelector('.welcome-subtitle').textContent = t('ui_portal.no_employee');
}

async function start() {
    if (!window.auth.isAuthenticated()) {
        window.location.href = 'login.html';
        return;
    }

    // While a database update is pending, the API returns no data
    const migrations = await api.get('system/migrations', { showErrors: false }).catch(() => null);
    if (migrations?.has_pending) {
        window.location.href = 'update.html';
        return;
    }

    setUpHeader();
    loadBranding();
    const user = await loadUser();
    if (!user) return;

    // Accounts without a linked employee have no portal: planning accounts go
    // to the planning interface, all others get a notice (the planning
    // interface would send them back here)
    if (!user.employee_id) {
        if (PLANNING_ROLES.includes(user.role)) {
            window.location.href = 'index.php';
        } else {
            showNoEmployee();
        }
        return;
    }

    initDialogs();
    enableKeyboardClicks();
    initShifts();
    initSchedule();
    initProfile();
    initAnnouncements();

    loadProfile();
    checkUnreadAnnouncements();
    await loadLeadLabel();
    started = true;
    switchTab(earlyTab || 'shifts');
    loadMonthlyHours();
}

translatePage();
start();
