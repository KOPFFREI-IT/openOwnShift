<?php
/**
 * Einstellung "Mitarbeiter sehen im Portal nur Schichten und Kollegen ihrer
 * Bereiche". Standard ist der ganze freigegebene Plan.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class PortalSichtbarkeitTest extends TestCase
{
    private const JAHR = 2026;
    private const KW = 20;

    private string $paula;
    private string $karl;

    protected function setUp(): void
    {
        parent::setUp();
        $kasse = $this->createBereich('Kasse')['id'];
        $lager = $this->createBereich('Lager')['id'];
        $this->paula = $this->mitarbeiterIn('Paula', $kasse);
        $this->karl = $this->mitarbeiterIn('Karl', $lager);
        foreach ([[$kasse, $this->paula], [$lager, $this->karl]] as [$bereich, $ma]) {
            $schicht = (string)$this->createSchicht($bereich, ['year' => self::JAHR, 'week' => self::KW, 'name' => 'Früh'])['id'];
            $this->createZuweisung(self::JAHR, self::KW, $ma, $schicht, '2026-05-11');
            $this->db->prepare("INSERT INTO week_releases (year, week, area_id) VALUES (?, ?, ?)")->execute([self::JAHR, self::KW, $bereich]);
        }
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status) VALUES (?, 'vacation', '2026-06-01', '2026-06-02', 'approved')")
            ->execute([$this->karl]);
        $this->alsBenutzer(['id' => 'u-paula', 'username' => 'paula', 'role' => 'employee', 'employee_id' => $this->paula]);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    private function mitarbeiterIn(string $name, string $bereich): string
    {
        $id = $this->createMitarbeiter($name)['id'];
        \EmployeeAreas::set($this->db, $id, [$bereich]);
        return $id;
    }

    /** Bereiche im Team-Dienstplan der Woche */
    private function bereicheImPlan(): array
    {
        $_GET = ['year' => (string)self::JAHR, 'week' => (string)self::KW];
        $controller = new class($this->db) extends \PortalController { use EingabeSetzen; };
        return array_column($this->antwort(fn() => $controller->getSchedule())->nutzdaten()['areas'], 'name');
    }

    /** Namen im Team-Urlaubskalender */
    private function namenImTeamkalender(): array
    {
        $_GET = ['year' => '2026'];
        $controller = new class($this->db) extends \LeaveController { use EingabeSetzen; };
        return array_column($this->antwort(fn() => $controller->teamCalendar([]))->nutzdaten(), 'employee_name');
    }

    public function testStandardZeigtDenGanzenPlan(): void
    {
        $this->assertSame(['Kasse', 'Lager'], $this->bereicheImPlan());
        $this->assertContains('Karl', $this->namenImTeamkalender());
    }

    public function testNurEigeneBereiche(): void
    {
        $this->setting('portal', 'plan_visibility', 'own_areas');

        $this->assertSame(['Kasse'], $this->bereicheImPlan());
        $this->assertNotContains('Karl', $this->namenImTeamkalender());
    }

    public function testTeamkalenderOhneJahrZeigtZwoelfMonateAbHeute(): void
    {
        $urlaub = $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status) VALUES (?, 'vacation', ?, ?, 'approved')");
        $urlaub->execute([$this->paula, date('Y-m-d', strtotime('-10 days')), date('Y-m-d', strtotime('-9 days'))]);
        $urlaub->execute([$this->paula, date('Y-m-d', strtotime('+11 months')), date('Y-m-d', strtotime('+11 months'))]);
        $urlaub->execute([$this->paula, date('Y-m-d', strtotime('+13 months')), date('Y-m-d', strtotime('+13 months'))]);
        $_GET = [];
        $controller = new class($this->db) extends \LeaveController { use EingabeSetzen; };

        $daten = $this->antwort(fn() => $controller->teamCalendar([]))->nutzdaten();

        // Nur der Urlaub in elf Monaten, auch wenn er im nächsten Jahr liegt
        $this->assertSame([date('Y-m-d', strtotime('+11 months'))], array_column($daten, 'start_date'));
    }

    public function testMonatsschichtenNurAusFreigegebenenWochen(): void
    {
        // Schicht in einer nicht freigegebenen Woche desselben Monats
        $kasse = (string)$this->db->query("SELECT id FROM areas WHERE name = 'Kasse'")->fetchColumn();
        $schicht = (string)$this->createSchicht($kasse, ['year' => self::JAHR, 'week' => 21, 'name' => 'Spät'])['id'];
        $this->createZuweisung(self::JAHR, 21, $this->paula, $schicht, '2026-05-18');
        $_GET = ['month' => '5', 'year' => '2026'];
        $controller = new class($this->db) extends \EmployeesController { use EingabeSetzen; };

        $schichten = $this->antwort(fn() => $controller->getMonthlyShifts(['id' => $this->paula]))->nutzdaten()['shifts'];

        $this->assertSame(['2026-05-11'], array_column($schichten, 'date'));
    }
}
