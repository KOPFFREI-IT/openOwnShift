// @ts-check
const { test, expect } = require('@playwright/test');
const {
  anmelden, oeffneTab, bestaetigen, eingeben, meldung, getAuthToken, apiGet, apiPost, apiPut, apiDelete, date, isoWoche, montag, plusTage,
} = require('./helpers');

/**
 * Urlaubsverwaltung abseits von Antrag und Genehmigung: Team-Übersicht, Stornierungen
 * im Portal und in der Verwaltung, Filter der bearbeiteten Anträge, Kontingente,
 * Überträge, Urlaubssperren, Betriebsferien, Einstellungen,
 * Abwesenheitstypen und Sonderurlaub-Gründe.
 *
 * Arbeitet mit einer eigenen Mitarbeiterin "Ute Urlaub" (Kasse) und eigenem Login,
 * damit die Urlaubskonten der übrigen Testpersonen unberührt bleiben. Ihre Anträge
 * liegen in zehn bis zwölf Wochen, Sperren und Betriebsferien ab Woche 30.
 */

test.describe.configure({ mode: 'serial' });

const MA_ID = 'ma-e2e-ute';
const MA_NAME = 'Ute Urlaub';
const LOGIN = 'e2e_urlaub_ute';
const PASSWORT_UTE = 'Urlaub-E2e-2026!';
const JAHR = new Date().getFullYear();

// A1: genehmigt, Stornierung im Portal beantragt und in der Verwaltung genehmigt
const A1 = { von: montag(10), bis: plusTage(montag(10), 1) };
// A2: offen, im Portal zurückgezogen
const A2 = { von: montag(11), bis: montag(11) };
// A3: genehmigt, Stornierung wird in der Verwaltung abgelehnt
const A3 = { von: montag(12), bis: plusTage(montag(12), 2) };

let admin;
let ute;

/** Zeitraum so, wie die App ihn anzeigt (z. B. "14.12.2026 - 15.12.2026") */
function zeitraum({ von, bis }) {
  const tt = { day: '2-digit', month: '2-digit', year: 'numeric' };
  return `${von.toLocaleDateString('de-DE', tt)} - ${bis.toLocaleDateString('de-DE', tt)}`;
}

async function meinAntrag(von) {
  const antraege = await apiGet(ute, '/leave/requests/mine');
  return antraege.find((a) => a.start_date === date(von));
}

async function kontingentVonUte(year) {
  const liste = await apiGet(admin, `/leave/admin/allowances?year=${year}`);
  return liste.find((k) => k.employee_id === MA_ID && k.absence_type_id === 'vacation');
}

async function oeffneUrlaubsverwaltung(page, reiter) {
  await oeffneTab(page, 'urlaub-admin');
  if (reiter) {
    await page.locator(`[data-urlaub-tab="${reiter}"]`).click();
    await expect(page.locator(`[data-urlaub-content="${reiter}"]`)).toBeVisible();
  }
}

function offeneKarte(page, antrag) {
  return page.locator('#offene-antraege-container > div > div')
    .filter({ hasText: MA_NAME })
    .filter({ hasText: zeitraum(antrag) });
}

function bearbeiteteKarte(page, antrag) {
  return page.locator('#bearbeitete-antraege-container > div > div')
    .filter({ hasText: MA_NAME })
    .filter({ hasText: zeitraum(antrag) });
}

test.beforeAll(async () => {
  admin = await getAuthToken();
  await apiPost(admin, '/employees', {
    id: MA_ID,
    name: MA_NAME,
    weekly_hours: 40,
    area_ids: ['b-kasse'],
    work_days: [1, 2, 3, 4, 5],
    work_days_strict: 1,
    email: 'ute@example.test',
    username: LOGIN,
    password: PASSWORT_UTE,
    role: 'employee',
    must_change_password: 0,
    send_invitation_email: false,
    confirm_duplicate_name: true,
  });
  // Anträge können ins nächste Jahr fallen
  await apiPost(admin, '/leave/admin/allowances', { employee_id: MA_ID, year: JAHR + 1, entitlement: 30 });

  ute = await getAuthToken(LOGIN, PASSWORT_UTE);
  for (const a of [A1, A2, A3]) {
    await apiPost(ute, '/leave/requests', {
      type_id: 'vacation', start_date: date(a.von), end_date: date(a.bis), note: 'E2E Urlaub',
    });
    a.id = (await meinAntrag(a.von)).id;
  }
  await apiPost(admin, `/leave/admin/requests/${A1.id}/approve`, {});
  await apiPost(admin, `/leave/admin/requests/${A3.id}/approve`, {});
  await apiPost(ute, `/leave/requests/${A3.id}/cancel-request`, { reason: 'Termin entfällt' });
});

async function anmeldenAlsUte(page) {
  await page.goto('/login.html');
  await page.evaluate((t) => sessionStorage.setItem('auth_token', t), ute);
  await page.goto('/employee.html');
  await page.getByRole('button', { name: 'Urlaub', exact: true }).first().click();
  await expect(page.getByText(/von \d+ Tagen noch beantragbar/).first()).toBeVisible();
}

test('Eigene Anträge und das eigene Konto sind gesperrt, wenn die Einstellung es verlangt', async ({ page }) => {
  // The server marks own entries (leave.self_approval); here Ute's entries are marked as if she were signed in
  const alsEigene = (feld) => async (route) => {
    const antwort = await route.fetch();
    const inhalt = await antwort.json();
    for (const eintrag of inhalt.data) {
      eintrag[feld] = eintrag.employee_id !== MA_ID;
    }
    return route.fulfill({ response: antwort, json: inhalt });
  };
  await page.route('**/api.php/leave/admin/requests?status=requested,cancel_requested', alsEigene('can_decide'));
  await page.route(`**/api.php/leave/admin/allowances?year=${JAHR}`, alsEigene('can_edit'));
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page);

  const karte = offeneKarte(page, A2);
  await expect(karte.getByRole('button', { name: 'Genehmigen' })).toBeDisabled();
  await expect(karte.getByRole('button', { name: 'Ablehnen' })).toBeDisabled();
  await expect(karte).toContainText('Eigener Antrag: Darüber entscheidet eine andere Person.');

  await oeffneUrlaubsverwaltung(page, 'kontingente');
  const zeile = page.locator('#kontingente-container tr').filter({ hasText: MA_NAME });
  await expect(zeile.locator('[data-action="kontingent-bearbeiten"]')).toBeDisabled();
  await expect(zeile.locator('[data-action="kontingent-bearbeiten"]')).toHaveAttribute('title', 'Eigenes Urlaubskonto: Änderungen macht eine andere Person.');
  // Other accounts stay editable
  await expect(page.locator('#kontingente-container [data-action="kontingent-bearbeiten"]:not([disabled])').first()).toBeVisible();
});

test('Team-Übersicht eines offenen Antrags wechselt den Zeitraum', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page);

  const karte = offeneKarte(page, A2);
  await expect(karte).toContainText('Team-Übersicht');
  const auswahl = karte.locator(`#bereich-uebersicht-${A2.id} select`);
  await expect(auswahl).toHaveValue('3');

  const geladen = page.waitForResponse((r) => r.url().includes('area-absences')
    && r.url().includes(`exclude_id=${A2.id}`) && r.url().includes('offset_days=7'));
  await auswahl.selectOption('7');
  await geladen;
  await expect(karte.locator(`#bereich-uebersicht-${A2.id} select`)).toHaveValue('7');
});

test('Mitarbeiterin zieht einen offenen Antrag im Portal zurück', async ({ page }) => {
  await anmeldenAlsUte(page);

  const karte = page.locator('.urlaub-antrag-card').filter({ hasText: zeitraum(A2) });
  await karte.getByRole('button', { name: 'Stornieren' }).click();
  await expect(page.locator('#custom-confirm-message')).toContainText('wirklich stornieren');
  await bestaetigen(page);
  await meldung(page, 'Antrag wurde storniert');
  expect((await meinAntrag(A2.von)).status).toBe('cancelled');
  await expect(karte).toContainText('Storniert');
});

test('Mitarbeiterin beantragt die Stornierung eines genehmigten Urlaubs', async ({ page }) => {
  await anmeldenAlsUte(page);

  // Team-Kalender öffnen und schließen
  await page.locator('#btn-team-kalender').click();
  await expect(page.locator('#modal-team-kalender')).toBeVisible();
  await expect(page.locator('#team-kalender-content')).toContainText(MA_NAME);
  await page.locator('#btn-close-team-kalender').click();
  await expect(page.locator('#modal-team-kalender')).toBeHidden();

  const karte = page.locator('.urlaub-antrag-card').filter({ hasText: zeitraum(A1) });
  await karte.getByRole('button', { name: 'Stornierung beantragen' }).click();
  const dialog = page.locator('.modal').filter({ hasText: 'Grund für Stornierung' });
  await expect(dialog).toBeVisible();
  await dialog.locator('#storno-grund').fill('Termin verschoben');
  await dialog.getByRole('button', { name: 'Stornierung beantragen' }).click();

  await meldung(page, 'Stornierung wurde beantragt');
  await expect(dialog).toHaveCount(0);
  await expect(karte).toContainText('Warte auf Bestätigung');
  const antrag = await meinAntrag(A1.von);
  expect(antrag.status).toBe('cancel_requested');
  expect(antrag.cancellation_reason).toBe('Termin verschoben');
});

test('Sonderurlaub im Portal: Bis-Datum gesperrt, Vorschau mit Grund', async ({ page }) => {
  await anmeldenAlsUte(page);
  await page.locator('#btn-urlaub-beantragen').click();
  await expect(page.locator('#modal-urlaubsantrag')).toBeVisible();
  await page.locator('#urlaub-typ').selectOption('special_leave');

  // Sichtbar ist das Ersatzfeld von Flatpickr, nicht #urlaub-bis selbst
  await expect(page.locator('#urlaub-bis').locator('xpath=following-sibling::input[1]')).toBeDisabled();

  const umzug = await page.locator('#urlaub-sonderurlaub-grund option', { hasText: 'Umzug' }).getAttribute('value');
  await page.locator('#urlaub-sonderurlaub-grund').selectOption(String(umzug));
  const vorschau = page.waitForRequest((r) => r.url().includes('/leave/check?')
    && new URL(r.url()).searchParams.get('special_leave_reason_id') !== null);
  const von = date(plusTage(montag(14), 2));
  await page.evaluate((d) => document.getElementById('urlaub-von')._flatpickr.setDate(d, true), von);
  await vorschau;
  await expect(page.locator('#urlaub-check-result')).toContainText(/\b1 Arbeitstag/);
  await page.locator('#btn-cancel-urlaubsantrag').click();
});

test('Verwaltung genehmigt und lehnt Stornierungen ab', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page);

  const karte1 = offeneKarte(page, A1);
  await expect(karte1).toContainText('Termin verschoben');
  await karte1.getByRole('button', { name: /Storno genehmigen/ }).click();
  await bestaetigen(page);
  await expect(karte1).toHaveCount(0);
  expect((await meinAntrag(A1.von)).status).toBe('cancelled');

  const karte3 = offeneKarte(page, A3);
  await expect(karte3).toContainText('Termin entfällt');
  await karte3.getByRole('button', { name: /Storno ablehnen/ }).click();
  await eingeben(page, 'Personalengpass');
  await expect(karte3).toHaveCount(0);
  expect((await meinAntrag(A3.von)).status).toBe('approved');
});

test('Schon entschiedener Antrag wird beim Genehmigen gemeldet, nicht als Erfolg', async ({ page }) => {
  const a4 = { von: plusTage(montag(13), 1), bis: plusTage(montag(13), 1) };
  await apiPost(ute, '/leave/requests', {
    type_id: 'vacation', start_date: date(a4.von), end_date: date(a4.bis), note: 'E2E Urlaub',
  });
  const id = (await meinAntrag(a4.von)).id;
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page);
  const karte = offeneKarte(page, a4);
  await expect(karte).toBeVisible();

  // Jemand anderes lehnt ab, während die Liste offen ist
  await apiPost(admin, `/leave/admin/requests/${id}/reject`, { reason: 'Parallel entschieden' });
  await karte.getByRole('button', { name: /Genehmigen/ }).click();
  await bestaetigen(page);
  await meldung(page, 'inzwischen bearbeitet');
  await expect(karte).toHaveCount(0);
  await expect(page.locator('.dialog-einblendung', { hasText: 'genehmigt' })).toHaveCount(0);
  expect((await meinAntrag(a4.von)).status).toBe('rejected');
});

test('Filter der bearbeiteten Anträge nach Jahr, Monat und Kalenderwoche', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page);

  const year = page.locator('#bearbeitete-filter-jahr');
  const monat = page.locator('#bearbeitete-filter-monat');
  const week = page.locator('#bearbeitete-filter-kw');
  await expect(monat).toBeDisabled();
  await expect(week).toBeDisabled();

  await year.selectOption(String(A3.von.getFullYear()));
  await expect(monat).toBeEnabled();
  await expect(week).toBeEnabled();

  await monat.selectOption(String(A3.von.getMonth() + 1));
  await expect(bearbeiteteKarte(page, A3)).toContainText('Genehmigt');

  await monat.selectOption(String(((A3.von.getMonth() + 6) % 12) + 1));
  await expect(page.locator('#bearbeitete-antraege-container')).not.toContainText('Wird geladen');
  await expect(bearbeiteteKarte(page, A3)).toHaveCount(0);

  // Kalenderwoche und Monat schließen sich gegenseitig aus
  await week.selectOption(String(isoWoche(A3.von).week));
  await expect(monat).toHaveValue('');
  await expect(bearbeiteteKarte(page, A3)).toBeVisible();

  await year.selectOption('');
  await expect(monat).toBeDisabled();
  await expect(week).toBeDisabled();
  await expect(week).toHaveValue('');
});

test('Kontingent bearbeiten und für ein weiteres Jahr anlegen', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page, 'kontingente');

  await expect(page.locator('#kontingente-jahr')).toHaveValue(String(JAHR));
  const zeile = page.locator('#kontingente-container tr').filter({ hasText: MA_NAME });
  await zeile.getByTitle('Bearbeiten').click();
  const modal = page.locator('#modal-edit-kontingent');
  await expect(modal).toBeVisible();
  await expect(page.locator('#edit-kontingent-info')).toContainText(`${MA_NAME} - Urlaub (${JAHR})`);
  await page.locator('#edit-kontingent-anspruch').fill('28');
  await page.locator('#edit-kontingent-uebertrag').fill('2');
  await page.locator('#edit-kontingent-manuell').check();
  await page.locator('#btn-save-edit-kontingent').click();
  await expect(modal).toBeHidden();
  await meldung(page, 'Kontingent gespeichert');
  await expect(zeile).toContainText('28');

  const k = await kontingentVonUte(JAHR);
  expect(k.entitlement).toBe(28);
  expect(k.carry_over).toBe(2);
  expect(Number(k.entitlement_manual)).toBe(1);
  // Ein geänderter Übertrag gilt als von Hand gesetzt und ist so gekennzeichnet
  expect(Number(k.carry_over_manual)).toBe(1);
  await expect(zeile).toContainText('von Hand');

  // Abbrechen schließt den Dialog ohne zu speichern
  await zeile.getByTitle('Bearbeiten').click();
  await expect(modal).toBeVisible();
  await expect(page.locator('#edit-kontingent-uebertrag-manuell')).toBeChecked();
  await page.locator('#btn-cancel-edit-kontingent').click();
  await expect(modal).toBeHidden();

  await page.locator('#btn-add-kontingent').click();
  const formular = page.locator('#add-kontingent-form');
  await expect(formular).toBeVisible();
  await expect(page.locator('#kontingent-jahr-neu')).toHaveValue(String(JAHR));
  await page.locator('#kontingent-mitarbeiter').selectOption({ label: MA_NAME });
  await page.locator('#kontingent-jahr-neu').selectOption(String(JAHR + 2));
  await page.locator('#kontingent-tage').fill('26');
  await page.locator('#btn-save-kontingent').click();
  await expect(formular).toBeHidden();
  await meldung(page, 'Kontingent wurde angelegt');
  expect((await kontingentVonUte(JAHR + 2)).entitlement).toBe(26);

  await page.locator('#btn-add-kontingent').click();
  await expect(formular).toBeVisible();
  await page.locator('#btn-cancel-kontingent').click();
  await expect(formular).toBeHidden();
});

test('Automatisch verfallener Resturlaub wird angezeigt, der Übertrag bleibt stehen', async ({ page }) => {
  // Mitte Juni: die Verfallsfrist (3 Monate) ist abgelaufen
  await page.clock.setFixedTime(new Date(JAHR, 5, 15, 10, 0, 0));
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page, 'kontingente');

  const bereich = page.locator('#uebertrag-verfall-bereich');
  await expect(bereich).toBeVisible();
  await expect(page.locator('#uebertrag-verfall-info')).toContainText(`Übertrag aus ${JAHR - 1}`);

  await page.locator('#btn-show-verfallene-uebertraege').click();
  await meldung(page, `${MA_NAME}: 2 von 2 Tagen Übertrag`);

  // Der Verfall wird gerechnet, nicht gespeichert: Ein Zurücksetzen gibt es nicht mehr
  await expect(page.locator('#btn-uebertraege-nullen')).toHaveCount(0);
  const kontingent = await kontingentVonUte(JAHR);
  expect(kontingent.carry_over).toBe(2);
  expect(kontingent.expired_days).toBe(2);
});

test('Der Übertrag ins Folgejahr folgt dem Resturlaub, ohne Jahreswechsel', async ({ page }) => {
  // Resturlaub JAHR: Anspruch + Übertrag − genommen, geplant, beantragt − verfallen
  const rest = async () => {
    const k = await kontingentVonUte(JAHR);
    return Math.max(0, k.total - k.taken - k.planned - k.requested - k.expired_days);
  };
  const erwartet = await rest();
  const folgejahr = await kontingentVonUte(JAHR + 1);
  expect(folgejahr.carry_over).toBeCloseTo(erwartet, 2);
  expect(Number(folgejahr.carry_over_manual)).toBe(0);

  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page, 'kontingente');
  await expect(page.locator('#btn-jahreswechsel')).toHaveCount(0);
  const zeile = page.locator('#kontingente-container tr').filter({ hasText: MA_NAME });
  // Erst die Liste des laufenden Jahres abwarten, sonst überholt sie die des Folgejahres
  await expect(zeile).toContainText('von Hand');
  const folgeliste = page.waitForResponse((r) => r.url().includes(`/leave/admin/allowances?year=${JAHR + 1}`));
  await page.locator('#kontingente-jahr').selectOption(String(JAHR + 1));
  await folgeliste;
  const gerundet = Math.round(folgejahr.carry_over * 10) / 10;
  await expect(zeile.locator('td').nth(3)).toHaveText(Number.isInteger(gerundet) ? String(gerundet) : gerundet.toFixed(1).replace('.', ','));
  await expect(zeile).not.toContainText('von Hand');

  // Ein geänderter Anspruch im alten Jahr wirkt sofort im Folgejahr
  const alt = await kontingentVonUte(JAHR);
  await apiPut(admin, `/leave/admin/allowances/${alt.id}`, { entitlement: alt.entitlement + 1 });
  expect((await kontingentVonUte(JAHR + 1)).carry_over).toBeCloseTo(folgejahr.carry_over + 1, 2);
  await apiPut(admin, `/leave/admin/allowances/${alt.id}`, { entitlement: alt.entitlement });
  expect((await kontingentVonUte(JAHR + 1)).carry_over).toBeCloseTo(folgejahr.carry_over, 2);
});

test('Urlaubssperre anlegen und löschen', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page, 'sperren');

  await page.getByRole('button', { name: '+ Neue Sperre' }).click();
  const modal = page.locator('.modal').filter({ hasText: 'Urlaubssperre erstellen' });
  await expect(modal).toBeVisible();
  const von = montag(30);
  await modal.locator('#sperre-von').fill(date(von));
  await modal.locator('#sperre-bis').fill(date(plusTage(von, 4)));
  await modal.locator('#sperre-bezeichnung').fill('E2E Inventursperre');
  await modal.locator('#sperre-typ').selectOption('warning');
  await modal.getByRole('button', { name: 'Erstellen' }).click();
  await expect(modal).toHaveCount(0);

  const zeile = page.locator('#sperren-container tr').filter({ hasText: 'E2E Inventursperre' });
  await expect(zeile).toContainText('Warnung');
  const sperre = (await apiGet(admin, '/leave/admin/blackouts')).find((s) => s.label === 'E2E Inventursperre');
  expect(sperre.start_date).toBe(date(von));
  expect(sperre.kind).toBe('warning');

  // Abbrechen schließt den Dialog ohne Sperre
  await page.getByRole('button', { name: '+ Neue Sperre' }).click();
  await expect(modal).toBeVisible();
  await modal.getByRole('button', { name: 'Abbrechen' }).click();
  await expect(modal).toHaveCount(0);

  await zeile.getByTitle('Löschen').click();
  await bestaetigen(page);
  await expect(zeile).toHaveCount(0);
  const rest = await apiGet(admin, '/leave/admin/blackouts');
  expect(rest.some((s) => s.label === 'E2E Inventursperre')).toBe(false);
});

test('Betriebsferien anlegen, bearbeiten und löschen', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page, 'betriebsferien');

  await page.getByRole('button', { name: '+ Neue Betriebsferien' }).click();
  const modal = page.locator('#betriebsferien-modal');
  await expect(modal).toBeVisible();
  const von = montag(32);
  await modal.locator('#bf-bezeichnung').fill('E2E Betriebsferien');
  await modal.locator('#bf-von').fill(date(von));
  await modal.locator('#bf-von').dispatchEvent('change');
  await expect(modal.locator('#bf-bis')).toHaveValue(date(von));
  await modal.locator('#bf-bis').fill(date(plusTage(von, 4)));
  await modal.locator('#bf-bis').dispatchEvent('change');
  await modal.locator('#bf-zieht-urlaub').uncheck();
  await expect(modal.locator('#bf-ma-auswahl')).toBeHidden();
  await modal.locator('#bf-gilt-alle').uncheck();
  await expect(modal.locator('#bf-ma-auswahl')).toBeVisible();

  const lena = modal.locator('.bf-ma-checkbox[value="ma-lena"]');
  const uteBox = modal.locator(`.bf-ma-checkbox[value="${MA_ID}"]`);
  await modal.getByRole('button', { name: 'Alle', exact: true }).click();
  await expect(lena).toBeChecked();
  await expect(uteBox).toBeChecked();
  await modal.getByRole('button', { name: 'Keine', exact: true }).click();
  await expect(lena).not.toBeChecked();
  await expect(modal.locator('#bf-vorschau-text')).toHaveText('Keine Mitarbeiter ausgewählt');
  await modal.getByRole('button', { name: 'Lager', exact: true }).click();
  await expect(lena).toBeChecked();
  await expect(uteBox).not.toBeChecked();
  await modal.getByRole('button', { name: 'Lager', exact: true }).click();
  await expect(lena).not.toBeChecked();
  await uteBox.check();
  await modal.locator('#bf-von').dispatchEvent('change');
  await expect(modal.locator('#bf-vorschau-text')).toContainText('1 Mitarbeiter');

  await modal.getByRole('button', { name: 'Erstellen' }).click();
  await expect(modal).toHaveCount(0);
  const zeile = page.locator('#betriebsferien-container tr').filter({ hasText: 'E2E Betriebsferien' });
  await expect(zeile).toContainText('1 MA');
  await expect(zeile).toContainText('Nein');

  await zeile.getByTitle('Bearbeiten').click();
  await expect(modal).toBeVisible();
  await expect(modal).toContainText('Betriebsferien bearbeiten');
  await expect(modal.locator('#bf-bezeichnung')).toHaveValue('E2E Betriebsferien');
  await expect(modal.locator(`.bf-ma-checkbox[value="${MA_ID}"]`)).toBeChecked();
  await modal.locator('#bf-bezeichnung').fill('E2E Betriebsferien geändert');
  await modal.getByRole('button', { name: 'Speichern' }).click();
  await expect(modal).toHaveCount(0);
  const geaendert = page.locator('#betriebsferien-container tr').filter({ hasText: 'E2E Betriebsferien geändert' });
  await expect(geaendert).toBeVisible();
  const liste = await apiGet(admin, '/company-holidays');
  const bf = liste.find((b) => b.label === 'E2E Betriebsferien geändert');
  expect(bf.start_date).toBe(date(von));
  expect(Number(bf.deducts_leave)).toBe(0);
  expect(Number(bf.applies_to_all)).toBe(0);

  // Abbrechen schließt den Dialog
  await page.getByRole('button', { name: '+ Neue Betriebsferien' }).click();
  await expect(modal).toBeVisible();
  await modal.getByRole('button', { name: 'Abbrechen' }).click();
  await expect(modal).toHaveCount(0);

  await geaendert.getByTitle('Löschen').click();
  await bestaetigen(page);
  await expect(geaendert).toHaveCount(0);
});

test('Betriebsferien mit Urlaubsabzug warnen vor Urlaubskonten im Minus', async ({ page }) => {
  // Eigene Mitarbeiterin mit 2 Tagen Anspruch, sonst ohne Buchungen
  const KNAPP = { id: 'ma-e2e-knapp', name: 'Karla Knapp' };
  await apiPost(admin, '/employees', {
    ...KNAPP, weekly_hours: 40, area_ids: ['b-kasse'], work_days: [1, 2, 3, 4, 5], work_days_strict: 1,
    annual_leave_days: 2, skip_user_creation: true,
  });
  const von = montag(34);
  const bis = plusTage(von, 4);

  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page, 'betriebsferien');
  await page.getByRole('button', { name: '+ Neue Betriebsferien' }).click();
  const modal = page.locator('#betriebsferien-modal');
  await modal.locator('#bf-bezeichnung').fill('E2E Abzug ins Minus');
  await modal.locator('#bf-von').fill(date(von));
  await modal.locator('#bf-bis').fill(date(bis));
  await modal.locator('#bf-gilt-alle').uncheck();
  await modal.locator(`.bf-ma-checkbox[value="${KNAPP.id}"]`).check();

  // Vorschau: fünf Tage Abzug bei zwei Tagen Anspruch; liegen die Betriebsferien
  // im nächsten Jahr, kommen die zwei ungenutzten Tage des laufenden als Übertrag dazu
  const minus = modal.getByRole('alert');
  const fehlt = von.getFullYear() > JAHR ? 1 : 3;
  const zeile = `Karla Knapp: Urlaubskonto ${von.getFullYear()} um ${fehlt} Tag(e) überzogen`;
  await expect(minus).toContainText(zeile);
  await expect(modal.getByRole('status')).toContainText('1 Mitarbeiter');
  await modal.locator('#bf-zieht-urlaub').uncheck();
  await expect(minus).toBeHidden();
  await modal.locator('#bf-zieht-urlaub').check();
  await expect(minus).toContainText(zeile);

  // Speichern fragt nach; Nein speichert nichts
  const warnung = page.locator('#custom-warning');
  await modal.getByRole('button', { name: 'Erstellen' }).click();
  await expect(warnung.locator('#custom-warning-list')).toContainText(zeile);
  await page.locator('#custom-warning-cancel').click();
  await expect(modal).toBeVisible();
  expect((await apiGet(admin, '/company-holidays')).some((b) => b.label === 'E2E Abzug ins Minus')).toBe(false);

  await modal.getByRole('button', { name: 'Erstellen' }).click();
  await page.locator('#custom-warning-ok').click();
  await expect(modal).toHaveCount(0);
  const bf = (await apiGet(admin, '/company-holidays')).find((b) => b.label === 'E2E Abzug ins Minus');
  expect(Number(bf.deducts_leave)).toBe(1);

  await apiDelete(admin, `/company-holidays/${bf.id}`);
});

test('Einstellungen werden vollständig gespeichert', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page, 'einstellungen');

  const formular = page.locator('#urlaub-einstellungen-form');
  await expect(formular.locator('[name="carry_over_expiry_months"]')).toHaveValue('3');
  // Vergangene Jahre bleiben fest: der Hinweis steht beim Resturlaub
  await expect(formular).toContainText('Für die abgeschlossenen Jahre werden die bisherigen Regeln gesichert und gelten dort weiter, auch für nachträgliche Buchungen.');
  await expect(formular).toContainText('Der Anspruch des laufenden Jahres folgt sofort der neuen Regel (außer er ist von Hand angepasst); Verfallsmodus und Verfallsfrist gelten ab dem Übertrag ins nächste Jahr, der Übertrag ins laufende Jahr verfällt noch nach der bisherigen Regel.');

  // Antragsfrist schaltet ihre Felder frei
  const frist = formular.locator('#antrag-deadline-aktiv');
  const fristTag = formular.locator('[name="request_deadline_day"]');
  await frist.uncheck();
  await expect(fristTag).toBeDisabled();
  await frist.check();
  await expect(fristTag).toBeEnabled();

  await formular.locator('[name="carry_over_expiry_months"]').fill('5');
  // Own requests: only admins by default
  const eigene = formular.getByLabel('Eigene Anträge und das eigene Urlaubskonto bearbeiten:');
  await expect(eigene).toHaveValue('admins');
  await eigene.selectOption('nobody');
  const genehmigung = formular.locator('[name="mail_on_approval"]');
  const vorher = await genehmigung.isChecked();
  await genehmigung.setChecked(!vorher);

  // Die Speicherung wird abgefangen: globale Einstellungen anderer Specs bleiben unberührt
  const gesendet = [];
  await page.route('**/api.php/settings/leave', async (route) => {
    if (route.request().method() !== 'PUT') return route.continue();
    const daten = route.request().postDataJSON();
    gesendet.push(daten);
    // Ab dem dritten Speichern ändern sich gespeicherte Ansprüche: erst nach Bestätigung
    if (gesendet.length > 2 && !daten.confirm_entitlements) {
      return route.fulfill({ status: 409, contentType: 'application/json', body: JSON.stringify({ error: {
        code: 'entitlements_change', message: 'Anspruch ändert sich', count: 3, year: JAHR } }) });
    }
    // Beim zweiten Speichern meldet der Server die für abgeschlossene Jahre gesicherten Regeln
    const gesichert = gesendet.length === 2 ? [JAHR - 3, JAHR - 2, JAHR - 1] : [];
    return route.fulfill({ status: 200, contentType: 'application/json',
      body: JSON.stringify({ data: { recalculated: 0, rules_kept_years: gesichert, entitlements_updated: gesendet.length > 2 ? 3 : 0 } }) });
  });

  // Ohne Berechnungstag wird nicht gespeichert
  const tage = formular.locator('[name^="berechnungstag_"]');
  const angehakt = [];
  for (let i = 0; i < await tage.count(); i++) {
    if (await tage.nth(i).isChecked()) {
      angehakt.push(i);
      await tage.nth(i).uncheck();
    }
  }
  await formular.getByRole('button', { name: 'Speichern' }).click();
  await meldung(page, 'Mindestens ein Berechnungstag');
  expect(gesendet).toHaveLength(0);
  for (const i of angehakt) await tage.nth(i).check();

  await formular.getByRole('button', { name: 'Speichern' }).click();
  await meldung(page, 'Einstellungen gespeichert');
  expect(gesendet).toHaveLength(1);
  const daten = gesendet[0];
  expect(daten.carry_over_expiry_months).toBe('5');
  expect(daten.mail_on_approval).toBe(vorher ? '0' : '1');
  expect(daten.request_deadline_enabled).toBe('1');
  expect(daten.counted_weekdays.split(',').length).toBe(angehakt.length);
  expect(daten.auto_approve).toMatch(/^[01]$/);
  expect(daten.self_approval).toBe('nobody');

  await formular.getByRole('button', { name: 'Speichern' }).click();
  await meldung(page, `Für die abgeschlossenen Jahre bis ${JAHR - 1} gelten weiter die bisherigen Regeln.`);

  // Ändern sich gespeicherte Ansprüche, fragt die Oberfläche vorher; Abbrechen speichert nichts
  const rueckfrage = page.locator('#custom-confirm');
  await formular.getByRole('button', { name: 'Speichern' }).click();
  await expect(rueckfrage).toHaveClass(/active/);
  await expect(rueckfrage).toContainText(
    `Damit ändert sich der Urlaubsanspruch von 3 Konten im laufenden Jahr (${JAHR}) und danach. Fortfahren?`);
  await page.locator('#custom-confirm-cancel').click();
  await expect(rueckfrage).not.toHaveClass(/active/);
  expect(gesendet).toHaveLength(3);

  await formular.getByRole('button', { name: 'Speichern' }).click();
  await page.locator('#custom-confirm-ok').click();
  await meldung(page, 'Einstellungen gespeichert. Der Urlaubsanspruch von 3 Konten folgt jetzt der neuen Regel.');
  expect(gesendet).toHaveLength(5);
  expect(gesendet[4].confirm_entitlements).toBe(true);
  expect(gesendet[4].carry_over_expiry_months).toBe('5');
});

test('Festgeschriebene Überträge sind in der Kontingentliste gekennzeichnet', async ({ page }) => {
  // Die Liste wird abgefangen: ein bei der Datenbereinigung festgeschriebener Übertrag, ohne die Konten der anderen Specs zu ändern
  await page.route(`**/api.php/leave/admin/allowances?year=${JAHR}`, async (route) => {
    const antwort = await route.fetch();
    const inhalt = await antwort.json();
    for (const k of inhalt.data) {
      if (k.employee_id === MA_ID && k.absence_type_id === 'vacation') {
        Object.assign(k, { carry_over_manual: 1, carry_over_frozen: 1 });
      }
    }
    return route.fulfill({ response: antwort, json: inhalt });
  });
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page, 'kontingente');

  // Nur Utes Urlaubskonto ist festgeschrieben
  const hinweis = page.locator('#kontingente-container .uebertrag-hinweis').filter({ hasText: 'festgeschrieben' });
  await expect(hinweis).toHaveCount(1);
  await expect(hinweis).toHaveAttribute('title', /Festgeschrieben bei der Datenbereinigung/);
});

test('Abwesenheitstyp anlegen, umschalten, bearbeiten und löschen', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page, 'einstellungen');

  const modal = page.locator('#modal-edit-abwesenheitstyp');
  await page.getByRole('button', { name: '+ Neuer Typ' }).click();
  await expect(modal).toBeVisible();
  await expect(page.locator('#modal-typ-title')).toHaveText('Neuen Abwesenheitstyp erstellen');
  await page.locator('#typ-name').fill('E2E Bildungsurlaub');
  await page.locator('#typ-vorlaufzeit').fill('3');
  await modal.getByRole('button', { name: 'Speichern' }).click();
  await expect(modal).toBeHidden();

  const zeile = page.locator('#abwesenheitstypen-list tr').filter({ hasText: 'E2E Bildungsurlaub' });
  await expect(zeile).toContainText('Aktiv');
  const typ = async () => (await apiGet(admin, '/leave/admin/absence-types')).find((t) => t.name === 'E2E Bildungsurlaub');
  expect(Number((await typ()).lead_time_days)).toBe(3);
  expect(Number((await typ()).requestable_by_employee)).toBe(1);

  await zeile.getByRole('button', { name: /Aktiv/ }).click();
  await expect(zeile).toContainText('Inaktiv');
  expect(Number((await typ()).requestable_by_employee)).toBe(0);

  await zeile.getByTitle('Bearbeiten').click();
  await expect(modal).toBeVisible();
  await expect(page.locator('#modal-typ-title')).toHaveText('E2E Bildungsurlaub bearbeiten');
  await expect(page.locator('#typ-name')).toBeDisabled();
  await page.locator('#typ-vorlaufzeit').fill('5');
  await modal.getByRole('button', { name: 'Speichern' }).click();
  await expect(modal).toBeHidden();
  await expect.poll(async () => Number((await typ()).lead_time_days)).toBe(5);

  await zeile.getByTitle('Bearbeiten').click();
  await expect(modal).toBeVisible();
  await modal.getByRole('button', { name: 'Abbrechen' }).click();
  await expect(modal).toBeHidden();
  await expect(page.locator('#typ-name')).toBeEnabled();

  await zeile.getByTitle('Löschen').click();
  await bestaetigen(page);
  await expect(zeile).toHaveCount(0);
  expect(await typ()).toBeUndefined();
});

test('Sonderurlaub-Grund anlegen, bearbeiten und löschen', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page, 'einstellungen');

  const modal = page.locator('#modal-edit-sonderurlaub-grund');
  await page.getByRole('button', { name: '+ Neuer Grund' }).click();
  await expect(modal).toBeVisible();
  await expect(page.locator('#modal-grund-title')).toHaveText('Neuen Sonderurlaub-Grund erstellen');
  await page.locator('#grund-bezeichnung').fill('E2E Fernumzug');
  await page.locator('#grund-tage').fill('2');
  await modal.getByRole('button', { name: 'Speichern' }).click();
  await expect(modal).toBeHidden();

  const zeile = page.locator('#sonderurlaub-gruende-list tr').filter({ hasText: 'E2E Fernumzug' });
  await expect(zeile).toContainText('2');
  const grund = async () => (await apiGet(admin, '/leave/admin/special-leave-reasons')).find((g) => g.label === 'E2E Fernumzug');
  expect(Number((await grund()).days)).toBe(2);

  await zeile.getByTitle('Bearbeiten').click();
  await expect(modal).toBeVisible();
  await expect(page.locator('#modal-grund-title')).toHaveText('E2E Fernumzug bearbeiten');
  await expect(page.locator('#grund-tage')).toHaveValue('2');
  await page.locator('#grund-tage').fill('3');
  await page.locator('#grund-aktiv').uncheck();
  await modal.getByRole('button', { name: 'Speichern' }).click();
  await expect(modal).toBeHidden();
  await expect.poll(async () => Number((await grund()).days)).toBe(3);
  expect(Number((await grund()).active)).toBe(0);

  await zeile.getByTitle('Bearbeiten').click();
  await expect(modal).toBeVisible();
  await modal.getByRole('button', { name: 'Abbrechen' }).click();
  await expect(modal).toBeHidden();

  await zeile.getByTitle('Löschen').click();
  await bestaetigen(page);
  await expect(zeile).toHaveCount(0);
  expect(await grund()).toBeUndefined();
});

test('Urlaubsverwaltung zeigt nur, was die Rolle nutzen darf', async ({ page }) => {
  const reiter = (name) => page.locator(`.urlaub-tab-btn[data-urlaub-tab="${name}"]`);

  await anmelden(page, 'urlaubsverwalter');
  await expect(reiter('antraege')).toBeVisible();
  await expect(reiter('betriebsferien')).toBeHidden();
  await reiter('kontingente').click();
  await expect(page.locator('#btn-kontingent-konsistenz')).toBeHidden();
  await reiter('einstellungen').click();
  await expect(page.locator('#urlaub-einstellungen-form')).toBeHidden();
  await expect(page.locator('#btn-neuer-typ')).toBeHidden();
  await expect(page.locator('#abwesenheitstypen-list [data-action="typ-bearbeiten"]').first()).toBeAttached();
  await expect(page.locator('#abwesenheitstypen-list [data-action="typ-bearbeiten"]').first()).toBeHidden();
  await expect(page.locator('#abwesenheitstypen-list [data-action="typ-beantragbar"]').first()).toBeDisabled();

  await anmelden(page, 'planer');
  await oeffneTab(page, 'urlaub-admin');
  await expect(reiter('betriebsferien')).toBeVisible();
  await reiter('einstellungen').click();
  await expect(page.locator('#urlaub-einstellungen-form')).toBeHidden();
  await expect(page.locator('#btn-neuer-typ')).toBeVisible();
  await expect(page.locator('#abwesenheitstypen-list [data-action="typ-bearbeiten"]').first()).toBeVisible();
});
