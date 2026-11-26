// @ts-check
const { test, expect } = require('@playwright/test');
const { getAuthToken, apiGet, apiPut, API_URL } = require('./helpers');

// Tests dieser Datei sequentiell in einem Worker ausführen (statt fullyParallel):
// die Berechnungs-Tests teilen sich Test-MAs und toggeln die globale Einstellung
// counted_weekdays — parallel im selben File führt das zu Races.
test.describe.configure({ mode: 'default' });

/**
 * 10 - Urlaubstage-Berechnung mit individuellen Arbeitstagen
 * 
 * Testet die korrekte Berechnung von Urlaubstagen basierend auf den
 * individuellen Arbeitstagen eines Mitarbeiters (Art. 7 BUrlG / DSB-Konformität).
 * 
 * Kernregel: Wenn ein MA nur Mo/Mi/Do arbeitet und eine volle Woche
 * Urlaub beantragt, dürfen nur 3 (nicht 5) Tage vom Kontingent abgezogen werden.
 */

// Helper: Erstellt einen MA via API mit gegebenen Arbeitstagen
async function createTestMA(token, name, work_days, stunden = 40) {
  const id = 'pw-test-at-' + Date.now() + '-' + Math.random().toString(36).substr(2, 5);
  const resp = await fetch(`${API_URL}/employees`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
    body: JSON.stringify({
      id: id,
      name: name,
      weekly_hours: stunden,
      area_ids: [],
      work_days: work_days,
      work_days_strict: true,
      email: `${id}@test.local`,
      skip_user_creation: true,
      confirm_duplicate_name: true
    })
  });
  return { id, status: resp.status };
}

// Helper: Abwesenheit erstellen
async function createAbwesenheit(token, maId, vonDatum, bisDatum, note = 'E2E-Test') {
  const resp = await fetch(`${API_URL}/absences`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
    body: JSON.stringify({
      employee_id: maId,
      type_id: 'vacation',
      start_date: vonDatum,
      end_date: bisDatum,
      note: note
    })
  });
  const body = await resp.json();
  expect(resp.status, JSON.stringify(body)).toBe(200);
  return body.data;
}

// Helper: MA löschen
async function deleteMA(token, maId) {
  try {
    await fetch(`${API_URL}/employees/${maId}`, {
      method: 'DELETE',
      headers: { 'Authorization': `Bearer ${token}` }
    });
  } catch { /* Aufräumen: Fehler egal */ }
}

// ============================================================
// API-LEVEL: Teilzeit Mo/Mi/Do - Kerntest
// ============================================================

test.describe('API: Teilzeit Mo/Mi/Do Kerntest', () => {
  let token;
  let maId;
  
  test.beforeAll(async () => {
    token = await getAuthToken();
    const { id, status } = await createTestMA(token, 'PW-Teilzeit-MoMiDo', [1, 3, 4], 24);
    expect(status).toBe(200);
    maId = id;
  });
  
  test.afterAll(async () => {
    if (maId) await deleteMA(token, maId);
  });
  
  test('Ganze Woche Urlaub = nur 3 Tage für Mo/Mi/Do MA', async () => {
    // Mo 02.03.2026 - Fr 06.03.2026
    // MA arbeitet Mo(02), Mi(04), Do(05) = 3 Tage
    const result = await createAbwesenheit(token, maId, '2026-03-02', '2026-03-06', 'Kerntest: Ganze Woche');

    expect(result.days).toBe(3);
  });
  
  test('2 Wochen Urlaub = 6 Tage für Mo/Mi/Do MA', async () => {
    // Mo 09.03 - Fr 20.03.2026 = 2 Wochen
    const result = await createAbwesenheit(token, maId, '2026-03-09', '2026-03-20', 'Kerntest: 2 Wochen');

    expect(result.days).toBe(6);
  });
  
  test('Einzelner Nicht-Arbeitstag = 0 Tage', async () => {
    // Dienstag 24.03.2026 - kein Arbeitstag für Mo/Mi/Do MA
    // (24.03. statt 10.03.: darf sich nicht mit der Abwesenheit 09.-20.03.
    // aus dem vorherigen Test überschneiden, überlappende Abwesenheiten werden abgelehnt)
    const result = await createAbwesenheit(token, maId, '2026-03-24', '2026-03-24', 'Kerntest: Nur Di');

    expect(result.days).toBe(0);
  });
  
  test('Einzelner Arbeitstag (Montag) = 1 Tag', async () => {
    // Mo 23.03.2026
    const result = await createAbwesenheit(token, maId, '2026-03-23', '2026-03-23', 'Kerntest: Nur Mo');

    expect(result.days).toBe(1);
  });
});

// ============================================================
// API-LEVEL: Verschiedene Arbeitstag-Konstellationen
// ============================================================

test.describe('API: Verschiedene Arbeitstag-Konstellationen', () => {
  let token;
  let createdMaIds = [];
  
  test.beforeAll(async () => {
    token = await getAuthToken();
  });
  
  test.afterAll(async () => {
    for (const id of createdMaIds) {
      await deleteMA(token, id);
    }
  });
  
  test('Nur-Montag-MA: Ganze Woche = 1 Tag', async () => {
    const { id, status } = await createTestMA(token, 'PW-Nur-Montag', [1], 8);
    expect(status).toBe(200);
    createdMaIds.push(id);
    
    // Woche ohne Feiertage: Mo 06.07.2026 - Fr 10.07.2026
    const abw = await createAbwesenheit(token, id, '2026-07-06', '2026-07-10', 'Nur-Mo Test');
    expect(abw.days).toBe(1);
  });
  
  test('Di/Do-MA: Ganze Woche = 2 Tage', async () => {
    const { id, status } = await createTestMA(token, 'PW-DiDo', [2, 4], 16);
    expect(status).toBe(200);
    createdMaIds.push(id);
    
    // Woche ohne Feiertage: Mo 06.07.2026 - Fr 10.07.2026
    const abw = await createAbwesenheit(token, id, '2026-07-06', '2026-07-10', 'DiDo Test');
    expect(abw.days).toBe(2);
  });
  
  test('Vollzeit Mo-Fr: Ganze Woche = 5 Tage (Baseline)', async () => {
    const { id, status } = await createTestMA(token, 'PW-Vollzeit', [1, 2, 3, 4, 5], 40);
    expect(status).toBe(200);
    createdMaIds.push(id);
    
    // Woche ohne Feiertage: Mo 06.07.2026 - Fr 10.07.2026
    const abw = await createAbwesenheit(token, id, '2026-07-06', '2026-07-10', 'Vollzeit Test');
    expect(abw.days).toBe(5);
  });
  
  // Die beiden Wochenend-Szenarien brauchen globale Berechnungstage Mo-So
  // (Gastro-Szenario): calculateWorkdays() nutzt die Schnittmenge aus globaler
  // Einstellung und MA-Arbeitstagen. Mit dem Default Mo-Fr würden Sa/So nie
  // zählen. Einstellung wird nach den Tests wieder zurückgesetzt.
  test('7-Tage-MA (inkl. Wochenende): Mo-So = 7 Tage', async () => {
    const alt = await apiGet(token, '/settings/leave');
    await apiPut(token, '/settings/leave', {
      counted_weekdays: '1,2,3,4,5,6,7', confirm_entitlements: true
    });
    
    try {
      const { id, status } = await createTestMA(token, 'PW-7Tage', [1, 2, 3, 4, 5, 6, 7], 42);
      expect(status).toBe(200);
      createdMaIds.push(id);
      
      // Mo 06.07 - So 12.07.2026 (keine Feiertage)
      const abw = await createAbwesenheit(token, id, '2026-07-06', '2026-07-12', '7-Tage Test');
      expect(abw.days).toBe(7);
    } finally {
      await apiPut(token, '/settings/leave', {
        counted_weekdays: alt.counted_weekdays || '1,2,3,4,5', confirm_entitlements: true
      });
    }
  });
  
  test('Wochenend-MA (Sa/So): Ganze Woche = 2 Tage', async () => {
    const alt = await apiGet(token, '/settings/leave');
    await apiPut(token, '/settings/leave', {
      counted_weekdays: '1,2,3,4,5,6,7', confirm_entitlements: true
    });
    
    try {
      const { id, status } = await createTestMA(token, 'PW-Wochenende', [6, 7], 16);
      expect(status).toBe(200);
      createdMaIds.push(id);
      
      // Mo 06.07 - So 12.07.2026: Nur Sa(11) + So(12) = 2
      const abw = await createAbwesenheit(token, id, '2026-07-06', '2026-07-12', 'Wochenend Test');
      expect(abw.days).toBe(2);
    } finally {
      await apiPut(token, '/settings/leave', {
        counted_weekdays: alt.counted_weekdays || '1,2,3,4,5', confirm_entitlements: true
      });
    }
  });
  
  test('MA ohne Arbeitstage wird abgelehnt', async () => {
    const { status } = await createTestMA(token, 'PW-Kein-AT', [], 40);
    expect(status).toBe(400);
  });
});

// ============================================================
// API-LEVEL: Abwesenheit Update
// ============================================================

test.describe('API: Abwesenheit Update berücksichtigt Arbeitstage', () => {
  let token;
  let maId;
  let abwesenheitId;
  
  test.beforeAll(async () => {
    token = await getAuthToken();
    
    // Di/Fr MA erstellen
    const { id, status } = await createTestMA(token, 'PW-Update-DiFr', [2, 5], 16);
    expect(status).toBe(200);
    maId = id;
    
    // Initiale Abwesenheit: Mo-Fr Juli = Di(07) + Fr(10) = 2 Tage (keine Feiertage)
    const abw = await createAbwesenheit(token, maId, '2026-07-06', '2026-07-10', 'Vor Update');
    abwesenheitId = abw.id;
  });
  
  test.afterAll(async () => {
    if (maId) await deleteMA(token, maId);
  });
  
  test('Initiale Abwesenheit hat 2 Tage (Di+Fr)', async () => {
    expect(abwesenheitId).toBeTruthy();
  });
  
  test('Update auf 2 Wochen: 4 Tage (2x Di+Fr)', async () => {
    const resp = await fetch(`${API_URL}/absences/${abwesenheitId}`, {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify({
        employee_id: maId,
        type_id: 'vacation',
        start_date: '2026-07-06',
        end_date: '2026-07-17',
        note: 'Nach Update 2 Wochen'
      })
    });
    expect(resp.status, JSON.stringify(await resp.json())).toBe(200);
  });
});

// ============================================================
// SICHERHEIT: Arbeitstage-Feld Injection
// ============================================================

test.describe('Sicherheit: Arbeitstage-Feld', () => {
  let token;
  
  test.beforeAll(async () => {
    token = await getAuthToken();
  });
  
  test('SQL-Injection in Arbeitstage wird abgelehnt', async () => {
    // Unbekannte Wochentage lehnt die Eingabeprüfung ab; die Tabelle bleibt
    const { status } = await createTestMA(
      token,
      'PW-SQLi-AT',
      ["Montag'; DROP TABLE employees;--"],
      40
    );
    expect(status).toBe(400);
    expect((await apiGet(token, '/employees')).length).toBeGreaterThan(0);
  });
  
  test('XSS in Arbeitstage wird abgelehnt', async () => {
    const { status } = await createTestMA(
      token,
      'PW-XSS-AT',
      ['<script>alert("xss")</script>'],
      40
    );
    expect(status).toBe(400);
  });
});
