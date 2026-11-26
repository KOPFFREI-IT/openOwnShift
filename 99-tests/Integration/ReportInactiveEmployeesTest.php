<?php
/**
 * Inactive (or anonymized) employees appear in the monthly report of every
 * month in which they have assignments or absences, calculated like active
 * ones and marked with active = false. The employee totals then match the
 * area rows. Inactive employees without assignments or absences in the month
 * stay out of the report.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class ReportInactiveEmployeesTest extends TestCase
{
    private function monthReport(int $month, int $year, ?string $areaIds = null): array
    {
        $_GET = ['month' => (string)$month, 'year' => (string)$year];
        if ($areaIds !== null) {
            $_GET['area_ids'] = $areaIds;
        }
        $controller = new class($this->db) extends \ReportsController { use EingabeSetzen; };
        return $this->antwort(fn() => $controller->getMonthReport())->nutzdaten();
    }

    private function row(array $report, string $employeeId): ?array
    {
        foreach ($report['employees'] as $row) {
            if ($row['id'] === $employeeId) {
                return $row;
            }
        }
        return null;
    }

    public function testInactiveEmployeeWithAssignmentAppearsMarked(): void
    {
        $this->ohneFeiertage();
        $this->alsBenutzer($this->createAdmin());
        $employee = $this->createMitarbeiter('Anna');
        $area = $this->createBereich('Kasse');
        // Week 11/2026: Monday 9 March
        $shift = $this->createSchicht($area['id'], ['week' => 11, 'hours' => 8.0]);
        $this->createZuweisung(2026, 11, $employee['id'], (string)$shift['id'], '2026-03-09');
        $activeTarget = $this->row($this->monthReport(3, 2026), $employee['id'])['target_hours'];
        $this->db->prepare("UPDATE employees SET active = 0 WHERE id = ?")->execute([$employee['id']]);

        $report = $this->monthReport(3, 2026);

        $row = $this->row($report, $employee['id']);
        $this->assertNotNull($row);
        $this->assertFalse($row['active']);
        $this->assertEquals(8.0, $row['actual_hours']);
        // Calculated like an active employee
        $this->assertEquals($activeTarget, $row['target_hours']);
        $this->assertEquals(8.0, $report['total_actual_hours']);
        $this->assertEquals($report['areas'][0]['actual_hours'], $report['total_actual_hours']);
    }

    public function testInactiveEmployeeAppearsWithAreaFilter(): void
    {
        $this->ohneFeiertage();
        $this->alsBenutzer($this->createAdmin());
        $employee = $this->createMitarbeiter('Anna');
        $area = $this->createBereich('Kasse');
        $shift = $this->createSchicht($area['id'], ['week' => 11, 'hours' => 8.0]);
        $this->createZuweisung(2026, 11, $employee['id'], (string)$shift['id'], '2026-03-09');
        $this->db->prepare("UPDATE employees SET active = 0 WHERE id = ?")->execute([$employee['id']]);

        $report = $this->monthReport(3, 2026, (string)$area['id']);

        $this->assertNotNull($this->row($report, $employee['id']));
        $this->assertEquals(8.0, $report['total_actual_hours']);
    }

    public function testInactiveEmployeeWithoutActivityInMonthStaysOut(): void
    {
        $this->ohneFeiertage();
        $this->alsBenutzer($this->createAdmin());
        $employee = $this->createMitarbeiter('Anna');
        $area = $this->createBereich('Kasse');
        $shift = $this->createSchicht($area['id'], ['week' => 11, 'hours' => 8.0]);
        $this->createZuweisung(2026, 11, $employee['id'], (string)$shift['id'], '2026-03-09');
        $this->db->prepare("UPDATE employees SET active = 0 WHERE id = ?")->execute([$employee['id']]);

        $report = $this->monthReport(4, 2026);

        $this->assertNull($this->row($report, $employee['id']));
        $this->assertEquals(0, $report['total_target_hours']);
    }

    public function testActiveEmployeeIsMarkedActive(): void
    {
        $this->ohneFeiertage();
        $this->alsBenutzer($this->createAdmin());
        $employee = $this->createMitarbeiter('Anna');

        $row = $this->row($this->monthReport(3, 2026), $employee['id']);

        $this->assertTrue($row['active']);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }
}
