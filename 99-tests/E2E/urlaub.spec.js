// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, api, apiGet, bestaetigen, date, eingeben, montag, plusTage } = require('./helpers');

/**
 * Urlaubsantrag im Mitarbeiterportal und Bearbeitung durch die Urlaubsverwaltung.
 * Antragstellerin ist Paula Portal (Mo-Fr, 30 Tage Anspruch).
 */

test.describe.configure({ mode: 'serial' });

async function beantragen(page, von, bis, note) {
  await page.getByRole('button', { name: 'Urlaub', exact: true }).first().click();
  // Bereit, sobald das Kontingent geladen ist
  await expect(page.getByText(/von \d+ Tagen noch beantragbar/).first()).toBeVisible();
  await page.locator('#btn-urlaub-beantragen').click();
  await expect(page.locator('#modal-urlaubsantrag')).toBeVisible();
  await page.locator('#urlaub-typ').selectOption('vacation');
  await page.locator('#urlaub-von').evaluate((e, d) => e._flatpickr.setDate(d, true), date(von));
  await page.locator('#urlaub-bis').evaluate((e, d) => e._flatpickr.setDate(d, true), date(bis));
  await page.locator('#urlaub-notiz').fill(note);
  await page.locator('#btn-submit-urlaubsantrag').click();
}

async function antrag(token, von) {
  const antraege = await apiGet(token, '/leave/requests/mine');
  return antraege.find((a) => a.start_date === date(von));
}

async function urlaubskonto(token, year) {
  const { allowances } = await apiGet(token, `/leave/allowance?year=${year}`);
  return allowances.find((k) => k.absence_type_id === 'vacation');
}

/** Zeitraum so, wie die App ihn anzeigt (z. B. "30.11.2026 - 1.12.2026") */
function zeitraum(von, bis) {
  const tt = { day: '2-digit', month: '2-digit', year: 'numeric' };
  return `${von.toLocaleDateString('de-DE', tt)} - ${bis.toLocaleDateString('de-DE', tt)}`;
}

function antragskarte(page, von, bis) {
  return page.locator('#offene-antraege-container > div > div').filter({ hasText: zeitraum(von, bis) });
}

test('Genehmigter Antrag belastet das Urlaubskonto als geplant', async ({ page, browser }) => {
  // Eine Arbeitswoche, am Jahresende nur bis zum 31.12.: das Konto zählt je Jahr
  const von = montag(6);
  const year = von.getFullYear();
  let bis = plusTage(von, 4);
  while (bis.getFullYear() !== year) bis = plusTage(bis, -1);

  const paula = await anmelden(page, 'mitarbeiter');
  // Other specs plan Paula's leave in later weeks; near the year end those fall
  // into the same year, so only the change counts
  const vorher = await urlaubskonto(paula, year);
  await beantragen(page, von, bis, 'Familienbesuch');

  // Feiertage in der Woche zählen nicht; die Tage des Antrags sind der Maßstab
  await expect.poll(async () => (await antrag(paula, von))?.status).toBe('requested');
  const tage = (await antrag(paula, von)).days;
  expect(tage).toBeGreaterThan(0);
  expect(tage).toBeLessThanOrEqual(5);
  await expect(page.getByText(new RegExp(`${zeitraum(von, bis)} \\(${tage} Tage?\\)`))).toBeVisible();
  // Die Kontokarte nennt die offenen Tage (Feld requested); fällt der Antrag ins
  // nächste Jahr, steht das in dessen Vorschau
  await expect(page.getByText(/Beantragt: \d/).first()).toBeVisible();
  expect((await urlaubskonto(paula, year)).requested - vorher.requested).toBe(tage);

  const verwaltung = await browser.newPage();
  await anmelden(verwaltung, 'urlaubsverwalter');
  await verwaltung.locator('[data-tab="urlaub-admin"]').first().click();
  const karte = antragskarte(verwaltung, von, bis);
  await expect(karte).toContainText('Paula Portal');
  await karte.getByRole('button', { name: /Genehmigen/ }).click();
  await bestaetigen(verwaltung);
  await expect(karte).toHaveCount(0);
  await verwaltung.close();

  expect((await antrag(paula, von)).status).toBe('approved');
  const konto = await urlaubskonto(paula, year);
  expect(konto.requested).toBe(vorher.requested);
  expect(konto.planned - vorher.planned).toBe(tage);
});

test('Abgelehnter Antrag gibt die Tage zurück und nennt den Grund', async ({ page, browser }) => {
  const von = montag(8);
  const year = von.getFullYear();
  // Both days in the same year (the account counts per year)
  const bis = plusTage(von, 1).getFullYear() === year ? plusTage(von, 1) : von;

  const paula = await anmelden(page, 'mitarbeiter');
  const geplantVorher = (await urlaubskonto(paula, year)).planned;
  await beantragen(page, von, bis, 'Kurzurlaub');
  await expect.poll(async () => (await antrag(paula, von))?.status).toBe('requested');

  const verwaltung = await browser.newPage();
  await anmelden(verwaltung, 'urlaubsverwalter');
  await verwaltung.locator('[data-tab="urlaub-admin"]').first().click();
  const karte = antragskarte(verwaltung, von, bis);
  await karte.getByRole('button', { name: /Ablehnen/ }).click();
  await eingeben(verwaltung, 'Inventur');
  await expect(karte).toHaveCount(0);
  await verwaltung.close();

  const abgelehnt = await antrag(paula, von);
  expect(abgelehnt.status).toBe('rejected');
  expect(abgelehnt.rejection_reason).toBe('Inventur');
  const konto = await urlaubskonto(paula, year);
  expect(konto.requested).toBe(0);
  expect(konto.planned).toBe(geplantVorher);
});

test('Antrag ohne ausreichende Vorlaufzeit wird abgewiesen', async ({ page }) => {
  // Ein Werktag in zwei bis vier Tagen; verlangt sind 7 Tage Vorlauf
  let von = plusTage(new Date(), 2);
  while (von.getDay() === 0 || von.getDay() === 6) von = plusTage(von, 1);

  const paula = await anmelden(page, 'mitarbeiter');

  // Die Datumsauswahl bietet erst Tage nach der Vorlaufzeit an
  await page.getByRole('button', { name: 'Urlaub', exact: true }).first().click();
  await page.locator('#btn-urlaub-beantragen').click();
  await page.locator('#urlaub-typ').selectOption('vacation');
  const fruehester = await page.locator('#urlaub-von').evaluate((e) => e._flatpickr.config.minDate.getTime());
  expect(fruehester).toBe(new Date(date(plusTage(new Date(), 7)) + 'T00:00:00').getTime());

  // Der Server weist einen direkt gesendeten Antrag ebenso ab
  const antwort = await api('POST', paula, '/leave/requests', {
    type_id: 'vacation', start_date: date(von), end_date: date(von), note: 'Spontan frei',
  });
  expect(antwort.status).toBe(400);
  expect(antwort.body.error.message).toContain('Vorlauf');
  expect(await antrag(paula, von)).toBeUndefined();
});
