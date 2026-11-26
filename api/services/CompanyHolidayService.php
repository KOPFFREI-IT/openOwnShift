<?php
/**
 * Absence entries of company holidays: every affected employee gets an
 * approved entry of type "company_holiday"; whether it charges the leave
 * account is set by company_holidays.deducts_leave (LeaveAllowanceService).
 */
class CompanyHolidayService {
    private PDO $db;
    private ValidationService $validationService;

    public function __construct(PDO $db) {
        $this->db = $db;
        $this->validationService = new ValidationService($db);
    }

    /**
     * Creates the entries of the company holidays for the employees. Days on
     * which someone already has an effective absence (e.g. approved vacation)
     * are left out, otherwise they would count twice; the remaining days get
     * entries of their own before and after. Anyone absent for the whole
     * period is skipped. Open requests do not hold up the company holidays;
     * their overlap shows when approving.
     *
     * Entries of these company holidays themselves count as taken as well, so
     * calling again only fills gaps.
     *
     * @param list<array{id: string, name: string}> $employees
     * @return list<array{id: string, name: string}> skipped employees
     */
    public function createAbsences(int $companyHolidayId, string $startDate, string $endDate, array $employees): array {
        $stmtInsert = $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, note, status, days, company_holiday_id)
            VALUES (?, 'company_holiday', ?, ?, ?, 'approved', ?, ?)
        ");

        $skipped = [];
        foreach ($employees as $employee) {
            $taken = $this->validationService->overlappingAbsences((string)$employee['id'], $startDate, $endDate, effectiveOnly: true);
            $free = self::freePeriods($startDate, $endDate, $taken);
            if (!$free) {
                $skipped[] = ['id' => $employee['id'], 'name' => $employee['name']];
                continue;
            }

            foreach ($free as [$from, $to]) {
                $days = $this->validationService->calculateWorkdays($from, $to, false, false, $employee['id']);
                if ($days > 0) {
                    $stmtInsert->execute([$employee['id'], $from, $to, t('holidays.company_holiday_note'), $days, $companyHolidayId]);
                }
            }
        }

        return $skipped;
    }

    /**
     * Sub-periods of $from to $to that none of the absences touches (half
     * days at the edge of an absence count as taken)
     *
     * @param list<array{start_date: string, end_date: string}> $taken sorted by start_date
     * @return list<array{0: string, 1: string}>
     */
    private static function freePeriods(string $from, string $to, array $taken): array {
        $free = [];
        $next = $from;
        foreach ($taken as $absence) {
            if ($absence['start_date'] > $next) {
                $free[] = [$next, date('Y-m-d', strtotime($absence['start_date'] . ' -1 day'))];
            }
            $next = max($next, date('Y-m-d', strtotime($absence['end_date'] . ' +1 day')));
        }
        if ($next <= $to) {
            $free[] = [$next, $to];
        }
        return $free;
    }

    /**
     * After the period or the employees of company holidays changed: entries
     * from today on are rebuilt, earlier ones (possibly changed by hand) stay
     * and are only cut to the new period. Past days are added only where the
     * period grew or for newly added employees. Entries of employees no longer
     * affected end yesterday.
     *
     * @param array{start_date: string, end_date: string} $old previous period
     * @param list<array{id: string, name: string}> $previous employees affected before
     * @param list<array{id: string, name: string}> $affected employees affected now
     * @return list<array{id: string, name: string}> affected employees without any entry (fully absent already)
     */
    public function changePeriod(int $companyHolidayId, array $old, string $from, string $to, array $previous, array $affected): array {
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $stmt = $this->db->prepare("SELECT * FROM absences WHERE company_holiday_id = ?");
        $stmt->execute([$companyHolidayId]);
        $delete = $this->db->prepare("DELETE FROM absences WHERE id = ?");
        $shorten = $this->db->prepare("UPDATE absences SET start_date = ?, end_date = ?, days = ?, half_day_start = ?, half_day_end = ? WHERE id = ?");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $absence) {
            $start = max($absence['start_date'], $from);
            $end = min($absence['end_date'], $to, $yesterday);
            if ($start > $end) {
                $delete->execute([$absence['id']]);
                continue;
            }
            if ($start === $absence['start_date'] && $end === $absence['end_date']) {
                continue;
            }
            $halfStart = $start === $absence['start_date'] ? (int)$absence['half_day_start'] : 0;
            $halfEnd = $end === $absence['end_date'] ? (int)$absence['half_day_end'] : 0;
            $shorten->execute([$start, $end,
                $this->validationService->calculateWorkdays($start, $end, (bool)$halfStart, (bool)$halfEnd, $absence['employee_id']),
                $halfStart, $halfEnd, $absence['id']]);
        }

        $previousIds = array_flip(array_map('strval', array_column($previous, 'id')));
        $pastUntil = min($to, $yesterday);
        foreach ($affected as $employee) {
            $periods = [];
            if (!isset($previousIds[(string)$employee['id']])) {
                $periods[] = [$from, $pastUntil];
            } else {
                // Past days that were not part of the old period
                $periods[] = [$from, min($pastUntil, date('Y-m-d', strtotime($old['start_date'] . ' -1 day')))];
                $periods[] = [max($from, date('Y-m-d', strtotime($old['end_date'] . ' +1 day'))), $pastUntil];
            }
            $periods[] = [max($from, $today), $to];
            foreach ($periods as [$periodStart, $periodEnd]) {
                if ($periodStart <= $periodEnd) {
                    $this->createAbsences($companyHolidayId, $periodStart, $periodEnd, [$employee]);
                }
            }
        }

        $withEntry = $this->db->prepare("SELECT DISTINCT employee_id FROM absences WHERE company_holiday_id = ?");
        $withEntry->execute([$companyHolidayId]);
        $existing = array_flip(array_map('strval', $withEntry->fetchAll(PDO::FETCH_COLUMN)));
        return array_values(array_filter($affected, fn($employee) => !isset($existing[(string)$employee['id']])));
    }

    /**
     * After an absence of the employee was cancelled, shortened or deleted:
     * company holidays that apply to him get entries for the days that are
     * free again in $from to $to (a cancelled vacation must not leave a gap).
     */
    public function fillGaps(string $employeeId, string $from, string $to): void {
        $stmt = $this->db->prepare("SELECT id, name FROM employees WHERE id = ? AND active = 1");
        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$employee) {
            return;
        }
        $stmt = $this->db->prepare("
            SELECT bf.id, bf.start_date, bf.end_date FROM company_holidays bf
            WHERE bf.start_date <= ? AND bf.end_date >= ?
              AND (bf.applies_to_all = 1
                   OR EXISTS (SELECT 1 FROM company_holiday_employees bfm WHERE bfm.company_holiday_id = bf.id AND bfm.employee_id = ?))
            ORDER BY bf.start_date
        ");
        $stmt->execute([$to, $from, $employeeId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $companyHoliday) {
            $this->createAbsences((int)$companyHoliday['id'], max($companyHoliday['start_date'], $from), min($companyHoliday['end_date'], $to), [$employee]);
        }
    }

    /**
     * For a newly hired or reactivated employee: entries of current and
     * future company holidays "for all" that he does not have yet, from today
     */
    public function addForEmployee(string $employeeId): void {
        $stmt = $this->db->prepare("SELECT id, name FROM employees WHERE id = ? AND active = 1");
        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$employee) {
            return;
        }

        $today = date('Y-m-d');
        $stmt = $this->db->prepare("
            SELECT bf.id, bf.start_date, bf.end_date FROM company_holidays bf
            WHERE bf.applies_to_all = 1 AND bf.end_date >= ?
              AND NOT EXISTS (SELECT 1 FROM absences a WHERE a.company_holiday_id = bf.id AND a.employee_id = ?)
            ORDER BY bf.start_date
        ");
        $stmt->execute([$today, $employeeId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $companyHoliday) {
            $this->createAbsences((int)$companyHoliday['id'], max($companyHoliday['start_date'], $today), $companyHoliday['end_date'], [$employee]);
        }
    }
}
