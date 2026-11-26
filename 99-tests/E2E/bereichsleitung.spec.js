// @ts-check
const { test, expect } = require('@playwright/test');
const {
  anmelden, apiGet, apiPost, getAuthToken, oeffneTab, isoWoche, montag, LOGINS, API_URL,
} = require('./helpers');

/**
 * Bereichsleitung (Teamleitung): Rolle mit verantworteten Bereichen
 * vergeben, Anmeldung und was die Bereichsleitung sieht.
 * Eigener Mitarbeiter "Bea Bereichsleitung" (Lager) mit eigenem Login.
 */

test.describe.configure({ mode: 'serial' });

const LOGIN = 'bea.leitung';
const PASSWORT = 'Lager#Leitung2026';

test('Admin vergibt die Bereichsleitung mit Bereich im Mitarbeiterdialog', async ({ page }) => {
  const admin = await getAuthToken();
  await apiPost(admin, '/employees', {
    id: 'ma-bea', name: 'Bea Bereichsleitung', weekly_hours: 40, area_ids: ['b-lager'],
    work_days: [1, 2, 3, 4, 5],
    username: LOGIN, password: PASSWORT, role: 'employee', must_change_password: 0, send_invitation_email: false,
  });

  await anmelden(page, 'admin');
  await oeffneTab(page, 'mitarbeiter');
  await page.locator('#mitarbeiter-list tr', { hasText: 'Bea Bereichsleitung' }).locator('[title="Bearbeiten"]').click();
  const dialog = page.locator('#modal-mitarbeiter');
  await expect(dialog.locator('#leitung-bereiche-group')).toBeHidden();
  await dialog.locator('#input-rolle').selectOption('area_manager');
  await expect(dialog.locator('#leitung-bereiche-group')).toBeVisible();
  // Vorgewählt sind die Bereiche des Mitarbeiters
  await expect(dialog.locator('#leitung-bereiche label', { hasText: /^\s*Lager\s*$/ }).locator('input')).toBeChecked();
  await expect(dialog.locator('#leitung-bereiche label', { hasText: /^\s*Kasse\s*$/ }).locator('input')).not.toBeChecked();
  await dialog.getByRole('button', { name: 'Speichern' }).click();
  await expect(dialog).not.toHaveClass(/active/);

  const konto = (await apiGet(admin, '/users')).find((u) => u.username === LOGIN);
  expect(konto.role).toBe('area_manager');
  expect(konto.area_permissions).toEqual(['b-lager']);
});

test('Planer können keine Bereichsleitung vergeben', async () => {
  const planer = await getAuthToken('playwright_planer');
  const res = await fetch(`${API_URL}/employees`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${planer}` },
    body: JSON.stringify({
      id: 'ma-boris', name: 'Boris', weekly_hours: 20, area_ids: ['b-kasse'], work_days: [1],
      username: 'boris.b', password: 'Boris#Bereich2026', role: 'area_manager', area_permissions: ['b-kasse'],
    }),
  });
  expect(res.status).toBe(403);
});

test('Bereichsleitung meldet sich ohne Weiterleitungsschleife an', async ({ page }) => {
  const token = await getAuthToken(LOGIN, PASSWORT);
  let aufrufe = 0;
  page.on('framenavigated', (frame) => { if (frame === page.mainFrame()) aufrufe++; });
  await page.goto('/login.html');
  await page.evaluate((t) => sessionStorage.setItem('auth_token', t), token);
  await page.goto('/index.php');

  await expect(page.locator('body')).toBeVisible();
  await page.waitForTimeout(1000);
  expect(aufrufe).toBeLessThan(4);
  await expect(page).toHaveURL(/index\.php/);
});

async function alsBereichsleitung(page) {
  const token = await getAuthToken(LOGIN, PASSWORT);
  await page.goto('/login.html');
  await page.evaluate((t) => sessionStorage.setItem('auth_token', t), token);
  await page.goto('/index.php');
  return token;
}

test('Bereichsleitung sieht nur ihre Reiter und ihren Bereich', async ({ page }) => {
  // Heute je eine Schicht in Lager und Kasse
  const heute = new Date();
  const woche = isoWoche(heute);
  const weekday = [7, 1, 2, 3, 4, 5, 6][heute.getDay()];
  const admin = await getAuthToken(LOGINS.admin);
  for (const bereich of ['b-lager', 'b-kasse']) {
    await apiPost(admin, '/shifts', {
      year: woche.year, week: woche.week, weekday, area_id: bereich, name: `Leitungstest ${bereich}`,
      start_time: '22:00', end_time: '23:00', hours: 1, required_staff: 1, needs_lead: 0, color: '#123456',
    });
  }
  await alsBereichsleitung(page);

  for (const reiter of ['smartshifts', 'berichte', 'mitarbeiter', 'abwesenheiten', 'urlaub-admin']) {
    await expect(page.locator(`nav [data-tab="${reiter}"]`)).toBeVisible();
  }
  for (const reiter of ['bereiche', 'vorlagen', 'regeln', 'kommunikation', 'email']) {
    await expect(page.locator(`nav [data-tab="${reiter}"]`)).toBeHidden();
  }
  await expect(page.locator('.bereich-card[data-area-id="b-lager"]')).toContainText('Leitungstest b-lager');
  await expect(page.locator('.bereich-card[data-area-id="b-kasse"]')).toHaveCount(0);
  await expect(page.locator('#tab-smartshifts')).not.toContainText('Leitungstest b-kasse');

  // Mitarbeiterliste: nur Lager, ohne Anlegen und Löschen
  await oeffneTab(page, 'mitarbeiter');
  await expect(page.locator('#mitarbeiter-list')).toContainText('Bea Bereichsleitung');
  await expect(page.locator('#mitarbeiter-list')).not.toContainText('Paula Portal');
  await expect(page.locator('#add-mitarbeiter')).toBeHidden();
  await expect(page.locator('#mitarbeiter-list [title="Löschen"]').first()).toBeHidden();
});

test('Bereichsleitung speichert einen Mitarbeiter, der einen anderen Bereich leitet', async ({ page }) => {
  const admin = await getAuthToken(LOGINS.admin);
  await apiPost(admin, '/employees', {
    id: 'ma-kurt', name: 'Kurt Kassenleitung', weekly_hours: 40, area_ids: ['b-lager', 'b-kasse'],
    work_days: [1, 2, 3, 4, 5],
    username: 'kurt.leitung', password: 'Kasse#Leitung2026', role: 'area_manager', area_permissions: ['b-kasse'],
    must_change_password: 0, send_invitation_email: false,
  });
  await alsBereichsleitung(page);
  await oeffneTab(page, 'mitarbeiter');

  // Den Bereich Kasse kennt die Leitung des Lagers nicht beim Namen
  const zeile = page.locator('#mitarbeiter-list tr', { hasText: 'Kurt Kassenleitung' });
  await expect(zeile).toContainText('Lager, 1 weiterer Bereich');
  await zeile.locator('[title="Bearbeiten"]').click();
  const dialog = page.locator('#modal-mitarbeiter');
  await expect(dialog).toHaveClass(/active/);
  // With an account only admin and planner change the e-mail address
  await expect(dialog.locator('#input-email')).toBeDisabled();
  await dialog.locator('#input-stunden-h').fill('38');
  await dialog.getByRole('button', { name: 'Speichern' }).click();
  await expect(dialog).not.toHaveClass(/active/);

  // Without an account the area manager may still correct the address
  await page.locator('#mitarbeiter-list tr', { hasText: 'Lena Lager' }).locator('[title="Bearbeiten"]').click();
  await expect(dialog).toHaveClass(/active/);
  await expect(dialog.locator('#input-email')).toBeEnabled();
  await dialog.locator('#cancel-mitarbeiter').click();
  await expect(dialog).not.toHaveClass(/active/);

  const kurt = (await apiGet(admin, '/employees')).find((m) => m.id === 'ma-kurt');
  expect(kurt.weekly_hours).toBe(38);
  expect(kurt.area_ids).toEqual(['b-lager', 'b-kasse']);
});

test('Planer sehen die verantworteten Bereiche einer Bereichsleitung nicht', async ({ page }) => {
  await anmelden(page, 'planer');
  await oeffneTab(page, 'mitarbeiter');
  await page.locator('#mitarbeiter-list tr', { hasText: 'Bea Bereichsleitung' }).locator('[title="Bearbeiten"]').click();
  const dialog = page.locator('#modal-mitarbeiter');
  await expect(dialog).toHaveClass(/active/);
  await expect(dialog.locator('#input-rolle')).toHaveValue('area_manager');
  await expect(dialog.locator('#leitung-bereiche-group')).toBeHidden();
});

test('Bereichsleitung gibt nur ihren Bereich frei; die Woche ist dann teilweise freigegeben', async ({ page }) => {
  // Eine Woche, die kein anderer Test freigibt
  const woche = isoWoche(montag(11));
  const token = await getAuthToken(LOGIN, PASSWORT);
  await apiPost(token, '/week-releases', { year: woche.year, week: woche.week, send_email: false });

  const admin = await getAuthToken(LOGINS.admin);
  const stand = await apiGet(admin, `/week-releases/check/${woche.year}/${woche.week}`);
  // Bereiche anderer Specs können hinzukommen, je nachdem, wie weit diese schon sind
  expect(stand.areas).toMatchObject({ 'b-kasse': null, 'b-lager': 'released' });
  expect(stand.all_released).toBe(false);

  // Der Knopf der Planung zeigt den Teilstand
  await anmelden(page, 'admin');
  await expect(page.locator('#smartshifts-kw-list .kw-item.active')).toBeVisible();
  // Gegen Jahresende liegt die Woche schon im Folgejahr; ein Jahreswechsel springt auf KW 1
  const jahrAuswahl = page.locator('#smartshifts-year-dropdown');
  if ((await jahrAuswahl.inputValue()) !== String(woche.year)) {
    await jahrAuswahl.selectOption(String(woche.year));
    await expect(page.locator(`#smartshifts-kw-list .kw-item.active[data-week="1"][data-year="${woche.year}"]`)).toBeVisible();
  }
  await page.locator('#smartshifts-kw-dropdown').selectOption(String(woche.week));
  await expect(page.locator(`#smartshifts-kw-list .kw-item.active[data-week="${woche.week}"][data-year="${woche.year}"]`)).toBeVisible();
  await expect(page.locator('#kw-release-text')).toHaveText(/^Teilweise freigegeben \(1\/\d+\)$/);
});
