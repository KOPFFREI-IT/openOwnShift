// @ts-check
/**
 * Stile der Planungsoberfläche: Jede verwendete CSS-Variable hat einen Wert.
 */
const { test, expect } = require('@playwright/test');
const { loginAsAdmin, oeffneTab } = require('./helpers');

test('Alle CSS-Variablen ohne Ersatzwert sind in der Planung definiert', async ({ page }) => {
  await loginAsAdmin(page);
  await oeffneTab(page, 'email');

  const fehlend = await page.evaluate(() => {
    const texte = [];
    for (const blatt of document.styleSheets) {
      for (const regel of blatt.cssRules) texte.push(regel.cssText);
    }
    document.querySelectorAll('[style]').forEach(el => texte.push(el.getAttribute('style')));

    const wurzel = window.getComputedStyle(document.documentElement);
    const namen = new Set();
    for (const text of texte) {
      for (const [, name] of text.matchAll(/var\(\s*(--[\w-]+)\s*\)/g)) namen.add(name);
    }
    return [...namen].filter(name => wurzel.getPropertyValue(name).trim() === '').sort();
  });

  expect(fehlend).toEqual([]);
});
