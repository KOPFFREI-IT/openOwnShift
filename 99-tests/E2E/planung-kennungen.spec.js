// @ts-check
const { test, expect } = require('@playwright/test');
const {
  anmelden, api, apiGet, apiPost, date, getAuthToken, isoWoche, montag, oeffneTab,
} = require('./helpers');

/**
 * Planung und Oberfläche entscheiden über Kennungen und Einstellungen statt
 * über Texte (Überstunden, anonymisiert), Team und Leitung schließen sich in
 * einer Schicht aus, Nachtschichten über die ganze Nacht, Wochenaktionen im
 * Protokoll. Geplant wird in Woche +33.
 */

const MONTAG = montag(33);
const WOCHE = isoWoche(MONTAG);

test.describe.configure({ mode: 'serial' });

test('Team und Leitung derselben Schicht schließen sich aus (Server und Planung)', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const { id } = await apiPost(token, '/shifts', {
    year: WOCHE.year, week: WOCHE.week, weekday: 1, area_id: 'b-kasse', name: 'Kennung Doppelt',
    start_time: '08:00', end_time: '12:00', required_staff: 1, needs_lead: 1,
  });
  const zuweisung = { year: WOCHE.year, week: WOCHE.week, employee_id: 'ma-karl', shift_id: String(id), date: date(MONTAG) };
  await apiPost(token, '/assignments', zuweisung);
  const alsLeitung = await api('POST', token, '/assignments/lead', zuweisung);
  expect(alsLeitung.status).toBe(409);
  expect(alsLeitung.body.error.message).toContain('schon im Team');

  // Dieselbe Einstufung in der Oberfläche (checkAssignment)
  const ergebnis = await page.evaluate(async ({ schichtId, tag }) => {
    const laden = (pfad) => import(pfad);
    const { data } = await laden('/js/core/data.js');
    const { checkAssignment } = await laden('/js/modules/smartshifts/helpers.js');
    const person = { id: 'ma-test', work_days: [], area_ids: ['b-kasse'], weekly_hours: 40 };
    const schicht = { id: schichtId, area_id: 'b-kasse', start_time: '08:00', end_time: '12:00', hours: 4 };
    data.schedule = { 'ma-test': [{ shift_id: schichtId, date: tag }] };
    data.scheduleLeads = {};
    const alsLeitung = checkAssignment(person, schicht, tag, true).blocked.length;
    const imTeam = checkAssignment(person, schicht, tag, false).blocked.length;
    data.schedule = {};
    data.scheduleLeads = { [tag]: { [schichtId]: 'ma-test' } };
    return [alsLeitung, imTeam, checkAssignment(person, schicht, tag, false).blocked.length];
  }, { schichtId: String(id), tag: date(MONTAG) });
  expect(ergebnis).toEqual([1, 0, 1]);
});

test('Überstunden tragen eine Kennung; die Schnellerstellung erkennt sie nicht am Text', async ({ page }) => {
  await anmelden(page, 'planer');
  const ergebnis = await page.evaluate(async () => {
    const laden = (pfad) => import(pfad);
    const { data } = await laden('/js/core/data.js');
    const { checkAssignment } = await laden('/js/modules/smartshifts/helpers.js');
    data.schedule = {};
    data.scheduleLeads = {};
    const person = { id: 'ma-test', work_days: [], area_ids: ['b-kasse'], weekly_hours: 1 };
    const schicht = { id: 'neu', area_id: 'b-kasse', start_time: '08:00', end_time: '16:00', hours: 8 };
    return checkAssignment(person, schicht, '2030-01-08', false).softCodes;
  });
  expect(ergebnis).toEqual(['overtime']);
});

test('Schicht 19:00 bis 07:00 gilt als Nachtschicht', async ({ page }) => {
  await anmelden(page, 'planer');
  const ergebnis = await page.evaluate(async () => {
    const laden = (pfad) => import(pfad);
    const { data } = await laden('/js/core/data.js');
    const { isNightShiftClient } = await laden('/js/modules/config/config.js');
    data.specialShiftConfig = { special_shifts_enabled: '1', night_starts_after: '20:00', night_ends_before: '06:00' };
    return [isNightShiftClient('19:00', '07:00'), isNightShiftClient('07:00', '19:00')];
  });
  expect(ergebnis).toEqual([true, false]);
});

test('Anonymisiert ist eine Kennzeichnung, kein Name', async ({ page }) => {
  const token = await getAuthToken();
  await apiPost(token, '/employees', {
    id: 'ma-kennung-anon', name: 'Anonymisiert_Echt', weekly_hours: 20, area_ids: ['b-kasse'],
    skip_user_creation: true, active: false,
  });
  await anmelden(page, 'admin');
  await oeffneTab(page, 'mitarbeiter');
  await page.locator('#show-inactive-toggle').setChecked(true);
  await page.locator('#mitarbeiter-list tr', { hasText: 'Anonymisiert_Echt' }).locator('[title="Bearbeiten"]').click();
  const dialog = page.locator('#modal-mitarbeiter');
  await expect(dialog).toHaveClass(/active/);
  // Nur deaktiviert: Anonymisieren bleibt möglich
  await expect(dialog.locator('#btn-anonymize-mitarbeiter')).toBeVisible();
});

test('Freigabe einer Woche steht mit Bezeichnung im Protokoll', async ({ page }) => {
  const token = await getAuthToken();
  await apiPost(token, '/week-releases', { year: WOCHE.year, week: WOCHE.week, area_ids: ['b-kasse'], send_email: false });
  const kennung = `${WOCHE.year}-W${String(WOCHE.week).padStart(2, '0')}`;

  await anmelden(page, 'admin');
  await oeffneTab(page, 'email');
  await page.locator('.settings-subtab[data-subtab="protokoll"]').click();
  await page.locator('#audit-filter-search').fill(kennung);
  await page.locator('#audit-filter-apply').click();
  const zeile = page.locator('#audit-log-tbody tr', { hasText: kennung }).first();
  await expect(zeile).toContainText('Woche freigegeben');
  expect((await apiGet(token, '/week-releases?year=' + WOCHE.year)).some((f) => f.week === WOCHE.week)).toBe(true);
});
