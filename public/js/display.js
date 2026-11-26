/**
 * Display: large screen for the break room or the office
 *
 * Login via kiosk token (address), PIN (only from allowed addresses) or user
 * account; afterwards the display reloads its data and settings at the
 * configured interval. The views live in display/ansichten.js.
 */

import { addWeeks, MONTH_NAMES, parseLocalDate } from './core/utils.js';
import { setPrimaryColor } from './core/branding.js';
import { t, tHtml, translatePage } from './core/i18n.js';
import * as views from './display/ansichten.js';
import { checkAutoScroll } from './display/autoscroll.js';
import { setUpPinEntry, showPinError } from './display/pin.js';
import { errorOf, responseData, serverUpdated } from './core/api.js';
import { watchDataStyles } from './core/data-styles.js';

watchDataStyles();

/** Display session across a reload (this tab only, like the login token of the planning interface) */
function storedSession() {
    try {
        return sessionStorage.getItem('display_session');
    } catch {
        return null;
    }
}

function storeSession(token) {
    try {
        if (token) {
            sessionStorage.setItem('display_session', token);
        } else {
            sessionStorage.removeItem('display_session');
        }
    } catch {
        // Without storage the display logs in again after a reload
    }
}

const API_URL = 'api.php';
const MODES = ['in_house', 'today', 'week'];

const query = new URLSearchParams(window.location.search);
// Kiosk token in the fragment (display.html#token=…): browsers do not send it to
// the server, so it stays out of access logs and referrers
const tokenFromUrl = new URLSearchParams(window.location.hash.slice(1)).get('token');
// View and color scheme from the address only with a valid value, otherwise the settings apply
const modeFromUrl = MODES.includes(query.get('mode')) ? query.get('mode') : null;
const themeFromUrl = ['auto', 'light', 'dark'].includes(query.get('theme')) ? query.get('theme') : null;

const Display = {
    sessionToken: null,
    defaultModePending: false,
    // Settings of the session, fetched again from the server with every data request
    config: {},
    currentMode: modeFromUrl || 'in_house',
    data: null,
    // Time of the displayed data and the reason if the last refresh failed
    dataTime: null,
    loadError: null,
    refreshInterval: null,
    rotationInterval: null,
    clockInterval: null,
    // Last applied intervals and color scheme, so a reload only resets them on change
    applied: {},
    selectedWeek: null,
    selectedYear: null,
    pinScreenReady: false,
    passwordScreenReady: false,

    async init() {
        await this.loadBranding();

        if (themeFromUrl) {
            document.body.dataset.theme = themeFromUrl;
        }

        const session = storedSession();
        if (tokenFromUrl) {
            await this.authenticateWithToken(tokenFromUrl);
        } else if (session) {
            // Stay logged in after a reload (e.g. after an update); if the
            // session has expired, the login follows as usual
            this.sessionToken = session;
            // The settings (default view) only arrive with the data
            this.defaultModePending = true;
            this.onAuthSuccess();
        } else {
            await this.checkAuthMethod();
        }

        this.initControls();
    },

    // ==========================================
    // LOGIN
    // ==========================================

    /** Shows the login possible from this address (PIN or password) */
    async checkAuthMethod() {
        let info = {};
        try {
            const response = await fetch(`${API_URL}/display/auth-info`);
            info = responseData(await response.json()) || {};
        } catch (error) {
            console.error('Failed to fetch the login method:', error);
        }
        const withPin = info.auth_method === 'pin';
        document.getElementById('pin-container').hidden = !withPin;
        document.getElementById('password-container').hidden = withPin;

        if (withPin) {
            const ip = document.getElementById('detected-ip-pin');
            if (ip && info.client_ip) ip.textContent = t('ui_display.ip_allowed', { ip: info.client_ip });
            this.initPinScreen();
            return;
        }
        const notice = document.getElementById('password-alert');
        if (notice && info.message && !info.pin_configured) {
            notice.textContent = info.message;
            notice.hidden = false;
            notice.className = 'alert alert-info';
        }
        const ip = document.getElementById('detected-ip');
        if (ip && info.client_ip) ip.textContent = t('ui_display.ip_detected', { ip: info.client_ip });
        this.initPasswordScreen();
    },

    initPinScreen() {
        // The login can appear several times (e.g. after an expired session)
        if (this.pinScreenReady) return;
        this.pinScreenReady = true;
        setUpPinEntry(
            (pin) => this.login({ pin }, showPinError),
            () => !document.getElementById('auth-screen').hidden
                && !document.getElementById('pin-container').hidden
        );
    },

    initPasswordScreen() {
        if (this.passwordScreenReady) return;
        this.passwordScreenReady = true;
        document.getElementById('password-form')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            await this.login({
                username: document.getElementById('login-username').value,
                password: document.getElementById('login-password').value,
            }, (message) => this.showPasswordError(message));
        });
    },

    showPasswordError(message) {
        const notice = document.getElementById('password-alert');
        if (!notice) return;
        notice.textContent = message;
        notice.className = 'alert alert-error';
        notice.hidden = false;
        clearTimeout(notice.hideTimer);
        notice.hideTimer = setTimeout(() => { notice.hidden = true; }, 5000);
    },

    /**
     * Logs the display in (PIN, kiosk token or username/password)
     * @param {Object} credentials - {pin} | {token} | {username, password}
     * @param {(message: string) => void} onError
     */
    async login(credentials, onError) {
        try {
            const response = await fetch(`${API_URL}/display/auth`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(credentials)
            });
            const body = await response.json();
            if (response.ok) {
                const data = responseData(body);
                this.sessionToken = data.session_token;
                storeSession(data.session_token);
                this.config = data.config || {};
                this.onAuthSuccess();
            } else {
                onError(errorOf(body).message || t('ui_display.login_failed'));
            }
        } catch (error) {
            console.error('Display login failed:', error);
            onError(t('ui_display.connection_error'));
        }
    },

    authenticateWithToken(token) {
        // Token invalid or revoked: show the usual login with the reason
        return this.login({ token }, async (message) => {
            await this.showLogin();
            this.showLoginNotice(message);
        });
    },

    /** Login (PIN or password, depending on the settings) instead of the display */
    async showLogin() {
        document.getElementById('auth-screen').hidden = false;
        document.getElementById('display-content').hidden = true;
        await this.checkAuthMethod();
    },

    /** Persistent notice in the visible login form */
    showLoginNotice(message) {
        const withPin = !document.getElementById('pin-container').hidden;
        const notice = document.getElementById(withPin ? 'pin-alert' : 'password-alert');
        notice.textContent = message;
        notice.className = 'alert alert-error';
        notice.hidden = false;
    },

    onAuthSuccess() {
        document.getElementById('auth-screen').hidden = true;
        document.getElementById('display-content').hidden = false;
        if (this.config.default_mode && !modeFromUrl) {
            this.currentMode = this.config.default_mode;
        }
        this.applied = {};
        this.applyConfig();
        this.loadData();
    },

    /**
     * Applies color scheme, clock and intervals from the settings. A value is
     * only set again when it changed; a value in the address takes precedence.
     */
    applyConfig() {
        const config = this.config;
        const changed = (key, value) => {
            if (this.applied[key] === value) return false;
            this.applied[key] = value;
            return true;
        };

        if (changed('theme', config.theme) && config.theme && !themeFromUrl) {
            document.body.dataset.theme = config.theme;
        }
        if (changed('clock', config.widget_clock)) {
            this.startClock();
        }
        const refresh = Math.max(parseInt(config.refresh_interval) || 300, 10);
        if (changed('refresh', refresh)) {
            clearInterval(this.refreshInterval);
            this.refreshInterval = setInterval(() => this.loadData(), refresh * 1000);
        }
        if (changed('rotation', config.rotation_interval)) {
            this.startRotation();
        }
    },

    /** End of the session: stop the intervals */
    endSession() {
        this.sessionToken = null;
        storeSession(null);
        clearInterval(this.refreshInterval);
        clearInterval(this.rotationInterval);
        this.applied = {};
    },

    /**
     * Rotates the views (in house, today, week) at the configured interval.
     * 0 = off; a fixed mode in the address takes precedence. A manual switch
     * restarts the interval.
     */
    startRotation() {
        clearInterval(this.rotationInterval);
        const seconds = parseInt(this.config.rotation_interval) || 0;
        if (seconds <= 0 || modeFromUrl) return;
        this.rotationInterval = setInterval(() => {
            this.currentMode = MODES[(MODES.indexOf(this.currentMode) + 1) % MODES.length];
            this.render();
        }, Math.max(seconds, 10) * 1000);
    },

    // ==========================================
    // DATA
    // ==========================================

    async loadData() {
        const params = new URLSearchParams();
        const areaIds = query.get('area_ids') || this.config.area_ids;
        if (areaIds) {
            params.append('area_ids', areaIds);
        }
        if (this.selectedWeek && this.selectedYear) {
            params.append('week', this.selectedWeek);
            params.append('year', this.selectedYear);
        }

        let response;
        try {
            response = await fetch(`${API_URL}/display/data?${params}`, {
                headers: { 'X-Display-Session': this.sessionToken }
            });
        } catch (error) {
            console.error('Failed to load display data:', error);
            this.showLoadError(t('ui_display.no_connection'));
            return;
        }

        if (serverUpdated(response)) {
            // Reload unattended after an update
            location.reload();
            return;
        }

        if (response.status === 401) {
            // Session expired or ended: log in again with the token from the
            // address; without a token or if it is no longer valid, the login
            // (PIN or password) appears
            this.endSession();
            if (tokenFromUrl) {
                await this.authenticateWithToken(tokenFromUrl);
            } else {
                await this.showLogin();
            }
            return;
        }

        const body = await response.json().catch(() => null);
        let data = null;
        try {
            data = response.ok ? responseData(body) : null;
        } catch {
            // No valid response (e.g. a proxy page): error in the footer
        }
        if (!data) {
            this.showLoadError(errorOf(body).message || t('ui_display.http_error', { status: response.status }));
            return;
        }
        this.data = data;
        this.config = data.config || this.config;
        if (this.defaultModePending) {
            this.defaultModePending = false;
            if (this.config.default_mode && !modeFromUrl) {
                this.currentMode = this.config.default_mode;
            }
        }
        this.dataTime = new Date();
        this.loadError = null;
        this.applyConfig();
        this.render();
    },

    /** The previous data stays, the footer names the error */
    showLoadError(reason) {
        this.loadError = reason;
        if (this.data) {
            this.renderFooter();
            return;
        }
        document.getElementById('display-main').innerHTML = `
            <div class="empty-state">
                <div class="empty-state-icon">⚠️</div>
                <div class="empty-state-text">${tHtml('ui_display.load_failed')}</div>
            </div>
        `;
        this.dataTime = new Date();
        document.getElementById('display-footer').innerHTML = views.footer({}, {}, reason, this.dataTime);
    },

    // ==========================================
    // RENDERING
    // ==========================================

    render() {
        if (!this.data) return;
        this.renderHeader();
        document.getElementById('display-widgets').innerHTML = views.widgets(this.data, this.config);

        const main = document.getElementById('display-main');
        if (this.currentMode === 'week') {
            const isCurrent = !this.selectedWeek || (this.selectedWeek === this.data.week && this.selectedYear === this.data.year);
            main.innerHTML = views.week(this.data, {
                week: this.selectedWeek || this.data.week,
                year: this.selectedYear || this.data.year,
                isCurrent,
            });
            main.querySelectorAll('.woche-nav-btn').forEach(btn => {
                btn.addEventListener('click', () => this.handleWeekNav(btn.dataset.action));
            });
        } else if (this.currentMode === 'today') {
            main.innerHTML = views.today(this.data);
        } else {
            main.innerHTML = views.inHouse(this.data, this.config);
        }
        main.insertAdjacentHTML('afterbegin', views.notesBanner(this.data.notes || []));

        this.renderFooter();
        // Measure after rendering whether the content fits
        setTimeout(() => checkAutoScroll(this.config), 100);
        document.querySelectorAll('.control-btn[data-modus]').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.modus === this.currentMode);
        });
    },

    renderHeader() {
        const { date, week, weekday_name } = this.data;
        const day = parseLocalDate(date);
        // Setting "show date"
        const visible = this.config.widget_date !== '0';
        const dateEl = document.getElementById('display-datum');
        const weekEl = document.getElementById('display-kw');
        dateEl.textContent = t('ui_display.date_line', {
            weekday: weekday_name, day: day.getDate(), month: MONTH_NAMES[day.getMonth()], year: day.getFullYear()
        });
        dateEl.hidden = !visible;
        weekEl.textContent = t('ui_display.calendar_week', { week });
        weekEl.hidden = !visible;
    },

    renderFooter() {
        document.getElementById('display-footer').innerHTML =
            views.footer(this.data, this.config, this.loadError, this.dataTime || new Date());
    },

    handleWeekNav(action) {
        let week = this.selectedWeek || this.data.week;
        let year = this.selectedYear || this.data.year;

        if (action === 'prev-week' || action === 'next-week') {
            ({ year, week } = addWeeks(year, week, action === 'prev-week' ? -1 : 1));
        } else if (action === 'today') {
            week = null;
            year = null;
        }

        this.selectedWeek = week;
        this.selectedYear = year;
        this.loadData();
    },

    // ==========================================
    // CONTROLS
    // ==========================================

    showView(mode) {
        this.currentMode = mode;
        this.render();
        this.startRotation();
    },

    initControls() {
        document.querySelectorAll('.control-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                if (btn.dataset.modus) {
                    this.showView(btn.dataset.modus);
                } else if (btn.dataset.action === 'fullscreen') {
                    this.toggleFullscreen();
                } else if (btn.dataset.action === 'theme') {
                    this.toggleTheme();
                }
            });
        });

        // Keyboard shortcuts while the display is visible
        document.addEventListener('keydown', (e) => {
            if (document.getElementById('display-content').hidden) return;
            if (e.key === 'f' || e.key === 'F11') {
                e.preventDefault();
                this.toggleFullscreen();
            } else if (['1', '2', '3'].includes(e.key)) {
                this.showView(MODES[Number(e.key) - 1]);
            } else if (e.key === 't') {
                this.toggleTheme();
            }
        });
    },

    toggleFullscreen() {
        if (!document.fullscreenElement) {
            // The browser may refuse fullscreen (e.g. without a user action)
            document.documentElement.requestFullscreen().catch(() => {});
        } else {
            document.exitFullscreen();
        }
    },

    toggleTheme() {
        const next = { dark: 'light', light: 'auto' };
        document.body.dataset.theme = next[document.body.dataset.theme] || 'dark';
    },

    /** Clock in the header according to the setting "show time" */
    startClock() {
        clearInterval(this.clockInterval);
        this.clockInterval = null;
        const clock = document.getElementById('display-uhr');
        const visible = this.config.widget_clock !== '0';
        clock.hidden = !visible;
        if (!visible) return;
        const tick = () => {
            clock.textContent = new Date().toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
        };
        tick();
        this.clockInterval = setInterval(tick, 1000);
    },

    // ==========================================
    // BRANDING
    // ==========================================

    async loadBranding() {
        const logos = document.querySelectorAll('#app-logo, #app-logo-password');
        try {
            const response = await fetch(`${API_URL}/settings/branding`);
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const branding = responseData(await response.json());

            const appName = branding.app_name || 'OwnShift';
            document.querySelectorAll('#app-name, #app-name-password').forEach(el => {
                el.textContent = appName;
            });
            document.title = t('ui_display.title_with_name', { name: appName });

            if (branding.app_logo) {
                logos.forEach(el => {
                    const img = document.createElement('img');
                    img.src = branding.app_logo;
                    img.alt = t('common.logo_alt');
                    el.replaceChildren(img);
                    el.classList.add('logo-custom');
                });
            } else {
                logos.forEach(el => { el.textContent = '📅'; });
            }
            setPrimaryColor(branding.primary_color || '#3b82f6');
        } catch (error) {
            console.error('Failed to load branding:', error);
            logos.forEach(el => { el.textContent = '📅'; });
        }

        // Show the login only after the branding (no flash of the default)
        document.getElementById('auth-screen').classList.add('is-ready');
    }
};

document.addEventListener('DOMContentLoaded', () => {
    translatePage();
    Display.init();
});
