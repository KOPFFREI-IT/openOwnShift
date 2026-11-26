<?php
/**
 * Einstellungen eines Abwesenheitstyps wirken: halbe Tage, Vertretung,
 * höchstens gleichzeitig Abwesende, eigenes Jahreskontingent.
 */

declare(strict_types=1);

namespace Tests\Integration;

use LeaveAllowanceService;
use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class AbwesenheitstypEinstellungenTest extends TestCase
{
    private string $montag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->montag = date('Y-m-d', strtotime('monday next week +8 weeks'));
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b-kasse', 'Kasse')");
        $ma = $this->db->prepare("INSERT INTO employees (id, name, weekly_hours, work_days) VALUES (?, ?, 40, '1,2,3,4,5')");
        foreach (['ma-anna' => 'Anna', 'ma-ben' => 'Ben', 'ma-carla' => 'Carla'] as $id => $name) {
            $ma->execute([$id, $name]);
            $this->db->prepare("INSERT INTO employee_areas (employee_id, area_id) VALUES (?, 'b-kasse')")->execute([$id]);
        }
        $this->db->exec("INSERT INTO absence_types (id, name, color, requestable_by_employee, has_allowance, annual_allowance, half_days_allowed, requires_substitute, max_concurrent_per_area)
                         VALUES ('bildung', 'Bildungsurlaub', '#123456', 1, 1, 5, 1, 1, 1)");
    }

    private function beantrage(string $maId, array $daten): ControllerAntwort
    {
        $this->alsBenutzer(['id' => "u-$maId", 'username' => $maId, 'role' => 'employee', 'employee_id' => $maId]);
        $c = new class($this->db) extends \LeaveController { use EingabeSetzen; };
        $c->setInput($daten + ['type_id' => 'bildung', 'start_date' => $this->montag, 'end_date' => $this->montag, 'note' => 'Kurs']);
        return $this->antwort(fn() => $c->request([]));
    }

    public function testVertretungIstPflichtUndMussDaSein(): void
    {
        $this->assertStringContainsString('Vertretung', (string)$this->beantrage('ma-anna', [])->fehler());

        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status) VALUES ('ma-ben', 'sick', ?, ?, 'approved')")
            ->execute([$this->montag, $this->montag]);
        // Die Meldung verrät die Abwesenheit (hier: krank) nicht
        $fehler = (string)$this->beantrage('ma-anna', ['substitute_id' => 'ma-ben'])->fehler();
        $this->assertStringContainsString('Vertretung ist in diesem Zeitraum nicht verfügbar', $fehler);
        $this->assertStringNotContainsString('Ben', $fehler);
        $this->assertStringNotContainsString('abwesend', $fehler);

        $this->assertSame(200, $this->beantrage('ma-anna', ['substitute_id' => 'ma-carla'])->status);
    }

    public function testVertretungNurAusEigenenBereichen(): void
    {
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b-lager', 'Lager')");
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours) VALUES ('ma-lars', 'Lars', 40)");
        $this->db->exec("INSERT INTO employee_areas (employee_id, area_id) VALUES ('ma-lars', 'b-lager')");

        $antwort = $this->beantrage('ma-anna', ['substitute_id' => 'ma-lars']);

        $this->assertSame(400, $antwort->status);
        $this->assertStringContainsString('Vertretung ist in diesem Zeitraum nicht verfügbar', (string)$antwort->fehler());
    }

    public function testHalberTagZaehltHalb(): void
    {
        $antwort = $this->beantrage('ma-anna', ['substitute_id' => 'ma-carla', 'half_day_start' => 1]);
        $this->assertSame(200, $antwort->status);
        $this->assertEquals(0.5, $this->db->query("SELECT days FROM absences WHERE employee_id = 'ma-anna'")->fetchColumn());
    }

    public function testHoechstensEinerJeBereichGleichzeitig(): void
    {
        $this->assertSame(200, $this->beantrage('ma-anna', ['substitute_id' => 'ma-carla'])->status);
        $zweiter = $this->beantrage('ma-ben', ['substitute_id' => 'ma-carla']);
        $this->assertSame(400, $zweiter->status);
        $this->assertStringContainsString('Bereich Kasse', (string)$zweiter->fehler());
    }

    public function testEigenesJahreskontingentStattUrlaubsanspruch(): void
    {
        (new LeaveAllowanceService($this->db))->ensureAllowance('ma-anna', 'bildung', 2027);
        $this->assertEquals(5, $this->db->query("SELECT entitlement FROM leave_allowances WHERE absence_type_id = 'bildung'")->fetchColumn());
    }
}
