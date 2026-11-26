// @ts-check
/**
 * Datumstexte der API ('YYYY-MM-DD') gelten im Browser als Ortsdatum, auch
 * westlich von UTC, wo new Date('YYYY-MM-DD') auf den Vortag fällt.
 */
const { test, expect } = require('@playwright/test');

test.use({ timezoneId: 'America/New_York' });

const UTILS = '/js/core/utils.js';

test('Wochentag eines Datumstexts westlich von UTC', async ({ page }) => {
  await page.goto('/login.html');
  const tage = await page.evaluate(async (modul) => {
    const { getWeekdayNameFromDate } = await import(modul);
    return [
      getWeekdayNameFromDate('2026-10-12'),
      getWeekdayNameFromDate('12.10.2026'),
      getWeekdayNameFromDate('2026-10-18'),
      getWeekdayNameFromDate(new Date(2026, 9, 14)),
    ];
  }, UTILS);
  expect(tage).toEqual(['Montag', 'Montag', 'Sonntag', 'Mittwoch']);
});
