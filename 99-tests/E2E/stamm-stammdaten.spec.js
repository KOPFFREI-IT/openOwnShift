// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, api, apiGet, apiPost, bestaetigen, getAuthToken, oeffneTab } = require('./helpers');

/**
 * Stammdaten: Mitarbeiter bearbeiten und deaktivieren, Schnellaktionen im
 * Mitarbeiterdialog, Bereich bearbeiten, Verfügbarkeitsregel anlegen,
 * Monatsbericht. Die Spec legt eigene Mitarbeiter und Bereiche an und plant
 * keine Schichten.
 */

const MO_FR = [1, 2, 3, 4, 5];

test.describe.configure({ mode: 'serial' });

/** Bestätigt die App-eigene Meldung und prüft ihren Text. */
async function meldungBestaetigen(page, text) {
  await expect(page.locator('#custom-alert-message')).toContainText(text);
  await page.locator('#custom-alert-ok').click();
  await expect(page.locator('#custom-alert')).not.toHaveClass(/active/);
}

async function mitarbeiterAnlegen(token, id, name, extra = {}) {
  await apiPost(token, '/employees', {
    id,
    name,
    weekly_hours: 30,
    area_ids: ['b-lager'],
    work_days: MO_FR,
    active: true,
    skip_user_creation: true,
    ...extra,
  });
}

async function mitarbeiter(token, id) {
  return (await apiGet(token, '/employees?active_only=0')).find((m) => m.id === id);
}

async function bearbeiteMitarbeiter(page, name) {
  await oeffneTab(page, 'mitarbeiter');
  await page.locator('#mitarbeiter-list tr', { hasText: name }).locator('[title="Bearbeiten"]').click();
  const dialog = page.locator('#modal-mitarbeiter');
  await expect(dialog).toHaveClass(/active/);
  await expect(dialog.locator('#modal-mitarbeiter-title')).toHaveText('Mitarbeiter bearbeiten');
  return dialog;
}

test.beforeAll(async () => {
  const token = await getAuthToken();
  await mitarbeiterAnlegen(token, 'ma-stamm-erna', 'Erna Stammdaten');
  await mitarbeiterAnlegen(token, 'ma-stamm-olaf', 'Olaf Stammdaten', {
    skip_user_creation: false,
    username: 'olaf.stamm',
    password: 'Stamm#Olaf2026',
    role: 'employee',
    must_change_password: 0,
    email: 'olaf.stamm@example.test',
    send_invitation_email: false,
  });
  await mitarbeiterAnlegen(token, 'ma-stamm-hugo', 'Hugo Stammdaten');
  await mitarbeiterAnlegen(token, 'ma-stamm-ida', 'Ida Stammdaten');
  await mitarbeiterAnlegen(token, 'ma-stamm-anna', 'Anna Anonym');
  await mitarbeiterAnlegen(token, 'ma-stamm-kurt', 'Kurt Konto', { email: 'kurt.konto@example.test' });
  await apiPost(token, '/areas', { id: 'b-stamm-theke', name: 'Stamm-Theke', color: '#123456' });
});

test('Mitarbeiter bearbeiten und deaktivieren', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  const dialog = await bearbeiteMitarbeiter(page, 'Erna Stammdaten');
  await expect(dialog.locator('#input-name')).toHaveValue('Erna Stammdaten');
  await expect(dialog.locator('#input-stunden-h')).toHaveValue('30');
  await expect(dialog.locator('#quick-reset-password')).toBeHidden();
  await expect(dialog.locator('#quick-add-abwesenheit')).toBeVisible();

  await dialog.locator('#input-stunden-h').fill('25');
  await dialog.locator('#input-stunden-min').selectOption('30');
  await expect(dialog.locator('#stunden-preview')).toHaveText('= 25,50h');
  await dialog.locator('#input-stunden-h').fill('50');
  await expect(dialog.locator('#stunden-validation-msg')).toContainText('ungewöhnlich hoch');
  await dialog.locator('#input-stunden-h').fill('25');
  await expect(dialog.locator('#stunden-validation-msg')).toBeHidden();

  const tage = dialog.locator('.arbeitstag-checkbox');
  await dialog.getByRole('button', { name: 'Alle auswählen' }).click();
  for (const tag of await tage.all()) await expect(tag).toBeChecked();
  await dialog.getByRole('button', { name: 'Keine' }).click();
  for (const tag of await tage.all()) await expect(tag).not.toBeChecked();
  await dialog.locator('.arbeitstag-checkbox[value="1"]').check();
  await dialog.locator('.arbeitstag-checkbox[value="2"]').check();

  await expect(dialog.locator('#feiertag-hart-container')).toBeHidden();
  await dialog.locator('#input-feiertage-verfuegbar').uncheck();
  await expect(dialog.locator('#feiertag-hart-container')).toBeVisible();
  await dialog.locator('#input-feiertage-hart').check();
  await dialog.locator('#input-aktiv').uncheck();
  await dialog.getByRole('button', { name: 'Speichern' }).click();
  await expect(dialog).not.toHaveClass(/active/);

  const erna = await mitarbeiter(token, 'ma-stamm-erna');
  expect(erna.weekly_hours).toBe(25.5);
  expect(Boolean(erna.active)).toBe(false);
  expect(erna.work_days).toEqual([1, 2]);
  expect(Boolean(erna.works_holidays)).toBe(false);
  expect(Boolean(erna.works_holidays_strict)).toBe(true);

  // Inaktive erscheinen erst mit dem Schalter "Inaktive anzeigen"
  const zeile = page.locator('#mitarbeiter-list tr', { hasText: 'Erna Stammdaten' });
  await expect(zeile).toHaveCount(0);
  await page.locator('#show-inactive-toggle').check();
  await expect(zeile).toContainText('Inaktiv');
  await expect(zeile).toContainText('25.5');
});

test('Reiterwahl während des Ladens bleibt nach dem Laden erhalten', async ({ page }) => {
  const token = await getAuthToken();
  await page.goto('/login.html');
  await page.evaluate((t) => {
    sessionStorage.setItem('auth_token', t);
    localStorage.setItem('activeTab', 'smartshifts');
  }, token);
  // Langsamer Server: Der Klick fällt in das Laden der Daten
  await page.route('**/api.php/**', async (route) => {
    await new Promise((weiter) => setTimeout(weiter, 300));
    await route.continue();
  });
  await page.goto('/index.php');
  await page.locator('[data-tab="mitarbeiter"]').first().click();
  await expect(page.locator('#tab-mitarbeiter')).toBeVisible({ timeout: 20000 });
  await expect(page.locator('#mitarbeiter-list tr', { hasText: 'Olaf Stammdaten' })).toBeVisible();
  await expect(page.locator('#tab-smartshifts')).toBeHidden();
});

test('Mitarbeiterliste filtern und Filter zurücksetzen', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneTab(page, 'mitarbeiter');
  const liste = page.locator('#mitarbeiter-list');
  await expect(liste).toContainText('Hugo Stammdaten');
  await page.locator('#mitarbeiter-search').fill('Hugo Stamm');
  await expect(liste.locator('tr')).toHaveCount(1);
  await expect(liste).toContainText('Hugo Stammdaten');
  await page.locator('#reset-filter').click();
  await expect(page.locator('#mitarbeiter-search')).toHaveValue('');
  await expect(liste).toContainText('Karl Kasse');

  await page.locator('#filter-account-rolle').selectOption('none');
  await expect(liste).toContainText('Hugo Stammdaten');
  await expect(liste).not.toContainText('Olaf Stammdaten');
  await page.locator('#filter-bereich').selectOption('b-kasse');
  await expect(liste).toContainText('Karl Kasse');
  await expect(liste).not.toContainText('Hugo Stammdaten');
  await page.locator('#reset-filter').click();
  await expect(page.locator('#filter-bereich')).toHaveValue('all');
  await expect(liste).toContainText('Olaf Stammdaten');
});

test('Schnellaktionen im Mitarbeiterdialog: Abwesenheit, Verfügbarkeiten und Passwort', async ({ page }) => {
  await anmelden(page, 'admin');
  const dialog = await bearbeiteMitarbeiter(page, 'Olaf Stammdaten');
  await expect(dialog.locator('#input-username')).toHaveValue('olaf.stamm');
  await expect(dialog.locator('#input-username')).toBeDisabled();
  await expect(dialog.locator('#quick-send-invitation')).toBeVisible();

  await dialog.locator('#quick-add-abwesenheit').click();
  const abwesenheit = page.locator('#modal-abwesenheit');
  await expect(abwesenheit).toHaveClass(/active/);
  await expect(abwesenheit.locator('#input-abw-mitarbeiter')).toHaveValue('ma-stamm-olaf');
  await abwesenheit.locator('#cancel-abwesenheit').click();
  await expect(abwesenheit).not.toHaveClass(/active/);

  await dialog.locator('#quick-verfuegbarkeiten').click();
  const verfuegbarkeiten = page.locator('#modal-verfuegbarkeiten');
  await expect(verfuegbarkeiten).toHaveClass(/active/);
  await expect(verfuegbarkeiten.locator('#verfuegbarkeit-mitarbeiter-name')).toHaveText('Olaf Stammdaten');
  await verfuegbarkeiten.locator('#close-verfuegbarkeit-modal').click();
  await expect(verfuegbarkeiten).not.toHaveClass(/active/);

  await dialog.locator('#quick-reset-password').click();
  const zuruecksetzen = page.locator('#modal-reset-password');
  await expect(zuruecksetzen).toHaveClass(/active/);
  await expect(zuruecksetzen.locator('#reset-password-username')).toHaveText('olaf.stamm');
  await zuruecksetzen.locator('#reset-password-new').fill('Neu#Olaf2026');
  await zuruecksetzen.locator('#reset-password-confirm').fill('Neu#Olaf2026');
  await zuruecksetzen.locator('#reset-password-must-change').uncheck();
  await zuruecksetzen.getByRole('button', { name: 'Passwort zurücksetzen' }).click();
  await meldungBestaetigen(page, 'Passwort erfolgreich zurückgesetzt!');
  await expect(zuruecksetzen).not.toHaveClass(/active/);

  const login = await api('POST', null, '/auth/login', { username: 'olaf.stamm', password: 'Neu#Olaf2026' });
  expect(login.status).toBe(200);

  await dialog.locator('#cancel-mitarbeiter').click();
  await expect(dialog).not.toHaveClass(/active/);
});

test('Escape schließt das oberste Modal, eine offene Rückfrage zuerst', async ({ page }) => {
  await anmelden(page, 'admin');
  const dialog = await bearbeiteMitarbeiter(page, 'Hugo Stammdaten');

  await dialog.locator('#quick-add-abwesenheit').click();
  const abwesenheit = page.locator('#modal-abwesenheit');
  await expect(abwesenheit).toHaveClass(/active/);
  await page.keyboard.press('Escape');
  await expect(abwesenheit).not.toHaveClass(/active/);
  await expect(dialog).toHaveClass(/active/);

  await dialog.locator('#btn-anonymize-mitarbeiter').click();
  await expect(page.locator('#custom-confirm')).toHaveClass(/active/);
  await page.keyboard.press('Escape');
  await expect(page.locator('#custom-confirm')).not.toHaveClass(/active/);
  await expect(dialog).toHaveClass(/active/);

  await page.keyboard.press('Escape');
  await expect(dialog).not.toHaveClass(/active/);
});

test('Bereich bearbeiten und einen Mitarbeiter zuordnen', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await oeffneTab(page, 'bereiche');
  const zeile = page.locator('#bereiche-list tr', { hasText: 'Stamm-Theke' });
  await expect(zeile).toContainText('0 von');
  await zeile.getByText('Stamm-Theke').click();

  const dialog = page.locator('#modal-bereich');
  await expect(dialog).toHaveClass(/active/);
  await expect(dialog.locator('#modal-bereich-title')).toHaveText('Bereich bearbeiten');
  await expect(dialog.locator('#input-bereichname')).toHaveValue('Stamm-Theke');
  await dialog.locator('#input-bereichname').fill('Stamm-Tresen');
  await dialog.locator('#input-bereich-farbe').fill('#aa5500');

  await dialog.locator('[data-bereich-tab="mitarbeiter"]').click();
  await expect(dialog.locator('#bereich-tab-mitarbeiter')).toBeVisible();
  await dialog.locator('#bereich-mitarbeiter-search').fill('Hugo');
  await dialog.locator('#bereich-mitarbeiter-list input[data-employee-id="ma-stamm-hugo"]').check();
  await dialog.locator('[data-bereich-tab="grunddaten"]').click();
  await expect(dialog.locator('#bereich-tab-grunddaten')).toBeVisible();
  await dialog.locator('button[type="submit"]').click();
  await expect(dialog).not.toHaveClass(/active/);

  const bereich = (await apiGet(token, '/areas')).find((b) => b.id === 'b-stamm-theke');
  expect(bereich.name).toBe('Stamm-Tresen');
  expect(bereich.color).toBe('#aa5500');
  const hugo = await mitarbeiter(token, 'ma-stamm-hugo');
  expect(hugo.area_ids).toEqual(expect.arrayContaining(['b-lager', 'b-stamm-theke']));
  await expect(page.locator('#bereiche-list tr', { hasText: 'Stamm-Tresen' })).toContainText('1 von');
});

test('Ein gelöschter Bereich kommt beim Speichern eines Mitarbeiters nicht zurück', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await apiPost(token, '/areas', { id: 'b-stamm-weg', name: 'Stamm-Abriss', color: '#654321' });
  await mitarbeiterAnlegen(token, 'ma-stamm-wim', 'Wim Stammdaten', { area_ids: ['b-lager', 'b-stamm-weg'] });
  await page.reload();

  await oeffneTab(page, 'bereiche');
  await page.locator('#bereiche-list tr', { hasText: 'Stamm-Abriss' }).locator('[title="Löschen"]').click();
  await bestaetigen(page);
  await expect(page.locator('#bereiche-list')).not.toContainText('Stamm-Abriss');

  const dialog = await bearbeiteMitarbeiter(page, 'Wim Stammdaten');
  await dialog.getByRole('button', { name: 'Speichern' }).click();
  await expect(dialog).not.toHaveClass(/active/);
  expect((await mitarbeiter(token, 'ma-stamm-wim')).area_ids).toEqual(['b-lager']);
});

test('Verfügbarkeitsregel im Tab Regeln anlegen, umschalten und löschen', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await oeffneTab(page, 'regeln');
  await page.locator('#add-regel').click();

  const dialog = page.locator('#modal-verfuegbarkeiten');
  await expect(dialog).toHaveClass(/active/);
  await dialog.locator('#verf-mitarbeiter-dropdown').selectOption('ma-stamm-ida');
  await expect(dialog.locator('#verfuegbarkeit-mitarbeiter-name')).toHaveText('Ida Stammdaten');
  await dialog.locator('#add-verfuegbarkeit-regel').click();
  await dialog.locator('#verf-typ').selectOption('weekday');
  await dialog.locator('.verf-wochentag-checkbox[value="1"]').check();
  await dialog.locator('#verf-ist-verfuegbar').selectOption('0');
  await dialog.locator('#verf-regel-typ').selectOption('soft');
  await dialog.locator('#verf-beschreibung').fill('Stamm: montags nie');
  await dialog.getByRole('button', { name: 'Regel speichern' }).click();
  await expect(dialog.locator('#verfuegbarkeit-list')).toContainText('Stamm: montags nie');
  await dialog.locator('#close-verfuegbarkeit-modal').click();
  await expect(dialog).not.toHaveClass(/active/);

  const zeile = page.locator('#regeln-list tr', { hasText: 'Stamm: montags nie' });
  await expect(zeile).toContainText('Ida Stammdaten');
  // Typ-Filter: die Wochentagsregel verschwindet bei "Wochentag + Zeitraum"
  await page.locator('#filter-regel-typ').selectOption('time_window');
  await expect(zeile).toHaveCount(0);
  await page.locator('#filter-regel-typ').selectOption('weekday');
  await expect(zeile).toHaveCount(1);
  await page.locator('#filter-regel-typ').selectOption('all');
  const regel = (await apiGet(token, '/availability-rules')).find((r) => r.description === 'Stamm: montags nie');
  expect(regel.employee_id).toBe('ma-stamm-ida');
  expect(regel.strictness).toBe('soft');

  // Bearbeiten bei langsamer Antwort: das Formular bleibt gefüllt offen
  await page.route('**/api.php/availability-rules?employee_id=*', async (route) => {
    await new Promise((weiter) => setTimeout(weiter, 500));
    await route.continue();
  });
  await zeile.locator('[title="Bearbeiten"]').click();
  await expect(dialog).toHaveClass(/active/);
  await expect(dialog.locator('#verfuegbarkeit-form')).toBeVisible();
  await expect(dialog.locator('#verf-beschreibung')).toHaveValue('Stamm: montags nie');
  await page.unroute('**/api.php/availability-rules?employee_id=*');
  await dialog.locator('#close-verfuegbarkeit-modal').click();

  // Neue Regel aus dem Tab: noch kein Mitarbeiter gewählt, nicht der zuletzt angezeigte
  await page.locator('#add-regel').click();
  await expect(dialog.locator('#verfuegbarkeit-fuer')).toBeHidden();
  await expect(dialog.locator('#verfuegbarkeit-list')).toContainText('Bitte zuerst einen Mitarbeiter auswählen');
  await dialog.locator('#close-verfuegbarkeit-modal').click();

  await zeile.getByRole('button', { name: '✓ Aktiv' }).click();
  await expect(zeile.getByRole('button', { name: '✗ Inaktiv' })).toBeVisible();

  await zeile.locator('[title="Löschen"]').click();
  await bestaetigen(page);
  await expect(zeile).toHaveCount(0);
});

test('Monatsbericht anzeigen und zwischen Monaten und Jahresübersicht wechseln', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneTab(page, 'berichte');
  const heute = new Date();
  const monat = page.locator('#monat-select');
  await expect(monat).toHaveValue(String(heute.getMonth() + 1));
  await expect(page.locator('#monat-jahr-select')).toHaveValue(String(heute.getFullYear()));
  await expect(page.locator('#stat-schichten')).not.toHaveText('--');
  await expect(page.locator('#mitarbeiter-detail-tbody')).toContainText('Karl Kasse');

  const vormonat = new Date(heute.getFullYear(), heute.getMonth() - 1, 1);
  await page.locator('#prev-month').click();
  await expect(monat).toHaveValue(String(vormonat.getMonth() + 1));
  await page.locator('#goto-current-month').click();
  await expect(monat).toHaveValue(String(heute.getMonth() + 1));
  await page.locator('#next-month').click();
  await expect(monat).toHaveValue(String(((heute.getMonth() + 1) % 12) + 1));
  await page.locator('#goto-current-month').click();

  await page.locator('#toggle-jahresuebersicht').click();
  await expect(page.locator('#jahr-navigation')).toBeVisible();
  await expect(page.locator('#monat-navigation')).toBeHidden();
  await expect(page.locator('#jahr-select')).toHaveValue(String(heute.getFullYear()));
  await page.locator('#toggle-jahresuebersicht').click();
  await expect(page.locator('#monat-navigation')).toBeVisible();
});

test('Monatsbericht: Abschnitte per Tastatur, Sortierung nach mehrmaligem Laden', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneTab(page, 'berichte');
  const tabelle = page.locator('#mitarbeiter-detail-tbody');
  await expect(tabelle).toContainText('Karl Kasse');
  // Mehrmals laden: die Sortierung darf je Klick nur einmal wirken
  await page.locator('#next-month').click();
  await page.locator('#goto-current-month').click();
  await expect(tabelle).toContainText('Karl Kasse');

  const kopf = page.locator('.collapsable-header[data-target="mitarbeiter-detail-section"]');
  await kopf.focus();
  await page.keyboard.press('Enter');
  await expect(kopf).toHaveAttribute('aria-expanded', 'true');
  await expect(page.locator('#mitarbeiter-detail-section')).not.toHaveClass(/collapsed/);

  const namen = () => tabelle.locator('tr td:first-child').allTextContents();
  await page.locator('#mitarbeiter-detail-table th[data-sort="name"]').click();
  const aufsteigend = await namen();
  expect(aufsteigend).toEqual([...aufsteigend].sort((a, b) => a.localeCompare(b, 'de')));
  await page.locator('#mitarbeiter-detail-table th[data-sort="name"]').click();
  expect(await namen()).toEqual([...aufsteigend].reverse());
});

test('Mitarbeiter anonymisieren', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  const dialog = await bearbeiteMitarbeiter(page, 'Anna Anonym');
  await dialog.locator('#btn-anonymize-mitarbeiter').click();
  // Zwei Bestätigungen direkt nacheinander
  await expect(page.locator('#custom-confirm-message')).toContainText('wirklich anonymisieren');
  await page.locator('#custom-confirm-ok').click();
  await expect(page.locator('#custom-confirm-message')).toContainText('Letzte Warnung');
  await bestaetigen(page);
  await meldungBestaetigen(page, 'Mitarbeiter wurde anonymisiert');

  // Die Liste wird neu geladen; anonymisierte Mitarbeiter sind inaktiv
  await expect(page.locator('#mitarbeiter-list')).not.toContainText('Anna Anonym');
  const anna = await mitarbeiter(token, 'ma-stamm-anna');
  expect(anna.name).toMatch(/^Anonymisiert/);
  await page.locator('#show-inactive-toggle').setChecked(true);
  await expect(page.locator('#mitarbeiter-list tr', { hasText: anna.name })).toContainText('Inaktiv');
});

test('Planer speichert einen Mitarbeiter mit Konto; Rolle bleibt, E-Mail des genutzten Kontos nicht', async ({ page }) => {
  const admin = await getAuthToken();
  await anmelden(page, 'planer');
  const dialog = await bearbeiteMitarbeiter(page, 'Olaf Stammdaten');
  await expect(dialog.locator('#input-rolle')).toBeDisabled();
  await expect(dialog.locator('#quick-reset-password')).toBeHidden();

  // Olaf hat sich schon angemeldet: Seine Adresse ändert nur ein Admin (Schutz vor Kontoübernahme)
  await dialog.locator('#input-email').fill('olaf.neu@example.test');
  await dialog.getByRole('button', { name: 'Speichern' }).click();
  await meldungBestaetigen(page, 'nur ein Administrator');
  await dialog.locator('#input-email').fill('olaf.stamm@example.test');
  await dialog.locator('#input-stunden-h').fill('30');
  await dialog.getByRole('button', { name: 'Speichern' }).click();
  await expect(dialog).not.toHaveClass(/active/);
  await expect(page.locator('#custom-alert')).not.toHaveClass(/active/);

  const konto = (await apiGet(admin, '/users')).find((u) => u.username === 'olaf.stamm');
  expect(konto.email).toBe('olaf.stamm@example.test');
  expect(konto.role).toBe('employee');
});

test('Benutzername ohne Passwort wird gemeldet statt still übergangen', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  const dialog = await bearbeiteMitarbeiter(page, 'Kurt Konto');
  await dialog.locator('#input-username').fill('kurt.konto');
  await dialog.getByRole('button', { name: 'Speichern' }).click();
  await meldungBestaetigen(page, 'bitte ein Passwort eingeben');
  await expect(dialog).toHaveClass(/active/);

  await dialog.locator('#input-password').fill('Konto#Kurt2026');
  await dialog.locator('#input-send-invitation-email').uncheck();
  await dialog.getByRole('button', { name: 'Speichern' }).click();
  await meldungBestaetigen(page, 'Benutzer-Account wurde erstellt');
  const konto = (await apiGet(token, '/users')).find((u) => u.username === 'kurt.konto');
  expect(konto.email).toBe('kurt.konto@example.test');
});

test('Planer sehen den Monatsbericht', async ({ page }) => {
  await anmelden(page, 'planer');
  await expect(page.locator('#nav-berichte')).toBeVisible();
  await oeffneTab(page, 'berichte');
  await expect(page.locator('#stat-schichten')).not.toHaveText('--');
  await expect(page.locator('#custom-alert.active')).toHaveCount(0);
});

test('Monatsbericht blättert über den Jahreswechsel in beide Richtungen', async ({ page }) => {
  await anmelden(page, 'planer');
  await oeffneTab(page, 'berichte');
  await expect(page.locator('#stat-schichten')).not.toHaveText('--');
  const anfrage = () => page.waitForRequest((r) => r.url().includes('/reports/month?'));
  const monatVon = (url) => Object.fromEntries(new URL(url).searchParams);
  // Bis zu einem Januar vorblättern, dann einen Monat zurück: Dezember des Vorjahres
  let stand;
  do {
    const naechste = anfrage();
    await page.locator('#next-month').click();
    stand = monatVon((await naechste).url());
  } while (stand.month !== '1');
  const zurueck = anfrage();
  await page.locator('#prev-month').click();
  expect(monatVon((await zurueck).url())).toMatchObject({ month: '12', year: String(Number(stand.year) - 1) });
});
