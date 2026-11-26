// @ts-check
/**
 * Hinweise und Rückfragen aus ui/dialogs.js: Tasten und Fokus, wenn Dialoge
 * übereinanderliegen.
 */
const { test, expect } = require('@playwright/test');
const { loginAsAdmin } = require('./helpers');

// Das Modul lädt die Seite selbst; der Pfad gilt dort, nicht im Test
const DIALOGE = '/js/ui/dialogs.js';

test.describe('Dialoge', () => {
  test.beforeEach(async ({ page }) => {
    await loginAsAdmin(page);
    await expect(page.locator('#tab-smartshifts')).toBeVisible();
  });

  test('Enter schließt eine Meldung über einer Rückfrage, ohne die Rückfrage zu bestätigen', async ({ page }) => {
    await page.locator('#logout-btn').focus();
    await page.evaluate(async (modul) => {
      const dialoge = await import(modul);
      window.rueckfrage = 'offen';
      dialoge.showConfirm('Wirklich entfernen?').then((ok) => { window.rueckfrage = ok; });
      dialoge.showAlert('Meldung darüber');
    }, DIALOGE);
    await expect(page.locator('#custom-alert')).toHaveClass(/active/);
    await expect(page.locator('#custom-alert-ok')).toBeFocused();

    await page.keyboard.press('Enter');
    await expect(page.locator('#custom-alert')).not.toHaveClass(/active/);
    await expect(page.locator('#custom-confirm')).toHaveClass(/active/);
    expect(await page.evaluate(() => window.rueckfrage)).toBe('offen');
    // Der Fokus kehrt in die Rückfrage zurück, nach ihr zum auslösenden Knopf
    await expect(page.locator('#custom-confirm-ok')).toBeFocused();

    await page.keyboard.press('Escape');
    await expect(page.locator('#custom-confirm')).not.toHaveClass(/active/);
    expect(await page.evaluate(() => window.rueckfrage)).toBe(false);
    await expect(page.locator('#logout-btn')).toBeFocused();
  });

  test('Escape schließt nur den obersten Dialog', async ({ page }) => {
    await page.evaluate(async (modul) => {
      const dialoge = await import(modul);
      window.rueckfrage = 'offen';
      window.auswahl = 'offen';
      dialoge.showConfirm('Wirklich entfernen?').then((ok) => { window.rueckfrage = ok; });
      dialoge.showChoiceDialog({ title: 'Auswahl', message: '', choices: [{ label: 'Eins', value: '1' }] })
        .then((wert) => { window.auswahl = wert; });
    }, DIALOGE);
    await expect(page.getByRole('button', { name: 'Eins' })).toBeFocused();

    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: 'Eins' })).toHaveCount(0);
    expect(await page.evaluate(() => [window.auswahl, window.rueckfrage])).toEqual([null, 'offen']);
    await expect(page.locator('#custom-confirm')).toHaveClass(/active/);
  });

  test('Mein Konto setzt den Fokus ins Formular und gibt ihn beim Schließen zurück', async ({ page }) => {
    await page.locator('#user-account-btn').click();
    await expect(page.locator('#mk-current-password')).toBeFocused();

    await page.keyboard.press('Escape');
    await expect(page.locator('#modal-mein-konto')).toBeHidden();
    await expect(page.locator('#user-account-btn')).toBeFocused();
  });
});
