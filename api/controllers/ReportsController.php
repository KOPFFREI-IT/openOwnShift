<?php
/**
 * ReportsController - monthly report and weekly targets for planning.
 * The calculation rules live in ReportService.
 */
class ReportsController extends BaseController {

    /**
     * GET /reports/week/{year}/{week}
     * Target hours of all active employees in the calendar week, after deducting
     * absences and public holidays. Basis of the hours display in planning.
     */
    public function getWeekTargets($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);

        [$year, $week] = $this->week($params['year'] ?? null, $params['week'] ?? null);
        $monday = (new DateTime())->setISODate($year, $week, 1);
        $sunday = (clone $monday)->modify('+6 days');

        $reportService = new ReportService($this->db);
        $target = $reportService->targetsForAllEmployees($monday->format('Y-m-d'), $sunday->format('Y-m-d'));
        // An area manager sees the targets of the employees in their areas
        if ($this->scope($user)->allowedAreas() !== null) {
            $bindings = [];
            $stmt = $this->db->prepare("SELECT m.id FROM employees m WHERE 1" . $this->scope($user)->employeeSql('m.id', $bindings));
            $stmt->execute($bindings);
            $target = array_intersect_key($target, array_flip($stmt->fetchAll(PDO::FETCH_COLUMN)));
        }
        return $this->ok($target);
    }

    /**
     * GET /reports/month?month=&year=&area_ids=
     * Statistics for the monthly report, the hours display and the auto planner.
     *
     * Per employee, actual and target hours are compared for the whole month
     * (all assignments against the contract hours after absences and public
     * holidays). The area filter selects which employees appear (those of the
     * areas and those assigned there) and which areas are evaluated. The totals
     * sum up the employees shown, so actual and target cover the same people.
     */
    public function getMonthReport($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES, t('reports.forbidden'));
        [$month, $year] = Input::month($this->query()->raw('month'), $this->query()->raw('year'));

        // Area filter (null = all); an area manager sees only their areas.
        // Deliberately raw: a list (area_ids[]=) or comma-separated text, list_from_query validates both
        $areaIds = list_from_query($this->query()->raw('area_ids'));
        if ($this->scope($user)->allowedAreas() !== null) {
            $areaIds = $this->scope($user)->areasInScope($areaIds);
        }

        $firstDay = sprintf('%04d-%02d-01', $year, $month);
        $lastDay = date('Y-m-t', strtotime($firstDay));
        $reportService = new ReportService($this->db);

        // Assignments in the month; team and lead of the same shift on the same day count once
        $stmt = $this->db->prepare("
            SELECT DISTINCT e.employee_id AS employee_id, e.date, ws.area_id, ws.hours, ws.id AS ws_id
            FROM assignments e
            JOIN shifts ws ON e.shift_id = ws.id
            WHERE e.date >= ? AND e.date <= ?
        ");
        $stmt->execute([$firstDay, $lastDay]);
        $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $breakMap = $reportService->getBreakHoursMap(array_column($assignments, 'ws_id'));
        foreach ($assignments as &$assignment) {
            $assignment['hours'] = $reportService->netHours((float)$assignment['hours'], $assignment['ws_id'], $breakMap);
        }
        unset($assignment);
        $inFilter = fn(array $e) => $areaIds === null || in_array((string)$e['area_id'], $areaIds, true);
        $filteredAssignments = array_values(array_filter($assignments, $inFilter));

        // Active employees, and inactive (or anonymized) ones with assignments or
        // effective absences in the month: they are calculated like active ones
        // and marked, so the totals match the area rows. With a filter those of
        // the areas and those assigned there.
        $bindings = [$firstDay, $lastDay, $lastDay, $firstDay];
        $stmt = $this->db->prepare("
            SELECT * FROM employees m
            WHERE (m.active = 1
                OR EXISTS (SELECT 1 FROM assignments e WHERE e.employee_id = m.id AND e.date >= ? AND e.date <= ?)
                OR EXISTS (SELECT 1 FROM absences a WHERE a.employee_id = m.id AND a.start_date <= ? AND a.end_date >= ?
                    AND " . AbsenceStatus::sqlEffective('a.status') . "))"
            . $this->scope($user)->employeeSql('m.id', $bindings) . " ORDER BY name");
        $stmt->execute($bindings);
        $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($areaIds !== null) {
            $assigned = array_flip(array_map('strval', array_column($filteredAssignments, 'employee_id')));
            $areasByEmployee = EmployeeAreas::all($this->db);
            $employees = array_values(array_filter($employees, fn(array $employee) => isset($assigned[(string)$employee['id']])
                || array_intersect($areasByEmployee[$employee['id']] ?? [], $areaIds)));
        }

        // Effective absences of the employees shown
        $absences = [];
        if ($employees) {
            $ids = array_column($employees, 'id');
            $stmt = $this->db->prepare("
                SELECT a.*, t.name AS type_name
                FROM absences a
                LEFT JOIN absence_types t ON t.id = a.type_id
                WHERE a.start_date <= ? AND a.end_date >= ?
                AND " . AbsenceStatus::sqlEffective('a.status') . "
                AND a.employee_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
            ");
            $stmt->execute(array_merge([$lastDay, $firstDay], $ids));
            $absences = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $stats = [
            'month' => $month,
            'year' => $year,
            'days_in_month' => (int)date('t', strtotime($firstDay)),
            'total_actual_hours' => 0,
            'total_target_hours' => 0,
            // Assignments (people per shift and day), shown as "Zuweisungen gesamt"
            'total_shifts' => count($filteredAssignments),
            'target_positions' => 0,
            'employees' => [],
            'areas' => [],
            // Days per absence type (name => days) and in total
            'absences' => ['by_type' => [], 'total' => 0],
            'filter_area_ids' => $areaIds,
        ];

        // Absence days per type (working days, as in leave administration)
        $absencesByEmployee = [];
        foreach ($absences as $absence) {
            $absencesByEmployee[$absence['employee_id']][] = $absence;
            $days = $reportService->absenceDaysInPeriod($absence, $firstDay, $lastDay);
            if ($days > 0) {
                $type = $absence['type_name'] ?? $absence['type_id'];
                $stats['absences']['by_type'][$type] = ($stats['absences']['by_type'][$type] ?? 0) + $days;
                $stats['absences']['total'] += $days;
            }
        }

        // Actual and target per employee over the whole month
        $actualByEmployee = [];
        $shiftsByEmployee = [];
        foreach ($assignments as $assignment) {
            $id = (string)$assignment['employee_id'];
            $actualByEmployee[$id] = ($actualByEmployee[$id] ?? 0) + $assignment['hours'];
            $shiftsByEmployee[$id] = ($shiftsByEmployee[$id] ?? 0) + 1;
        }
        foreach ($employees as $employee) {
            $id = (string)$employee['id'];
            $target = $reportService->targetInPeriod($employee, $firstDay, $lastDay, $absencesByEmployee[$employee['id']] ?? []);
            $actual = $actualByEmployee[$id] ?? 0;
            $stats['total_actual_hours'] += $actual;
            $stats['total_target_hours'] += $target['target'];
            $stats['employees'][] = [
                'id' => $employee['id'],
                'name' => $employee['name'],
                'active' => (bool)$employee['active'],
                'actual_hours' => $actual,
                'target_hours' => $target['target'],
                'contract_hours' => $target['contract_hours'],
                'working_day_count' => $target['working_day_count'],
                'hours_per_day' => $target['hours_per_day'],
                'absence_hours' => $target['absence_hours'],
                'shift_count' => $shiftsByEmployee[$id] ?? 0,
                'utilization_percent' => $target['target'] > 0 ? round($actual / $target['target'] * 100, 1) : 0,
            ];
        }

        // Areas: actual from the assignments in the area, target from the required
        // shift hours (positions including the lead, net); shift_count counts
        // the shifts in the month
        $emptyArea = fn($id) => ['id' => $id, 'name' => '', 'actual_hours' => 0, 'target_hours' => 0, 'shift_count' => 0];
        foreach ($filteredAssignments as $assignment) {
            $stats['areas'][$assignment['area_id']] ??= $emptyArea($assignment['area_id']);
            $stats['areas'][$assignment['area_id']]['actual_hours'] += $assignment['hours'];
        }
        $shifts = $reportService->loadShiftsForWeeks(
            $reportService->getIsoWeeksInPeriod($firstDay, $lastDay), $areaIds
        );
        $breakMap = $reportService->getBreakHoursMap(array_column($shifts, 'id'));
        foreach ($shifts as $ws) {
            $date = (new DateTime())->setISODate((int)$ws['year'], (int)$ws['week'], (int)$ws['weekday'])->format('Y-m-d');
            if ($date < $firstDay || $date > $lastDay) {
                continue;
            }
            $positions = (int)$ws['required_staff'] + ($ws['needs_lead'] ? 1 : 0);
            $stats['areas'][$ws['area_id']] ??= $emptyArea($ws['area_id']);
            $stats['areas'][$ws['area_id']]['target_hours'] += $positions * $reportService->netHours((float)$ws['hours'], $ws['id'], $breakMap);
            $stats['areas'][$ws['area_id']]['shift_count']++;
            $stats['target_positions'] += $positions;
        }

        $bindings = [];
        $stmt = $this->db->prepare("SELECT id, name FROM areas WHERE 1" . $this->scope($user)->areaSql('id', $bindings));
        $stmt->execute($bindings);
        $names = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $stats['areas'] = array_values(array_filter($stats['areas'], fn($b) => isset($names[$b['id']])));
        foreach ($stats['areas'] as &$area) {
            $area['name'] = $names[$area['id']];
            $area['utilization_percent'] = $area['target_hours'] > 0 ? round($area['actual_hours'] / $area['target_hours'] * 100, 1) : 0;
        }
        unset($area);

        // Staffing rate: filled positions against required ones (including the lead)
        $stats['filled_positions'] = count($filteredAssignments);
        $stats['staffing_percent'] = $stats['target_positions'] > 0
            ? round($stats['filled_positions'] / $stats['target_positions'] * 100, 1)
            : 0;

        $byUtilization = fn($a, $b) => $b['utilization_percent'] <=> $a['utilization_percent'];
        usort($stats['employees'], $byUtilization);
        usort($stats['areas'], $byUtilization);
        $stats['total_utilization_percent'] = $stats['total_target_hours'] > 0
            ? round($stats['total_actual_hours'] / $stats['total_target_hours'] * 100, 1)
            : 0;

        return $this->ok($stats);
    }
}
