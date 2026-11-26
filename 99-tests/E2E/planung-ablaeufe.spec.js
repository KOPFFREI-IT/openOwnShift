// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, api, apiGet, apiPost, date, isoWoche, karte, meldung, montag, oeffneTag, plusTage } = require('./helpers');

/**
 * Bedienabläufe der Planung: Schichten per Schnellerstellung anlegen,
 * bearbeiten, um eine Zeitvariante ergänzen und löschen, Mitarbeiterauswahl mit
 * Konfliktanzeige, Wochennavigation, Stunden-Sidebar mit Mitarbeiterdetails.
 * Geplant wird in Woche +3 und +4 (andere Specs nutzen die aktuelle und die
 * nächste Woche) mit eigenen Schichtnamen, die automatische Zuweisung in Woche +7.
 */

const WOCHE_A = montag(3);
const WOCHE_B = montag(4);
const DIENSTAG = plusTage(WOCHE_A, 1);
const MITTWOCH = plusTage(WOCHE_A, 2);
const DONNERSTAG = plusTage(WOCHE_A, 3);
const FREITAG = plusTage(WOCHE_A, 4);
const AUTO_MONTAG = montag(7);

test.describe.configure({ mode: 'serial' });

/** Wochenschichten einer Woche über die API */
async function shifts(token, tag) {
  const woche = isoWoche(tag);
  return apiGet(token, `/shifts/${woche.year}/${woche.week}`);
}

/** Zuweisungen eines Tages als Liste von Mitarbeiter-IDs je Schicht-ID */
async function zuweisungen(token, tag, schichtId) {
  const woche = isoWoche(tag);
  const plan = await apiGet(token, `/assignments/${woche.year}/${woche.week}`);
  return Object.entries(plan.assignments)
    .filter(([, eintraege]) => eintraege.some((e) => e.date === date(tag) && String(e.shift_id) === String(schichtId)))
    .map(([ma]) => ma);
}

/** Bestätigt einen Hinweis der App und prüft dessen Text */
async function schnellerstellungOeffnen(page) {
  await page.locator('#smartshifts-wizard').click();
  const dialog = page.locator('#modal-quick-create-shift');
  await expect(dialog).toHaveClass(/active/);
  return dialog;
}

test('Schicht per Schnellerstellung einmalig mit Pause anlegen', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await oeffneTag(page, DIENSTAG);

  const dialog = await schnellerstellungOeffnen(page);
  await dialog.locator('#quick-bereich').selectOption({ label: 'Lager' });
  await dialog.locator('#quick-name').fill('Planung Inventur');
  await dialog.locator('#quick-von').fill('08:00');
  await dialog.locator('#quick-bis').fill('16:30');
  await dialog.locator('#quick-soll').fill('2');

  await dialog.locator('#btn-quick-pause-add').click();
  await dialog.locator('.quick-pause-von').fill('12:00');
  await dialog.locator('.quick-pause-bis').fill('12:30');
  await expect(dialog.locator('#quick-netto-zeit')).toHaveText('8h');
  await expect(dialog.locator('#quick-arbzg-hinweis')).toContainText('Mindestpause von 30 Min. eingehalten');

  // Eine zweite Pause lässt sich wieder entfernen
  await dialog.locator('#btn-quick-pause-add').click();
  await expect(dialog.locator('#quick-pausen-liste .pause-row')).toHaveCount(2);
  await dialog.locator('#quick-pausen-liste .pause-row').nth(1).locator('button').click();
  await expect(dialog.locator('#quick-pausen-liste .pause-row')).toHaveCount(1);

  await dialog.locator('#quick-wochentage-container label:has(input[value="2"])').click();
  // Die Mitarbeiterliste zeigt passende Mitarbeiter des Bereichs zur Vormerkung
  const liste = dialog.locator('#quick-passende-mitarbeiter-liste');
  await expect(liste).toContainText('Sara Springer');
  await expect(liste).not.toContainText('Paula Portal');
  // Vorgemerkte Mitarbeiterin wird mit der Schicht zugewiesen
  await liste.locator('.quick-ma-karte[data-employee-id="ma-sara"]').click();
  await expect(dialog.locator('#quick-zugewiesene-mitarbeiter-liste')).toContainText('Sara Springer');

  await dialog.locator('button[type="submit"]').click();
  await meldung(page, '1 Schicht erstellt mit 1 Mitarbeiter(n)!');
  await expect(dialog).not.toHaveClass(/active/);

  const schicht = karte(page, DIENSTAG, 'Planung Inventur');
  await expect(schicht.locator('.cell-time')).toContainText('08:00-16:30');
  await expect(schicht.locator('.cell-pause')).toHaveText('Pause: 12:00-12:30');
  await expect(schicht.locator('.cell-besetzung').first()).toHaveText('MA: 1/2');

  const angelegt = (await shifts(token, DIENSTAG)).filter((s) => s.name === 'Planung Inventur');
  expect(angelegt).toHaveLength(1);
  expect(angelegt[0].weekday).toBe(2);
  try {
    expect(await zuweisungen(token, DIENSTAG, angelegt[0].id)).toEqual(['ma-sara']);
  } finally {
    // Für die folgenden Tests wieder unbesetzt
    const woche = isoWoche(DIENSTAG);
    const antwort = await api('DELETE', token, '/assignments', {
      year: woche.year, week: woche.week, employee_id: 'ma-sara', shift_id: String(angelegt[0].id), date: date(DIENSTAG),
    });
    expect(antwort.status).toBe(200);
  }
  expect(angelegt[0].breaks.map((p) => `${p.start_time.slice(0, 5)}-${p.end_time.slice(0, 5)}`)).toEqual(['12:00-12:30']);
});

test('Nachtschicht per Schnellerstellung mit Pause über Mitternacht', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await oeffneTag(page, FREITAG);

  const dialog = await schnellerstellungOeffnen(page);
  await dialog.locator('#quick-bereich').selectOption({ label: 'Lager' });
  await dialog.locator('#quick-name').fill('Planung Nachtwache');
  await dialog.locator('#quick-von').fill('22:00');
  await dialog.locator('#quick-bis').fill('06:00');
  await dialog.locator('#btn-quick-pause-add').click();
  await dialog.locator('.quick-pause-von').fill('23:45');
  await dialog.locator('.quick-pause-bis').fill('00:15');
  await expect(dialog.locator('#quick-netto-zeit')).toHaveText('7h 30min');
  await dialog.locator('#quick-wochentage-container label:has(input[value="5"])').click();
  await dialog.locator('button[type="submit"]').click();
  await meldung(page, '1 Schicht erstellt!');

  const angelegt = (await shifts(token, FREITAG)).find((s) => s.name === 'Planung Nachtwache');
  expect(angelegt.start_time.slice(0, 5)).toBe('22:00');
  expect(Number(angelegt.net_hours)).toBe(7.5);
});

test('Wiederkehrende Schicht mit Pause über zwei Wochen anlegen', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await oeffneTag(page, MITTWOCH);

  const dialog = await schnellerstellungOeffnen(page);
  await dialog.locator('#quick-bereich').selectOption({ label: 'Kasse' });
  await dialog.locator('#quick-name').fill('Planung Wochenmarkt');
  await dialog.locator('#quick-von').fill('10:00');
  await dialog.locator('#quick-bis').fill('18:00');
  await dialog.locator('#quick-soll').fill('1');
  await dialog.locator('#btn-quick-pause-add').click();
  await dialog.locator('.quick-pause-von').fill('13:00');
  await dialog.locator('.quick-pause-bis').fill('13:30');
  await dialog.locator('#quick-wochentage-container label:has(input[value="3"])').click();
  await dialog.locator('#quick-wochentage-container label:has(input[value="4"])').click();

  await dialog.locator('#quick-wiederkehrend').check();
  await expect(dialog.locator('#quick-wiederkehrend-section')).toBeVisible();
  await expect(dialog.locator('#quick-passende-mitarbeiter-section')).toBeHidden();
  // Anzahl unabhängig von Feiertagen im Zeitraum (planung-korrekturen prüft das Ausschließen)
  await dialog.locator('#quick-feiertage-ausschliessen').uncheck();

  // Zeitraum-Schnellwahl füllt Von und Bis
  await dialog.getByRole('button', { name: 'Nächste 12 Wochen' }).click();
  const a = isoWoche(WOCHE_A);
  const b = isoWoche(WOCHE_B);
  await expect(dialog.locator('#quick-von-kw')).toHaveValue(String(a.week));
  await expect(dialog.locator('#quick-vorschau-text')).toContainText('24 Schichten werden erstellt');

  await dialog.locator('#quick-bis-kw').fill(String(b.week));
  await dialog.locator('#quick-bis-jahr').fill(String(b.year));
  await dialog.locator('#quick-bis-jahr').blur();
  await expect(dialog.locator('#quick-vorschau-text')).toContainText('4 Schichten werden erstellt');

  await dialog.locator('button[type="submit"]').click();
  await meldung(page, '4 wiederkehrende Schichten erstellt!');
  await expect(dialog).not.toHaveClass(/active/);

  await expect(karte(page, MITTWOCH, 'Planung Wochenmarkt').locator('.cell-pause')).toHaveText('Pause: 13:00-13:30');
  for (const tag of [WOCHE_A, WOCHE_B]) {
    const schichten = (await shifts(token, tag)).filter((s) => s.name === 'Planung Wochenmarkt');
    expect(schichten.map((s) => s.weekday).sort()).toEqual([3, 4]);
    for (const s of schichten) {
      expect(s.breaks.map((p) => `${p.start_time.slice(0, 5)}-${p.end_time.slice(0, 5)}`)).toEqual(['13:00-13:30']);
    }
  }
});

test('Mitarbeiterauswahl zeigt Konflikte und weist zu', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await apiPost(token, '/absences', {
    employee_id: 'ma-sara', type_id: 'sick', start_date: date(DIENSTAG), end_date: date(DIENSTAG),
  });
  const woche = isoWoche(DIENSTAG);
  await apiPost(token, '/shifts', {
    year: woche.year, week: woche.week, weekday: 2, area_id: 'b-kasse', name: 'Planung Kassenabschluss',
    start_time: '17:00', end_time: '20:00', hours: 3, required_staff: 1, needs_lead: 0, color: '#2563eb',
  });
  await page.reload();
  await oeffneTag(page, DIENSTAG);

  const schicht = karte(page, DIENSTAG, 'Planung Inventur');
  await schicht.locator('.btn-icon-edit').click();
  const dialog = page.locator('#modal-mitarbeiter-auswahl');
  await expect(dialog).toHaveClass(/active/);
  await expect(dialog.locator('#edit-schicht-name')).toHaveValue('Planung Inventur');

  const eintrag = (name) => dialog.locator('#mitarbeiter-liste > div').filter({ hasText: name });
  await expect(eintrag('Paula Portal')).toContainText('Nicht qualifiziert');
  // Sara ist abwesend und wird nicht angeboten (gesperrt), Schichtleitungen
  // stehen nicht in der Team-Auswahl. Tim arbeitet vertraglich nur Mo, Mi, Fr:
  // dienstags nur als ausdrückliche Ausnahme (z. B. Vertretung)
  await expect(eintrag('Sara Springer')).toHaveCount(0);
  await expect(eintrag('Lena Lager')).toHaveCount(0);
  await expect(eintrag('Tim Teilzeit')).toContainText('nur als Ausnahme');
  await eintrag('Tim Teilzeit').click();
  await expect(page.locator('#custom-warning-title')).toContainText('nur als Ausnahme');
  await page.locator('#custom-warning-cancel').click();
  await expect(eintrag('Tim Teilzeit')).not.toContainText('Eingeteilt');

  // Nicht qualifizierte Mitarbeiterin nach Bestätigung zuweisen
  await eintrag('Paula Portal').click();
  await expect(page.locator('#custom-warning-list')).toContainText('Nicht qualifiziert für');
  await page.locator('#custom-warning-ok').click();
  await expect(eintrag('Paula Portal')).toContainText('Eingeteilt');
  const id = (await shifts(token, DIENSTAG)).find((s) => s.name === 'Planung Inventur').id;
  await expect.poll(() => zuweisungen(token, DIENSTAG, id)).toEqual(['ma-paula']);

  // Ausnahme ausdrücklich bestätigen: Tim wird trotz Vertragstagen eingeteilt
  await eintrag('Tim Teilzeit').click();
  await expect(page.locator('#custom-warning-title')).toContainText('nur als Ausnahme');
  await page.locator('#custom-warning-ok').click();
  await expect(eintrag('Tim Teilzeit')).toContainText('Eingeteilt');
  await expect.poll(async () => (await zuweisungen(token, DIENSTAG, id)).sort()).toEqual(['ma-paula', 'ma-tim']);
  const entfernt = await api('DELETE', token, '/assignments', {
    year: woche.year, week: woche.week, employee_id: 'ma-tim', shift_id: String(id), date: date(DIENSTAG),
  });
  expect(entfernt.status).toBe(200);
  await page.reload();
  await oeffneTag(page, DIENSTAG);
  await karte(page, DIENSTAG, 'Planung Inventur').locator('.btn-icon-edit').click();
  await expect(dialog).toHaveClass(/active/);

  // Zur nächsten Schicht des Tages blättern und zurück
  await expect(dialog.locator('#prev-schicht-btn')).toBeDisabled();
  await dialog.locator('#next-schicht-btn').click();
  await expect(dialog.locator('#edit-schicht-name')).toHaveValue('Planung Kassenabschluss');
  await expect(dialog.locator('#next-schicht-btn')).toBeDisabled();
  // Mit beiden Schichten käme Paula auf 11 Stunden am Tag
  await expect(eintrag('Paula Portal')).toContainText('Max. Tagesarbeitszeit überschritten! 11.0h (max. 10h)');
  await dialog.locator('#prev-schicht-btn').click();
  await expect(dialog.locator('#edit-schicht-name')).toHaveValue('Planung Inventur');
  await expect(eintrag('Paula Portal')).toContainText('Eingeteilt');

  await dialog.locator('#cancel-ma-auswahl').click();
  await expect(dialog).not.toHaveClass(/active/);
});

test('Schicht bearbeiten, Zeitvariante hinzufügen und Schicht löschen', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await oeffneTag(page, DIENSTAG);

  // Bearbeiten im Dialog der Mitarbeiterauswahl
  await karte(page, DIENSTAG, 'Planung Inventur').locator('.btn-icon-edit').click();
  const dialog = page.locator('#modal-mitarbeiter-auswahl');
  await dialog.locator('#edit-schicht-name').fill('Planung Inventur spät');
  await dialog.locator('#edit-schicht-bis').fill('17:00');
  await dialog.locator('#save-schicht-details').click();
  await meldung(page, 'Schicht erfolgreich aktualisiert!');
  await expect(dialog).not.toHaveClass(/active/);
  const bearbeitet = karte(page, DIENSTAG, 'Planung Inventur spät');
  await expect(bearbeitet.locator('.cell-time')).toContainText('08:00-17:00');
  expect((await shifts(token, DIENSTAG)).filter((s) => s.name === 'Planung Inventur spät')).toHaveLength(1);

  // Zeitvariante: aus der Schicht wird eine Gruppe mit zwei Varianten
  await oeffneTag(page, MITTWOCH);
  await karte(page, MITTWOCH, 'Planung Wochenmarkt').locator('.btn-icon-variant').click();
  const auswahl = page.locator('#modal-variante-picker');
  await expect(auswahl).toBeVisible();
  await auswahl.getByRole('button', { name: /1 Std\. später\s/ }).first().click();
  await expect(auswahl).toBeHidden();
  const gruppe = page.locator(`.shift-group[data-date="${date(MITTWOCH)}"]`).filter({ hasText: 'Planung Wochenmarkt' });
  await expect(gruppe.locator('.group-variant-cell')).toHaveCount(2);
  await expect(gruppe.locator('.variant-cell-time').nth(1)).toContainText('11:00–19:00');

  // Der Auswahldialog lässt sich ohne Auswahl wieder schließen
  await gruppe.locator('.btn-icon-variant').click();
  await expect(auswahl).toBeVisible();
  await auswahl.getByRole('button', { name: 'Abbrechen' }).click();
  await expect(auswahl).toBeHidden();

  // Löschen über den Papierkorb der Karte
  await oeffneTag(page, DIENSTAG);
  await bearbeitet.locator('.btn-icon-delete').click();
  await expect(page.locator('#custom-confirm-message')).toContainText('Planung Inventur spät');
  await page.locator('#custom-confirm-ok').click();
  await meldung(page, 'Schicht erfolgreich gelöscht!');
  await expect(bearbeitet).toHaveCount(0);
  expect((await shifts(token, DIENSTAG)).filter((s) => s.name.startsWith('Planung Inventur'))).toHaveLength(0);
});

test('Wochennavigation: Wochen, Tage, Wochenmodus und Heute', async ({ page }) => {
  await anmelden(page, 'planer');
  await oeffneTag(page, DONNERSTAG);
  await expect(karte(page, DONNERSTAG, 'Planung Wochenmarkt')).toBeVisible();

  // Wochenmodus zeigt alle Tage der Woche
  await page.locator('label.view-toggle-switch').click();
  await expect(page.locator('#smartshifts-weekly-mode')).toBeChecked();
  await expect(page.locator(`.shift-cell[data-date="${date(MITTWOCH)}"], .shift-group[data-date="${date(MITTWOCH)}"]`).first()).toBeVisible();
  await expect(karte(page, DONNERSTAG, 'Planung Wochenmarkt')).toBeVisible();

  // Ein Klick auf einen Tag wechselt zurück in die Tagesansicht
  await page.locator(`#smartshifts-day-list .day-item[data-date="${date(DONNERSTAG)}"]`).click();
  await expect(page.locator('#smartshifts-weekly-mode')).not.toBeChecked();
  await expect(page.locator(`.shift-cell[data-date="${date(MITTWOCH)}"]`)).toHaveCount(0);

  // Nächste Woche über die KW-Auswahl
  const b = isoWoche(WOCHE_B);
  if (b.year === isoWoche(WOCHE_A).year) {
    await page.locator('#smartshifts-kw-dropdown').selectOption(String(b.week));
    await expect(page.locator(`#smartshifts-kw-list .kw-item.active[data-week="${b.week}"]`)).toBeVisible();
  }

  // Heute springt zurück in die aktuelle Woche und auf den heutigen Tag
  await page.locator('#jump-to-today-btn').click();
  const heute = isoWoche(new Date());
  await expect(page.locator(`#smartshifts-kw-list .kw-item.active[data-week="${heute.week}"][data-year="${heute.year}"]`)).toBeVisible();
  await expect(page.locator(`#smartshifts-day-list .day-item.active[data-date="${date(new Date())}"]`)).toBeVisible();
});

test('Stunden-Sidebar und Mitarbeiterdetails', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  await oeffneTag(page, MITTWOCH);

  // Sara im Wochenmarkt am Mittwoch einplanen (Dropdown der ersten Variante)
  const gruppe = page.locator(`.shift-group[data-date="${date(MITTWOCH)}"]`).filter({ hasText: 'Planung Wochenmarkt' });
  await gruppe.locator('.group-variant-cell').first().locator('select.team-select[data-slot="0"]').selectOption({ label: 'Sara Springer' });
  await expect(gruppe.locator('.variant-cell-besetzung').first()).toContainText('MA: 1/1');

  await page.locator('#hours-sidebar-toggle-btn').click();
  const sidebar = page.locator('#hours-sidebar');
  await expect(sidebar).toHaveClass(/open/);
  await expect(page.locator('#hours-sidebar-toggle-btn')).toBeHidden();

  await sidebar.locator('#sidebar-search').fill('Sara');
  await expect(sidebar.locator('.hours-sidebar-item')).toHaveCount(1);
  const sara = sidebar.locator('.hours-sidebar-item[data-employee-id="ma-sara"]');
  await expect(sara.locator('.hours-sidebar-item-shifts')).toHaveText('1 Schicht');
  await expect(sara.locator('.hours-sidebar-item-hours').first()).toHaveText('Woche: 7.5/24h');

  // Abschnitt zuklappen und wieder öffnen
  await sidebar.locator('.section-header[data-section="mitarbeiter"]').click();
  await expect(sara).toBeHidden();
  await sidebar.locator('.section-header[data-section="mitarbeiter"]').click();
  await expect(sara).toBeVisible();

  await sara.click();
  const details = page.locator('#modal-employee-details');
  await expect(details).toBeVisible();
  await expect(details.locator('#employee-details-name')).toHaveText('Sara Springer');
  await expect(details.locator('#employee-details-shifts')).toContainText('Planung Wochenmarkt');
  await expect(details.locator('#employee-details-shifts')).toContainText('7.5h');

  // Zuweisung aus den Details entfernen
  await details.locator('.employee-detail-item').filter({ hasText: 'Planung Wochenmarkt' }).getByTitle('Zuweisung entfernen').click();
  await page.locator('#custom-confirm-ok').click();
  await expect(details.locator('#employee-details-shifts')).toContainText('Keine Schichten in dieser Woche');
  const id = (await shifts(token, MITTWOCH)).filter((s) => s.name === 'Planung Wochenmarkt' && s.weekday === 3)
    .sort((x, y) => x.start_time.localeCompare(y.start_time))[0].id;
  await expect.poll(() => zuweisungen(token, MITTWOCH, id)).toEqual([]);

  await details.locator('.modal-close').click();
  await expect(details).toBeHidden();
  await expect(sara.locator('.hours-sidebar-item-shifts')).toHaveText('0 Schichten');

  await sidebar.locator('.sidebar-close-btn').click();
  await expect(sidebar).toHaveClass(/collapsed/);
  await expect(page.locator('#hours-sidebar-toggle-btn')).toBeVisible();
});

test('Automatische Zuweisung: Vorschlag übernehmen', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const woche = isoWoche(AUTO_MONTAG);
  await apiPost(token, '/shifts', {
    year: woche.year, week: woche.week, weekday: 1, area_id: 'b-lager', name: 'Planung Automatik',
    start_time: '07:00', end_time: '11:00', hours: 4, required_staff: 1, needs_lead: 0, color: '#16a34a',
  });
  const id = (await shifts(token, AUTO_MONTAG)).find((s) => s.name === 'Planung Automatik').id;
  await page.reload();
  await oeffneTag(page, AUTO_MONTAG);
  await expect(karte(page, AUTO_MONTAG, 'Planung Automatik').locator('.cell-besetzung').first()).toHaveText('MA: 0/1');

  await page.locator('#btn-auto-assignment').click();
  const assistent = page.locator('#modal-auto-assignment');
  await expect(assistent).toHaveClass(/active/);
  await expect(assistent.locator('#auto-assignment-title')).toHaveText(`Auto-Planer - KW ${woche.week}/${woche.year}`);

  const weiter = assistent.locator('#btn-auto-assignment-next');
  await expect(weiter).toHaveText('Vorschläge generieren');
  await weiter.click();
  await expect(assistent.locator('#auto-assignment-step-2')).toBeVisible();

  // Nur den eigenen Vorschlag übernehmen, falls andere Specs in der Woche planen
  const zeilen = assistent.locator('#proposals-table-body tr');
  const eigene = zeilen.filter({ hasText: 'Planung Automatik' });
  await expect(eigene).toHaveCount(1);
  await expect(eigene.locator('.status-badge')).toHaveText(/OK|Warnung/);
  for (const zeile of await zeilen.filter({ hasNotText: 'Planung Automatik' }).all()) {
    const ueberspringen = zeile.locator('.btn-skip:not([disabled])');
    if (await ueberspringen.count()) await ueberspringen.click();
  }
  const vorgeschlagen = (await eigene.locator('strong').last().textContent()).trim();
  await expect(weiter).toHaveText('1 Zuweisungen speichern');

  // Überspringen und wieder übernehmen ändert die Anzahl
  await eigene.locator('.btn-skip').click();
  await expect(weiter).toHaveText('0 Zuweisungen speichern');
  await expect(weiter).toBeDisabled();
  await assistent.locator('#proposals-table-body tr', { hasText: 'Planung Automatik' }).locator('.btn-accept').click();
  await expect(weiter).toHaveText('1 Zuweisungen speichern');

  await weiter.click();
  await expect(assistent.locator('#result-text')).toHaveText('1 Zuweisungen erfolgreich gespeichert!');
  await expect(assistent.locator('#execution-log')).toContainText(vorgeschlagen);
  await expect(weiter).toHaveText('Fertig');
  await weiter.click();
  await expect(assistent).not.toHaveClass(/active/);

  const schicht = karte(page, AUTO_MONTAG, 'Planung Automatik');
  await expect(schicht.locator('.cell-besetzung').first()).toHaveText('MA: 1/1');
  const zugewiesen = await zuweisungen(token, AUTO_MONTAG, id);
  expect(zugewiesen).toHaveLength(1);
  await expect(schicht.locator('select.team-select[data-slot="0"] option:checked')).toContainText(vorgeschlagen);
});

test('Nacht-Pool: Rotation nach dem letzten Nachtdienst vor dem geplanten Tag', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const dienstag = plusTage(WOCHE_B, 1);
  const mittwoch = plusTage(WOCHE_B, 2);
  const woche = isoWoche(dienstag);
  await apiPost(token, '/areas', { id: 'b-nachtlager', name: 'Nachtlager', color: '#334155' });
  for (const [id, name] of [['ma-nora', 'Nora Nachtpool'], ['ma-nils', 'Nils Nachtpool'], ['ma-otto', 'Anton Ohnepool']]) {
    await apiPost(token, '/employees', {
      id, name, weekly_hours: 40, area_ids: ['b-nachtlager'], skip_user_creation: true,
      work_days: [1, 2, 3, 4, 5, 6, 7],
    });
  }
  await apiPost(token, '/areas/b-nachtlager/pools/night', { employee_ids: ['ma-nora', 'ma-nils'] });
  for (const weekday of [2, 3]) {
    await apiPost(token, '/shifts', {
      year: woche.year, week: woche.week, weekday, area_id: 'b-nachtlager', name: 'Nachtwache',
      start_time: '22:00', end_time: '06:00', hours: 8, required_staff: 1, needs_lead: 0, color: '#334155',
    });
  }
  const schichten = await apiGet(token, `/shifts/${woche.year}/${woche.week}`);
  const nachtwache = (tag) => schichten.find((s) => s.area_id === 'b-nachtlager' && s.weekday === tag);
  const zuweisung = { year: woche.year, week: woche.week, employee_id: 'ma-nora', shift_id: String(nachtwache(3).id), date: date(mittwoch) };

  /** Team-Auswahl der Nachtwache an einem Tag ohne Platzhalter und Trenner */
  const auswahl = async (tag) => {
    await page.reload();
    await oeffneTag(page, tag);
    // Die Tagesansicht zeichnet nach dem Klick asynchron: auf die Auswahl warten
    const optionen = karte(page, tag, 'Nachtwache').locator('.team-dropdowns select').first()
      .locator('option:not([value=""]):not([disabled])');
    await expect(optionen.first()).toBeAttached();
    return optionen.allTextContents();
  };

  // Ohne Einsätze: Pool oben (alphabetisch), andere danach
  let optionen = await auswahl(dienstag);
  expect(optionen[0]).toContain('Nils Nachtpool');
  expect(optionen[0]).toContain('[noch nie nachts]');
  expect(optionen[1]).toContain('Nora Nachtpool');
  expect(optionen.findIndex((o) => o.includes('Anton Ohnepool'))).toBeGreaterThan(1);

  // Nora hat Mittwoch Nachtdienst: für Dienstag zählt das nicht (liegt danach) ...
  await apiPost(token, '/assignments', zuweisung);
  optionen = await auswahl(dienstag);
  expect(optionen[1]).toContain('Nora Nachtpool  [noch nie nachts]');

  // ... für den Donnerstag schon: Nils kommt zuerst, Nora mit Abstand
  const donnerstag = plusTage(WOCHE_B, 3);
  await apiPost(token, '/shifts', {
    year: woche.year, week: woche.week, weekday: 4, area_id: 'b-nachtlager', name: 'Nachtwache',
    start_time: '22:00', end_time: '06:00', hours: 8, required_staff: 1, needs_lead: 0, color: '#334155',
  });
  optionen = await auswahl(donnerstag);
  expect(optionen[0]).toContain('Nils Nachtpool');
  expect(optionen[1]).toContain('Nora Nachtpool  [vor 1d]');

  // Zuweisung entfernt: Nora gilt wieder als noch nie eingesetzt
  await api('DELETE', token, '/assignments', zuweisung);
  optionen = await auswahl(donnerstag);
  expect(optionen[1]).toContain('Nora Nachtpool  [noch nie nachts]');
});
