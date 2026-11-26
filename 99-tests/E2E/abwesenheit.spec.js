// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, apiGet, date, isoWoche, montag, oeffneTab, plusTage, schichtKarte } = require('./helpers');

/**
 * Abwesenheiten: Eine eingetragene Krankmeldung macht die Mitarbeiterin für
 * die Planung an diesem Tag unverfügbar.
 */

// Dienstag der nächsten Woche (andere Specs planen Montag und Mittwoch)
const TAG = plusTage(montag(1), 1);
const WOCHE = isoWoche(TAG);

test('Krank gemeldete Mitarbeiterin kann an dem Tag nicht eingeplant werden', async ({ page }) => {
  const token = await anmelden(page, 'admin');

  await page.locator('[data-tab="abwesenheiten"]').first().click();
  await page.locator('#add-abwesenheit').click();
  const formular = page.locator('#modal-abwesenheit');
  await expect(formular.locator('#input-abw-mitarbeiter option', { hasText: 'Sara Springer' })).toBeAttached();
  await formular.locator('#input-abw-mitarbeiter').selectOption({ label: 'Sara Springer' });
  await formular.locator('#input-abw-typ').selectOption('sick');
  await formular.locator('#input-abw-von').fill(date(TAG));
  await formular.locator('#input-abw-bis').fill(date(TAG));
  await formular.locator('#input-abw-notiz').fill('Grippe');
  await formular.locator('button[type="submit"]').click();
  await expect(formular).toBeHidden();

  const abwesenheiten = await apiGet(token, `/absences/week/${WOCHE.year}/${WOCHE.week}`);
  expect(JSON.stringify(abwesenheiten)).toContain('ma-sara');

  await page.locator('[data-tab="smartshifts"]').first().click();
  const schicht = await schichtKarte(page, TAG, 'Frühschicht');

  // Die Stundenübersicht zieht den Krankheitstag vom Wochen-Soll ab (30 h, 6 h pro Tag)
  await expect(page.locator('.hours-sidebar-item[data-employee-id="ma-sara"] .hours-sidebar-item-hours').first()).toHaveText('Woche: 0.0/24h');
  const auswahl = schicht.locator('select.team-select[data-slot="0"]');
  const sara = auswahl.locator('option[value="ma-sara"]');
  await expect(sara).toHaveClass(/option-blocked/);

  // Bei bewusster Auswahl verweigert die Planung die Zuweisung und nennt den Grund
  await auswahl.selectOption('ma-sara');
  await expect(page.locator('#custom-error-title')).toHaveText('Sara Springer kann nicht eingeteilt werden');
  await expect(page.locator('#custom-error-list')).toContainText('Abwesend');
  await page.locator('#custom-error-ok').click();
  await expect(auswahl).toHaveValue('');
  await expect(schicht.locator('.cell-besetzung')).toHaveText('MA: 0/2');
  const plan = await apiGet(token, `/assignments/${WOCHE.year}/${WOCHE.week}`);
  expect(plan.assignments['ma-sara'] ?? []).toEqual([]);
});

test('Filter der Abwesenheiten bleibt nach einem Reiterwechsel sichtbar gewählt', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneTab(page, 'abwesenheiten');
  const filter = page.locator('#filter-abwesenheit-mitarbeiter');
  await filter.selectOption({ label: 'Sara Springer' });
  await expect(page.locator('#abwesenheiten-list')).toContainText('Sara Springer');

  await oeffneTab(page, 'mitarbeiter');
  await oeffneTab(page, 'abwesenheiten');
  await expect(filter).toHaveValue('ma-sara');
  await expect(page.locator('#abwesenheiten-list')).toContainText('Sara Springer');
});
