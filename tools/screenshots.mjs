/**
 * Creates the screenshots in docs/screenshots/ from the E2E test data.
 *
 *   node tools/screenshots.mjs
 *
 * Starts its own test server (99-tests/E2E/server.sh on port 3891, or
 * SCREENSHOT_PORT) with a fresh database from 99-tests/E2E/testdaten.php,
 * adds a few demo entries through the API (assignments, leave, an
 * announcement, a week release, a display token) and takes the pictures with
 * Chromium. All names are made up. Needs `npm ci` and the Playwright browser
 * (`npx playwright install chromium`).
 */
import { spawn } from 'node:child_process';
import { mkdir } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from '@playwright/test';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const OUT = join(ROOT, 'docs', 'screenshots');
const PORT = process.env.SCREENSHOT_PORT || '3891';
const BASE = `http://localhost:${PORT}`;
const PASSWORD = 'playwright123';
// Store manager with her own employee record: the header shows her name
// instead of the test login "playwright_admin"
const MANAGER = { username: 'carla.chef', password: 'Demo!Plan2026' };

// The app works in Europe/Berlin; so do the dates below and the browser
process.env.TZ = 'Europe/Berlin';

// ---- Server ----

function startServer() {
    const server = spawn('bash', [join(ROOT, '99-tests/E2E/server.sh')], {
        env: { ...process.env, PORT },
        stdio: 'ignore',
        detached: true,
    });
    return server;
}

async function waitForServer() {
    for (let i = 0; i < 100; i++) {
        try {
            const res = await fetch(`${BASE}/login.html`);
            if (res.ok) return;
        } catch {
            // not up yet
        }
        await new Promise((resolve) => setTimeout(resolve, 200));
    }
    throw new Error(`Test server on port ${PORT} did not start`);
}

// ---- API ----

async function api(method, token, path, body) {
    const res = await fetch(`${BASE}/api.php${path}`, {
        method,
        headers: {
            ...(token ? { Authorization: `Bearer ${token}` } : {}),
            ...(body ? { 'Content-Type': 'application/json' } : {}),
        },
        body: body ? JSON.stringify(body) : undefined,
    });
    const json = await res.json().catch(() => null);
    if (!res.ok || !json || !('data' in json)) {
        throw new Error(`${method} ${path} -> ${res.status}: ${JSON.stringify(json)}`);
    }
    return json.data;
}

async function login(username, password = PASSWORD) {
    const data = await api('POST', null, '/auth/login', { username, password });
    return data.token;
}

// ---- Dates ----

function isoDate(d) {
    const p = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

function addDays(d, days) {
    const result = new Date(d);
    result.setDate(result.getDate() + days);
    return result;
}

function isoWeek(d) {
    const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
    const day = t.getUTCDay() || 7;
    t.setUTCDate(t.getUTCDate() + 4 - day);
    const year = t.getUTCFullYear();
    return { year, week: Math.ceil(((t - Date.UTC(year, 0, 1)) / 864e5 + 1) / 7) };
}

// ---- Demo data on top of the test data ----

async function addDemoData() {
    const admin = await login('playwright_admin');
    const today = new Date();
    const monday = addDays(today, -((today.getDay() + 6) % 7));
    const { year, week } = isoWeek(monday);

    // Paula is on leave on Wednesday; Sara stands in at the till
    await api('POST', admin, '/absences', {
        employee_id: 'ma-paula', type_id: 'vacation', start_date: isoDate(addDays(monday, 2)), end_date: isoDate(addDays(monday, 2)),
    });
    await api('POST', admin, '/absences', {
        employee_id: 'ma-lena', type_id: 'training', start_date: isoDate(addDays(monday, 4)), end_date: isoDate(addDays(monday, 4)),
    });

    await api('POST', admin, '/employees', {
        id: 'ma-carla', name: 'Carla Chef', weekly_hours: 40, area_ids: ['b-kasse'], work_days: [1, 2, 3, 4, 5],
        username: MANAGER.username, password: MANAGER.password, role: 'admin',
        must_change_password: false, send_invitation_email: false,
    });

    // Two more team members; Karl and Lena can lead and so are not offered for team slots
    for (const [id, name, areas] of [['ma-mia', 'Mia Morgen', ['b-kasse', 'b-lager']], ['ma-jonas', 'Jonas Jahn', ['b-lager']]]) {
        await api('POST', admin, '/employees', {
            id, name, weekly_hours: 40, area_ids: areas, work_days: [1, 2, 3, 4, 5], skip_user_creation: true,
        });
    }

    const shifts = await api('GET', admin, `/shifts/${year}/${week}`);
    const shift = (name, weekday) => shifts.find((s) => s.name === name && s.weekday === weekday);
    const plan = {
        1: { early: ['ma-paula', 'ma-mia'], late: ['ma-jonas'] },
        2: { early: ['ma-paula', 'ma-mia'], late: ['ma-jonas'] },
        3: { early: ['ma-sara', 'ma-mia'], late: ['ma-tim'] },
        4: { early: ['ma-paula', 'ma-sara'], late: ['ma-jonas'] },
        5: { early: ['ma-paula', 'ma-mia'], late: ['ma-tim'] },
    };
    for (const [weekday, { early, late }] of Object.entries(plan)) {
        const date = isoDate(addDays(monday, Number(weekday) - 1));
        for (const [name, people] of [['Frühschicht', early], ['Spätschicht', late]]) {
            const s = shift(name, Number(weekday));
            for (const employeeId of people) {
                await api('POST', admin, '/assignments', { year, week, employee_id: employeeId, shift_id: String(s.id), date });
            }
        }
    }
    await api('POST', admin, '/week-releases', { year, week, send_email: false });

    await api('POST', admin, '/messages', {
        kind: 'announcement', title: 'Inventur am Samstag', body: 'Bitte bis Freitag im Lager Bescheid geben, wer hilft.',
        show_on_display: 1, show_in_portal: 1,
    });

    // Open leave requests for the leave management view
    const paula = await login('playwright_user');
    const nextMonth = addDays(monday, 28);
    await api('POST', paula, '/leave/requests', {
        type_id: 'vacation', start_date: isoDate(nextMonth), end_date: isoDate(addDays(nextMonth, 4)), note: 'Familienbesuch',
    });

    const display = await api('POST', admin, '/display/tokens', { name: 'Pausenraum', mode: 'week' });
    return { displayToken: display.token };
}

// ---- Pictures ----

async function signedIn(context, username, target, password = PASSWORD) {
    const token = await login(username, password);
    const page = await context.newPage();
    await page.goto(`${BASE}/login.html`);
    await page.evaluate((t) => sessionStorage.setItem('auth_token', t), token);
    await page.goto(`${BASE}${target}`);
    await page.waitForLoadState('networkidle');
    return page;
}

async function openTab(page, tab) {
    await page.locator(`.nav-btn[data-tab="${tab}"]`).click();
    await page.locator(`#tab-${tab}`).waitFor({ state: 'visible' });
    await page.waitForLoadState('networkidle');
}

/** The portal greets with unread announcements in a dialog (only until they are read) */
async function closeAnnouncements(page) {
    const button = page.locator('#btn-ankuendigungen-verstanden');
    try {
        await button.waitFor({ state: 'visible', timeout: 3000 });
    } catch {
        return;
    }
    await button.click();
    await page.locator('#modal-ankuendigungen').waitFor({ state: 'hidden' });
}

/** Screenshot of the viewport, or only down to the end of `until` (leaves out the footer) */
async function shoot(page, name, until = null) {
    // Let transitions and late renders settle
    await page.waitForTimeout(400);
    let clip;
    if (until) {
        const box = await page.locator(until).boundingBox();
        const viewport = page.viewportSize();
        clip = { x: 0, y: 0, width: viewport.width, height: Math.min(viewport.height, Math.ceil(box.y + box.height + 16)) };
    }
    await page.screenshot({ path: join(OUT, `${name}.png`), clip });
    console.log(`docs/screenshots/${name}.png`);
}

async function takeScreenshots({ displayToken }) {
    await mkdir(OUT, { recursive: true });
    const browser = await chromium.launch();
    const desktop = { viewport: { width: 1440, height: 900 }, locale: 'de-DE', timezoneId: 'Europe/Berlin' };
    try {
        let context = await browser.newContext(desktop);

        const planner = await signedIn(context, MANAGER.username, '/index.php', MANAGER.password);
        await openTab(planner, 'smartshifts');
        await planner.locator('label:has(#smartshifts-weekly-mode)').click();
        await planner.waitForLoadState('networkidle');
        await shoot(planner, 'planning', '#tab-smartshifts');

        await openTab(planner, 'urlaub-admin');
        await shoot(planner, 'leave');

        await openTab(planner, 'email');
        await planner.locator('.settings-subtab[data-subtab="arbeitszeit"]').click();
        await planner.waitForLoadState('networkidle');
        await shoot(planner, 'settings');
        await context.close();

        context = await browser.newContext(desktop);
        const portal = await signedIn(context, 'playwright_user', '/employee.html');
        await closeAnnouncements(portal);
        await shoot(portal, 'portal');
        await context.close();

        context = await browser.newContext({ ...desktop, viewport: { width: 1280, height: 720 } });
        const display = await context.newPage();
        await display.goto(`${BASE}/display.html#token=${displayToken}`);
        await display.locator('#display-content').waitFor({ state: 'visible' });
        await display.waitForLoadState('networkidle');
        await shoot(display, 'display');
        await context.close();

        context = await browser.newContext({
            viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true,
            locale: 'de-DE', timezoneId: 'Europe/Berlin',
        });
        const mobile = await signedIn(context, 'playwright_user', '/employee.html');
        await closeAnnouncements(mobile);
        await shoot(mobile, 'portal-mobile');
        await context.close();
    } finally {
        await browser.close();
    }
}

const server = startServer();
try {
    await waitForServer();
    await takeScreenshots(await addDemoData());
} finally {
    // server.sh replaces itself with php -S; end the whole process group
    process.kill(-server.pid);
}
