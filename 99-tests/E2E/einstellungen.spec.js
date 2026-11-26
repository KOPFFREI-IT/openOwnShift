// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, getAuthToken } = require('./helpers');

/**
 * Einstellungen: Datensicherung herunterladen.
 */

test('Admin lädt eine Datensicherung der Datenbank herunter', async ({ page }) => {
  await anmelden(page, 'admin');
  await page.locator('[data-tab="email"]').first().click();
  await page.locator('.settings-subtab[data-subtab="datenpflege"]').click();
  // Die Datenpflege lädt ihr Modul beim ersten Öffnen nach; erst dann reagiert der Knopf
  await expect(page.locator('#cleanup-stat-db-size')).not.toHaveText(/^-?$/);

  const download = page.waitForEvent('download');
  await page.locator('#cleanup-backup-btn').click();
  const datei = await download;

  expect(datei.suggestedFilename()).toMatch(/\.db$/);
  const stream = await datei.createReadStream();
  const kopf = await new Promise((resolve) => stream.once('data', (chunk) => resolve(chunk.subarray(0, 15).toString())));
  expect(kopf).toBe('SQLite format 3');
});

test('Favicon folgt dem Logo und fällt ohne Logo auf das Standard-Favicon zurück', async ({ request }) => {
  const token = await getAuthToken();
  const favicon = async () => (await request.get('/favicon.php')).headers()['content-type'];
  expect(await favicon()).toContain('image/svg+xml');

  // 1×1-PNG als Logo hochladen: Daraus entsteht das eigene Favicon
  const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
  const hochgeladen = await request.post('/api.php/settings/logo', {
    headers: { Authorization: `Bearer ${token}` },
    multipart: { logo: { name: 'logo.png', mimeType: 'image/png', buffer: png } },
  });
  expect(hochgeladen.ok()).toBeTruthy();
  try {
    expect(await favicon()).toContain('image/png');
  } finally {
    await request.delete('/api.php/settings/logo', { headers: { Authorization: `Bearer ${token}` } });
  }
  expect(await favicon()).toContain('image/svg+xml');
});
