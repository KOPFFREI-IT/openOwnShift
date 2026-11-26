// @ts-check
const { test, expect } = require('@playwright/test');
const {
  anmelden, oeffneTab, bestaetigen, eingeben, meldung, apiGet, apiPut, apiOk, getAuthToken, LOGINS, isoWoche, montag,
} = require('./helpers');

/**
 * Einstellungen (Tab "System"): Unterreiter wechseln und je eine Einstellung
 * speichern, Display-Zugang und Kiosk-Token, Feiertage, Bundesland,
 * Kalender-Freigaben und -Abonnements, Sicherheit und Protokoll.
 * Geänderte Werte werden am Ende jedes Tests zurückgesetzt, weil andere Specs
 * parallel gegen denselben Server laufen. Die Kalender-Freigabe nutzt eine Woche
 * in sechs Wochen, die übrigen Specs planen in der aktuellen und der nächsten.
 */

test.describe.configure({ mode: 'serial' });

const UNTERREITER = [
  'rollen', 'schichten', 'feiertage', 'kalender', 'display', 'arbeitszeit',
  'email', 'branding', 'backup', 'sicherheit', 'datenpflege', 'protokoll',
];

async function oeffneEinstellungen(page, unterreiter) {
  await anmelden(page, 'admin');
  await oeffneTab(page, 'email');
  await page.locator(`.settings-subtab[data-subtab="${unterreiter}"]`).click();
  await expect(page.locator(`#settings-subtab-${unterreiter}`)).toBeVisible();
}

test('Unterreiter der Einstellungen zeigen jeweils nur ihren Inhalt', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneTab(page, 'email');

  for (const name of UNTERREITER) {
    const reiter = page.locator(`.settings-subtab[data-subtab="${name}"]`);
    await reiter.click();
    await expect(reiter).toHaveClass(/active/);
    await expect(page.locator(`#settings-subtab-${name}`)).toBeVisible();
    await expect(page.locator('.settings-subtab-content:visible')).toHaveCount(1);
  }
});

test('Rollenbezeichnungen werden gespeichert', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  const vorher = await apiGet(token, '/settings/lead-labels');
  try {
    await oeffneEinstellungen(page, 'rollen');
    await expect(page.locator('#role-singular')).toHaveValue(vorher.singular);

    await page.locator('#role-singular').fill('Teamleitung');
    await page.locator('#role-short').fill('TL');
    await page.locator('#role-plural').fill('Teamleitungen');
    await page.locator('#form-role-config button[type="submit"]').click();
    await expect(page.locator('#role-status')).toContainText('Rollenbezeichnungen erfolgreich gespeichert');

    const nachher = await apiGet(token, '/settings/lead-labels');
    expect(nachher).toMatchObject({ singular: 'Teamleitung', short: 'TL', plural: 'Teamleitungen' });
  } finally {
    await apiPut(token, '/settings/lead-labels', { singular: vorher.singular, short: vorher.short, plural: vorher.plural });
  }
});

test('Benachrichtigungsadressen werden angezeigt und einzeln geändert', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  const vorher = await apiGet(token, '/settings/mail-notifications');
  try {
    await apiPut(token, '/settings/mail-notifications', { notify_leave: 'urlaub@example.org', notify_schedule: 'plan@example.org' });
    await oeffneEinstellungen(page, 'email');
    await expect(page.locator('#notify-email-urlaub')).toHaveValue('urlaub@example.org');
    await expect(page.locator('#notify-email-dienstplan')).toHaveValue('plan@example.org');

    await page.locator('#notify-email-urlaub').fill('antraege@example.org');
    await page.locator('#form-notification-emails button[type="submit"]').click();
    await expect.poll(async () => apiGet(token, '/settings/mail-notifications'))
      .toMatchObject({ notify_leave: 'antraege@example.org', notify_schedule: 'plan@example.org' });
  } finally {
    await apiPut(token, '/settings/mail-notifications', { notify_leave: vorher.notify_leave, notify_schedule: vorher.notify_schedule });
  }
});

test('Adresse für Links in E-Mails wird angezeigt und geändert', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  const vorher = (await apiGet(token, '/settings/general')).app_url;
  try {
    await oeffneEinstellungen(page, 'email');
    await expect(page.locator('#app-url')).toHaveValue(vorher);

    await page.locator('#app-url').fill('https://plan.example.org/team');
    await page.locator('#form-app-url button[type="submit"]').click();
    await expect(page.locator('#app-url-status')).toHaveText('Adresse gespeichert.');
    expect((await apiGet(token, '/settings/general')).app_url).toBe('https://plan.example.org/team');
  } finally {
    await apiPut(token, '/settings/general', { app_url: vorher });
  }
});

test('Schichterkennung speichert und Arbeitszeit lädt die Standardwerte', async ({ page }) => {
  await oeffneEinstellungen(page, 'schichten');
  await page.locator('#form-spezialschicht-config button[type="submit"]').click();
  await expect(page.locator('#spezialschicht-status')).toContainText('Einstellungen erfolgreich gespeichert');

  await page.locator('.settings-subtab[data-subtab="arbeitszeit"]').click();
  await expect(page.locator('#arbzeit-max-woche')).toHaveValue('48');
  await page.locator('#arbzeit-max-woche').fill('50');
  await page.locator('#btn-arbzeit-reset').click();
  await bestaetigen(page);
  await expect(page.locator('#arbeitszeit-status')).toContainText('Standardwerte geladen');
  await expect(page.locator('#arbzeit-max-woche')).toHaveValue('48');
});

test('Arbeitszeit: eine Pause von 0 Minuten bleibt gespeichert', async ({ page }) => {
  // Die Pause ab 9 Stunden, die Planung prüft parallel die ab 6 Stunden
  const token = await getAuthToken(LOGINS.admin);
  try {
    await oeffneEinstellungen(page, 'arbeitszeit');
    await page.locator('#arbzeit-pause-9h').fill('0');
    await page.locator('#form-arbeitszeit-config button[type="submit"]').click();
    await expect(page.locator('#arbeitszeit-status')).toContainText('erfolgreich gespeichert');
    await expect(page.locator('#arbzeit-pause-9h')).toHaveValue('0');

    await page.reload();
    await oeffneTab(page, 'email');
    await page.locator('.settings-subtab[data-subtab="arbeitszeit"]').click();
    await expect(page.locator('#arbzeit-pause-9h')).toHaveValue('0');
  } finally {
    await apiPut(token, '/settings/general', { break_after_9h: '45' });
  }
});

test('Branding-Name wird gespeichert und in der Vorschau gezeigt', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  const vorher = await apiGet(token, '/settings/branding');
  try {
    await oeffneEinstellungen(page, 'branding');
    await expect(page.locator('#branding-app-name')).toHaveValue(vorher.app_name);

    await page.locator('#branding-app-name').fill('Systemtest Dienstplan');
    await expect(page.locator('#preview-app-name')).toHaveText('Systemtest Dienstplan');
    await page.locator('#form-branding-config button[type="submit"]').click();
    await expect(page.locator('#branding-status')).toContainText('Branding-Einstellungen erfolgreich gespeichert');

    const nachher = await apiGet(token, '/settings/branding');
    expect(nachher.app_name).toBe('Systemtest Dienstplan');
  } finally {
    await apiPut(token, '/settings/branding', { app_name: vorher.app_name, primary_color: vorher.primary_color });
  }
});

test('Display-PIN lässt sich nur mit IP-Beschränkung speichern', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  try {
    await oeffneEinstellungen(page, 'display');
    await expect(page.locator('#display-url')).toHaveValue(/\/display\.html$/);
    await expect(page.locator('#display-pin')).toBeDisabled();

    await page.locator('#display-allowed-ips').fill('127.0.0.1');
    await expect(page.locator('#display-pin')).toBeEnabled();
    // Four digits are too few: the field does not accept them
    await page.locator('#display-pin').fill('4711');
    expect(await page.locator('#display-pin').evaluate((feld) => feld.checkValidity())).toBe(false);
    await page.locator('#display-pin').fill('471100');
    await page.locator('#form-display-access button[type="submit"]').click();
    await expect(page.locator('#display-access-status')).toContainText('Zugangs-Einstellungen erfolgreich gespeichert');

    const config = await apiGet(token, '/settings/display');
    expect(config.pin).toBe('471100');
    expect(config.allowed_ips).toBe('127.0.0.1');

    // Ohne IP-Beschränkung wird die PIN geleert und so gespeichert
    await page.locator('#display-allowed-ips').fill('');
    await expect(page.locator('#display-pin')).toHaveValue('');
    await page.locator('#form-display-access button[type="submit"]').click();
    await expect(page.locator('#display-access-status')).toContainText('Zugangs-Einstellungen erfolgreich gespeichert');
    const danach = await apiGet(token, '/settings/display');
    expect(danach.pin || '').toBe('');
  } finally {
    await apiPut(token, '/settings/display', { pin: '', allowed_ips: '' });
  }
});

test('Ungültige IP-Liste: eine Meldung mit dem Grund, nichts gespeichert', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  await oeffneEinstellungen(page, 'display');
  await page.locator('#display-allowed-ips').fill('192.168.1.0/24, 10.0.0.0/');
  await page.locator('#display-pin').fill('471100');
  await page.locator('#form-display-access button[type="submit"]').click();

  await expect(page.locator('#display-access-status')).toContainText('Ungültige IP-Adresse oder ungültiges Netz: 10.0.0.0/');
  await expect(page.locator('#custom-alert.active')).toHaveCount(0);
  expect((await apiGet(token, '/settings/display')).allowed_ips || '').toBe('');
});

test('Kiosk-Token wird erstellt, deaktiviert und wieder aktiviert', async ({ page }) => {
  await oeffneEinstellungen(page, 'display');

  await page.locator('#btn-display-token-add').click();
  await eingeben(page, 'Systemtest TV');
  // The address with the token is shown once, with the token in the fragment
  await expect(page.locator('#custom-alert.active')).toContainText(/\/display\.html#token=[0-9a-f]{64}/);
  await meldung(page, 'Die URL ist nur jetzt sichtbar');

  const zeile = page.locator('#display-tokens-tbody tr', { hasText: 'Systemtest TV' });
  await expect(zeile).toContainText('Aktiv');
  await expect(zeile.getByRole('button', { name: 'URL' })).toHaveCount(0);

  await zeile.getByRole('button', { name: 'Deaktivieren' }).click();
  await bestaetigen(page);
  await expect(zeile).toContainText('Deaktiviert');

  await zeile.getByRole('button', { name: 'Aktivieren' }).click();
  await expect(zeile.getByRole('button', { name: 'Deaktivieren' })).toBeVisible();

});

test('Feiertag anlegen, bearbeiten und löschen', async ({ page }) => {
  const year = new Date().getFullYear();
  // Ein vergangener Tag im laufenden Jahr, damit die Planung anderer Specs unberührt bleibt
  const tag = new Date().getMonth() > 0 ? `${year}-01-03` : `${year}-12-27`;

  await oeffneEinstellungen(page, 'feiertage');
  await expect(page.locator('#filter-feiertage-jahr')).toHaveValue(String(year));

  // Import bietet das Vorjahr bis drei Jahre voraus an, das aktuelle ist gewählt
  await page.locator('#btn-feiertage-import').click();
  await expect(page.locator('#import-jahr')).toHaveValue(String(year));
  await expect(page.locator('#import-jahr option')).toHaveText([year - 1, year, year + 1, year + 2, year + 3].map(String));
  await page.locator('#cancel-import').click();
  await expect(page.locator('#modal-feiertage-import')).not.toHaveClass(/active/);

  await page.locator('#btn-feiertag-add').click();
  await expect(page.locator('#modal-feiertag')).toHaveClass(/active/);
  await page.locator('#feiertag-datum').fill(tag);
  await page.locator('#feiertag-name').fill('Systemtest-Feiertag');
  await page.locator('#form-feiertag button[type="submit"]').click();
  await meldung(page, 'Feiertag erfolgreich erstellt');

  const zeile = page.locator('#feiertage-tbody tr', { hasText: 'Systemtest-Feiertag' });
  await expect(zeile).toHaveCount(1);

  await zeile.getByRole('button', { name: 'Bearbeiten' }).click();
  await expect(page.locator('#modal-feiertag')).toHaveClass(/active/);
  await expect(page.locator('#feiertag-name')).toHaveValue('Systemtest-Feiertag');
  await page.locator('#feiertag-name').fill('Systemtest-Feiertag geändert');
  await page.locator('#form-feiertag button[type="submit"]').click();
  await meldung(page, 'Feiertag erfolgreich aktualisiert');

  const geaendert = page.locator('#feiertage-tbody tr', { hasText: 'Systemtest-Feiertag geändert' });
  await expect(geaendert).toHaveCount(1);

  await geaendert.getByRole('button', { name: 'Löschen' }).click();
  await bestaetigen(page);
  await expect(page.locator('#feiertage-tbody')).not.toContainText('Systemtest-Feiertag');
});

test('Bundesland wird gespeichert', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  const vorher = await apiGet(token, '/settings/shifts');
  try {
    await oeffneEinstellungen(page, 'feiertage');
    await expect(page.locator('#config-bundesland')).toHaveValue(vorher.state || '');

    await page.locator('#config-bundesland').selectOption('BY');
    await meldung(page, 'Bundesland gespeichert');
    expect((await apiGet(token, '/settings/shifts')).state).toBe('BY');

    await page.locator('#config-bundesland').selectOption(vorher.state || '');
    await meldung(page, 'Bundesland gespeichert');
    expect((await apiGet(token, '/settings/shifts')).state || '').toBe(vorher.state || '');
  } finally {
    const aktuell = await apiGet(token, '/settings/shifts');
    await apiPut(token, '/settings/shifts', { ...aktuell, state: vorher.state || null });
  }
});

test('Uhrzeit für halbe Feiertage wird gespeichert', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  try {
    await oeffneEinstellungen(page, 'feiertage');
    const feld = page.locator('#config-halber-feiertag-ab');
    await expect(feld).toHaveValue('12:00');

    await feld.fill('14:00');
    await feld.blur();
    await meldung(page, 'Uhrzeit für halbe Feiertage gespeichert');
    expect((await apiGet(token, '/settings/shifts')).half_holiday_free_from).toBe('14:00');
  } finally {
    await apiPut(token, '/settings/shifts', { half_holiday_free_from: '12:00' });
  }
});

test('Kalender: Einstellungen, Freigabe bearbeiten und Abo sperren', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  const planer = await getAuthToken(LOGINS.planer);
  const woche = isoWoche(montag(6));
  await apiOk('POST', planer, '/week-releases', { year: woche.year, week: woche.week });
  const vorher = await apiGet(token, '/settings/portal');

  try {
    await oeffneEinstellungen(page, 'kalender');

    // Einstellungen speichern
    const kollegen = page.locator('#kalender-kollegen');
    await expect(kollegen).toBeChecked({ checked: vorher.show_colleagues === '1' });
    await kollegen.setChecked(vorher.show_colleagues !== '1');
    await page.locator('#form-kalender-config button[type="submit"]').click();
    await expect(page.locator('#kalender-config-status')).toContainText('Einstellungen erfolgreich gespeichert');
    const gespeichert = await apiGet(token, '/settings/portal');
    expect(gespeichert.show_colleagues).toBe(vorher.show_colleagues === '1' ? '0' : '1');
    // Sichtbarkeit im Portal: Standard bleibt (andere Specs prüfen das Portal parallel)
    await expect(page.locator('#kalender-plan-sichtbarkeit')).toHaveValue('all');
    expect(gespeichert.plan_visibility).toBe('all');

    // Freigegebene Woche in den Bearbeitungsmodus und zurück
    await page.locator('#freigaben-jahr-filter').selectOption(String(woche.year));
    const zeile = page.locator('#freigaben-tbody tr', { has: page.locator('strong', { hasText: new RegExp(`^KW ${woche.week}$`) }) });
    await zeile.getByRole('button', { name: 'Bearbeiten' }).click();
    await expect(page.locator('#custom-info-confirm')).toHaveClass(/active/);
    await page.locator('#custom-info-ok').click();
    await meldung(page, 'jetzt im Bearbeitungsmodus');
    await expect(zeile).toContainText('Bearbeitung');

    await zeile.getByRole('button', { name: 'Freigeben' }).click();
    await meldung(page, 'freigegeben');
    await expect(zeile.getByRole('button', { name: 'Bearbeiten' })).toBeVisible();

    // Kalender-Abo eines Mitarbeiters sperren und wieder freigeben
    const karl = page.locator('#tokens-tbody tr', { hasText: 'Karl Kasse' });
    await karl.getByRole('button', { name: 'Sperren' }).click();
    await meldung(page, 'Kalender-Abo gesperrt');
    await expect(karl).toContainText('Gesperrt');
    await karl.getByRole('button', { name: 'Freigeben' }).click();
    await meldung(page, 'Kalender-Abo freigegeben');
    await expect(karl).toContainText('Kein Abo');
  } finally {
    await apiPut(token, '/settings/portal', vorher);
  }
});

test('Aufbewahrungsfrist der Datenpflege wird gespeichert', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  const vorher = await apiGet(token, '/admin/data-cleanup/retention');
  try {
    await oeffneEinstellungen(page, 'datenpflege');
    await expect(page.locator('#cleanup-stat-db-size')).not.toHaveText('-');
    await expect(page.locator('#cleanup-retention-months')).toHaveValue(String(vorher.retention_months));

    await page.locator('#cleanup-retention-months').selectOption('36');
    await page.locator('#cleanup-save-retention').click();
    await expect(page.getByText('Aufbewahrungsfrist gespeichert')).toBeVisible();
    expect(Number((await apiGet(token, '/admin/data-cleanup/retention')).retention_months)).toBe(36);
  } finally {
    await apiPut(token, '/admin/data-cleanup/retention', { retention_months: Number(vorher.retention_months) });
  }
});

test('Sicherheit zeigt die 2FA-Übersicht und speichert den Session-Timeout', async ({ page }) => {
  await oeffneEinstellungen(page, 'sicherheit');

  await expect(page.locator('[id="2fa-users-container"]')).toContainText('playwright_admin');
  await expect(page.locator('[id="2fa-users-container"]')).toContainText('Benutzern haben 2FA aktiviert');

  await page.locator('#save-session-timeout-btn').click();
  await expect(page.locator('#session-timeout-status')).toHaveText('✓ Gespeichert');

  await expect(page.locator('#sec-password-min-length')).not.toHaveValue('');
  await page.locator('#save-login-security-btn').click();
  await expect(page.locator('#login-security-status')).toHaveText('✓ Gespeichert');
});

test('Protokoll zeigt Einträge und filtert nach Suche', async ({ page }) => {
  await oeffneEinstellungen(page, 'protokoll');

  const tabelle = page.locator('#audit-log-tbody');
  await expect(tabelle).toContainText('playwright_admin');
  await expect(page.locator('#audit-stat-total')).not.toHaveText('-');

  await page.locator('#audit-filter-search').fill('playwright_planer');
  await page.locator('#audit-filter-apply').click();
  await expect(tabelle.locator('tr').first()).toContainText('playwright_planer');
});
