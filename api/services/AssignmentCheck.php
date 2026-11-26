<?php
/**
 * May an employee be assigned to a shift (team or lead)? The frontend uses
 * the same classification (smartshifts/helpers.js checkAssignment).
 *
 * Blocked (never possible): inactive employee, effective absence, missing
 * required qualification, overlap in time with another assignment (also
 * across midnight), already in the other role in the same shift (team and
 * lead at once).
 * Exception (only explicitly, e.g. for a substitute; gets logged):
 * contractual work day with a hard restriction, personally no holiday work
 * (hard), hard availability rule.
 * Soft (notice): the same rules in soft form, non-required qualification,
 * "no work on public holidays".
 */
class AssignmentCheck {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    /**
     * @param bool|null $asLead role of the new assignment (true = lead, false = team);
     *   null when an existing assignment is checked again
     * @return array{blocked: list<string>, exception: list<string>, hard: list<string>, soft: list<string>}
     *   hard = blocked and exception together
     */
    public function check(string $employeeId, $shiftId, string $date, ?bool $asLead = null): array {
        $result = ['blocked' => [], 'exception' => [], 'soft' => []];
        $stmt = $this->db->prepare("SELECT * FROM shifts WHERE id = ?");
        $stmt->execute([$shiftId]);
        $shift = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$shift || !$employee) {
            return $result + ['hard' => []];
        }
        if ((int)$employee['active'] !== 1) {
            $result['blocked'][] = t('checks.employee_inactive');
        }

        foreach ((new ValidationService($this->db))->overlappingAbsences($employeeId, $date, $date, effectiveOnly: true) as $absence) {
            $result['blocked'][] = t('checks.absent', ['type' => $absence['type_name']]);
        }

        $missing = (new QualificationService($this->db))->missingFor($employeeId, $shiftId, $date);
        if ($missing) {
            $result[$missing['required'] ? 'blocked' : 'soft'][] = t('checks.qualification_missing', ['name' => $missing['name']]);
        }

        $weekday = iso_weekday($date);
        $workDays = weekdays_of($employee['work_days']);
        if ($workDays && !in_array($weekday, $workDays, true)) {
            $result[(int)($employee['work_days_strict'] ?? 1) === 1 ? 'exception' : 'soft'][] = t('checks.not_work_day', ['weekday' => weekday_name($weekday)]);
        }

        $holidayService = new PublicHolidayService($this->db);
        $holiday = $holidayService->on($date);
        if ($holiday && $holidayService->appliesToShift($holiday, (string)$shift['start_time'])) {
            if ((int)($employee['works_holidays'] ?? 1) === 0) {
                $result[(int)($employee['works_holidays_strict'] ?? 0) === 1 ? 'exception' : 'soft'][] = t('checks.no_holiday_work', ['holiday' => $holiday['name']]);
            }
            if (!Settings::enabled($this->db, 'shifts', 'work_on_holidays')) {
                $result['soft'][] = t('checks.holidays_closed', ['holiday' => $holiday['name']]);
            }
        }

        $stmt = $this->db->prepare("SELECT * FROM availability_rules WHERE employee_id = ?");
        $stmt->execute([$employeeId]);
        $rules = AvailabilityRules::violations($stmt->fetchAll(PDO::FETCH_ASSOC), $date, $shift['start_time'], $shift['end_time']);
        array_push($result['exception'], ...$rules['hard']);
        array_push($result['soft'], ...$rules['soft']);

        if ($conflict = $this->timeConflict($employeeId, $shift, $date)) {
            $result['blocked'][] = $conflict;
        }
        if ($asLead !== null && $this->inOtherRole($employeeId, (string)$shift['id'], $date, $asLead)) {
            $result['blocked'][] = t($asLead ? 'checks.already_in_team' : 'checks.already_lead');
        }
        return $result + ['hard' => array_merge($result['blocked'], $result['exception'])];
    }

    /** The employee already works this shift on this day in the other role (team or lead) */
    private function inOtherRole(string $employeeId, string $shiftId, string $date, bool $asLead): bool {
        $stmt = $this->db->prepare("SELECT 1 FROM assignments WHERE employee_id = ? AND shift_id = ? AND date = ? AND as_lead = ? LIMIT 1");
        $stmt->execute([$employeeId, $shiftId, $date, $asLead ? 0 : 1]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * [start, end) of a shift as timestamps; across midnight it ends on the
     * next day (calendar day, not 24 hours: daylight saving time)
     */
    private static function timeRange(string $date, string $from, string $to): array {
        $start = strtotime("$date $from");
        $end = strtotime("$date $to");
        return [$start, $end <= $start ? strtotime("$date $to +1 day") : $end];
    }

    /**
     * Overlap with another assignment (team or lead) on the previous day, the
     * day itself or the next day; the same shift on the same day does not count
     */
    private function timeConflict(string $employeeId, array $shift, string $date): ?string {
        [$start, $end] = self::timeRange($date, $shift['start_time'], $shift['end_time']);
        $stmt = $this->db->prepare("
            SELECT DISTINCT e.date, ws.id, ws.name, ws.start_time, ws.end_time, b.name AS area_name
            FROM assignments e
            JOIN shifts ws ON ws.id = e.shift_id
            LEFT JOIN areas b ON b.id = ws.area_id
            WHERE e.employee_id = :ma AND e.date BETWEEN date(:date, '-1 day') AND date(:date, '+1 day')
        ");
        $stmt->execute([':ma' => $employeeId, ':date' => $date]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $other) {
            if ((string)$other['id'] === (string)$shift['id'] && $other['date'] === $date) {
                continue;
            }
            [$otherStart, $otherEnd] = self::timeRange($other['date'], $other['start_time'], $other['end_time']);
            if ($start < $otherEnd && $end > $otherStart) {
                $values = [
                    'area' => $other['area_name'], 'shift' => $other['name'], 'date' => date('d.m.', strtotime($other['date'])),
                    'from' => $other['start_time'], 'to' => $other['end_time'],
                ];
                return $other['area_name'] ? t('checks.time_conflict_area', $values) : t('checks.time_conflict', $values);
            }
        }
        return null;
    }
}
