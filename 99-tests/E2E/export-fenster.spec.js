// @ts-check
/**
 * PDF-Exporte der Planung öffnen ihr Fenster noch im Klick, bevor das
 * Export-Token da ist; sonst blockieren Safari und Firefox das Fenster.
 */
const { test, expect } = require('@playwright/test');
const { loginAsPlaner, meldung } = require('./helpers');

async function exportKlicken(page) {
  await expect(page.locator('#smartshifts-day-list .day-item.active')).toBeVisible();
  await page.locator('#export-dropdown-btn').click();
  await page.getByRole('button', { name: 'PDF: Mitarbeiter' }).click();
}

test('Das Exportfenster öffnet sich vor der Antwort auf das Token', async ({ page }) => {
  let tokenFreigeben;
  const tokenGebremst = new Promise((resolve) => { tokenFreigeben = resolve; });
  await page.route('**/api.php/export-token', async (route) => {
    await tokenGebremst;
    await route.continue();
  });
  await loginAsPlaner(page);

  const fensterOffen = page.waitForEvent('popup', { timeout: 5000 });
  await exportKlicken(page);
  const fenster = await fensterOffen;

  tokenFreigeben();
  await expect(fenster).toHaveURL(/\/api\.php\/export\/employees\/\d+\/\d+\?show_names=\d&show_colors=\d&token=[0-9a-f]+$/);
});

test('Scheitert das Token, schließt sich das Exportfenster und der Grund erscheint', async ({ page }) => {
  await page.route('**/api.php/export-token', (route) => route.fulfill({ status: 403, json: { error: { code: 'forbidden', message: 'Export für diese Woche nicht erlaubt' } } }));
  await loginAsPlaner(page);

  const fensterOffen = page.waitForEvent('popup');
  await exportKlicken(page);
  const fenster = await fensterOffen;

  await expect.poll(() => fenster.isClosed()).toBe(true);
  await meldung(page, 'Export für diese Woche nicht erlaubt');
});
