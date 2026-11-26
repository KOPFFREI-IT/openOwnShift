<?php
/**
 * Integration Tests für Status-Filter bei Abwesenheiten
 *
 * Abgelehnte/stornierte Abwesenheiten bleiben in der Tabelle stehen
 * (LeaveRequestService setzt nur den Status um). Sie dürfen aber nirgends mehr
 * als "abwesend" wirken:
 * - Wochen-Abwesenheiten für die Planung (listByWeek -> SmartShifts/Sidebar)
 * - Wallboard "heute abwesend"
 * - Schichtzuweisungs-Validierung (ValidationService)
 *
 * 'requested' ist ein Sonderfall: wird in der Planung mitgeliefert (als
 * Hinweis), gilt aber nicht als wirksame Abwesenheit.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;
use PDO;

class AbwesenheitenStatusFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
    }

    // ==========================================
    // Helpers
    // ==========================================

    private function createMa(string $name = 'Status MA'): string
    {
        $id = 'ma-sf-' . uniqid();
        $stmt = $this->db->prepare("
            INSERT INTO employees (id, name, weekly_hours, work_days, active)
            VALUES (?, ?, 40, '1,2,3,4,5', 1)
        ");
        $stmt->execute([$id, $name]);
        return $id;
    }

    private function createAbwesenheit(string $maId, string $von, string $bis, string $status): int
    {
        $stmt = $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days)
            VALUES (?, 'vacation', ?, ?, ?, 1)
        ");
        $stmt->execute([$maId, $von, $bis, $status]);
        return (int)$this->db->lastInsertId();
    }

    private function callPrivate(object $obj, string $method, array $args = [])
    {
        $ref = new \ReflectionClass($obj);
        $m = $ref->getMethod($method);
        return $m->invokeArgs($obj, $args);
    }

    // ==========================================
    // AbsenceStatus-Helper
    // ==========================================

    public function testSqlFragmenteFiltern(): void
    {
        $maId = $this->createMa();
        foreach (['approved', 'cancel_requested', 'requested', 'rejected', 'cancelled'] as $status) {
            $this->createAbwesenheit($maId, '2026-08-03', '2026-08-04', $status);
        }

        $sql = "SELECT status FROM absences a WHERE a.employee_id = ? AND " . \AbsenceStatus::sqlEffective();
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$maId]);
        $statuses = $stmt->fetchAll(PDO::FETCH_COLUMN);
        sort($statuses);
        $this->assertEquals(['approved', 'cancel_requested'], $statuses);

        $sql = "SELECT status FROM absences a WHERE a.employee_id = ? AND " . \AbsenceStatus::sqlEffectiveOrOpen();
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$maId]);
        $statuses = $stmt->fetchAll(PDO::FETCH_COLUMN);
        sort($statuses);
        $this->assertEquals(['approved', 'cancel_requested', 'requested'], $statuses);
    }

    // ==========================================
    // Planung: Wochen-Abwesenheiten (listByWeek)
    // ==========================================

    public function testWochenAbwesenheitenOhneAbgelehnteUndStornierte(): void
    {
        $maId = $this->createMa();

        // KW 33/2026: Mo 2026-08-10 bis So 2026-08-16
        $this->createAbwesenheit($maId, '2026-08-10', '2026-08-11', 'approved');
        $this->createAbwesenheit($maId, '2026-08-12', '2026-08-12', 'cancel_requested');
        $this->createAbwesenheit($maId, '2026-08-13', '2026-08-13', 'requested');
        $this->createAbwesenheit($maId, '2026-08-14', '2026-08-14', 'rejected');
        $this->createAbwesenheit($maId, '2026-08-15', '2026-08-15', 'cancelled');

        $controller = new \AbsencesController($this->db, \Registry::get('auth'));
        $woche = $controller->absencesForWeek(2026, 33);

        $statuses = array_column($woche, 'status');
        sort($statuses);
        $this->assertEquals(['approved', 'cancel_requested', 'requested'], $statuses,
            'Abgelehnte/stornierte Abwesenheiten dürfen die Planung nicht erreichen');

        // Der Status muss mitgeliefert werden, damit das Frontend 'requested'
        // als Hinweis (nicht als Blockierung) behandeln kann
        foreach ($woche as $abw) {
            $this->assertArrayHasKey('status', $abw);
        }
    }

    // ==========================================
    // Wallboard: heute Abwesende
    // ==========================================

    public function testWallboardZeigtNurWirksameAbwesende(): void
    {
        $heute = date('Y-m-d');

        $maGenehmigt = $this->createMa('Wallboard Genehmigt');
        $maStorno = $this->createMa('Wallboard Storno');
        $maBeantragt = $this->createMa('Wallboard Beantragt');
        $maAbgelehnt = $this->createMa('Wallboard Abgelehnt');
        $maStorniert = $this->createMa('Wallboard Storniert');

        $this->createAbwesenheit($maGenehmigt, $heute, $heute, 'approved');
        $this->createAbwesenheit($maStorno, $heute, $heute, 'cancel_requested');
        $this->createAbwesenheit($maBeantragt, $heute, $heute, 'requested');
        $this->createAbwesenheit($maAbgelehnt, $heute, $heute, 'rejected');
        $this->createAbwesenheit($maStorniert, $heute, $heute, 'cancelled');

        $abwesende = (new \DisplayDataService($this->db))->getAbsentToday();

        $namen = array_column($abwesende, 'short_name');
        $this->assertContains('W. Genehmigt', $namen);
        $this->assertContains('W. Storno', $namen);
        $this->assertNotContains('W. Beantragt', $namen,
            'Noch nicht genehmigte Anträge sind keine Abwesenheit');
        $this->assertNotContains('W. Abgelehnt', $namen);
        $this->assertNotContains('W. Storniert', $namen);
    }

    // ==========================================
    // ValidationService: Schichtzuweisungs-Konflikte
    // ==========================================

    public function testValidationServiceKonflikteNurBeiWirksamenAbwesenheiten(): void
    {
        $service = new \ValidationService($this->db);

        // storno_beantragt zählt weiter als abwesend (Storno noch nicht genehmigt)
        $maStorno = $this->createMa();
        $this->createAbwesenheit($maStorno, '2026-09-07', '2026-09-08', 'cancel_requested');
        $konflikte = $service->overlappingAbsences($maStorno, '2026-09-07', '2026-09-08', effectiveOnly: true);
        $this->assertCount(1, $konflikte,
            'storno_beantragt muss weiterhin als Abwesenheits-Konflikt gelten');

        // abgelehnt/storniert blockieren nicht mehr
        $maAbgelehnt = $this->createMa();
        $this->createAbwesenheit($maAbgelehnt, '2026-09-07', '2026-09-08', 'rejected');
        $this->createAbwesenheit($maAbgelehnt, '2026-09-07', '2026-09-08', 'cancelled');
        $konflikte = $service->overlappingAbsences($maAbgelehnt, '2026-09-07', '2026-09-08', effectiveOnly: true);
        $this->assertCount(0, $konflikte,
            'Abgelehnte/stornierte Abwesenheiten dürfen keine Konflikte erzeugen');
    }

    // ==========================================
    // Berichte/Portal: Query-Muster mit Status-Filter
    // ==========================================

    public function testMonatsberichtQueryIgnoriertUnwirksame(): void
    {
        $maId = $this->createMa();
        $this->createAbwesenheit($maId, '2026-08-03', '2026-08-05', 'approved');
        $this->createAbwesenheit($maId, '2026-08-10', '2026-08-12', 'rejected');
        $this->createAbwesenheit($maId, '2026-08-17', '2026-08-19', 'requested');

        // Entspricht der Query in ReportsController::monatsbericht bzw.
        // PortalController::getMonthlyStats (Status-Spalte ohne Alias)
        $statusFilter = \AbsenceStatus::sqlEffective('status');
        $stmt = $this->db->prepare("
            SELECT * FROM absences
            WHERE employee_id = ?
            AND (start_date <= ? AND end_date >= ?)
            AND {$statusFilter}
        ");
        $stmt->execute([$maId, '2026-08-31', '2026-08-01']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(1, $rows,
            'Nur die genehmigte Abwesenheit darf im Monatsbericht landen');
        $this->assertEquals('approved', $rows[0]['status']);
    }
}
