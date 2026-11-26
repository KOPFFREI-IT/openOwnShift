<?php
/**
 * Overdrawn leave carries into the next year as a negative carry-over (leave
 * taken in advance is set off): derived from the remaining vacation of the
 * previous year without a lower limit of zero. A negative carry-over never
 * expires; it lowers the available leave of the next year right away. Values
 * set by hand and values frozen by the data cleanup may be negative as well.
 * Past years keep the results independent of the day the tests run.
 */

declare(strict_types=1);

namespace Tests\Integration;

use DateTime;
use Tests\Support\ControllerAntwort;
use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class NegativeCarryOverTest extends TestCase
{
    private string $employeeId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->employeeId = $this->createMitarbeiter('Anna')['id'];
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    private function service(): \LeaveAllowanceService
    {
        return new \LeaveAllowanceService($this->db);
    }

    /** Vacation account of the year with carry-over and availability */
    private function account(int $year, ?string $employeeId = null): array
    {
        return $this->service()->allowancesOf($employeeId ?? $this->employeeId, $year)['vacation'];
    }

    private function allowance(int $year, float $entitlement = 30, ?string $employeeId = null): int
    {
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES (?, 'vacation', ?, ?)")
            ->execute([$employeeId ?? $this->employeeId, $year, $entitlement]);
        return (int)$this->db->lastInsertId();
    }

    private function vacation(string $from, string $to, float $days, string $status = 'approved', ?string $employeeId = null): int
    {
        $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days)
            VALUES (?, 'vacation', ?, ?, ?, ?)
        ")->execute([$employeeId ?? $this->employeeId, $from, $to, $status, $days]);
        return (int)$this->db->lastInsertId();
    }

    private function update(int $allowanceId, array $input): ControllerAntwort
    {
        $controller = new class($this->db) extends \LeaveAllowancesController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->update(['id' => $allowanceId]));
    }

    public function testOverdrawnYearCarriesTheOverdraftIntoTheNextYear(): void
    {
        $this->allowance(2024);
        $this->allowance(2025);
        // 33 of 30 days taken (approved in advance)
        $this->vacation('2024-06-03', '2024-07-17', 33);

        $this->assertSame(-3.0, $this->service()->remainingVacation($this->employeeId, 2024));
        $account = $this->account(2025);
        $this->assertSame(-3.0, (float)$account['carry_over']);
        $this->assertSame(0, $account['carry_over_manual']);
        $this->assertNull($account['carry_over_expires_on'], 'A negative carry-over has no expiry date');
        $this->assertSame(27.0, (float)$account['total']);
        $this->assertSame(27.0, (float)$account['available']);
    }

    public function testNegativeCarryOverNeverExpires(): void
    {
        $this->allowance(2024);
        $this->allowance(2025);
        $this->vacation('2024-06-03', '2024-07-17', 33);
        // A stored expiry date (e.g. from earlier) does not make a negative carry-over expire either
        $this->db->exec("UPDATE leave_allowances SET carry_over_expires_on = '2025-03-31' WHERE year = 2025");
        $this->vacation('2025-08-04', '2025-08-08', 5);

        $account = $this->account(2025);
        $this->assertSame(0.0, (float)$account['expired_days']);
        $this->assertFalse($account['carry_over_expired']);
        $this->assertSame(22.0, (float)$account['available'], '30 − 3 in advance − 5 taken');
        // What is left at the end of 2025 carries on in full
        $this->assertSame(22.0, (float)$this->account(2026)['carry_over']);
    }

    public function testChainOverThreeYearsWithAnExpiringCarryOver(): void
    {
        // 2022: 26 of 30 taken -> 4 carry-over into 2023, expiring 31.03.2023
        $this->allowance(2022);
        $this->vacation('2022-05-02', '2022-06-06', 26);
        // 2023: 2 days in February use the carry-over, the other 2 expire; then 36 days -> 30 + 4 − 38 − 2 = −6
        $this->allowance(2023);
        $this->vacation('2023-02-06', '2023-02-07', 2);
        $this->vacation('2023-06-05', '2023-07-24', 36);
        // 2024: 30 entitlement − 6 in advance − 20 taken = 4
        $this->allowance(2024);
        $this->vacation('2024-07-01', '2024-07-26', 20);
        $this->allowance(2025);

        $this->assertSame(2.0, (float)$this->account(2023)['expired_days']);
        $this->assertSame(-6.0, (float)$this->account(2024)['carry_over']);
        $this->assertSame(0.0, (float)$this->account(2024)['expired_days']);
        $this->assertSame(4.0, (float)$this->account(2025)['carry_over']);
        $this->assertSame('2025-03-31', $this->account(2025)['carry_over_expires_on']);
    }

    public function testOverdraftLastingTwoYearsCarriesOn(): void
    {
        // 2023 overdrawn by 5, 2024 again all 30 taken: 2025 still starts 5 days in advance
        $this->allowance(2023);
        $this->vacation('2023-06-05', '2023-07-21', 35);
        $this->allowance(2024);
        $this->vacation('2024-06-03', '2024-07-12', 30);
        $this->allowance(2025);

        $this->assertSame(-5.0, (float)$this->account(2024)['available']);
        $this->assertSame(-5.0, (float)$this->account(2025)['carry_over']);
        $this->assertSame(25.0, (float)$this->account(2025)['available']);
    }

    public function testCarryOverIntoAYearWithoutPresenceStaysZero(): void
    {
        // Overdrawn in 2023, in 2024 not there at all: nothing to carry into 2025 (as for a positive rest)
        $this->allowance(2023);
        $this->vacation('2023-06-05', '2023-07-21', 35);

        $this->assertSame(-5.0, (float)$this->account(2024)['carry_over']);
        $this->assertSame(0.0, (float)$this->account(2025)['carry_over']);
    }

    public function testModeManualCarriesNoOverdraft(): void
    {
        $this->allowance(2024);
        $this->allowance(2025);
        $this->vacation('2024-06-03', '2024-07-17', 33);
        $this->setting('leave', 'carry_over_mode', 'manual');

        $this->assertSame(0.0, (float)$this->account(2025)['carry_over']);
    }

    public function testNegativeCarryOverCanBeSetByHand(): void
    {
        $this->allowance(2024);
        $id = $this->allowance(2025);

        $this->assertSame(200, $this->update($id, ['entitlement' => 30, 'carry_over' => -2.5])->status);
        $account = $this->account(2025);
        $this->assertSame(-2.5, (float)$account['carry_over']);
        $this->assertSame(1, $account['carry_over_manual']);
        $this->assertSame(27.5, (float)$account['available']);

        $tooLow = $this->update($id, ['entitlement' => 30, 'carry_over' => -367]);
        $this->assertSame(400, $tooLow->status);
        $this->assertStringContainsString('−366', $tooLow->fehler());
        $this->assertSame(400, $this->update($id, ['entitlement' => -1])->status, 'The entitlement stays at least 0');
    }

    public function testSavingAnAccountWithDerivedNegativeCarryOverKeepsItDerived(): void
    {
        $this->allowance(2024);
        $id = $this->allowance(2025);
        $this->vacation('2024-06-03', '2024-07-17', 33);

        // As sent by the dialog: the shown value unchanged, not set by hand
        $this->assertSame(200, $this->update($id, ['entitlement' => 28, 'carry_over' => -3, 'carry_over_manual' => 0])->status);

        $this->assertNull($this->db->query("SELECT carry_over FROM leave_allowances WHERE id = $id")->fetchColumn());
        $this->assertSame(25.0, (float)$this->account(2025)['available']);
    }

    public function testDataCleanupFreezesANegativeCarryOver(): void
    {
        $this->allowance(2024);
        $id = $this->allowance(2025);
        $this->vacation('2024-06-03', '2024-07-17', 33);

        $this->service()->freezeCarryOver(2025);
        $this->db->exec("DELETE FROM leave_allowances WHERE year = 2024");
        $this->db->exec("DELETE FROM absences");

        $this->assertSame(-3.0, (float)$this->db->query("SELECT carry_over FROM leave_allowances WHERE id = $id")->fetchColumn());
        $account = $this->account(2025);
        $this->assertSame(-3.0, (float)$account['carry_over']);
        $this->assertSame(1, $account['carry_over_frozen']);
        $this->assertSame(27.0, (float)$account['available']);
    }

    public function testDataCleanupCreatesTheRowForANegativeCarryOver(): void
    {
        // Only archived days prove 2024 (absences deleted by an earlier cleanup), 2025 no row and no presence yet
        $id = $this->allowance(2024);
        $this->db->exec("UPDATE leave_allowances SET taken_archived = 33 WHERE id = $id");
        $this->assertSame(-3.0, (float)$this->account(2025)['carry_over']);

        $this->service()->freezeCarryOver(2025);
        $this->db->exec("DELETE FROM leave_allowances WHERE year = 2024");

        $this->assertSame(-3.0, (float)$this->account(2025)['carry_over']);
        $this->assertSame(1, $this->account(2025)['carry_over_frozen']);
    }

    public function testFreezingChangesNoAccountWithOverdrafts(): void
    {
        $this->allowance(2023);
        $this->vacation('2023-06-05', '2023-07-21', 35);
        $this->allowance(2024);
        $this->vacation('2024-06-03', '2024-06-14', 10);
        $before = $this->allAccounts();

        foreach ([2024, 2025, 2026] as $year) {
            $this->service()->freezeCarryOver($year);
        }

        $this->assertSame($before, $this->allAccounts());
    }

    /** @return array<string, list<mixed>> */
    private function allAccounts(): array
    {
        $accounts = [];
        for ($year = 2022; $year <= 2027; $year++) {
            $k = $this->account($year);
            $accounts[$year] = [(float)$k['carry_over'], $k['carry_over_expires_on'], (float)$k['expired_days'], (float)$k['available']];
        }
        return $accounts;
    }

    public function testCompanyHolidaysOfWeekendStaffCanOverdrawIntoTheNextYear(): void
    {
        $this->setting('leave', 'part_time_pro_rata', '1');
        $this->setting('leave', 'counted_weekdays', '1,2,3,4,5');
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, work_days, work_days_strict, annual_leave_days) VALUES ('ma-weekend', 'Wanda', 16, '6,7', 1, NULL)");
        // Entitlement 30 × 2 / 5 = 12; seven weekends of company holidays cost 14 days
        $this->db->exec("INSERT INTO company_holidays (id, start_date, end_date, label, deducts_leave) VALUES (1, '2024-06-01', '2024-07-14', 'Umbau', 1)");
        (new \CompanyHolidayService($this->db))->createAbsences(1, '2024-06-01', '2024-07-14', [['id' => 'ma-weekend', 'name' => 'Wanda']]);

        $this->assertSame(-2.0, (float)$this->account(2024, 'ma-weekend')['available']);
        $account = $this->account(2025, 'ma-weekend');
        $this->assertSame(-2.0, (float)$account['carry_over']);
        $this->assertSame(10.0, (float)$account['available']);
    }

    /** Day of the ISO week (1 = Monday) in $year */
    private function day(int $year, int $week, int $weekday): string
    {
        return (new DateTime())->setISODate($year, $week, $weekday)->format('Y-m-d');
    }

    /** Next year overdrawn by 3 days through an approved overdraft, the year after with 30 days entitlement */
    private function overdraftNextYear(): int
    {
        $this->db->exec("UPDATE absence_types SET lead_time_days = 0 WHERE id = 'vacation'");
        $this->setting('leave', 'auto_approve', '0');
        $this->db->prepare("INSERT INTO users (id, username, password_hash, role, employee_id) VALUES ('u-anna', 'anna', 'x', 'employee', ?)")
            ->execute([$this->employeeId]);
        $year = (int)date('Y') + 1;
        $this->allowance($year);
        $this->allowance($year + 1);
        $this->vacation($this->day($year, 20, 1), $this->day($year, 26, 3), 33);
        return $year + 1;
    }

    private function request(string $from, string $to): ControllerAntwort
    {
        $this->alsBenutzer(['id' => 'u-anna', 'username' => 'anna', 'role' => 'employee', 'employee_id' => $this->employeeId]);
        $controller = new class($this->db) extends \LeaveController { use EingabeSetzen; };
        $controller->setInput(['type_id' => 'vacation', 'start_date' => $from, 'end_date' => $to, 'note' => 'Urlaub']);
        return $this->antwort(fn() => $controller->request([]));
    }

    public function testRequestCountsTheOverdraftOfThePreviousYear(): void
    {
        $year = $this->overdraftNextYear();

        // 28 days: only 27 are left after the 3 days taken in advance
        $tooMany = $this->request($this->day($year, 20, 1), $this->day($year, 25, 3));
        $this->assertSame(400, $tooMany->status);
        $this->assertStringContainsString((string)$year, $tooMany->fehler());

        $this->assertSame(200, $this->request($this->day($year, 20, 1), $this->day($year, 25, 2))->status);
    }

    public function testApprovingAnOverdraftWarnsAboutTheBookedNextYear(): void
    {
        $year = (int)date('Y') + 1;
        $this->allowance($year);
        $this->allowance($year + 1);
        $this->vacation($this->day($year, 20, 1), $this->day($year, 25, 5), 30);
        $this->vacation($this->day($year + 1, 20, 1), $this->day($year + 1, 25, 5), 30);
        $id = $this->vacation($this->day($year, 30, 1), $this->day($year, 30, 2), 2, 'requested');
        $this->db->exec("UPDATE employees SET email = NULL");

        $controller = new class($this->db) extends \LeaveAdminController { use EingabeSetzen; };
        $controller->setInput([]);
        $answer = $this->antwort(fn() => $controller->approve(['id' => $id]));

        $this->assertSame(200, $answer->status);
        $this->assertEquals([$year => -2.0, $year + 1 => -2.0], $answer->nutzdaten()['allowance_warning']['years']);
    }

    public function testCompanyHolidaysWithoutDeductionLeaveTheCarryOverAlone(): void
    {
        $this->allowance(2024);
        $this->vacation('2024-06-03', '2024-07-12', 30);
        $this->db->exec("INSERT INTO company_holidays (id, start_date, end_date, label, deducts_leave) VALUES (1, '2024-12-23', '2024-12-31', 'Winter', 0)");
        (new \CompanyHolidayService($this->db))->createAbsences(1, '2024-12-23', '2024-12-31', [['id' => $this->employeeId, 'name' => 'Anna']]);

        $this->assertSame(0.0, (float)$this->account(2025)['carry_over']);
    }
}
