// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, apiPost, date, isoWoche, karte, montag, oeffneTag, plusTage } = require('./helpers');

/**
 * Anzeige der Planung: Navigation, Freigabeknopf und Zähler passen nach
 * Wochenwechseln und Zuweisungen zur angezeigten Woche. Geplant wird in
 * Woche +2 mit eigenen Schichtnamen.
 */

const MONTAG = montag(2);
const DIENSTAG = plusTage(MONTAG, 1);
const MITTWOCH = plusTage(MONTAG, 2);
const WOCHE = isoWoche(MONTAG);

// Die Seitenleiste zeigt den Monat, in dem die angezeigte Woche beginnt (am
// Jahresanfang den ersten Tag im neuen Jahr). Liegt der Mittwoch in einem
// anderen Monat, ändert eine Zuweisung an ihm die Monatsstunden nicht.
const MONATSBEZUG = [0, 1, 2, 3, 4, 5, 6].map((i) => plusTage(MONTAG, i)).find((t) => t.getFullYear() === WOCHE.year) || MONTAG;
const STUNDEN_IM_MONAT = MONATSBEZUG.getMonth() === MITTWOCH.getMonth() ? 4 : 0;

test.describe.configure({ mode: 'serial' });

async function schichtAnlegen(token, tag, weekday, name, bereich, soll) {
  const woche = isoWoche(tag);
  await apiPost(token, '/shifts', {
    year: woche.year, week: woche.week, weekday, area_id: bereich, name,
    start_time: '08:00', end_time: '12:00', hours: 4, required_staff: soll, needs_lead: 0, color: '#16a34a',
  });
}

test('Gespeicherter Tag einer anderen Woche: Auswahl und Freigabeknopf zeigen diese Woche', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await apiPost(token, '/week-releases', { year: WOCHE.year, week: WOCHE.week });

  // Tagesansicht auf dem Mittwoch der freigegebenen Woche, wie nach dem letzten Besuch
  await page.evaluate((tag) => {
    localStorage.setItem('smartshifts_state', JSON.stringify({ currentDate: tag, currentView: 'day' }));
  }, date(MITTWOCH));
  await page.reload();

  await expect(page.locator(`#smartshifts-day-list .day-item.active[data-date="${date(MITTWOCH)}"]`)).toBeVisible();
  await expect(page.locator('#smartshifts-kw-dropdown')).toHaveValue(String(WOCHE.week));
  await expect(page.locator('#smartshifts-year-dropdown')).toHaveValue(String(WOCHE.year));
  await expect(page.locator('#kw-release-text')).toHaveText('Freigegeben');
});

test('Zum Jahreswechsel zeigt die Navigation das ISO-Jahr der Woche', async ({ page }) => {
  // Samstag, 2. Januar 2027, gehört zu KW 53 des Jahres 2026
  await page.clock.install({ time: new Date(2027, 0, 2, 10, 0) });
  await anmelden(page, 'planer');

  const kw53 = page.locator('#smartshifts-kw-list .kw-item.active[data-week="53"][data-year="2026"]');
  await expect(kw53).toBeVisible();
  await expect(page.locator('#smartshifts-year-dropdown')).toHaveValue('2026');
  await expect(page.locator('#smartshifts-kw-dropdown')).toHaveValue('53');
  await expect(page.locator('#smartshifts-day-list .day-item.active[data-date="2027-01-02"]')).toBeVisible();

  // Weiter ins Folgejahr: KW 1 von 2027
  await page.locator('#smartshifts-kw-list .kw-year-nav[data-year="2027"]').click();
  await expect(page.locator('#smartshifts-kw-list .kw-item.active[data-week="1"][data-year="2027"]')).toBeVisible();
  await expect(page.locator('#smartshifts-year-dropdown')).toHaveValue('2027');

  await page.locator('#jump-to-today-btn').click();
  await expect(kw53).toBeVisible();
  await expect(page.locator('#smartshifts-year-dropdown')).toHaveValue('2026');
});

test('Zuweisen und Entfernen aktualisieren Tageszähler und Monatsstunden', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await schichtAnlegen(token, MITTWOCH, 3, 'Anzeige Zähler', 'b-kasse', 1);
  await page.reload();
  await oeffneTag(page, MITTWOCH);

  const tag = page.locator(`#smartshifts-day-list .day-item[data-date="${date(MITTWOCH)}"]`);
  const besetzt = async () => Number((await tag.textContent()).match(/(\d+)\/\d+/)[1]);
  const vorher = await besetzt();

  await page.locator('#hours-sidebar-toggle-btn').click();
  const monat = page.locator('#hours-sidebar .hours-sidebar-item[data-employee-id="ma-paula"] .hours-sidebar-item-monthly .hours-sidebar-item-hours');
  await expect(monat).toHaveText(/Monat: \d+\/\d+h/);
  const stunden = async () => Number((await monat.textContent()).match(/Monat: (\d+)\//)[1]);
  const stundenVorher = await stunden();

  const auswahl = karte(page, MITTWOCH, 'Anzeige Zähler').locator('select.team-select[data-slot="0"]');
  await auswahl.selectOption('ma-paula');
  await expect(karte(page, MITTWOCH, 'Anzeige Zähler').locator('.cell-besetzung').first()).toHaveText('MA: 1/1');
  await expect.poll(besetzt).toBe(vorher + 1);
  await expect.poll(stunden).toBe(stundenVorher + STUNDEN_IM_MONAT);

  await karte(page, MITTWOCH, 'Anzeige Zähler').locator('select.team-select[data-slot="0"]').selectOption('');
  await expect.poll(besetzt).toBe(vorher);
  await expect.poll(stunden).toBe(stundenVorher);
});

test('Auto-Planer: eine Person je Schicht nur einmal, Schließen mit × zeigt das Ergebnis', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  // Mehr Plätze als Kandidaten: Im Lager ist dienstags aus den Testdaten nur Sara
  // frei (Tim arbeitet nur Mo, Mi, Fr; Lena ist Schichtleitung), dazu ggf. Bea
  // aus der Spec der Bereichsleitung
  await schichtAnlegen(token, DIENSTAG, 2, 'Anzeige Inventur', 'b-lager', 3);
  await page.reload();
  await oeffneTag(page, DIENSTAG);

  await page.locator('#btn-auto-assignment').click();
  const assistent = page.locator('#modal-auto-assignment');
  await assistent.locator('#btn-auto-assignment-next').click();
  await expect(assistent.locator('#auto-assignment-step-2')).toBeVisible();

  const zeilen = assistent.locator('#proposals-table-body tr');
  const eigene = zeilen.filter({ hasText: 'Anzeige Inventur' });
  await expect(eigene).toHaveCount(3);
  for (const zeile of await zeilen.filter({ hasNotText: 'Anzeige Inventur' }).all()) {
    const ueberspringen = zeile.locator('.btn-skip:not([disabled])');
    if (await ueberspringen.count()) await ueberspringen.click();
  }
  const vorgeschlagen = await eigene.locator('td:nth-child(5) strong').allTextContents();
  expect(vorgeschlagen).toContain('Sara Springer');
  expect(new Set(vorgeschlagen).size).toBe(vorgeschlagen.length);
  await expect(eigene.filter({ hasText: 'Alle Kandidaten haben Konflikte' })).toHaveCount(3 - vorgeschlagen.length);

  const weiter = assistent.locator('#btn-auto-assignment-next');
  await expect(weiter).toHaveText(`${vorgeschlagen.length} Zuweisungen speichern`);
  await weiter.click();
  await expect(assistent.locator('#result-text')).toHaveText(`${vorgeschlagen.length} Zuweisungen erfolgreich gespeichert!`);
  await assistent.locator('#close-auto-assignment').click();
  await expect(assistent).not.toHaveClass(/active/);
  await expect(karte(page, DIENSTAG, 'Anzeige Inventur').locator('.cell-besetzung').first()).toHaveText(`MA: ${vorgeschlagen.length}/3`);
});
