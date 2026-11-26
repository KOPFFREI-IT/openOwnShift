<?php
/**
 * Detection of weekend and night shifts (settings section "shifts").
 */
class SpecialShiftService {
    private $db;
    private ?array $config = null;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    private function config(): ?array {
        if ($this->config === null) {
            $this->config = Settings::all($this->db, 'shifts');
        }
        // Detection switched off: no shift counts as a weekend or night shift
        return $this->config['special_shifts_enabled'] === '1' ? $this->config : null;
    }

    /**
     * Is a shift on $date starting at $startTime a weekend shift?
     */
    public function isWeekendShift($date, $startTime) {
        $config = $this->config();

        if (!$config) {
            return false;
        }

        // ISO weekday: 6 = Saturday, 7 = Sunday
        $weekday = date('N', strtotime($date));

        if ($weekday == 6 && $config['weekend_saturday']) {
            // With a start limit, only shifts starting from then count
            if ($config['weekend_saturday_from']) {
                return $startTime >= $config['weekend_saturday_from'];
            }
            return true;
        }

        if ($weekday == 7 && $config['weekend_sunday']) {
            return true;
        }

        return false;
    }

    /**
     * Is a shift a night shift: it starts from "night_starts_after", ends by
     * "night_ends_before" (across midnight or entirely after midnight) or,
     * across midnight, covers the whole night between both limits
     * (19:00-07:00). An empty limit does not apply.
     */
    public function isNightShift($startTime, $endTime) {
        $config = $this->config();
        if (!$config) {
            return false;
        }
        $after = $config['night_starts_after'];
        $before = $config['night_ends_before'];
        if ($after !== '' && $startTime >= $after) {
            return true;
        }
        $acrossMidnight = $endTime < $startTime;
        if ($before !== '' && $endTime <= $before && ($acrossMidnight || $startTime < $before)) {
            return true;
        }
        // Covers the whole night window: starts before it and ends after it
        return $after !== '' && $before !== '' && $acrossMidnight && $startTime < $after && $endTime > $before;
    }

    /**
     * Weekend ('we') or night assignments of the employees in the area, from
     * the schedule (team and lead) of the last 400 days and the future.
     *
     * @param list<string> $employeeIds
     * @return array<string, list<string>> employee id => dates, newest first
     */
    public function assignmentDates(string $areaId, array $employeeIds, string $kind): array {
        $result = array_fill_keys($employeeIds, []);
        if (!$employeeIds) {
            return $result;
        }
        $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
        $since = date('Y-m-d', strtotime('-400 days'));
        $stmt = $this->db->prepare("
            SELECT DISTINCT e.employee_id AS employee_id, e.date, e.shift_id, ws.start_time, ws.end_time
            FROM assignments e
            JOIN shifts ws ON ws.id = e.shift_id
            WHERE ws.area_id = ? AND e.date >= ? AND e.employee_id IN ($placeholders)
        ");
        $stmt->execute(array_merge([$areaId, $since], $employeeIds));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $counts = $kind === 'we'
                ? $this->isWeekendShift($e['date'], $e['start_time'])
                : $this->isNightShift($e['start_time'], $e['end_time']);
            if ($counts) {
                $result[$e['employee_id']][] = $e['date'];
            }
        }
        foreach ($result as &$dates) {
            $dates = array_values(array_unique($dates));
            rsort($dates);
        }
        return $result;
    }
}
