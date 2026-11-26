<?php
/**
 * Data for the info display: who is in the house, shifts today and this week,
 * absent employees, birthdays, next holiday and event, notes, company holidays,
 * plus the display settings. Names are shortened for the public display.
 */
class DisplayDataService {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    /** Is the week released for at least one area? */
    private function isWeekReleased($year, $week) {
        return (new WeekReleaseService($this->db))->isReleasedAnywhere((int)$year, (int)$week);
    }

    /** Only the areas the week is released for */
    private function onlyReleased(array $areas, $year, $week): array {
        $released = (new WeekReleaseService($this->db))->status((int)$year, (int)$week);
        return array_values(array_filter($areas, fn(array $b) => isset($released[$b['id']])));
    }

    /** One display setting */
    public function getConfig(string $key): string {
        return Settings::get($this->db, 'display', $key);
    }

    /** All display settings with the shift lead labels */
    public function getAllConfig(): array {
        return Settings::all($this->db, 'display') + ['lead_labels' => lead_labels($this->db)];
    }

    /**
     * SQL condition "absence a covers the full day $date" (effective, without a
     * half first or last day). Absent employees appear neither "in the house"
     * nor in the day plans, only among the absent.
     */
    private static function sqlAbsentFullDay(string $date): string {
        return "a.start_date <= $date AND a.end_date >= $date AND " . AbsenceStatus::sqlEffective() . "
            AND NOT (a.start_date = $date AND COALESCE(a.half_day_start, 0) = 1)
            AND NOT (a.end_date = $date AND COALESCE(a.half_day_end, 0) = 1)";
    }

    /** SQL condition "employee m is not absent for the full day $date" */
    private static function sqlPresent(string $date): string {
        return "NOT EXISTS (SELECT 1 FROM absences a WHERE a.employee_id = m.id AND "
            . self::sqlAbsentFullDay($date) . ")";
    }

    /**
     * Employees and leads on shift now (or at $at)
     */
    public function getEmployeesInHouse($areaFilter = null, ?DateTimeImmutable $at = null) {
        $at ??= new DateTimeImmutable();
        $now = $at->format('H:i');
        $today = $at->format('Y-m-d');
        $yesterday = $at->modify('-1 day')->format('Y-m-d');

        // Whose shift (team or lead) is running right now; night shifts
        // (end < start) run from start to midnight and on the next day until the end.
        // The shift's own week must be released: early on Monday the Sunday night
        // shift of the previous week is still running.
        $sql = "
            SELECT m.id, m.name, b.id AS area_id, b.name AS area_name, b.color,
                   ws.name AS shift_name, ws.start_time, ws.end_time, e.as_lead AS as_lead
            FROM assignments e
            JOIN shifts ws ON e.shift_id = ws.id
            JOIN areas b ON ws.area_id = b.id
            JOIN employees m ON e.employee_id = m.id
            WHERE m.active = 1 AND " . self::sqlPresent('e.date') . "
            AND (
                (e.date = ? AND ws.start_time <= ? AND (ws.end_time > ? OR ws.end_time < ws.start_time))
                OR (e.date = ? AND ws.end_time < ws.start_time AND ws.end_time > ?)
            )
            AND " . WeekReleaseService::sqlReleased('e.year', 'e.week', 'ws.area_id');
        $params = [$today, $now, $now, $yesterday, $now];
        if (is_array($areaFilter) && $areaFilter !== []) {
            $sql .= " AND b.id IN (" . implode(',', array_fill(0, count($areaFilter), '?')) . ")";
            $params = array_merge($params, $areaFilter);
        }
        // Leads first; someone in several shifts appears once
        $stmt = $this->db->prepare($sql . " ORDER BY e.as_lead DESC, ws.end_time, m.name");
        $stmt->execute($params);
        $unique = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $person) {
            $person['as_lead'] = (int)$person['as_lead'];
            $unique[$person['id']] ??= $person;
        }
        $unique = array_values($unique);

        foreach ($unique as &$employee) {
            $employee['short_name'] = $this->shortenName($employee['name']);
            unset($employee['name']); // the display only shows short names
        }

        return [
            'time' => $now,
            'employees' => $unique,
            'count' => count($unique)
        ];
    }

    /**
     * All shifts of today
     */
    public function getTodayShifts($areaFilter = null) {
        $today = date('Y-m-d');
        $year = (int)date('o'); // ISO year to match the ISO week
        $week = (int)date('W');

        if (!$this->isWeekReleased($year, $week)) {
            return [];
        }

        $sql = "SELECT id, name, color FROM areas WHERE 1=1";
        $params = [];

        if (is_array($areaFilter) && $areaFilter !== []) {
            $placeholders = str_repeat('?,', count($areaFilter) - 1) . '?';
            $sql .= " AND id IN ($placeholders)";
            $params = $areaFilter;
        }

        $sql .= " ORDER BY name";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $areas = $this->onlyReleased($stmt->fetchAll(PDO::FETCH_ASSOC), $year, $week);

        return $this->dayPlan($areas, $year, $week, $today);
    }

    /**
     * Shifts of a day per area with team and shift lead
     *
     * @param list<array{id: string, name: string, color: ?string}> $areas
     * @return list<array<string, mixed>> areas with their shifts, without empty areas
     */
    private function dayPlan(array $areas, int $year, int $week, string $date): array {
        if ($areas === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($areas), '?'));
        $stmt = $this->db->prepare("
            SELECT id, area_id, name, group_name, start_time, end_time, needs_lead, required_staff, group_id
            FROM shifts
            WHERE year = ? AND week = ? AND weekday = ? AND area_id IN ($placeholders)
            ORDER BY start_time
        ");
        $stmt->execute(array_merge([$year, $week, iso_weekday($date)], array_column($areas, 'id')));
        $shifts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $this->db->prepare("
            SELECT e.shift_id, e.as_lead, m.id, m.name
            FROM assignments e
            JOIN employees m ON m.id = e.employee_id
            WHERE e.date = ? AND e.year = ? AND e.week = ? AND m.active = 1 AND " . self::sqlPresent('e.date') . "
            ORDER BY m.name
        ");
        $stmt->execute([$date, $year, $week]);
        $team = [];
        $leads = [];
        $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($assignments as $e) {
            if ($e['as_lead']) {
                $leads[$e['shift_id']] ??= ['id' => $e['id'], 'short_name' => $this->shortenName($e['name'])];
            }
        }
        // A shift's lead does not count towards its team
        foreach ($assignments as $e) {
            if (!$e['as_lead'] && ($leads[$e['shift_id']]['id'] ?? null) !== $e['id']) {
                $team[$e['shift_id']][] = ['id' => $e['id'], 'short_name' => $this->shortenName($e['name'])];
            }
        }

        $byArea = [];
        foreach ($shifts as $shift) {
            $employees = $team[$shift['id']] ?? [];
            $byArea[$shift['area_id']][] = [
                'id' => $shift['id'],
                'name' => $shift['name'],
                'group_name' => $shift['group_name'] ?? null,
                'start_time' => $shift['start_time'],
                'end_time' => $shift['end_time'],
                'lead' => $shift['needs_lead'] ? ($leads[$shift['id']] ?? null) : null,
                'employees' => $employees,
                'required_staff' => (int)$shift['required_staff'],
                'assigned_count' => count($employees),
                'needs_lead' => (bool)$shift['needs_lead'],
                'group_id' => $shift['group_id']
            ];
        }

        $result = [];
        foreach ($areas as $area) {
            if (!empty($byArea[$area['id']])) {
                $result[] = [
                    'id' => $area['id'],
                    'name' => $area['name'],
                    'color' => $area['color'],
                    'shifts' => $byArea[$area['id']]
                ];
            }
        }
        return $result;
    }

    /**
     * Shifts of the whole week
     */
    public function getWeekShifts($areaFilter = null, $selectedWeek = null, $selectedYear = null) {
        $year = $selectedYear ?: (int)date('o'); // ISO year to match the ISO week
        $week = $selectedWeek ?: (int)date('W');

        $isReleased = $this->isWeekReleased($year, $week);

        $monday = new DateTime();
        $monday->setISODate($year, $week, 1);

        $sql = "SELECT id, name, color FROM areas WHERE 1=1";
        $params = [];

        if (is_array($areaFilter) && $areaFilter !== []) {
            $placeholders = str_repeat('?,', count($areaFilter) - 1) . '?';
            $sql .= " AND id IN ($placeholders)";
            $params = $areaFilter;
        }

        $sql .= " ORDER BY name";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $areas = $this->onlyReleased($stmt->fetchAll(PDO::FETCH_ASSOC), $year, $week);

        $result = [];

        // Each day of the week (1 = Monday to 7 = Sunday)
        for ($weekday = 1; $weekday <= 7; $weekday++) {
            $date = clone $monday;
            $date->modify('+' . ($weekday - 1) . ' days');
            $dateStr = $date->format('Y-m-d');
            $day = [
                'weekday' => $weekday,
                'weekday_name' => weekday_name($weekday),
                'date' => $dateStr,
                'date_short' => $date->format('d.m.'),
                'is_today' => $dateStr === date('Y-m-d'),
                'areas' => [],
                'is_released' => $isReleased
            ];

            if (!$isReleased) {
                $result[] = $day;
                continue;
            }

            $day['areas'] = $this->dayPlan($areas, $year, $week, $dateStr);

            $result[] = $day;
        }

        return $result;
    }

    /**
     * Employees of the areas (no filter: all) absent today, short names only.
     * The absence type (e.g. "sick") only if the display is set to show it.
     */
    public function getAbsentToday(?array $areaFilter = null, bool $withType = false) {
        $today = date('Y-m-d');
        [$inAreas, $params] = $this->employeesInAreas($areaFilter);

        $stmt = $this->db->prepare("
            SELECT DISTINCT m.name, at.name AS type_name, at.color
            FROM absences a
            JOIN employees m ON a.employee_id = m.id
            JOIN absence_types at ON a.type_id = at.id
            WHERE " . self::sqlAbsentFullDay($this->db->quote($today)) . "
            AND m.active = 1
            $inAreas
            ORDER BY m.name
        ");
        $stmt->execute($params);

        return array_map(fn($a) => $withType
            ? ['short_name' => $this->shortenName($a['name']), 'type_name' => $a['type_name'], 'color' => $a['color']]
            : ['short_name' => $this->shortenName($a['name'])],
            $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Today's birthdays of the areas (no filter: all), short names only
     * (no birth date, no age)
     */
    public function getBirthdaysToday(?array $areaFilter = null) {
        [$inAreas, $params] = $this->employeesInAreas($areaFilter);
        $stmt = $this->db->prepare("
            SELECT m.name
            FROM employees m
            WHERE m.active = 1
            AND m.birth_date IS NOT NULL
            AND strftime('%m-%d', m.birth_date) IN (?, ?)
            $inAreas
            ORDER BY m.name
        ");
        // People born on 29 Feb celebrate on 28 Feb in non-leap years
        $today = date('m-d');
        $alsoToday = ($today === '02-28' && !date('L')) ? '02-29' : $today;
        $stmt->execute(array_merge([$today, $alsoToday], $params));
        return array_map(fn($name) => ['short_name' => $this->shortenName($name)], $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * SQL condition "employee m belongs to one of the areas" (no filter: empty)
     *
     * @return array{0: string, 1: list<string>}
     */
    private function employeesInAreas(?array $areaFilter): array {
        if (!$areaFilter) {
            return ['', []];
        }
        return ['AND ' . EmployeeAreas::inAreasSql('m.id', count($areaFilter)), array_values($areaFilter)];
    }

    /**
     * SQL condition "message belongs to one of the areas"; messages without an
     * area apply to everyone (no filter: empty)
     *
     * @return array{0: string, 1: list<string>}
     */
    private function messagesInAreas(?array $areaFilter): array {
        if (!$areaFilter) {
            return ['', []];
        }
        $placeholders = implode(',', array_fill(0, count($areaFilter), '?'));
        return [" AND (area_id IS NULL OR area_id IN ($placeholders))", array_values($areaFilter)];
    }

    /**
     * Next public holiday within a year with the days until then, otherwise null.
     */
    public function getNextHoliday() {
        $today = date('Y-m-d');
        $holidays = (new PublicHolidayService($this->db))->inRange($today, date('Y-m-d', strtotime('+1 year')));
        $next = reset($holidays);
        if (!$next) {
            return null;
        }
        return [
            'date' => $next['date'],
            'name' => $next['name'],
            'days_until' => (new DateTime($next['date']))->diff(new DateTime($today))->days,
        ];
    }

    /**
     * Company holidays overlapping the displayed week
     */
    public function getCompanyHolidaysWeek($week = null, $year = null) {
        $week = $week ?: (int)date('W');
        $year = $year ?: (int)date('o'); // ISO year to match the ISO week

        $monday = new DateTime();
        $monday->setISODate($year, $week, 1);
        $sunday = clone $monday;
        $sunday->modify('+6 days');

        $from = $monday->format('Y-m-d');
        $to = $sunday->format('Y-m-d');

        $stmt = $this->db->prepare("
            SELECT label, start_date, end_date
            FROM company_holidays
            WHERE start_date <= ? AND end_date >= ?
            ORDER BY start_date
        ");
        $stmt->execute([$to, $from]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Notes for the display: week and day notes of the week and currently valid
     * announcements, each with "show on display". With an area filter only
     * entries without an area or for one of the areas.
     */
    public function getDisplayNotes($week = null, $year = null, ?array $areaFilter = null) {
        $week = $week ?: (int)date('W');
        $year = $year ?: (int)date('o'); // ISO year to match the ISO week

        $dto = new DateTime();
        $dto->setISODate($year, $week);
        $startDate = $dto->format('Y-m-d');
        $dto->modify('+6 days');
        $endDate = $dto->format('Y-m-d');

        $now = date('Y-m-d H:i:s');
        [$areaSql, $areaParams] = $this->messagesInAreas($areaFilter);

        $stmt = $this->db->prepare("
            SELECT id, kind, title, body, date, week, year, category, priority
            FROM messages
            WHERE active = 1
              AND show_on_display = 1
              AND (
                  (kind = 'day_note' AND date BETWEEN ? AND ?)
                  OR (kind = 'week_note' AND week = ? AND year = ?)
                  OR (kind = 'announcement'
                      AND (valid_from IS NULL OR REPLACE(valid_from, 'T', ' ') <= ?)
                      AND (valid_until IS NULL OR REPLACE(valid_until, 'T', ' ') >= ?))
              ){$areaSql}
            ORDER BY priority DESC, date ASC
        ");
        $stmt->execute(array_merge([$startDate, $endDate, $week, $year, $now, $now], $areaParams));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Next event of the areas (events without an area apply to everyone)
     */
    public function getNextEvent(?array $areaFilter = null) {
        $today = date('Y-m-d');
        [$areaSql, $areaParams] = $this->messagesInAreas($areaFilter);

        $stmt = $this->db->prepare("
            SELECT id, title, body, date, event_start_time, event_end_time, event_location
            FROM messages
            WHERE kind = 'event'
              AND active = 1
              AND show_on_display = 1
              AND date >= ?{$areaSql}
            ORDER BY date, event_start_time
            LIMIT 1
        ");
        $stmt->execute(array_merge([$today], $areaParams));
        $event = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($event) {
            $diff = (new DateTime($event['date']))->diff(new DateTime($today));
            $event['days_until'] = $diff->days;
        }

        return $event;
    }

    /**
     * Shortens a name (first name initial + full last name)
     * "Anna Müller" → "A. Müller"
     * "Dr. Erika Mustermann" → "Dr. E. Mustermann"
     */
    private function shortenName($fullName) {
        $parts = explode(' ', trim($fullName));

        if (count($parts) >= 2) {
            // Titles like "Dr.", "Prof."
            $title = '';
            if (preg_match('/^(Dr\.|Prof\.|Dr|Prof)$/i', $parts[0])) {
                $title = $parts[0] . ' ';
                array_shift($parts);
            }

            if (count($parts) >= 2) {
                $firstName = $parts[0];
                $lastName = end($parts);
                return $title . mb_substr($firstName, 0, 1) . '. ' . $lastName;
            } elseif (count($parts) === 1) {
                return $title . $parts[0];
            }
        }
        return $fullName;
    }
}
