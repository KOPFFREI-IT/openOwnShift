// @ts-check
const { test, expect } = require('@playwright/test');
const {
  anmelden, api, apiGet, apiPost, date, getAuthToken, isoWoche, meldung, montag, oeffneTab, schichtKarte,
} = require('./helpers');

/**
 * Qualifikationen: im Reiter Bereiche anlegen, im Mitarbeiterdialog zuordnen,
 * an einer Schicht verlangen. Die Planung zeigt die Qualifikation an der Schicht
 * und warnt bei Fehlen; eine zwingende verhindert die Zuweisung.
 * Plant am Montag in 14 Wochen mit eigenem Bereich und eigenen Mitarbeitern.
 */

const MONTAG = montag(14);
const WOCHE = isoWoche(MONTAG);
const NAME = 'Staplerschein E2E';
const ALLE_TAGE = [1, 2, 3, 4, 5, 6, 7];

test.describe.configure({ mode: 'serial' });

let qualificationId;

test.beforeAll(async () => {
  const token = await getAuthToken();
  await apiPost(token, '/areas', { id: 'b-quali', name: 'Qualilager', color: '#0f766e' });
  for (const [id, name] of [['ma-quali-ute', 'Ute Qualifiziert'], ['ma-quali-kai', 'Kai Ohneschein']]) {
    await apiPost(token, '/employees', {
      id, name, weekly_hours: 40, area_ids: ['b-quali'], work_days: ALLE_TAGE, skip_user_creation: true,
    });
  }
});

test('Qualifikation im Reiter Bereiche anlegen', async ({ page }) => {
  await anmelden(page, 'planer');
  await oeffneTab(page, 'bereiche');
  await page.locator('#add-qualifikation').click();
  await page.locator('#qualifikation-name').fill(NAME);
  await page.locator('#qualifikation-zwingend').check();
  await page.locator('#form-qualifikation button[type="submit"]').click();

  const zeile = page.locator('#qualifikationen-list tr', { hasText: NAME });
  await expect(zeile).toContainText('Ja');
  const token = await getAuthToken();
  qualificationId = (await apiGet(token, '/qualifications')).find((q) => q.name === NAME).id;
});

test('Ein doppelter Name wird gemeldet', async ({ page }) => {
  await anmelden(page, 'planer');
  await oeffneTab(page, 'bereiche');
  await page.locator('#add-qualifikation').click();
  await page.locator('#qualifikation-name').fill(NAME);
  await page.locator('#form-qualifikation button[type="submit"]').click();

  await meldung(page, 'gibt es schon');
  await expect(page.locator('#modal-qualifikation')).toHaveClass(/active/);
});

test('Qualifikation im Mitarbeiterdialog zuordnen', async ({ page }) => {
  await anmelden(page, 'planer');
  await oeffneTab(page, 'mitarbeiter');
  await page.locator('#mitarbeiter-list tr', { hasText: 'Ute Qualifiziert' }).locator('[title="Bearbeiten"]').click();
  const dialog = page.locator('#modal-mitarbeiter');
  await expect(dialog).toHaveClass(/active/);
  await dialog.locator(`.qualifikation-checkbox[value="${qualificationId}"]`).check();
  await dialog.locator('button[type="submit"]').first().click();
  await expect(dialog).not.toHaveClass(/active/);

  const token = await getAuthToken();
  const ute = (await apiGet(token, '/employees')).find((m) => m.id === 'ma-quali-ute');
  expect(ute.qualifications).toEqual([{ id: qualificationId, valid_until: null }]);

  // Die Liste der Qualifikationen zählt Ute ohne neues Laden der Seite mit
  await oeffneTab(page, 'bereiche');
  await expect(page.locator('#qualifikationen-list tr', { hasText: NAME }).locator('td').nth(2)).toHaveText('1');
});

test('Planung zeigt die Qualifikation und verhindert die Zuweisung ohne', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await apiPost(token, '/shifts', {
    year: WOCHE.year, week: WOCHE.week, weekday: 1, area_id: 'b-quali', name: 'Staplerdienst',
    start_time: '07:00', end_time: '15:00', required_staff: 2, qualification_id: qualificationId,
  });
  const schichten = await apiGet(token, `/shifts/${WOCHE.year}/${WOCHE.week}`);
  const schicht = schichten.find((s) => s.area_id === 'b-quali');

  await page.reload();
  const karte = await schichtKarte(page, MONTAG, 'Staplerdienst');
  await expect(karte).toContainText(`🎓 ${NAME}`);
  const kai = karte.locator('.team-dropdowns select').first().locator('option', { hasText: 'Kai Ohneschein' });
  await expect(kai).toContainText(`Qualifikation „${NAME}“ fehlt (zwingend)`);
  await expect(kai).toHaveClass('option-blocked');

  const zuweisung = { year: WOCHE.year, week: WOCHE.week, shift_id: String(schicht.id), date: date(MONTAG) };
  expect((await api('POST', token, '/assignments', { ...zuweisung, employee_id: 'ma-quali-kai' })).status).toBe(409);
  expect((await api('POST', token, '/assignments', { ...zuweisung, employee_id: 'ma-quali-ute' })).status).toBe(200);
});

test('Eine deaktivierte Qualifikation sperrt nicht mehr', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  expect((await api('PUT', token, `/qualifications/${qualificationId}`, { name: NAME, required: true, active: false })).status).toBe(200);

  await page.reload();
  const karte = await schichtKarte(page, MONTAG, 'Staplerdienst');
  await expect(karte).not.toContainText('🎓');
  const kai = karte.locator('.team-dropdowns select').nth(1).locator('option', { hasText: 'Kai Ohneschein' });
  await expect(kai).not.toContainText('Qualifikation');
  await expect(kai).not.toHaveClass('option-blocked');
});
