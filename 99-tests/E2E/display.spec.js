// @ts-check
const { test, expect } = require('@playwright/test');
const { apiPost, apiPut, getAuthToken, isoWoche, plusTage, LOGINS, PASSWORT } = require('./helpers');

/**
 * Display (Großbildschirm): Anmeldung per Passwort und PIN, Kopfzeile,
 * Moduswechsel, Ankündigungen und Blättern in der Wochenansicht. Legt nur eine
 * Ankündigung an; die PIN-Einstellungen gelten nur für die Dauer ihres Tests (letzter Test).
 */

const MONATE = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni',
  'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

test('Display meldet sich an, zeigt das Datum und blättert in der Wochenansicht', async ({ page }) => {
  const fehler = [];
  page.on('pageerror', (e) => fehler.push(e.message));

  await page.goto('/display.html');
  await expect(page.locator('#password-container')).toBeVisible();
  await page.locator('#login-username').fill(LOGINS.admin);
  await page.locator('#login-password').fill(PASSWORT);
  await page.locator('#password-form button[type="submit"]').click();

  await expect(page.locator('#display-content')).toBeVisible();
  const heute = new Date();
  await expect(page.locator('#display-datum')).toContainText(`${heute.getDate()}. ${MONATE[heute.getMonth()]} ${heute.getFullYear()}`);
  await expect(page.locator('#display-kw')).toContainText(`KW ${isoWoche(heute).week}`);

  await page.locator('#display-controls [data-modus="week"]').click({ force: true });
  const week = page.locator('.woche-nav-kw');
  await expect(week).toHaveText(`KW ${isoWoche(heute).week}`);

  // Vor und zurück, auch über einen Jahreswechsel hinweg (52 oder 53 Wochen)
  await page.locator('.woche-nav-btn[data-action="next-week"]').click();
  await expect(week).toHaveText(`KW ${isoWoche(plusTage(heute, 7)).week}`);
  await page.locator('.woche-nav-btn[data-action="today"]').click();
  await expect(week).toHaveText(`KW ${isoWoche(heute).week}`);
  await page.locator('.woche-nav-btn[data-action="prev-week"]').click();
  await expect(week).toHaveText(`KW ${isoWoche(plusTage(heute, -7)).week}`);

  expect(fehler).toEqual([]);
});

test('Ankündigungen erscheinen im Banner des Displays hervorgehoben', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  await apiPost(token, '/messages', { kind: 'announcement', title: 'Display-Ankündigung', body: 'mit Text', show_on_display: 1, show_in_portal: 0 });

  await page.goto('/display.html');
  await page.locator('#login-username').fill(LOGINS.admin);
  await page.locator('#login-password').fill(PASSWORT);
  await page.locator('#password-form button[type="submit"]').click();

  // Die Klasse trägt die Hervorhebung aus display.css
  const notiz = page.locator('.display-notiz.ankuendigung', { hasText: 'Display-Ankündigung' });
  await expect(notiz).toBeVisible();
  await expect(notiz).toHaveCSS('background-color', 'rgba(59, 130, 246, 0.15)');
  // Title and text without a space before the colon
  await expect(notiz.locator('.notiz-content')).toHaveText('Display-Ankündigung: mit Text');
});

test('Ansicht und Farbschema aus der Adresse gelten nur mit gültigem Wert', async ({ page }) => {
  const anmelden = async (adresse) => {
    await page.goto(adresse);
    await page.locator('#login-username').fill(LOGINS.admin);
    await page.locator('#login-password').fill(PASSWORT);
    await page.locator('#password-form button[type="submit"]').click();
    await expect(page.locator('#display-content')).toBeVisible();
  };

  await anmelden('/display.html?mode=week&theme=dark');
  await expect(page.locator('.woche-nav-kw')).toBeVisible();
  await expect(page.locator('body')).toHaveAttribute('data-theme', 'dark');

  // Alte Werte (woche, dunkel) gelten nicht mehr; es bleibt bei den Einstellungen.
  // Neuer Tab: frische Anmeldung (die Sitzung gilt nur im eigenen Tab)
  const zweiterTab = await page.context().newPage();
  await zweiterTab.goto('/display.html?mode=woche&theme=dunkel');
  await zweiterTab.locator('#login-username').fill(LOGINS.admin);
  await zweiterTab.locator('#login-password').fill(PASSWORT);
  await zweiterTab.locator('#password-form button[type="submit"]').click();
  await expect(zweiterTab.locator('#display-content')).toBeVisible();
  await expect(zweiterTab.locator('.control-btn[data-modus="in_house"]')).toHaveClass(/active/);
  await expect(zweiterTab.locator('body')).not.toHaveAttribute('data-theme', 'dunkel');
});

test('Nach dem Neuladen bleibt das Display angemeldet und zeigt die Standardansicht', async ({ page }) => {
  await page.goto('/display.html');
  await page.locator('#login-username').fill(LOGINS.admin);
  await page.locator('#login-password').fill(PASSWORT);
  await page.locator('#password-form button[type="submit"]').click();
  await expect(page.locator('#display-content')).toBeVisible();

  // Standardansicht aus den Einstellungen: Woche (nur in dieser Seite vorgegeben)
  await page.route('**/api.php/display/data*', async (route) => {
    const antwort = await route.fetch();
    const body = await antwort.json();
    body.data.config = { ...body.data.config, default_mode: 'week' };
    await route.fulfill({ response: antwort, json: body });
  });
  await page.reload();
  await expect(page.locator('#display-content')).toBeVisible();
  await expect(page.locator('#auth-screen')).toBeHidden();
  await expect(page.locator('.control-btn[data-modus="week"]')).toHaveClass(/active/);

  // Ist die Sitzung abgelaufen, erscheint die Anmeldung
  await page.unroute('**/api.php/display/data*');
  await page.evaluate(() => sessionStorage.setItem('display_session', 'abgelaufen'));
  await page.reload();
  await expect(page.locator('#password-container')).toBeVisible();
  await expect(page.locator('#display-content')).toBeHidden();
});

test('Display mit ungültigem Token zeigt die Anmeldung mit dem Grund', async ({ page }) => {
  await page.goto('/display.html#token=gibt-es-nicht');

  await expect(page.locator('#password-container')).toBeVisible();
  await expect(page.locator('#password-alert')).toHaveText('Ungültiger Token');
  await expect(page.locator('#display-content')).toBeHidden();

  // Die Anmeldung per Passwort funktioniert danach wie gewohnt
  await page.locator('#login-username').fill(LOGINS.admin);
  await page.locator('#login-password').fill(PASSWORT);
  await page.locator('#password-form button[type="submit"]').click();
  await expect(page.locator('#display-content')).toBeVisible();
});

test('PIN: nach einer falschen PIN gilt die nächste Eingabe, jede PIN wird einmal geprüft', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  // Der Testserver sieht den Browser als ::1; die Uhr ist ausgeschaltet
  await apiPut(token, '/settings/display', { pin: '24681357', allowed_ips: '::1, 127.0.0.1', widget_clock: '0' });
  try {
    const pruefungen = [];
    page.on('request', (r) => { if (r.url().endsWith('/display/auth')) pruefungen.push(JSON.parse(r.postData() || '{}').pin); });
    await page.goto('/display.html');
    await expect(page.locator('#pin-container')).toBeVisible();

    const tippe = async (pin) => {
      for (const ziffer of pin) await page.locator(`.pin-key[data-key="${ziffer}"]`).click();
    };
    // Fewer than six digits are not checked; OK checks six or seven, the eighth digit checks at once
    await tippe('11111');
    await page.locator('.pin-key[data-key="ok"]').click();
    await tippe('1');
    await page.locator('.pin-key[data-key="ok"]').click();
    await expect(page.locator('#pin-alert')).toHaveText('Falscher PIN');

    await tippe('24681357');
    await expect(page.locator('#display-content')).toBeVisible();
    expect(pruefungen).toEqual(['111111', '24681357']);

    // Die Einstellung "Uhrzeit anzeigen" gilt auch nach der PIN-Anmeldung
    await expect(page.locator('#display-datum')).not.toHaveText('--');
    await expect(page.locator('#display-uhr')).toBeHidden();
  } finally {
    await apiPut(token, '/settings/display', { pin: '', allowed_ips: '', widget_clock: '1' });
  }
});

test('Ansicht Heute: Schichtgruppen stehen nach Beginn zwischen den einzelnen Schichten', async ({ page }) => {
  await page.goto('/display.html');
  const reihenfolge = await page.evaluate(async (modul) => {
    const { today } = await import(modul);
    const schicht = (id, name, von, bis, gruppe = null) => ({
      id, name, start_time: von, end_time: bis, group_id: gruppe, group_name: gruppe ? 'Kasse Spät' : null,
      lead: null, employees: [], required_staff: 1, needs_lead: false,
    });
    const html = today({ today: [{ name: 'Kasse', color: '#2563eb', shifts: [
      schicht(1, 'Kasse Spät', '14:00', '21:15', 'g1'),
      schicht(2, 'Kasse Abend', '16:00', '21:15', 'g1'),
      schicht(3, 'Kasse Früh', '06:45', '14:00'),
      schicht(4, 'Kasse Nacht', '22:00', '06:00'),
    ] }] });
    const div = document.createElement('div');
    div.innerHTML = html;
    return [...div.querySelectorAll('.heute-row > .heute-schicht .schicht-name')].map((e) => e.textContent);
  }, '/js/display/ansichten.js');
  expect(reihenfolge).toEqual(['Kasse Früh', 'Kasse Spät', 'Kasse Nacht']);
});

test('Dunkles Display: Schichtleitung bleibt auch bei dunkler Markenfarbe lesbar', async ({ page }) => {
  await page.goto('/display.html');
  const kontrast = await page.evaluate(() => {
    document.documentElement.style.setProperty('--primary-color', '#1d4f91');
    document.body.dataset.theme = 'dark';
    const lead = document.createElement('span');
    lead.className = 'team-lead';
    lead.textContent = 'L. Leitung';
    document.body.appendChild(lead);
    // rgb(…) mit 0–255, color(srgb …) (aus color-mix) mit 0–1
    const rgb = (wert) => {
      const zahlen = wert.match(/[\d.]+/g).slice(0, 3).map(Number);
      return wert.startsWith('color(') ? zahlen.map((z) => z * 255) : zahlen;
    };
    const hell = ([r, g, b]) => {
      const kanal = (c) => { c /= 255; return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4; };
      return 0.2126 * kanal(r) + 0.7152 * kanal(g) + 0.0722 * kanal(b);
    };
    const text = hell(rgb(window.getComputedStyle(lead).color));
    const grund = hell(rgb(window.getComputedStyle(document.body).getPropertyValue('--display-card-bg').trim().replace('#', '')
      .match(/../g).map((h) => String(parseInt(h, 16))).join(',')));
    return (Math.max(text, grund) + 0.05) / (Math.min(text, grund) + 0.05);
  });
  expect(kontrast).toBeGreaterThan(4.5);
});
