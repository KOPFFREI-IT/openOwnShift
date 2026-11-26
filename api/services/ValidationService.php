<?php
/**
 * Shared checks: availability of an employee (shifts, absences, availability
 * rules) and counting working days for leave and absences.
 */

class ValidationService {
    private $db;

    public function __construct($db) {
        $this->db = $db;
    }

    /**
     * Is the employee available in the period?
     *
     * @param string $employeeId
     * @param string $fromDate start date (YYYY-MM-DD)
     * @param string $toDate end date (YYYY-MM-DD)
     * @return array{available: bool, conflicts: list<array{kind: string, text: string, details?: array, blocking: bool}>}
     */
    public function checkAvailability($employeeId, $fromDate, $toDate) {
        $conflicts = [];

        $shiftConflicts = $this->plannedShifts((string)$employeeId, $fromDate, $toDate);
        if (count($shiftConflicts) > 0) {
            $conflicts[] = [
                'kind' => 'shift',
                'text' => t('checks.planned_shifts', ['count' => count($shiftConflicts)]),
                'details' => $shiftConflicts,
                'blocking' => false // warning only
            ];
        }

        $absenceConflicts = $this->overlappingAbsences((string)$employeeId, $fromDate, $toDate, effectiveOnly: true);
        if (count($absenceConflicts) > 0) {
            $conflicts[] = [
                'kind' => 'absence',
                'text' => t('checks.absence_overlap'),
                'details' => $absenceConflicts,
                'blocking' => true
            ];
        }

        $ruleConflicts = $this->checkAvailabilityRules($employeeId, $fromDate, $toDate);
        if (count($ruleConflicts) > 0) {
            $conflicts = array_merge($conflicts, $ruleConflicts);
        }

        $blocked = count(array_filter($conflicts, fn($c) => $c['blocking'])) > 0;

        return [
            'available' => !$blocked,
            'conflicts' => $conflicts
        ];
    }

    /**
     * Shifts the employee is planned for in the period, as team member or
     * shift lead (assignments.as_lead = 1)
     *
     * @return list<array{date: string, shift_id: int, week: int, year: int, shift_name: string, start_time: ?string,
     *   end_time: ?string, area_name: ?string}>
     */
    public function plannedShifts(string $employeeId, string $fromDate, string $toDate): array {
        $stmt = $this->db->prepare("
            SELECT DISTINCT e.date, e.shift_id, e.week, e.year, COALESCE(ws.name, ?) AS shift_name,
                   ws.start_time, ws.end_time, b.name AS area_name
            FROM assignments e
            LEFT JOIN shifts ws ON e.shift_id = ws.id
            LEFT JOIN areas b ON ws.area_id = b.id
            WHERE e.employee_id = ? AND e.date BETWEEN ? AND ?
            ORDER BY e.date, ws.start_time
        ");
        $stmt->execute([t('checks.unknown_shift'), $employeeId, $fromDate, $toDate]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Absences of the employee touching the period: effective ones (approved,
     * cancellation requested) and, unless $effectiveOnly, open requests
     *
     * @param int|null $exceptId leave out this absence (when changing it)
     * @return list<array<string, mixed>>
     */
    public function overlappingAbsences(string $employeeId, string $fromDate, string $toDate, ?int $exceptId = null,
            bool $effectiveOnly = false): array {
        $sql = "
            SELECT a.*, t.name AS type_name
            FROM absences a
            JOIN absence_types t ON a.type_id = t.id
            WHERE a.employee_id = ? AND a.start_date <= ? AND a.end_date >= ?
            AND " . ($effectiveOnly ? AbsenceStatus::sqlEffective() : AbsenceStatus::sqlEffectiveOrOpen());
        $params = [$employeeId, $toDate, $fromDate];
        if ($exceptId !== null) {
            $sql .= " AND a.id != ?";
            $params[] = $exceptId;
        }
        $stmt = $this->db->prepare($sql . " ORDER BY a.start_date");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Error message for overlaps: "Es existiert bereits … Urlaub (01.06.2026 - 05.06.2026)" */
    public static function overlapMessage(array $overlaps): string {
        return t('checks.absence_exists', ['absences' => implode(', ', self::overlapTexts($overlaps))]);
    }

    /** @return list<string> "Type (d.m.Y - d.m.Y)" per overlap */
    public static function overlapTexts(array $overlaps): array {
        return array_map(fn($o) => t('checks.absence_period', [
            'type' => $o['type_name'], 'from' => date('d.m.Y', strtotime($o['start_date'])), 'to' => date('d.m.Y', strtotime($o['end_date'])),
        ]), $overlaps);
    }

    /**
     * Days in the period on which the employee would not work (all day)
     * according to the availability rules, as a hint for a request (the same
     * evaluation as for assignments, class AvailabilityRules)
     */
    private function checkAvailabilityRules($employeeId, $fromDate, $toDate) {
        $stmt = $this->db->prepare("SELECT * FROM availability_rules WHERE employee_id = ?");
        $stmt->execute([$employeeId]);
        $rules = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rules)) {
            return [];
        }

        $conflicts = [];
        for ($day = new DateTime($fromDate), $end = new DateTime($toDate); $day <= $end; $day->modify('+1 day')) {
            $violations = AvailabilityRules::violations($rules, $day->format('Y-m-d'), '00:00', '00:00');
            foreach ([...$violations['hard'], ...$violations['soft']] as $rule) {
                $conflicts[] = ['kind' => 'rule', 'text' => t('checks.rule_on_day', ['rule' => $rule, 'date' => $day->format('d.m.Y')]), 'blocking' => false];
            }
        }
        return $conflicts;
    }

    /**
     * Number of working days between two dates
     *
     * Takes into account:
     * - the counted weekdays (setting counted_weekdays, default Mon-Fri; per
     *   year by that year's leave rule, LeaveRules)
     * - with work_days_strict=1: intersection of those and the employee's working
     *   days; if it is empty, the working days themselves (leaveWeekdays)
     * - with work_days_strict=0 or without employee: only the counted weekdays
     * - public holidays (including recurring ones)
     * - half days at start and end
     *
     * @param string $fromDate start date (YYYY-MM-DD)
     * @param string $toDate end date (YYYY-MM-DD)
     * @param bool $halfDayStart the first day is only a half day
     * @param bool $halfDayEnd the last day is only a half day
     * @param string|null $employeeId optional: employee for individual working days
     * @return float number of working days
     */
    public function calculateWorkdays($fromDate, $toDate, $halfDayStart = false, $halfDayEnd = false, $employeeId = null, $employeeWorkdaysOnly = false) {
        $start = new DateTime($fromDate);
        $end = new DateTime($toDate);
        $days = 0.0;

        // Public holidays in the period (including recurring ones): date => half_day
        $holidays = $this->loadHolidays($fromDate, $toDate);

        // Counted weekdays per year (they follow that year's leave rule, LeaveRules).
        // - Leave DAYS (default): intersection of the counted weekdays with the
        //   strict working days of the employee (e.g. a fixed Saturday uses no
        //   leave if Saturday is not a counted weekday).
        // - Absence HOURS ($employeeWorkdaysOnly=true): the days the weekly hours
        //   are spread over (hoursWeekdaysIso), without intersection, so that a
        //   fixed Saturday counts as lost working time. Only then does a whole
        //   week of absence give the full weekly hours, also for weekend contracts
        //   and full flexibility (all 7 days).
        $employeeDays = $employeeId !== null ? $this->loadEmployeeWorkdays($employeeId) : null;
        $perYear = [];
        $countedWeekdays = function (string $date) use (&$perYear, $employeeId, $employeeDays, $employeeWorkdaysOnly): array {
            $year = (int)substr($date, 0, 4);
            if (!isset($perYear[$year])) {
                $globalWeekdays = $this->loadCountedWeekdaysIso($year);
                if ($employeeId !== null && $employeeWorkdaysOnly) {
                    $perYear[$year] = $employeeDays['hours_weekdays_iso'] ?? self::hoursWeekdaysIso(null, false);
                } elseif ($employeeDays !== null && $employeeDays['hard']) {
                    $perYear[$year] = self::leaveWeekdays($globalWeekdays, $employeeDays['weekdays_iso']);
                } else {
                    $perYear[$year] = $globalWeekdays;
                }
            }
            return $perYear[$year];
        };

        while ($start <= $end) {
            $weekday = (int)$start->format('N'); // 1=Mon, 7=Sun
            $date = $start->format('Y-m-d');

            if (in_array($weekday, $countedWeekdays($date))) {
                if (isset($holidays[$date])) {
                    // Half holiday counts 0.5 days, a full holiday 0
                    if ($holidays[$date]) {
                        $days += 0.5;
                    }
                } else {
                    $days += 1.0;
                }
            }

            $start->modify('+1 day');
        }

        // Only subtract half days if that edge day is actually a counted
        // working day. Otherwise a "half day" on a day off or a full holiday
        // would wrongly subtract 0.5 (e.g. a half day at the start on a
        // Saturday nobody works).
        $isCountedDay = function(string $date) use ($countedWeekdays, $holidays): bool {
            $weekday = (int)(new DateTime($date))->format('N');
            if (!in_array($weekday, $countedWeekdays($date))) {
                return false;
            }
            // A full holiday does not count at all, so no half-day deduction
            if (isset($holidays[$date]) && !$holidays[$date]) {
                return false;
            }
            return true;
        };
        if ($halfDayStart && $isCountedDay($fromDate)) {
            $days -= 0.5;
        }
        if ($halfDayEnd && $isCountedDay($toDate)) {
            $days -= 0.5;
        }

        return max(0.0, $days);
    }

    /**
     * Share of an employee's leave days in a full week, by the same measure as
     * calculateWorkdays: with fixed working days only those that are also
     * counted weekdays count (Mon/Wed/Fri with Mon-Fri: 0.6), otherwise all
     * counted weekdays (1.0). If none of the fixed days is a counted weekday,
     * the fixed days count (Sat/Sun with Mon-Fri: 0.4, leaveWeekdays). $countedWeekdays: counted weekdays of the rule
     * used (by default the one of the current year).
     */
    public function leaveDayShare(string $employeeId, ?string $countedWeekdays = null): float {
        $global = $countedWeekdays !== null
            ? (weekdays_of($countedWeekdays) ?: [1, 2, 3, 4, 5])
            : $this->loadCountedWeekdaysIso((int)date('Y'));
        $employeeDays = $this->loadEmployeeWorkdays($employeeId);
        if (!$global || $employeeDays === null || !$employeeDays['hard']) {
            return 1.0;
        }
        return count(self::leaveWeekdays($global, $employeeDays['weekdays_iso'])) / count($global);
    }

    /**
     * Weekdays that cost a leave day for an employee with fixed (strict)
     * working days: the intersection of the counted weekdays with the fixed
     * days. Special case: if none of the fixed days is a counted weekday
     * (weekend staff, e.g. Sat/Sun with Mon-Fri counted), the fixed days
     * themselves count, otherwise such an employee would have no entitlement
     * and every request would cost 0 days.
     *
     * @param int[] $counted ISO weekdays counted by the leave rule
     * @param int[] $fixed   the employee's fixed working days (ISO)
     * @return int[]
     */
    public static function leaveWeekdays(array $counted, array $fixed): array {
        $intersection = array_values(array_intersect($counted, $fixed));
        return $intersection ?: array_values($fixed);
    }

    /**
     * Counted weekdays of a year (that year's leave rule)
     *
     * @return int[] ISO weekday numbers (1=Mon...7=Sun), default Mon-Fri
     */
    private function loadCountedWeekdaysIso(int $year) {
        return weekdays_of(LeaveRules::forYear($this->db, $year)['counted_weekdays']) ?: [1, 2, 3, 4, 5];
    }

    /**
     * Working days of an employee and the work_days_strict flag
     *
     * @param string $employeeId
     * @return array{weekdays_iso: int[], hard: bool, hours_weekdays_iso: int[]}|null
     */
    private function loadEmployeeWorkdays($employeeId) {
        $stmt = $this->db->prepare("SELECT work_days, work_days_strict FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$row || empty($row['work_days'])) {
            return null;
        }

        $weekdays = weekdays_of($row['work_days']);

        // No valid weekdays stored (e.g. faulty imports): treat like "no working
        // days configured", otherwise the empty intersection would set every
        // absence to 0 days
        if (empty($weekdays)) {
            return null;
        }

        $hard = (bool)($row['work_days_strict'] ?? 1);
        return [
            'weekdays_iso' => $weekdays,
            'hard' => $hard,
            'hours_weekdays_iso' => self::hoursWeekdaysIso($row['work_days'], $hard),
        ];
    }

    /**
     * Weekdays an employee's weekly hours are spread over (hours per day,
     * absence and holiday hours): the fixed working days if there are 1 to 6.
     * Without fixed days or with all 7 (full flexibility) the 5-day week
     * Mon-Fri applies.
     *
     * @return int[] ISO numbers (1=Mon...7=Sun)
     */
    public static function hoursWeekdaysIso(?string $work_days, bool $hard): array {
        if ($hard && $work_days) {
            $days = weekdays_of($work_days);
            if (count($days) >= 1 && count($days) <= 6) {
                return $days;
            }
        }
        return [1, 2, 3, 4, 5];
    }


    /**
     * Public holidays in the period (recurring ones projected onto each year).
     *
     * @return array<string, bool> date => half holiday
     */
    private function loadHolidays($fromDate, $toDate) {
        return array_map(
            fn(array $holiday) => $holiday['half_day'],
            (new PublicHolidayService($this->db))->inRange($fromDate, $toDate)
        );
    }

}

