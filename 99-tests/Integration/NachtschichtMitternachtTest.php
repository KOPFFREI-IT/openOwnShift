<?php
/**
 * Nachtschichten über Mitternacht und Spezialschicht-Tracking, das nicht
 * rückwärts springen darf.
 *
 * - Pausen über Mitternacht (23:45-00:15) zählen 30 Min., nicht -1410 oder 0
 *   (break_minutes(), ReportService::getBreakHoursMap)
 * - istNachtschicht erkennt auch Schichten komplett nach Mitternacht (00:00-06:00)
 * - Wochenend- und Nachtdienste der Pools kommen aus dem Dienstplan
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;
use PDO;

class NachtschichtMitternachtTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
    }

    // ==========================================
    // Pausen über Mitternacht
    // ==========================================

    public function testPausenMinutenNormal(): void
    {
        $minuten = \break_minutes([['start_time' => '12:00', 'end_time' => '12:30']]);
        $this->assertEquals(30, $minuten);
    }

    public function testPausenMinutenUeberMitternacht(): void
    {
        // Pause 23:45-00:15 in einer Nachtschicht = 30 Minuten
        $minuten = \break_minutes([['start_time' => '23:45', 'end_time' => '00:15']]);
        $this->assertEquals(30, $minuten);
    }

    public function testGetPausenStundenMapUeberMitternacht(): void
    {
        // Schicht + Pause über Mitternacht anlegen
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('test-bereich', 'Test')");
        $this->db->exec("INSERT INTO shifts (year, week, weekday, name, start_time, end_time, hours, required_staff, area_id)
                         VALUES (2026, 30, 1, 'Nacht', '22:00', '06:00', 8, 1, 'test-bereich')");
        $schichtId = (int)$this->db->lastInsertId();
        $stmt = $this->db->prepare("INSERT INTO shift_breaks (shift_id, start_time, end_time) VALUES (?, '23:45', '00:15')");
        $stmt->execute([$schichtId]);

        $service = new \ReportService($this->db);
        $map = $service->getBreakHoursMap([$schichtId]);

        $this->assertArrayHasKey($schichtId, $map);
        $this->assertEqualsWithDelta(0.5, $map[$schichtId], 0.001);
    }

    // ==========================================
    // istNachtschicht
    // ==========================================

    private function insertSpezialConfig(): void
    {
        foreach (['special_shifts_enabled' => '1', 'weekend_saturday' => '1', 'weekend_sunday' => '1', 'night_starts_after' => '20:00', 'night_ends_before' => '06:00'] as $schluessel => $wert) {
            $this->setting('shifts', $schluessel, $wert);
        }
    }

    public function testIstNachtschichtKlassischeFaelle(): void
    {
        $this->insertSpezialConfig();
        $service = new \SpecialShiftService($this->db);

        $this->assertTrue($service->isNightShift('22:00', '06:00'), '22-06 über Mitternacht');
        $this->assertTrue($service->isNightShift('20:30', '23:30'), 'startet nach 20:00');
        $this->assertFalse($service->isNightShift('08:00', '16:00'), 'Tagschicht');
    }

    public function testIstNachtschichtStartNachMitternacht(): void
    {
        $this->insertSpezialConfig();
        $service = new \SpecialShiftService($this->db);

        // Komplett im Frühbereich: 00:00-06:00 ist eine Nachtschicht
        $this->assertTrue($service->isNightShift('00:00', '06:00'));
        $this->assertTrue($service->isNightShift('01:00', '05:00'));
    }

    public function testAusgeschalteteErkennungMarkiertNichts(): void
    {
        $this->insertSpezialConfig();
        $this->setting('shifts', 'special_shifts_enabled', '0');
        $service = new \SpecialShiftService($this->db);

        $this->assertFalse($service->isNightShift('22:00', '06:00'));
        $this->assertFalse($service->isWeekendShift('2026-10-11', '08:00'), 'Sonntag');
    }

    // ==========================================
    // Pool-Einsätze kommen aus dem Dienstplan
    // ==========================================

    public function testEinsaetzeAusDemDienstplan(): void
    {
        $bereich = $this->createBereich('Nachtbereich')['id'];
        $ma = $this->createMitarbeiter('Nina')['id'];
        $nacht = (string)$this->createSchicht($bereich, ['year' => 2026, 'week' => 28, 'weekday' => 6, 'start_time' => '22:00', 'end_time' => '06:00'])['id'];
        $frueh = (string)$this->createSchicht($bereich, ['year' => 2026, 'week' => 28, 'weekday' => 3, 'start_time' => '06:00', 'end_time' => '14:00'])['id'];
        $this->createZuweisung(2026, 28, $ma, $nacht, '2026-07-11');
        $this->createZuweisung(2026, 28, $ma, $frueh, '2026-07-08');
        $service = new \SpecialShiftService($this->db);

        $this->assertSame(['2026-07-11'], $service->assignmentDates($bereich, [$ma], 'nacht')[$ma]);
        $this->assertSame(['2026-07-11'], $service->assignmentDates($bereich, [$ma], 'we')[$ma], 'Samstag 22 Uhr ist auch Wochenende');

        // Entfernte Zuweisung zählt nicht mehr
        $this->db->prepare("DELETE FROM assignments WHERE as_lead = 0 AND shift_id = ?")->execute([$nacht]);
        $this->assertSame([], $service->assignmentDates($bereich, [$ma], 'nacht')[$ma]);
    }
}
