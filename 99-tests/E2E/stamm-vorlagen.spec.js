// @ts-check
const { test, expect } = require('@playwright/test');
const { anmelden, apiGet, bestaetigen, date, isoWoche, oeffneTab, plusTage } = require('./helpers');

/**
 * Vorlagen: Woche als Vorlage speichern, ansehen und anwenden, Wochen und Tage
 * importieren, wiederkehrende Schichten generieren.
 * Alle Zielwochen liegen im nächsten Jahr ab KW 30, die anderen Specs planen nur
 * in der aktuellen und der nächsten Woche.
 */

const JAHR = new Date().getFullYear() + 1;

test.describe.configure({ mode: 'serial' });

/** Montag der ISO-Kalenderwoche `week` im Jahr `year` */
function montagDerWoche(year, week) {
  const vierterJanuar = new Date(year, 0, 4);
  const montagKw1 = plusTage(vierterJanuar, -((vierterJanuar.getDay() + 6) % 7));
  return plusTage(montagKw1, (week - 1) * 7);
}

async function schichtenDerWoche(token, week) {
  return apiGet(token, `/shifts/${JAHR}/${week}`);
}

/** Bestätigt die App-eigene Meldung und prüft ihren Text. */
async function meldungBestaetigen(page, text) {
  await expect(page.locator('#custom-alert-message')).toContainText(text);
  await page.locator('#custom-alert-ok').click();
  await expect(page.locator('#custom-alert')).not.toHaveClass(/active/);
}

/** Öffnet in der Planung das Menü "Vorlagen". Es wird erst kurz nach dem Rendern eingerichtet. */
async function vorlagenMenue(page) {
  const menue = page.locator('#vorlagen-dropdown-menu');
  await expect(async () => {
    if (!(await menue.isVisible())) await page.locator('#vorlagen-dropdown-btn').click();
    await expect(menue).toBeVisible({ timeout: 1000 });
  }).toPass();
  return menue;
}

/** Springt in der Planung zur Kalenderwoche `week` im Jahr JAHR. */
async function zeigeWoche(page, week) {
  await expect(page.locator('#smartshifts-kw-list .kw-item.active')).toBeVisible();
  const jahrAuswahl = page.locator('#smartshifts-year-dropdown');
  if ((await jahrAuswahl.inputValue()) !== String(JAHR)) {
    // Ein Jahreswechsel springt auf KW 1 des Jahres
    await jahrAuswahl.selectOption(String(JAHR));
    await expect(page.locator(`#smartshifts-kw-list .kw-item.active[data-week="1"][data-year="${JAHR}"]`)).toBeVisible();
  }
  await page.locator('#smartshifts-kw-dropdown').selectOption(String(week));
  await expect(page.locator(`#smartshifts-kw-list .kw-item.active[data-week="${week}"][data-year="${JAHR}"]`)).toBeVisible();
}

test('Woche als Vorlage speichern, ansehen, als Favorit markieren und anwenden', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await expect(page.locator('#smartshifts-kw-list .kw-item.active')).toBeVisible();

  const menue = await vorlagenMenue(page);
  await menue.locator('#vorlagen-save-week').click();
  const speichern = page.locator('#modal-save-template');
  await expect(speichern).toBeVisible();
  await speichern.locator('#template-name').fill('Stamm-Vorlage');
  await speichern.locator('#template-description').fill('Für die E2E-Prüfung');
  await speichern.getByRole('button', { name: 'Template speichern' }).click();
  await meldungBestaetigen(page, 'Template "Stamm-Vorlage" erfolgreich gespeichert!');
  await expect(speichern).toBeHidden();

  const vorlage = (await apiGet(token, '/week-templates')).find((t) => t.name === 'Stamm-Vorlage');
  expect(vorlage.description).toBe('Für die E2E-Prüfung');
  expect(vorlage.shift_count).toBeGreaterThanOrEqual(10);

  await oeffneTab(page, 'vorlagen');
  const eintrag = page.locator('.wochen-template-item', { hasText: 'Stamm-Vorlage' });
  await eintrag.getByRole('button', { name: 'Favorit', exact: true }).click();
  await expect(eintrag.getByRole('button', { name: 'Kein Favorit' })).toBeVisible();
  const favorit = await apiGet(token, `/week-templates/${vorlage.id}`);
  expect(Boolean(favorit.is_favorite)).toBe(true);

  await eintrag.getByRole('button', { name: 'Vorschau' }).click();
  const vorschau = page.locator('#modal-template-vorschau');
  await expect(vorschau).toBeVisible();
  await expect(vorschau.locator('#vorschau-template-name')).toHaveText('Stamm-Vorlage');
  await expect(vorschau.locator('#vorschau-beschreibung')).toHaveText('Für die E2E-Prüfung');
  await expect(vorschau.locator('#vorschau-schichten-container')).toContainText('Kasse');
  await expect(vorschau.locator('#vorschau-schichten-container')).toContainText('Spätschicht');

  // Schließen und erneut öffnen, dann aus der Vorschau anwenden
  await vorschau.getByText('Schließen', { exact: true }).click();
  await expect(vorschau).toBeHidden();
  await eintrag.getByRole('button', { name: 'Vorschau' }).click();
  await expect(vorschau).toBeVisible();
  await vorschau.getByRole('button', { name: 'Template anwenden' }).click();
  await expect(vorschau).toBeHidden();

  const laden = page.locator('#modal-template-laden');
  await expect(laden).toBeVisible();
  await expect(laden.locator('#load-template-name')).toHaveText('Stamm-Vorlage');
  await laden.locator('#load-target-kw').fill('30');
  await laden.locator('#load-target-jahr').fill(String(JAHR));
  await expect(laden.locator('#load-hint-title')).toContainText('Schichten werden geladen');
  await laden.locator('#load-ueberschreiben').check();
  await expect(laden.locator('#load-hint-title')).toContainText('Schichten werden überschrieben');
  await laden.locator('#load-ueberschreiben').uncheck();
  await laden.getByRole('button', { name: 'Template laden' }).click();
  await meldungBestaetigen(page, `nach KW 30/${JAHR} geladen`);
  await expect(laden).toBeHidden();

  const schichten = await schichtenDerWoche(token, 30);
  const frueh = schichten.filter((s) => s.name === 'Frühschicht').map((s) => s.weekday).sort();
  expect(frueh).toEqual([1, 2, 3, 4, 5]);
  expect(schichten.filter((s) => s.name === 'Spätschicht' && s.area_id === 'b-lager')).toHaveLength(5);
});

test('Aus einer anderen Woche und von einem einzelnen Tag importieren', async ({ page }) => {
  const token = await anmelden(page, 'admin');

  // Ganze Woche: KW 30 nach KW 31
  await zeigeWoche(page, 31);
  let menue = await vorlagenMenue(page);
  await menue.locator('#vorlagen-import-from').click();
  const importieren = page.locator('#modal-import-week');
  await expect(importieren).toBeVisible();
  await expect(importieren.locator('#import-target-display')).toHaveText(`KW 31/${JAHR}`);
  await expect(importieren.locator('#letzte-woche-info')).toHaveText(`KW 30/${JAHR}`);
  await importieren.locator('input[name="quelle-typ"][value="week"]').check();
  await importieren.locator('#quelle-kw').fill('30');
  await importieren.locator('#quelle-jahr').fill(String(JAHR));
  await importieren.getByRole('button', { name: 'Importieren' }).click();
  await meldungBestaetigen(page, 'Schichten erfolgreich importiert!');
  await expect(importieren).toBeHidden();
  const kw31 = await schichtenDerWoche(token, 31);
  expect(kw31.filter((s) => s.name === 'Frühschicht')).toHaveLength(5);
  expect(kw31.filter((s) => s.name === 'Spätschicht')).toHaveLength(5);

  // Einzelner Tag: Montag aus KW 30 auf den Mittwoch und (ohne Zieltag) auf den Montag von KW 32.
  // Die Vorlage stammt aus der aktuellen Woche; je nach Wochentag liegen dort auch Schichten anderer Specs.
  const montag30 = (await schichtenDerWoche(token, 30)).filter((s) => s.weekday === 1).length;
  await zeigeWoche(page, 32);
  menue = await vorlagenMenue(page);
  await menue.locator('#vorlagen-import-from').click();
  await expect(importieren).toBeVisible();
  await expect(importieren.locator('#ziel-tag-section')).toBeHidden();
  await importieren.locator('input[name="quelle-typ"][value="day"]').check();
  await expect(importieren.locator('#ziel-tag-section')).toBeVisible();
  await expect(importieren.locator('#quelle-kw')).toBeDisabled();
  await importieren.locator('#quelle-datum').fill(date(montagDerWoche(JAHR, 30)));
  await importieren.locator('#ziel-datum').fill(date(plusTage(montagDerWoche(JAHR, 32), 2)));
  await importieren.getByRole('button', { name: 'Importieren' }).click();
  await meldungBestaetigen(page, `${montag30} Schichten erfolgreich importiert!`);

  menue = await vorlagenMenue(page);
  await menue.locator('#vorlagen-import-from').click();
  await expect(importieren).toBeVisible();
  await importieren.locator('input[name="quelle-typ"][value="day"]').check();
  await importieren.locator('#quelle-datum').fill(date(montagDerWoche(JAHR, 30)));
  await importieren.getByRole('button', { name: 'Importieren' }).click();
  await meldungBestaetigen(page, `${montag30} Schichten erfolgreich importiert!`);

  const kw32 = await schichtenDerWoche(token, 32);
  expect(kw32.length).toBe(2 * montag30);
  expect(kw32.filter((s) => ['Frühschicht', 'Spätschicht'].includes(s.name)).map((s) => `${s.weekday}:${s.name}`).sort()).toEqual([
    '1:Frühschicht', '1:Spätschicht', '3:Frühschicht', '3:Spätschicht',
  ]);
});

test('Vorlage aus dem Menü der Planung auf die angezeigte Woche laden', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await zeigeWoche(page, 33);
  const menue = await vorlagenMenue(page);
  const eintrag = menue.locator('#vorlagen-templates-list button', { hasText: 'Stamm-Vorlage' });
  await expect(eintrag).toContainText('⭐');
  await eintrag.click();
  const auswahl = page.locator('.dialog-box');
  await expect(auswahl).toContainText(`nach KW 33/${JAHR} geladen`);
  await auswahl.getByRole('button', { name: 'Template laden' }).click();
  await meldungBestaetigen(page, 'Schichten erfolgreich geladen!');
  const kw33 = await schichtenDerWoche(token, 33);
  expect(kw33.filter((s) => s.name === 'Frühschicht')).toHaveLength(5);
  expect(kw33.filter((s) => s.name === 'Spätschicht')).toHaveLength(5);
});

test('"Vorlagen verwalten" im Menü der Planung öffnet den Reiter Vorlagen', async ({ page }) => {
  await anmelden(page, 'admin');
  const menue = await vorlagenMenue(page);
  await menue.locator('#vorlagen-manage').click();
  await expect(page.locator('#tab-vorlagen')).toHaveClass(/active/);
  await expect(menue).toBeHidden();
});

test('Wiederkehrende Schichten generieren, mit geänderten Werten weiter generieren und verwalten', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await oeffneTab(page, 'vorlagen');
  await page.getByRole('button', { name: 'Wiederkehrende Schichten' }).click();
  await expect(page.locator('#subtab-schichtvorlagen')).toBeVisible();

  await page.getByRole('button', { name: 'Schichten generieren' }).click();
  const dialog = page.locator('#modal-weiter-generieren');
  await expect(dialog).toBeVisible();
  await expect(dialog.locator('#gen-modal-title')).toHaveText('Schichten generieren');
  await expect(dialog.locator('#gen-vorlage-select')).toBeVisible();
  await dialog.locator('#gen-bereich').selectOption('b-lager');
  await dialog.locator('#gen-name').fill('Stamm-Inventur');
  await dialog.locator('#gen-von-zeit').fill('07:00');
  await dialog.locator('#gen-bis-zeit').fill('11:00');
  // Die Kästchen sind versteckt, bedient wird die Beschriftung
  for (let tag = 1; tag <= 5; tag++) await dialog.locator(`label:has(#gen-tag-${tag})`).click();
  await dialog.locator('label:has(#gen-tag-6)').click();
  for (let tag = 1; tag <= 7; tag++) await expect(dialog.locator(`#gen-tag-${tag}`)).toBeChecked({ checked: tag === 6 });
  await dialog.getByRole('button', { name: 'Nächstes Jahr' }).click();
  await expect(dialog.locator('#gen-von-kw')).toHaveValue('1');
  await dialog.locator('#gen-von-kw').fill('40');
  await dialog.locator('#gen-von-jahr').fill(String(JAHR));
  await dialog.locator('#gen-bis-kw').fill('41');
  await dialog.locator('#gen-bis-jahr').fill(String(JAHR));
  await dialog.getByRole('button', { name: 'Aktualisieren' }).click();
  await expect(dialog.locator('#gen-vorschau-text')).toContainText('~2 Schichten werden generiert');
  await dialog.locator('#gen-save-as-vorlage').check();
  await dialog.getByRole('button', { name: 'Generieren' }).click();
  await meldungBestaetigen(page, '2 Schichten erfolgreich generiert!');
  await expect(dialog).toBeHidden();

  for (const week of [40, 41]) {
    const inventur = (await schichtenDerWoche(token, week)).filter((s) => s.name === 'Stamm-Inventur');
    expect(inventur.map((s) => `${s.weekday} ${s.start_time}-${s.end_time} ${s.area_id}`))
      .toEqual(['6 07:00-11:00 b-lager']);
  }

  // Bestehende Vorlage mit geändertem Wochentag und geänderter Endzeit weiter generieren.
  // Die Vorlage gilt nur für den ursprünglichen Zeitraum (KW 40 bis 41).
  const eintrag = page.locator('.schichtvorlage-item', { hasText: 'Stamm-Inventur' });
  await expect(eintrag).toContainText('Wöchentlich: Sa');
  await eintrag.getByRole('button', { name: 'Weiter generieren' }).click();
  await expect(dialog).toBeVisible();
  await expect(dialog.locator('#gen-modal-title')).toHaveText('Weitere Schichten generieren');
  await expect(dialog.locator('#gen-vorlage-name')).toHaveText('Stamm-Inventur');
  await expect(dialog.locator('#gen-vorlage-select')).toBeHidden();
  await expect(dialog.locator('#gen-bis-zeit')).toHaveValue('11:00');
  await expect(dialog.locator('#gen-tag-6')).toBeChecked();
  await dialog.locator('label:has(#gen-tag-6)').click();
  await dialog.locator('label:has(#gen-tag-7)').click();
  await dialog.locator('#gen-bis-zeit').fill('12:00');
  await dialog.locator('#gen-von-kw').fill('40');
  await dialog.locator('#gen-von-jahr').fill(String(JAHR));
  await dialog.locator('#gen-bis-kw').fill('41');
  await dialog.locator('#gen-bis-jahr').fill(String(JAHR));
  await dialog.getByRole('button', { name: 'Aktualisieren' }).click();
  await expect(dialog.locator('#gen-vorschau-text')).toContainText('~2 Schichten werden generiert');
  await dialog.getByRole('button', { name: 'Generieren' }).click();
  await meldungBestaetigen(page, '2 Schichten erfolgreich generiert!');
  await expect(dialog).toBeHidden();
  for (const week of [40, 41]) {
    const inventur = (await schichtenDerWoche(token, week)).filter((s) => s.name === 'Stamm-Inventur');
    expect(inventur.map((s) => `${s.weekday} ${s.start_time}-${s.end_time}`).sort())
      .toEqual(['6 07:00-11:00', '7 07:00-12:00']);
  }

  // Abbrechen schließt den Dialog ohne Generierung
  await eintrag.getByRole('button', { name: 'Weiter generieren' }).click();
  await expect(dialog).toBeVisible();
  await dialog.getByRole('button', { name: 'Abbrechen' }).click();
  await expect(dialog).toBeHidden();

  // Deaktivieren, dann löschen
  await eintrag.getByRole('button', { name: 'Deaktivieren' }).click();
  await meldungBestaetigen(page, '');
  await expect(eintrag.getByRole('button', { name: 'Aktivieren' })).toBeVisible();
  const vorlage = (await apiGet(token, '/shift-templates')).find((v) => v.name === 'Stamm-Inventur');
  expect(Boolean(vorlage.active)).toBe(false);

  await eintrag.getByRole('button', { name: 'Löschen' }).click();
  await bestaetigen(page);
  await meldungBestaetigen(page, 'Schichtvorlage gelöscht');
  await expect(eintrag).toBeHidden();
  // Bereits generierte Schichten bleiben erhalten
  expect((await schichtenDerWoche(token, 40)).filter((s) => s.name === 'Stamm-Inventur')).toHaveLength(2);
});

test('Template laden: Hinweis zur gewählten Zielwoche, KW 53 nur in Jahren mit 53 Wochen', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await oeffneTab(page, 'vorlagen');
  await page.locator('.wochen-template-item', { hasText: 'Stamm-Vorlage' }).getByRole('button', { name: 'Anwenden' }).click();
  const laden = page.locator('#modal-template-laden');
  await expect(laden).toBeVisible();

  // KW 30 ist seit dem ersten Test belegt; die Planung zeigt eine andere Woche
  const vorhanden = (await schichtenDerWoche(token, 30)).length;
  await laden.locator('#load-target-kw').fill('30');
  await laden.locator('#load-target-jahr').fill(String(JAHR));
  await expect(laden.locator('#load-hint-text')).toContainText(`bereits ${vorhanden} Schichten`);
  await laden.locator('#load-ueberschreiben').check();
  await expect(laden.locator('#load-hint-text')).toContainText(`${vorhanden} Schichten. Diese werden gelöscht`);
  await laden.locator('#load-ueberschreiben').uncheck();

  const jahrMit52 = [JAHR, JAHR + 1, JAHR + 2].find((j) => isoWoche(new Date(j, 11, 28)).week === 52);
  await laden.locator('#load-target-jahr').fill(String(jahrMit52));
  await laden.locator('#load-target-kw').fill('53');
  await expect(laden.locator('#load-hint')).toBeHidden();
  await laden.getByRole('button', { name: 'Template laden' }).click();
  await meldungBestaetigen(page, `${jahrMit52} hat 52 Kalenderwochen`);
  await expect(laden).toBeVisible();
  await laden.getByRole('button', { name: 'Abbrechen' }).click();
  await expect(laden).toBeHidden();
});

test('Wochenvorlage löschen', async ({ page }) => {
  const token = await anmelden(page, 'admin');
  await oeffneTab(page, 'vorlagen');
  const eintrag = page.locator('.wochen-template-item', { hasText: 'Stamm-Vorlage' });
  await eintrag.getByRole('button', { name: 'Löschen' }).click();
  await bestaetigen(page);
  await meldungBestaetigen(page, 'Template gelöscht');
  await expect(eintrag).toBeHidden();
  const namen = (await apiGet(token, '/week-templates')).map((t) => t.name);
  expect(namen).not.toContain('Stamm-Vorlage');
});
