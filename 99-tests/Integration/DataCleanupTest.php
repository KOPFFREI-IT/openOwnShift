<?php

namespace Tests\Integration;

use PDO;

/**
 * Data Cleanup Integration Tests
 * 
 * Testet den DataCleanupController: Vorschau, Export, Ausführung,
 * Retention-Konfiguration und den Cleanup-Check.
 */
class DataCleanupTest extends \Tests\ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        
        // Core-Dependencies laden
        require_once API_PATH . '/core/Registry.php';
        require_once API_PATH . '/core/BaseController.php';
        require_once API_PATH . '/services/AuditService.php';
        require_once API_PATH . '/controllers/DataCleanupController.php';
        
        // Registry initialisieren (Controller braucht db und auth)
        \Registry::set('db', $this->db);
        
        // Auth-Stub: Wir testen die Controller-Logik, nicht Auth
        $auth = new \Auth($this->db);
        \Registry::set('auth', $auth);
    }

    /**
     * Helfer: Erstellt alte Dienstplan-Daten
     */
    private function createOldDienstplanData(int $ageMonths = 30): void
    {
        $bereich = $this->createBereich('Testbereich');
        $mitarbeiter = $this->createMitarbeiter('Alt Mitarbeiter');
        $schicht = $this->createSchicht($bereich['id']);

        $oldDate = date('Y-m-d', strtotime("-{$ageMonths} months"));
        $oldYear = (int)date('o', strtotime("-{$ageMonths} months"));
        $oldKw = (int)date('W', strtotime("-{$ageMonths} months"));

        // dienstplan
        $stmt = $this->db->prepare("INSERT INTO assignments (year, week, employee_id, shift_id, date) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$oldYear, $oldKw, $mitarbeiter['id'], $schicht['id'], $oldDate]);

        // Schichtleitungen
        $stmt = $this->db->prepare("INSERT INTO assignments (as_lead, year, week, shift_id, date, employee_id) VALUES (1, ?, ?, ?, ?, ?)");
        $stmt->execute([$oldYear, $oldKw, $schicht['id'], $oldDate, $mitarbeiter['id']]);
    }

    /**
     * Helfer: Erstellt alte Abwesenheiten
     */
    private function createOldAbwesenheiten(int $ageMonths = 30): void
    {
        $mitarbeiter = $this->createMitarbeiter('Abwesend Mitarbeiter');
        $oldDate = date('Y-m-d', strtotime("-{$ageMonths} months"));
        $endDate = date('Y-m-d', strtotime("-{$ageMonths} months +3 days"));

        $stmt = $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, note) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$mitarbeiter['id'], 'vacation', $oldDate, $endDate, 'Alter Urlaub']);
    }

    /**
     * Helfer: Erstellt aktuelle Daten (die NICHT gelöscht werden sollen)
     */
    private function createRecentData(): void
    {
        $bereich = $this->createBereich('Aktueller Bereich');
        $mitarbeiter = $this->createMitarbeiter('Aktueller MA');
        $schicht = $this->createSchicht($bereich['id']);
        
        $recentDate = date('Y-m-d', strtotime('-1 month'));
        $recentYear = (int)date('o', strtotime('-1 month'));
        $recentKw = (int)date('W', strtotime('-1 month'));

        $stmt = $this->db->prepare("INSERT INTO assignments (year, week, employee_id, shift_id, date) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$recentYear, $recentKw, $mitarbeiter['id'], $schicht['id'], $recentDate]);

        $stmt = $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date) VALUES (?, ?, ?, ?)");
        $stmt->execute([$mitarbeiter['id'], 'vacation', $recentDate, date('Y-m-d', strtotime('-1 month +2 days'))]);
    }

    /**
     * Helfer: Ruft private Methode per Reflection auf.
     */
    private function callPrivateMethod(object $obj, string $method, array $args = [])
    {
        $reflection = new \ReflectionClass($obj);
        $m = $reflection->getMethod($method);
        return $m->invokeArgs($obj, $args);
    }

    // =========================================================================
    // Preview Tests (via private Methoden-Test der Logik)
    // =========================================================================

    public function testGetCleanableCategoriesReturnsAllExpected(): void
    {
        $categories = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue();

        $this->assertIsArray($categories);
        $this->assertArrayHasKey('schedule', $categories);
        $this->assertArrayHasKey('absences', $categories);
        $this->assertArrayHasKey('allowances', $categories);
        $this->assertArrayHasKey('messages', $categories);
        $this->assertArrayHasKey('release_changes', $categories);
        // Sessions werden jetzt automatisch bei Login bereinigt, nicht mehr hier
        $this->assertArrayNotHasKey('sessions', $categories);

        // Jede Kategorie hat Label, Description, Tables
        foreach ($categories as $key => $cat) {
            $this->assertArrayHasKey('label', $cat, "Kategorie {$key} braucht 'label'");
            $this->assertArrayHasKey('description', $cat, "Kategorie {$key} braucht 'description'");
            $this->assertArrayHasKey('tables', $cat, "Kategorie {$key} braucht 'tables'");
            $this->assertNotEmpty($cat['tables'], "Kategorie {$key} braucht mindestens eine Tabelle");
        }
    }

    public function testCountForTableCountsOldDienstplanData(): void
    {
        $this->createOldDienstplanData(30);
        $this->createRecentData();

        $controller = new \DataCleanupController($this->db);
        $categories = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue();

        // Zaehle Dienstplan-Eintraege
        $dpTable = $categories['schedule']['tables'][0]; // dienstplan table
        $count = $this->callPrivateMethod($controller, 'countForTable', [$dpTable, 24]);
        $this->assertGreaterThan(0, $count, 'Alte Dienstplan-Daten sollten gezaehlt werden');
    }

    public function testExportKontingenteRechnetVerbrauchAusAbwesenheiten(): void
    {
        $this->ohneFeiertage();
        $ma = $this->createMitarbeiter('Export Mitarbeiter');
        $jahr = (int)date('Y') - 3;
        $montag = date('Y-m-d', strtotime("first monday of june $jahr"));
        $mittwoch = date('Y-m-d', strtotime("$montag +2 days"));
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement, taken_archived) VALUES (?, 'vacation', ?, 30, 2)")
            ->execute([$ma['id'], $jahr]);
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES (?, 'vacation', ?, ?, 'approved', 3)")
            ->execute([$ma['id'], $montag, $mittwoch]);

        $controller = new \DataCleanupController($this->db);
        $tabelle = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue()['allowances']['tables'][0];
        $zeilen = $this->callPrivateMethod($controller, 'exportRows', [$tabelle, 24]);

        $this->assertCount(1, $zeilen);
        $this->assertEquals(5, $zeilen[0]['taken'], 'Drei Tage aus der Abwesenheit plus zwei archivierte');
        $this->assertEquals(0, $zeilen[0]['planned']);
    }

    public function testBereinigungSchreibtDenUebertragInsVerbleibendeJahrFest(): void
    {
        $this->ohneFeiertage();
        $this->alsBenutzer($this->createAdminUser());
        $ma = $this->createMitarbeiter('Übertrag');
        $jahr = (int)date('Y') - 2;
        foreach ([$jahr - 1, $jahr] as $j) {
            $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES (?, 'vacation', ?, 30)")
                ->execute([$ma['id'], $j]);
        }
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES (?, 'vacation', ?, ?, 'approved', 10)")
            ->execute([$ma['id'], ($jahr - 1) . '-07-01', ($jahr - 1) . '-07-14']);
        $this->assertEquals(20.0, (new \LeaveAllowanceService($this->db))->allowancesOf($ma['id'], $jahr)['vacation']['carry_over']);

        // Cutoff in June of $jahr: the allowance of $jahr - 1 and its absence are deleted
        $monate = 24 + (int)date('n') - 6;
        $controller = new class($this->db) extends \DataCleanupController { use \Tests\Support\EingabeSetzen; };
        $controller->setInput(['months' => $monate, 'categories' => ['allowances', 'absences'], 'confirm' => true]);
        $this->assertSame(200, $this->antwort(fn() => $controller->execute([]))->status);

        $this->assertSame([$jahr], array_map('intval', $this->db->query("SELECT year FROM leave_allowances")->fetchAll(\PDO::FETCH_COLUMN)));
        $this->assertEquals(20.0, (new \LeaveAllowanceService($this->db))->allowancesOf($ma['id'], $jahr)['vacation']['carry_over']);
    }

    public function testFestgeschriebeneZeileWirdAmJahreswechselNichtMitgeloescht(): void
    {
        // Am Montag, 05.01.2026, vor 12 Monaten: Sonntag, 05.01.2025, Stichtag Montag, 30.12.2024.
        // Festgeschrieben wird der Übertrag nach 2024, gelöscht nur Kontingente vor 2024.
        $this->ohneFeiertage();
        $this->alsBenutzer($this->createAdminUser());
        $ma = $this->createMitarbeiter('Jahreswechsel');
        foreach ([2023, 2024] as $j) {
            $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES (?, 'vacation', ?, 30)")
                ->execute([$ma['id'], $j]);
        }
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES (?, 'vacation', '2023-07-03', '2023-07-14', 'approved', 10)")
            ->execute([$ma['id']]);

        $controller = new class($this->db) extends \DataCleanupController {
            use \Tests\Support\EingabeSetzen;
            protected function now(): int { return strtotime('2026-01-05 10:00'); }
        };
        $controller->setInput(['months' => 12, 'categories' => ['allowances', 'absences'], 'confirm' => true]);
        $antwort = $this->antwort(fn() => $controller->execute([]));
        $this->assertSame(200, $antwort->status);
        $this->assertSame('2024-12-30', $antwort->nutzdaten()['cutoff_date']);

        $this->assertSame([2024], array_map('intval', $this->db->query("SELECT year FROM leave_allowances")->fetchAll(\PDO::FETCH_COLUMN)));
        $konto = (new \LeaveAllowanceService($this->db))->allowancesOf($ma['id'], 2024)['vacation'];
        $this->assertEquals(20.0, $konto['carry_over']);
        $this->assertSame(1, $konto['carry_over_frozen']);
    }

    /**
     * Konten aller Mitarbeiter in den Jahren ab $abJahr
     *
     * @return array<string, list<mixed>>
     */
    private function konten(int $abJahr): array
    {
        $service = new \LeaveAllowanceService($this->db);
        $konten = [];
        foreach ($this->db->query("SELECT id FROM employees ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            for ($jahr = $abJahr; $jahr <= $abJahr + 2; $jahr++) {
                $k = $service->allowancesOf((string)$id, $jahr)['vacation'];
                $konten["$id|$jahr"] = [(float)$k['entitlement'], (float)$k['carry_over'], $k['carry_over_expires_on'], (float)$k['taken'],
                    (float)$k['expired_days'], (float)$k['available'], (float)$k['available_after_requests']];
            }
        }
        return $konten;
    }

    private function zuweisung(string $maId, string $datum): void
    {
        $bereich = $this->createBereich('B ' . $maId . $datum);
        $schicht = $this->createSchicht($bereich['id']);
        $this->createZuweisung((int)substr($datum, 0, 4), (int)date('W', strtotime($datum)), $maId, (string)$schicht['id'], $datum);
    }

    private function abwesenheit(string $maId, string $von, string $bis, float $tage, string $typ = 'vacation'): void
    {
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES (?, ?, ?, ?, 'approved', ?)")
            ->execute([$maId, $typ, $von, $bis, $tage]);
    }

    private function kontingent(string $maId, int $jahr, float $anspruch = 30, ?float $uebertrag = null, int $vonHand = 0): void
    {
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement, carry_over, entitlement_manual) VALUES (?, 'vacation', ?, ?, ?, ?)")
            ->execute([$maId, $jahr, $anspruch, $uebertrag, $vonHand]);
    }

    /**
     * Für jede Person und jedes verbleibende Jahr ist das Urlaubskonto vor und
     * nach der Bereinigung gleich: Anwesenheit nur über Schichten oder
     * Krankheit, Werte von Hand, Ausgeschiedene, Urlaub nach dem Verfall des
     * Übertrags. Stichtag 17.11.2025 (12 Monate vor dem 23.11.2026), das erste
     * verbleibende Jahr ist 2025.
     */
    public function testBereinigungLaesstAlleVerbleibendenKontenGleich(): void
    {
        $this->ohneFeiertage();
        $this->alsBenutzer($this->createAdminUser());
        // Paul: 2025 ohne Zeile, nur Schichten und Krankheit vor dem Stichtag
        $paul = $this->createMitarbeiter('Paul')['id'];
        $this->kontingent($paul, 2024);
        $this->abwesenheit($paul, '2024-07-01', '2024-07-05', 5);
        foreach (['2025-01-13', '2025-05-12', '2025-10-06'] as $tag) {
            $this->zuweisung($paul, $tag);
        }
        $this->abwesenheit($paul, '2025-10-20', '2025-10-24', 5, 'sick');
        // Quirin: Übertrag 20 bis 31.03.2025, 4 Tage im Februar, 10 im August (nach dem Verfall)
        $quirin = $this->createMitarbeiter('Quirin')['id'];
        $this->kontingent($quirin, 2024);
        $this->abwesenheit($quirin, '2024-07-01', '2024-07-12', 10);
        $this->kontingent($quirin, 2025);
        $this->abwesenheit($quirin, '2025-02-03', '2025-02-06', 4);
        $this->abwesenheit($quirin, '2025-08-04', '2025-08-15', 10);
        // Rita: Werte von Hand (Anspruch 20, Übertrag 8), Urlaub im Juni
        $rita = $this->createMitarbeiter('Rita')['id'];
        $this->kontingent($rita, 2024);
        $this->kontingent($rita, 2025, 20, 8, 1);
        $this->abwesenheit($rita, '2025-06-02', '2025-06-06', 5);
        // Sven: 2023 ausgeschieden
        $sven = $this->createMitarbeiter('Sven')['id'];
        $this->db->exec("UPDATE employees SET active = 0 WHERE id = '$sven'");
        $this->kontingent($sven, 2023);
        $this->abwesenheit($sven, '2023-05-08', '2023-05-12', 5);
        // Tina: 2024 nur krank, 2025 nicht da, 2026 wieder Urlaub
        $tina = $this->createMitarbeiter('Tina')['id'];
        $this->abwesenheit($tina, '2024-03-04', '2024-03-08', 5, 'sick');
        $this->abwesenheit($tina, '2026-03-02', '2026-03-06', 5);
        // Udo: Teilzeit, nur nach dem Stichtag eingeplant
        $udo = $this->createMitarbeiter('Udo')['id'];
        $this->db->exec("UPDATE employees SET work_days = '1,3,5', work_days_strict = 1, annual_leave_days = NULL WHERE id = '$udo'");
        $this->zuweisung($udo, '2025-12-03');
        $this->db->exec("UPDATE employees SET annual_leave_days = NULL");

        $vorher = $this->konten(2025);
        $this->assertSame(30.0, $vorher["$paul|2026"][1], 'Paul: voller Anspruch 2025 als Übertrag');
        $this->assertSame(16.0, $vorher["$quirin|2025"][4], 'Quirin: 16 Tage verfallen');

        $controller = new class($this->db) extends \DataCleanupController {
            use \Tests\Support\EingabeSetzen;
            protected function now(): int { return strtotime('2026-11-23 10:00'); }
        };
        $controller->setInput(['months' => 12, 'categories' => ['schedule', 'absences', 'allowances'], 'confirm' => true]);
        $antwort = $this->antwort(fn() => $controller->execute([]));
        $this->assertSame(200, $antwort->status);
        $this->assertSame('2025-11-17', $antwort->nutzdaten()['cutoff_date']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM absences WHERE end_date < '2025-11-17'")->fetchColumn());

        $this->assertSame($vorher, $this->konten(2025));
    }

    public function testCountForTableDoesNotCountRecentData(): void
    {
        $this->createRecentData(); // Nur aktuelle Daten

        $controller = new \DataCleanupController($this->db);
        $categories = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue();

        $dpTable = $categories['schedule']['tables'][0];
        $count = $this->callPrivateMethod($controller, 'countForTable', [$dpTable, 24]);
        $this->assertEquals(0, $count, 'Aktuelle Daten sollten nicht gezaehlt werden');
    }

    public function testCutoffDateCalculation(): void
    {
        $controller = new \DataCleanupController($this->db);
        $cutoff = $this->callPrivateMethod($controller, 'getCutoffDate', [24]);

        // Montag der Woche vor 24 Monaten: Zuweisungen und Wochenschichten enden an derselben Grenze
        $expected = date('Y-m-d', strtotime('monday this week', strtotime('-24 months')));
        $this->assertEquals($expected, $cutoff);
        $this->assertSame('1', date('N', strtotime($cutoff)));
    }

    // =========================================================================
    // Execute Tests
    // =========================================================================

    public function testDeleteForTableDeletesOldData(): void
    {
        $this->createOldDienstplanData(30);
        $this->createRecentData();

        $countBefore = (int)$this->db->query("SELECT COUNT(*) as cnt FROM assignments WHERE as_lead = 0")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertGreaterThanOrEqual(2, $countBefore);

        $controller = new \DataCleanupController($this->db);
        $categories = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue();

        // Loesche alte Dienstplan-Eintraege
        $dpTable = $categories['schedule']['tables'][0];
        $deleted = $this->callPrivateMethod($controller, 'deleteForTable', [$dpTable, 24]);

        $this->assertGreaterThan(0, $deleted, 'Es sollten Eintraege geloescht worden sein');

        $countAfter = (int)$this->db->query("SELECT COUNT(*) as cnt FROM assignments WHERE as_lead = 0")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertLessThan($countBefore, $countAfter, 'Nach Bereinigung sollten weniger Eintraege vorhanden sein');
        $this->assertGreaterThanOrEqual(1, $countAfter, 'Aktuelle Eintraege sollten erhalten bleiben');
    }

    public function testDeleteForTableDoesNotAffectRecentData(): void
    {
        $this->createRecentData();

        $countBefore = (int)$this->db->query("SELECT COUNT(*) as cnt FROM assignments WHERE as_lead = 0")->fetch(PDO::FETCH_ASSOC)['cnt'];

        $controller = new \DataCleanupController($this->db);
        $categories = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue();

        $dpTable = $categories['schedule']['tables'][0];
        $deleted = $this->callPrivateMethod($controller, 'deleteForTable', [$dpTable, 24]);

        $this->assertEquals(0, $deleted, 'Keine aktuellen Eintraege sollten geloescht werden');
        
        $countAfter = (int)$this->db->query("SELECT COUNT(*) as cnt FROM assignments WHERE as_lead = 0")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertEquals($countBefore, $countAfter);
    }

    public function testAuditLogNeverInCleanableCategories(): void
    {
        $controller = new \DataCleanupController($this->db);
        $categories = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue();

        foreach ($categories as $key => $cat) {
            foreach ($cat['tables'] as $tableDef) {
                $this->assertNotEquals('audit_log', $tableDef['table'],
                    "audit_log darf nie in bereinigbaren Kategorien erscheinen (gefunden in {$key})");
            }
        }
    }

    public function testAuditLogSurvivesFullCleanup(): void
    {
        // User für FK-Constraint erstellen
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active) VALUES ('test', 'testuser', 'hash', 'admin', 1)");

        // Erstelle einen Audit-Log-Eintrag der älter als die Schwelle ist
        $oldDate = date('Y-m-d H:i:s', strtotime('-36 months'));
        $this->db->exec("INSERT INTO audit_log (user_id, username, action, entity_type, timestamp) VALUES ('test', 'testuser', 'old_action', 'test', '{$oldDate}')");
        
        $auditCountBefore = (int)$this->db->query("SELECT COUNT(*) as cnt FROM audit_log")->fetch(PDO::FETCH_ASSOC)['cnt'];

        $controller = new \DataCleanupController($this->db);
        $categories = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue();

        // Loesche ALLES was bereinigbar ist
        foreach ($categories as $cat) {
            foreach ($cat['tables'] as $tableDef) {
                $this->callPrivateMethod($controller, 'deleteForTable', [$tableDef, 24]);
            }
        }

        // Audit-Log muss unberuehrt sein
        $auditCountAfter = (int)$this->db->query("SELECT COUNT(*) as cnt FROM audit_log")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertEquals($auditCountBefore, $auditCountAfter, 
            'Audit-Log darf durch Datenbereinigung NICHT geloescht werden');
    }

    public function testAuthGarbageCollectionCleansExpiredSessions(): void
    {
        // User für FK-Constraint erstellen
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active) VALUES ('test-user', 'test_gc_user', 'hash', 'admin', 1)");

        // Erstelle abgelaufene Sessions
        $this->db->exec("INSERT INTO user_sessions (id, user_id, token, expires_at) VALUES ('old-session', 'test-user', 'old-token', datetime('now', '-7 days'))");
        $this->db->exec("INSERT INTO user_sessions (id, user_id, token, expires_at) VALUES ('active-session', 'test-user', 'active-token', datetime('now', '+1 day'))");

        // Erstelle abgelaufene Export-Tokens
        $this->db->exec("INSERT INTO export_tokens (token, user_id, scope, expires_at) VALUES ('old-export', 'test-user', 'pdf', datetime('now', '-1 day'))");

        // Auth GC simulieren via Reflection
        $auth = new \Auth($this->db);
        $reflection = new \ReflectionClass($auth);
        $method = $reflection->getMethod('cleanupExpiredTokens');
        $method->invoke($auth);

        // Abgelaufene Session sollte weg sein
        $stmt = $this->db->query("SELECT COUNT(*) as cnt FROM user_sessions WHERE id = 'old-session'");
        $this->assertEquals(0, (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'], 'Abgelaufene Session sollte geloescht sein');

        // Aktive Session sollte bleiben
        $stmt = $this->db->query("SELECT COUNT(*) as cnt FROM user_sessions WHERE id = 'active-session'");
        $this->assertEquals(1, (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'], 'Aktive Session sollte erhalten bleiben');

        // Abgelaufene Export-Tokens sollten weg sein
        $stmt = $this->db->query("SELECT COUNT(*) as cnt FROM export_tokens WHERE token = 'old-export'");
        $this->assertEquals(0, (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'], 'Abgelaufene Export-Tokens sollten geloescht sein');
    }

    // =========================================================================
    // Stats Tests
    // =========================================================================

    public function testOldDienstplanDataIsDetected(): void
    {
        $this->createOldDienstplanData(30);

        // Direkt SQL prüfen: Datum < Cutoff
        $cutoff = date('Y-m-d', strtotime('-24 months'));
        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM assignments WHERE as_lead = 0 AND date < ?");
        $stmt->execute([$cutoff]);
        $count = (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        $this->assertGreaterThan(0, $count, 'Alte Dienstplan-Daten sollten erkannt werden');
    }

    public function testRetentionConfigDefaultExists(): void
    {
        $this->assertSame('24', \Settings::get($this->db, 'general', 'data_retention_months'));
    }

    public function testCleanupRecommendedWhenOldDataExists(): void
    {
        $this->createOldDienstplanData(30);
        $this->setting('general', 'data_retention_months', '24');

        $cutoff = date('Y-m-d', strtotime('-24 months'));
        $count = 0;
        
        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM assignments WHERE as_lead = 0 AND date < ?");
        $stmt->execute([$cutoff]);
        $count += (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        $this->assertGreaterThan(0, $count, 'Bei alten Daten ueber der Schwelle sollte Bereinigung empfohlen werden');
    }

    // =========================================================================
    // Retention Tests
    // =========================================================================

    public function testRetentionCanBeUpdatedInDatabase(): void
    {
        $this->setting('general', 'data_retention_months', '36');
        $result = ['value' => $this->storedSetting('general', 'data_retention_months')];

        $this->assertNotNull($result);
        $this->assertEquals('36', $result['value']);
    }

    public function testRetentionMonthsReadFromConfig(): void
    {
        $this->setting('general', 'data_retention_months', '48');

        $controller = new \DataCleanupController($this->db);
        $months = $this->callPrivateMethod($controller, 'getDataRetentionMonths');
        
        $this->assertEquals(48, $months);
    }

    public function testOhneGespeicherteFristGilt24Monate(): void
    {
        $this->setting('general', 'data_retention_months', null);

        $controller = new \DataCleanupController($this->db);
        $this->assertSame(24, $this->callPrivateMethod($controller, 'getDataRetentionMonths'));
    }

    // =========================================================================
    // Check Endpoint Tests
    // =========================================================================

    public function testOldDataExceedsCutoff(): void
    {
        $this->createOldDienstplanData(30);
        $this->setting('general', 'data_retention_months', '24');

        $cutoff = date('Y-m-d', strtotime('-24 months'));
        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM assignments WHERE as_lead = 0 AND date < ?");
        $stmt->execute([$cutoff]);
        $count = (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        $this->assertGreaterThan(0, $count, 'Alte Daten sollten ueber der Schwelle liegen');
    }

    public function testRecentDataBelowCutoff(): void
    {
        $this->createRecentData();
        
        $cutoff = date('Y-m-d', strtotime('-24 months'));
        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM assignments WHERE as_lead = 0 AND date < ?");
        $stmt->execute([$cutoff]);
        $count = (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        $this->assertEquals(0, $count, 'Aktuelle Daten sollten unter der Schwelle liegen');
    }

    // =========================================================================
    // Nachrichten-Bereinigung Tests
    // =========================================================================

    public function testDeleteOldNachrichten(): void
    {
        // Alte Nachricht
        $oldDate = date('Y-m-d H:i:s', strtotime('-30 months'));
        $this->db->exec("INSERT INTO messages (kind, title, body, created_at) VALUES ('day_note', 'Alte Nachricht', 'Inhalt', '{$oldDate}')");
        
        // Aktuelle Nachricht
        $this->db->exec("INSERT INTO messages (kind, title, body, created_at) VALUES ('announcement', 'Neue Nachricht', 'Inhalt', datetime('now'))");

        $countBefore = (int)$this->db->query("SELECT COUNT(*) as cnt FROM messages")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertEquals(2, $countBefore);

        $controller = new \DataCleanupController($this->db);
        $categories = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue();

        foreach ($categories['messages']['tables'] as $tableDef) {
            $this->callPrivateMethod($controller, 'deleteForTable', [$tableDef, 24]);
        }

        $countAfter = (int)$this->db->query("SELECT COUNT(*) as cnt FROM messages")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertEquals(1, $countAfter, 'Nur alte Nachrichten sollten gelöscht werden');
    }

    // =========================================================================
    // Multiple Categories Test
    // =========================================================================

    public function testDeleteMultipleCategoriesAtOnce(): void
    {
        $this->createOldDienstplanData(30);
        $this->createOldAbwesenheiten(30);

        $dpBefore = (int)$this->db->query("SELECT COUNT(*) as cnt FROM assignments WHERE as_lead = 0")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $abBefore = (int)$this->db->query("SELECT COUNT(*) as cnt FROM absences")->fetch(PDO::FETCH_ASSOC)['cnt'];

        $controller = new \DataCleanupController($this->db);
        $categories = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue();

        foreach (['schedule', 'absences'] as $catKey) {
            foreach ($categories[$catKey]['tables'] as $tableDef) {
                $this->callPrivateMethod($controller, 'deleteForTable', [$tableDef, 24]);
            }
        }

        $dpAfter = (int)$this->db->query("SELECT COUNT(*) as cnt FROM assignments WHERE as_lead = 0")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $abAfter = (int)$this->db->query("SELECT COUNT(*) as cnt FROM absences")->fetch(PDO::FETCH_ASSOC)['cnt'];

        $this->assertLessThan($dpBefore, $dpAfter, 'Dienstplan-Daten sollten bereinigt worden sein');
        $this->assertLessThan($abBefore, $abAfter, 'Abwesenheiten sollten bereinigt worden sein');
    }

    // =========================================================================
    // Edge Cases
    // =========================================================================

    public function testFormatBytesHelper(): void
    {
        $controller = new \DataCleanupController($this->db);
        
        $this->assertEquals('500 Bytes', $this->callPrivateMethod($controller, 'formatBytes', [500]));
        $this->assertEquals('1.00 KB', $this->callPrivateMethod($controller, 'formatBytes', [1024]));
        $this->assertEquals('1.50 MB', $this->callPrivateMethod($controller, 'formatBytes', [1572864]));
        $this->assertEquals('1.00 GB', $this->callPrivateMethod($controller, 'formatBytes', [1073741824]));
    }

    public function testYearWeekModeForWochenschichten(): void
    {
        $bereich = $this->createBereich('WS-Bereich');
        
        // Alte Wochenschicht (30 Monate her)
        $oldYear = (int)date('o', strtotime('-30 months'));
        $oldKw = (int)date('W', strtotime('-30 months'));
        $this->db->exec("INSERT INTO shifts (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff) VALUES ({$oldYear}, {$oldKw}, 1, '{$bereich['id']}', 'Alt', '08:00', '16:00', 8, 1)");
        
        // Aktuelle Wochenschicht
        $curYear = (int)date('o');
        $curKw = (int)date('W');
        $this->db->exec("INSERT INTO shifts (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff) VALUES ({$curYear}, {$curKw}, 1, '{$bereich['id']}', 'Aktuell', '08:00', '16:00', 8, 1)");

        $controller = new \DataCleanupController($this->db);
        $categories = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue();

        // Finde die wochenschichten-Tabelle
        foreach ($categories['schedule']['tables'] as $tableDef) {
            if ($tableDef['table'] === 'shifts') {
                $count = $this->callPrivateMethod($controller, 'countForTable', [$tableDef, 24]);
                $this->assertGreaterThan(0, $count, 'Alte Wochenschichten sollten gezaehlt werden');

                $deleted = $this->callPrivateMethod($controller, 'deleteForTable', [$tableDef, 24]);
                $this->assertGreaterThan(0, $deleted, 'Alte Wochenschichten sollten geloescht werden');
            }
        }

        // Aktuelle Wochenschicht muss noch da sein
        $remaining = (int)$this->db->query("SELECT COUNT(*) as cnt FROM shifts")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertEquals(1, $remaining, 'Aktuelle Wochenschicht muss erhalten bleiben');
    }

    public function testKontingenteYearOnlyMode(): void
    {
        $mitarbeiter = $this->createMitarbeiter('Kontingent-MA');
        // -4 Jahre: sicher unter dem 24-Monats-Cutoff-JAHR. Mit "-30 months" lag das
        // alte Kontingent je nach Testdatum im selben Jahr wie der Cutoff (year < ? griff nicht)
        $oldYear = (int)date('Y') - 4;
        $curYear = (int)date('Y');

        $this->db->exec("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES ('{$mitarbeiter['id']}', 'vacation', {$oldYear}, 30)");
        $this->db->exec("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES ('{$mitarbeiter['id']}', 'vacation', {$curYear}, 30)");

        $controller = new \DataCleanupController($this->db);
        $categories = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue();

        foreach ($categories['allowances']['tables'] as $tableDef) {
            $this->callPrivateMethod($controller, 'deleteForTable', [$tableDef, 24]);
        }

        $remaining = (int)$this->db->query("SELECT COUNT(*) as cnt FROM leave_allowances")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertEquals(1, $remaining, 'Nur alte Kontingente sollten geloescht werden');
    }

    public function testAngehefteteUndGueltigeAnkuendigungenBleiben(): void
    {
        $alt = date('Y-m-d H:i:s', strtotime('-30 months'));
        $spaeter = date('Y-m-d H:i:s', strtotime('+1 month'));
        $neu = $this->db->prepare("INSERT INTO messages (kind, title, created_at, pinned, valid_until, active) VALUES ('announcement', ?, ?, ?, ?, ?)");
        $neu->execute(['Abgelaufen', $alt, 0, date('Y-m-d H:i:s', strtotime('-29 months')), 1]);
        $neu->execute(['Abgeschaltet', $alt, 0, null, 0]);
        $neu->execute(['Angeheftet', $alt, 1, null, 1]);
        $neu->execute(['Noch gültig', $alt, 0, $spaeter, 1]);
        // Ohne Enddatum gilt eine Ankündigung unbegrenzt und ist im Portal weiter zu sehen
        $neu->execute(['Unbefristet', $alt, 0, null, 1]);

        $controller = new \DataCleanupController($this->db);
        $kategorie = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue()['messages']['tables'][0];
        $this->callPrivateMethod($controller, 'deleteForTable', [$kategorie, 24]);

        $titel = $this->db->query("SELECT title FROM messages ORDER BY title")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['Angeheftet', 'Noch gültig', 'Unbefristet'], $titel);
    }

    public function testExportEnthaeltGenauDieZeilenDerLoeschung(): void
    {
        $alt = date('Y-m-d H:i:s', strtotime('-30 months'));
        $neu = $this->db->prepare("INSERT INTO messages (kind, title, created_at, pinned, valid_until) VALUES ('day_note', ?, ?, ?, ?)");
        $neu->execute(['Alt', $alt, 0, null]);
        $neu->execute(['Angeheftet', $alt, 1, null]);
        $neu->execute(['Noch gültig', $alt, 0, date('Y-m-d H:i:s', strtotime('+1 month'))]);

        $controller = new \DataCleanupController($this->db);
        $tabelle = (new \ReflectionClassConstant(\DataCleanupController::class, 'CATEGORIES'))->getValue()['messages']['tables'][0];

        // Auch eine abgeschaltete Ankündigung ohne Enddatum gehört dazu, eine aktive nicht
        $this->db->prepare("INSERT INTO messages (kind, title, created_at, active) VALUES ('announcement', 'Abgeschaltet', ?, 0), ('announcement', 'Unbefristet', ?, 1)")
            ->execute([$alt, $alt]);

        $this->assertEqualsCanonicalizing(['Abgeschaltet', 'Alt'], array_column($this->callPrivateMethod($controller, 'exportRows', [$tabelle, 24]), 'title'));
        $this->assertSame(2, $this->callPrivateMethod($controller, 'countForTable', [$tabelle, 24]));
        $this->assertSame(2, $this->callPrivateMethod($controller, 'deleteForTable', [$tabelle, 24]));
    }

    public function testUnbekannteKategorieGibt400(): void
    {
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        \Registry::set('currentUser', ['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $controller = new class($this->db) extends \DataCleanupController { use \Tests\Support\EingabeSetzen; };

        foreach ([['schedule', 'gibt-es-nicht'], 'schedule', [['schedule']]] as $kategorien) {
            $controller->setInput(['months' => 24, 'categories' => $kategorien, 'confirm' => true]);
            $this->assertSame(400, $this->antwort(fn() => $controller->execute())->status, json_encode($kategorien));
        }
    }
}
