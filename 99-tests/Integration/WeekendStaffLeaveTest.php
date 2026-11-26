<?php
/**
 * Weekend staff: an employee whose fixed (strict) working days are all
 * outside the counted weekdays (Sat/Sun with Mon-Fri counted). Only in this
 * case the fixed days themselves count: entitlement = default × fixed days ÷
 * counted days (30 × 2 / 5 = 12), and every fixed working day of a request
 * costs a leave day (public holidays as usual). All other cases keep the
 * intersection of fixed days and counted weekdays.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;

class WeekendStaffLeaveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->setting('leave', 'default_annual_days', '30');
        $this->setting('leave', 'part_time_pro_rata', '1');
        $this->setting('leave', 'counted_weekdays', '1,2,3,4,5');
    }

    private function employee(string $id, string $workDays, int $strict = 1): array
    {
        $this->db->prepare("INSERT INTO employees (id, name, weekly_hours, work_days, work_days_strict, annual_leave_days) VALUES (?, ?, 16, ?, ?, NULL)")
            ->execute([$id, $id, $workDays, $strict]);
        $stmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    public function testEntitlementOfWeekendStaffFollowsTheirFixedDays(): void
    {
        $employee = $this->employee('ma-weekend', '6,7');

        $this->assertEquals(12.0, (new \LeaveAllowanceService($this->db))->calculateEntitlement($employee));
    }

    public function testEveryFixedDayOfARequestCostsALeaveDay(): void
    {
        $this->employee('ma-weekend', '6,7');
        $validation = new \ValidationService($this->db);

        // Saturday 5 June 2027 to Sunday 13 June 2027: two weekends
        $this->assertEquals(4.0, $validation->calculateWorkdays('2027-06-05', '2027-06-13', false, false, 'ma-weekend'));
        // Monday to Friday in between cost nothing
        $this->assertEquals(0.0, $validation->calculateWorkdays('2027-06-07', '2027-06-11', false, false, 'ma-weekend'));
        // A half day at the start on a Saturday
        $this->assertEquals(1.5, $validation->calculateWorkdays('2027-06-05', '2027-06-06', true, false, 'ma-weekend'));
    }

    public function testPublicHolidayOnAFixedDayCostsNothing(): void
    {
        $this->employee('ma-weekend', '6,7');
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2027-06-05', 'Testfeiertag', 1)");

        $days = (new \ValidationService($this->db))->calculateWorkdays('2027-06-05', '2027-06-06', false, false, 'ma-weekend');

        $this->assertEquals(1.0, $days);
    }

    public function testCompanyHolidaysCountTheFixedDays(): void
    {
        $this->employee('ma-weekend', '6,7');
        $this->db->exec("INSERT INTO company_holidays (id, start_date, end_date, label, deducts_leave) VALUES (1, '2027-06-05', '2027-06-13', 'Ferien', 1)");

        (new \CompanyHolidayService($this->db))->createAbsences(1, '2027-06-05', '2027-06-13', [['id' => 'ma-weekend', 'name' => 'ma-weekend']]);

        $days = $this->db->query("SELECT SUM(days) FROM absences WHERE employee_id = 'ma-weekend'")->fetchColumn();
        $this->assertEquals(4.0, (float)$days);
    }

    public function testChangeToWeekendDaysDuringTheYear(): void
    {
        $employee = $this->employee('ma-change', '1,2,3,4,5');
        $service = new \LeaveAllowanceService($this->db);
        $service->ensureAllowance('ma-change', 'vacation', 2026);
        $previous = $service->calculateEntitlement($employee);
        $this->db->exec("UPDATE employees SET work_days = '6,7' WHERE id = 'ma-change'");

        $service->updateEntitlement('ma-change', 2026, $previous, '2026-07-01');

        $stored = (float)$this->db->query("SELECT entitlement FROM leave_allowances WHERE employee_id = 'ma-change' AND year = 2026")->fetchColumn();
        $this->assertEqualsWithDelta(30 * 181 / 365 + 12 * 184 / 365, $stored, 0.06);
    }

    public function testYearRuleWithOtherCountedWeekdaysApplies(): void
    {
        $employee = $this->employee('ma-weekend', '6,7');
        // A rule counting Mon-Sat: Saturday is in the intersection, the special case does not apply
        $rule = ['default_annual_days' => 36, 'part_time_pro_rata' => 1, 'counted_weekdays' => '1,2,3,4,5,6'];

        $this->assertEquals(6.0, (new \LeaveAllowanceService($this->db))->calculateEntitlement($employee, $rule));
    }

    public function testMixedFixedDaysKeepTheIntersection(): void
    {
        // Mon, Wed, Sat: only Mon and Wed are counted weekdays, Saturday costs nothing
        $employee = $this->employee('ma-mixed', '1,3,6');
        $validation = new \ValidationService($this->db);

        $this->assertEquals(12.0, (new \LeaveAllowanceService($this->db))->calculateEntitlement($employee));
        $this->assertEquals(0.0, $validation->calculateWorkdays('2027-06-05', '2027-06-05', false, false, 'ma-mixed'));
        $this->assertEquals(2.0, $validation->calculateWorkdays('2027-06-05', '2027-06-11', false, false, 'ma-mixed'));
    }

    public function testSoftWorkingDaysKeepTheCountedWeekdays(): void
    {
        $employee = $this->employee('ma-soft', '6,7', 0);
        $validation = new \ValidationService($this->db);

        $this->assertEquals(30.0, (new \LeaveAllowanceService($this->db))->calculateEntitlement($employee));
        $this->assertEquals(0.0, $validation->calculateWorkdays('2027-06-05', '2027-06-06', false, false, 'ma-soft'));
    }
}
