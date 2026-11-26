<?php
/**
 * Monatsbericht: Ist und Soll je Mitarbeiter über den ganzen Monat, auch mit
 * Bereichsfilter; Gesamtwerte über die angezeigten Mitarbeiter (aktive und
 * inaktive mit Einsätzen oder Abwesenheiten im Monat);
 * ein Feiertag in einer Abwesenheit zählt als abwesend, auch wenn Feiertage
 * das Soll nicht reduzieren.
 *
 * März 2026: 22 Arbeitstage (Mo–Fr), Soll bei 40 h/Woche ohne Abwesenheit 22 × 8 = 176 h.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class MonatsberichtTest extends TestCase
{
    private string $kasse;
    private string $lager;
    private string $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->alsBenutzer($this->createAdmin());
        $this->kasse = $this->createBereich('Kasse')['id'];
        $this->lager = $this->createBereich('Lager')['id'];
        $this->anna = $this->mitarbeiter('Anna', [$this->kasse]);
        // KW 11/2026: Montag 9.3.; Anna 8 h Kasse und 8 h Lager
        $this->einsatz($this->anna, $this->kasse, 1, '2026-03-09');
        $this->einsatz($this->anna, $this->lager, 2, '2026-03-10');
    }

    private function mitarbeiter(string $name, array $bereiche, int $active = 1): string
    {
        $id = $this->createMitarbeiter($name)['id'];
        $this->db->prepare("UPDATE employees SET active = ? WHERE id = ?")->execute([$active, $id]);
        \EmployeeAreas::set($this->db, $id, $bereiche);
        return $id;
    }

    private function einsatz(string $ma, string $bereich, int $wochentag, string $datum): void
    {
        $schicht = $this->createSchicht($bereich, ['year' => 2026, 'week' => 11, 'weekday' => $wochentag, 'hours' => 8.0, 'required_staff' => 1]);
        $this->createZuweisung(2026, 11, $ma, (string)$schicht['id'], $datum);
    }

    private function bericht(array $get): array
    {
        $_GET = $get;
        try {
            $controller = new class($this->db) extends \ReportsController { use EingabeSetzen; };
            return $this->antwort(fn() => $controller->getMonthReport())->nutzdaten();
        } finally {
            $_GET = [];
        }
    }

    private function zeile(array $bericht, string $id): array
    {
        return array_values(array_filter($bericht['employees'], fn($m) => $m['id'] === $id))[0];
    }

    public function testMitBereichsfilterIstUndSollUeberDenGanzenMonat(): void
    {
        $bericht = $this->bericht(['month' => '3', 'year' => '2026', 'area_ids' => $this->kasse]);

        $anna = $this->zeile($bericht, $this->anna);
        $this->assertEqualsWithDelta(16.0, $anna['actual_hours'], 0.001);
        $this->assertEqualsWithDelta(176.0, $anna['target_hours'], 0.01);
        $this->assertEqualsWithDelta(9.1, $anna['utilization_percent'], 0.05);
        // Der Bereich selbst zählt nur seine Einsätze
        $this->assertEquals([['Kasse', 8.0]], array_map(fn($b) => [$b['name'], $b['actual_hours']], $bericht['areas']));
    }

    public function testBereichsfilterZeigtMitarbeiterDerBereicheUndDortEingesetzte(): void
    {
        $this->mitarbeiter('Lena', [$this->lager]);

        $kasse = $this->bericht(['month' => '3', 'year' => '2026', 'area_ids' => $this->kasse]);
        $lager = $this->bericht(['month' => '3', 'year' => '2026', 'area_ids' => $this->lager]);

        $this->assertSame(['Anna'], array_column($kasse['employees'], 'name'));
        $this->assertEqualsCanonicalizing(['Anna', 'Lena'], array_column($lager['employees'], 'name'));
    }

    public function testTotalsIncludeInactiveEmployeeWithAssignmentsInMonth(): void
    {
        $ben = $this->mitarbeiter('Ben', [$this->kasse], 0);
        $this->einsatz($ben, $this->kasse, 3, '2026-03-11');
        $this->mitarbeiter('Carla', [$this->kasse], 0);

        $bericht = $this->bericht(['month' => '3', 'year' => '2026']);

        // Ben was assigned in March: he counts like an active employee; Carla without assignments does not
        $this->assertEqualsCanonicalizing(['Anna', 'Ben'], array_column($bericht['employees'], 'name'));
        $this->assertEqualsWithDelta(24.0, $bericht['total_actual_hours'], 0.001);
        $this->assertEqualsWithDelta(352.0, $bericht['total_target_hours'], 0.01);
        // Die Besetzung der Schichten zählt auch Bens Einsatz
        $this->assertSame(3, $bericht['filled_positions']);
    }

    /** Vertragsstunden und Abzüge rechnen auf denselben Tagen: ein ganzer Monat Urlaub ergibt kein Soll */
    public function testGanzerMonatUrlaubErgibtKeinSoll(): void
    {
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status) VALUES (?, 'vacation', '2026-08-01', '2026-08-31', 'approved')")
            ->execute([$this->anna]);
        $ma = $this->db->query("SELECT * FROM employees WHERE id = '{$this->anna}'")->fetch(\PDO::FETCH_ASSOC);
        $abwesenheiten = $this->db->query("SELECT * FROM absences")->fetchAll(\PDO::FETCH_ASSOC);
        $service = new \ReportService($this->db);

        $this->assertEqualsWithDelta(0.0, $service->targetInPeriod($ma, '2026-08-01', '2026-08-31', $abwesenheiten)['target'], 0.001);
        // Nur am Montag, 3. August anwesend: ein Arbeitstag
        $abwesenheiten[0]['start_date'] = '2026-08-04';
        $this->assertEqualsWithDelta(8.0, $service->targetInPeriod($ma, '2026-08-01', '2026-08-31', $abwesenheiten)['target'], 0.001);
    }

    public function testVolleWocheErgibtDieWochenstunden(): void
    {
        $ma = $this->db->query("SELECT * FROM employees WHERE id = '{$this->anna}'")->fetch(\PDO::FETCH_ASSOC);

        $soll = (new \ReportService($this->db))->targetInPeriod($ma, '2026-03-02', '2026-03-08', []);

        $this->assertEqualsWithDelta(40.0, $soll['contract_hours'], 0.001);
        $this->assertSame(5, $soll['working_day_count']);
    }

    /**
     * Urlaub Mo 21.12. bis Do 31.12.2026 mit Weihnachten (Fr 25.12.) bei Mo–Fr,
     * 40 h: neun Arbeitstage, ohne Abwesenheit wären es 23 × 8 = 184 h.
     * Abwesend 9 × 8 h = 72 h, Soll 112 h, mit und ohne "Soll reduzieren".
     */
    public function testFeiertagInDerAbwesenheitZaehltAlsAbwesend(): void
    {
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-12-25', 'Weihnachten', 1), ('2026-12-26', 'Zweiter Feiertag', 1)");
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status) VALUES (?, 'vacation', '2026-12-21', '2026-12-31', 'approved')")
            ->execute([$this->anna]);
        $ma = $this->db->query("SELECT * FROM employees WHERE id = '{$this->anna}'")->fetch(\PDO::FETCH_ASSOC);
        $abwesenheiten = $this->db->query("SELECT * FROM absences")->fetchAll(\PDO::FETCH_ASSOC);

        foreach (['0' => [72.0, 0.0], '1' => [64.0, 8.0]] as $reduzieren => [$abwesend, $feiertage]) {
            $this->setting('shifts', 'holidays_reduce_target', (string)$reduzieren);
            $soll = (new \ReportService($this->db))->targetInPeriod($ma, '2026-12-01', '2026-12-31', $abwesenheiten);
            $this->assertEqualsWithDelta($abwesend, $soll['absence_hours'], 0.001, "reduzieren=$reduzieren");
            $this->assertEqualsWithDelta($feiertage, $soll['holiday_hours'], 0.001, "reduzieren=$reduzieren");
            $this->assertEqualsWithDelta(112.0, $soll['target'], 0.01, "reduzieren=$reduzieren");
        }
    }

    public function testHalberLetzterTagAufEinemFeiertagZaehltHalb(): void
    {
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-12-25', 'Weihnachten', 1)");
        $abw = ['employee_id' => $this->anna, 'start_date' => '2026-12-21', 'end_date' => '2026-12-25', 'half_day_end' => 1];
        $ma = $this->db->query("SELECT * FROM employees WHERE id = '{$this->anna}'")->fetch(\PDO::FETCH_ASSOC);

        $soll = (new \ReportService($this->db))->targetInPeriod($ma, '2026-12-01', '2026-12-31', [$abw]);

        // Mo–Do ganz, Freitag halb: 4,5 Tage × 8 h
        $this->assertEqualsWithDelta(36.0, $soll['absence_hours'], 0.001);
    }

    public function testUngueltigesJahrGibt400(): void
    {
        $this->assertSame(400, (function () {
            $_GET = ['month' => '3', 'year' => '20260'];
            try {
                $controller = new class($this->db) extends \ReportsController { use EingabeSetzen; };
                return $this->antwort(fn() => $controller->getMonthReport())->status;
            } finally {
                $_GET = [];
            }
        })());
    }
}
