<?php
/**
 * Shared calculations for the monthly report, the weekly target in planning
 * and the monthly statistics in the portal:
 *
 * - Absences count the employee's working days in the period
 *   (ValidationService::calculateWorkdays), public holidays not twice.
 * - Public holidays reduce the target only with the setting "reduce target on
 *   public holidays"; otherwise they are working days, and a public holiday
 *   within an absence counts as an absence day.
 * - Actual and target hours are net (breaks deducted).
 * - The ISO weeks of a period are enumerated (year boundary).
 */
class ReportService {
    private PDO $db;
    private ValidationService $validationService;
    /** @var array<string, array<string, float>> weighted public holidays per period */
    private array $holidayCache = [];

    public function __construct(PDO $db) {
        $this->db = $db;
        $this->validationService = new ValidationService($db);
    }

    /** Weekly hours of an employee (employees.weekly_hours) */
    public function getWeeklyHours(array $employee): float {
        return (float)($employee['weekly_hours'] ?? 0);
    }

    /**
     * Hours per working day of an employee: weekly hours spread over their
     * hour-bearing working days (ValidationService::hoursWeekdaysIso), so
     * 32 h on 4 fixed days = 8 h/day; without fixed days or with all 7 days
     * weekly hours / 5. Without weekly hours 0 (absences then cost no hours).
     */
    public function getHoursPerDay(array $employee): float {
        $weeklyHours = $this->getWeeklyHours($employee);
        if ($weeklyHours <= 0) return 0.0;

        return $weeklyHours / count($this->hourWeekdays($employee));
    }

    /** @return int[] ISO weekdays the weekly hours are spread over */
    private function hourWeekdays(array $employee): array {
        return ValidationService::hoursWeekdaysIso($employee['work_days'] ?? null, !empty($employee['work_days_strict']));
    }

    /**
     * Days of an absence within a period (leave day counting: the employee's
     * working days, global calculation days, without public holidays). Half
     * days count only if the respective edge lies within the period.
     */
    public function absenceDaysInPeriod(array $absence, string $firstDay, string $lastDay): float {
        return $this->absenceDays($absence, $firstDay, $lastDay, false);
    }

    /**
     * Absence days for the hours: like absenceDaysInPeriod(), but on the days
     * getHoursPerDay() divides by (without intersecting the global calculation
     * days). So days × hours per day give the lost working time, also with
     * fixed working days such as Saturday.
     */
    public function absenceHourDaysInPeriod(array $absence, string $firstDay, string $lastDay): float {
        return $this->absenceDays($absence, $firstDay, $lastDay, true);
    }

    private function absenceDays(array $absence, string $firstDay, string $lastDay, bool $employeeWorkdaysOnly): float {
        $from = max($absence['start_date'], $firstDay);
        $to = min($absence['end_date'], $lastDay);
        if ($from > $to) return 0.0;

        return $this->validationService->calculateWorkdays(
            $from, $to,
            !empty($absence['half_day_start']) && $from === $absence['start_date'],
            !empty($absence['half_day_end']) && $to === $absence['end_date'],
            $absence['employee_id'] ?? null,
            $employeeWorkdaysOnly
        );
    }

    /**
     * Public holidays in the period with their weight (all weekdays, half
     * holidays 0.5), regardless of the setting "reduce target"
     *
     * @return array<string, float> 'Y-m-d' => weight (1.0 or 0.5)
     */
    private function weightedHolidays(string $firstDay, string $lastDay): array {
        return $this->holidayCache["$firstDay|$lastDay"] ??= array_map(
            fn(array $holiday) => $holiday['half_day'] ? 0.5 : 1.0,
            (new PublicHolidayService($this->db))->inRange($firstDay, $lastDay)
        );
    }

    /**
     * Public holidays that reduce the target: empty if holidays_reduce_target
     * is off
     *
     * @return array<string, float> 'Y-m-d' => weight (1.0 or 0.5)
     */
    public function getTargetReducingHolidays(string $firstDay, string $lastDay): array {
        if (!Settings::enabled($this->db, 'shifts', 'holidays_reduce_target')) {
            return [];
        }
        return $this->weightedHolidays($firstDay, $lastDay);
    }

    /**
     * Counts public holidays falling on the employee's hour-bearing working days
     * (e.g. Mon-Wed: a Friday holiday does NOT reduce the target; a Saturday
     * holiday counts for Saturday workers; without fixed days Mon-Fri). Half
     * holidays count 0.5.
     *
     * @param array<string, float> $weightedHolidays
     */
    public function countHolidaysForEmployee(array $weightedHolidays, array $employee): float {
        $days = $this->hourWeekdays($employee);
        $sum = 0.0;
        foreach ($weightedHolidays as $date => $weight) {
            if (in_array((int)(new DateTime($date))->format('N'), $days, true)) {
                $sum += $weight;
            }
        }
        return $sum;
    }

    /**
     * Public holidays within an absence that calculateWorkdays does not count
     * as absence: on the hour-bearing working days, within the period. A half
     * first or last absence day on a full public holiday counts half.
     */
    private function holidayDaysInAbsence(array $absence, string $firstDay, string $lastDay, array $employee): float {
        $from = max($absence['start_date'], $firstDay);
        $to = min($absence['end_date'], $lastDay);
        if ($from > $to) return 0.0;

        $days = $this->hourWeekdays($employee);
        $sum = 0.0;
        foreach ($this->weightedHolidays($from, $to) as $date => $weight) {
            if (!in_array((int)(new DateTime($date))->format('N'), $days, true)) {
                continue;
            }
            $halfEdge = ($date === $absence['start_date'] && !empty($absence['half_day_start']))
                || ($date === $absence['end_date'] && !empty($absence['half_day_end']));
            $sum += $halfEdge && $weight === 1.0 ? 0.5 : $weight;
        }
        return $sum;
    }

    /**
     * Number of the employee's hour-bearing working days in the period
     * (including public holidays and absences; targetInPeriod deducts them)
     */
    public function workingDaysInPeriod(array $employee, string $from, string $to): int {
        $days = $this->hourWeekdays($employee);
        $count = 0;
        $end = new DateTime($to);
        for ($day = new DateTime($from); $day <= $end; $day->modify('+1 day')) {
            if (in_array((int)$day->format('N'), $days, true)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Target hours of an employee in the period: hours per working day times
     * their working days in the period (a full week gives the weekly hours),
     * minus effective absences and (with the setting "reduce target") public
     * holidays on their working days. Without the setting a public holiday is
     * a working day; if it lies within an absence, it counts as absent.
     *
     * @param array $absences effective absences of this employee
     * @return array{contract_hours: float, working_day_count: int, hours_per_day: float, absence_hours: float, absence_days: float, holiday_hours: float, holiday_days: float, target: float}
     */
    public function targetInPeriod(array $employee, string $from, string $to, array $absences): array {
        $hoursPerDay = $this->getHoursPerDay($employee);
        $workingDayCount = $this->getWeeklyHours($employee) > 0 ? $this->workingDaysInPeriod($employee, $from, $to) : 0;
        $contract = $workingDayCount * $hoursPerDay;
        $holidaysReduce = Settings::enabled($this->db, 'shifts', 'holidays_reduce_target');

        $absenceDays = 0.0;
        foreach ($absences as $absence) {
            $absenceDays += $this->absenceHourDaysInPeriod($absence, $from, $to);
            if (!$holidaysReduce) {
                $absenceDays += $this->holidayDaysInAbsence($absence, $from, $to, $employee);
            }
        }
        $holidayDays = $this->countHolidaysForEmployee($this->getTargetReducingHolidays($from, $to), $employee);
        $absentHours = $absenceDays * $hoursPerDay;
        $holidayHours = $holidayDays * $hoursPerDay;

        return [
            'contract_hours' => $contract,
            'working_day_count' => $workingDayCount,
            'hours_per_day' => $hoursPerDay,
            'absence_hours' => $absentHours,
            'absence_days' => $absenceDays,
            'holiday_hours' => $holidayHours,
            'holiday_days' => $holidayDays,
            'target' => max(0, $contract - $absentHours - $holidayHours),
        ];
    }

    /**
     * Target hours of all active employees in the period (see targetInPeriod).
     *
     * @return array<string, array{contract_hours: float, working_day_count: int, hours_per_day: float, absence_hours: float, absence_days: float, holiday_hours: float, holiday_days: float, target: float}>
     */
    public function targetsForAllEmployees(string $from, string $to): array {
        $employees = $this->db->query("SELECT * FROM employees WHERE active = 1")->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $this->db->prepare("
            SELECT * FROM absences
            WHERE start_date <= ? AND end_date >= ? AND " . AbsenceStatus::sqlEffective('status')
        );
        $stmt->execute([$to, $from]);
        $absencesByEmployee = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $absence) {
            $absencesByEmployee[$absence['employee_id']][] = $absence;
        }

        $result = [];
        foreach ($employees as $employee) {
            $result[$employee['id']] = $this->targetInPeriod($employee, $from, $to, $absencesByEmployee[$employee['id']] ?? []);
        }
        return $result;
    }

    /**
     * All ISO weeks (year, week) touching the period. At the year boundary
     * 31 Dec often belongs to week 1 of the next year, 1 Jan to week 52/53.
     *
     * @return array list of ['year' => int, 'week' => int]
     */
    public function getIsoWeeksInPeriod(string $firstDay, string $lastDay): array {
        $weeks = [];
        $seen = [];
        $current = new DateTime($firstDay);
        $end = new DateTime($lastDay);
        while ($current <= $end) {
            $isoYear = (int)$current->format('o');
            $isoWeek = (int)$current->format('W');
            $key = $isoYear . '-' . $isoWeek;
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $weeks[] = ['year' => $isoYear, 'week' => $isoWeek];
            }
            $current->modify('+7 days');
        }
        // Make sure the last week is included (steps of 7 days can skip it)
        $isoYear = (int)$end->format('o');
        $isoWeek = (int)$end->format('W');
        $key = $isoYear . '-' . $isoWeek;
        if (!isset($seen[$key])) {
            $weeks[] = ['year' => $isoYear, 'week' => $isoWeek];
        }
        return $weeks;
    }

    /**
     * Shifts of a list of (year, week) pairs
     */
    public function loadShiftsForWeeks(array $weeks, ?array $areaIds = null): array {
        if (empty($weeks)) return [];

        $conditions = [];
        $params = [];
        foreach ($weeks as $w) {
            $conditions[] = "(year = ? AND week = ?)";
            $params[] = $w['year'];
            $params[] = $w['week'];
        }
        $sql = "SELECT id, year, week, area_id, weekday, name, required_staff, hours, needs_lead
                FROM shifts
                WHERE (" . implode(' OR ', $conditions) . ")";
        if ($areaIds === []) {
            return [];
        }
        if ($areaIds !== null) {
            $sql .= " AND area_id IN (" . implode(',', array_fill(0, count($areaIds), '?')) . ")";
            $params = array_merge($params, $areaIds);
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Breaks per shift in hours (computed across midnight, break_minutes())
     *
     * @return array<int|string, float> shift_id => breaks in hours
     */
    public function getBreakHoursMap(array $shiftIds): array {
        $shiftIds = array_values(array_unique(array_filter($shiftIds)));
        if (empty($shiftIds)) return [];

        $placeholders = implode(',', array_fill(0, count($shiftIds), '?'));
        $stmt = $this->db->prepare("SELECT shift_id, start_time, end_time FROM shift_breaks WHERE shift_id IN ($placeholders)");
        $stmt->execute($shiftIds);
        $byShift = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $break) {
            $byShift[$break['shift_id']][] = $break;
        }
        return array_map(fn(array $breaks) => break_minutes($breaks) / 60, $byShift);
    }

    /**
     * Net hours of a shift (gross minus breaks, never negative).
     */
    public function netHours(float $gross, $shiftId, array $breakMap): float {
        if ($shiftId !== null && isset($breakMap[$shiftId])) {
            return net_hours($gross, $breakMap[$shiftId] * 60);
        }
        return $gross;
    }
}
