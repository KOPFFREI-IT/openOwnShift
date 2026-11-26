/**
 * Gemeinsame Hilfen für die E2E-Tests. Jede Hilfe schlägt fehl, wenn sie ihr
 * Ziel nicht erreicht, statt still weiterzulaufen.
 */
const { expect } = require('@playwright/test');

const BASE_URL = process.env.E2E_BASE_URL || `http://localhost:${process.env.E2E_PORT || '3334'}`;
const API_URL = `${BASE_URL}/api.php`;
const PASSWORT = 'playwright123';

const LOGINS = {
  admin: 'playwright_admin',
  planer: 'playwright_planer',
  urlaubsverwalter: 'playwright_urlaubsverwalter',
  mitarbeiter: 'playwright_user',
};

// ---- Anmeldung ----

async function getAuthToken(username = LOGINS.admin, password = PASSWORT) {
  const resp = await fetch(`${API_URL}/auth/login`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ username, password }),
  });
  const body = await resp.json();
  const token = body?.data?.token;
  if (!token) {
    throw new Error(`Anmeldung als ${username} fehlgeschlagen: ${JSON.stringify(body)}`);
  }
  return token;
}

/**
 * Meldet die Seite über ein API-Token an und öffnet die Startseite der Rolle.
 */
async function anmelden(page, rolle) {
  const token = await getAuthToken(LOGINS[rolle]);
  // Eine noch aktive Anmeldung würde login.html weiterleiten lassen und den
  // folgenden Seitenaufruf abbrechen (net::ERR_ABORTED)
  if (page.url().startsWith('http')) {
    await page.evaluate(() => {
      localStorage.removeItem('auth_token');
      sessionStorage.removeItem('auth_token');
    });
  }
  await page.goto('/login.html');
  await page.evaluate((t) => sessionStorage.setItem('auth_token', t), token);
  const ziel = rolle === 'mitarbeiter' ? '/employee.html' : '/index.php';
  await page.goto(ziel);
  await expect(page).toHaveURL(new RegExp(ziel.replace('.', '\\.')));
  return token;
}

const loginAsAdmin = (page) => anmelden(page, 'admin');
const loginAsPlaner = (page) => anmelden(page, 'planer');
const loginAsUrlaubsverwalter = (page) => anmelden(page, 'urlaubsverwalter');
const loginAsMitarbeiter = (page) => anmelden(page, 'mitarbeiter');

// ---- Oberfläche ----

/**
 * Öffnet einen Tab der Hauptanwendung (data-tab-Wert) und wartet auf dessen Inhalt.
 */
async function oeffneTab(page, tab) {
  // Direkt nach der Anmeldung hängt die Navigation unter Last noch an nichts:
  // ein verlorener Klick wird wiederholt (auf den offenen Reiter ist er folgenlos)
  await expect(async () => {
    await page.locator(`[data-tab="${tab}"]`).first().click();
    await expect(page.locator(`#tab-${tab}`)).toBeVisible({ timeout: 1000 });
  }).toPass({ timeout: 10000 });
}

/**
 * Öffnet in der Planung Woche und Tag von `tag`, auch über einen Jahreswechsel.
 * Die Planung springt beim ersten Laden auf die aktuelle Woche; ein Klick davor
 * würde überschrieben, deshalb erst auf die geladene Wochenleiste warten.
 */
async function oeffneTag(page, tag) {
  const woche = isoWoche(tag);
  await expect(page.locator('#smartshifts-kw-list .kw-item.active')).toBeVisible();
  await expect(page.locator('#smartshifts-day-list .day-item.active')).toBeVisible();
  const year = page.locator('#smartshifts-year-dropdown');
  if ((await year.inputValue()) !== String(woche.year)) {
    await year.selectOption(String(woche.year));
  }
  const week = page.locator(`#smartshifts-kw-list .kw-item[data-week="${woche.week}"][data-year="${woche.year}"]`);
  await week.click();
  await expect(week).toHaveClass(/active/);
  const tagEintrag = page.locator(`#smartshifts-day-list .day-item[data-date="${date(tag)}"]`);
  await tagEintrag.click();
  await expect(tagEintrag).toHaveClass(/active/);
}

/**
 * Karte der Schicht `name` an `tag` (gesucht über die Überschrift, nicht über
 * Warnungstexte); der Tag muss angezeigt sein
 */
function karte(page, tag, name) {
  return page.locator(`.shift-cell[data-date="${date(tag)}"]`).filter({
    has: page.locator('.cell-header-main strong', { hasText: new RegExp(`^${name}$`) }),
  });
}

/** Öffnet Woche und Tag in der Planung und liefert die Karte der Schicht `name` */
async function schichtKarte(page, tag, name) {
  await oeffneTag(page, tag);
  return karte(page, tag, name);
}

/**
 * Erwartet eine Meldung der App mit diesem Text: einen Hinweis (wird mit OK
 * geschlossen) oder eine kurze Einblendung.
 */
async function meldung(page, text, optionen = {}) {
  const hinweis = page.locator('#custom-alert.active', { hasText: text });
  const einblendung = page.locator('.dialog-einblendung', { hasText: text });
  await expect(hinweis.or(einblendung).first()).toBeVisible(optionen);
  if (await hinweis.isVisible()) {
    await page.locator('#custom-alert-ok').click();
    await expect(page.locator('#custom-alert')).not.toHaveClass(/active/);
  }
}

/**
 * Beantwortet die Eingabe-Rückfrage der App (showPrompt).
 */
async function eingeben(page, wert) {
  await expect(page.locator('#custom-prompt')).toHaveClass(/active/);
  await page.locator('#custom-prompt-input').fill(wert);
  await page.locator('#custom-prompt-ok').click();
  await expect(page.locator('#custom-prompt')).not.toHaveClass(/active/);
}

/**
 * Bestätigt den App-eigenen Bestätigungsdialog.
 */
async function bestaetigen(page) {
  const ok = page.locator('#custom-confirm-ok');
  await expect(ok).toBeVisible();
  await ok.click();
  await expect(ok).toBeHidden();
}

// ---- API ----

async function api(method, token, endpoint, body = null) {
  const opts = { method, headers: {} };
  if (token !== null) opts.headers.Authorization = `Bearer ${token}`;
  if (body) {
    opts.headers['Content-Type'] = 'application/json';
    opts.body = JSON.stringify(body);
  }
  const resp = await fetch(`${API_URL}${endpoint}`, opts);
  let data;
  try { data = await resp.json(); } catch { data = null; }
  return { status: resp.status, body: data };
}

/**
 * Nutzdaten einer Antwort: { data } liefert data (docs/api.md).
 * Eine Erfolgsantwort ohne data ist ein Fehler des Servers und lässt den Test scheitern.
 */
function nutzdaten(body, beschreibung) {
  if (body && typeof body === 'object' && !Array.isArray(body) && Object.hasOwn(body, 'data')) return body.data;
  throw new Error(`${beschreibung}: Antwort ohne data: ${JSON.stringify(body)}`);
}

/** Wie api(), erwartet aber einen Erfolg und liefert nur den Inhalt. */
async function apiOk(method, token, endpoint, body = null) {
  const res = await api(method, token, endpoint, body);
  if (res.status >= 400) {
    throw new Error(`${method} ${endpoint} -> ${res.status}: ${JSON.stringify(res.body)}`);
  }
  return nutzdaten(res.body, `${method} ${endpoint}`);
}

const apiRaw = (method, token, endpoint, body = null) => api(method, token, endpoint, body);
const apiRawNoAuth = (method, endpoint, body = null) => api(method, null, endpoint, body);
const apiGet = (token, endpoint) => apiOk('GET', token, endpoint);
const apiPost = (token, endpoint, body) => apiOk('POST', token, endpoint, body);
const apiPut = (token, endpoint, body) => apiOk('PUT', token, endpoint, body);
const apiDelete = (token, endpoint) => apiOk('DELETE', token, endpoint);

// ---- Datum ----

/** Datum als YYYY-MM-DD in lokaler Zeit. */
function date(d) {
  const p = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

function plusTage(d, tage) {
  const neu = new Date(d);
  neu.setDate(neu.getDate() + tage);
  return neu;
}

/** ISO-8601-Kalenderwoche: { year, week } */
function isoWoche(d = new Date()) {
  const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
  const tag = t.getUTCDay() || 7;
  t.setUTCDate(t.getUTCDate() + 4 - tag);
  const year = t.getUTCFullYear();
  return { year, week: Math.ceil(((t - Date.UTC(year, 0, 1)) / 864e5 + 1) / 7) };
}

/** Montag der Woche, die in `wochen` Wochen beginnt (0 = diese Woche). */
function montag(wochen = 0) {
  const heute = new Date();
  return plusTage(heute, -((heute.getDay() + 6) % 7) + 7 * wochen);
}

// ---- Zwei-Faktor ----

/** Aktueller TOTP-Code (RFC 6238, SHA-1, 6 Stellen, 30 s) zu einem Base32-Schlüssel. */
function totp(schluessel, zeit = Date.now()) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const zeichen of schluessel.replace(/=+$/, '').toUpperCase()) {
    bits += alphabet.indexOf(zeichen).toString(2).padStart(5, '0');
  }
  const bytes = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const zaehler = Buffer.alloc(8);
  zaehler.writeBigUInt64BE(BigInt(Math.floor(zeit / 30000)));
  const hash = require('crypto').createHmac('sha1', bytes).update(zaehler).digest();
  const versatz = hash[hash.length - 1] & 0x0f;
  return String((hash.readUInt32BE(versatz) & 0x7fffffff) % 1000000).padStart(6, '0');
}

module.exports = {
  meldung,
  eingeben,
  totp,
  BASE_URL,
  API_URL,
  LOGINS,
  PASSWORT,
  getAuthToken,
  anmelden,
  loginAsAdmin,
  loginAsPlaner,
  loginAsUrlaubsverwalter,
  loginAsMitarbeiter,
  oeffneTab,
  oeffneTag,
  karte,
  schichtKarte,
  bestaetigen,
  api,
  apiOk,
  apiRaw,
  apiRawNoAuth,
  apiGet,
  apiPost,
  apiPut,
  apiDelete,
  date,
  plusTage,
  isoWoche,
  montag,
};
