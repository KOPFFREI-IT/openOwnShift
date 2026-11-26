// @ts-check
/**
 * Filterleiste der Planung: Trefferzahl je Filter, Filter ohne Treffer sind nicht wählbar.
 */
const { test, expect } = require('@playwright/test');
const { loginAsAdmin } = require('./helpers');

test('Filter zeigen ihre Trefferzahl, ohne Treffer sind sie nicht wählbar', async ({ page }) => {
  await loginAsAdmin(page);
  // Die Testdaten planen nur Mo-Fr; am Wochenende öffnet die Planung einen leeren Tag
  await page.getByRole('button', { name: /^Mo, / }).click();
  await expect(page.locator('#smartshifts-container .shift-cell').first()).toBeVisible();

  for (const id of ['smartshifts-filter-unterbesetzt', 'smartshifts-filter-ohne-lead', 'smartshifts-filter-konflikt']) {
    const checkbox = page.locator(`#${id}`);
    const label = page.locator('label', { has: checkbox });
    const text = await label.locator('span').textContent();
    const treffer = Number(/\((\d+)\)/.exec(text || '')?.[1]);
    expect(Number.isInteger(treffer), `${id}: ${text}`).toBe(true);
    if (treffer === 0) {
      await expect(checkbox).toBeDisabled();
      await expect(label).toHaveClass(/filter-leer/);
    } else {
      await expect(checkbox).toBeEnabled();
      await expect(label).not.toHaveClass(/filter-leer/);
    }
  }
});
