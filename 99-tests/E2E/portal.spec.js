// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, apiOk, apiGet, bestaetigen, date, isoWoche, montag, oeffneTab, plusTage, getAuthToken, LOGINS, PASSWORT } = require('./helpers');

/**
 * Mitarbeiterportal: eigene Schichten, Wochenwechsel, Team-Dienstplan, Profil,
 * Kalender-Abo, Zwei-Faktor-Einrichtung und Ankündigungen.
 * Plant in der aktuellen Woche (Donnerstag), die übrigen Specs nutzen die nächste.
 */

const DONNERSTAG = plusTage(montag(0), 3);
const WOCHE = isoWoche(DONNERSTAG);

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  const planer = await getAuthToken(LOGINS.planer);
  const schichten = await apiGet(planer, `/shifts/${WOCHE.year}/${WOCHE.week}`);
  const frueh = schichten.find((s) => s.weekday === 4 && s.name === 'Frühschicht');
  await apiOk('POST', planer, '/assignments', {
    year: WOCHE.year, week: WOCHE.week, employee_id: 'ma-paula', shift_id: frueh.id, date: date(DONNERSTAG),
  });
  await apiOk('POST', planer, '/week-releases', { year: WOCHE.year, week: WOCHE.week });
  await apiOk('POST', planer, '/messages', {
    kind: 'announcement', title: 'Inventur am Samstag', body: 'Bitte alle Regale beschriften.', show_as_modal: 0,
  });
  // Heute liegt immer in der freigegebenen aktuellen Woche und ist nicht vorbei
  await apiOk('POST', planer, '/messages', {
    kind: 'event', title: 'Teamfrühstück', date: date(new Date()), event_location: 'Pausenraum', ask_response: true,
  });
});

test('Meine Schichten zeigen die freigegebene Schicht mit Stunden', async ({ page }) => {
  await anmelden(page, 'mitarbeiter');

  await expect(page.locator('#week-display-text')).toHaveText(`KW ${WOCHE.week} / ${WOCHE.year}`);
  await expect(page.locator('#tab-shifts')).toContainText('Frühschicht');
  await expect(page.locator('#tab-shifts')).toContainText('06:00');
  await expect(page.locator('#hours-week')).toHaveText('8.0h');
  await expect(page.locator('#shifts-week')).toHaveText('1 Schicht');
  // Jeder Tag nennt Datum und Wochentag (aus /weeks/{year}/{week})
  const donnerstag = page.locator('#tab-shifts .day-section', { hasText: 'Frühschicht' });
  const tt = { day: '2-digit', month: '2-digit' };
  await expect(donnerstag.locator('.day-date')).toHaveText(DONNERSTAG.toLocaleDateString('de-DE', tt));
  await expect(donnerstag.locator('.day-name')).toHaveText('Donnerstag');
});

test('Wochenwechsel zeigt eine nicht freigegebene Woche als gesperrt', async ({ page }) => {
  await anmelden(page, 'mitarbeiter');
  await expect(page.locator('#tab-shifts')).toContainText('Frühschicht');

  await expect(page.locator('#next-shift-date')).not.toHaveText('-');
  const naechsteSchicht = await page.locator('#next-shift-date').textContent();

  await page.locator('#prev-week').click();
  const vorwoche = isoWoche(plusTage(DONNERSTAG, -7));
  await expect(page.locator('#week-display-text')).toHaveText(`KW ${vorwoche.week} / ${vorwoche.year}`);
  await expect(page.locator('#tab-shifts')).toContainText('Woche noch nicht freigegeben');
  // Kacheln: Wochenkachel nennt die angezeigte Woche, die nächste Schicht bleibt
  await expect(page.locator('#week-stats-label')).toHaveText(`KW ${vorwoche.week}/${vorwoche.year}`);
  await expect(page.locator('#next-shift-date')).toHaveText(naechsteSchicht);

  await page.locator('#current-week').click();
  await expect(page.locator('#tab-shifts')).toContainText('Frühschicht');
});

test('Event mit erbetener Rückmeldung: Zusage im Portal, Übersicht in der Kommunikation', async ({ page }) => {
  await anmelden(page, 'mitarbeiter');
  const rueckmeldung = page.locator('#shifts-container .portal-event', { hasText: 'Teamfrühstück' }).locator('.event-rueckmeldung');
  await rueckmeldung.getByRole('button', { name: 'Zusagen' }).click();
  await expect(rueckmeldung.getByRole('button', { name: 'Zusagen' })).toHaveAttribute('aria-pressed', 'true');

  // Bleibt nach dem Neuladen gewählt
  await page.reload();
  await expect(rueckmeldung.getByRole('button', { name: 'Zusagen' })).toHaveAttribute('aria-pressed', 'true');
  await expect(rueckmeldung.getByRole('button', { name: 'Absagen' })).toHaveAttribute('aria-pressed', 'false');

  await anmelden(page, 'planer');
  await oeffneTab(page, 'kommunikation');
  const zeile = page.locator('#nachrichten-list tr', { hasText: 'Teamfrühstück' });
  await zeile.locator('[data-action="event-teilnehmer"]').click();
  await expect(page.locator('#custom-info-message')).toContainText('1 zugesagt');
  await expect(page.locator('#custom-info-details')).toContainText('Zugesagt (1)');
  await expect(page.locator('#custom-info-cancel')).toBeHidden();
  await page.locator('#custom-info-ok').click();
});

test('Team-Dienstplan zeigt die Kollegin in der Schicht', async ({ page }) => {
  await anmelden(page, 'mitarbeiter');
  await page.locator('.nav-tab[data-tab="dienstplan"], [data-tab="dienstplan"]').first().click();

  await expect(page.locator('#dp-week-display-text')).toContainText(`KW ${WOCHE.week}`);
  await expect(page.locator('#tab-dienstplan')).toContainText('Frühschicht');
  await expect(page.locator('#tab-dienstplan')).toContainText('Paula Portal');
});

test('Profil zeigt Stammdaten und ändert die E-Mail-Adresse', async ({ page }) => {
  const token = await anmelden(page, 'mitarbeiter');
  await page.locator('[data-tab="profile"]').first().click();

  await expect(page.locator('#profile-name')).toHaveText('Paula Portal');
  await expect(page.locator('#profile-email')).toHaveText('paula@example.test');
  await expect(page.locator('#profile-areas')).toContainText('Kasse');

  await page.locator('#btn-edit-email').click();
  await page.locator('#profile-email-input').fill('paula.portal@example.test');
  // Die Adresse für "Passwort vergessen" ändert nur, wer das Passwort kennt
  await page.locator('#profile-email-passwort').fill('falsch');
  await page.locator('#btn-save-email').click();
  await expect(page.locator('#profile-email-msg')).toContainText('aktuelle Passwort');
  expect(JSON.stringify(await apiGet(token, '/portal/profile'))).not.toContain('paula.portal@example.test');
  await page.locator('#profile-email-passwort').fill(PASSWORT);
  await page.locator('#btn-save-email').click();
  await expect(page.locator('#profile-email')).toHaveText('paula.portal@example.test');
  const profil = await apiGet(token, '/portal/profile');
  expect(JSON.stringify(profil)).toContain('paula.portal@example.test');

  await page.locator('#btn-edit-email').click();
  await page.locator('#profile-email-input').fill('paula@example.test');
  await page.locator('#profile-email-passwort').fill(PASSWORT);
  await page.locator('#btn-save-email').click();
  await expect(page.locator('#profile-email')).toHaveText('paula@example.test');
});

test('Kalender-Abo: die Adresse erscheint nur beim Erzeugen, danach nur der Hinweis', async ({ page }) => {
  // Own employee: other specs create Paula's subscription address in parallel
  const admin = await getAuthToken(LOGINS.admin);
  await apiOk('POST', admin, '/employees', {
    id: 'ma-kalina', name: 'Kalina Kalender', weekly_hours: 20, area_ids: ['b-kasse'], work_days: [1, 2, 3],
    username: 'kalina.kalender', password: 'Kalender#Abo2026', role: 'employee', must_change_password: 0, send_invitation_email: false,
  });
  await apiOk('PUT', admin, '/admin/calendar-tokens/ma-kalina/toggle-access', { allowed: true });
  const token = await getAuthToken('kalina.kalender', 'Kalender#Abo2026');
  await page.goto('/login.html');
  await page.evaluate((t) => sessionStorage.setItem('auth_token', t), token);
  await page.goto('/employee.html');
  await page.locator('[data-tab="profile"]').first().click();

  const knopf = page.locator('#btn-get-calendar-url');
  await expect(knopf).toHaveText('Kalender-URL erzeugen');
  await expect(page.locator('#calendar-subscription-status')).toBeHidden();
  await knopf.click();
  const adresse = page.locator('#calendar-url-input');
  await expect(adresse).toHaveValue(/\/api\.php\/calendar\/[0-9a-f]{64}\.ics$/);
  const erste = await adresse.inputValue();
  await expect(page.locator('.calendar-dialog')).toContainText('Die URL ist nur jetzt sichtbar');
  await page.locator('.calendar-dialog-close').click();

  await expect(page.locator('#calendar-subscription-status')).toContainText('Ihr Kalender-Abo ist eingerichtet');
  await expect(knopf).toHaveText('Neue Kalender-URL erzeugen');

  // A new address only after confirming; the previous one then stops working
  await knopf.click();
  await bestaetigen(page);
  await expect(adresse).toHaveValue(/\/api\.php\/calendar\/[0-9a-f]{64}\.ics$/);
  expect(await adresse.inputValue()).not.toBe(erste);
  expect((await fetch(erste)).status).toBe(404);
  expect((await fetch(await adresse.inputValue())).status).toBe(200);
});

test('Zwei-Faktor-Einrichtung zeigt Schlüssel und lässt sich abbrechen', async ({ page }) => {
  await anmelden(page, 'mitarbeiter');
  await page.locator('[data-tab="profile"]').first().click();

  await page.locator('#portal-2fa').getByRole('button', { name: '2FA einrichten' }).click();
  await expect(page.locator('#zf-einrichten')).toBeVisible();
  await expect(page.locator('#zf-schluessel')).not.toBeEmpty();
  await page.locator('#zf-einrichten .modal-close').click();
  await expect(page.locator('#zf-einrichten')).toBeHidden();
});

test('Ankündigungen erscheinen im Archiv', async ({ page }) => {
  await anmelden(page, 'mitarbeiter');
  await page.locator('[data-tab="ankuendigungen"]').first().click();

  await expect(page.locator('#ankuendigungen-archiv-list')).toContainText('Inventur am Samstag');
  await expect(page.locator('#ankuendigungen-archiv-list')).toContainText('Bitte alle Regale beschriften.');
});

test('Event in einer noch nicht freigegebenen Woche ist sichtbar und beantwortbar', async ({ page }) => {
  // Woche +3 gibt keine Spec frei
  const tag = plusTage(montag(3), 2);
  const planer = await getAuthToken(LOGINS.planer);
  await apiOk('POST', planer, '/messages', {
    kind: 'event', title: 'Sommerfest', date: date(tag), event_location: 'Hof', ask_response: true,
  });

  await anmelden(page, 'mitarbeiter');
  for (let i = 0; i < 3; i++) await page.locator('#next-week').click();
  const container = page.locator('#shifts-container');
  await expect(container).toContainText('Woche noch nicht freigegeben');
  const rueckmeldung = container.locator('.portal-event', { hasText: 'Sommerfest' }).locator('.event-rueckmeldung');
  await rueckmeldung.getByRole('button', { name: 'Absagen' }).click();
  await expect(rueckmeldung.getByRole('button', { name: 'Absagen' })).toHaveAttribute('aria-pressed', 'true');

  await oeffneTab(page, 'dienstplan');
  for (let i = 0; i < 3; i++) await page.locator('#dp-next-week').click();
  await expect(page.locator('#dienstplan-container .portal-event', { hasText: 'Sommerfest' })).toBeVisible();
});

test('Ein Reiter, der während des Starts gewählt wird, öffnet sich danach', async ({ page }) => {
  // Den Start bremsen, damit der Klick sicher davor liegt
  let startFertig;
  const startGebremst = new Promise((resolve) => { startFertig = resolve; });
  await page.route('**/api.php/auth/me', async (route) => {
    await startGebremst;
    await route.continue();
  });

  await anmelden(page, 'mitarbeiter');
  await page.locator('[data-tab="ankuendigungen"]').first().click();
  startFertig();

  await expect(page.locator('#tab-ankuendigungen')).toBeVisible();
  await expect(page.locator('#ankuendigungen-archiv-list')).toContainText('Inventur am Samstag');
});

test('Wochenauswahl bleibt auf dem Handy im Bild', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await anmelden(page, 'mitarbeiter');
  await page.locator('[data-tab="dienstplan"]').first().evaluate((knopf) => knopf.click());
  await page.locator('#dp-week-display').click();

  const box = await page.locator('#dp-week-dropdown').boundingBox();
  expect(box.x).toBeGreaterThanOrEqual(0);
  expect(box.x + box.width).toBeLessThanOrEqual(390);
});

test('Abmelden führt zur Anmeldung', async ({ page }) => {
  await anmelden(page, 'mitarbeiter');
  await page.locator('#btn-logout').click();
  await expect(page).toHaveURL(/login\.html/);
});

test('Ein Konto ohne Mitarbeiter wird vom Portal zur Planung geleitet', async ({ page }) => {
  await anmelden(page, 'admin');
  await page.goto('/employee.html');
  await expect(page).toHaveURL(/index\.php/);
});
