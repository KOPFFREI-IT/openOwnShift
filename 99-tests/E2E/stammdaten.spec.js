// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, apiGet, api } = require('./helpers');

/**
 * Stammdaten: Bereiche und Mitarbeiter mit eigenem Login anlegen.
 */

test('Admin legt einen Bereich an', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await page.locator('[data-tab="bereiche"]').first().click();
  await page.locator('#add-bereich').click();
  await page.locator('#input-bereichname').fill('Backstube');
  const anlegen = [];
  page.on('request', (r) => { if (r.method() === 'POST' && r.url().endsWith('/areas')) anlegen.push(r); });
  await page.locator('#modal-bereich button[type="submit"]').click();

  await expect(page.locator('#bereiche-table')).toContainText('Backstube');
  expect(anlegen, 'Speichern darf nur eine Anfrage senden').toHaveLength(1);
  const bereiche = await apiGet(token, '/areas');
  expect(bereiche.map((b) => b.name)).toContain('Backstube');
});

test('Admin legt einen Mitarbeiter mit Login an, der sich danach anmelden kann', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await page.locator('[data-tab="mitarbeiter"]').first().click();
  await page.locator('#add-mitarbeiter').click();

  const formular = page.locator('#modal-mitarbeiter');
  await formular.locator('#input-name').fill('Bernd Bäcker');
  await formular.locator('#input-stunden-h').fill('30');
  await formular.locator('#input-email').fill('bernd@example.test');
  await formular.locator('#bereiche-checkboxes').getByLabel('Kasse', { exact: true }).check();
  await formular.getByRole('button', { name: 'Nur Werktage' }).click();
  await formular.locator('#input-username').fill('bernd');
  await formular.locator('#input-password').fill('Backstube#2026');
  await formular.locator('#input-must-change-password').uncheck();
  await formular.locator('#input-rolle').selectOption('employee');
  await formular.locator('button[type="submit"]').click();

  await expect(page.locator('#mitarbeiter-table')).toContainText('Bernd Bäcker');
  const bernd = (await apiGet(token, '/employees')).find((m) => m.name === 'Bernd Bäcker');
  expect(bernd.weekly_hours).toBe(30);
  expect(bernd.area_ids).toEqual(['b-kasse']);
  expect(bernd.work_days).toEqual([1, 2, 3, 4, 5]);

  const login = await api('POST', null, '/auth/login', { username: 'bernd', password: 'Backstube#2026' });
  expect(login.status).toBe(200);
  expect(login.body.data.user.role).toBe('employee');
  expect(login.body.data.user.employee_id).toBe(bernd.id);
});

test('Ein zu schwaches Passwort verhindert das Anlegen', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await page.locator('[data-tab="mitarbeiter"]').first().click();
  await page.locator('#add-mitarbeiter').click();

  const formular = page.locator('#modal-mitarbeiter');
  await formular.locator('#input-name').fill('Willi Schwach');
  await formular.locator('#input-stunden-h').fill('40');
  await formular.locator('#bereiche-checkboxes').getByLabel('Lager', { exact: true }).check();
  await formular.locator('#input-username').fill('willi');
  await formular.locator('#input-password').fill('willi');
  await formular.locator('button[type="submit"]').click();

  await expect(formular.getByText('✗ Mindestens 8 Zeichen')).toBeVisible();
  await expect(formular.getByText('✗ Mindestens ein Großbuchstabe')).toBeVisible();
  await expect(formular).toBeVisible();
  const namen = (await apiGet(token, '/employees')).map((m) => m.name);
  expect(namen).not.toContain('Willi Schwach');
});

test('Teilzeitkraft ohne eigenen Jahresurlaub erhält den anteiligen Standard', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await page.locator('[data-tab="mitarbeiter"]').first().click();
  await page.locator('#add-mitarbeiter').click();

  const formular = page.locator('#modal-mitarbeiter');
  await formular.locator('#input-name').fill('Toni Teilzeit');
  await formular.locator('#input-stunden-h').fill('20');
  // Feste Arbeitstage Mo, Mi, Fr: drei von fünf Berechnungstagen
  for (const tag of [2, 4, 6, 7]) {
    await formular.locator(`.arbeitstag-checkbox[value="${tag}"]`).uncheck();
  }
  await formular.locator('#bereiche-checkboxes').getByLabel('Lager', { exact: true }).check();
  await formular.locator('#input-skip-user-creation').check();
  await expect(formular.locator('#input-jahresurlaub')).toHaveValue('');
  await formular.locator('button[type="submit"]').click();
  await expect(page.locator('#mitarbeiter-table')).toContainText('Toni Teilzeit');

  const year = new Date().getFullYear();
  const kontingente = await apiGet(token, `/leave/admin/allowances?year=${year}`);
  const toni = kontingente.find((k) => k.employee_name === 'Toni Teilzeit' && k.absence_type_id === 'vacation');
  expect(toni.entitlement).toBe(18); // 30 Tage Standard × 3 ÷ 5 Arbeitstage
});
