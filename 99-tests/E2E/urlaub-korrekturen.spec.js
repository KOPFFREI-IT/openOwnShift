// @ts-check
const { test, expect } = require('@playwright/test');
const {
  anmelden, apiPost, apiGet, bestaetigen, date, getAuthToken, isoWoche, LOGINS, meldung, montag, oeffneTab, plusTage,
} = require('./helpers');

/**
 * Urlaub und Abwesenheiten: Antragsdialog und Wochenansicht im Portal,
 * Konflikte bei schon entschiedenen Anträgen, Verwaltungsdialoge. Die Abläufe
 * planen in den Wochen 46 bis 49 ab heute und in der vierten Woche vor heute,
 * die keine andere Spec nutzt.
 */

test.describe.configure({ mode: 'serial' });

async function oeffneAntragsdialog(page) {
  await page.getByRole('button', { name: 'Urlaub', exact: true }).first().click();
  await expect(page.getByText(/von [\d,]+ Tagen noch beantragbar/).first()).toBeVisible();
  await page.locator('#btn-urlaub-beantragen').click();
  await expect(page.locator('#modal-urlaubsantrag')).toBeVisible();
  await page.locator('#urlaub-typ').selectOption('vacation');
}

async function setzeZeitraum(page, von, bis) {
  await page.locator('#urlaub-von').evaluate((e, d) => e._flatpickr.setDate(d, true), date(von));
  await page.locator('#urlaub-bis').evaluate((e, d) => e._flatpickr.setDate(d, true), date(bis));
}

test('Portal: Ein einzelner Tag bietet nur einen halben Tag an', async ({ page }) => {
  const tag = plusTage(montag(46), 1);
  await anmelden(page, 'mitarbeiter');
  await oeffneAntragsdialog(page);

  await setzeZeitraum(page, tag, tag);
  await expect(page.locator('#urlaub-halb-start-text')).toHaveText('Nur ein halber Tag');
  await expect(page.locator('#urlaub-halb-ende-label')).toBeHidden();
  await page.locator('#urlaub-halb-start').check();
  await expect(page.locator('#urlaub-check-result')).toContainText('0,5 Arbeitstage');

  // Über zwei Tage wieder je ein Haken für den ersten und den letzten Tag
  await setzeZeitraum(page, tag, plusTage(tag, 1));
  await expect(page.locator('#urlaub-halb-start-text')).toHaveText('Erster Tag nur halb');
  await expect(page.locator('#urlaub-halb-ende-label')).toBeVisible();
});

test('Portal: Zurückziehen eines inzwischen entschiedenen Antrags meldet den Konflikt', async ({ page }) => {
  const tag = plusTage(montag(46), 3);
  const paula = await getAuthToken(LOGINS.mitarbeiter);
  // A type without allowance: Paula's leave account stays untouched (urlaub.spec checks it)
  const { id } = await apiPost(paula, '/leave/requests', {
    type_id: 'overtime', start_date: date(tag), end_date: date(tag), note: 'E2E Zurückziehen',
  });

  await anmelden(page, 'mitarbeiter');
  await page.getByRole('button', { name: 'Urlaub', exact: true }).first().click();
  const karte = page.locator('.urlaub-antrag-card').filter({ hasText: 'E2E Zurückziehen' });
  await expect(karte.getByRole('button', { name: 'Stornieren' })).toBeVisible();

  // Die Urlaubsverwaltung genehmigt, während das Portal offen ist
  await apiPost(await getAuthToken(LOGINS.urlaubsverwalter), `/leave/admin/requests/${id}/approve`);
  await karte.getByRole('button', { name: 'Stornieren' }).click();
  await bestaetigen(page);
  await meldung(page, 'inzwischen bearbeitet');

  // Die Liste ist neu geladen: genehmigt, kein Zurückziehen mehr
  await expect(karte).toContainText('Genehmigt');
  await expect(karte.getByRole('button', { name: 'Stornieren' })).toHaveCount(0);
  const antraege = await apiGet(paula, '/leave/requests/mine');
  expect(antraege.find((a) => a.id === id).status).toBe('approved');
});

test('Portal: Meine Schichten zeigen auch Abwesenheiten vergangener Wochen', async ({ page }) => {
  const tag = plusTage(montag(-4), 2);
  const woche = isoWoche(tag);
  const planer = await getAuthToken(LOGINS.planer);
  await apiPost(planer, '/absences', {
    employee_id: 'ma-paula', type_id: 'training', start_date: date(tag), end_date: date(tag), note: 'E2E vergangene Fortbildung',
  });
  await apiPost(planer, '/week-releases', { year: woche.year, week: woche.week });

  await anmelden(page, 'mitarbeiter');
  // Erst blättern, wenn das Portal die aktuelle Woche zeigt: Vorher hängen die Knöpfe noch an nichts
  const heute = isoWoche(new Date());
  await expect(page.locator('#week-display-text')).toHaveText(`KW ${heute.week} / ${heute.year}`);
  for (let i = 1; i <= 4; i++) {
    const ziel = isoWoche(plusTage(montag(-i), 2));
    await page.locator('#prev-week').click();
    await expect(page.locator('#week-display-text')).toHaveText(`KW ${ziel.week} / ${ziel.year}`);
  }
  await expect(page.locator('#shifts-container')).toContainText('E2E vergangene Fortbildung');
});

test('Portal: Der Monatsstunden-Hinweis nennt Vertrag, Abwesenheiten und Feiertage', async ({ page }) => {
  await page.route('**/api.php/portal/monthly-stats*', (route) => route.fulfill({
    json: { data: {
      days_in_month: 30, actual_hours: 120, target_hours: 133, contract_hours: 168, contract_hours_week: 40,
      working_day_count: 21, hours_per_day: 8, absence_hours: 19, holiday_hours: 16, utilization_percent: 90,
    } },
  }));
  await anmelden(page, 'mitarbeiter');

  const karte = page.locator('#month-stats-card');
  await expect(karte).toHaveAttribute('title', /− Feiertage: 16h/);
  await expect(karte).toHaveAttribute('title', /− Abwesend: 19h/);
  await expect(karte).toHaveAttribute('title', /Vertrag: 21 Arbeitstage × 8h = 168h/);
  await expect(karte).toHaveAttribute('title', /= Soll: 133h/);
});

async function oeffneUrlaubsverwaltung(page, reiter) {
  await oeffneTab(page, 'urlaub-admin');
  await page.locator(`[data-urlaub-tab="${reiter}"]`).click();
  await expect(page.locator(`[data-urlaub-content="${reiter}"]`)).toBeVisible();
}

test('Betriebsferien: Die Vorschau folgt einzelnen Haken der Mitarbeiterauswahl', async ({ page }) => {
  await anmelden(page, 'planer');
  await oeffneUrlaubsverwaltung(page, 'betriebsferien');
  await page.locator('#btn-neue-betriebsferien').click();
  const von = montag(47);
  await page.locator('#bf-von').fill(date(von));
  await page.locator('#bf-von').dispatchEvent('change');
  await page.locator('#bf-bis').fill(date(plusTage(von, 4)));
  await page.locator('#bf-bis').dispatchEvent('change');
  await page.locator('#bf-gilt-alle').uncheck();
  await expect(page.locator('#bf-vorschau-text')).toHaveText('Keine Mitarbeiter ausgewählt');

  await page.locator('.bf-ma-checkbox[value="ma-karl"]').check();
  await expect(page.locator('#bf-vorschau-text')).toHaveText('1 Mitarbeiter × Ø 5 Tage = 5 Tage gesamt');
  await page.locator('.bf-ma-checkbox[value="ma-tim"]').check();
  await expect(page.locator('#bf-vorschau-text')).toHaveText('2 Mitarbeiter × Ø 4 Tage = 8 Tage gesamt');
  await page.locator('#betriebsferien-modal [data-action="abbrechen"]').click();
});

test('Betriebsferien: Ein Fehler der Vorschau wird angezeigt statt sie auszublenden', async ({ page }) => {
  await anmelden(page, 'planer');
  await oeffneUrlaubsverwaltung(page, 'betriebsferien');
  await page.locator('#btn-neue-betriebsferien').click();
  const von = montag(47);
  await page.locator('#bf-von').fill(date(von));
  await page.locator('#bf-von').dispatchEvent('change');
  await page.locator('#bf-bis').fill(date(plusTage(von, 4)));
  await page.locator('#bf-bis').dispatchEvent('change');
  await expect(page.locator('#bf-vorschau-text')).toContainText('Tage gesamt');

  // Länger als 366 Tage: der Server lehnt ab, die Vorschau nennt den Grund
  await page.locator('#bf-bis').fill(date(plusTage(von, 400)));
  await page.locator('#bf-bis').dispatchEvent('change');
  await expect(page.locator('#bf-vorschau')).toBeVisible();
  await expect(page.locator('#bf-vorschau-text')).toHaveText('Keine Vorschau: Betriebsferien dürfen höchstens 366 Tage lang sein');
  await page.locator('#betriebsferien-modal [data-action="abbrechen"]').click();
});

test('Urlaubssperre für einen Bereich', async ({ page }) => {
  const admin = await anmelden(page, 'admin');
  await oeffneUrlaubsverwaltung(page, 'sperren');
  await page.getByRole('button', { name: '+ Neue Sperre' }).click();
  const modal = page.locator('.modal').filter({ hasText: 'Urlaubssperre erstellen' });
  const von = montag(48);
  await modal.locator('#sperre-von').fill(date(von));
  await modal.locator('#sperre-bis').fill(date(plusTage(von, 4)));
  await modal.locator('#sperre-bezeichnung').fill('E2E Inventur Lager');
  await modal.locator('#sperre-bereich').selectOption({ label: 'Lager' });
  await modal.getByRole('button', { name: 'Erstellen' }).click();
  await expect(modal).toHaveCount(0);

  await expect(page.locator('#sperren-container tr').filter({ hasText: 'E2E Inventur Lager' })).toContainText('Lager');
  const sperre = (await apiGet(admin, '/leave/admin/blackouts')).find((s) => s.label === 'E2E Inventur Lager');
  expect(sperre.area_id).toBe('b-lager');
});

test('Feiertage: Soll-Reduktion bleibt sichtbar, Import nur mit passender Vorschau', async ({ page }) => {
  await page.route('**/api.php/public-holidays/import-preview', async (route) => {
    const { year, state } = route.request().postDataJSON();
    await route.fulfill({ json: { data: {
      year, state, count_total: 2, count_new: 2,
      holidays: [
        { date: `${year}-08-08`, name: 'Augsburger Friedensfest', note: 'Nur im Stadtgebiet Augsburg gesetzlicher Feiertag.', already_exists: false },
        { date: `${year}-12-24`, name: 'E2E Feiertag', note: null, already_exists: false },
      ],
    } } });
  });
  await anmelden(page, 'admin');
  await oeffneTab(page, 'email');
  await page.locator('.settings-subtab[data-subtab="feiertage"]').click();

  // An Feiertagen wird gearbeitet (Standard): die Soll-Reduktion wirkt trotzdem und bleibt einstellbar
  await expect(page.locator('#config-feiertage-arbeit')).toBeChecked();
  await expect(page.locator('#config-feiertage-soll-reduzieren')).toBeVisible();

  await page.locator('#btn-feiertage-import').click();
  await page.locator('#btn-import-preview').click();
  const importieren = page.locator('#btn-import-execute');
  await expect(importieren).toBeVisible();
  // A holiday with a note from the API shows it and is not preselected
  await expect(page.locator('#import-preview-list')).toContainText('Gilt nur eingeschränkt, bitte prüfen: Nur im Stadtgebiet Augsburg');
  await expect(page.locator('.import-checkbox[data-name="Augsburger Friedensfest"]')).not.toBeChecked();
  await expect(page.locator('.import-checkbox[data-name="E2E Feiertag"]')).toBeChecked();
  await page.locator('#import-jahr').selectOption(String(new Date().getFullYear() + 1));
  await expect(importieren).toBeHidden();
  await page.locator('#import-bundesland').selectOption('BY');
  await page.locator('#btn-import-preview').click();
  await expect(importieren).toBeVisible();
  await page.locator('#import-bundesland').selectOption('');
  await expect(importieren).toBeHidden();
});

test('Feiertage: Der Bundesland-Wechsel nennt neu berechnete Abwesenheiten', async ({ page }) => {
  // Antwort des Servers nachgestellt: ein echter Wechsel änderte die Feiertage parallel laufender Specs
  await page.route('**/api.php/settings/shifts', (route) => (route.request().method() === 'PUT'
    ? route.fulfill({ json: { data: { recalculated: 2 } } })
    : route.continue()));
  await anmelden(page, 'admin');
  await oeffneTab(page, 'email');
  await page.locator('.settings-subtab[data-subtab="feiertage"]').click();
  await page.locator('#config-bundesland').selectOption('HH');
  await meldung(page, '2 Abwesenheit(en) wurden neu berechnet');
});

test('Abwesenheit eines inaktiven Mitarbeiters lässt sich bearbeiten', async ({ page }) => {
  const admin = await getAuthToken(LOGINS.admin);
  await apiPost(admin, '/employees', { id: 'ma-e2e-inaktiv', name: 'Ina Inaktiv', weekly_hours: 20, area_ids: ['b-kasse'], active: 0 });
  const tag = plusTage(montag(49), 1);
  await apiPost(admin, '/absences', {
    employee_id: 'ma-e2e-inaktiv', type_id: 'sick', start_date: date(tag), end_date: date(tag), note: 'E2E inaktiv',
  });

  await anmelden(page, 'admin');
  await oeffneTab(page, 'abwesenheiten');
  const zeile = page.locator('#abwesenheiten-list tr').filter({ hasText: 'E2E inaktiv' });
  await zeile.locator('button[title="Bearbeiten"]').click();
  const formular = page.locator('#modal-abwesenheit');
  await expect(formular.locator('#input-abw-mitarbeiter')).toHaveValue('ma-e2e-inaktiv');
  await expect(formular.locator('#input-abw-mitarbeiter option:checked')).toHaveText('Ina Inaktiv (inaktiv)');
  await formular.locator('#input-abw-notiz').fill('E2E inaktiv, Attest liegt vor');
  await formular.locator('button[type="submit"]').click();
  await expect(formular).toBeHidden();

  const abwesenheit = (await apiGet(admin, '/absences')).find((a) => a.employee_id === 'ma-e2e-inaktiv');
  expect(abwesenheit.note).toBe('E2E inaktiv, Attest liegt vor');
});
