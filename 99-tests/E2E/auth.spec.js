// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, bestaetigen, api, apiOk, getAuthToken } = require('./helpers');

/**
 * E2E Tests für Authentifizierung
 * 
 * Testet Login-Flows für Playwright-Test-User
 */

test.describe('Login System', () => {
  
  test.beforeEach(async ({ page }) => {
    // Direkt zur Login-Seite navigieren
    await page.goto('/login.html');
  });

  test('zeigt Login-Formular an', async ({ page }) => {
    // Login-Formular sollte sichtbar sein
    await expect(page.locator('#username')).toBeVisible();
    await expect(page.locator('#password')).toBeVisible();
    await expect(page.locator('button[type="submit"]')).toBeVisible();
  });

  test('bleibt auf Login-Seite bei falschen Credentials', async ({ page }) => {
    // Falsche Daten eingeben
    await page.fill('#username', 'falscheruser');
    await page.fill('#password', 'falschespasswort');
    await page.click('button[type="submit"]');
    
    // Warten bis Button wieder aktiviert ist (Request beendet)
    await page.waitForSelector('button[type="submit"]:not([disabled])', { timeout: 5000 });
    
    // Bei falschem Login sollte man auf der Login-Seite bleiben
    await expect(page).toHaveURL(/login\.html/);
    
    // Das Login-Formular sollte noch sichtbar sein
    await expect(page.locator('#username')).toBeVisible();
    await expect(page.locator('#password')).toBeVisible();
  });

  test('Login mit gültigen Admin-Credentials', async ({ page }) => {
    // Playwright Test-Admin
    await page.fill('#username', 'playwright_admin');
    await page.fill('#password', 'playwright123');
    await page.click('button[type="submit"]');
    
    // Nach erfolgreichem Login sollte Planer-Seite sichtbar sein
    await expect(page).toHaveURL(/index\.php|planer/, { timeout: 15000 });
  });

  test('Logout beendet die Sitzung auch auf dem Server', async ({ page }) => {
    const token = await anmelden(page, 'admin');

    await page.locator('#logout-btn').click();
    await bestaetigen(page);

    await expect(page).toHaveURL(/login\.html/);
    const antwort = await api('GET', token, '/auth/me');
    expect(antwort.status).toBe(401);
  });

  test('"Angemeldet bleiben" Checkbox existiert', async ({ page }) => {
    // Checkbox für Session-Persistenz
    await expect(page.locator('#remember')).toBeVisible();
  });
});

test.describe('Session Management', () => {
  
  test('Session bleibt nach Seiten-Reload erhalten', async ({ page }) => {
    // Einloggen
    await page.goto('/login.html');
    await page.fill('#username', 'playwright_admin');
    await page.fill('#password', 'playwright123');
    
    // "Angemeldet bleiben" aktivieren
    await page.check('#remember');
    await page.click('button[type="submit"]');
    
    // Warten bis eingeloggt
    await page.waitForURL(/index\.php|planer/, { timeout: 15000 });
    
    // Seite neu laden
    await page.reload();
    
    // Sollte immer noch eingeloggt sein (nicht auf Login-Seite)
    await expect(page).not.toHaveURL(/login\.html/);
  });
});

test.describe('Rollen-spezifische Redirects', () => {
  
  test('Mitarbeiter wird zum Portal geleitet', async ({ page }) => {
    await page.goto('/login.html');
    await page.fill('#username', 'playwright_user');
    await page.fill('#password', 'playwright123');
    await page.click('button[type="submit"]');
    
    // Mitarbeiter sollte zum Employee-Portal geleitet werden
    await expect(page).toHaveURL(/employee\.html/, { timeout: 15000 });
  });
  
  test('Planer wird zum Planer geleitet', async ({ page }) => {
    await page.goto('/login.html');
    await page.fill('#username', 'playwright_planer');
    await page.fill('#password', 'playwright123');
    await page.click('button[type="submit"]');
    
    // Planer sollte zum Planer geleitet werden
    await expect(page).toHaveURL(/index\.php|planer/, { timeout: 15000 });
  });
  
  test('Urlaubsverwalter wird korrekt geleitet', async ({ page }) => {
    await page.goto('/login.html');
    await page.fill('#username', 'playwright_urlaubsverwalter');
    await page.fill('#password', 'playwright123');
    await page.click('button[type="submit"]');
    
    // Urlaubsverwalter wird auch zu index.php geleitet (laut auth.js)
    await expect(page).toHaveURL(/index\.php/, { timeout: 15000 });
  });

  test('Mitarbeiterkonto ohne Mitarbeiter bekommt im Portal einen Hinweis', async ({ page }) => {
    await page.goto('/login.html');
    await page.fill('#username', 'playwright_ohne_ma');
    await page.fill('#password', 'playwright123');
    await page.click('button[type="submit"]');

    await expect(page.locator('.welcome-subtitle')).toHaveText(/keinem Mitarbeiter zugeordnet/);
    await expect(page).toHaveURL(/employee\.html/);
    await expect(page.locator('#tab-shifts')).toBeHidden();
    await page.locator('#btn-logout').click();
    await expect(page).toHaveURL(/login\.html/);
  });

  test('Gespeicherter Reiter ohne Berechtigung öffnet die Planung', async ({ page }) => {
    await page.goto('/login.html');
    await page.evaluate(() => localStorage.setItem('activeTab', 'email'));
    await anmelden(page, 'planer');

    await expect(page.locator('#tab-smartshifts')).toBeVisible();
    await expect(page.locator('#tab-email')).toBeHidden();
  });

  test('Ein während des Starts gewählter Reiter bleibt offen und lädt einmal', async ({ page }) => {
    // Den Start bremsen, damit der Klick sicher davor liegt
    let startFertig;
    const startGebremst = new Promise((resolve) => { startFertig = resolve; });
    await page.route('**/api.php/settings/shifts', async (route) => {
      await startGebremst;
      await route.continue();
    });
    let antragsAbrufe = 0;
    let badgeAbrufe = 0;
    page.on('request', (req) => {
      if (req.url().includes('/leave/admin/requests?status=requested')) antragsAbrufe++;
      if (req.url().includes('/leave/admin/count')) badgeAbrufe++;
    });

    await page.goto('/login.html');
    await page.evaluate(() => localStorage.setItem('activeTab', 'smartshifts'));
    await anmelden(page, 'admin');
    await page.locator('[data-tab="urlaub-admin"]').click();
    await expect(page.locator('#tab-urlaub-admin')).toBeVisible();
    await expect.poll(() => antragsAbrufe).toBe(1);

    // Der Start fragt zuletzt das Badge ab und öffnet danach seinen Reiter; bis
    // dahin zeichnet er die Planung, das dauert im parallelen Lauf länger
    const badgeVorher = badgeAbrufe;
    startFertig();
    await expect.poll(() => badgeAbrufe, { timeout: 20000 }).toBeGreaterThan(badgeVorher);
    await page.waitForLoadState('networkidle');
    await expect(page.locator('#tab-urlaub-admin')).toBeVisible();
    expect(antragsAbrufe).toBe(1);
  });

  test('Ein während des Ladens gewählter Reiter zeigt danach die geladenen Daten', async ({ page }) => {
    // Den Start anhalten, bevor er Mitarbeiter lädt; die Reiter nehmen Klicks dann schon an
    let startFertig;
    const startGebremst = new Promise((resolve) => { startFertig = resolve; });
    await page.route('**/api.php/weeks/current', async (route) => {
      await startGebremst;
      await route.continue();
    });
    const startAngehalten = page.waitForRequest('**/api.php/weeks/current');

    await page.goto('/login.html');
    await page.evaluate(() => localStorage.setItem('activeTab', 'smartshifts'));
    await anmelden(page, 'admin');
    await startAngehalten;
    // Nach 150 ms legt sich der Ladeindikator über die Seite; der Klick direkt auf den
    // Reiter steht für einen Klick davor, egal wie schnell der Rechner ist
    await page.locator('[data-tab="regeln"]').dispatchEvent('click');

    startFertig();
    await expect(page.locator('#tab-regeln')).toBeVisible();
    await expect(page.locator('#filter-regel-mitarbeiter option', { hasText: 'Paula Portal' })).toHaveCount(1);
  });

  test('Nach einer Neuinstallation erscheint kein Hinweis auf ein Update', async ({ page }) => {
    await anmelden(page, 'admin');
    await expect(page.locator('#tab-smartshifts')).toBeVisible();
    await expect(page.locator('#footer-version-link')).toBeVisible();
    await expect(page.locator('#whats-new-banner')).toBeHidden();
  });
});

test.describe('Pflicht zum Passwortwechsel', () => {
  test('Nach dem Wechsel geht es direkt ins Portal', async ({ page }) => {
    const admin = await getAuthToken();
    await apiOk('POST', admin, '/employees', {
      id: 'ma-wechsel', name: 'Wanda Wechsel', weekly_hours: 20, area_ids: [], work_days: [1],
      username: 'wanda', password: 'Start#2026ab', role: 'employee', must_change_password: 1,
    });

    await page.goto('/login.html');
    await page.fill('#username', 'wanda');
    await page.fill('#password', 'Start#2026ab');
    await page.click('button[type="submit"]');
    await expect(page).toHaveURL(/change-password\.html/);

    await page.fill('#old-password', 'Start#2026ab');
    await page.fill('#new-password', 'Neu#Gewaehlt2026');
    await page.fill('#confirm-password', 'Neu#Gewaehlt2026');
    await page.click('#submit-btn');

    await expect(page).toHaveURL(/employee\.html/, { timeout: 10000 });
  });

  test('Wer die Anmeldeseite umgeht, landet trotzdem beim Passwortwechsel', async ({ page }) => {
    const admin = await getAuthToken();
    await apiOk('POST', admin, '/employees', {
      id: 'ma-umweg', name: 'Uwe Umweg', weekly_hours: 20, area_ids: [], work_days: [1],
      username: 'uwe.umweg', password: 'Start#2026ab', role: 'planner', must_change_password: 1,
    });
    const token = await getAuthToken('uwe.umweg', 'Start#2026ab');

    await page.goto('/login.html');
    await page.evaluate((t) => sessionStorage.setItem('auth_token', t), token);
    await page.goto('/index.php');
    await expect(page).toHaveURL(/change-password\.html/, { timeout: 10000 });
  });
});

test.describe('Passwortseiten', () => {
  // Antworten des Servers vorgeben, ohne einen echten Reset-Link zu erzeugen
  async function resetSeite(page, antwort) {
    await page.route('**/api.php/settings/password-requirements', (route) => route.fulfill({ json: { data: { password_min_length: 6 } } }));
    const pruefungen = [];
    await page.route('**/api.php/auth/validate-reset-token*', (route) => {
      pruefungen.push({ methode: route.request().method(), adresse: route.request().url(), daten: route.request().postDataJSON() });
      return route.fulfill({ json: { data: { username: 'rita' } } });
    });
    await page.route('**/api.php/auth/reset-password', antwort);
    // The token travels in the fragment and is checked by POST, never in an address
    await page.goto('/reset-password.html#token=abc');
    await expect(page.locator('#reset-form')).toBeVisible();
    expect(pruefungen).toEqual([{ methode: 'POST', adresse: expect.not.stringContaining('abc'), daten: { token: 'abc' } }]);
  }

  test('Reset-Link nimmt ein Passwort ab der eingestellten Mindestlänge an', async ({ page }) => {
    let gesendet = null;
    await resetSeite(page, (route) => {
      gesendet = route.request().postDataJSON();
      return route.fulfill({ json: { data: null } });
    });

    await page.fill('#new-password', 'Ab1#xyz');
    await page.fill('#confirm-password', 'Ab1#xyz');
    await page.click('#submit-btn');

    await expect(page.locator('#success-state')).toBeVisible();
    expect(gesendet).toEqual({ token: 'abc', password: 'Ab1#xyz' });
  });

  test('Reset-Link meldet eine Fehlerseite des Servers nicht als Netzwerkfehler', async ({ page }) => {
    await resetSeite(page, (route) => route.fulfill({ status: 500, contentType: 'text/html', body: '<h1>Internal Server Error</h1>' }));

    await page.fill('#new-password', 'Ab1#xyz9');
    await page.fill('#confirm-password', 'Ab1#xyz9');
    await page.click('#submit-btn');

    await expect(page.locator('#alert')).toHaveText(/nicht wie erwartet geantwortet/);
    await expect(page.locator('#submit-btn')).toBeEnabled();
  });

  test('Eine gescheiterte Abfrage der Mindestlänge wird beim nächsten Mal wiederholt', async ({ page }) => {
    let abfragen = 0;
    await page.route('**/api.php/settings/password-requirements', (route) => (++abfragen === 1
      ? route.fulfill({ status: 500, body: 'Fehler' })
      : route.fulfill({ json: { data: { password_min_length: 6 } } })));
    await page.goto('/login.html');

    const laengen = await page.evaluate(async (modul) => {
      const { loadMinLength } = await import(modul);
      return [await loadMinLength(), await loadMinLength(), await loadMinLength()];
    }, '/js/core/passwortregeln.js');
    expect(laengen).toEqual([8, 6, 6]);
    expect(abfragen).toBe(2);
  });

  test('Anmeldung meldet eine Fehlerseite des Servers nicht als Netzwerkfehler', async ({ page }) => {
    await page.route('**/api.php/auth/login', (route) => route.fulfill({ status: 500, contentType: 'text/html', body: '<h1>Internal Server Error</h1>' }));
    await page.goto('/login.html');
    await page.fill('#username', 'irgendwer');
    await page.fill('#password', 'irgendwas');
    await page.click('#submit-btn');

    await expect(page.locator('#alert')).toHaveText(/nicht wie erwartet geantwortet/);
  });

  test('Nach dem erfolgreichen Passwortwechsel lässt sich nicht erneut absenden', async ({ page }) => {
    let wechsel = 0;
    await page.route('**/api.php/auth/change-password', (route) => {
      wechsel++;
      return route.fulfill({ json: { data: null } });
    });
    await page.goto('/login.html');
    await page.evaluate(() => sessionStorage.setItem('auth_token', 'nur-fuer-die-seite'));
    await page.goto('/change-password.html');

    await page.fill('#old-password', 'Alt#2026ab');
    await page.fill('#new-password', 'Neu#2026ab');
    await page.fill('#confirm-password', 'Neu#2026ab');
    await page.click('#submit-btn');

    await expect(page.locator('#success-alert')).toBeVisible();
    await expect(page.locator('#submit-btn')).toBeDisabled();
    await page.locator('#confirm-password').press('Enter');
    expect(wechsel).toBe(1);
  });
});

test.describe('Update-Assistent', () => {
  test('nennt die Ursache einer fehlgeschlagenen Migration', async ({ page }) => {
    await anmelden(page, 'admin');
    // Die Datenbank der Tests ist aktuell; die ausstehende und scheiternde
    // Migration liefert hier die abgefangene Antwort der API
    await page.route('**/api.php/system/migrations', (route) => route.fulfill({
      json: {
        data: {
          has_pending: true, pending_count: 1,
          pending: [{ version: '099', name: 'beispiel', description: 'Beispiel' }], all_migrations: [],
        },
      },
    }));
    await page.route('**/api.php/system/migrations/run', (route) => route.fulfill({
      status: 500,
      json: {
        error: {
          code: 'migration_failed', message: 'Migration fehlgeschlagen: beispiel.', executed: [],
          failed: [{ version: '099', name: 'beispiel', error: 'no such column: fehlt_noch' }],
        },
      },
    }));
    await page.goto('/update.html');

    await page.click('#btn-download-backup');
    await page.click('#btn-run-update');

    await expect(page.locator('#status-error')).toBeVisible();
    await expect(page.locator('#error-details')).toContainText('Migration fehlgeschlagen: beispiel.');
    await expect(page.locator('#error-details')).toContainText('no such column: fehlt_noch');
  });
});

test.describe('Lizenzhinweis', () => {
  test('Anmeldeseite nennt die Lizenz und verlinkt den Quelltext; ohne Adresse entfällt der Link', async ({ page }) => {
    await page.goto('/login.html');
    const hinweis = page.locator('.lizenzhinweis');
    await expect(hinweis).toContainText('AGPL 3.0');
    await expect(hinweis.locator('a[href="https://www.gnu.org/licenses/agpl-3.0.html"]')).toBeVisible();
    // Ab Werk zeigt der Link auf das veröffentlichte openOwnShift
    await expect(hinweis.locator('a[data-quelltext]')).toHaveAttribute('href', 'https://github.com/KOPFFREI-IT/openOwnShift');
    await expect(hinweis.locator('a[data-quelltext]')).toBeVisible();

    // Antwort ändern statt die Einstellung: die Specs teilen sich eine Datenbank
    await page.route('**/api.php/settings/branding', async (route) => {
      const antwort = await route.fetch();
      const { data } = await antwort.json();
      await route.fulfill({ response: antwort, json: { data: { ...data, source_url: '' } } });
    });
    await page.reload();
    await expect(hinweis.locator('a[data-quelltext]')).toBeHidden();
  });
});

test.describe('Verzeichnisschutz', () => {
  test('Administratoren werden gewarnt, wenn das Datenverzeichnis abrufbar ist', async ({ page }) => {
    // So antwortet ein Webserver, der die .htaccess nicht auswertet
    await page.route('**/data/schutz-pruefung.txt', (route) => route.fulfill({
      status: 200, contentType: 'text/plain', body: 'OwnShift-Schutzpruefung: Diese Datei darf ueber das Web nicht abrufbar sein.\n',
    }));
    await anmelden(page, 'admin');

    await expect(page.locator('#custom-alert-message')).toContainText('Datenverzeichnis ist über das Web erreichbar');
  });

  test('Ohne offenes Datenverzeichnis erscheint keine Warnung', async ({ page }) => {
    // Der Testserver antwortet auf unbekannte Pfade mit der Startseite (Status 200):
    // Gewarnt wird nur, wenn wirklich der Inhalt der Prüfdatei zurückkommt
    const abgefragt = page.waitForResponse((antwort) => antwort.url().endsWith('/data/schutz-pruefung.txt'));
    await anmelden(page, 'admin');
    await (await abgefragt).finished();

    await expect(page.locator('#custom-alert-message')).toBeHidden();
  });
});

test.describe('Passwort vergessen', () => {
  test('Ohne eingerichteten Mailversand gibt es den Link nicht', async ({ page }) => {
    await page.route('**/api.php/settings/branding', async (route) => {
      const antwort = await route.fetch();
      const { data } = await antwort.json();
      await route.fulfill({ response: antwort, json: { data: { ...data, mail_enabled: false } } });
    });
    const geladen = page.waitForResponse('**/api.php/settings/branding');
    await page.goto('/login.html');
    await (await geladen).finished();
    await expect(page.locator('#forgot-password')).toBeHidden();
  });

  test('Mit Mailversand ist der Link da', async ({ page }) => {
    await page.route('**/api.php/settings/branding', async (route) => {
      const antwort = await route.fetch();
      const { data } = await antwort.json();
      await route.fulfill({ response: antwort, json: { data: { ...data, mail_enabled: true } } });
    });
    await page.goto('/login.html');
    await expect(page.locator('#forgot-password')).toBeVisible();
  });
});

test.describe('Systemwarnungen', () => {
  test('Administratoren sehen nach der Anmeldung, wenn ein Schlüssel fehlt', async ({ page }) => {
    await page.route('**/api.php/system/warnings', (route) => route.fulfill({
      json: { data: [{ code: 'two_factor_key', message: 'Der Schlüssel für die Zwei-Faktor-Anmeldung fehlt.' }] },
    }));
    await anmelden(page, 'admin');

    await expect(page.locator('#custom-alert-message')).toHaveText('Der Schlüssel für die Zwei-Faktor-Anmeldung fehlt.');
  });
});
