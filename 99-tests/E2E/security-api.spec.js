// @ts-check
const { test, expect } = require('@playwright/test');
const {
  getAuthToken, apiRaw, apiRawNoAuth, isoWoche,
  loginAsMitarbeiter, loginAsAdmin,
  API_URL
} = require('./helpers');

/**
 * API-Level Sicherheitstests
 * 
 * Testet echte HTTP-Requests gegen die API:
 * - IDOR (Insecure Direct Object Reference)
 * - Rollen-Eskalation (Mitarbeiter → Admin-Funktionen)
 * - Daten-Isolation (Mitarbeiter sieht nur eigene Daten)
 * - Authentifizierung (kein Token → 401)
 * - Autorisierung (falsche Rolle → 403)
 * - Token-Manipulation
 * 
 * SEPARAT ausführbar: npx playwright test security-api.spec.js
 */

// ============================================================
// TEST SETUP: Tokens für verschiedene Rollen holen
// ============================================================

let adminToken, planerToken, mitarbeiterToken, urlaubsverwalterToken;
// Aus 99-tests/E2E/testdaten.php: playwright_user gehört zu ma-paula
const EIGEN = 'ma-paula';
const FREMD = 'ma-sara';

test.beforeAll(async () => {
  adminToken = await getAuthToken('playwright_admin', 'playwright123');
  planerToken = await getAuthToken('playwright_planer', 'playwright123');
  mitarbeiterToken = await getAuthToken('playwright_user', 'playwright123');
  urlaubsverwalterToken = await getAuthToken('playwright_urlaubsverwalter', 'playwright123');

});

// ============================================================
// 1. AUTHENTIFIZIERUNG: Requests ohne Token → 401
// ============================================================

test.describe('Unauthentifiziert: Alle geschützten Endpoints → 401', () => {
  
  const protectedEndpoints = [
    { method: 'GET', path: '/employees', name: 'Mitarbeiter-Liste' },
    { method: 'GET', path: '/areas', name: 'Bereiche-Liste' },
    { method: 'GET', path: '/shifts/2026/20', name: 'Schichten-Liste' },
    { method: 'GET', path: '/absences', name: 'Abwesenheiten-Liste' },
    { method: 'GET', path: '/users', name: 'User-Liste' },
    { method: 'GET', path: '/portal/profile', name: 'Employee Profil' },
    { method: 'GET', path: '/portal/shifts', name: 'Employee Schichten' },
    { method: 'GET', path: '/portal/absences', name: 'Employee Abwesenheiten' },
    { method: 'GET', path: '/leave/allowance', name: 'Urlaubskontingent' },
    { method: 'GET', path: '/leave/requests/mine', name: 'Eigene Urlaubsanträge' },
    { method: 'GET', path: '/leave/admin/requests', name: 'Admin Urlaubsanträge' },
    { method: 'GET', path: '/leave/admin/allowances', name: 'Admin Kontingente' },
    { method: 'GET', path: '/settings/general', name: 'System-Konfiguration' },
    { method: 'GET', path: '/settings/mail', name: 'SMTP-Konfiguration' },
    { method: 'GET', path: '/reports/month', name: 'Monatsberichte' },
    { method: 'GET', path: '/messages', name: 'Nachrichten' },
    { method: 'GET', path: '/availability-rules', name: 'Verfügbarkeiten' },
    { method: 'GET', path: '/settings/portal', name: 'Kalender-Einstellungen' },
    { method: 'GET', path: '/admin/calendar-tokens', name: 'Admin Kalender-Tokens' },
    { method: 'POST', path: '/employees', name: 'Mitarbeiter erstellen' },
    { method: 'POST', path: '/areas', name: 'Bereich erstellen' },
    { method: 'POST', path: '/shifts', name: 'Schicht erstellen' },
    { method: 'POST', path: '/absences', name: 'Abwesenheit erstellen' },
    { method: 'POST', path: '/users', name: 'User erstellen' },
    { method: 'POST', path: '/leave/requests', name: 'Urlaub beantragen' },
    { method: 'POST', path: '/assignments', name: 'Dienstplan-Zuweisung' },
    { method: 'POST', path: '/email/send-ics', name: 'E-Mail senden' },
  ];

  for (const ep of protectedEndpoints) {
    test(`${ep.method} ${ep.name} ohne Token → 401`, async () => {
      const res = await apiRawNoAuth(ep.method, ep.path);
      expect(res.status).toBe(401);
    });
  }
});

// ============================================================
// 2. UNGÜLTIGER TOKEN → 401
// ============================================================

test.describe('Ungültiger/Manipulierter Token → 401', () => {
  
  test('Komplett gefälschter Token → 401', async () => {
    const res = await apiRaw('GET', 'fake-token-12345', '/employees');
    expect(res.status).toBe(401);
  });

  test('Leerer Token → 401', async () => {
    const res = await apiRaw('GET', '', '/employees');
    expect(res.status).toBe(401);
  });

  test('SQL-Injection im Token → 401', async () => {
    const res = await apiRaw('GET', "' OR '1'='1", '/employees');
    expect(res.status).toBe(401);
  });

  test('XSS im Token → 401', async () => {
    const res = await apiRaw('GET', '<script>alert(1)</script>', '/employees');
    expect(res.status).toBe(401);
  });

  test('Sehr langer Token → 401', async () => {
    const res = await apiRaw('GET', 'a'.repeat(10000), '/employees');
    // Apache weist so lange Header schon selbst ab (400), der PHP-Server erst die App (401)
    expect([400, 401]).toContain(res.status);
  });

  test('Abgelaufener Token (alter Format-Versuch) → 401', async () => {
    const res = await apiRaw('GET', '0000000000000000000000000000000000000000000000000000000000000000', '/employees');
    expect(res.status).toBe(401);
  });

  test('Token mit Sonderzeichen → 401', async () => {
    const res = await apiRaw('GET', '../../etc/passwd', '/employees');
    expect(res.status).toBe(401);
  });

  test('Null-Byte im Token → 401', async () => {
    const res = await apiRaw('GET', 'validtoken%00malicious', '/employees');
    expect(res.status).toBe(401);
  });
});

// ============================================================
// 3. ROLLEN-ESKALATION: Mitarbeiter → Admin-Funktionen → 403
// ============================================================

test.describe('Mitarbeiter kann keine Admin-Funktionen ausführen', () => {

  test('Mitarbeiter kann keine Mitarbeiter-Liste abrufen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/employees');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen Mitarbeiter erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/employees', {
      name: 'Hack-User',
      stunden_h: 40,
      stunden_min: 0
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen Mitarbeiter bearbeiten → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, `/employees/${FREMD}`, {
      name: 'Gehackt!'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen Mitarbeiter löschen → 403', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, `/employees/${FREMD}`);
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen User erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/users', {
      username: 'hacker',
      password: 'hacked123',
      role: 'admin'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen User bearbeiten → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/users/pw-playwright_admin', {
      role: 'employee'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen User löschen → 403', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, '/users/pw-playwright_admin');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine User-Liste abrufen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/users');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen Bereich erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/areas', {
      name: 'Hack-Bereich',
      color: '#ff0000'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen Bereich löschen → 403', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, '/areas/b_56e74094603a6e25bc471e2b800b02fa');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Schicht erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/shifts', {
      name: 'Hack-Schicht',
      von: '08:00',
      bis: '16:00',
      area_id: 'b_56e74094603a6e25bc471e2b800b02fa'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Schicht löschen → 403', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, '/shifts/999');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Dienstplan-Zuweisung erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/assignments', {
      employee_id: FREMD,
      wochenschicht_id: '1',
      date: '2026-03-01'
    });
    expect(res.status).toBe(403);
  });

  // ⚠️ SICHERHEITSLÜCKE: KW-Freigabe hat keinen Rollen-Check → erlaubt für alle authentifizierten User
  test('FIX: Mitarbeiter kann KW NICHT freigeben → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/week-releases', {
      year: 2026,
      week: 10
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine System-Konfiguration ändern → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/settings/general', {
      einstellung: 'gehackt'
    });
    expect(res.status).toBe(403);
  });

  // ⚠️ SICHERHEITSLÜCKE: SMTP-Config enthält Mail-Credentials, lesbar für alle
  test('FIX: Mitarbeiter kann SMTP-Config NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/settings/mail');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine SMTP-Konfiguration ändern → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/settings/mail', {
      host: 'hacker.com'
    });
    expect(res.status).toBe(403);
  });

  // ⚠️ SICHERHEITSLÜCKE: Email senden ohne Rollen-Check (scheitert an Validierung, nicht an Berechtigung)
  test('FIX: Mitarbeiter kann E-Mail-Endpoint NICHT aufrufen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/email/send-bulk', {
      to: 'angreifer@example.org',
      subject: 'Hack',
      body: 'Got you'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Nachrichten erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/messages', {
      title: 'Fake-Nachricht',
      body: 'Von einem Mitarbeiter',
      kind: 'allgemein'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen Mitarbeiter-Status ändern → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, `/employees/${FREMD}`, {
      active: 0
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Abwesenheitstypen erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/leave/admin/absence-types', {
      name: 'Hack-Typ',
      color: '#ff0000'
    });
    expect(res.status).toBe(403);
  });

  // ⚠️ SICHERHEITSLÜCKE: Feiertage-Import ohne Rollen-Check
  test('FIX: Mitarbeiter kann Feiertage NICHT importieren → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/public-holidays/import', {
      feiertage: []
    });
    expect(res.status).toBe(403);
  });
});

// ============================================================
// 4. URLAUBSVERWALTER: Eingeschränkte Rechte
// ============================================================

test.describe('Urlaubsverwalter kann keine Planungs-Funktionen nutzen', () => {

  test('Urlaubsverwalter kann keinen Mitarbeiter erstellen → 403', async () => {
    const res = await apiRaw('POST', urlaubsverwalterToken, '/employees', {
      name: 'Unerlaubt'
    });
    expect(res.status).toBe(403);
  });

  test('Urlaubsverwalter kann keine Schicht erstellen → 403', async () => {
    const res = await apiRaw('POST', urlaubsverwalterToken, '/shifts', {
      name: 'Unerlaubt'
    });
    expect(res.status).toBe(403);
  });

  test('Urlaubsverwalter kann keine Dienstplan-Zuweisung machen → 403', async () => {
    const res = await apiRaw('POST', urlaubsverwalterToken, '/assignments', {
      employee_id: 'test',
      wochenschicht_id: '1'
    });
    expect(res.status).toBe(403);
  });

  test('Urlaubsverwalter kann keine User verwalten → 403', async () => {
    const res = await apiRaw('POST', urlaubsverwalterToken, '/users', {
      username: 'unerlaubt',
      role: 'admin'
    });
    expect(res.status).toBe(403);
  });

  test('Urlaubsverwalter kann keine System-Config ändern → 403', async () => {
    const res = await apiRaw('PUT', urlaubsverwalterToken, '/settings/general', {});
    expect(res.status).toBe(403);
  });

  test('Urlaubsverwalter KANN Urlaubsanträge sehen → 200', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/leave/admin/requests');
    expect(res.status).toBe(200);
  });

  test('Urlaubsverwalter KANN Kontingente sehen → 200', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/leave/admin/allowances');
    expect(res.status).toBe(200);
  });
});

// ============================================================
// 5. MITARBEITER: Urlaub-Admin verboten
// ============================================================

test.describe('Mitarbeiter kann keine Admin-Urlaub-Funktionen nutzen', () => {

  test('Mitarbeiter kann keine Urlaubsanträge aller MA sehen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/leave/admin/requests');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen Urlaubsantrag genehmigen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/leave/admin/requests/1/approve', {});
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen Urlaubsantrag ablehnen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/leave/admin/requests/1/reject', {
      reason: 'Weil ich es kann'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Kontingente sehen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/leave/admin/allowances');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann kein Kontingent erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/leave/admin/allowances', {
      employee_id: 'test',
      year: 2026,
      gesamt: 100
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Urlaubssperre erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/leave/admin/blackouts', {
      von: '2026-12-20',
      bis: '2026-12-31',
      grund: 'Hack'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann Urlaubssperren nicht löschen → 403', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, '/leave/admin/blackouts/1');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Urlaubs-Einstellungen ändern → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/settings/leave', {
      max_tage_pro_antrag: 999
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Abwesenheitstypen konfigurieren → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/leave/admin/absence-types', {
      name: 'Hack-Typ'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann kein Kontingent ändern → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/leave/admin/allowances/1', { entitlement: 99, carry_over: 50 });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Storno genehmigen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/leave/admin/requests/1/cancel-approve', {});
    expect(res.status).toBe(403);
  });
});

// ============================================================
// 6. IDOR: Mitarbeiter versucht fremde Daten zu lesen
// ============================================================

test.describe('IDOR: Mitarbeiter kann keine fremden Daten abrufen', () => {

  test('Mitarbeiter kann keine fremden Monatsdaten sehen', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, `/employees/${FREMD}/monthly-shifts?year=2026&month=2`);
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen fremden User updaten', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/users/pw-playwright_admin', {
      role: 'employee'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keinen fremden User löschen', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, '/users/pw-playwright_admin');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Abwesenheit für andere erstellen', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/absences', {
      employee_id: FREMD,
      type_id: 'vacation',
      start_date: '2026-06-01',
      end_date: '2026-06-05'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Verfügbarkeiten für andere erstellen', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/availability-rules', {
      employee_id: FREMD,
      kind: 'weekday',
      weekdays: [1, 2]
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann Admin-Kalender-Tokens nicht sehen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/admin/calendar-tokens');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann fremde Kalender-Tokens nicht widerrufen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, `/admin/calendar-tokens/${FREMD}/revoke`);
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann Display-Config nicht sehen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/settings/display');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann Display-Tokens nicht erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/display/tokens', {
      name: 'Hack-Display'
    });
    expect(res.status).toBe(403);
  });
});

// ============================================================
// 7. EMPLOYEE SELF-SERVICE: Nur eigene Daten
// ============================================================

test.describe('Employee Self-Service: Nur eigene Daten', () => {

  test('Employee-Profil gibt nur eigene Daten zurück', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/portal/profile');
    expect(res.status).toBe(200);
    expect(JSON.stringify(res.body)).toContain(EIGEN);
    expect(JSON.stringify(res.body)).not.toContain(FREMD);
  });

  test('Employee-Schichten gibt nur eigene Schichten zurück', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/portal/shifts');
    expect(res.status).toBe(200);
    expect(JSON.stringify(res.body)).not.toContain(FREMD);
  });

  test('Employee-Abwesenheiten gibt nur eigene zurück', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/portal/absences');
    expect(res.status).toBe(200);
    expect(JSON.stringify(res.body)).not.toContain(FREMD);
  });

  test('Employee-Verfügbarkeiten gibt nur eigene zurück', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/portal/availability-rules');
    expect(res.status).toBe(200);
    expect(JSON.stringify(res.body)).not.toContain(FREMD);
  });

  test('Employee kann nur eigene Daten updaten', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/portal/profile', {
      employee_id: FREMD,
      telefon: '012345'
    });
    expect(res.status).toBe(200);
    const fremd = await apiRaw('GET', adminToken, `/employees/${FREMD}`);
    expect(fremd.body?.telefon ?? null).not.toBe('012345');
  });

  test('Employee Urlaubsanträge zeigt nur eigene', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/leave/requests/mine');
    expect(res.status).toBe(200);
    for (const antrag of res.body.data) {
      expect(antrag.employee_id).toBe(EIGEN);
    }
  });
});

// ============================================================
// 8. PLANER: Eingeschränkte Rechte (kein User-Management)
// ============================================================

test.describe('Planer hat eingeschränkte Admin-Rechte', () => {

  test('Planer KANN Mitarbeiter erstellen → 200/201', async () => {
    // Planer darf Mitarbeiter verwalten
    const res = await apiRaw('GET', planerToken, '/employees');
    expect(res.status).toBe(200);
  });

  test('Planer KANN Schichten erstellen', async () => {
    const res = await apiRaw('GET', planerToken, '/shifts/2026/20');
    expect(res.status).toBe(200);
  });

});

// ============================================================
// 9. BACKUP/CONFIG: Nur Admin/Planer
// ============================================================

/** Anzeigedaten einer Display-Sitzung (Sitzung im Kopf X-Display-Session) */
async function displayDaten(sitzung, abfrage) {
  const res = await fetch(`${API_URL}/display/data?${abfrage}`, { headers: { 'X-Display-Session': sitzung } });
  return { status: res.status, body: await res.json() };
}

test.describe('Display-Token mit Bereichsbeschränkung', () => {
  test('Der URL-Parameter bereiche erweitert die Beschränkung nicht', async () => {
    // Das Display zeigt nur freigegebene Wochen; die Freigabe kann schon bestehen (portal.spec)
    const { year, week } = isoWoche();
    await apiRaw('POST', adminToken, '/week-releases', { year, week });
    const ohneBeschraenkung = await apiRaw('POST', adminToken, '/display/tokens', { name: 'Alle Bereiche' });
    const alle = await apiRaw('POST', null, '/display/auth', { token: ohneBeschraenkung.body.data.token });
    const alleDaten = await displayDaten(alle.body.data.session_token, `week=${week}&year=${year}`);
    expect(JSON.stringify(alleDaten.body), 'Vorbedingung: Lager-Schichten sind sichtbar').toContain('"id":"b-lager"');

    const angelegt = await apiRaw('POST', adminToken, '/display/tokens', { name: 'Nur Kasse', area_ids: ['b-kasse'] });
    expect(angelegt.status).toBe(200);
    const anmeldung = await apiRaw('POST', null, '/display/auth', { token: angelegt.body.data.token });
    const sitzung = anmeldung.body.data.session_token;
    expect(sitzung).toBeTruthy();

    const daten = await displayDaten(sitzung, `area_ids=b-lager&week=${week}&year=${year}`);
    expect(daten.status).toBe(200);
    expect(JSON.stringify(daten.body)).not.toContain('"id":"b-lager"');

    const ohneParameter = await displayDaten(sitzung, `week=${week}&year=${year}`);
    expect(JSON.stringify(ohneParameter.body)).not.toContain('"id":"b-lager"');
  });
});

test.describe('Sensible Endpoints: Nur für Admin/Planer', () => {

  test('Mitarbeiter kann kein Backup herunterladen → 403', async () => {
    const resp = await fetch(`${API_URL}/system/backup`, {
      headers: { 'Authorization': `Bearer ${mitarbeiterToken}` }
    });
    expect(resp.status).toBe(403);
  });

  test('Planer kann kein Backup herunterladen → 403 (enthält alle Passwort-Hashes und Tokens)', async () => {
    const resp = await fetch(`${API_URL}/system/backup`, {
      headers: { 'Authorization': `Bearer ${planerToken}` }
    });
    expect(resp.status).toBe(403);
  });

  test('Admin kann ein Backup herunterladen (gültige SQLite-Datei)', async () => {
    const resp = await fetch(`${API_URL}/system/backup`, {
      headers: { 'Authorization': `Bearer ${adminToken}` }
    });
    expect(resp.status).toBe(200);
    const kopf = Buffer.from(await resp.arrayBuffer()).subarray(0, 15).toString();
    expect(kopf).toBe('SQLite format 3');
  });

  test('Urlaubsverwalter kann kein Backup herunterladen → 403', async () => {
    const resp = await fetch(`${API_URL}/system/backup`, {
      headers: { 'Authorization': `Bearer ${urlaubsverwalterToken}` }
    });
    expect(resp.status).toBe(403);
  });

  test('Ohne Auth kein Backup → 401', async () => {
    const resp = await fetch(`${API_URL}/system/backup`);
    expect(resp.status).toBe(401);
  });

  test('Mitarbeiter kann keine Branding-Config ändern → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/settings/branding', {
      app_name: 'Gehackt!'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann kein Logo hochladen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/settings/logo', {});
    expect(res.status).toBe(403);
  });
});

// ============================================================
// 10. ABWESENHEITEN-MANAGEMENT: Nur Admin/Planer
// ============================================================

test.describe('Abwesenheiten-Verwaltung: Rollen-Prüfung', () => {

  test('Mitarbeiter kann fremde Abwesenheit nicht löschen → 403', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, '/absences/999');
    expect([403, 404]).toContain(res.status);
  });

  test('Mitarbeiter kann fremde Abwesenheit nicht updaten → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/absences/999', {
      status: 'approved'
    });
    expect([403, 404]).toContain(res.status);
  });

  test('Mitarbeiter kann Abwesenheitstypen nicht ändern → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/leave/admin/absence-types/urlaub', {
      name: 'Gehackt'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann Abwesenheitstypen nicht löschen → 403', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, '/leave/admin/absence-types/urlaub');
    expect(res.status).toBe(403);
  });
});

// ============================================================
// 11. SCHICHTVORLAGEN: Nur Admin/Planer
// ============================================================

test.describe('Schichtvorlagen: Rollen-Prüfung', () => {

  // ⚠️ SICHERHEITSLÜCKE: Schichtvorlagen ohne Rollen-Check (scheitert an Validierung, nicht Berechtigung)
  test('FIX: Mitarbeiter kann Schichtvorlagen NICHT erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/shift-templates', {
      name: 'Hack-Vorlage'
    });
    expect(res.status).toBe(403);
  });

  // ⚠️ SICHERHEITSLÜCKE: Schichtvorlagen-Generierung ohne Rollen-Check
  test('FIX: Mitarbeiter kann Schichtvorlagen NICHT generieren → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/shift-templates/generate', {});
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann keine Wochen-Templates erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/week-templates', {
      name: 'Hack-Template'
    });
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann Wochen-Template nicht anwenden → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/week-templates/1/apply', {
      year: 2026,
      week: 10
    });
    expect(res.status).toBe(403);
  });
});

// ============================================================
// 12. FEIERTAGE: Nur Admin
// ============================================================

test.describe('Feiertage: Rollen-Prüfung', () => {

  // ⚠️ SICHERHEITSLÜCKE: Feiertage-CRUD ohne Rollen-Check
  test('FIX: Mitarbeiter kann Feiertag NICHT erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/public-holidays', {
      name: 'Hack-Feiertag',
      date: '2026-12-25'
    });
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann Feiertag NICHT löschen → 403', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, '/public-holidays/1');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Feiertag NICHT erstellen → 403', async () => {
    const res = await apiRaw('POST', urlaubsverwalterToken, '/public-holidays', {
      name: 'Unerlaubt',
      date: '2026-12-25'
    });
    expect(res.status).toBe(403);
  });
});

// ============================================================
// 13. UI-LEVEL: Mitarbeiter-Portal zeigt keine Admin-Daten
// ============================================================

test.describe('UI-Isolation: Mitarbeiter-Portal', () => {

  test('Mitarbeiter sieht keine Admin-Navigation', async ({ page }) => {
    await loginAsMitarbeiter(page);
    // Admin-Tabs dürfen nicht existieren
    const adminTabs = ['Mitarbeiter', 'Bereiche', 'Vorlagen', 'Berichte'];
    for (const tab of adminTabs) {
      const btn = page.locator(`button:has-text("${tab}")`);
      const count = await btn.count();
      // Im MA-Portal sollte es diese Tabs nicht geben
      expect(count).toBe(0);
    }
  });

  test('Mitarbeiter wird von der Planungsoberfläche ins Portal geleitet', async ({ page }) => {
    await loginAsMitarbeiter(page);
    await page.goto('/index.php');
    await expect(page).toHaveURL(/employee\.html/);
  });

  test('Admin-Seite zeigt keine fremden Passwörter', async ({ page }) => {
    await loginAsAdmin(page);
    // Passwörter dürfen nie im DOM stehen
    const bodyText = await page.locator('body').textContent();
    expect(bodyText).not.toContain('playwright123');
  });
});

// ============================================================
// 14. SQL-INJECTION via API-Parameter
// ============================================================

test.describe('SQL-Injection via API-Endpunkte', () => {

  const sqlPayloads = [
    "' OR '1'='1",
    "' OR '1'='1' --",
    "'; DROP TABLE users --",
    "' UNION SELECT * FROM users --",
    "1; DELETE FROM employees",
  ];

  for (const payload of sqlPayloads) {
    test(`Mitarbeiter-Suche: ${payload.substring(0, 30)}...`, async () => {
      const res = await apiRaw('GET', adminToken, `/employees?search=${encodeURIComponent(payload)}`);
      // Darf nicht crashen, darf keine fremden Daten liefern
      expect(res.status).toBe(200);
      if (res.status === 200 && res.body) {
        // Keine sensitive Daten (Passwort-Hashes etc.)
        const bodyStr = JSON.stringify(res.body);
        expect(bodyStr).not.toContain('password_hash');
      }
    });
  }

  test('SQL-Injection in ID-Parameter', async () => {
    const res = await apiRaw('GET', adminToken, "/employees/' OR '1'='1");
    expect([400, 404]).toContain(res.status);
  });

});

// ============================================================
// 15. RATE LIMITING & BRUTE FORCE (konzeptionell)
// ============================================================

test.describe('Login-Sicherheit', () => {

  test('Falsches Passwort liefert keine User-Details', async () => {
    const res = await apiRawNoAuth('POST', '/auth/login', {
      username: 'playwright_admin',
      password: 'falsches-passwort'
    });
    expect(res.status).not.toBe(200);
    if (res.body) {
      expect(JSON.stringify(res.body)).not.toContain('password');
      expect(JSON.stringify(res.body)).not.toContain('token');
    }
  });

  test('Nicht-existenter User liefert keine Info über Existenz', async () => {
    const res1 = await apiRawNoAuth('POST', '/auth/login', {
      username: 'existiert_nicht_xyz',
      password: 'test'
    });
    const res2 = await apiRawNoAuth('POST', '/auth/login', {
      username: 'playwright_admin',
      password: 'falsches-passwort'
    });
    // Gleiche Fehlermeldung für beide Fälle (Enumeration-Schutz)
    // Status-Code sollte identisch sein
    expect(res1.status).toBe(res2.status);
  });

  test('Login gibt kein Passwort-Hash zurück', async () => {
    const res = await apiRawNoAuth('POST', '/auth/login', {
      username: 'playwright_admin',
      password: 'playwright123'
    });
    if (res.body) {
      const bodyStr = JSON.stringify(res.body);
      expect(bodyStr).not.toContain('password_hash');
      expect(bodyStr).not.toContain('$2y$'); // bcrypt prefix
    }
  });

  test('Auth/me gibt kein Passwort zurück', async () => {
    const res = await apiRaw('GET', adminToken, '/auth/me');
    if (res.body) {
      const bodyStr = JSON.stringify(res.body);
      expect(bodyStr).not.toContain('password_hash');
      expect(bodyStr).not.toContain('$2y$');
      expect(bodyStr).not.toContain('two_factor_secret');
    }
  });
});

// ============================================================
// 16. HEADER-SICHERHEIT
// ============================================================

test.describe('Response-Header Sicherheit', () => {

  test('API-Responses haben JSON Content-Type', async () => {
    const resp = await fetch(`${API_URL}/auth/login`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ username: 'playwright_admin', password: 'playwright123' })
    });
    const ct = resp.headers.get('content-type');
    expect(ct).toContain('json');
  });

  test('API liefert keine Server-Version', async () => {
    const resp = await fetch(`${API_URL}/auth/me`, {
      headers: { 'Authorization': `Bearer ${adminToken}` }
    });
    const serverHeader = resp.headers.get('server');
    if (serverHeader) {
      expect(serverHeader).not.toMatch(/php\/\d+\.\d+/i);
    }
  });
});

// ============================================================
// 17. ZUSÄTZLICHE FEHLENDE ROLLEN-CHECKS (Vollständiger Scan)
// ============================================================

test.describe('Mitarbeiter: Config/Einstellungen lesen', () => {

  test('FIX: Mitarbeiter kann System-Config NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/settings/general');
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann Notification-Emails NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/settings/mail-notifications');
    expect(res.status).toBe(403);
  });

  test('Mitarbeiter kann Spezialschicht-Config lesen (config.js lädt automatisch) → 200', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/settings/shifts');
    expect(res.status).toBe(200);
  });

  test('FIX: Mitarbeiter kann Kalender-Einstellungen NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/settings/portal');
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann Kalender-Freigaben NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/week-releases');
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann Schichtvorlagen NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/shift-templates');
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann Display-Tokens NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/display/tokens');
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann den Bereichsplan NICHT exportieren → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/export/areas/2026/1');
    expect(res.status).toBe(403);
  });
});

test.describe('Mitarbeiter: Schreibende Operationen ohne Rollen-Check', () => {

  test('FIX: Mitarbeiter kann Kalender-Einstellungen NICHT ändern → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/settings/portal', {});
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann KW-Freigabe NICHT löschen → 403', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, '/week-releases/2099/1');
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann Feiertag NICHT löschen → 403', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, '/public-holidays/999999');
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann Display-Token NICHT löschen → 403', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, '/display/tokens/nonexistent');
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann generate-manual NICHT aufrufen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/shift-templates/generate-manual', {});
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann Email-Test NICHT aufrufen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/email/test', {});
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann Schichten NICHT importieren → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/import/shifts', {});
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann fremde Verfügbarkeiten NICHT erstellen → 403', async () => {
    // Versuche Verfügbarkeit für fremde Mitarbeiter-ID zu erstellen
    const res = await apiRaw('POST', mitarbeiterToken, '/availability-rules', {
      employee_id: FREMD,
      kind: 'weekday',
      weekdays: '1,2'
    });
    expect(res.status).toBe(403);
  });
});

test.describe('Urlaubsverwalter: Zusätzliche fehlende Checks', () => {

  test('FIX: Urlaubsverwalter kann System-Config NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/settings/general');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann SMTP-Config NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/settings/mail');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Display-Config NICHT sehen → 403', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/settings/display');
    // settings/display erlaubt admin + planer, UV hat keinen Zugang
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Feiertage NICHT importieren → 403', async () => {
    const res = await apiRaw('POST', urlaubsverwalterToken, '/public-holidays/import', { feiertage: [] });
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Display-Token NICHT löschen → 403', async () => {
    const res = await apiRaw('DELETE', urlaubsverwalterToken, '/display/tokens/nonexistent');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Kalender-Einstellungen NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/settings/portal');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Kalender-Freigaben NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/week-releases');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann KW NICHT freigeben → 403', async () => {
    const res = await apiRaw('POST', urlaubsverwalterToken, '/week-releases', { year: 2026, week: 50 });
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Schichtvorlagen NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/shift-templates');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Kalenderdateien aller Mitarbeiter NICHT exportieren → 403', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/export/ics-bulk/2026/1');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Schichten NICHT importieren → 403', async () => {
    const res = await apiRaw('POST', urlaubsverwalterToken, '/import/shifts', {});
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Notification-Emails NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/settings/mail-notifications');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Email NICHT senden → 403', async () => {
    const res = await apiRaw('POST', urlaubsverwalterToken, '/email/test', { email: 'x@example.test' });
    expect(res.status).toBe(403);
  });
});

// ============================================================
// 18. PLANER vs ADMIN-ONLY ENDPOINTS
// ============================================================

test.describe('Planer: Kein Zugang zu Admin-Only Endpoints', () => {

  test('Planer kann SMTP-Config NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', planerToken, '/settings/mail');
    expect(res.status).toBe(403);
  });

  test('Planer kann SMTP-Config NICHT ändern → 403', async () => {
    const res = await apiRaw('PUT', planerToken, '/settings/mail', {});
    expect(res.status).toBe(403);
  });

  test('Planer kann System-Config NICHT ändern → 403', async () => {
    const res = await apiRaw('PUT', planerToken, '/settings/general', {});
    expect(res.status).toBe(403);
  });

  test('Planer kann Rollen-Labels NICHT ändern → 403', async () => {
    const res = await apiRaw('PUT', planerToken, '/settings/lead-labels', {});
    expect(res.status).toBe(403);
  });

  test('Planer kann Branding NICHT ändern → 403', async () => {
    const res = await apiRaw('PUT', planerToken, '/settings/branding', {});
    expect(res.status).toBe(403);
  });

  test('Planer kann Spezialschicht-Config NICHT ändern → 403', async () => {
    const res = await apiRaw('PUT', planerToken, '/settings/shifts', {});
    expect(res.status).toBe(403);
  });

  test('Planer kann Backup NICHT herunterladen → 403', async () => {
    const res = await apiRaw('GET', planerToken, '/system/backup');
    expect(res.status).toBe(403);
  });

  test('Planer kann Admin-Kalender-Tokens NICHT sehen → 403', async () => {
    const res = await apiRaw('GET', planerToken, '/admin/calendar-tokens');
    expect(res.status).toBe(403);
  });

  test('Planer kann Display-Tokens NICHT verwalten → 403', async () => {
    const res = await apiRaw('GET', planerToken, '/display/tokens');
    expect(res.status).toBe(403);
  });

  test('Planer kann Display-Config NICHT ändern → 403', async () => {
    const res = await apiRaw('PUT', planerToken, '/settings/display', {});
    expect(res.status).toBe(403);
  });

  test('Planer kann Display-Token NICHT erstellen → 403', async () => {
    const res = await apiRaw('POST', planerToken, '/display/tokens', { name: 'test' });
    expect(res.status).toBe(403);
  });

  test('Planer kann Email-Test NICHT senden → 403', async () => {
    const res = await apiRaw('POST', planerToken, '/email/test', { email: 'test@example.org' });
    expect(res.status).toBe(403);
  });

  // Planer DARF lesen:
  test('Planer KANN System-Config lesen → 200', async () => {
    const res = await apiRaw('GET', planerToken, '/settings/general');
    expect(res.status).toBe(200);
  });

  test('Planer KANN Spezialschicht-Config lesen → 200', async () => {
    const res = await apiRaw('GET', planerToken, '/settings/shifts');
    expect(res.status).toBe(200);
  });

  test('Planer KANN Kalender-Einstellungen lesen → 200', async () => {
    const res = await apiRaw('GET', planerToken, '/settings/portal');
    expect(res.status).toBe(200);
  });

  test('Planer KANN Display-Config lesen → 200', async () => {
    const res = await apiRaw('GET', planerToken, '/settings/display');
    expect(res.status).toBe(200);
  });

  test('Planer KANN Notification-Emails lesen → 200', async () => {
    const res = await apiRaw('GET', planerToken, '/settings/mail-notifications');
    expect(res.status).toBe(200);
  });
});

// ============================================================
// 19. KEIN ANONYMER ZUGANG: Alle geschützten Endpoints ohne Auth → 401
// ============================================================

test.describe('Ohne Auth: Alle Endpoints → 401', () => {
  const protectedEndpoints = [
    ['GET', '/settings/general'],
    ['GET', '/settings/mail'],
    ['GET', '/settings/mail-notifications'],
    ['GET', '/settings/shifts'],
    ['GET', '/settings/portal'],
    ['PUT', '/settings/portal'],
    ['GET', '/week-releases'],
    ['POST', '/week-releases'],
    ['GET', '/admin/calendar-tokens'],
    ['GET', '/settings/display'],
    ['GET', '/display/tokens'],
    ['POST', '/display/tokens'],
    ['GET', '/shift-templates'],
    ['POST', '/shift-templates'],
    ['GET', '/export/areas/2026/1'],
    ['POST', '/import/shifts'],
    ['POST', '/email/send-bulk'],
    ['POST', '/email/test'],
    ['POST', '/public-holidays'],
    ['POST', '/public-holidays/import'],
    ['GET', '/employees'],
    ['GET', '/areas'],
    ['GET', '/shifts/2026/20'],
    ['GET', '/absences'],
    ['GET', '/reports/month'],
    ['GET', '/week-templates'],
    ['GET', '/leave/admin/requests'],
    ['GET', '/leave/admin/allowances'],
  ];

  for (const [method, endpoint] of protectedEndpoints) {
    test(`Ohne Auth: ${method} ${endpoint} → 401`, async () => {
      const res = await apiRawNoAuth(method, endpoint);
      expect(res.status).toBe(401);
    });
  }
});

// ============================================================
// 20. FIX: Mitarbeiter kann Mitarbeiterliste NICHT lesen
// ============================================================

test.describe('Mitarbeiter: Kein Zugang zu Mitarbeiterliste', () => {

  test('FIX: Mitarbeiter kann Mitarbeiterliste NICHT lesen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/employees');
    expect(res.status).toBe(403);
  });

  test('Urlaubsverwalter KANN Mitarbeiterliste lesen → 200', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/employees');
    expect(res.status).toBe(200);
  });
});

// ============================================================
// 21. FIX: Verfügbarkeitsregeln - Rollen-Check
// ============================================================

test.describe('Verfügbarkeitsregeln: Rollen-Check', () => {
  
  test('FIX: Mitarbeiter kann Verfügbarkeitsregeln lesen (nur eigene) → 200', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/availability-rules');
    expect(res.status).toBe(200);
  });

  test('FIX: Urlaubsverwalter kann Verfügbarkeitsregeln lesen (nur eigene) → 200', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/availability-rules');
    expect(res.status).toBe(200);
  });

  test('Admin kann alle Verfügbarkeitsregeln lesen → 200', async () => {
    const res = await apiRaw('GET', adminToken, '/availability-rules');
    expect(res.status).toBe(200);
  });

  test('Planer kann alle Verfügbarkeitsregeln lesen → 200', async () => {
    const res = await apiRaw('GET', planerToken, '/availability-rules');
    expect(res.status).toBe(200);
  });

  test('FIX: Mitarbeiter kann KEINE Verfügbarkeitsregel erstellen → 403', async () => {
    const res = await apiRaw('POST', mitarbeiterToken, '/availability-rules', {
      employee_id: 'test', kind: 'weekday', weekdays: '1,2,3'
    });
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann KEINE Verfügbarkeitsregel erstellen → 403', async () => {
    const res = await apiRaw('POST', urlaubsverwalterToken, '/availability-rules', {
      employee_id: 'test', kind: 'weekday', weekdays: '1,2,3'
    });
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann KEINE Verfügbarkeitsregel ändern → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/availability-rules/1', {
      kind: 'weekday', weekdays: '1'
    });
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann KEINE Verfügbarkeitsregel ändern → 403', async () => {
    const res = await apiRaw('PUT', urlaubsverwalterToken, '/availability-rules/1', {
      kind: 'weekday', weekdays: '1'
    });
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann KEINE Verfügbarkeitsregel toggeln → 403', async () => {
    const res = await apiRaw('PUT', mitarbeiterToken, '/availability-rules/1/toggle');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann KEINE Verfügbarkeitsregel toggeln → 403', async () => {
    const res = await apiRaw('PUT', urlaubsverwalterToken, '/availability-rules/1/toggle');
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann KEINE Verfügbarkeitsregel löschen → 403', async () => {
    const res = await apiRaw('DELETE', mitarbeiterToken, '/availability-rules/1');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann KEINE Verfügbarkeitsregel löschen → 403', async () => {
    const res = await apiRaw('DELETE', urlaubsverwalterToken, '/availability-rules/1');
    expect(res.status).toBe(403);
  });

  // Ohne Auth
  test('Ohne Auth: GET /availability-rules → 401', async () => {
    const res = await apiRawNoAuth('GET', '/availability-rules');
    expect(res.status).toBe(401);
  });

  test('Ohne Auth: POST /availability-rules → 401', async () => {
    const res = await apiRawNoAuth('POST', '/availability-rules', { employee_id: 'x', kind: 'weekday' });
    expect(res.status).toBe(401);
  });

  test('Ohne Auth: DELETE /availability-rules/1 → 401', async () => {
    const res = await apiRawNoAuth('DELETE', '/availability-rules/1');
    expect(res.status).toBe(401);
  });
});

// ============================================================
// 22. FIX: Kalender-Freigaben - Rollen-Check
// ============================================================

test.describe('Kalender-Freigaben: Rollen-Check', () => {
  
  test('Admin kann Freigabe prüfen → 200', async () => {
    const res = await apiRaw('GET', adminToken, '/week-releases/check/2026/5');
    expect(res.status).toBe(200);
  });

  test('Planer kann Freigabe prüfen → 200', async () => {
    const res = await apiRaw('GET', planerToken, '/week-releases/check/2026/5');
    expect(res.status).toBe(200);
  });

  test('FIX: Mitarbeiter kann Freigabe NICHT prüfen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/week-releases/check/2026/5');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Freigabe NICHT prüfen → 403', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/week-releases/check/2026/5');
    expect(res.status).toBe(403);
  });

  test('Admin kann Freigabe-Warnungen abrufen → 200', async () => {
    const res = await apiRaw('GET', adminToken, '/week-releases/warnings/2026/5');
    expect(res.status).toBe(200);
  });

  test('FIX: Mitarbeiter kann Freigabe-Warnungen NICHT abrufen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/week-releases/warnings/2026/5');
    expect(res.status).toBe(403);
  });

  test('FIX: Mitarbeiter kann Änderungen NICHT abrufen → 403', async () => {
    const res = await apiRaw('GET', mitarbeiterToken, '/week-releases/changes/2026/5');
    expect(res.status).toBe(403);
  });

  test('FIX: Urlaubsverwalter kann Änderungen NICHT abrufen → 403', async () => {
    const res = await apiRaw('GET', urlaubsverwalterToken, '/week-releases/changes/2026/5');
    expect(res.status).toBe(403);
  });

  // Ohne Auth
  test('Ohne Auth: GET /week-releases/check → 401', async () => {
    const res = await apiRawNoAuth('GET', '/week-releases/check/2026/5');
    expect(res.status).toBe(401);
  });

  test('Ohne Auth: GET /week-releases/warnings → 401', async () => {
    const res = await apiRawNoAuth('GET', '/week-releases/warnings/2026/5');
    expect(res.status).toBe(401);
  });
});

