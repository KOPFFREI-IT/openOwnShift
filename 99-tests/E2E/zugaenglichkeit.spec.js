// @ts-check
/**
 * Zugänglichkeit nach WCAG 2.1 A und AA, geprüft mit axe-core: alle
 * eigenständigen Seiten, alle Reiter und Unterreiter der Planung, das Portal,
 * das Display und die wichtigsten Dialoge geöffnet. Dazu Tastatur und Fokus
 * in Dialogen (gemeinsamer Helfer in ui/modale.js).
 */
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const {
  anmelden, apiOk, apiPost, date, getAuthToken, oeffneTab, oeffneTag, karte, isoWoche, montag, plusTage, LOGINS, PASSWORT,
} = require('./helpers');

const REGELN = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];

// Jede Prüfung mit axe dauert; die Tests mit vielen Ansichten brauchen länger
test.describe.configure({ timeout: 120000 });

// Eigene Woche für Schicht und Vorlage (andere Specs nutzen sie nicht)
const TAG = plusTage(montag(17), 3);
const WOCHE = isoWoche(TAG);
const SCHICHT = 'Zugang Inventur';
const VORLAGE = 'Zugang Vorlage';

/** Prüft die Seite in ihrem jetzigen Zustand und sammelt die Verletzungen */
async function pruefe(page, ort, befunde) {
  await page.waitForLoadState('networkidle');
  // Übergänge und Einblendungen abwarten, sonst misst axe Zwischenfarben
  await page.waitForFunction(() => document.getAnimations()
    .every((a) => a.playState !== 'running' || a.effect?.getComputedTiming().iterations === Infinity));
  const ergebnis = await new AxeBuilder({ page }).withTags(REGELN).analyze();
  for (const v of ergebnis.violations) {
    befunde.push(`${ort}: ${v.id} ×${v.nodes.length} ${v.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(' | ')}`);
  }
}

/** Prüft einen geöffneten Dialog und schließt ihn mit Escape */
async function pruefeDialog(page, dialog, ort, befunde) {
  await expect(dialog).toBeVisible();
  await pruefe(page, `Dialog ${ort}`, befunde);
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
}

test('Eigenständige Seiten', async ({ page }) => {
  const befunde = [];
  for (const pfad of ['/login.html', '/change-password.html', '/reset-password.html#token=x', '/woche.html', '/update.html']) {
    await page.goto(pfad);
    await pruefe(page, pfad, befunde);
  }
  await page.emulateMedia({ colorScheme: 'dark' });
  for (const pfad of ['/login.html', '/woche.html']) {
    await page.goto(pfad);
    await pruefe(page, `${pfad} (dunkel)`, befunde);
  }
  expect(befunde).toEqual([]);
});

test('Planung: alle Reiter und Unterreiter', async ({ page }) => {
  const befunde = [];
  await anmelden(page, 'admin');
  await pruefe(page, 'Start', befunde);
  const reiter = await page.locator('nav [data-tab]').evaluateAll((els) => els.map((e) => e.getAttribute('data-tab')));
  for (const name of reiter) {
    await oeffneTab(page, name);
    await pruefe(page, `Reiter ${name}`, befunde);
    const unterreiter = await page.locator(`#tab-${name} [data-subtab]`).evaluateAll((els) => els.map((e) => e.getAttribute('data-subtab')));
    for (const sub of unterreiter) {
      await page.locator(`#tab-${name} [data-subtab="${sub}"]`).first().click();
      await pruefe(page, `Reiter ${name}/${sub}`, befunde);
    }
  }
  expect(befunde).toEqual([]);
});

test('Portal und Display', async ({ page }) => {
  const befunde = [];
  await anmelden(page, 'mitarbeiter');
  await pruefe(page, 'Portal', befunde);
  for (const knopf of await page.locator('[data-tab]').all()) {
    if (await knopf.isVisible()) {
      const name = await knopf.getAttribute('data-tab');
      await knopf.click();
      await pruefe(page, `Portal ${name}`, befunde);
    }
  }

  await page.getByRole('button', { name: 'Urlaub', exact: true }).first().click();
  await expect(page.getByText(/von \d+ Tagen noch beantragbar/).first()).toBeVisible();
  await page.locator('#btn-urlaub-beantragen').click();
  await pruefeDialog(page, page.locator('#modal-urlaubsantrag'), 'Urlaubsantrag', befunde);

  await page.goto('/display.html');
  await pruefe(page, 'Display Anmeldung', befunde);
  await page.locator('#login-username').fill(LOGINS.admin);
  await page.locator('#login-password').fill(PASSWORT);
  await page.locator('#password-form button[type="submit"]').click();
  await expect(page.locator('#display-content')).toBeVisible();
  for (const modus of ['today', 'week', 'in_house']) {
    await page.locator(`.control-btn[data-modus="${modus}"]`).click();
    await pruefe(page, `Display ${modus}`, befunde);
  }
  await page.emulateMedia({ colorScheme: 'dark' });
  for (const modus of ['today', 'week', 'in_house']) {
    await page.locator(`.control-btn[data-modus="${modus}"]`).click();
    await pruefe(page, `Display ${modus} (dunkel)`, befunde);
  }
  expect(befunde).toEqual([]);
});

test('Dialoge der Planung', async ({ page }) => {
  const befunde = [];
  const token = await getAuthToken(LOGINS.admin);
  await apiPost(token, '/shifts', {
    year: WOCHE.year, week: WOCHE.week, weekday: 4, area_id: 'b-kasse', name: SCHICHT,
    start_time: '09:00', end_time: '12:00', hours: 3, required_staff: 1, needs_lead: 0, color: '#2563eb',
  });
  await apiPost(token, '/week-templates', { name: VORLAGE, source_year: WOCHE.year, source_week: WOCHE.week });
  await anmelden(page, 'admin');

  await page.locator('#smartshifts-wizard').click();
  await pruefeDialog(page, page.locator('#modal-quick-create-shift'), 'Schicht erstellen', befunde);

  await oeffneTag(page, TAG);
  await karte(page, TAG, SCHICHT).locator('.btn-icon-edit').click();
  await pruefeDialog(page, page.locator('#modal-mitarbeiter-auswahl'), 'Mitarbeiterauswahl', befunde);

  await page.locator('#vorlagen-dropdown-btn').click();
  await page.locator('#vorlagen-save-week').click();
  await pruefeDialog(page, page.locator('#modal-save-template'), 'Vorlage speichern', befunde);

  await oeffneTab(page, 'vorlagen');
  await page.locator('.wochen-template-item', { hasText: VORLAGE }).getByRole('button', { name: 'Anwenden' }).click();
  await pruefeDialog(page, page.locator('#modal-template-laden'), 'Vorlage laden', befunde);

  await oeffneTab(page, 'mitarbeiter');
  await page.locator('#add-mitarbeiter').click();
  await pruefeDialog(page, page.locator('#modal-mitarbeiter'), 'Mitarbeiter', befunde);

  await oeffneTab(page, 'abwesenheiten');
  await page.locator('#add-abwesenheit').click();
  await pruefeDialog(page, page.locator('#modal-abwesenheit'), 'Abwesenheit', befunde);

  await oeffneTab(page, 'kommunikation');
  await page.locator('#add-nachricht').click();
  await pruefeDialog(page, page.locator('#modal-nachricht'), 'Nachricht', befunde);

  await oeffneTab(page, 'bereiche');
  await page.locator('#add-bereich').click();
  await pruefeDialog(page, page.locator('#modal-bereich'), 'Bereich', befunde);

  await oeffneTab(page, 'regeln');
  await page.locator('#add-regel').click();
  await pruefeDialog(page, page.locator('#modal-verfuegbarkeiten'), 'Regeln', befunde);

  await page.locator('#user-account-btn').click();
  await pruefeDialog(page, page.locator('#modal-mein-konto'), 'Mein Konto', befunde);
  expect(befunde).toEqual([]);
});

test('Dialog: Rolle, Name, Fokus im Dialog, Tab bleibt drin, Escape gibt den Fokus zurück', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneTab(page, 'abwesenheiten');
  const knopf = page.locator('#add-abwesenheit');
  await knopf.focus();
  await page.keyboard.press('Enter');
  const dialog = page.locator('#modal-abwesenheit');
  await expect(dialog).toBeVisible();
  await expect(dialog).toHaveAttribute('role', 'dialog');
  await expect(dialog).toHaveAttribute('aria-modal', 'true');
  const titel = await dialog.getAttribute('aria-labelledby');
  expect(titel).toBeTruthy();
  await expect(page.locator(`#${titel}`)).toBeVisible();
  await expect(page.getByRole('dialog', { name: await page.locator(`#${titel}`).innerText() })).toBeVisible();

  const imDialog = () => page.evaluate(() => Boolean(document.activeElement?.closest('#modal-abwesenheit')));
  await expect.poll(imDialog).toBe(true);
  for (let i = 0; i < 25; i++) {
    await page.keyboard.press('Tab');
    expect(await imDialog()).toBe(true);
  }
  for (let i = 0; i < 5; i++) {
    await page.keyboard.press('Shift+Tab');
    expect(await imDialog()).toBe(true);
  }
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(knopf).toBeFocused();
});

/**
 * Sichtbare Elemente mit Hand-Mauszeiger, die weder Knopf, Link noch Feld sind
 * und keinen tabindex haben: per Maus klickbar, per Tastatur nicht erreichbar
 */
function nurMitMaus() {
  const NATIV = 'a[href], button, input, select, textarea, summary, label, [tabindex]';
  const zeiger = (el) => window.getComputedStyle(el).cursor === 'pointer';
  return [...document.body.querySelectorAll('*')]
    .filter((el) => el.getClientRects().length > 0 && zeiger(el) && !el.closest(NATIV))
    .filter((el) => !el.parentElement || !zeiger(el.parentElement) || el.parentElement.closest(NATIV))
    .map((el) => `${el.tagName.toLowerCase()}.${[...el.classList].join('.')}`);
}

test('Klickflächen sind per Tastatur erreichbar (Planung, Sidebar, Portal)', async ({ page }) => {
  const befunde = new Set();
  const sammle = async (ort) => (await page.evaluate(nurMitMaus)).forEach((el) => befunde.add(`${ort}: ${el}`));
  await anmelden(page, 'admin');
  // Wochenübersicht per Tastatur öffnen, Abschnitt zu- und wieder aufklappen
  await page.locator('#hours-sidebar-toggle-btn').focus();
  await page.keyboard.press('Enter');
  const abschnitt = page.locator('.section-header[data-section="mitarbeiter"]');
  await expect(abschnitt).toBeVisible();
  const offen = await abschnitt.getAttribute('aria-expanded');
  await abschnitt.focus();
  await page.keyboard.press('Enter');
  await expect(abschnitt).not.toHaveAttribute('aria-expanded', String(offen));
  await expect(abschnitt).toBeFocused();
  await page.keyboard.press(' ');
  await expect(abschnitt).toHaveAttribute('aria-expanded', String(offen));

  const reiter = await page.locator('nav [data-tab]').evaluateAll((els) => els.map((e) => e.getAttribute('data-tab')));
  for (const name of reiter) {
    await oeffneTab(page, name);
    await page.waitForLoadState('networkidle');
    await sammle(name);
    for (const sub of await page.locator(`#tab-${name} [data-subtab]`).evaluateAll((els) => els.map((e) => e.getAttribute('data-subtab')))) {
      await page.locator(`#tab-${name} [data-subtab="${sub}"]`).first().click();
      await page.waitForLoadState('networkidle');
      await sammle(`${name}/${sub}`);
    }
  }

  await anmelden(page, 'mitarbeiter');
  for (const knopf of await page.locator('[data-tab]').all()) {
    if (await knopf.isVisible()) {
      await knopf.click();
      await page.waitForLoadState('networkidle');
      await sammle(`Portal ${await knopf.getAttribute('data-tab')}`);
    }
  }
  expect([...befunde]).toEqual([]);
});

test('Planung per Tastatur: Fokusrahmen sichtbar, Reiter und Wochen mit Enter', async ({ page }) => {
  await anmelden(page, 'admin');
  await expect(page.locator('#smartshifts-kw-list .kw-item.active')).toBeVisible();
  const nummer = await page.locator('#smartshifts-kw-list .kw-item:not(.active)').first().getAttribute('data-week');
  const woche = page.locator(`#smartshifts-kw-list .kw-item[data-week="${nummer}"]`);
  await woche.focus();
  await expect(woche).toBeFocused();
  // Fokus per Tastatur zeigt einen Rahmen
  await page.keyboard.press('Shift+Tab');
  await page.keyboard.press('Tab');
  await expect(woche).toBeFocused();
  expect(await woche.evaluate((el) => window.getComputedStyle(el).outlineStyle)).not.toBe('none');
  await page.keyboard.press('Enter');
  await expect(woche).toHaveClass(/active/);
});

test('Sprache und Statusmeldungen', async ({ page }) => {
  for (const pfad of ['/login.html', '/change-password.html', '/reset-password.html', '/woche.html', '/update.html', '/display.html', '/index.php', '/employee.html']) {
    await page.goto(pfad);
    await expect(page.locator('html'), pfad).toHaveAttribute('lang', 'de');
  }
  // Ladeanzeige und Meldungen der Einstellungen werden vorgelesen
  await anmelden(page, 'admin');
  await expect(page.locator('#global-loading-indicator')).toHaveAttribute('role', 'status');
  await expect(page.locator('#branding-status')).toHaveAttribute('role', 'status');
});

// ---- Kontrast, Fokus und Escape an einzelnen Stellen ----

/**
 * Kontrast jedes Elements mit data-probe gegen seinen tatsächlichen
 * Hintergrund (halbtransparente Flächen darunter verrechnet). Misst auch
 * Zustände, die axe auf den Seiten nie zu sehen bekommt (Fehler, Sperren).
 */
function kontrastDerProben() {
  const farbe = (wert) => {
    const [r, g, b, a = 1] = wert.match(/rgba?\(([^)]+)\)/)[1].split(/[\s,/]+/).filter(Boolean).map(Number);
    return [r, g, b, a];
  };
  const mische = (oben, unten) => [0, 1, 2].map((i) => oben[i] * oben[3] + unten[i] * (1 - oben[3])).concat(1);
  const helligkeit = (rgb) => {
    const k = rgb.slice(0, 3).map((v) => v / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
    return 0.2126 * k[0] + 0.7152 * k[1] + 0.0722 * k[2];
  };
  const grund = (element) => {
    const flaechen = [];
    for (let e = element; e; e = e.parentElement) {
      const f = farbe(window.getComputedStyle(e).backgroundColor);
      if (f[3] > 0) flaechen.push(f);
      if (f[3] >= 1) break;
    }
    return flaechen.reverse().reduce((unten, oben) => mische(oben, unten), [255, 255, 255, 1]);
  };
  return [...document.querySelectorAll('[data-probe]')].map((element) => {
    const hinten = grund(element);
    const a = helligkeit(mische(farbe(window.getComputedStyle(element).color), hinten));
    const b = helligkeit(hinten);
    return { probe: element.dataset.probe, kontrast: Math.round(((Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05)) * 100) / 100 };
  });
}

/** Zeigt die Proben in einem Kasten über der Seite und liefert die mit weniger als 4,5:1 */
async function schwacheProben(page, proben, flaeche = '#ffffff') {
  await page.waitForLoadState('networkidle');
  await page.evaluate(([html, hintergrund]) => {
    document.getElementById('farbproben')?.remove();
    const kasten = document.createElement('div');
    kasten.id = 'farbproben';
    kasten.style.cssText = `position:fixed;inset:0;z-index:2147483647;overflow:auto;padding:8px;background:${hintergrund}`;
    kasten.innerHTML = html;
    document.body.appendChild(kasten);
  }, [proben.join(''), flaeche]);
  const werte = await page.evaluate(kontrastDerProben);
  expect(werte).toHaveLength(proben.length);
  return werte.filter((w) => w.kontrast < 4.5).map((w) => `${w.probe} ${w.kontrast}:1`);
}

/** Probe: das Element mit data-probe in `html` bekommt den Namen */
const probe = (name, html) => html.replace('data-probe', `data-probe="${name}"`);

test('Kontrast: Status-, Fehler- und Hinweisfarben auf ihren Flächen (Planung)', async ({ page }) => {
  await anmelden(page, 'admin');
  expect(await schwacheProben(page, [
    probe('settings-status-error', '<div class="settings-status settings-status-error" data-probe>Fehler</div>'),
    probe('settings-status-info', '<div class="settings-status settings-status-info" data-probe>Hinweis</div>'),
    probe('settings-status-success', '<div class="settings-status settings-status-success" data-probe>Gespeichert</div>'),
    probe('konto-status-fehler', '<div class="konto-status konto-status-fehler" data-probe>Fehler</div>'),
    probe('zf-abschalten-start', '<button type="button" class="zf-abschalten-start" data-probe>Abschalten</button>'),
    probe('zf-warnung-gefahr', '<div class="zf-warnung zf-warnung-gefahr"><p data-probe>Achtung</p></div>'),
    probe('settings-badge-off', '<span class="settings-badge settings-badge-off" data-probe>Aus</span>'),
    probe('btn-2fa-zuruecksetzen', '<button type="button" class="btn-2fa-zuruecksetzen" data-probe>Zurücksetzen</button>'),
    probe('abo-status--blocked', '<span class="abo-status abo-status--blocked" data-probe>Gesperrt</span>'),
    probe('inline-status-success', '<span class="inline-status inline-status-success" data-probe>OK</span>'),
    probe('backup-status-error', '<span class="backup-status-error" data-probe>Fehler</span>'),
    probe('load-hint--danger', '<div class="load-hint load-hint--danger"><div class="load-hint-title" data-probe>Konflikt</div></div>'),
    probe('load-hint--text-danger', '<div class="load-hint load-hint--danger load-hint--text-danger"><div class="load-hint-text" data-probe>Text</div></div>'),
    probe('vorschau-schicht-lead', '<span class="vorschau-schicht-lead" data-probe>Leitung</span>'),
    probe('vorschau-bereich-leads', '<span class="vorschau-bereich-leads" data-probe>2 Leitungen</span>'),
    probe('urlaub-team-konflikt-titel', '<div class="urlaub-team-konflikt"><div class="urlaub-team-konflikt-titel" data-probe>Überschneidung</div></div>'),
    probe('details-role is-lead', '<span class="details-role is-lead" data-probe>Leitung</span>'),
    probe('details-warning', '<span class="details-warning" data-probe>Warnung</span>'),
    probe('berichte-absence', '<span class="berichte-absence" data-probe>Abwesend</span>'),
    probe('auslastung-optimal', '<div class="stat-row"><strong class="auslastung-optimal" data-probe>100 %</strong></div>'),
    probe('auslastung-voll', '<div class="stat-row"><strong class="auslastung-voll" data-probe>110 %</strong></div>'),
    probe('rule-availability is-available', '<span class="rule-availability is-available" data-probe>Verfügbar</span>'),
    probe('rule-status-toggle', '<button type="button" class="rule-status-toggle" data-probe>Inaktiv</button>'),
    probe('status-skipped', '<span class="status-badge status-skipped" data-probe>Übersprungen</span>'),
    probe('freigabe-status-mail', '<span class="freigabe-status-mail" data-probe>E-Mail</span>'),
    probe('freigabe-status-manuell', '<span class="freigabe-status-manuell" data-probe>Manuell</span>'),
    probe('freigabe-ohne-mail-hinweis', '<p class="freigabe-ohne-mail-hinweis" data-probe>Ohne E-Mail</p>'),
    probe('freigabe-knopf-warnung', '<button type="button" class="btn-primary freigabe-knopf-warnung" data-probe>Freigeben</button>'),
    probe('vorschlag-warnung', '<span class="vorschlag-warnung" data-probe>Warnung</span>'),
    probe('arbzg ist-ok (Schnellerstellung)', '<div id="quick-arbzg-hinweis" class="arbzg-hinweis ist-ok"><span data-probe>Pause reicht</span></div>'),
    probe('arbzg ist-ok (Bearbeiten)', '<div id="edit-schicht-arbzg-hinweis" class="arbzg-hinweis ist-ok" data-probe>Pause reicht</div>'),
    probe('dialog-box-choice-danger', '<button type="button" class="dialog-box-choice-danger" data-probe>Löschen</button>'),
    probe('btn-remove-assignment', '<button type="button" class="btn-remove-assignment" data-probe>×</button>'),
    probe('custom-error-title', '<h3 class="custom-error-title" data-probe>Gesperrt</h3>'),
  ])).toEqual([]);
});

test('Kontrast: Status-, Fehler- und Hinweisfarben in Portal, Update, Passwort und Display', async ({ page }) => {
  await anmelden(page, 'mitarbeiter');
  expect(await schwacheProben(page, [
    probe('day-absence-type', '<div class="day-absence"><div class="day-absence-type" data-probe>Urlaub</div></div>'),
    probe('utilization-warn', '<span class="stat-value utilization-warn" data-probe>110 %</span>'),
    probe('utilization-off', '<span class="stat-value utilization-off" data-probe>130 %</span>'),
    probe('profile-email-msg is-error', '<p class="profile-email-msg is-error" data-probe>Fehler</p>'),
    probe('profile-email-msg is-success', '<p class="profile-email-msg is-success" data-probe>Gespeichert</p>'),
    probe('nav-badge', '<span class="nav-badge" data-probe>3</span>'),
    probe('copy-ok', '<button type="button" class="copy-ok" data-probe>Kopiert</button>'),
  ])).toEqual([]);

  // Ohne Skripte: die Seiten leiten ohne Anmeldung oder Update sonst weiter
  await page.route('**/*.js*', (route) => route.abort());
  await page.goto('/update.html');
  expect(await schwacheProben(page, [
    probe('success-icon', '<div class="status-icon success-icon" data-probe>✓</div>'),
    probe('error-icon', '<div class="status-icon error-icon" data-probe>✗</div>'),
    probe('status-section success', '<div class="status-section success"><h2 data-probe>Fertig</h2></div>'),
    probe('status-section error', '<div class="status-section error"><h2 data-probe>Fehler</h2></div>'),
    probe('backup-confirmed', '<div class="backup-confirmed" data-probe>Gesichert</div>'),
    probe('backup-done', '<button type="button" class="btn-secondary backup-done" data-probe>Gesichert</button>'),
    probe('confirmed-icon', '<span class="confirmed-icon" data-probe>✓</span>'),
    probe('result-icon', '<div class="result-item success"><span class="result-icon" data-probe>✓</span></div>'),
  ])).toEqual([]);

  await page.goto('/change-password.html');
  expect(await schwacheProben(page, ['weak', 'medium', 'strong']
    .map((stufe) => probe(`strength-text-${stufe}`, `<span class="strength-text-${stufe}" data-probe>Stärke</span>`)))).toEqual([]);

  await page.goto('/reset-password.html#token=x');
  expect(await schwacheProben(page, [probe('state-success', '<p class="state-success" data-probe>Fertig</p>')])).toEqual([]);

  await page.goto('/display.html');
  const display = [
    probe('alert-error', '<div class="alert alert-error" data-probe>Fehler</div>'),
    probe('alert-success', '<div class="alert alert-success" data-probe>OK</div>'),
    probe('footer-fehler', '<span class="footer-refresh footer-fehler" data-probe>Fehler</span>'),
  ];
  expect(await schwacheProben(page, display, 'var(--display-card-bg)')).toEqual([]);
  await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
  expect(await schwacheProben(page, display, 'var(--display-card-bg)')).toEqual([]);
});

test('Teamkalender im Portal: Abwesenheitstypen in heller Farbe bleiben lesbar', async ({ page }) => {
  const admin = await getAuthToken(LOGINS.admin);
  // Eigener heller Typ und eigener Mitarbeiter, damit andere Specs nichts davon sehen
  await apiOk('POST', admin, '/leave/admin/absence-types', { name: 'Zugang Gelb', color: '#facc15', requires_approval: false });
  await apiOk('POST', admin, '/employees', {
    id: 'ma-zugang', name: 'Zora Zugang', weekly_hours: 20, area_ids: ['b-kasse'], work_days: [1, 2, 3, 4, 5],
    skip_user_creation: true, send_invitation_email: false,
  });
  const tag = date(plusTage(montag(18), 1));
  await apiOk('POST', admin, '/absences', { employee_id: 'ma-zugang', type_id: 'zugang_gelb', start_date: tag, end_date: tag });

  await anmelden(page, 'mitarbeiter');
  await page.getByRole('button', { name: 'Urlaub', exact: true }).first().click();
  await page.locator('#btn-team-kalender').click();
  const dialog = page.locator('#modal-team-kalender');
  // Nicht selbst beantragbare Typen zeigt das Portal grau als „Abwesend“, auch das muss lesbar sein
  await expect(dialog.locator('.urlaub-team-eintrag', { hasText: 'Zora Zugang' }).locator('.urlaub-team-typ')).toBeVisible();
  const befunde = [];
  await pruefe(page, 'Teamkalender', befunde);
  expect(befunde).toEqual([]);
});

test('Mitarbeiterauswahl per Tastatur: Fokus bleibt auf dem umgeschalteten Eintrag', async ({ page }) => {
  const tag = plusTage(montag(17), 1);
  const { year, week } = isoWoche(tag);
  const token = await getAuthToken(LOGINS.admin);
  await apiPost(token, '/shifts', {
    year, week, weekday: 2, area_id: 'b-kasse', name: 'Zugang Fokus',
    start_time: '09:00', end_time: '12:00', hours: 3, required_staff: 2, needs_lead: 0, color: '#2563eb',
  });
  await anmelden(page, 'admin');
  await oeffneTag(page, tag);
  await karte(page, tag, 'Zugang Fokus').locator('.btn-icon-edit').focus();
  await page.keyboard.press('Enter');
  const dialog = page.locator('#modal-mitarbeiter-auswahl');
  await expect(dialog).toBeVisible();

  const id = await dialog.locator('.ma-auswahl-eintrag:not(.ist-gesperrt)').first().getAttribute('data-employee-id');
  const eintrag = dialog.locator(`.ma-auswahl-eintrag[data-employee-id="${id}"]`);
  await eintrag.focus();
  await page.keyboard.press('Enter');
  await expect(eintrag).toHaveClass(/ist-zugewiesen/);
  await expect(eintrag).toBeFocused();
  await page.keyboard.press(' ');
  await expect(eintrag).not.toHaveClass(/ist-zugewiesen/);
  await expect(eintrag).toBeFocused();
});

test('Dialog schließen: Fokus auf den Knopf der neu gezeichneten Schicht', async ({ page }) => {
  const tag = plusTage(montag(17), 4);
  const { year, week } = isoWoche(tag);
  const token = await getAuthToken(LOGINS.admin);
  await apiPost(token, '/shifts', {
    year, week, weekday: 5, area_id: 'b-kasse', name: 'Zugang Rueckkehr',
    start_time: '09:00', end_time: '12:00', hours: 3, required_staff: 2, needs_lead: 0, color: '#2563eb',
  });
  await anmelden(page, 'admin');
  await oeffneTag(page, tag);
  const knopf = () => karte(page, tag, 'Zugang Rueckkehr').locator('.btn-icon-edit');
  const vorher = await knopf().elementHandle();
  await knopf().focus();
  await page.keyboard.press('Enter');
  const dialog = page.locator('#modal-mitarbeiter-auswahl');
  await expect(dialog).toBeVisible();
  // Zuweisen zeichnet die Planung neu, der Knopf von vorher ist danach weg
  const eintrag = dialog.locator('.ma-auswahl-eintrag:not(.ist-gesperrt)').first();
  await eintrag.click();
  await expect(eintrag).toHaveClass(/ist-zugewiesen/);
  await expect.poll(() => vorher.evaluate((e) => e.isConnected)).toBe(false);
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(knopf()).toBeFocused();
});

test('Schnellerstellung per Tastatur: Fokus bleibt auf der umgeschalteten Mitarbeiterkarte', async ({ page }) => {
  await anmelden(page, 'admin');
  await page.locator('#smartshifts-wizard').click();
  const dialog = page.locator('#modal-quick-create-shift');
  await expect(dialog).toBeVisible();
  await page.locator('#quick-name').fill('Zugang Schnell');
  await page.locator('#quick-bereich').selectOption('b-kasse');
  await page.locator('#quick-von').fill('08:00');
  await page.locator('#quick-bis').fill('12:00');
  if (!(await dialog.locator('.quick-wochentag').first().isChecked())) await dialog.locator('.quick-wochentag-label').first().click();
  const karteMa = dialog.locator('.quick-ma-karte').first();
  await expect(karteMa).toBeVisible();
  const id = await karteMa.getAttribute('data-employee-id');
  const gleiche = dialog.locator(`.quick-ma-karte[data-employee-id="${id}"]`);
  await gleiche.focus();
  await page.keyboard.press('Enter');
  await expect(gleiche).toHaveClass(/ist-zugewiesen/);
  await expect(gleiche).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(gleiche).not.toHaveClass(/ist-zugewiesen/);
  await expect(gleiche).toBeFocused();
});

test('Bereich über das Zähler-Badge: Fokus im Reiter Mitarbeiter', async ({ page }) => {
  await anmelden(page, 'admin');
  await oeffneTab(page, 'bereiche');
  await page.locator('.area-count-badge').first().focus();
  await page.keyboard.press('Enter');
  await expect(page.locator('#modal-bereich')).toBeVisible();
  await expect(page.locator('#bereich-tab-mitarbeiter')).toBeVisible();
  await expect(page.locator('#bereich-mitarbeiter-search')).toBeFocused();
});

test('Escape: Rückfrage im Variantenwähler schließt nur die Rückfrage', async ({ page }) => {
  const tag = plusTage(montag(17), 2);
  const { year, week } = isoWoche(tag);
  const admin = await getAuthToken(LOGINS.admin);
  await apiPost(admin, '/shifts', {
    year, week, weekday: 3, area_id: 'b-kasse', name: 'Zugang Variante',
    start_time: '09:00', end_time: '12:00', hours: 3, required_staff: 1, needs_lead: 0, color: '#2563eb',
  });
  await anmelden(page, 'admin');
  await oeffneTag(page, tag);
  await karte(page, tag, 'Zugang Variante').locator('.btn-icon-variant').click();
  const picker = page.locator('#modal-variante-picker');
  await expect(picker).toBeVisible();
  await page.locator('#variante-custom-bis').fill('');
  await page.locator('#variante-custom-btn').click();
  await expect(page.locator('#custom-alert.active')).toBeVisible();
  // Escape schließt nur die Rückfrage, der Wähler bleibt offen
  await page.keyboard.press('Escape');
  await expect(page.locator('#custom-alert.active')).toHaveCount(0);
  await expect(picker).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(picker).toBeHidden();
});

test('Escape: Neuberechnung nach dem Speichern eines Mitarbeiters', async ({ page }) => {
  const tag = plusTage(montag(17), 2);
  await anmelden(page, 'admin');
  // Antwort des Servers nachgestellt, damit kein echter Mitarbeiter geändert wird
  await page.route(/\/api\.php\/employees\/ma-karl$/, (route) => (route.request().method() === 'PUT'
    ? route.fulfill({ json: { data: { recalc_preview: [{
      type_name: 'Urlaub', start_date: date(tag), end_date: date(tag), status: 'approved', old_days: 1, new_days: 0, delta: -1,
    }] } } })
    : route.continue()));
  await oeffneTab(page, 'mitarbeiter');
  await page.locator('#mitarbeiter-list tr', { hasText: 'Karl Kasse' }).locator('button.btn-icon').first().click();
  await expect(page.locator('#modal-mitarbeiter')).toBeVisible();
  await page.locator('#form-mitarbeiter button[type="submit"]').click();
  const neuberechnung = page.locator('.recalc-overlay');
  await expect(neuberechnung).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(neuberechnung).toHaveCount(0);
});

test('Escape: Kalender-Adresse im Portal', async ({ page }) => {
  // Eigener Mitarbeiter, andere Specs erzeugen Paulas Adresse
  const admin = await getAuthToken(LOGINS.admin);
  await apiOk('POST', admin, '/employees', {
    id: 'ma-zugang-kal', name: 'Kai Kalender', weekly_hours: 20, area_ids: ['b-kasse'], work_days: [1, 2, 3],
    username: 'kai.kalender', password: 'Kalender#Zugang2026', role: 'employee', must_change_password: 0, send_invitation_email: false,
  });
  await apiOk('PUT', admin, '/admin/calendar-tokens/ma-zugang-kal/toggle-access', { allowed: true });
  const token = await getAuthToken('kai.kalender', 'Kalender#Zugang2026');
  await page.goto('/login.html');
  await page.evaluate((t) => sessionStorage.setItem('auth_token', t), token);
  await page.goto('/employee.html');
  await page.locator('[data-tab="profile"]').first().click();
  const knopf = page.locator('#btn-get-calendar-url');
  await knopf.focus();
  await page.keyboard.press('Enter');
  const kalender = page.locator('.calendar-dialog-overlay');
  await expect(kalender).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(kalender).toHaveCount(0);
  await expect(knopf).toBeFocused();
});
