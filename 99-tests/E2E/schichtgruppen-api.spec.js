// @ts-check
const { test, expect } = require('@playwright/test');
const { getAuthToken, apiGet, apiPost, apiDelete, isoWoche } = require('./helpers');

/**
 * Schichtgruppen (Zeitvarianten einer Schicht) über die API.
 */

// ============================================================
// API-Level Tests
// ============================================================

test.describe('Schichtgruppen API', () => {
  // Tests bauen aufeinander auf (gemeinsame IDs, afterAll räumt auf) -> nicht auf Worker verteilen
  test.describe.configure({ mode: 'serial' });
  let token;
  let testSchichtId;
  let varianteId;
  let testGruppeId;

  test.beforeAll(async () => {
    token = await getAuthToken();
  });

  test.afterAll(async () => {
    if (!token) return;
    const ids = [varianteId, testSchichtId].filter(Boolean);
    for (const id of ids) {
      try { await apiDelete(token, `/shifts/${id}`); } catch (_) { /* cleanup */ }
    }
  });

  test('Schicht erstellen für Varianten-Tests', async () => {
    const bereiche = await apiGet(token, '/areas');
    expect(bereiche.length).toBeGreaterThan(0);

    const result = await apiPost(token, '/shifts', {
      area_id: bereiche[0].id,
      name: 'E2E-Gruppe-Test',
      start_time: '08:00',
      end_time: '14:00',
      hours: 6,
      required_staff: 2,
      needs_lead: 0,
      weekday: 1,
      year: isoWoche().year,
      week: isoWoche().week
    });

    expect(result.id).toBeTruthy();
    testSchichtId = result.id;
  });

  test('Variante zu Schicht hinzufügen (POST /shifts/variant)', async () => {
    expect(testSchichtId).toBeTruthy();

    const result = await apiPost(token, '/shifts/variant', {
      parent_shift_id: testSchichtId,
      name: 'E2E-Gruppe-Test Spät',
      start_time: '10:00',
      end_time: '16:00',
      hours: 6,
      required_staff: 1,
      needs_lead: 0
    });

    expect(result.id).toBeTruthy();
    expect(result.group_id).toBeTruthy();
    varianteId = result.id;
    testGruppeId = result.group_id;
  });

  test('Parent-Schicht hat jetzt group_id', async () => {
    expect(testSchichtId).toBeTruthy();
    expect(testGruppeId).toBeTruthy();

    const schichten = await apiGet(token, `/shifts/${isoWoche().year}/${isoWoche().week}`);
    const parent = schichten.find(s => String(s.id) === String(testSchichtId));
    expect(parent).toBeTruthy();
    expect(parent.group_id).toBe(testGruppeId);
  });

  test('Variante löschen reduziert Gruppe und entfernt group_id', async () => {
    expect(varianteId).toBeTruthy();
    expect(testSchichtId).toBeTruthy();

    await apiDelete(token, `/shifts/${varianteId}`);

    const schichten = await apiGet(token, `/shifts/${isoWoche().year}/${isoWoche().week}`);
    const parent = schichten.find(s => String(s.id) === String(testSchichtId));
    expect(parent).toBeTruthy();
    expect(parent.group_id).toBeFalsy();

    varianteId = null;
  });
});

// ============================================================
// API: Standalone → Gruppe → Standalone Lifecycle
// ============================================================

test.describe('Schichtgruppen Lifecycle', () => {
  test.describe.configure({ mode: 'serial' });
  let token;
  let baseId;
  let variantId;
  let gruppeId;

  test.beforeAll(async () => {
    token = await getAuthToken();
  });

  test.afterAll(async () => {
    if (!token) return;
    for (const id of [variantId, baseId].filter(Boolean)) {
      try { await apiDelete(token, `/shifts/${id}`); } catch (_) { /* cleanup */ }
    }
  });

  test('Standalone-Schicht erstellen', async () => {
    const bereiche = await apiGet(token, '/areas');
    const result = await apiPost(token, '/shifts', {
      area_id: bereiche[0].id,
      name: 'E2E-Lifecycle',
      start_time: '07:00',
      end_time: '13:00',
      hours: 6,
      required_staff: 1,
      needs_lead: 0,
      weekday: 2,
      year: isoWoche().year,
      week: isoWoche().week
    });

    baseId = result.id;

    const all = await apiGet(token, `/shifts/${isoWoche().year}/${isoWoche().week}`);
    const schicht = all.find(s => String(s.id) === String(baseId));
    expect(schicht.group_id).toBeFalsy();
  });

  test('Variante hinzufügen erzeugt group_id auf beiden', async () => {
    const variant = await apiPost(token, '/shifts/variant', {
      parent_shift_id: baseId,
      name: 'E2E-Lifecycle Variante',
      start_time: '09:00',
      end_time: '15:00',
      hours: 6,
      required_staff: 1,
      needs_lead: 0
    });

    variantId = variant.id;
    gruppeId = variant.group_id;

    const all = await apiGet(token, `/shifts/${isoWoche().year}/${isoWoche().week}`);
    const parent = all.find(s => String(s.id) === String(baseId));
    expect(parent.group_id).toBe(gruppeId);

    const child = all.find(s => String(s.id) === String(variantId));
    expect(child.group_id).toBe(gruppeId);
  });

  test('Variante löschen macht Überlebenden wieder standalone', async () => {
    await apiDelete(token, `/shifts/${variantId}`);
    variantId = null;

    const all = await apiGet(token, `/shifts/${isoWoche().year}/${isoWoche().week}`);
    const survivor = all.find(s => String(s.id) === String(baseId));
    expect(survivor).toBeTruthy();
    expect(survivor.group_id).toBeFalsy();
  });
});
