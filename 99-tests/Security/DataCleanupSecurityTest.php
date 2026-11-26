<?php

namespace Tests\Security;

use PDO;

/**
 * Datenbereinigung: Mindest- und Höchstfrist, jüngere Daten, Stammdaten und das
 * Audit-Log bleiben erhalten, Bereinigung und Friständerung werden protokolliert.
 * Der Zugriffsschutz steht in AdminEndpunkteTest.
 */
class DataCleanupSecurityTest extends \Tests\ApiTestCase
{
    private function alsAdmin(): object
    {
        $admin = $this->createAdminUser();
        $this->alsBenutzer($admin);
        return new class($this->db) extends \DataCleanupController { use \Tests\Support\EingabeSetzen; };
    }

    // =========================================================================
    // Audit-Log-Schutz Tests
    // =========================================================================

    public function testAuditLogSurvivesFullCleanup(): void
    {
        // User für FK-Constraint erstellen
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active) VALUES ('test-user', 'testuser', 'hash', 'admin', 1)");

        // Erstelle alte Audit-Einträge
        $oldDate = date('Y-m-d H:i:s', strtotime('-48 months'));
        for ($i = 0; $i < 5; $i++) {
            $this->db->exec("INSERT INTO audit_log (user_id, username, action, entity_type, timestamp) 
                VALUES ('test-user', 'testuser', 'old_action_{$i}', 'test', '{$oldDate}')");
        }
        
        $auditBefore = (int)$this->db->query("SELECT COUNT(*) as cnt FROM audit_log")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertEquals(5, $auditBefore);

        // Fuehre Bereinigung via private Methoden durch (umgeht Auth)
        $controller = new \DataCleanupController($this->db);
        $reflection = new \ReflectionClass($controller);
        $deleteMethod = $reflection->getMethod('deleteForTable');

        $categories = $reflection->getConstant('CATEGORIES');

        // Loesche ALLES was bereinigbar ist
        foreach ($categories as $cat) {
            foreach ($cat['tables'] as $tableDef) {
                $deleteMethod->invoke($controller, $tableDef, 6);
            }
        }

        // ALLE alten Audit-Einträge müssen noch da sein
        $auditAfter = (int)$this->db->query("SELECT COUNT(*) as cnt FROM audit_log")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertEquals($auditBefore, $auditAfter, 
            'Audit-Log-Eintraege duerfen durch Datenbereinigung NICHT verringert werden');
    }

    // =========================================================================
    // Aufbewahrungsfrist
    // =========================================================================

    public function testAufbewahrungsfristMussZwischenSechsUndHundertzwanzigMonatenLiegen(): void
    {
        $controller = $this->alsAdmin();

        foreach ([5 => 400, 121 => 400, 6 => 200, 120 => 200] as $monate => $status) {
            $controller->setInput(['retention_months' => $monate]);
            $this->assertSame($status, $this->antwort(fn() => $controller->updateRetention([]))->status, "{$monate} Monate");
        }
    }

    public function testFristaenderungStehtImAuditLog(): void
    {
        $controller = $this->alsAdmin();
        $controller->setInput(['retention_months' => 36]);

        $this->antwort(fn() => $controller->updateRetention([]));

        $eintrag = $this->db->query("SELECT new_data FROM audit_log WHERE action = 'data_retention_update'")->fetchColumn();
        $this->assertSame(['retention_months' => 36], json_decode($eintrag, true));
    }

    public function testBereinigungLoeschtNieDatenJuengerAlsSechsMonate(): void
    {
        $controller = $this->alsAdmin();
        $ma = $this->createMitarbeiter('Ma');
        $schicht = $this->createSchicht($this->createBereich('B')['id']);
        foreach (['-4 months', '-30 months'] as $alter) {
            $datum = date('Y-m-d', strtotime($alter));
            $this->db->prepare("INSERT INTO assignments (year, week, employee_id, shift_id, date) VALUES (?, ?, ?, ?, ?)")
                ->execute([(int)date('o', strtotime($datum)), (int)date('W', strtotime($datum)), $ma['id'], (string)$schicht['id'], $datum]);
        }
        $controller->setInput(['months' => 1, 'categories' => ['schedule'], 'confirm' => true]);
        $this->assertSame(400, $this->antwort(fn() => $controller->execute([]))->status);
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM assignments WHERE as_lead = 0")->fetchColumn());

        $controller->setInput(['months' => 6, 'categories' => ['schedule'], 'confirm' => true]);
        $this->assertSame(200, $this->antwort(fn() => $controller->execute([]))->status);

        $verbleibend = $this->db->query("SELECT date FROM assignments WHERE as_lead = 0")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([date('Y-m-d', strtotime('-4 months'))], $verbleibend);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'data_cleanup_execute'")->fetchColumn());
    }

    public function testCutoffDateCalculationMinimum(): void
    {
        $controller = new \DataCleanupController($this->db);
        $reflection = new \ReflectionClass($controller);
        $method = $reflection->getMethod('getCutoffDate');

        // 6 Monate Cutoff
        $cutoff6 = $method->invoke($controller, 6);
        $expected6 = date('Y-m-d', strtotime('monday this week', strtotime('-6 months')));
        $this->assertEquals($expected6, $cutoff6);

        // Cutoff sollte immer in der Vergangenheit liegen
        $this->assertLessThan(date('Y-m-d'), $cutoff6);
    }

    // =========================================================================
    // Daten-Integritaet Tests
    // =========================================================================

    public function testRecentDataNeverDeleted(): void
    {
        $bereich = $this->createBereich('Schutz-Bereich');
        $mitarbeiter = $this->createMitarbeiter('Schutz-MA');
        $schicht = $this->createSchicht($bereich['id']);

        // Eintrag von gestern
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $stmt = $this->db->prepare("INSERT INTO assignments (year, week, employee_id, shift_id, date) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([
            (int)date('Y'), (int)date('W'),
            $mitarbeiter['id'], $schicht['id'], $yesterday
        ]);

        // Eintrag von heute
        $today = date('Y-m-d');
        $stmt->execute([
            (int)date('Y'), (int)date('W'),
            $mitarbeiter['id'], $schicht['id'], $today
        ]);

        // Cleanup via private Methoden
        $controller = new \DataCleanupController($this->db);
        $reflection = new \ReflectionClass($controller);
        $deleteMethod = $reflection->getMethod('deleteForTable');

        $categories = $reflection->getConstant('CATEGORIES');

        foreach ($categories['schedule']['tables'] as $tableDef) {
            $deleteMethod->invoke($controller, $tableDef, 6);
        }

        // Beide Einträge müssen noch da sein
        $count = (int)$this->db->query("SELECT COUNT(*) as cnt FROM assignments WHERE as_lead = 0")->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertEquals(2, $count, 'Aktuelle Dienstplan-Eintraege duerfen nie geloescht werden');
    }

    public function testStammdatenNeverAffected(): void
    {
        $bereich = $this->createBereich('Stamm-Bereich');
        $mitarbeiter = $this->createMitarbeiter('Stamm-MA');
        // Aktuelle KW verwenden: die Default-Fixture (year 2026, week 1) fällt je nach
        // Testdatum unter den Retention-Cutoff und wird dann korrekt gelöscht
        $schicht = $this->createSchicht($bereich['id'], [
            'year' => (int)date('o'),
            'week' => (int)date('W')
        ]);
        $admin = $this->createAdminUser();

        // Fuehre Bereinigung aller Kategorien via private Methoden durch
        $controller = new \DataCleanupController($this->db);
        $reflection = new \ReflectionClass($controller);
        $deleteMethod = $reflection->getMethod('deleteForTable');

        $categories = $reflection->getConstant('CATEGORIES');

        foreach ($categories as $cat) {
            foreach ($cat['tables'] as $tableDef) {
                $deleteMethod->invoke($controller, $tableDef, 6);
            }
        }

        // Stammdaten prüfen
        $b = $this->db->query("SELECT COUNT(*) as cnt FROM areas WHERE id = '{$bereich['id']}'")->fetch(PDO::FETCH_ASSOC);
        $this->assertEquals(1, (int)$b['cnt'], 'Bereiche duerfen nicht geloescht werden');

        $m = $this->db->query("SELECT COUNT(*) as cnt FROM employees WHERE id = '{$mitarbeiter['id']}'")->fetch(PDO::FETCH_ASSOC);
        $this->assertEquals(1, (int)$m['cnt'], 'Mitarbeiter duerfen nicht geloescht werden');

        $s = $this->db->query("SELECT COUNT(*) as cnt FROM shifts WHERE id = {$schicht['id']}")->fetch(PDO::FETCH_ASSOC);
        $this->assertEquals(1, (int)$s['cnt'], 'Wochenschichten duerfen nicht geloescht werden');

        $u = $this->db->query("SELECT COUNT(*) as cnt FROM users WHERE id = '{$admin['id']}'")->fetch(PDO::FETCH_ASSOC);
        $this->assertEquals(1, (int)$u['cnt'], 'Users duerfen nicht geloescht werden');
    }
}
