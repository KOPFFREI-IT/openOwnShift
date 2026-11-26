// @ts-check
/**
 * Laden der Planungsdaten (core/laden.js), wenn einzelne Abfragen scheitern.
 * Die Fehler gibt der Test über abgefangene Anfragen vor.
 */
const { test, expect } = require('@playwright/test');
const { loginAsAdmin, meldung, isoWoche } = require('./helpers');

// Zustand der Planung; das Modul ist dasselbe, das die Seite schon geladen hat
const DATEN = '/js/core/data.js';

test('Scheitert der Wechsel in eine andere Woche, bleibt die bisherige vollständig', async ({ page }) => {
  const heute = isoWoche();
  const ziel = heute.week > 1 ? heute.week - 1 : heute.week + 1;
  await page.route(`**/api.php/weeks/${heute.year}/${ziel}`, (route) => route.fulfill({ status: 500, json: { error: { code: 'internal_error', message: 'Woche nicht verfügbar' } } }));

  await loginAsAdmin(page);
  await expect(page.locator('#smartshifts-kw-list .kw-item.active')).toHaveAttribute('data-week', String(heute.week));
  const vorher = await page.evaluate(async (modul) => (await import(modul)).currentWeek.dates.map(d => d.date), DATEN);

  await page.locator(`#smartshifts-kw-list .kw-item[data-week="${ziel}"]`).click();
  await meldung(page, 'Woche nicht verfügbar');

  const woche = await page.evaluate(async (modul) => {
    const { currentWeek } = await import(modul);
    return { week: currentWeek.week, tage: currentWeek.dates.map(d => d.date) };
  }, DATEN);
  expect(woche).toEqual({ week: heute.week, tage: vorher });
  await expect(page.locator('#smartshifts-kw-list .kw-item.active')).toHaveAttribute('data-week', String(heute.week));
});

test('Fehlt das Wochen-Soll, bleiben die Abwesenheiten der Woche geladen', async ({ page }) => {
  const abwesenheit = { id: 'abw-laden', employee_id: 'ma-tim', start_date: '2000-01-01', end_date: '2999-12-31', typ: 'sick' };
  await page.route('**/api.php/absences/week/**', (route) => route.fulfill({ json: { data: [abwesenheit] } }));
  await page.route('**/api.php/reports/week/**', (route) => route.fulfill({ status: 500, json: { error: { code: 'internal_error', message: 'Soll nicht verfügbar' } } }));

  await loginAsAdmin(page);
  await meldung(page, 'Soll nicht verfügbar');

  const geladen = await page.evaluate(async (modul) => (await import(modul)).data.weekAbsences.map(a => a.id), DATEN);
  expect(geladen).toEqual(['abw-laden']);
});
