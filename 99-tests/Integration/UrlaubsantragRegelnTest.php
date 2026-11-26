<?php
/**
 * Regeln rund um Urlaubsanträge:
 * - Auto-Genehmigung nur ohne geplante Schichten und nur für Typen mit Kontingent
 * - Schicht-Konflikte berücksichtigen auch Lead-Zuweisungen (assignments.as_lead = 1)
 * - Vorschau (check) und Einreichen (validateUrlaubsantrag) bewerten
 *   Überschneidungen gleich, beide einschließlich offener Anträge
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;
use PDO;

class UrlaubsantragRegelnTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
    }

    private function callPrivate(object $obj, string $method, array $args = [])
    {
        $ref = new \ReflectionClass($obj);
        $m = $ref->getMethod($method);
        return $m->invokeArgs($obj, $args);
    }

    private function setUrlaubSetting(string $key, string $value): void
    {
        $this->setting('leave', $key, $value);
    }

    // ==========================================
    // Lead-Zuweisungen zählen als Schicht-Konflikt
    // ==========================================

    public function testCheckAvailabilityFindetLeadZuweisungen(): void
    {
        $ma = $this->createMitarbeiter('Lead Konflikt MA');
        $bereich = $this->createBereich();
        $schicht = $this->createSchicht($bereich['id'], ['year' => 2026, 'week' => 41, 'weekday' => 1]);

        // NUR als Lead zugewiesen (as_lead = 1)
        $stmt = $this->db->prepare("
            INSERT INTO assignments (as_lead, year, week, shift_id, date, employee_id)
            VALUES (1, 2026, 41, ?, '2026-10-05', ?)
        ");
        $stmt->execute([$schicht['id'], $ma['id']]);

        $service = new \ValidationService($this->db);
        $result = $service->checkAvailability($ma['id'], '2026-10-05', '2026-10-05');

        $schichtKonflikte = array_filter($result['conflicts'], fn($k) => $k['kind'] === 'shift');
        $this->assertCount(1, $schichtKonflikte,
            'Lead-Zuweisungen (assignments.as_lead = 1) müssen als Schicht-Konflikt erkannt werden');
    }

    // ==========================================
    // Auto-Genehmigung-Settings
    // ==========================================

    public function testAutoApproveVerweigertBeiGeplanterSchicht(): void
    {
        $ma = $this->createMitarbeiter('AutoApprove Schicht MA');
        $bereich = $this->createBereich();
        $schicht = $this->createSchicht($bereich['id'], ['year' => 2026, 'week' => 41, 'weekday' => 1]);
        createTestZuweisung($this->db, 2026, 41, $ma['id'], (string)$schicht['id'], '2026-10-05');

        $this->setUrlaubSetting('auto_approve', '1');
        $this->setUrlaubSetting('auto_approve_only_without_shift', '1');
        $this->setUrlaubSetting('auto_approve_only_with_allowance', '0');

        $controller = new \LeaveController($this->db);
        $settings = \Settings::all($this->db, 'leave');
        $data = ['type_id' => 'vacation', 'start_date' => '2026-10-05', 'end_date' => '2026-10-06'];

        $this->assertFalse(
            $this->callPrivate($controller, 'shouldAutoApprove', [$ma['id'], $data, $settings]),
            'Auto-Genehmigung darf bei geplanten Schichten im Zeitraum nicht greifen'
        );

        // Ohne Schicht im Zeitraum wird genehmigt
        $data2 = ['type_id' => 'vacation', 'start_date' => '2026-11-02', 'end_date' => '2026-11-03'];
        $this->assertTrue(
            $this->callPrivate($controller, 'shouldAutoApprove', [$ma['id'], $data2, $settings])
        );
    }

    public function testAutoApproveNurTypenMitKontingent(): void
    {
        $ma = $this->createMitarbeiter('AutoApprove Kontingent MA');

        $this->setUrlaubSetting('auto_approve', '1');
        $this->setUrlaubSetting('auto_approve_only_without_shift', '0');
        $this->setUrlaubSetting('auto_approve_only_with_allowance', '1');

        $controller = new \LeaveController($this->db);
        $settings = \Settings::all($this->db, 'leave');

        // 'vacation' hat Kontingent -> auto-genehmigen ok
        $this->assertTrue($this->callPrivate($controller, 'shouldAutoApprove', [
            $ma['id'],
            ['type_id' => 'vacation', 'start_date' => '2026-10-05', 'end_date' => '2026-10-06'],
            $settings
        ]));

        // 'sick' hat kein Kontingent -> Planer soll entscheiden
        $this->assertFalse($this->callPrivate($controller, 'shouldAutoApprove', [
            $ma['id'],
            ['type_id' => 'sick', 'start_date' => '2026-10-05', 'end_date' => '2026-10-06'],
            $settings
        ]));
    }

    public function testAutoApproveAusGeschaltetBleibtAus(): void
    {
        $ma = $this->createMitarbeiter('AutoApprove Aus MA');
        $this->setUrlaubSetting('auto_approve', '0');

        $controller = new \LeaveController($this->db);
        $settings = \Settings::all($this->db, 'leave');

        $this->assertFalse($this->callPrivate($controller, 'shouldAutoApprove', [
            $ma['id'],
            ['type_id' => 'vacation', 'start_date' => '2026-10-05', 'end_date' => '2026-10-06'],
            $settings
        ]));
    }

    // ==========================================
    // Vorschau und Einreichen bewerten gleich
    // ==========================================

    public function testUeberschneidungenBerechnenBeantragteMit(): void
    {
        $ma = $this->createMitarbeiter('Ueberschneidung MA');

        // Offener Antrag ('requested') im Zeitraum
        $stmt = $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days)
            VALUES (?, 'vacation', '2026-10-05', '2026-10-09', 'requested', 5)
        ");
        $stmt->execute([$ma['id']]);

        $controller = new \LeaveController($this->db);

        // Die gemeinsame Überschneidungs-Methode (von Vorschau UND Einreichen
        // genutzt) muss den offenen Antrag finden
        $ueberschneidungen = (new \ValidationService($this->db))->overlappingAbsences($ma['id'], '2026-10-07', '2026-10-12');
        $this->assertCount(1, $ueberschneidungen,
            'Offene Anträge (beantragt) müssen als Überschneidung zählen - in Vorschau UND Einreichen');

        // assessRequest lehnt entsprechend ab
        $result = $this->callPrivate($controller, 'assessRequest', [$ma['id'], [
            'type_id' => 'vacation',
            'start_date' => '2026-10-07',
            'end_date' => '2026-10-12',
        ]]);
        $this->assertStringContainsString('bereits eine Abwesenheit', (string)$result['error']);
    }
}
