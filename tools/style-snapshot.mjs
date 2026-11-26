#!/usr/bin/env node
/**
 * Style snapshot: records the computed styles of every element on the main
 * pages (all tabs of the planning app, employee portal, display, login and
 * password pages) so that a refactoring of inline styles into CSS classes can
 * be checked for visual changes.
 *
  *   PORT=3700 bash 99-tests/E2E/server.sh &        # test server with fresh test data
 *   (restart it before every snapshot: logins add sessions that show up in the portal)
 *   node tools/style-snapshot.mjs http://localhost:3700 before.json
 *   ... change code, restart the server ...
 *   node tools/style-snapshot.mjs http://localhost:3700 after.json
 *   node tools/style-snapshot.mjs --compare before.json after.json
 *
 * Elements are keyed by their position in the DOM (tag and index among
 * siblings) plus id, not by class, so adding classes keeps the key. The clock
 * is fixed, so dates in the content do not differ between runs. Known noise:
 * the audit log table (its rows are the logins of the snapshot run).
 */
import { chromium } from '@playwright/test';
import { readFileSync, writeFileSync } from 'node:fs';

const PROPERTIES = [
    'display', 'position', 'top', 'right', 'bottom', 'left', 'z-index', 'float', 'visibility', 'opacity',
    'flex-direction', 'flex-wrap', 'flex-grow', 'flex-shrink', 'flex-basis', 'align-items', 'align-self',
    'justify-content', 'gap', 'row-gap', 'column-gap', 'grid-template-columns', 'order',
    'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
    'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
    'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height', 'box-sizing',
    'color', 'background-color', 'background-image',
    'border-top-width', 'border-top-style', 'border-top-color', 'border-right-width', 'border-right-style',
    'border-right-color', 'border-bottom-width', 'border-bottom-style', 'border-bottom-color',
    'border-left-width', 'border-left-style', 'border-left-color', 'border-radius', 'box-shadow', 'outline-style',
    'font-size', 'font-weight', 'font-style', 'font-family', 'line-height', 'text-align', 'text-decoration-line',
    'text-transform', 'white-space', 'word-break', 'overflow-x', 'overflow-y', 'vertical-align', 'cursor',
    'list-style-type', 'letter-spacing', 'transform', 'transition-duration',
];

const FIXED_TIME = new Date('2026-11-18T10:00:00+01:00');
const PASSWORD = 'playwright123';

async function login(baseUrl, username) {
    const res = await fetch(`${baseUrl}/api.php/auth/login`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ username, password: PASSWORD }),
    });
    const body = await res.json();
    if (!res.ok) throw new Error(`Login ${username}: ${JSON.stringify(body)}`);
    return body.data.token;
}

async function dump(page, label, into) {
    // No hover or focus state from the last click; let transitions finish
    await page.mouse.move(1, 1);
    await page.evaluate(() => document.activeElement?.blur?.());
    await page.waitForTimeout(350);
    const elements = await page.evaluate((props) => {
        const out = {};
        const keyOf = (el) => {
            const parts = [];
            for (let node = el; node && node !== document.documentElement; node = node.parentElement) {
                const siblings = node.parentElement ? [...node.parentElement.children].filter((c) => c.tagName === node.tagName) : [node];
                parts.unshift(`${node.tagName.toLowerCase()}${node.id ? '#' + node.id : ''}[${siblings.indexOf(node)}]`);
            }
            return parts.join('>');
        };
        for (const el of document.body.querySelectorAll('*')) {
            if (el.closest('script, style, template, svg')) continue;
            const cs = getComputedStyle(el);
            out[keyOf(el)] = props.map((p) => cs.getPropertyValue(p)).join('|');
        }
        return out;
    }, PROPERTIES);
    for (const [key, value] of Object.entries(elements)) {
        into[`${label} :: ${key}`] = value;
    }
}

async function snapshot(baseUrl, file) {
    const browser = await chromium.launch();
    const context = await browser.newContext({ timezoneId: 'Europe/Berlin', viewport: { width: 1400, height: 900 } });
    const result = {};
    const page = await context.newPage();
    await page.clock.setFixedTime(FIXED_TIME);
    const settle = async () => {
        await page.waitForLoadState('networkidle').catch(() => {});
        await page.waitForTimeout(400);
    };

    // Pages without login
    for (const path of ['/login.html', '/change-password.html', '/reset-password.html#token=x', '/display.html', '/woche.html']) {
        await page.goto(baseUrl + path);
        await settle();
        await dump(page, path, result);
    }

    // Planning app: every tab and every settings sub tab
    const adminToken = await login(baseUrl, 'playwright_admin');
    await page.goto(baseUrl + '/login.html');
    await page.evaluate((t) => sessionStorage.setItem('auth_token', t), adminToken);
    await page.goto(baseUrl + '/index.php');
    await settle();
    await dump(page, 'index', result);
    const tabs = await page.locator('nav [data-tab]').evaluateAll((els) => els.map((e) => e.dataset.tab));
    for (const tab of tabs) {
        await page.locator(`nav [data-tab="${tab}"]`).first().click().catch(() => {});
        await settle();
        const subTabs = await page.locator(`#tab-${tab} [data-subtab], #tab-${tab} [data-settings-tab]`)
            .evaluateAll((els) => els.map((e) => e.dataset.subtab || e.dataset.settingsTab)).catch(() => []);
        await dump(page, `tab:${tab}`, result);
        for (const sub of subTabs) {
            await page.locator(`#tab-${tab} [data-subtab="${sub}"], #tab-${tab} [data-settings-tab="${sub}"]`).first().click().catch(() => {});
            await settle();
            await dump(page, `tab:${tab}/${sub}`, result);
        }
    }

    // Employee portal
    const userToken = await login(baseUrl, 'playwright_user');
    await page.goto(baseUrl + '/login.html');
    await page.evaluate((t) => sessionStorage.setItem('auth_token', t), userToken);
    await page.goto(baseUrl + '/employee.html');
    await settle();
    await dump(page, 'portal', result);

    // Display after password login
    const display = await context.newPage();
    await display.clock.setFixedTime(FIXED_TIME);
    await display.goto(baseUrl + '/display.html');
    await display.locator('#login-username').fill('playwright_admin').catch(() => {});
    await display.locator('#login-password').fill(PASSWORD).catch(() => {});
    await display.locator('#password-form button[type="submit"]').click().catch(() => {});
    await display.waitForLoadState('networkidle').catch(() => {});
    for (const mode of ['in_house', 'today', 'week']) {
        await display.locator(`.control-btn[data-modus="${mode}"]`).click().catch(() => {});
        await dump(display, `display:${mode}`, result);
    }

    await browser.close();
    writeFileSync(file, JSON.stringify(result));
    console.log(`${Object.keys(result).length} elements -> ${file}`);
}

function compare(fileA, fileB) {
    const a = JSON.parse(readFileSync(fileA, 'utf8'));
    const b = JSON.parse(readFileSync(fileB, 'utf8'));
    let differences = 0;
    for (const key of Object.keys(a)) {
        if (!(key in b)) {
            console.log(`missing: ${key}`);
            differences++;
            continue;
        }
        if (a[key] !== b[key]) {
            const va = a[key].split('|');
            const vb = b[key].split('|');
            const changed = PROPERTIES.filter((_, i) => va[i] !== vb[i]).map((p, i) => p);
            const details = PROPERTIES.map((p, i) => (va[i] !== vb[i] ? `${p}: ${va[i]} -> ${vb[i]}` : null)).filter(Boolean);
            console.log(`changed: ${key}\n    ${details.join('\n    ')}`);
            differences += changed.length ? 1 : 0;
        }
    }
    for (const key of Object.keys(b)) {
        if (!(key in a)) {
            console.log(`new: ${key}`);
            differences++;
        }
    }
    console.log(`${differences} differences`);
    process.exitCode = differences ? 1 : 0;
}

const [first, second, third] = process.argv.slice(2);
if (first === '--compare') {
    compare(second, third);
} else if (first && second) {
    await snapshot(first.replace(/\/$/, ''), second);
} else {
    console.log('Usage: node tools/style-snapshot.mjs <base-url> <out.json> | --compare <a.json> <b.json>');
    process.exitCode = 2;
}
