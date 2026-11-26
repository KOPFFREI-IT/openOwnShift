// @ts-check
/**
 * Content-Security-Policy ohne 'unsafe-inline': Keine Seite und kein
 * Reiter löst eine Verletzung aus (z. B. ein vergessenes style-Attribut im
 * erzeugten Markup). Der Testserver setzt die Richtlinie aus public/.htaccess.
 */
const { test, expect } = require('@playwright/test');
const { anmelden, apiPost, getAuthToken, isoWoche, LOGINS, PASSWORT, API_URL } = require('./helpers');

/** Sammelt Verletzungen der Seite (auch aus später erzeugtem Markup) */
async function beobachte(page) {
  const verletzungen = [];
  await page.exposeFunction('meldeCspVerletzung', (text) => verletzungen.push(text));
  await page.addInitScript(() => {
    document.addEventListener('securitypolicyviolation', (e) => {
      // @ts-ignore
      window.meldeCspVerletzung(`${e.violatedDirective} ${e.blockedURI || ''} ${e.sourceFile || ''}:${e.lineNumber || ''}`);
    });
  });
  page.on('console', (m) => {
    if (m.type() === 'error' && m.text().includes('Content Security Policy')) verletzungen.push(m.text());
  });
  return verletzungen;
}

test('Die Richtlinie erlaubt keine Inline-Styles', async ({ request }) => {
  const antwort = await request.get('/login.html');
  const richtlinie = antwort.headers()['content-security-policy'] || '';
  expect(richtlinie).toContain("style-src 'self'");
  expect(richtlinie).not.toContain('unsafe-inline');
});

test('Hochgeladene Dateien bekommen die Sandbox-Richtlinie, nicht die der Anwendung', async ({ request }) => {
  const fs = require('fs');
  const path = require('path');
  // The logo lies in uploads/logo/, one level deeper
  const file = path.join(__dirname, '../../public/uploads/logo/e2e-csp-test.svg');
  fs.mkdirSync(path.dirname(file), { recursive: true });
  fs.writeFileSync(file, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
  try {
    const antwort = await request.get('/uploads/logo/e2e-csp-test.svg');
    expect(antwort.status()).toBe(200);
    expect(antwort.headers()['content-type']).toContain('image/svg+xml');
    const richtlinie = antwort.headers()['content-security-policy'] || '';
    expect(richtlinie).toMatch(/^sandbox;/);
    expect(richtlinie).toContain("default-src 'none'");
  } finally {
    fs.unlinkSync(file);
  }
});

test('Only public/uploads/ gets the sandbox policy, not every path containing "uploads"', async ({ request }) => {
  // An installation below a folder named "uploads" (e.g. /wp-content/uploads/plan/)
  // must keep the application policy; here the API path contains "/uploads/"
  const antwort = await request.get('/api.php/uploads/x');
  const richtlinie = antwort.headers()['content-security-policy'] || '';
  expect(richtlinie).not.toMatch(/^sandbox;/);
  expect(richtlinie).toContain("script-src 'self'");
});

test('Planung: alle Reiter ohne CSP-Verletzung', async ({ page }) => {
  const verletzungen = await beobachte(page);
  await anmelden(page, 'admin');
  const reiter = await page.locator('nav [data-tab]').evaluateAll((els) => els.map((e) => e.getAttribute('data-tab')));
  for (const name of reiter) {
    await page.locator(`nav [data-tab="${name}"]`).first().click();
    await page.waitForLoadState('networkidle');
    for (const sub of await page.locator(`#tab-${name} [data-subtab]`).evaluateAll((els) => els.map((e) => e.getAttribute('data-subtab')))) {
      await page.locator(`#tab-${name} [data-subtab="${sub}"]`).first().click();
      await page.waitForLoadState('networkidle');
    }
  }
  expect(verletzungen).toEqual([]);
});

test('Portal, Display und eigenständige Seiten ohne CSP-Verletzung', async ({ page }) => {
  const verletzungen = await beobachte(page);
  for (const pfad of ['/login.html', '/change-password.html', '/reset-password.html#token=x', '/woche.html', '/update.html']) {
    await page.goto(pfad);
    await page.waitForLoadState('networkidle');
  }

  await anmelden(page, 'mitarbeiter');
  await page.goto('/employee.html');
  await page.waitForLoadState('networkidle');
  for (const knopf of await page.locator('[data-tab]').all()) {
    if (await knopf.isVisible()) {
      await knopf.click();
      await page.waitForLoadState('networkidle');
    }
  }

  const token = await getAuthToken(LOGINS.admin);
  expect(token).toBeTruthy();
  await page.goto('/display.html');
  await page.locator('#login-username').fill(LOGINS.admin);
  await page.locator('#login-password').fill(PASSWORT);
  await page.locator('#password-form button[type="submit"]').click();
  await expect(page.locator('#display-content')).toBeVisible();
  for (const modus of ['today', 'week', 'in_house']) {
    await page.locator(`.control-btn[data-modus="${modus}"]`).click();
  }
  expect(verletzungen).toEqual([]);
});

test('QR-Codes (2FA, Link fürs Team) werden ohne Inline-Styles gezeichnet', async ({ page }) => {
  const verletzungen = await beobachte(page);
  await anmelden(page, 'admin');

  await page.locator('#export-dropdown-btn').click();
  await page.locator('#open-wochenplan-link').click();
  const dialog = page.locator('#modal-wochenplan-link');
  // Besteht schon ein Link (andere Specs laufen parallel), zeigt der Dialog ihn gleich mit QR-Code
  await expect(dialog.locator('#wpl-erzeugen').or(dialog.locator('#wpl-qr svg'))).toBeVisible();
  if (await dialog.locator('#wpl-erzeugen').isVisible()) {
    await dialog.locator('#wpl-erzeugen').click();
  }
  await expect(dialog.locator('#wpl-qr svg')).toBeAttached();
  // Dunkle Module sind gezeichnet (SVG-Elemente statt gefärbter Tabellenzellen)
  expect(await dialog.locator('#wpl-qr svg use, #wpl-qr svg rect').count()).toBeGreaterThan(50);
  await dialog.locator('.modal-close').click();

  await page.locator('#user-account-btn').click();
  await page.locator('#mk-2fa').getByRole('button', { name: '2FA einrichten' }).click();
  await expect(page.locator('#zf-qr-code svg')).toBeAttached();
  const groesse = await page.locator('#zf-qr-code').boundingBox();
  expect(Math.round(groesse?.width ?? 0)).toBe(256);
  expect(verletzungen).toEqual([]);
});

test('Druckansichten: eigene Richtlinie mit Nonce, ohne Verletzung, formatiert', async ({ page }) => {
  const verletzungen = await beobachte(page);
  const token = await getAuthToken(LOGINS.admin);
  const woche = isoWoche(new Date());
  for (const typ of ['employees', 'areas', 'timeline']) {
    const pfad = `export/${typ}/${woche.year}/${woche.week}`;
    const { token: exportToken } = await apiPost(token, '/export-token', { scope: pfad });
    const antwort = await page.goto(`${API_URL}/${pfad}?show_names=1&show_colors=1&token=${exportToken}`);
    const richtlinie = antwort?.headers()['content-security-policy'] || '';
    expect(richtlinie, typ).toMatch(/style-src 'nonce-[A-Za-z0-9+/=]+'/);
    expect(richtlinie, typ).not.toContain('unsafe-inline');
    await expect(page.locator('h1'), typ).toHaveCSS('text-align', 'center');
  }
  expect(verletzungen).toEqual([]);
});
