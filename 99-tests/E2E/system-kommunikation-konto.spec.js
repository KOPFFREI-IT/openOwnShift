// @ts-check
const { test, expect } = require('@playwright/test');
const {
  anmelden, oeffneTab, bestaetigen, meldung, api, apiPost, getAuthToken, LOGINS, totp,
} = require('./helpers');

/**
 * Kommunikation (Ankündigung anlegen, bearbeiten, im Portal sehen, löschen)
 * und "Mein Konto" (Passwort ändern, 2FA-Einrichtung öffnen) mit einem eigenen
 * Benutzer, damit parallel laufende Specs ihre Anmeldungen behalten.
 */

test.describe.configure({ mode: 'serial' });

const TITEL = 'Systemtest Aushang';

test('Ankündigung anlegen und bearbeiten', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneTab(page, 'kommunikation');

  // Abbrechen schließt das Modal ohne zu speichern
  await page.locator('#add-nachricht').click();
  await expect(page.locator('#modal-nachricht')).toBeVisible();
  await page.locator('#modal-nachricht').getByRole('button', { name: 'Abbrechen' }).click();
  await expect(page.locator('#modal-nachricht')).toBeHidden();

  await page.locator('#add-nachricht').click();
  await expect(page.locator('#modal-nachricht-titel')).toHaveText('Neue Nachricht');
  await page.locator('#nachricht-typ').selectOption('day_note');
  await expect(page.locator('#tagesnotiz-fields')).toBeVisible();
  await expect(page.locator('#ankuendigung-fields')).toBeHidden();
  await page.locator('#nachricht-typ').selectOption('announcement');
  await expect(page.locator('#ankuendigung-fields')).toBeVisible();

  await page.locator('#nachricht-titel-input').fill(TITEL);
  await page.locator('#nachricht-inhalt').fill('Neue Spinde im Pausenraum.');
  await page.locator('#nachricht-zeige-modal').uncheck();
  await page.locator('#nachricht-zeige-portal').check();
  await page.locator('#form-nachricht button[type="submit"]').click();
  await meldung(page, 'Nachricht erstellt');
  await expect(page.locator('#modal-nachricht')).toBeHidden();

  const zeile = page.locator('#nachrichten-list tr', { hasText: TITEL });
  await expect(zeile).toHaveCount(1);

  await zeile.getByTitle('Bearbeiten').click();
  await expect(page.locator('#modal-nachricht-titel')).toHaveText('Nachricht bearbeiten');
  await expect(page.locator('#nachricht-titel-input')).toHaveValue(TITEL);
  await page.locator('#nachricht-inhalt').fill('Neue Spinde im Pausenraum, Schlüssel beim Empfang.');
  await page.locator('#form-nachricht button[type="submit"]').click();
  await meldung(page, 'Nachricht aktualisiert');
  await expect(zeile).toContainText('Neue Spinde im Pausenraum, Sch');

  // Filter: Suche ohne Treffer und zurücksetzen
  await page.locator('#filter-nachricht-search').fill('gibt es nicht');
  await expect(page.locator('#nachrichten-list')).toContainText('Keine Nachrichten gefunden');
  await page.locator('#reset-nachricht-filter').click();
  await expect(zeile).toHaveCount(1);
});

test('Ankündigung erscheint im Mitarbeiterportal', async ({ page }) => {
  await anmelden(page, 'mitarbeiter');
  await page.locator('[data-tab="ankuendigungen"]').first().click();
  await expect(page.locator('#ankuendigungen-archiv-list')).toContainText(TITEL);
  await expect(page.locator('#ankuendigungen-archiv-list')).toContainText('Schlüssel beim Empfang');
});

test('Ankündigung löschen', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneTab(page, 'kommunikation');

  const zeile = page.locator('#nachrichten-list tr', { hasText: TITEL });
  await zeile.getByTitle('Löschen').click();
  await bestaetigen(page);
  await meldung(page, 'Nachricht gelöscht');
  await expect(page.locator('#nachrichten-list')).not.toContainText(TITEL);
});

test('Mein Konto: angemeldete Geräte zeigen und ein anderes abmelden', async ({ page }) => {
  const benutzer = 'system_geraete';
  const passwort = 'Geraete!2026x';
  const admin = await getAuthToken(LOGINS.admin);
  await apiPost(admin, '/users', { username: benutzer, password: passwort, role: 'planner', must_change_password: 0 });
  const anderes = await getAuthToken(benutzer, passwort);
  const dieses = await getAuthToken(benutzer, passwort);

  await page.goto('/login.html');
  await page.evaluate((t) => sessionStorage.setItem('auth_token', t), dieses);
  await page.goto('/index.php');
  await page.locator('#user-account-btn').click();

  const liste = page.locator('#mk-sitzungen');
  await expect(liste.locator('li')).toHaveCount(2);
  await expect(liste).toContainText('Dieses Gerät');
  await liste.getByRole('button', { name: 'Abmelden' }).click();
  await expect(liste.locator('li')).toHaveCount(1);

  const antwort = await api('GET', anderes, '/auth/me');
  expect(antwort.status).toBe(401);
});

test('Mein Konto: Passwort ändern und 2FA-Einrichtung öffnen', async ({ page }) => {
  const benutzer = 'system_konto';
  const altesPasswort = 'Anfang!2026x';
  const neuesPasswort = 'Wechsel!2026y';
  const admin = await getAuthToken(LOGINS.admin);
  await apiPost(admin, '/users', { username: benutzer, password: altesPasswort, role: 'planner' });

  const token = await getAuthToken(benutzer, altesPasswort);
  await page.goto('/login.html');
  await page.evaluate((t) => sessionStorage.setItem('auth_token', t), token);
  await page.goto('/index.php');

  await page.locator('#user-account-btn').click();
  const modal = page.locator('#modal-mein-konto');
  await expect(modal).toBeVisible();
  await expect(page.locator('#mein-konto-name')).toHaveText(benutzer);
  await expect(page.locator('#mein-konto-role')).toHaveText('Planer');
  await expect(page.locator('#mk-2fa .zf-status')).toContainText('Nicht aktiviert');
  // Die Mindestlänge kommt aus den Einstellungen
  await expect(modal.locator('[data-passwortregeln]')).toContainText(/Mindestens \d+ Zeichen/);

  // Abweichende Bestätigung wird abgelehnt
  await page.locator('#mk-current-password').fill(altesPasswort);
  await page.locator('#mk-new-password').fill(neuesPasswort);
  await page.locator('#mk-confirm-password').fill('Anders!2026z');
  await page.locator('#form-change-password-modal button[type="submit"]').click();
  await expect(page.locator('#mk-password-status')).toHaveText('Die Passwörter stimmen nicht überein.');

  // Wrong current password: wait for the server's answer, not for the status
  // text (under load it would still show the previous message)
  const passwordChange = () => page.waitForResponse((r) => r.url().includes('/auth/change-password'));
  await page.locator('#mk-current-password').fill('Falsch!2026q');
  await page.locator('#mk-confirm-password').fill(neuesPasswort);
  let antwort = passwordChange();
  await page.locator('#form-change-password-modal button[type="submit"]').click();
  antwort = await antwort;
  expect(antwort.ok()).toBe(false);
  const serverMeldung = (await antwort.json()).error.message;
  await expect(page.locator('#mk-password-status')).toHaveText(serverMeldung);
  await expect(page).toHaveURL(/index\.php/);

  await page.locator('#mk-current-password').fill(altesPasswort);
  antwort = passwordChange();
  await page.locator('#form-change-password-modal button[type="submit"]').click();
  expect((await antwort).ok()).toBe(true);
  await expect(page.locator('#mk-password-status')).toHaveText('Passwort erfolgreich geändert!');
  expect(await getAuthToken(benutzer, neuesPasswort)).toBeTruthy();

  // 2FA-Einrichtung zeigt einen Schlüssel und lässt sich schließen
  await page.locator('#mk-2fa').getByRole('button', { name: '2FA einrichten' }).click();
  await expect(page.locator('#zf-einrichten')).toBeVisible();
  await expect(page.locator('#zf-schluessel')).not.toBeEmpty();
  await page.locator('#zf-einrichten .modal-close').click();
  await expect(page.locator('#zf-einrichten')).toBeHidden();

  await modal.locator('.modal-close').click();
  await expect(modal).toBeHidden();
});

test('Mein Konto: 2FA einrichten, Backup-Codes erneuern und abschalten', async ({ page }) => {
  // Backup-Codes sind mit bcrypt gehasht: Erzeugen und jede Prüfung eines
  // falschen Codes kosten den Server rund eine Sekunde, unter Last mit
  // parallelen Specs auch mehrere. Diese Schritte warten deshalb länger.
  test.setTimeout(60000);
  const BCRYPT = { timeout: 15000 };
  const benutzer = 'system_zweifaktor';
  const passwort = 'Zwei!Faktor2026';
  await apiPost(await getAuthToken(LOGINS.admin), '/users', { username: benutzer, password: passwort, role: 'planner' });
  const token = await getAuthToken(benutzer, passwort);
  await page.goto('/login.html');
  await page.evaluate((t) => sessionStorage.setItem('auth_token', t), token);
  await page.goto('/index.php');
  await page.locator('#user-account-btn').click();
  const inhalt = page.locator('#mk-2fa');

  // Einrichten mit dem Code zum angezeigten Schlüssel
  await inhalt.getByRole('button', { name: '2FA einrichten' }).click();
  await expect(page.locator('#zf-schluessel')).not.toBeEmpty();
  const schluessel = (await page.locator('#zf-schluessel').textContent()).replace(/\s/g, '');
  await page.locator('#zf-einrichten-password').fill(passwort);
  await page.locator('#zf-einrichten-code').fill(totp(schluessel));
  await page.locator('#zf-einrichten-form button[type="submit"]').click();
  await expect(page.locator('#zf-backup-codes')).toBeVisible(BCRYPT);
  const backupCodes = await page.locator('#zf-backup-codes-liste').innerText();
  // Die Codes werden nur einmal gezeigt: weder Escape noch ein Klick daneben schließt
  await page.keyboard.press('Escape');
  await page.locator('#zf-backup-codes').click({ position: { x: 5, y: 5 } });
  await expect(page.locator('#zf-backup-codes')).toBeVisible();
  await page.locator('#zf-backup-codes').getByRole('button', { name: 'Fertig' }).click();
  await expect(page.locator('#zf-backup-codes')).toBeHidden();
  await expect(page.locator('#mk-2fa .zf-status')).toContainText('Aktiviert');

  // Neue Backup-Codes: ohne gültigen Code abgelehnt, mit Code erzeugt
  await inhalt.getByRole('button', { name: 'Neue Backup-Codes generieren' }).click();
  await page.locator('#zf-codes-neu-password').fill(passwort);
  await page.locator('#zf-codes-neu-code').fill('000000');
  await page.locator('#zf-codes-neu-form button[type="submit"]').click();
  await expect(page.locator('#zf-codes-neu-status')).toHaveText('Passwort oder Code ungültig', BCRYPT);
  // The setup code used up its time step: the code of the next step is still accepted
  await page.locator('#zf-codes-neu-code').fill(totp(schluessel, Date.now() + 30000));
  await page.locator('#zf-codes-neu-form button[type="submit"]').click();
  await expect(page.locator('#zf-backup-codes')).toBeVisible(BCRYPT);
  const neueCodes = (await page.locator('#zf-backup-codes-liste').innerText()).match(/[0-9A-F]{4}-[0-9A-F]{4}/g);
  expect(neueCodes).toHaveLength(10);
  expect(backupCodes).not.toContain(neueCodes[0]);
  await page.locator('#zf-backup-codes').getByRole('button', { name: 'Fertig' }).click();

  // Abschalten mit Backup-Code (der App-Code dieses Zeitfensters ist verbraucht)
  await inhalt.getByRole('button', { name: '2FA deaktivieren' }).click();
  await page.locator('#zf-abschalten-password').fill(passwort);
  await page.locator('#zf-abschalten-code').fill(neueCodes[0]);
  await page.locator('#zf-abschalten-form button[type="submit"]').click();
  await meldung(page, '2FA wurde deaktiviert', BCRYPT);
  await expect(page.locator('#mk-2fa .zf-status')).toContainText('Nicht aktiviert', BCRYPT);
});
