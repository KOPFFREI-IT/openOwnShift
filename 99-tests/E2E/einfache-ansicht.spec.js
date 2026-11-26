// @ts-check
/**
 * Einfache Ansicht (Einstellung system.simple_mode).
 * Die Einstellung gilt für alle; damit parallel laufende Specs nichts davon
 * merken, setzt der Test sie nur in der Antwort von settings/branding.
 */
const { test, expect } = require('@playwright/test');
const { loginAsAdmin, loginAsMitarbeiter } = require('./helpers');

async function einfacheAnsicht(page) {
  await page.route('**/api.php/settings/branding', async (route) => {
    if (route.request().method() !== 'GET') return route.continue();
    try {
      const antwort = await route.fetch();
      const { data } = await antwort.json();
      await route.fulfill({ response: antwort, json: { data: { ...data, simple_mode: true } } });
    } catch {
      // Die Seite hat inzwischen weiternavigiert (Anmeldeseite -> App); die Anfrage ist verworfen
    }
  });
}

test('Einfache Ansicht blendet Reiter und Planungsfunktionen aus', async ({ page }) => {
  await einfacheAnsicht(page);
  await loginAsAdmin(page);

  await expect(page.locator('.nav-btn[data-tab="smartshifts"]')).toBeVisible();
  await expect(page.locator('.nav-btn[data-tab="mitarbeiter"]')).toBeVisible();
  for (const tab of ['berichte', 'abwesenheiten', 'urlaub-admin', 'regeln', 'kommunikation']) {
    await expect(page.locator(`.nav-btn[data-tab="${tab}"]`)).toBeHidden();
  }
  await expect(page.locator('#btn-auto-assignment')).toBeHidden();
  await expect(page.locator('#smartshifts-filter-konflikt')).toBeHidden();
  await expect(page.locator('#smartshifts-filter-unterbesetzt')).toBeAttached();
});

test('Ohne einfache Ansicht bleiben alle Reiter sichtbar', async ({ page }) => {
  await loginAsAdmin(page);
  for (const tab of ['berichte', 'abwesenheiten', 'urlaub-admin', 'regeln', 'kommunikation']) {
    await expect(page.locator(`.nav-btn[data-tab="${tab}"]`)).toBeVisible();
  }
  await expect(page.locator('#btn-auto-assignment')).toBeVisible();
});

test('Einfache Ansicht im Portal: nur Schichten, Dienstplan und Profil', async ({ page }) => {
  await einfacheAnsicht(page);
  await loginAsMitarbeiter(page);

  const reiter = page.locator('.header-nav .nav-tab');
  await expect(reiter.filter({ hasText: 'Meine Schichten' })).toBeVisible();
  await expect(reiter.filter({ hasText: 'Urlaub' })).toBeHidden();
  await expect(reiter.filter({ hasText: 'Abwesenheiten' })).toBeHidden();
  await expect(page.locator('#month-stats-card')).toBeHidden();
});
