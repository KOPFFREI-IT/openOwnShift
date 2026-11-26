// @ts-check
/**
 * Wochenplan-Link fürs Team (TeamLinkController, woche.html). Der Link ist
 * eine einzige Einstellung; die Tests dieser Datei laufen nacheinander.
 */
const { test, expect } = require('@playwright/test');
const { getAuthToken, LOGINS, apiRaw, apiRawNoAuth, apiGet, apiPost, apiDelete, loginAsPlaner, isoWoche, bestaetigen } = require('./helpers');

test.describe.configure({ mode: 'serial' });

/** Data request of the week page: token (and week) in the request body */
const ansehen = (token, woche = {}) => apiRawNoAuth('POST', '/team-link/view', { token, ...woche });

test('Nur Planer und Admins verwalten den Link', async () => {
  const mitarbeiter = await getAuthToken(LOGINS.mitarbeiter);
  expect((await apiRaw('GET', mitarbeiter, '/team-link')).status).toBe(403);
  expect((await apiRaw('POST', mitarbeiter, '/team-link')).status).toBe(403);
  expect((await apiRawNoAuth('POST', '/team-link')).status).toBe(401);
});

test('Gültiger Link liefert die Woche, ein erneuerter macht den alten ungültig, abgeschaltet gilt keiner', async () => {
  const planer = await getAuthToken(LOGINS.planer);
  const { token } = await apiPost(planer, '/team-link', {});
  expect(token).toMatch(/^[0-9a-f]{48}$/);
  // Only whether a link is active; the token itself is not stored
  expect(await apiGet(planer, '/team-link')).toEqual({ active: true });

  const heute = isoWoche();
  const woche = await ansehen(token);
  expect(woche.status).toBe(200);
  expect(woche.body.data).toMatchObject({ year: heute.year, week: heute.week });
  expect(woche.body.data.days).toHaveLength(7);
  expect(woche.body.data.days[0].weekday).toBe(1);

  // Ohne Schichten (keine freigegebene Woche) bleiben alle Tage leer; eine Woche, die es nicht gibt, ist ein Fehler
  const leer = await ansehen(token, { year: 2099, week: 10 });
  expect(leer.body.data.days.every((t) => t.shifts.length === 0)).toBe(true);
  const ungueltig = await ansehen(token, { year: 2026, week: 99 });
  expect(ungueltig.status).toBe(400);
  expect(ungueltig.body.error.code).toBe('invalid_input');

  const { token: neu } = await apiPost(planer, '/team-link', {});
  expect(neu).not.toBe(token);
  expect((await ansehen(token)).status).toBe(404);
  expect((await ansehen(neu)).status).toBe(200);
  // The token is accepted only in the body; the former GET route with the token in the path is gone
  expect((await apiRawNoAuth('GET', `/team-link/${neu}`)).status).toBe(404);
  expect((await apiRawNoAuth('POST', '/team-link/view', {})).status).toBe(404);

  await apiDelete(planer, '/team-link');
  expect(await apiGet(planer, '/team-link')).toEqual({ active: false });
  expect((await ansehen(neu)).status).toBe(404);
});

test('Planung: Link erzeugen, kopieren und die Wochenseite öffnen', async ({ page, context }) => {
  await loginAsPlaner(page);
  await page.locator('#export-dropdown-btn').click();
  await page.locator('#open-wochenplan-link').click();
  const dialog = page.locator('#modal-wochenplan-link');
  await expect(dialog).toBeVisible();
  await dialog.locator('#wpl-erzeugen').click();

  // Der Link steht erst nach der Antwort des Servers im Feld
  await expect(dialog.locator('#wpl-adresse')).toHaveValue(/\/woche\.html#[0-9a-f]{48}$/);
  const link = await dialog.locator('#wpl-adresse').inputValue();
  await expect(dialog.locator('#wpl-qr svg')).toBeAttached();

  const seite = await context.newPage();
  await seite.goto(link);
  await expect(seite.locator('#woche-titel')).toHaveText(new RegExp(`^KW ${isoWoche().week} / `));
  await expect(seite.locator('.woche-tag, .woche-hinweis').first()).toBeVisible();

  await seite.locator('#woche-vor').click();
  const naechste = isoWoche(new Date(Date.now() + 7 * 864e5));
  await expect(seite.locator('#woche-titel')).toHaveText(`KW ${naechste.week} / ${naechste.year}`);

  // Opened again, the dialog only says that a link is active; the address was shown once
  await dialog.locator('[data-action="schliessen"]').first().click();
  await page.locator('#export-dropdown-btn').click();
  await page.locator('#open-wochenplan-link').click();
  await expect(dialog.locator('#wpl-verborgen')).toBeVisible();
  await expect(dialog.locator('#wpl-adresse')).toBeHidden();
  await expect(dialog.locator('#wpl-adresse')).toHaveValue('');

  await dialog.locator('#wpl-abschalten').click();
  await bestaetigen(page);
  await expect(dialog.locator('#wpl-erzeugen')).toBeVisible();

  const ungueltig = await context.newPage();
  await ungueltig.goto(link);
  await expect(ungueltig.locator('.woche-hinweis')).toHaveText('Dieser Link ist nicht (mehr) gültig.');
});
