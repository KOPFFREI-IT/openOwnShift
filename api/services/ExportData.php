<?php
/**
 * Data of a calendar week for the print views (exports/): days, areas, shifts
 * with breaks, assignments, notes, public and company holidays. What the user
 * may see is decided by ExportController and passed in here.
 */
final class ExportData {
    /** @var list<array{date: string, weekday: int, weekday_name: string, date_formatted: string}> */
    private array $days;
    /** @var array{singular: string, short: string, plural: string} */
    private array $leadLabels;

    /**
     * @param list<string>|null $onlyAreas areas the export is restricted to (null = all)
     * @param bool $beforeRelease shifts also in areas whose week is not released
     * @param array{0: string, 1: list<string>} $visibleNotes condition from MessageVisibility
     */
    public function __construct(
        private PDO $db,
        private int $year,
        private int $week,
        private ?array $onlyAreas,
        private bool $beforeRelease,
        private array $visibleNotes
    ) {
        $monday = (new DateTimeImmutable())->setISODate($year, $week);
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $date = $monday->modify("+$i days");
            $days[] = ['date' => $date->format('Y-m-d'), 'weekday' => $i + 1, 'weekday_name' => weekday_name($i + 1), 'date_formatted' => $date->format('d.m.Y')];
        }
        $this->days = $days;
        $this->leadLabels = lead_labels($db);
    }

    public function year(): int {
        return $this->year;
    }

    public function week(): int {
        return $this->week;
    }

    /** @return list<array{date: string, weekday: int, weekday_name: string, date_formatted: string}> Monday to Sunday */
    public function days(): array {
        return $this->days;
    }

    /** @return array{singular: string, short: string, plural: string} labels of the shift lead */
    public function leadLabels(): array {
        return $this->leadLabels;
    }

    public function from(): string {
        return $this->days[0]['date'];
    }

    public function to(): string {
        return $this->days[6]['date'];
    }

    /** SQL condition "area belongs to the export" on $column, with placeholder values */
    private function inExport(string $column): array {
        if ($this->onlyAreas === null) {
            return ['1 = 1', []];
        }
        if ($this->onlyAreas === []) {
            return ['0 = 1', []];
        }
        return ["$column IN (" . implode(',', array_fill(0, count($this->onlyAreas), '?')) . ")", $this->onlyAreas];
    }

    /** @return list<array<string, mixed>> areas of the export by name */
    public function areas(): array {
        [$condition, $values] = $this->inExport('id');
        $stmt = $this->db->prepare("SELECT id, name, color FROM areas WHERE $condition ORDER BY name");
        $stmt->execute($values);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Shifts of the week by start time, with breaks ("breaks", list of
     * start_time/end_time) and hours after breaks ("net_hours")
     *
     * @return list<array<string, mixed>>
     */
    public function shifts(): array {
        [$condition, $values] = $this->inExport('ws.area_id');
        $released = $this->beforeRelease ? '' : ' AND ' . WeekReleaseService::sqlReleased('ws.year', 'ws.week', 'ws.area_id');
        $stmt = $this->db->prepare("
            SELECT ws.* FROM shifts ws
            WHERE ws.year = ? AND ws.week = ? AND $condition$released
            ORDER BY ws.start_time, ws.group_id, ws.id
        ");
        $stmt->execute(array_merge([$this->year, $this->week], $values));
        $shifts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$shifts) {
            return [];
        }

        $stmt = $this->db->prepare("
            SELECT shift_id, start_time, end_time FROM shift_breaks
            WHERE shift_id IN (" . implode(',', array_fill(0, count($shifts), '?')) . ")
            ORDER BY start_time
        ");
        $stmt->execute(array_column($shifts, 'id'));
        $breaks = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $break) {
            $breaks[(string)$break['shift_id']][] = $break;
        }
        foreach ($shifts as &$shift) {
            $shift['breaks'] = $breaks[(string)$shift['id']] ?? [];
            $shift['net_hours'] = net_hours((float)$shift['hours'], break_minutes($shift['breaks']));
        }
        return $shifts;
    }

    /**
     * Assignments of the week: team and shift lead per day and shift. Whoever
     * leads a shift does not count towards its team.
     *
     * @return array{team: array<string, array<string, list<array{id: string, name: string}>>>,
     *               lead: array<string, array<string, array{id: string, name: string}>>}
     */
    public function assignments(): array {
        $stmt = $this->db->prepare("
            SELECT e.date, e.shift_id, e.as_lead, m.id, m.name
            FROM assignments e
            JOIN employees m ON m.id = e.employee_id
            WHERE e.date BETWEEN ? AND ?
            ORDER BY e.as_lead DESC, m.name
        ");
        $stmt->execute([$this->from(), $this->to()]);
        $team = [];
        $lead = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $shift = (string)$e['shift_id'];
            $person = ['id' => (string)$e['id'], 'name' => (string)$e['name']];
            if ($e['as_lead']) {
                $lead[$e['date']][$shift] ??= $person;
            } elseif (($lead[$e['date']][$shift]['id'] ?? null) !== $person['id']) {
                $team[$e['date']][$shift][] = $person;
            }
        }
        return ['team' => $team, 'lead' => $lead];
    }

    /**
     * Employees who get a page of their own: active ones and those planned in
     * the week
     *
     * @param array{0: string, 1: list<string>} $visible condition on the alias m
     * @return list<array<string, mixed>>
     */
    public function employees(array $visible): array {
        [$condition, $values] = $visible;
        $stmt = $this->db->prepare("
            SELECT m.* FROM employees m
            WHERE ($condition)
            AND (m.active = 1 OR EXISTS (SELECT 1 FROM assignments e WHERE e.employee_id = m.id AND e.date BETWEEN ? AND ?))
            ORDER BY m.name
        ");
        $stmt->execute(array_merge($values, [$this->from(), $this->to()]));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Day and week notes and events of the week the user may see, restricted
     * to messages without an area and the areas of the export
     *
     * @return list<array<string, mixed>>
     */
    public function notes(): array {
        [$visible, $visibleValues] = $this->visibleNotes;
        [$area, $areaValues] = $this->inExport('n.area_id');
        $stmt = $this->db->prepare("
            SELECT n.* FROM messages n
            WHERE n.active = 1
            AND (
                (n.kind = 'day_note' AND n.date BETWEEN ? AND ?)
                OR (n.kind = 'week_note' AND n.week = ? AND n.year = ?)
                OR (n.kind = 'event' AND n.date BETWEEN ? AND ?)
            )
            AND $visible
            AND (n.area_id IS NULL OR $area)
            ORDER BY n.kind, n.date, n.priority DESC
        ");
        $stmt->execute(array_merge(
            [$this->from(), $this->to(), $this->week, $this->year, $this->from(), $this->to()],
            $visibleValues,
            $areaValues
        ));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, array<string, mixed>> public holidays of the week by date */
    public function holidays(): array {
        return (new PublicHolidayService($this->db))->inRange($this->from(), $this->to());
    }

    /** @return array<string, string> label of the company holidays by date of the week */
    public function companyHolidays(): array {
        $stmt = $this->db->prepare("SELECT label, start_date, end_date FROM company_holidays WHERE start_date <= ? AND end_date >= ?");
        $stmt->execute([$this->to(), $this->from()]);
        $byDay = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $holiday) {
            foreach ($this->days as $day) {
                if ($day['date'] >= $holiday['start_date'] && $day['date'] <= $holiday['end_date']) {
                    $byDay[$day['date']] = $holiday['label'];
                }
            }
        }
        return $byDay;
    }
}
