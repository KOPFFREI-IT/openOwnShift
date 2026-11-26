<?php
/**
 * Anonymisieren eines Mitarbeiters (Recht auf Vergessenwerden): Danach steht
 * sein Name nirgends mehr im Audit-Log, auch nicht in Einträgen zu seinen
 * Abwesenheiten, Kontingenten, Zuweisungen und seinem Konto.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class AnonymisierungTest extends TestCase
{
    private string $maId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->maId = $this->createMitarbeiter('Erika Musterfrau')['id'];
        $this->db->prepare("INSERT INTO users (id, username, email, password_hash, role, employee_id) VALUES ('u-erika', 'erika.m', 'erika@example.test', 'x', 'employee', ?)")
            ->execute([$this->maId]);
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    private function anonymisiere(): void
    {
        $controller = new class($this->db) extends \EmployeesController { use EingabeSetzen; };
        $this->assertSame(200, $this->antwort(fn() => $controller->anonymize(['id' => $this->maId]))->status);
    }

    /** Protokoll als Text, in dem kein personenbezogener Wert mehr vorkommen darf */
    private function protokoll(): string
    {
        return json_encode($this->db->query("SELECT * FROM audit_log")->fetchAll(), JSON_UNESCAPED_UNICODE);
    }

    public function testEintraegeZuAbwesenheitenKontingentenUndKontoOhneNamen(): void
    {
        $admin = ['id' => 'admin-1', 'username' => 'admin'];
        // Krankmeldung über den Controller (aktuelles Format mit Mitarbeiter-ID)
        $abwesenheiten = new class($this->db) extends \AbsencesController { use EingabeSetzen; };
        $abwesenheiten->setInput(['employee_id' => $this->maId, 'type_id' => 'sick', 'start_date' => '2026-03-02', 'end_date' => '2026-03-03']);
        $this->antwort(fn() => $abwesenheiten->create());
        // Ältere Einträge ohne Mitarbeiter-ID in den Daten
        $this->db->exec("INSERT INTO absences (employee_id, type_id, start_date, end_date, status) VALUES ('{$this->maId}', 'vacation', '2026-04-01', '2026-04-02', 'approved')");
        $abwesenheitId = (string)$this->db->lastInsertId();
        \AuditService::log($this->db, $admin, 'request_approve', 'absence', $abwesenheitId, 'Erika Musterfrau', null, ['start_date' => '2026-04-01']);
        $this->db->exec("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES ('{$this->maId}', 'vacation', 2026, 30)");
        \AuditService::log($this->db, $admin, 'allowance_update', 'leave_allowance', (string)$this->db->lastInsertId(), 'Erika Musterfrau', null, ['year' => 2026]);
        \AuditService::log($this->db, $admin, 'assignment_exception', 'assignment', '7', 'Erika Musterfrau', null, ['date' => '2026-03-04']);
        \AuditService::log($this->db, $admin, 'calendar_token_regenerate', 'calendar', $this->maId, 'Erika Musterfrau');
        \AuditService::log($this->db, null, 'login_failed', 'auth', null, 'erika.m');
        \AuditService::log($this->db, null, 'login_failed', 'auth', null, 'Erika@Example.test');
        \AuditService::log($this->db, ['id' => 'u-erika', 'username' => 'erika.m'], 'login_success', 'auth', 'u-erika', 'erika.m');
        \AuditService::log($this->db, $admin, 'employee_update', 'employee', $this->maId, 'Erika Musterfrau', null, ['email' => 'erika@example.test']);

        $this->anonymisiere();

        $protokoll = $this->protokoll();
        foreach (['Erika', 'Musterfrau', 'erika.m', 'erika@example.test', 'sick'] as $wert) {
            $this->assertStringNotContainsString($wert, $protokoll);
        }
        // Die Einträge selbst bleiben als Nachweis
        $this->assertSame(10, (int)$this->db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn());
    }

    public function testAnonymisierteSindGekennzeichnetUnabhaengigVomNamen(): void
    {
        $bereich = $this->createBereich('Kasse')['id'];
        $schicht = (string)$this->createSchicht($bereich, ['year' => 2026, 'week' => 20])['id'];
        $this->createZuweisung(2026, 20, $this->maId, $schicht, '2026-05-11');
        $andere = $this->createMitarbeiter('Anonymisiert_ohne Grund')['id'];
        $this->db->exec("UPDATE employees SET active = 0 WHERE id = '$andere'");

        $this->anonymisiere();

        $_GET = ['active_only' => '0'];
        $liste = new class($this->db) extends \EmployeesController { use EingabeSetzen; };
        $kennung = array_column($this->antwort(fn() => $liste->list())->nutzdaten(), 'anonymized', 'id');
        $_GET = [];
        $this->assertTrue($kennung[$this->maId]);
        $this->assertFalse($kennung[$andere], 'nur deaktiviert, auch wenn der Name so aussieht');

        $plan = new class($this->db) extends \AssignmentsController { use EingabeSetzen; };
        $info = $this->antwort(fn() => $plan->list(['year' => '2026', 'week' => '20']))->nutzdaten()['employees'];
        $this->assertTrue($info[$this->maId]['anonymized']);
    }

    public function testAnonymisierteLassenSichWederAendernNochReaktivieren(): void
    {
        $this->anonymisiere();
        $name = $this->db->query("SELECT name FROM employees WHERE id = '{$this->maId}'")->fetchColumn();

        $controller = new class($this->db) extends \EmployeesController { use EingabeSetzen; };
        $controller->setInput(['name' => 'Erika Musterfrau', 'active' => 1, 'weekly_hours' => 40]);
        $aendern = $this->antwort(fn() => $controller->update(['id' => $this->maId]));
        $controller->setInput(['username' => 'erika2', 'password' => 'GeheimGeheim123!']);
        $konto = $this->antwort(fn() => $controller->createUserAccount(['id' => $this->maId]));

        $this->assertSame([409, 'anonymized'], [$aendern->status, $aendern->code()]);
        $this->assertSame([409, 'anonymized'], [$konto->status, $konto->code()]);
        $zeile = $this->db->query("SELECT name, active, anonymized FROM employees WHERE id = '{$this->maId}'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['name' => $name, 'active' => 0, 'anonymized' => 1], $zeile);
    }

    public function testKontenverwaltungUmgehtDieAnonymisierungNicht(): void
    {
        $this->anonymisiere();
        $konten = new class($this->db) extends \UserController { use EingabeSetzen; };

        // Konto des anonymisierten Mitarbeiters: keine Adresse, keine Reaktivierung
        $konten->setInput(['role' => 'employee', 'email' => 'erika@example.test', 'active' => 1]);
        $aendern = $this->antwort(fn() => $konten->update(['id' => 'u-erika']));
        // Nach dem Löschen seines Kontos auch kein neues
        $this->db->exec("DELETE FROM users WHERE id = 'u-erika'");
        $konten->setInput(['username' => 'erika2', 'password' => 'GeheimGeheim123!', 'role' => 'employee', 'employee_id' => $this->maId]);
        $anlegen = $this->antwort(fn() => $konten->create());

        $this->assertSame([409, 'anonymized'], [$aendern->status, $aendern->code()]);
        $this->assertSame([409, 'anonymized'], [$anlegen->status, $anlegen->code()]);
        $this->assertNull($this->db->query("SELECT email FROM employees WHERE id = '{$this->maId}'")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM users WHERE employee_id = '{$this->maId}'")->fetchColumn());
    }

    public function testDoppeltesAnonymisierenWirdAbgewiesen(): void
    {
        $this->anonymisiere();
        $name = $this->db->query("SELECT name FROM employees WHERE id = '{$this->maId}'")->fetchColumn();
        $eintraege = (int)$this->db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();

        $controller = new class($this->db) extends \EmployeesController { use EingabeSetzen; };
        $antwort = $this->antwort(fn() => $controller->anonymize(['id' => $this->maId]));

        $this->assertSame([409, 'anonymized'], [$antwort->status, $antwort->code()]);
        $this->assertSame($name, $this->db->query("SELECT name FROM employees WHERE id = '{$this->maId}'")->fetchColumn());
        $this->assertSame($eintraege, (int)$this->db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn());
    }

    public function testAnonymisierungsEintragOhneKlarnamen(): void
    {
        $this->anonymisiere();

        $eintrag = $this->db->query("SELECT * FROM audit_log WHERE action = 'employee_anonymize'")->fetch();
        $this->assertNull($eintrag['old_data']);
        $this->assertStringNotContainsString('Erika', (string)$eintrag['new_data']);
    }

    public function testEintraegeAndererMitarbeiterBleiben(): void
    {
        $anderer = $this->createMitarbeiter('Max Mustermann')['id'];
        \AuditService::log($this->db, null, 'employee_update', 'employee', $anderer, 'Max Mustermann', null, ['hours' => 20]);

        $this->anonymisiere();

        $eintrag = $this->db->query("SELECT entity_name, new_data FROM audit_log WHERE entity_id = '$anderer'")->fetch();
        $this->assertSame(['entity_name' => 'Max Mustermann', 'new_data' => '{"hours":20}'], $eintrag);
    }

    private function loesche(): void
    {
        $controller = new class($this->db) extends \EmployeesController { use EingabeSetzen; };
        $this->assertSame(200, $this->antwort(fn() => $controller->delete(['id' => $this->maId]))->status);
    }

    /** Anmeldeversuche, Display-Sitzungen und Änderungsprotokoll mit Bezug zum Konto */
    private function kontospuren(): void
    {
        $this->db->exec("INSERT INTO two_factor_attempts (user_id, ip, success) VALUES ('u-erika', '198.51.100.7', 0)");
        $this->db->exec("INSERT INTO display_sessions (session_token, expires_at, user_id) VALUES ('s-erika', datetime('now', '+1 day'), 'u-erika')");
        $this->db->exec("INSERT INTO schedule_changes (year, week, change_type, employee_id, changed_by) VALUES (2026, 10, 'zuweisung', '{$this->maId}', 'erika.m')");
    }

    public function testLoeschenEntferntNamenAusDemProtokoll(): void
    {
        $abwesenheiten = new class($this->db) extends \AbsencesController { use EingabeSetzen; };
        $abwesenheiten->setInput(['employee_id' => $this->maId, 'type_id' => 'sick', 'start_date' => '2026-03-02', 'end_date' => '2026-03-03']);
        $this->antwort(fn() => $abwesenheiten->create());
        \AuditService::log($this->db, ['id' => 'admin-1', 'username' => 'admin'], 'employee_update', 'employee', $this->maId, 'Erika Musterfrau', null, ['email' => 'erika@example.test']);
        \AuditService::log($this->db, ['id' => 'u-erika', 'username' => 'erika.m'], 'login_success', 'auth', 'u-erika', 'erika.m');
        // Wie AuditService::logForEmployee: Name als Objekt, Regel in den Daten
        \AuditService::log($this->db, ['id' => 'admin-1', 'username' => 'admin'], 'availability_rule_create', 'availability_rule', '7', 'Erika Musterfrau', null,
            ['employee_id' => $this->maId, 'after' => ['start_time' => '08:00']]);

        $this->loesche();

        $protokoll = $this->protokoll();
        foreach (['Erika', 'Musterfrau', 'erika.m', 'erika@example.test', 'sick'] as $wert) {
            $this->assertStringNotContainsString($wert, $protokoll);
        }
        $eintrag = $this->db->query("SELECT * FROM audit_log WHERE action = 'employee_delete'")->fetch();
        $this->assertSame($this->maId, $eintrag['entity_id']);
        $this->assertNull($eintrag['old_data']);
    }

    public function testLoeschenEntferntKontospuren(): void
    {
        $this->kontospuren();

        $this->loesche();

        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM two_factor_attempts")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM display_sessions")->fetchColumn());
        $aenderung = $this->db->query("SELECT employee_id, changed_by FROM schedule_changes")->fetch();
        $this->assertNull($aenderung['employee_id']);
        $this->assertStringStartsWith('Gelöscht_', $aenderung['changed_by']);
    }

    public function testAnonymisierenEntferntKontospuren(): void
    {
        $this->kontospuren();

        $this->anonymisiere();

        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM two_factor_attempts")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM display_sessions")->fetchColumn());
        $this->assertStringStartsWith('Anonymisiert_', (string)$this->db->query("SELECT changed_by FROM schedule_changes")->fetchColumn());
    }

    public function testFrueherGeloeschtesKontoVerschwindetAuchAusDemProtokoll(): void
    {
        // Konto anlegen lassen (Eintrag mit Mitarbeiter-ID), selbst handeln, dann erst das Konto löschen
        \AuditService::log($this->db, ['id' => 'admin-1', 'username' => 'admin'], 'user_create', 'user', 'u-erika', 'erika.m', null,
            ['username' => 'erika.m', 'email' => 'erika@example.test', 'employee_id' => $this->maId]);
        \AuditService::log($this->db, ['id' => 'u-erika', 'username' => 'erika.m'], 'login_success', 'auth', 'u-erika', 'erika.m');
        $konten = new class($this->db) extends \UserController { use EingabeSetzen; };
        $this->assertSame(200, $this->antwort(fn() => $konten->delete(['id' => 'u-erika']))->status);
        $this->assertNull($this->db->query("SELECT user_id FROM audit_log WHERE action = 'login_success'")->fetchColumn());

        $this->anonymisiere();

        $protokoll = $this->protokoll();
        foreach (['Erika', 'Musterfrau', 'erika.m', 'erika@example.test'] as $wert) {
            $this->assertStringNotContainsString($wert, $protokoll);
        }
    }

    public function testNeuVergebenerNameEinerAnderenPersonBleibt(): void
    {
        $admin = ['id' => 'admin-1', 'username' => 'admin'];
        \AuditService::log($this->db, $admin, 'user_create', 'user', 'u-erika', 'erika.m', null,
            ['username' => 'erika.m', 'email' => 'erika@example.test', 'employee_id' => $this->maId]);
        $konten = new class($this->db) extends \UserController { use EingabeSetzen; };
        $this->assertSame(200, $this->antwort(fn() => $konten->delete(['id' => 'u-erika']))->status);
        // Der frei gewordene Name gehört jetzt einer anderen Person
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('u-neu', 'erika.m', 'x', 'employee')");
        \AuditService::log($this->db, ['id' => 'u-neu', 'username' => 'erika.m'], 'login_success', 'auth', 'u-neu', 'erika.m');
        $this->db->exec("INSERT INTO schedule_changes (year, week, change_type, changed_by) VALUES (2026, 11, 'zuweisung', 'erika.m')");

        $this->anonymisiere();

        $neu = $this->db->query("SELECT username, entity_name FROM audit_log WHERE user_id = 'u-neu'")->fetch();
        $this->assertSame(['erika.m', 'erika.m'], [$neu['username'], $neu['entity_name']]);
        $this->assertSame('erika.m', $this->db->query("SELECT changed_by FROM schedule_changes WHERE week = 11")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE username = 'admin' AND user_id IS NULL")->fetchColumn());
        $this->assertGreaterThan(0, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE username = 'admin'")->fetchColumn());
    }

    public function testNameMitUmlautWirdGefunden(): void
    {
        $this->db->exec("UPDATE users SET username = 'Ömer' WHERE id = 'u-erika'");
        \AuditService::log($this->db, null, 'login_failed', 'auth', null, 'Ömer');
        $this->db->exec("INSERT INTO schedule_changes (year, week, change_type, changed_by) VALUES (2026, 12, 'zuweisung', 'Ömer')");

        $this->anonymisiere();

        $this->assertStringNotContainsString('Ömer', $this->protokoll());
        $this->assertStringStartsWith('Anonymisiert_', (string)$this->db->query("SELECT changed_by FROM schedule_changes WHERE week = 12")->fetchColumn());
    }

    public function testAltesKontoOhneMitarbeiterIdWirdUeberDenNamenGefunden(): void
    {
        // Früheres Konto desselben Namens, protokolliert ohne Mitarbeiter-ID (älteres Format)
        $admin = ['id' => 'admin-1', 'username' => 'admin'];
        \AuditService::log($this->db, $admin, 'user_create', 'user', 'u-alt', 'erika.m', null, ['email' => 'erika@example.test']);
        \AuditService::log($this->db, $admin, 'user_delete', 'user', 'u-alt', 'erika.m', ['email' => 'erika@example.test']);

        $this->anonymisiere();

        $this->assertStringNotContainsString('erika', $this->protokoll());
    }

    public function testEigeneEintraegeEinesFrueherenGleichnamigenKontosEinerAnderenPersonBleiben(): void
    {
        // Eine andere Person hatte früher ein Konto "erika.m"; ihre eigenen Einträge haben nach dem Löschen keine Konto-ID
        $this->db->exec("INSERT INTO audit_log (user_id, username, action, entity_type, ip_address)
            VALUES (NULL, 'erika.m', 'logout', 'auth', '10.0.0.9')");

        $this->anonymisiere();

        $fremd = $this->db->query("SELECT username, ip_address FROM audit_log WHERE ip_address = '10.0.0.9'")->fetch();
        $this->assertSame(['erika.m', '10.0.0.9'], [$fremd['username'], $fremd['ip_address']]);
    }

    public function testKontoNamensSystemLaesstSystemeintraegeStehen(): void
    {
        $this->db->exec("UPDATE users SET username = 'system', email = NULL WHERE id = 'u-erika'");
        \AuditService::log($this->db, null, 'login_failed', 'auth', null, 'jemand');

        $this->anonymisiere();

        $this->assertSame('system', $this->db->query("SELECT username FROM audit_log WHERE action = 'login_failed'")->fetchColumn());
    }

    public function testFruehereKontenOhneAnlageEintragGeltenVonAnfangAn(): void
    {
        // Eigene Einträge des alten Kontos (Konto-ID nach dem Löschen leer); das Anlegen ist schon bereinigt
        $this->db->exec("INSERT INTO audit_log (user_id, username, action, entity_type, ip_address, timestamp)
            VALUES (NULL, 'erika.alt', 'logout', 'auth', '10.0.0.7', datetime('now', '-1 month'))");
        \AuditService::log($this->db, ['id' => 'admin-1', 'username' => 'admin'], 'user_delete', 'user', 'u-alt', 'erika.alt',
            ['username' => 'erika.alt', 'employee_id' => $this->maId]);

        $this->anonymisiere();

        $this->assertStringNotContainsString('erika.alt', $this->protokoll());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE ip_address = '10.0.0.7'")->fetchColumn());
    }
}
