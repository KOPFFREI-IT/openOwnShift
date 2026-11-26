// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, apiGet, apiPost, date, isoWoche, karte, meldung, montag, oeffneTag, plusTage } = require('./helpers');

/**
 * Behobene Fehler der Planungsoberfläche. Geplant wird in Woche +5 mit
 * eigenen Schichtnamen.
 */

const MONTAG = montag(5);
const DIENSTAG = plusTage(MONTAG, 1);
const MITTWOCH = plusTage(MONTAG, 2);
const FREITAG = plusTage(MONTAG, 4);

test.describe.configure({ mode: 'serial' });

async function schichtAnlegen(token, tag, weekday, name, von, bis, brauchtLead = 0) {
  const woche = isoWoche(tag);
  await apiPost(token, '/shifts', {
    year: woche.year, week: woche.week, weekday, area_id: 'b-kasse', name,
    start_time: von, end_time: bis, hours: 4, required_staff: 1, needs_lead: brauchtLead, color: '#2563eb',
  });
}

/** Team-Zuweisungen der Schicht `name` an `tag` laut Server */
async function zuweisungen(token, tag, name) {
  const woche = isoWoche(tag);
  const id = String((await shifts(token, tag)).find((s) => s.name === name).id);
  const plan = (await apiGet(token, `/assignments/${woche.year}/${woche.week}`)).assignments;
  return Object.entries(plan)
    .filter(([, eintraege]) => eintraege.some((e) => String(e.shift_id) === id && e.date === date(tag)))
    .map(([ma]) => ma);
}

/** Lehnt neue Team-Zuweisungen mit dem Status `status` ab */
async function zuweisungenAblehnen(page, status) {
  await page.route('**/api.php/assignments', (route) => (route.request().method() === 'POST'
    ? route.fulfill({ status, contentType: 'application/json', body: JSON.stringify({ error: { code: status === 409 ? 'conflict' : 'internal_error', message: 'Testablehnung' } }) })
    : route.continue()));
}

async function shifts(token, tag) {
  const woche = isoWoche(tag);
  return apiGet(token, `/shifts/${woche.year}/${woche.week}`);
}

test('Zuweisung in der Mitarbeiterauswahl erscheint sofort in der Planung', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await schichtAnlegen(token, MONTAG, 1, 'Korrektur Auswahl', '08:00', '12:00');
  await page.reload();
  await oeffneTag(page, MONTAG);

  const schicht = karte(page, MONTAG, 'Korrektur Auswahl');
  await expect(schicht.locator('.cell-besetzung').first()).toHaveText('MA: 0/1');
  await schicht.locator('.btn-icon-edit').click();
  const dialog = page.locator('#modal-mitarbeiter-auswahl');
  await dialog.locator('#mitarbeiter-liste > div', { hasText: 'Paula Portal' }).click();
  await expect(dialog.locator('#mitarbeiter-liste > div', { hasText: 'Paula Portal' })).toContainText('Eingeteilt');
  await dialog.locator('#cancel-ma-auswahl').click();

  await expect(schicht.locator('.cell-besetzung').first()).toHaveText('MA: 1/1');
  await expect(schicht.locator('select.team-select[data-slot="0"]')).toHaveValue('ma-paula');
});

test('Löschen in der Mitarbeiterauswahl trifft die angezeigte Schicht', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await schichtAnlegen(token, FREITAG, 5, 'Korrektur Erste', '08:00', '12:00');
  await schichtAnlegen(token, FREITAG, 5, 'Korrektur Zweite', '13:00', '17:00');
  await page.reload();
  await oeffneTag(page, FREITAG);

  const dialog = page.locator('#modal-mitarbeiter-auswahl');
  await karte(page, FREITAG, 'Korrektur Erste').locator('.btn-icon-edit').click();
  await expect(dialog.locator('#edit-schicht-name')).toHaveValue('Korrektur Erste');
  await dialog.locator('#cancel-ma-auswahl').click();

  await karte(page, FREITAG, 'Korrektur Zweite').locator('.btn-icon-edit').click();
  await expect(dialog.locator('#edit-schicht-name')).toHaveValue('Korrektur Zweite');
  await dialog.locator('#delete-schicht-btn-modal').click();
  await expect(page.locator('#custom-confirm-message')).toContainText('Korrektur Zweite');
  await page.locator('#custom-confirm-ok').click();

  await expect(karte(page, FREITAG, 'Korrektur Zweite')).toHaveCount(0);
  await expect(karte(page, FREITAG, 'Korrektur Erste')).toHaveCount(1);
  const namen = (await shifts(token, FREITAG)).map((s) => s.name);
  expect(namen).toContain('Korrektur Erste');
  expect(namen).not.toContain('Korrektur Zweite');
});

test('Schnellerstellung zeigt nach "Wiederkehrend" beim nächsten Öffnen wieder die Mitarbeiter', async ({ page }) => {
  await anmelden(page, 'planer');
  const dialog = page.locator('#modal-quick-create-shift');

  await page.locator('#smartshifts-wizard').click();
  await dialog.locator('#quick-wiederkehrend').check();
  await expect(dialog.locator('#quick-passende-mitarbeiter-section')).toBeHidden();
  await dialog.locator('#cancel-quick-create').click();

  await page.locator('#smartshifts-wizard').click();
  await expect(dialog.locator('#quick-wiederkehrend')).not.toBeChecked();
  await expect(dialog.locator('#quick-passende-mitarbeiter-section')).toBeVisible();
});

test('Schnelle Wochenwechsel bei langsamem Server landen in der zuletzt gewählten Woche', async ({ page }) => {
  await anmelden(page, 'planer');
  await expect(page.locator('#smartshifts-kw-list .kw-item.active')).toBeVisible();
  await expect(page.locator('#smartshifts-day-list .day-item.active')).toBeVisible();
  await page.route('**/api.php/**', async (route) => {
    await new Promise((weiter) => setTimeout(weiter, 300));
    await route.continue();
  });
  const woche = (n) => {
    const w = isoWoche(montag(n));
    return page.locator(`#smartshifts-kw-list .kw-item[data-week="${w.week}"][data-year="${w.year}"]`);
  };
  // Zweiter Klick, während die erste Woche noch lädt
  await woche(2).click();
  await woche(3).click();
  await expect(woche(3)).toHaveClass(/active/, { timeout: 15000 });
  await expect(woche(2)).not.toHaveClass(/active/);
  await expect(page.locator(`#smartshifts-day-list .day-item[data-date="${date(montag(3))}"]`)).toBeVisible();

  // Tagesklick nach dem Wechsel bleibt bestehen
  const mittwoch = page.locator(`#smartshifts-day-list .day-item[data-date="${date(plusTage(montag(3), 2))}"]`);
  await mittwoch.click();
  await expect(mittwoch).toHaveClass(/active/);
});

test('Abgelehnte Zuweisung im Dropdown: die Zelle zeigt den Stand des Servers', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await schichtAnlegen(token, DIENSTAG, 2, 'Korrektur Ersetzen', '08:00', '12:00');
  const woche = isoWoche(DIENSTAG);
  const id = String((await shifts(token, DIENSTAG)).find((s) => s.name === 'Korrektur Ersetzen').id);
  await apiPost(token, '/assignments', {
    year: woche.year, week: woche.week, employee_id: 'ma-sara', shift_id: id, date: date(DIENSTAG),
  });
  await page.reload();
  await oeffneTag(page, DIENSTAG);
  const auswahl = karte(page, DIENSTAG, 'Korrektur Ersetzen').locator('select.team-select[data-slot="0"]');
  await expect(auswahl).toHaveValue('ma-sara');

  // Ersetzen in einem Schritt: Paula wird abgelehnt, Sara bleibt eingeteilt
  await zuweisungenAblehnen(page, 409);
  await auswahl.selectOption('ma-paula');
  await meldung(page, 'Testablehnung');
  await expect(auswahl).toHaveValue('ma-sara');
  await expect(karte(page, DIENSTAG, 'Korrektur Ersetzen').locator('.cell-besetzung').first()).toHaveText('MA: 1/1');
  expect(await zuweisungen(token, DIENSTAG, 'Korrektur Ersetzen')).toEqual(['ma-sara']);

  // Einen Serverfehler meldet api.js; die Planung meldet ihn kein zweites Mal
  await page.unroute('**/api.php/assignments');
  await zuweisungenAblehnen(page, 500);
  await auswahl.selectOption('ma-paula');
  await meldung(page, 'Testablehnung');
  await expect(auswahl).toHaveValue('ma-sara');
  await expect(page.locator('#custom-alert')).not.toHaveClass(/active/);
});

test('Mitarbeiterauswahl meldet eine vom Server abgelehnte Zuweisung', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await schichtAnlegen(token, MITTWOCH, 3, 'Korrektur Ablehnung', '08:00', '12:00');
  await page.reload();
  await oeffneTag(page, MITTWOCH);
  await zuweisungenAblehnen(page, 409);

  await karte(page, MITTWOCH, 'Korrektur Ablehnung').locator('.btn-icon-edit').click();
  const dialog = page.locator('#modal-mitarbeiter-auswahl');
  await dialog.locator('#mitarbeiter-liste > div', { hasText: 'Paula Portal' }).click();
  await meldung(page, 'Testablehnung');
  await expect(dialog.locator('#mitarbeiter-liste > div', { hasText: 'Paula Portal' })).not.toContainText('Eingeteilt');
  expect(await zuweisungen(token, MITTWOCH, 'Korrektur Ablehnung')).toEqual([]);
});

test('Mitarbeiterauswahl: eine eben gewählte Schichtleitung lässt sich wieder entfernen', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await schichtAnlegen(token, MITTWOCH, 3, 'Korrektur Leitung', '13:00', '17:00', 1);
  await page.reload();
  await oeffneTag(page, MITTWOCH);
  const woche = isoWoche(MITTWOCH);
  const id = String((await shifts(token, MITTWOCH)).find((s) => s.name === 'Korrektur Leitung').id);
  const leitung = async () => ((await apiGet(token, `/assignments/leads/${woche.year}/${woche.week}`)).leads)
    .filter((a) => String(a.shift_id) === id).map((a) => a.employee_id);

  await karte(page, MITTWOCH, 'Korrektur Leitung').locator('.btn-icon-edit').click();
  const auswahl = page.locator('#modal-mitarbeiter-auswahl #lead-dropdown-select');
  await auswahl.selectOption('ma-karl');
  await expect.poll(leitung).toEqual(['ma-karl']);
  await expect(auswahl.locator('option[value=""]')).toContainText('entfernen');

  await auswahl.selectOption('');
  await expect.poll(leitung).toEqual([]);
  await expect(auswahl).toHaveValue('');
});

test('Schnellerstellung weist ohne "Braucht Lead" keine zuvor gewählte Schichtleitung zu', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const donnerstag = plusTage(MONTAG, 3);
  await oeffneTag(page, donnerstag);

  await page.locator('#smartshifts-wizard').click();
  const dialog = page.locator('#modal-quick-create-shift');
  await dialog.locator('#quick-bereich').selectOption('b-kasse');
  await dialog.locator('#quick-name').fill('Korrektur Ohne Leitung');
  await dialog.locator('#quick-von').fill('08:00');
  await dialog.locator('#quick-bis').fill('12:00');
  await dialog.locator('#quick-wochentage-container label:has(input[value="4"])').click();
  await dialog.locator('#quick-needs-lead').check();
  await dialog.locator('#quick-lead-dropdown').selectOption('ma-karl');
  await dialog.locator('#quick-needs-lead').uncheck();
  await dialog.locator('button[type="submit"]').click();
  await expect(page.locator('#custom-alert-message')).toHaveText('1 Schicht erstellt!');
  await page.locator('#custom-alert-ok').click();

  const woche = isoWoche(donnerstag);
  const id = String((await shifts(token, donnerstag)).find((s) => s.name === 'Korrektur Ohne Leitung').id);
  const leitung = ((await apiGet(token, `/assignments/leads/${woche.year}/${woche.week}`)).leads).filter((a) => String(a.shift_id) === id);
  expect(leitung).toEqual([]);
});

test('Wiederkehrende Schichten: die Vorschau zählt ausgeschlossene Feiertage nicht mit', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  // Die Woche mit Neujahr des nächsten Jahres, alle Wochentage
  const neujahr = new Date(new Date().getFullYear() + 1, 0, 1);
  const woche = isoWoche(neujahr);
  const wochenMontag = plusTage(neujahr, -((neujahr.getDay() + 6) % 7));
  const feiertage = (await apiGet(token, `/public-holidays/range?from=${date(wochenMontag)}&to=${date(plusTage(wochenMontag, 6))}`)).by_date;
  const ohneFeiertage = 7 - Object.keys(feiertage).length;
  expect(ohneFeiertage).toBeLessThan(7);

  await page.locator('#smartshifts-wizard').click();
  const dialog = page.locator('#modal-quick-create-shift');
  await dialog.locator('#quick-wiederkehrend').check();
  await dialog.locator('#quick-wochentag-alle').click();
  await dialog.locator('#quick-von-kw').fill(String(woche.week));
  await dialog.locator('#quick-von-jahr').fill(String(woche.year));
  await dialog.locator('#quick-bis-kw').fill(String(woche.week));
  await dialog.locator('#quick-bis-jahr').fill(String(woche.year));
  await dialog.locator('#quick-bis-jahr').blur();
  const vorschau = dialog.locator('#quick-vorschau-text');
  await expect(vorschau).toContainText(`${ohneFeiertage} Schichten werden erstellt (ohne Feiertage)`);

  await dialog.locator('#quick-feiertage-ausschliessen').uncheck();
  await expect(vorschau).toContainText('7 Schichten werden erstellt');
  await dialog.locator('#cancel-quick-create').click();
});

test('Wiederkehrende Schichten: halbe Feiertage fallen in der Vorschau nur für Schichten ab der eingestellten Uhrzeit weg', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  // Die Woche mit Heiligabend des nächsten Jahres (halber Feiertag, Vorgabe frei ab 12:00)
  const heiligabend = new Date(new Date().getFullYear() + 1, 11, 24);
  const woche = isoWoche(heiligabend);
  const wochenMontag = plusTage(heiligabend, -((heiligabend.getDay() + 6) % 7));
  const feiertage = Object.values((await apiGet(token, `/public-holidays/range?from=${date(wochenMontag)}&to=${date(plusTage(wochenMontag, 6))}`)).by_date);
  const ganze = feiertage.filter((f) => !f.half_day).length;
  const halbe = feiertage.filter((f) => f.half_day).length;
  expect(halbe).toBeGreaterThan(0);

  await page.locator('#smartshifts-wizard').click();
  const dialog = page.locator('#modal-quick-create-shift');
  await dialog.locator('#quick-wiederkehrend').check();
  await dialog.locator('#quick-wochentag-alle').click();
  await dialog.locator('#quick-von-kw').fill(String(woche.week));
  await dialog.locator('#quick-von-jahr').fill(String(woche.year));
  await dialog.locator('#quick-bis-kw').fill(String(woche.week));
  await dialog.locator('#quick-bis-jahr').fill(String(woche.year));
  const vorschau = dialog.locator('#quick-vorschau-text');

  await dialog.locator('#quick-von').fill('08:00');
  await dialog.locator('#quick-von').blur();
  await expect(vorschau).toContainText(`${7 - ganze} Schichten werden erstellt (ohne Feiertage)`);

  await dialog.locator('#quick-von').fill('15:00');
  await dialog.locator('#quick-von').blur();
  await expect(vorschau).toContainText(`${7 - ganze - halbe} Schichten werden erstellt (ohne Feiertage)`);
  await dialog.locator('#cancel-quick-create').click();
});
