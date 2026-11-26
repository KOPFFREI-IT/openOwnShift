<?php
/**
 * Integration Tests für Stunden-Basics
 *
 * - D1: Über-Mitternacht-Schichten werden serverseitig korrekt berechnet
 *       (22:00-06:00 = +8 h, nicht -16 h) - der Client-Wert zählt nicht mehr
 * - D3: Urlaubssperren blockieren Anträge (Art 'block'), Warnungen nicht;
 *       bereichsbezogene Sperren treffen nur MA des Bereichs
 * - D4: Stunden pro Arbeitstag berücksichtigen die echten (harten)
 *       Arbeitstage statt pauschal Wochenstunden / 5
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;
use PDO;

class StundenBasicsTest extends TestCase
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

    private function createMa(array $overrides = []): string
    {
        $defaults = [
            'id' => 'ma-sb-' . uniqid(),
            'weekly_hours' => 40,
            'area_ids' => [],
            'work_days' => '1,2,3,4,5',
            'work_days_strict' => 1,
        ];
        $data = array_merge($defaults, $overrides);
        $stmt = $this->db->prepare("
            INSERT INTO employees (id, name, weekly_hours, work_days, work_days_strict, active)
            VALUES (?, 'Stunden MA', ?, ?, ?, 1)
        ");
        $stmt->execute([
            $data['id'], $data['weekly_hours'],
            $data['work_days'], $data['work_days_strict']
        ]);
        \EmployeeAreas::set($this->db, $data['id'], $data['area_ids']);
        return $data['id'];
    }

    // ==========================================
    // D1: Über-Mitternacht-Stunden (serverseitig)
    // ==========================================

    public function testSchichtStundenNormaleSchicht(): void
    {
        $this->assertEquals(8.0, shift_hours('08:00', '16:00'));
        $this->assertEquals(8.5, shift_hours('08:00', '16:30'));
        $this->assertEquals(8.0, shift_hours('8:00', '16'));
    }

    public function testSchichtStundenUeberMitternacht(): void
    {
        // 22:00-06:00 rechnete das alte Frontend als -16 h
        $this->assertEquals(8.0, shift_hours('22:00', '06:00'));
        $this->assertEquals(9.75, shift_hours('21:15', '07:00'));
    }

    public function testNachtschichtInDerUmstellungsnachtZaehltEchteDauer(): void
    {
        // 2026: Sommerzeit ab So 29.03., Winterzeit ab So 25.10.
        $this->assertEquals(7.0, shift_hours('22:00', '06:00', '2026-03-28'));
        $this->assertEquals(9.0, shift_hours('22:00', '06:00', '2026-10-24'));
        $this->assertEquals(8.0, shift_hours('22:00', '06:00', '2026-10-25'));
        $this->assertEquals(8.0, shift_hours('08:00', '16:00', '2026-03-29'));
    }

    public function testGespeicherteStundenFolgenDemTagDerSchicht(): void
    {
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $bereich = $this->createBereich('Nacht')['id'];
        $c = new class($this->db) extends \ShiftsController { use \Tests\Support\EingabeSetzen; };
        // KW 13/2026, Samstag 28.03.: Nacht der Umstellung auf Sommerzeit
        $c->setInput(['year' => 2026, 'week' => 13, 'weekday' => 6, 'area_id' => $bereich, 'name' => 'Nacht',
            'start_time' => '22:00', 'end_time' => '06:00', 'required_staff' => 1]);
        $antwort = $this->antwort(fn() => $c->create());
        $this->assertSame(200, $antwort->status);
        $id = $this->db->query("SELECT id FROM shifts WHERE week = 13")->fetchColumn();
        $this->assertEquals(7.0, (float)$this->db->query("SELECT hours FROM shifts WHERE id = $id")->fetchColumn());

        // Kopie in die Woche der Umstellung auf Winterzeit (Samstag 24.10.)
        $quelle = $this->db->query("SELECT * FROM shifts WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
        $gruppen = [];
        $kopie = (new \ShiftService($this->db, null))->copy($quelle, 2026, 43, 6, $gruppen);
        $this->assertEquals(9.0, (float)$this->db->query("SELECT hours FROM shifts WHERE id = $kopie")->fetchColumn());
    }

    // ==========================================
    // D3: Urlaubssperren
    // ==========================================

    private function createBlackout(string $von, string $bis, string $typ = 'block', $areaId = null): int
    {
        $stmt = $this->db->prepare("
            INSERT INTO leave_blackouts (start_date, end_date, label, kind, area_id)
            VALUES (?, ?, 'Test-Sperre', ?, ?)
        ");
        $stmt->execute([$von, $bis, $typ, $areaId]);
        return (int)$this->db->lastInsertId();
    }

    public function testSperrenUeberlappungKorrekt(): void
    {
        $maId = $this->createMa();
        $controller = new \LeaveController($this->db);

        // Sperre umschließt den Antrag komplett - der alte BETWEEN-Filter
        // fand diesen Fall nur über das Start-Datum, nicht bei Teilüberlappung am Ende
        $this->createBlackout('2026-12-20', '2026-12-31');

        // Antrag endet in der Sperre (beginnt davor)
        $sperren = $this->callPrivate($controller, 'checkBlackouts', ['2026-12-15', '2026-12-22', $maId]);
        $this->assertCount(1, $sperren, 'Teilüberlappung am Sperren-Anfang muss erkannt werden');

        // Antrag komplett außerhalb
        $sperren = $this->callPrivate($controller, 'checkBlackouts', ['2026-11-01', '2026-11-05', $maId]);
        $this->assertCount(0, $sperren);
    }

    public function testBereichsSperreTrifftNurBereichsMitarbeiter(): void
    {
        $bereich = $this->createBereich();
        $anderer = $this->createBereich('Anderer Bereich');
        $maImBereich = $this->createMa(['area_ids' => [$bereich['id']]]);
        $maAnderer = $this->createMa(['area_ids' => [$anderer['id']]]);

        $this->createBlackout('2026-10-01', '2026-10-10', 'block', $bereich['id']);
        $controller = new \LeaveController($this->db);

        $sperren = $this->callPrivate($controller, 'checkBlackouts', ['2026-10-05', '2026-10-06', $maImBereich]);
        $this->assertCount(1, $sperren, 'Bereichs-Sperre muss MA des Bereichs treffen');

        $sperren = $this->callPrivate($controller, 'checkBlackouts', ['2026-10-05', '2026-10-06', $maAnderer]);
        $this->assertCount(0, $sperren, 'Bereichs-Sperre darf andere Bereiche nicht treffen');
    }

    public function testValidateUrlaubsantragBlockiertBeiSperre(): void
    {
        $maId = $this->createMa();
        $this->ohneFeiertage();
        // Montag bis Mittwoch, weit genug in der Zukunft für die Vorlaufzeit (Standard: 7 Tage);
        // ein fester Wochentag, damit der Antrag nie nur auf ein Wochenende fällt
        $montag = strtotime('monday', strtotime('+60 days'));
        $this->createBlackout(date('Y-m-d', strtotime('-3 days', $montag)), date('Y-m-d', strtotime('+7 days', $montag)), 'block');

        $controller = new \LeaveController($this->db);
        $result = $this->callPrivate($controller, 'assessRequest', [$maId, [
            'type_id' => 'vacation',
            'start_date' => date('Y-m-d', $montag),
            'end_date' => date('Y-m-d', strtotime('+2 days', $montag)),
        ]]);

        $this->assertNotNull($result['error'], 'Antrag in harter Urlaubssperre muss abgelehnt werden');
        $this->assertStringContainsString('Urlaubssperre', $result['error']);
    }

    public function testValidateUrlaubsantragErlaubtBeiWarnung(): void
    {
        $maId = $this->createMa();
        $this->ohneFeiertage();
        // Montag bis Mittwoch, weit genug in der Zukunft für die Vorlaufzeit (Standard: 7 Tage);
        // ein fester Wochentag, damit der Antrag nie nur auf ein Wochenende fällt
        $montag = strtotime('monday', strtotime('+60 days'));
        $this->createBlackout(date('Y-m-d', strtotime('-3 days', $montag)), date('Y-m-d', strtotime('+7 days', $montag)), 'warning');

        $controller = new \LeaveController($this->db);
        $result = $this->callPrivate($controller, 'assessRequest', [$maId, [
            'type_id' => 'vacation',
            'start_date' => date('Y-m-d', $montag),
            'end_date' => date('Y-m-d', strtotime('+2 days', $montag)),
        ]]);

        $this->assertNull($result['error'], 'Warnungs-Sperre darf den Antrag nicht blockieren');
    }

    // ==========================================
    // D4: Stunden pro Arbeitstag
    // ==========================================

    public function testStundenProTagMitVollzeit(): void
    {
        $service = new \ReportService($this->db);
        $this->assertEquals(8.0, $service->getHoursPerDay([
            'weekly_hours' => 40,
            'work_days' => '1,2,3,4,5',
            'work_days_strict' => 1,
        ]));
    }

    public function testStundenProTagMitVierTageWoche(): void
    {
        $service = new \ReportService($this->db);
        // 32 h an 4 harten Tagen = 8 h/Tag, nicht 32/5 = 6,4 h
        $this->assertEquals(8.0, $service->getHoursPerDay([
            'weekly_hours' => 32,
            'work_days' => '1,2,3,4',
            'work_days_strict' => 1,
        ]));
    }

    public function testStundenProTagOhneHarteEinschraenkung(): void
    {
        $service = new \ReportService($this->db);
        // Weiche Arbeitstage (hart=0) -> 5-Tage-Woche als Standard
        $this->assertEquals(6.4, $service->getHoursPerDay([
            'weekly_hours' => 32,
            'work_days' => '1,2,3,4',
            'work_days_strict' => 0,
        ]));
        // Alle 7 Tage hart = keine echte Einschränkung -> ebenfalls /5
        $this->assertEquals(8.0, $service->getHoursPerDay([
            'weekly_hours' => 40,
            'work_days' => '1,2,3,4,5,6,7',
            'work_days_strict' => 1,
        ]));
    }

    public function testStundenProTagNutztDezimalstunden(): void
    {
        $service = new \ReportService($this->db);
        // 27,75 h Teilzeit an 3 Tagen = 9,25 h/Tag
        $this->assertEquals(9.25, $service->getHoursPerDay([
            'weekly_hours' => 27.75,
            'work_days' => '1,3,5',
            'work_days_strict' => 1,
        ]));
    }

    /** Without weekly hours an employee has no hours per day, so absences cost no hours */
    public function testHoursPerDayWithoutWeeklyHoursIsZero(): void
    {
        $this->ohneFeiertage();
        $service = new \ReportService($this->db);
        $employee = ['id' => 'none', 'weekly_hours' => 0, 'work_days' => null, 'work_days_strict' => 0];
        $this->assertEquals(0.0, $service->getHoursPerDay($employee));

        $absence = ['employee_id' => 'none', 'start_date' => '2026-03-02', 'end_date' => '2026-03-06', 'half_day_start' => 0, 'half_day_end' => 0];
        $target = $service->targetInPeriod($employee, '2026-03-01', '2026-03-31', [$absence]);
        $this->assertEquals(0.0, $target['absence_hours']);
        $this->assertEquals(0.0, $target['target']);
    }
}
