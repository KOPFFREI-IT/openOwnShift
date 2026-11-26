// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, apiPost, apiPut, apiGet, apiRaw, getAuthToken, LOGINS, API_URL, date, isoWoche, montag, plusTage, schichtKarte } = require('./helpers');

/**
 * Exporte: Wochenplan zum Drucken und Kalenderdatei (ICS) einer Mitarbeiterin.
 */

// Mittwoch der nächsten Woche (andere Specs planen Montag und Dienstag)
const TAG = plusTage(montag(1), 2);
const WOCHE = isoWoche(TAG);

async function fruehschicht(token) {
  const schichten = await apiGet(token, `/shifts/${WOCHE.year}/${WOCHE.week}`);
  return schichten.find((s) => s.name === 'Frühschicht' && s.weekday === 3);
}

async function zuweisen(token, employeeId) {
  const schicht = await fruehschicht(token);
  await apiPost(token, '/assignments', {
    year: WOCHE.year, week: WOCHE.week, employee_id: employeeId, shift_id: String(schicht.id), date: date(TAG),
  });
}

test('Wochenplan zum Drucken zeigt die eingeplanten Mitarbeiter', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await zuweisen(token, 'ma-paula');

  await schichtKarte(page, TAG, 'Frühschicht');
  await page.locator('#export-dropdown-btn').click();
  const druckansicht = page.waitForEvent('popup');
  const druckSkript = page.context().waitForEvent('response', (r) => r.url().includes('/js/seiten/drucken.js'));
  await page.getByRole('button', { name: 'PDF: Mitarbeiter' }).click();
  const seite = await druckansicht;

  // Der Druckdialog kommt aus einer eigenen Datei (die CSP verbietet Inline-Skripte)
  expect((await druckSkript).status()).toBe(200);

  await expect(seite.locator('body')).toContainText('Paula Portal');
  expect(await seite.content()).not.toContain('<?php');
  await expect(seite.locator('body')).toContainText(`KW ${WOCHE.week}`);
});

/** Druckansicht über einen Export-Token, wie die Oberfläche sie öffnet */
async function druckansicht(token, typ) {
  const { token: exportToken } = await apiPost(token, '/export-token', { scope: `export/${typ}/${WOCHE.year}/${WOCHE.week}` });
  const resp = await fetch(`${API_URL}/export/${typ}/${WOCHE.year}/${WOCHE.week}?token=${exportToken}`);
  return { status: resp.status, text: await resp.text() };
}

test('Urlaubsverwaltung druckt die Mitarbeiter-Ansicht, interne Notizen sieht nur die Planung', async () => {
  const planer = await getAuthToken(LOGINS.planer);
  await apiPost(planer, '/messages', {
    kind: 'day_note', title: 'Interne Lagernotiz', date: date(TAG), area_id: 'b-lager', show_in_portal: 0,
  });
  const urlaub = await getAuthToken(LOGINS.urlaubsverwalter);

  const mitarbeiter = await druckansicht(urlaub, 'employees');
  expect(mitarbeiter.status).toBe(200);
  expect(mitarbeiter.text).toContain('Paula Portal');

  for (const typ of ['areas', 'timeline']) {
    const fuerUrlaub = await druckansicht(urlaub, typ);
    expect(fuerUrlaub.status).toBe(200);
    expect(fuerUrlaub.text).not.toContain('Interne Lagernotiz');
    expect((await druckansicht(planer, typ)).text).toContain('Interne Lagernotiz');
  }
});

test('Kalenderdatei enthält die Schicht mit Uhrzeit', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await zuweisen(token, 'ma-karl');

  const { token: exportToken } = await apiPost(token, '/export-token', { scope: 'export/ics/ma-karl' });
  const resp = await fetch(`${API_URL}/export/ics/ma-karl?year=${WOCHE.year}&week=${WOCHE.week}&token=${exportToken}`);

  expect(resp.headers.get('content-type')).toContain('text/calendar');
  const ics = await resp.text();
  const tag = date(TAG).replaceAll('-', '');
  expect(ics).toContain(`DTSTART;TZID=Europe/Berlin:${tag}T060000`);
  expect(ics).toContain(`DTEND;TZID=Europe/Berlin:${tag}T140000`);
  expect(ics).toContain('SUMMARY:Frühschicht - Kasse');
});

test('Export-Token gilt nur für den angefragten Export', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const { token: exportToken } = await apiPost(token, '/export-token', { scope: 'export/ics/ma-karl' });

  const fremd = await fetch(`${API_URL}/export/ics/ma-paula?year=${WOCHE.year}&week=${WOCHE.week}&token=${exportToken}`);

  expect(fremd.status).toBe(401);
});

test('HTML in Namen wird im Druckexport nicht ausgeführt', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await apiPost(token, '/employees', {
    id: 'ma-html', name: '<img src=x onerror="window.angriff=1">Eva', weekly_hours: 40, area_ids: ['b-kasse'],
    work_days: [1, 2, 3, 4, 5], skip_user_creation: true,
  });
  await zuweisen(token, 'ma-html');

  const { token: exportToken } = await apiPost(token, '/export-token', { scope: `export/employees/${WOCHE.year}/${WOCHE.week}` });
  await page.goto(`${API_URL}/export/employees/${WOCHE.year}/${WOCHE.week}?show_names=1&token=${exportToken}`);

  await expect(page.locator('body')).toContainText('<img src=x onerror="window.angriff=1">Eva');
  expect(await page.evaluate(() => window.angriff)).toBeUndefined();
});

test('Mitarbeiter laden ihre Kalenderdatei erst nach der Freigabe', async ({ request }) => {
  // Eine Woche, die kein anderer Test freigibt
  const woche = isoWoche(montag(9));
  const mitarbeiter = await getAuthToken(LOGINS.mitarbeiter);
  const laden = async () => {
    const { token: exportToken } = await apiPost(mitarbeiter, '/export-token', { scope: 'export/ics/ma-paula' });
    return request.get(`${API_URL}/export/ics/ma-paula?year=${woche.year}&week=${woche.week}&token=${exportToken}`);
  };

  expect((await laden()).status()).toBe(403);

  await apiPost(await getAuthToken(LOGINS.planer), '/week-releases', { year: woche.year, week: woche.week });
  const antwort = await laden();
  expect(antwort.status()).toBe(200);
  expect(await antwort.text()).toContain('BEGIN:VCALENDAR');
});

test('ZIP enthält eine Kalenderdatei je eingeplantem Mitarbeiter', async ({ page, request }) => {
  const token = await anmelden(page, 'planer');
  // Karl kann schon aus dem Kalendertest eingeplant sein (409)
  const schicht = await fruehschicht(token);
  await apiRaw('POST', token, '/assignments', {
    year: WOCHE.year, week: WOCHE.week, employee_id: 'ma-karl', shift_id: String(schicht.id), date: date(TAG),
  });

  const { token: exportToken } = await apiPost(token, '/export-token', { scope: `export/ics-bulk/${WOCHE.year}/${WOCHE.week}` });
  const antwort = await request.get(`${API_URL}/export/ics-bulk/${WOCHE.year}/${WOCHE.week}?token=${exportToken}`);

  expect(antwort.status()).toBe(200);
  expect(antwort.headers()['content-type']).toBe('application/zip');
  // Dateinamen stehen unkomprimiert in den ZIP-Verzeichniseinträgen
  expect((await antwort.body()).toString('latin1')).toContain('Karl_Kasse.ics');
});

test('Kalender-Abo liefert einen Feed unter der angezeigten Adresse', async ({ request }) => {
  const admin = await getAuthToken(LOGINS.admin);
  await apiPut(admin, '/admin/calendar-tokens/ma-paula/toggle-access', { allowed: true });

  const mitarbeiter = await getAuthToken(LOGINS.mitarbeiter);
  const { url } = await apiPost(mitarbeiter, '/portal/calendar-token');
  const antwort = await request.get(url);
  // Afterwards only whether a subscription exists, not its address
  const status = await apiGet(mitarbeiter, '/portal/calendar-token');
  expect(status.active).toBe(true);
  expect(JSON.stringify(status)).not.toContain(url.match(/calendar\/([0-9a-f]{64})/)[1]);

  expect(antwort.status()).toBe(200);
  expect(antwort.headers()['content-type']).toContain('text/calendar');
  expect(await antwort.text()).toContain('X-WR-CALNAME:Dienstplan Paula Portal');
});
