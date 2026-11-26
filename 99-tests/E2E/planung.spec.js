// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, apiGet, bestaetigen, date, isoWoche, montag, schichtKarte } = require('./helpers');

/**
 * Schichtplanung: Mitarbeiter zuweisen und entfernen, Woche freigeben.
 * Geplant wird in der nächsten Woche (Testdaten: Frühschicht Kasse, Mo-Fr).
 */

const MONTAG = montag(1);
const WOCHE = isoWoche(MONTAG);

/** Zuweisungen am Montag als "employee_id@shift_id" */
async function zuweisungen(token) {
  const plan = await apiGet(token, `/assignments/${WOCHE.year}/${WOCHE.week}`);
  return Object.entries(plan.assignments).flatMap(([ma, eintraege]) =>
    eintraege.filter((e) => e.date === date(MONTAG)).map((e) => `${ma}@${e.shift_id}`));
}

test.describe.configure({ mode: 'serial' });

test('Planer weist eine Mitarbeiterin zu und entfernt sie wieder', async ({ page }) => {
  const token = await anmelden(page, 'planer');
  const schicht = await schichtKarte(page, MONTAG, 'Frühschicht');
  await expect(schicht.locator('.cell-besetzung')).toHaveText('MA: 0/2');

  await schicht.locator('select.team-select[data-slot="0"]').selectOption({ label: 'Paula Portal' });

  await expect(schicht.locator('.cell-besetzung')).toHaveText('MA: 1/2');
  await expect.poll(async () => (await zuweisungen(token)).some((z) => z.startsWith('ma-paula@'))).toBe(true);

  await schicht.locator('.btn-remove-assignment').first().click();
  await bestaetigen(page);

  await expect(schicht.locator('.cell-besetzung')).toHaveText('MA: 0/2');
  await expect.poll(async () => (await zuweisungen(token)).some((z) => z.startsWith('ma-paula@'))).toBe(false);
});

test('Mitarbeiterin sieht ihre Schicht erst nach der Freigabe der Woche', async ({ page, browser }) => {
  const token = await anmelden(page, 'planer');
  const schicht = await schichtKarte(page, MONTAG, 'Frühschicht');
  await schicht.locator('select.team-select[data-slot="0"]').selectOption({ label: 'Paula Portal' });
  await expect(schicht.locator('.cell-besetzung')).toHaveText('MA: 1/2');

  const portal = await browser.newPage();
  const paulaToken = await anmelden(portal, 'mitarbeiter');
  const eigeneSchichten = async () =>
    (await apiGet(paulaToken, `/portal/shifts?year=${WOCHE.year}&week=${WOCHE.week}`)).shifts
      .filter((s) => s.date === date(MONTAG)).length;
  expect(await eigeneSchichten()).toBe(0);

  await page.locator('#kw-release-btn').click();
  // Vor der Freigabe warnt die App vor unvollständig besetzten Schichten
  const freigeben = page.locator('#confirm-release-dialog');
  await expect(page.getByText(/Frühschicht \(1\/2 besetzt\)/).first()).toBeVisible();
  await freigeben.click();

  await expect.poll(async () => (await apiGet(token, `/week-releases/check/${WOCHE.year}/${WOCHE.week}`)).released).toBe(true);
  expect(await eigeneSchichten()).toBe(1);
  await portal.close();
});
