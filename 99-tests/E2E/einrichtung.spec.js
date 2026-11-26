// @ts-check
/**
 * Einrichtungsassistent (modules/einrichtung). Die Testdatenbank wird von
 * parallel laufenden Specs genutzt: Leere Installation und Einrichtungsstand
 * stellt der Test über abgefangene Anfragen nach, die Anlage-Aufrufe fängt er
 * ab und prüft ihren Inhalt. Die Schnittstellen selbst prüfen eigene Specs.
 */
const { test, expect } = require('@playwright/test');
const { loginAsAdmin, oeffneTab } = require('./helpers');

/** Leere Installation: keine Bereiche, keine Mitarbeiter */
async function leereInstallation(page) {
  await page.route(/\/api\.php\/areas(\?.*)?$/, (route) =>
    route.request().method() === 'GET' ? route.fulfill({ json: { data: [] } }) : route.fallback());
  await page.route(/\/api\.php\/employees(\?.*)?$/, (route) =>
    route.request().method() === 'GET' ? route.fulfill({ json: { data: [] } }) : route.fallback());
}

/** Stand der Einrichtung in settings/branding; Änderungen daran werden gesammelt statt gespeichert */
async function brandingAbfangen(page, erledigt) {
  const gespeichert = [];
  await page.route('**/api.php/settings/branding', async (route) => {
    if (route.request().method() === 'PUT') {
      gespeichert.push(route.request().postDataJSON());
      return route.fulfill({ json: { data: null } });
    }
    const antwort = await route.fetch();
    const { data } = await antwort.json();
    return route.fulfill({ response: antwort, json: { data: { ...data, setup_completed: erledigt } } });
  });
  return gespeichert;
}

/** Fängt das Anlegen von Bereichen und Mitarbeitern ab */
async function anlageAbfangen(page) {
  const aufrufe = { bereiche: [], mitarbeiter: [], regeln: [], feiertage: [] };
  let n = 0;
  await page.route('**/api.php/settings/shifts', (route) => {
    if (route.request().method() !== 'PUT') return route.fallback();
    aufrufe.regeln.push(route.request().postDataJSON());
    return route.fulfill({ json: { data: { recalculated: 0 } } });
  });
  await page.route('**/api.php/public-holidays/import', (route) => {
    aufrufe.feiertage.push(route.request().postDataJSON());
    // Like the real API for Bavaria: holidays with a note are left out and reported
    return route.fulfill({ json: { data: { imported: 3, skipped: 0, needs_review: 1, holidays: [
      { date: '2026-01-06', name: 'Heilige Drei Könige', status: 'imported' },
      { date: '2026-08-08', name: 'Augsburger Friedensfest', note: 'Nur im Stadtgebiet Augsburg', status: 'needs_review' },
    ] } } });
  });
  await page.route(/\/api\.php\/areas$/, (route) => {
    if (route.request().method() !== 'POST') return route.fallback();
    aufrufe.bereiche.push(route.request().postDataJSON());
    return route.fulfill({ json: { data: { id: `b-neu-${++n}` } } });
  });
  await page.route(/\/api\.php\/employees$/, (route) => {
    if (route.request().method() !== 'POST') return route.fallback();
    aufrufe.mitarbeiter.push(route.request().postDataJSON());
    return route.fulfill({ json: { data: null } });
  });
  return aufrufe;
}

async function starteAssistent(page) {
  await oeffneTab(page, 'email');
  await page.locator('#einrichtung-starten').click();
  const dialog = page.locator('#modal-einrichtung');
  await expect(dialog).toBeVisible();
  return dialog;
}

test('Startet nicht von selbst, auch nicht bei einer leeren Installation', async ({ page }) => {
  await leereInstallation(page);
  await brandingAbfangen(page, false);
  await loginAsAdmin(page);
  await expect(page.locator('#smartshifts-container')).toBeVisible();
  await expect(page.locator('#modal-einrichtung')).toBeHidden();
});

test('Nach dem Einrichten wird der Assistent nicht mehr angeboten', async ({ page }) => {
  await brandingAbfangen(page, true);
  await loginAsAdmin(page);
  await oeffneTab(page, 'email');
  await expect(page.locator('.settings-subtabs')).toBeVisible();
  await expect(page.locator('.einrichtung-start')).toBeHidden();
});

test('Legt Name, Bereiche und Mitarbeiter mit eigenen Wochenstunden an und gilt danach als erledigt', async ({ page }) => {
  // Like a fresh installation on plain HTTP: no secure context, so no crypto.randomUUID
  await page.addInitScript(() => { delete Object.getPrototypeOf(window.crypto).randomUUID; });
  await leereInstallation(page);
  const branding = await brandingAbfangen(page, false);
  const aufrufe = await anlageAbfangen(page);
  await loginAsAdmin(page);
  const dialog = await starteAssistent(page);

  await dialog.locator('#einrichtung-name').fill('Café Testlauf');
  await dialog.locator('#einrichtung-bundesland').selectOption('BY');
  await dialog.locator('input[name="einrichtung-feiertage-arbeit"][value="1"]').check();
  await dialog.locator('#einrichtung-weiter').click();

  await expect(dialog.locator('.eb-name').first()).toHaveValue('Team');
  await dialog.locator('.eb-name').first().fill('Service');
  await dialog.locator('#einrichtung-bereich-neu').click();
  await dialog.locator('.eb-name').nth(1).fill('Küche');
  await dialog.locator('#einrichtung-weiter').click();

  const zeilen = dialog.locator('#einrichtung-mitarbeiter .einrichtung-zeile');
  await expect(zeilen).toHaveCount(3);
  await zeilen.nth(0).locator('.em-name').fill('Anna Beispiel');
  await zeilen.nth(0).locator('.em-stunden').fill('38.5');
  await zeilen.nth(1).locator('.em-name').fill('Ben Muster');
  await zeilen.nth(1).locator('.em-stunden').fill('12');
  await zeilen.nth(1).locator('.em-email').fill('falsch');
  await zeilen.nth(1).locator('.em-bereich').selectOption('Küche');
  await dialog.locator('#einrichtung-weiter').click();
  await expect(dialog.locator('#einrichtung-fehler')).toHaveText('„Ben Muster“: ungültige E-Mail-Adresse.');
  await zeilen.nth(1).locator('.em-email').fill('ben@example.org');
  await dialog.locator('#einrichtung-weiter').click();

  await expect(dialog.locator('#einrichtung-zusammenfassung')).toContainText('Anna Beispiel (38.5 Std.), Ben Muster (12 Std.)');
  await dialog.locator('#einrichtung-anlegen').click();
  await expect(dialog.locator('#einrichtung-ergebnis')).toContainText('2 Mitarbeiter angelegt');
  await expect(dialog.locator('#einrichtung-ergebnis')).toContainText('6 Feiertage eingetragen');
  // Named once, even though both years left it out
  await expect(dialog.locator('#einrichtung-ergebnis')).toContainText('nur an Schulen gelten: Augsburger Friedensfest. Wenn sie für Sie gelten, unter System > Feiertage');
  await expect(dialog.locator('#einrichtung-fertig')).toBeVisible();

  expect(branding).toEqual([{ app_name: 'Café Testlauf' }, { setup_completed: 1 }]);
  expect(aufrufe.regeln).toEqual([{ work_on_holidays: '1', state: 'BY' }]);
  const year = new Date().getFullYear();
  expect(aufrufe.feiertage).toEqual([{ year, state: 'BY' }, { year: year + 1, state: 'BY' }]);
  expect(aufrufe.bereiche).toEqual([{ name: 'Service' }, { name: 'Küche' }]);
  expect(aufrufe.mitarbeiter).toHaveLength(2);
  expect(aufrufe.mitarbeiter[0]).toMatchObject({ name: 'Anna Beispiel', weekly_hours: 38.5, email: null, area_ids: ['b-neu-1', 'b-neu-2'], skip_user_creation: true });
  expect(aufrufe.mitarbeiter[1]).toMatchObject({ name: 'Ben Muster', weekly_hours: 12, email: 'ben@example.org', area_ids: ['b-neu-2'] });
  expect(aufrufe.mitarbeiter[1]).not.toHaveProperty('work_days');
  expect(aufrufe.mitarbeiter[0].id).not.toEqual(aufrufe.mitarbeiter[1].id);
});

test('Ohne Bereich geht es nicht weiter; leere Mitarbeiterzeilen zählen nicht', async ({ page }) => {
  await leereInstallation(page);
  const branding = await brandingAbfangen(page, false);
  const aufrufe = await anlageAbfangen(page);
  await loginAsAdmin(page);
  const dialog = await starteAssistent(page);
  await dialog.locator('#einrichtung-weiter').click();

  await dialog.locator('[data-action="zeile-entfernen"]').first().click();
  await dialog.locator('#einrichtung-weiter').click();
  await expect(dialog.locator('#einrichtung-fehler')).toHaveText('Bitte mindestens einen Bereich angeben.');

  await dialog.locator('#einrichtung-bereich-neu').click();
  await dialog.locator('.eb-name').fill('Team');
  await dialog.locator('#einrichtung-weiter').click();
  await expect(dialog.locator('.em-bereich').first()).toBeHidden();
  await dialog.locator('#einrichtung-weiter').click();
  await expect(dialog.locator('#einrichtung-zusammenfassung')).toContainText('keine, später im Reiter Mitarbeiter');
  await dialog.locator('#einrichtung-anlegen').click();
  await expect(dialog.locator('#einrichtung-fertig')).toBeVisible();

  expect(aufrufe.mitarbeiter).toHaveLength(0);
  // Ohne Bundesland nichts importieren
  expect(aufrufe.feiertage).toHaveLength(0);
  expect(aufrufe.regeln[0]).not.toHaveProperty('state');
  expect(branding).toEqual([{ setup_completed: 1 }]);
});
