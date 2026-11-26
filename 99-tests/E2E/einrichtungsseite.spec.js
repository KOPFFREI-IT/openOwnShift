// @ts-check
/**
 * Erstinstallation (tools/setup.php) unter der Content-Security-Policy aus
 * public/.htaccess: Formular und Erfolgsseite ohne Verletzung, Stylesheet
 * geladen, Felder mit Beschriftung, zugänglich nach WCAG 2.1 AA.
 *
 * Die Seite braucht eine leere Installation. Der Test baut sie wie im
 * Fresh-Install-Paket nach (setup.php in public/, daneben api/, migrations/
 * und ein leeres data/) und startet dafür einen eigenen PHP-Server.
 */
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const { spawn } = require('child_process');
const fs = require('fs');
const net = require('net');
const os = require('os');
const path = require('path');

const PROJEKT = path.resolve(__dirname, '../..');

/** @type {import('child_process').ChildProcess | undefined} */
let server;
let verzeichnis = '';
let basis = '';

/** Freier Port des Rechners */
function freierPort() {
  return new Promise((resolve, reject) => {
    const s = net.createServer();
    s.unref();
    s.on('error', reject);
    s.listen(0, () => {
      const adresse = s.address();
      s.close(() => resolve(typeof adresse === 'object' && adresse ? adresse.port : 0));
    });
  });
}

test.beforeAll(async () => {
  verzeichnis = fs.mkdtempSync(path.join(os.tmpdir(), 'ownshift-setup-'));
  fs.mkdirSync(path.join(verzeichnis, 'public'));
  fs.mkdirSync(path.join(verzeichnis, 'data'));
  fs.copyFileSync(path.join(PROJEKT, 'tools/setup.php'), path.join(verzeichnis, 'public/setup.php'));
  fs.symlinkSync(path.join(PROJEKT, 'public/css'), path.join(verzeichnis, 'public/css'));
  fs.symlinkSync(path.join(PROJEKT, 'public/favicon.svg'), path.join(verzeichnis, 'public/favicon.svg'));
  fs.symlinkSync(path.join(PROJEKT, 'api'), path.join(verzeichnis, 'api'));
  fs.symlinkSync(path.join(PROJEKT, 'migrations'), path.join(verzeichnis, 'migrations'));

  const port = await freierPort();
  basis = `http://localhost:${port}`;
  // router.php sets the Content-Security-Policy from public/.htaccess
  server = spawn('php', ['-S', `localhost:${port}`, '-t', path.join(verzeichnis, 'public'), path.join(PROJEKT, '99-tests/E2E/router.php')], { stdio: 'ignore' });
  // Up to 15 s: the full suite runs many servers in parallel
  for (let i = 0; i < 150; i++) {
    try {
      if ((await fetch(`${basis}/css/pages/setup.css`)).ok) return;
    } catch {
      // not started yet
    }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error('PHP-Server für setup.php startet nicht');
});

test.afterAll(() => {
  server?.kill();
  if (verzeichnis) fs.rmSync(verzeichnis, { recursive: true, force: true });
});

test('Einrichtungsseite und Erfolgsseite ohne CSP-Verletzung', async ({ page }) => {
  const verletzungen = [];
  await page.exposeFunction('meldeCspVerletzung', (text) => verletzungen.push(text));
  await page.addInitScript(() => {
    document.addEventListener('securitypolicyviolation', (e) => {
      // @ts-ignore
      window.meldeCspVerletzung(`${e.violatedDirective} ${e.blockedURI || ''} ${e.sourceFile || ''}:${e.lineNumber || ''}`);
    });
  });
  page.on('console', (m) => {
    if (m.type() === 'error' && m.text().includes('Content Security Policy')) verletzungen.push(m.text());
  });

  const antwort = await page.goto(`${basis}/setup.php`);
  expect(antwort?.headers()['content-security-policy']).toContain("style-src 'self'");
  // The stylesheet is applied (light gray page background from setup.css)
  await expect(page.locator('body')).toHaveCSS('background-color', 'rgb(241, 245, 249)');

  const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
  expect(axe.violations.map((v) => v.id)).toEqual([]);

  await page.getByLabel('Benutzername').fill('chefin');
  await page.getByLabel('Passwort', { exact: true }).fill('Sicher-123!x');
  await page.getByLabel('Passwort bestätigen').fill('Sicher-123!x');
  await page.locator('button[type="submit"]').click();
  await expect(page.locator('.success')).toBeVisible();
  await expect(page.locator('body')).toHaveCSS('background-color', 'rgb(241, 245, 249)');

  expect(verletzungen).toEqual([]);
  // The page removed itself after the installation
  expect(fs.existsSync(path.join(verzeichnis, 'public/setup.php'))).toBe(false);
});
