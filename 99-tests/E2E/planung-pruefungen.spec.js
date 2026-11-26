// @ts-check
const { test, expect } = require('@playwright/test');
const {
  LOGINS, anmelden, apiGet, apiPost, apiPut, bestaetigen, date, getAuthToken, isoWoche, karte, meldung, montag, oeffneTab, oeffneTag, plusTage,
} = require('./helpers');

/**
 * Planung: Zuweisungen ersetzen, Pools, Prüfungen beim Ändern von Schichten
 * und Regeln. Geplant wird ab Woche +21 mit eigenen Bereichen und Schichtnamen.
 */

const MONTAG = montag(21);
const DIENSTAG = plusTage(MONTAG, 1);

test.describe.configure({ mode: 'serial' });

async function schichtAnlegen(token, tag, weekday, name, werte = {}) {
  const woche = isoWoche(tag);
  const { id } = await apiPost(token, '/shifts', {
    year: woche.year, week: woche.week, weekday, area_id: 'b-kasse', name,
    start_time: '08:00', end_time: '12:00', required_staff: 1, needs_lead: 0, ...werte,
  });
  return String(id);
}

/** Team-Zuweisungen der Schicht an `tag` laut Server */
async function eingeplant(token, tag, schichtId) {
  const woche = isoWoche(tag);
  const plan = (await apiGet(token, `/assignments/${woche.year}/${woche.week}`)).assignments;
  return Object.entries(plan)
    .filter(([, eintraege]) => eintraege.some((e) => String(e.shift_id) === schichtId && e.date === date(tag)))
    .map(([ma]) => ma);
}

test('Slot ersetzen: lehnt der Server die neue Person ab, bleibt die bisherige Ausnahme-Zuweisung', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const id = await schichtAnlegen(token, DIENSTAG, 2, 'Prüfung Ersetzen');
  const woche = isoWoche(DIENSTAG);
  // Tim arbeitet laut Vertrag nicht dienstags: nur als Ausnahme eingeplant
  await apiPost(token, '/assignments', {
    year: woche.year, week: woche.week, employee_id: 'ma-tim', shift_id: id, date: date(DIENSTAG), exception: true,
  });
  await page.reload();
  await oeffneTag(page, DIENSTAG);
  const auswahl = karte(page, DIENSTAG, 'Prüfung Ersetzen').locator('select.team-select[data-slot="0"]');
  await expect(auswahl).toHaveValue('ma-tim');

  // Sara wird nach dem Laden krank gemeldet: nur der Server weiß es
  await apiPost(token, '/absences', {
    employee_id: 'ma-sara', type_id: 'sick', start_date: date(DIENSTAG), end_date: date(DIENSTAG),
  });
  await auswahl.selectOption('ma-sara');
  await expect(page.locator('#custom-alert.active #custom-alert-message')).toHaveText(/^Zuweisung nicht möglich: Abwesend/);
  await meldung(page, 'Zuweisung nicht möglich');

  await expect(auswahl).toHaveValue('ma-tim');
  expect(await eingeplant(token, DIENSTAG, id)).toEqual(['ma-tim']);
});

test('Absence conflict names the period in German date format', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const thursday = plusTage(MONTAG, 3);
  const friday = plusTage(MONTAG, 4);
  await schichtAnlegen(token, thursday, 4, 'Prüfung Abwesend');
  await apiPost(token, '/absences', {
    employee_id: 'ma-sara', type_id: 'sick', start_date: date(thursday), end_date: date(friday),
  });
  await page.reload();
  await oeffneTag(page, thursday);

  const german = (day) => date(day).split('-').reverse().join('.');
  const option = karte(page, thursday, 'Prüfung Abwesend').locator('select.team-select[data-slot="0"] option[value="ma-sara"]');
  await expect(option).toContainText(`${german(thursday)} - ${german(friday)}`);
});

test('Pool speichern behält Mitglieder, die gerade nicht infrage kommen', async ({ page }) => {
  const token = await getAuthToken(LOGINS.admin);
  await apiPost(token, '/areas', { id: 'b-pruef-pool', name: 'Prüfpool', color: '#9333ea' });
  for (const [id, name] of [['ma-pruef-pia', 'Pia Prüfpool'], ['ma-pruef-pit', 'Pit Prüfpool']]) {
    await apiPost(token, '/employees', {
      id, name, weekly_hours: 30, area_ids: ['b-pruef-pool'], skip_user_creation: true,
      work_days: [1, 2, 3, 4, 5, 6, 7],
    });
  }
  await apiPost(token, '/areas/b-pruef-pool/pools/weekend', { employee_ids: ['ma-pruef-pia'] });
  // Befristet am Wochenende nicht verfügbar: Pia kommt derzeit nicht infrage
  await apiPost(token, '/availability-rules', {
    employee_id: 'ma-pruef-pia', kind: 'weekday', weekdays: [6, 7], only_available: 0, strictness: 'hard',
    valid_from: date(new Date()), valid_until: date(plusTage(new Date(), 30)),
  });

  await anmelden(page, 'admin');
  await oeffneTab(page, 'bereiche');
  await page.locator('#bereiche-list tr', { hasText: 'Prüfpool' }).locator('button[title="Bearbeiten"]').click();
  const dialog = page.locator('#modal-bereich');
  await dialog.locator('[data-bereich-tab="wochenend-pool"]').click();
  const pia = dialog.locator('#we-pool-list .mitarbeiter-checkbox-item', { hasText: 'Pia Prüfpool' });
  await expect(pia.locator('input')).toBeChecked();
  await expect(pia).toContainText('derzeit nicht infrage');
  await dialog.locator('#we-pool-list input[data-employee-id="ma-pruef-pit"]').check();
  await expect(dialog.locator('#we-pool-count')).toHaveText('2 Mitarbeiter im Wochenend-Pool');
  await dialog.locator('button[type="submit"]').click();
  await expect(dialog).not.toHaveClass(/active/);

  const pool = await apiGet(token, '/areas/b-pruef-pool/pools/weekend');
  expect(pool.map((m) => m.employee_id).sort()).toEqual(['ma-pruef-pia', 'ma-pruef-pit']);
});

test('Verfügbarkeitsregeln: das Frontend wertet wie das Backend aus (auch über Mitternacht)', async ({ page }) => {
  await anmelden(page, 'planer');
  const gruppen = require('../Support/verfuegbarkeitsregeln-faelle.json');
  const abweichungen = await page.evaluate(async (gruppen) => {
    // Module der laufenden App (ein Pfad als Wert, nicht als Abhängigkeit der Spec)
    const laden = (pfad) => import(pfad);
    const { data } = await laden('/js/core/data.js');
    const { checkAvailabilityViolationsSync } = await laden('/js/services/verfuegbarkeitsregeln.js');
    const ergebnis = [];
    for (const gruppe of gruppen) {
      data.availabilityRules = {
        test: [{ active: 1, strictness: 'hard', only_available: 0, start_time: null, end_time: null, valid_from: null, valid_until: null, ...gruppe.regel }],
      };
      for (const [tag, von, bis, erwartet, text] of gruppe.faelle) {
        const anzahl = checkAvailabilityViolationsSync('test', tag, von, bis).hard.length;
        if (anzahl !== erwartet) ergebnis.push(`${gruppe.name}: ${text} (${anzahl} statt ${erwartet})`);
      }
    }
    return ergebnis;
  }, gruppen);
  expect(abweichungen).toEqual([]);
});

test('Nachtschicht-Erkennung: eine leere Grenze macht nicht jede Schicht zur Nachtschicht', async ({ page }) => {
  await anmelden(page, 'planer');
  const ergebnis = await page.evaluate(async () => {
    const laden = (pfad) => import(pfad);
    const { data } = await laden('/js/core/data.js');
    const { isNightShiftClient } = await laden('/js/modules/config/config.js');
    data.specialShiftConfig = { special_shifts_enabled: '1', night_starts_after: '', night_ends_before: '06:00' };
    return [isNightShiftClient('08:00', '16:00'), isNightShiftClient('22:00', '06:00')];
  });
  expect(ergebnis).toEqual([false, true]);
});

// ---- Planungsoberfläche ----

const W22 = montag(22);
const W23 = montag(23);
const W24 = montag(24);

/** Text der App-Meldung (Hinweis), danach geschlossen */
async function hinweisText(page) {
  const text = await page.locator('#custom-alert.active #custom-alert-message').textContent();
  await page.locator('#custom-alert-ok').click();
  return text;
}

test('Freigabeknopf zeigt nach einer Änderung an der freigegebenen Woche "Erneut freigeben"', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const tag = plusTage(W22, 1);
  const woche = isoWoche(tag);
  await schichtAnlegen(token, tag, 2, 'Prüfung Freigabe');
  await apiPost(token, '/week-releases', { year: woche.year, week: woche.week, send_email: false });
  await page.reload();
  await oeffneTag(page, tag);
  // Parallel laufende Specs legen eigene Bereiche an: dann ist die Woche nur teilweise freigegeben
  await expect(page.locator('#kw-release-text')).toHaveText(/^(Freigegeben|Teilweise freigegeben)/);

  await karte(page, tag, 'Prüfung Freigabe').locator('select.team-select[data-slot="0"]').selectOption('ma-paula');
  await expect(page.locator('#kw-release-text')).toHaveText('Erneut freigeben');
});

test('Letzte Woche kopieren fragt bei einer gefüllten Woche nach', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const tag = plusTage(W23, 1);
  await schichtAnlegen(token, tag, 2, 'Prüfung Kopie Ziel');
  await page.reload();
  await oeffneTag(page, tag);
  const vorher = (await apiGet(token, `/shifts/${isoWoche(tag).year}/${isoWoche(tag).week}`)).length;

  await page.locator('#vorlagen-dropdown-btn').click();
  await page.locator('#vorlagen-copy-last').click();
  const dialog = page.locator('.dialog-overlay');
  await expect(dialog).toContainText('enthält bereits 1 Schichten');
  await dialog.getByRole('button', { name: 'Abbrechen' }).click();

  expect((await apiGet(token, `/shifts/${isoWoche(tag).year}/${isoWoche(tag).week}`)).length).toBe(vorher);
});

test('Letzte Woche kopieren übernimmt die Schichten der Vorwoche', async ({ page }) => {
  // Eigene, sonst leere Wochen: Vorwoche mit einer Schicht, Zielwoche leer
  const token = await anmelden(page, 'planer');
  const quelle = plusTage(montag(40), 2);
  const ziel = plusTage(quelle, 7);
  await schichtAnlegen(token, quelle, 3, 'Prüfung Kopie Quelle');
  await page.reload();
  await oeffneTag(page, ziel);

  await page.locator('#vorlagen-dropdown-btn').click();
  await page.locator('#vorlagen-copy-last').click();
  await bestaetigen(page);
  await meldung(page, '1 Schichten erfolgreich kopiert');

  const kopiert = await apiGet(token, `/shifts/${isoWoche(ziel).year}/${isoWoche(ziel).week}`);
  expect(kopiert.map((s) => [s.name, s.weekday])).toEqual([['Prüfung Kopie Quelle', 3]]);
});

test('Inaktive Schichtleitungen erscheinen auch mit "Inaktive anzeigen" nicht und zählen als Konflikt', async ({ page }) => {
  const admin = await getAuthToken(LOGINS.admin);
  await apiPost(admin, '/employees', {
    id: 'ma-pruef-ina', name: 'Ina Inaktiv', weekly_hours: 20, area_ids: [], can_lead: 1, skip_user_creation: true,
    work_days: [1, 2, 3, 4, 5],
  });
  const tag = plusTage(W22, 2);
  const woche = isoWoche(tag);
  const id = await schichtAnlegen(admin, tag, 3, 'Prüfung Inaktiv', { needs_lead: 1 });
  await apiPost(admin, '/assignments/lead', { year: woche.year, week: woche.week, shift_id: id, date: date(tag), employee_id: 'ma-pruef-ina' });
  await apiPut(admin, '/employees/ma-pruef-ina', {
    name: 'Ina Inaktiv', weekly_hours: 20, area_ids: [], can_lead: 1, active: 0, work_days: [1, 2, 3, 4, 5],
  });

  await anmelden(page, 'admin');
  await oeffneTab(page, 'mitarbeiter');
  await page.locator('#show-inactive-toggle').check();
  await oeffneTab(page, 'smartshifts');
  await oeffneTag(page, tag);

  const zelle = karte(page, tag, 'Prüfung Inaktiv');
  await expect(zelle).toHaveAttribute('data-hat-konflikt', 'true');
  await expect(zelle.locator('select.lead-select option[value="ma-pruef-ina"]')).toHaveText(/deaktiviert/);
  await expect(zelle.locator('select.lead-select option[value="ma-pruef-ina"]')).toHaveCount(1);
});

test('Generierte Schichten zeigen keinen Punkt für eine eigene Farbe', async ({ page }) => {
  const admin = await anmelden(page, 'admin');
  const tag = plusTage(W24, 3);
  const woche = isoWoche(tag);
  await apiPost(admin, '/shift-templates', {
    name: 'Prüfung Generiert', area_id: 'b-kasse', recurrence: 'weekly', weekdays: '4',
    start_time: '07:00', end_time: '11:00', valid_from: date(W24),
    generate: true, generate_from_week: woche.week, generate_from_year: woche.year, generate_to_week: woche.week, generate_to_year: woche.year,
  });
  await page.reload();
  await oeffneTag(page, tag);
  await expect(karte(page, tag, 'Prüfung Generiert')).toHaveCount(1);
  await expect(karte(page, tag, 'Prüfung Generiert').locator('.schicht-farbpunkt')).toHaveCount(0);
});

test('Plätze behalten beim Zuweisen ihre Reihenfolge', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const tag = plusTage(W22, 3);
  const woche = isoWoche(tag);
  // Paula ist in der Woche schon früher eingeteilt (steht im Dienstplan vor Sara)
  const frueher = await schichtAnlegen(token, tag, 4, 'Prüfung Plätze Früh', { start_time: '05:00', end_time: '07:00' });
  await apiPost(token, '/assignments', { year: woche.year, week: woche.week, employee_id: 'ma-paula', shift_id: frueher, date: date(tag) });
  await schichtAnlegen(token, tag, 4, 'Prüfung Plätze', { required_staff: 2 });
  await page.reload();
  await oeffneTag(page, tag);
  const platz = (n) => karte(page, tag, 'Prüfung Plätze').locator(`select.team-select[data-slot="${n}"]`);

  await platz(0).selectOption('ma-sara');
  await expect(platz(0)).toHaveValue('ma-sara');
  await platz(1).selectOption('ma-paula');
  await expect(platz(1)).toHaveValue('ma-paula');
  await expect(platz(0)).toHaveValue('ma-sara');
  await page.reload();
  await oeffneTag(page, tag);
  await expect(platz(0)).toHaveValue('ma-sara');
  await expect(platz(1)).toHaveValue('ma-paula');
});

test('Die Seite bleibt beim Neuzeichnen der Planung an ihrer Scrollposition', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const tag = plusTage(W22, 4);
  for (let i = 1; i <= 8; i++) {
    await schichtAnlegen(token, tag, 5, `Prüfung Scroll ${i}`, { start_time: `${String(i + 5).padStart(2, '0')}:00`, end_time: `${String(i + 6).padStart(2, '0')}:00` });
  }
  // Wochenansicht untereinander
  await page.evaluate((t) => {
    localStorage.setItem('smartshifts_state', JSON.stringify({ currentDate: t, weekLayout: 'vertical' }));
  }, date(tag));
  await page.setViewportSize({ width: 900, height: 400 });
  await page.reload();
  await oeffneTag(page, tag);
  await page.locator('label.view-toggle-switch').click();
  await expect(page.locator('#smartshifts-weekly-mode')).toBeChecked();
  const zelle = karte(page, tag, 'Prüfung Scroll 8');
  await expect(zelle).toHaveCount(1);
  await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
  await page.waitForTimeout(500);
  const vorher = await page.evaluate(() => window.scrollY);
  expect(vorher).toBeGreaterThan(300);

  // Eine Zeitvariante zeichnet die Planung neu (Klick ohne Scrollen zur Zelle)
  await zelle.locator('[data-action="variante-schicht"]').evaluate((knopf) => knopf.click());
  await page.locator('#modal-variante-picker .variante-preset-btn').first().click();
  await expect(page.locator(`.shift-group[data-date="${date(tag)}"]`)).toHaveCount(1);
  await page.waitForTimeout(600);
  expect(Math.abs(await page.evaluate(() => window.scrollY) - vorher)).toBeLessThan(150);
});

test('Auf dem Handy sind Freigabe und Export in der Kopfzeile erreichbar', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await anmelden(page, 'planer');
  for (const id of ['#kw-release-btn', '#export-dropdown-btn']) {
    const knopf = page.locator(id);
    await expect(knopf).toBeVisible();
    const box = await knopf.boundingBox();
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(390);
  }
});

test('Schicht ändern: eine Doppelbelegung meldet der Dialog, die Zeiten bleiben', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const tag = plusTage(W23, 2);
  const woche = isoWoche(tag);
  const frueh = await schichtAnlegen(token, tag, 3, 'Prüfung Ändern Früh', { start_time: '06:00', end_time: '10:00' });
  const spaet = await schichtAnlegen(token, tag, 3, 'Prüfung Ändern Spät', { start_time: '12:00', end_time: '16:00' });
  for (const id of [frueh, spaet]) {
    await apiPost(token, '/assignments', { year: woche.year, week: woche.week, employee_id: 'ma-sara', shift_id: id, date: date(tag) });
  }
  await page.reload();
  await oeffneTag(page, tag);

  await karte(page, tag, 'Prüfung Ändern Früh').locator('.btn-icon-edit').click();
  const dialog = page.locator('#modal-mitarbeiter-auswahl');
  await dialog.locator('#edit-schicht-bis').fill('14:00');
  await dialog.locator('#save-schicht-details').click();
  await expect(page.locator('#custom-error.active')).toContainText('Zeitkonflikt');
  await page.locator('#custom-error-ok').click();

  const schichten = await apiGet(token, `/shifts/${woche.year}/${woche.week}`);
  expect(schichten.find((s) => String(s.id) === frueh).end_time).toBe('10:00');
});

test('Gruppen-Dialog: Escape schließt zuerst nur die Rückfrage', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const tag = plusTage(W23, 3);
  const id = await schichtAnlegen(token, tag, 4, 'Prüfung Gruppe');
  await apiPost(token, '/shifts/variant', { parent_shift_id: id, start_time: '13:00', end_time: '17:00' });
  await page.reload();
  await oeffneTag(page, tag);

  await page.locator(`.shift-group[data-date="${date(tag)}"]`).locator('[data-action="gruppe-bearbeiten"]').click();
  const gruppe = page.locator('#modal-group-edit');
  await expect(gruppe).toBeVisible();
  await gruppe.locator('.btn-remove-variant').first().click();
  await expect(page.locator('#custom-confirm')).toHaveClass(/active/);

  await page.keyboard.press('Escape');
  await expect(page.locator('#custom-confirm')).not.toHaveClass(/active/);
  await expect(gruppe).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(gruppe).toBeHidden();
});

test('Schnellerstellung: scheitert ein Tag, bleiben die angelegten sichtbar und werden nicht doppelt angelegt', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const tag = plusTage(W24, 0);
  const woche = isoWoche(tag);
  await oeffneTag(page, tag);
  let anfragen = 0;
  await page.route('**/api.php/shifts', (route) => {
    anfragen++;
    return anfragen === 2
      ? route.fulfill({ status: 409, contentType: 'application/json', body: JSON.stringify({ error: { code: 'conflict', message: 'Testablehnung' } }) })
      : route.continue();
  });

  await page.locator('#smartshifts-wizard').click();
  const dialog = page.locator('#modal-quick-create-shift');
  await dialog.locator('#quick-bereich').selectOption('b-kasse');
  await dialog.locator('#quick-name').fill('Prüfung Teilfehler');
  await dialog.locator('#quick-von').fill('08:00');
  await dialog.locator('#quick-bis').fill('12:00');
  for (const weekday of [1, 2]) {
    await dialog.locator(`#quick-wochentage-container label:has(input[value="${weekday}"])`).click();
  }
  await dialog.locator('button[type="submit"]').click();
  expect(await hinweisText(page)).toContain('1 von 2 Schichten angelegt');
  await expect(karte(page, tag, 'Prüfung Teilfehler')).toHaveCount(1);
  await expect(dialog.locator('input.quick-wochentag[value="1"]')).not.toBeChecked();

  await dialog.locator('button[type="submit"]').click();
  expect(await hinweisText(page)).toContain('1 Schicht erstellt');
  const namen = (await apiGet(token, `/shifts/${woche.year}/${woche.week}`)).filter((s) => s.name === 'Prüfung Teilfehler');
  expect(namen.map((s) => s.weekday).sort()).toEqual([1, 2]);
});

test('Verfügbarkeitsregel im Dialog löschen gibt die Planung sofort frei', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const tag = plusTage(W24, 2);
  await schichtAnlegen(token, tag, 3, 'Prüfung Regel');
  await apiPost(token, '/availability-rules', {
    employee_id: 'ma-sara', kind: 'weekday', weekdays: [3], only_available: 0, strictness: 'hard', description: 'Prüfung Mittwoch',
  });
  await page.reload();
  await oeffneTag(page, tag);
  const sara = karte(page, tag, 'Prüfung Regel').locator('select.team-select[data-slot="0"] option[value="ma-sara"]');
  await expect(sara).toHaveText(/VERFÜGBARKEIT/);

  await oeffneTab(page, 'regeln');
  const zeile = page.locator('#regeln-list tr', { hasText: 'Prüfung Mittwoch' });
  await zeile.locator('button[title="Bearbeiten"]').click();
  const karteRegel = page.locator('#verfuegbarkeit-list > div', { hasText: 'Prüfung Mittwoch' });
  await karteRegel.locator('button[title="Löschen"]').click();
  await page.locator('#custom-confirm-ok').click();
  await expect(karteRegel).toHaveCount(0);
  await page.locator('#close-verfuegbarkeit-modal').click();

  await oeffneTab(page, 'smartshifts');
  await oeffneTag(page, tag);
  await expect(sara).not.toHaveText(/VERFÜGBARKEIT/);
});

test('Regeln: der Mitarbeiterfilter bleibt nach einem Reiterwechsel sichtbar', async ({ page }) => {
  await anmelden(page, 'planer');
  await oeffneTab(page, 'regeln');
  await page.locator('#filter-regel-mitarbeiter').selectOption('ma-tim');
  await oeffneTab(page, 'smartshifts');
  await oeffneTab(page, 'regeln');
  await expect(page.locator('#filter-regel-mitarbeiter')).toHaveValue('ma-tim');
});

test('Bereichsfilter: Zurücksetzen hakt alle Bereiche wieder an', async ({ page }) => {
  await anmelden(page, 'planer');
  await page.locator('#smartshifts-bereich-filter-button').click();
  await page.locator('.bereich-filter-option[data-area-id="b-kasse"] .btn-isolate-bereich').click({ force: true });
  await expect(page.locator('#smartshifts-bereich-filter-label')).toHaveText('Kasse');
  await page.locator('#bereich-filter-clear-all').click();
  await expect(page.locator('#smartshifts-bereich-filter-label')).toHaveText('Alle Bereiche');
  for (const option of await page.locator('.bereich-filter-option').all()) {
    await expect(option.locator('input')).toBeChecked();
    await expect(option.locator('.bereich-filter-farbe')).toHaveText('✓');
  }
});

test('Notizen: Wochennotiz an Tagen ohne Schichten, kurze Farbcodes bei Tagesnotizen', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const sonntag = plusTage(W24, 6);
  const samstag = plusTage(W24, 5);
  const woche = isoWoche(sonntag);
  await apiPost(token, '/messages', { kind: 'week_note', title: 'Prüfung Wochennotiz', week: woche.week, year: woche.year });
  await apiPost(token, '/messages', { kind: 'day_note', title: 'Prüfung Tagesnotiz', date: date(samstag), color: '#c0f' });
  await page.reload();

  await oeffneTag(page, sonntag);
  await expect(page.locator('#smartshifts-container')).toContainText('Prüfung Wochennotiz');
  await oeffneTag(page, samstag);
  const notiz = page.locator('.smartshifts-tagesnotiz', { hasText: 'Prüfung Tagesnotiz' });
  await expect(notiz).toHaveCSS('border-left-color', 'rgb(204, 0, 255)');
  await expect(notiz).toHaveCSS('background-color', /rgba\(204, 0, 255, 0\.12/);
});

test('Jede verwendete CSS-Animation ist definiert', async ({ page }) => {
  await anmelden(page, 'planer');
  const fehlend = await page.evaluate(() => {
    const regeln = [];
    for (const blatt of document.styleSheets) {
      try { regeln.push(...blatt.cssRules); } catch { /* fremde Stylesheets */ }
    }
    const alle = (liste) => liste.flatMap((r) => [r, ...(r.cssRules ? alle([...r.cssRules]) : [])]);
    const flach = alle(regeln);
    const definiert = new Set(flach.filter((r) => r.constructor.name === "CSSKeyframesRule").map((r) => r.name));
    const benutzt = flach.filter((r) => r.style?.animationName).flatMap((r) => r.style.animationName.split(',').map((n) => n.trim()));
    return [...new Set(benutzt)].filter((n) => n !== 'none' && !definiert.has(n));
  });
  expect(fehlend).toEqual([]);
});

test('Generieren-Dialog: ab heute, ohne deaktivierte Vorlagen, "Als Vorlage speichern" nur ohne Vorlage', async ({ page }) => {
  const admin = await anmelden(page, 'admin');
  const active = await apiPost(admin, '/shift-templates', {
    name: 'Prüfung Aktiv', area_id: 'b-lager', recurrence: 'weekly', weekdays: '1', start_time: '09:00', end_time: '13:00', valid_from: date(new Date()),
  });
  const aus = await apiPost(admin, '/shift-templates', {
    name: 'Prüfung Aus', area_id: 'b-lager', recurrence: 'weekly', weekdays: '1', start_time: '09:00', end_time: '13:00', valid_from: date(new Date()),
  });
  await apiPost(admin, `/shift-templates/${aus.id}/toggle`, {});
  // Die Planung zeigt eine spätere Woche; der Zeitraum beginnt trotzdem nach der heutigen
  await oeffneTag(page, W24);
  await oeffneTab(page, 'vorlagen');
  await page.getByRole('button', { name: 'Wiederkehrende Schichten' }).click();
  await page.locator('#btn-schichten-generieren').click();

  const heute = isoWoche(plusTage(new Date(), 7));
  await expect(page.locator('#gen-von-kw')).toHaveValue(String(heute.week));
  await expect(page.locator('#gen-vorlage-select option', { hasText: 'Prüfung Aus' })).toHaveCount(0);
  await expect(page.locator('#gen-save-vorlage-option')).toBeVisible();
  await page.locator('#gen-vorlage-select').selectOption(String(active.id));
  await expect(page.locator('#gen-save-vorlage-option')).toBeHidden();

  // Wochentage per Tastatur
  await page.locator('#gen-tag-3').focus();
  await page.keyboard.press('Space');
  await expect(page.locator('#gen-tag-3')).toBeChecked();
});

test('Freigabe-Hinweis schließt mit Escape', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const tag = plusTage(W23, 4);
  await schichtAnlegen(token, tag, 5, 'Prüfung Unterbesetzt');
  await page.reload();
  await oeffneTag(page, tag);
  await page.locator('#kw-release-btn').click();
  await expect(page.locator('.modal-overlay')).toContainText('nicht vollständig besetzt');
  await page.keyboard.press('Escape');
  await expect(page.locator('.modal-overlay')).toHaveCount(0);
  await expect(page.locator('#kw-release-text')).toHaveText('KW freigeben');
});

test('Wochenvorlage: die Vorschau zählt Schichten ohne Soll nicht mit', async ({ page }) => {
  const admin = await anmelden(page, 'admin');
  // Eigene Woche nur mit einer Schicht ohne Soll
  const leer = plusTage(montag(25), 1);
  const leereWoche = isoWoche(leer);
  await schichtAnlegen(admin, leer, 2, 'Prüfung Ohne Soll', { required_staff: 0 });
  const vorlage = await apiPost(admin, '/week-templates', { name: 'Prüfung Soll 0', source_week: leereWoche.week, source_year: leereWoche.year });
  await oeffneTab(page, 'vorlagen');
  await page.locator(`[data-action="vorschau"][data-id="${vorlage.id}"]`).click();
  await expect(page.locator('#vorschau-ma-count')).toHaveText('0');
});

test('Westlich von Greenwich zeigt die Planung die richtigen Tage', async ({ browser }) => {
  const kontext = await browser.newContext({ timezoneId: 'America/New_York' });
  const page = await kontext.newPage();
  await anmelden(page, 'planer');
  const tag = plusTage(W22, 1);
  await oeffneTag(page, tag);
  const eintrag = page.locator(`#smartshifts-day-list .day-item[data-date="${date(tag)}"]`);
  await expect(eintrag).toHaveText(new RegExp(`^\\s*Di, ${tag.getDate()}\\.${tag.getMonth() + 1} `));
  await kontext.close();
});

const W25 = montag(25);
const W26 = montag(26);
const W27 = montag(27);

test('Auto-Planer: Leitung ohne Bereich, kein Team bei Soll 0, Option für weiche Konflikte wirkt', async ({ page }) => {
  const admin = await getAuthToken(LOGINS.admin);
  await apiPost(admin, '/areas', { id: 'b-pruef-auto', name: 'Prüfauto', color: '#0891b2' });
  // Leo hat keinen Bereich und arbeitet nur weich montags: samstags ein Hinweis
  await apiPost(admin, '/employees', {
    id: 'ma-pruef-leo', name: 'Leo Leitung', weekly_hours: 30, area_ids: [], can_lead: 1, skip_user_creation: true,
    work_days: [1], work_days_strict: 0,
  });
  const samstag = plusTage(W25, 5);
  await schichtAnlegen(admin, samstag, 6, 'Prüfung Automatik', { area_id: 'b-pruef-auto', required_staff: 0, needs_lead: 1 });

  await anmelden(page, 'planer');
  await oeffneTag(page, samstag);
  // Leitung: Leo zuerst (nur Hinweis), Karl und Lena nur als Ausnahme (Arbeitstage)
  const optionen = karte(page, samstag, 'Prüfung Automatik').locator('select.lead-select option:not([value=""])');
  await expect(optionen.first()).toHaveAttribute('value', 'ma-pruef-leo');
  await expect(karte(page, samstag, 'Prüfung Automatik').locator('select.lead-select option[value="ma-karl"]')).toHaveClass('option-blocked');

  await page.locator('#btn-auto-assignment').click();
  const dialog = page.locator('#modal-auto-assignment');
  await dialog.locator('.bereich-filter-chip[data-area-id="b-pruef-auto"]').click();
  await expect(dialog.locator('#analysis-open-team')).toHaveText('0');
  await expect(dialog.locator('#analysis-open-lead')).toHaveText('1');

  await dialog.locator('#btn-auto-assignment-next').click();
  await expect(dialog.locator('#proposals-table-body')).toContainText('Leo Leitung');

  await dialog.locator('#btn-auto-assignment-back').click();
  await dialog.locator('#option-allow-soft-conflicts').uncheck();
  await dialog.locator('#btn-auto-assignment-next').click();
  await expect(dialog.locator('#proposals-table-body')).toContainText('Alle Kandidaten haben Konflikte');
  await dialog.locator('#close-auto-assignment').click();
});

test('Bereich löschen nennt den Grund, aus dem der Server ablehnt', async ({ page }) => {
  const admin = await getAuthToken(LOGINS.admin);
  await apiPost(admin, '/areas', { id: 'b-pruef-loesch', name: 'Prüflöschen', color: '#a16207' });
  await schichtAnlegen(admin, plusTage(W25, 4), 5, 'Prüfung Löschen', { area_id: 'b-pruef-loesch' });
  await anmelden(page, 'admin');
  await oeffneTab(page, 'bereiche');
  await page.locator('#bereiche-list tr', { hasText: 'Prüflöschen' }).locator('button[title="Löschen"]').click();
  await page.locator('#custom-confirm-ok').click();
  expect(await hinweisText(page)).toContain('1 Schicht(en) im Dienstplan');
});

test('Überbesetzte Schichten zählen in der Tageszeile wie in der Zelle nicht als besetzt', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const tag = plusTage(W25, 3);
  const woche = isoWoche(tag);
  const id = await schichtAnlegen(token, tag, 4, 'Prüfung Überbesetzt');
  for (const ma of ['ma-sara', 'ma-paula']) {
    await apiPost(token, '/assignments', { year: woche.year, week: woche.week, employee_id: ma, shift_id: id, date: date(tag) });
  }
  await page.reload();
  await oeffneTag(page, tag);
  await expect(karte(page, tag, 'Prüfung Überbesetzt')).toHaveClass(/shift-cell-orange/);
  await expect(page.locator(`#smartshifts-day-list .day-item[data-date="${date(tag)}"]`)).toHaveText(/- 0\/1\s*$/);
});

test('Stunden-Sidebar: ohne Vertragsstunden kein Prozentwert, Abwesenheit in der Wochenkarte', async ({ page }) => {
  const admin = await getAuthToken(LOGINS.admin);
  await apiPost(admin, '/employees', {
    id: 'ma-pruef-null', name: 'Nele Nullstunden', weekly_hours: 0, area_ids: ['b-kasse'], skip_user_creation: true,
    work_days: [1, 2, 3, 4, 5],
  });
  const tag = plusTage(W26, 1);
  const woche = isoWoche(tag);
  const id = await schichtAnlegen(admin, tag, 2, 'Prüfung Sidebar');
  await apiPost(admin, '/assignments', { year: woche.year, week: woche.week, employee_id: 'ma-pruef-null', shift_id: id, date: date(tag) });
  await apiPost(admin, '/absences', { employee_id: 'ma-tim', type_id: 'sick', start_date: date(W26), end_date: date(W26) });

  await anmelden(page, 'planer');
  await oeffneTag(page, tag);
  await page.locator('#hours-sidebar-toggle-btn').click();
  const sidebar = page.locator('#hours-sidebar');
  await expect(sidebar).toHaveClass(/open/);
  await sidebar.locator('#sidebar-search').fill('Nele');
  const nele = sidebar.locator('.hours-sidebar-item[data-employee-id="ma-pruef-null"]');
  await expect(nele.locator('.hours-sidebar-item-utilization').first()).toHaveText('–');

  await sidebar.locator('#sidebar-search').fill('Tim');
  await expect(sidebar.locator('.hours-sidebar-item')).toHaveCount(1);
  await sidebar.locator('.hours-sidebar-item[data-employee-id="ma-tim"]').click();
  await expect(page.locator('#employee-details-hours')).toContainText('Abwesend:');
  await page.locator('#modal-employee-details .modal-close').click();
});

test('Kalender-Export: kein Erfolg, wenn keine E-Mail versendet wurde; der Status beginnt leer', async ({ page }) => {
  await anmelden(page, 'planer');
  await page.route('**/api.php/email/send-bulk', (route) => route.fulfill({
    status: 200, contentType: 'application/json', body: JSON.stringify({ data: { sent: 0, total: 2, results: [] } }),
  }));
  await page.locator('#export-dropdown-btn').click();
  await page.locator('#open-calendar-export').click();
  const status = page.locator('#email-send-status');
  await page.locator('#email-calendar-export').click();
  await expect(status).toHaveText('0 von 2 E-Mails wurden versendet.');
  await expect(status).toHaveCSS('color', 'rgb(185, 28, 28)');

  await page.locator('#close-calendar-export').click();
  await page.locator('#export-dropdown-btn').click();
  await page.locator('#open-calendar-export').click();
  await expect(status).toBeHidden();
  await page.locator('#close-calendar-export').click();
});

test('Import nennt nicht übernommene Zuweisungen mit Grund', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const quelle = plusTage(W26, 2);
  const ziel = plusTage(W27, 2);
  const woche = isoWoche(quelle);
  const id = await schichtAnlegen(token, quelle, 3, 'Prüfung Import');
  await apiPost(token, '/assignments', { year: woche.year, week: woche.week, employee_id: 'ma-tim', shift_id: id, date: date(quelle) });
  await apiPost(token, '/absences', { employee_id: 'ma-tim', type_id: 'sick', start_date: date(ziel), end_date: date(ziel) });
  await page.reload();
  await oeffneTag(page, ziel);

  await page.locator('#vorlagen-dropdown-btn').click();
  await page.locator('#vorlagen-import-from').click();
  const dialog = page.locator('#modal-import-week');
  await dialog.locator('input[name="quelle-typ"][value="last_week"]').check();
  await dialog.locator('#import-mit-mitarbeitern').check();
  await page.locator('button[type="submit"][form="form-import-week"]').click();
  const text = await hinweisText(page);
  expect(text).toContain('Tim Teilzeit');
  expect(text).toContain('Abwesend');
});

test('Schnellerstellung bietet keine inaktiven Schichtleitungen an', async ({ page }) => {
  const admin = await getAuthToken(LOGINS.admin);
  await apiPost(admin, '/employees', {
    id: 'ma-pruef-ivo', name: 'Ivo Inaktiv', weekly_hours: 20, area_ids: ['b-kasse'], can_lead: 1, active: 0, skip_user_creation: true,
    work_days: [1, 2, 3, 4, 5],
  });
  await anmelden(page, 'admin');
  await oeffneTab(page, 'mitarbeiter');
  await page.locator('#show-inactive-toggle').check();
  await oeffneTab(page, 'smartshifts');
  await page.locator('#smartshifts-wizard').click();
  const dialog = page.locator('#modal-quick-create-shift');
  await dialog.locator('#quick-bereich').selectOption('b-kasse');
  await dialog.locator('#quick-von').fill('08:00');
  await dialog.locator('#quick-bis').fill('12:00');
  await dialog.locator('#quick-wochentage-container label:has(input[value="1"])').click();
  await dialog.locator('#quick-needs-lead').check();
  await expect(dialog.locator('#quick-lead-dropdown option[value="ma-karl"]')).toHaveCount(1);
  await expect(dialog.locator('#quick-lead-dropdown option[value="ma-pruef-ivo"]')).toHaveCount(0);
  await dialog.locator('#cancel-quick-create').click();
});
