<?php
/**
 * Endpoints of the employee portal (portal/*): own shifts, absences,
 * availability rules, profile, team schedule and monthly hours. Each endpoint
 * only returns data of the logged-in employee or released weeks.
 */
class PortalController extends BaseController {

    /**
     * Portal settings show_colleagues/show_lead: the privacy setting applies
     * not only to the ICS feed but also to the portal.
     */
    private function getPortalDisplaySettings(): array {
        $portal = Settings::all($this->db, 'portal');
        return ['colleagues' => $portal['show_colleagues'] === '1', 'lead' => $portal['show_lead'] === '1'];
    }

    /**
     * Areas of the employee and the shifts of the week they are assigned to.
     *
     * @return array{areas: list<string>, shifts: list<string>}
     */
    private function ownAreasAndShifts(string $employeeId, int $year, int $week): array {
        $areas = EmployeeAreas::of($this->db, $employeeId);
        $stmt = $this->db->prepare("
            SELECT DISTINCT shift_id FROM assignments WHERE employee_id = :employee AND year = :year AND week = :week
        ");
        $stmt->execute([':employee' => $employeeId, ':year' => $year, ':week' => $week]);
        return ['areas' => $areas, 'shifts' => array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN))];
    }

    /**
     * Adds colleagues (active employees in the team, without oneself) and the
     * shift lead to the own shifts. For shift groups, colleagues and lead of the
     * other variants on the same day are added (other_variants) as far as
     * their area is released.
     */
    private function addColleaguesAndLead(array &$shifts, string $self, int $year, int $week): void {
        $stmt = $this->db->prepare("
            SELECT e.shift_id, e.date, e.as_lead, e.employee_id, m.name
            FROM assignments e
            JOIN employees m ON m.id = e.employee_id
            WHERE e.year = ? AND e.week = ? AND m.active = 1
            ORDER BY m.name
        ");
        $stmt->execute([$year, $week]);
        $team = [];
        $leads = [];
        $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($assignments as $e) {
            if ($e['as_lead']) {
                $leads[$e['shift_id'] . '|' . $e['date']] ??= ['id' => $e['employee_id'], 'name' => $e['name']];
            }
        }
        // A shift's lead does not count towards its team
        foreach ($assignments as $e) {
            $key = $e['shift_id'] . '|' . $e['date'];
            if (!$e['as_lead'] && ($leads[$key]['id'] ?? null) !== $e['employee_id']) {
                $team[$key][$e['employee_id']] = $e['name'];
            }
        }

        $stmt = $this->db->prepare("
            SELECT ws.id, ws.group_id, ws.name, ws.start_time, ws.end_time FROM shifts ws
            WHERE ws.year = ? AND ws.week = ? AND ws.group_id IS NOT NULL
            AND " . WeekReleaseService::sqlReleased('ws.year', 'ws.week', 'ws.area_id') . "
            ORDER BY ws.start_time
        ");
        $stmt->execute([$year, $week]);
        $groups = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $variant) {
            $groups[$variant['group_id']][] = $variant;
        }

        $withoutSelf = fn(array $names) => array_values(array_diff_key($names, [$self => true]));
        foreach ($shifts as &$shift) {
            $key = $shift['shift_id'] . '|' . $shift['date'];
            $shift['colleagues'] = $withoutSelf($team[$key] ?? []);
            $shift['lead_name'] = $leads[$key]['name'] ?? null;
            if (empty($shift['group_id'])) {
                continue;
            }
            $shift['other_variants'] = [];
            foreach ($groups[$shift['group_id']] ?? [] as $variant) {
                if ((string)$variant['id'] === (string)$shift['shift_id']) {
                    continue;
                }
                $variantKey = $variant['id'] . '|' . $shift['date'];
                $shift['other_variants'][] = [
                    'name' => $variant['name'],
                    'start_time' => $variant['start_time'],
                    'end_time' => $variant['end_time'],
                    'lead' => $leads[$variantKey]['name'] ?? null,
                    'employees' => array_values($team[$variantKey] ?? [])
                ];
                // Without an own lead, the lead of another variant applies
                $shift['lead_name'] ??= $leads[$variantKey]['name'] ?? null;
                $shift['colleagues'] = array_values(array_unique(array_merge($shift['colleagues'], $withoutSelf($team[$variantKey] ?? []))));
            }
        }
        unset($shift);
    }

    /**
     * GET /portal/shifts
     * Own shifts of a week (only if the week is released)
     */
    public function getOwnShifts($params = []): ApiResponse {
        $user = $this->requireAuth();
        
        if (!$user['employee_id']) {
            $this->fail(t('common.no_employee'), 400);
        }
        
        [$year, $week] = $this->week($this->query()->raw('year'), $this->query()->raw('week'));

        // Employees only see shifts once the week is released for their area
        $isReleased = (new WeekReleaseService($this->db))->isReleasedAnywhere($year, $week);
        
        $shifts = [];
        
        if ($isReleased) {
            $stmt = $this->db->prepare("
                SELECT 
                    d.date,
                    ws.id as shift_id,
                    ws.weekday,
                    ws.name,
                    ws.start_time,
                    ws.end_time,
                    ws.hours,
                    ws.group_id,
                    ws.group_name,
                    b.name as area_name,
                    MAX(d.as_lead) as as_lead
                -- Assigned in the team or as shift lead (as in the calendar feed)
                FROM assignments d
                JOIN shifts ws ON d.shift_id = ws.id
                JOIN areas b ON ws.area_id = b.id
                WHERE d.employee_id = :employee_id
                AND d.year = :year
                AND d.week = :week
                AND " . WeekReleaseService::sqlReleased('d.year', 'd.week', 'ws.area_id') . "
                GROUP BY d.date, ws.id
                ORDER BY d.date, ws.start_time
            ");
            $stmt->execute([
                ':employee_id' => $user['employee_id'],
                ':year' => $year,
                ':week' => $week
            ]);
            $shifts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
            $this->addColleaguesAndLead($shifts, $user['employee_id'], $year, $week);
        }

        // Apply the privacy settings of the calendar feed in the portal too:
        // with "show colleagues"/"show lead" off, the names are removed.
        $show = $this->getPortalDisplaySettings();
        if (!$show['colleagues'] || !$show['lead']) {
            foreach ($shifts as &$shift) {
                if (!$show['colleagues']) {
                    $shift['colleagues'] = [];
                }
                if (!$show['lead']) {
                    $shift['lead_name'] = null;
                }
                if (!empty($shift['other_variants'])) {
                    foreach ($shift['other_variants'] as &$ov) {
                        if (!$show['colleagues']) $ov['employees'] = [];
                        if (!$show['lead']) $ov['lead'] = null;
                    }
                    unset($ov);
                }
            }
            unset($shift);
        }

        $dto = new DateTime();
        $dto->setISODate($year, $week);
        $weekStart = clone $dto;
        $weekEnd = clone $dto;
        $weekEnd->modify('+6 days');

        // Net weekly hours (breaks deducted) as in the monthly report
        $reports = new ReportService($this->db);
        $breakMap = $reports->getBreakHoursMap(array_column($shifts, 'shift_id'));
        $totalHours = 0.0;
        foreach ($shifts as &$shift) {
            $net = $reports->netHours(floatval($shift['hours'] ?? 0), $shift['shift_id'], $breakMap);
            $shift['net_hours'] = $net;
            $totalHours += $net;
        }
        unset($shift);

        $response = [
            'year' => intval($year),
            'week' => intval($week),
            'week_start' => $weekStart->format('Y-m-d'),
            'week_end' => $weekEnd->format('Y-m-d'),
            'shifts' => $shifts,
            'total_hours' => $totalHours,
            'is_released' => $isReleased
        ];
        
        return $this->ok($response);
    }
    
    /**
     * GET /portal/absences
     * Own absences
     */
    public function getOwnAbsences($params = []): ApiResponse {
        $user = $this->requireAuth();
        
        if (!$user['employee_id']) {
            $this->fail(t('common.no_employee'), 400);
        }
        
        // Effective and pending absences: no longer show rejected/cancelled ones;
        // 'requested'/'cancel_requested' come with their status for the badge.
        $statusFilter = AbsenceStatus::sqlEffectiveOrOpen();
        $stmt = $this->db->prepare("
            SELECT 
                a.id,
                a.start_date,
                a.end_date,
                a.note,
                a.status,
                t.name as type_name,
                t.color as type_color
            FROM absences a
            JOIN absence_types t ON a.type_id = t.id
            WHERE a.employee_id = :employee_id
            AND a.end_date >= :today
            AND {$statusFilter}
            ORDER BY a.start_date
        ");
        // Today in local time (date('now') in SQLite would be UTC)
        $stmt->execute([':employee_id' => $user['employee_id'], ':today' => date('Y-m-d')]);
        $absences = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        return $this->ok($absences);
    }
    
    /**
     * GET /portal/profile
     * Own employee profile
     */
    public function getOwnProfile($params = []): ApiResponse {
        $user = $this->requireAuth();

        if (!$user['employee_id']) {
            $this->fail(t('common.no_employee'), 400);
        }

        $stmt = $this->db->prepare("
            SELECT
                m.id,
                m.name,
                m.weekly_hours,
                m.email,
                m.can_lead,
                m.work_days,
                m.work_days_strict,
                (SELECT GROUP_CONCAT(name, ', ') FROM (
                    SELECT b.name FROM employee_areas ea JOIN areas b ON b.id = ea.area_id
                    WHERE ea.employee_id = m.id ORDER BY ea.id
                )) as area_names
            FROM employees m
            WHERE m.id = :id
        ");
        $stmt->execute([':id' => $user['employee_id']]);
        $profile = $stmt->fetch(PDO::FETCH_ASSOC);

        $profile['work_days'] = weekdays_of($profile['work_days']) ?: null; // null: no restriction, all days
        $profile['work_days_strict'] = (bool)($profile['work_days_strict'] ?? 1);

        return $this->ok($profile);
    }
    
    /**
     * GET /portal/availability-rules
     * Own availability rules (active and currently valid)
     */
    public function getOwnAvailabilityRules($params = []): ApiResponse {
        $user = $this->requireAuth();

        if (!$user['employee_id']) {
            $this->fail(t('common.no_employee'), 400);
        }

        $today = date('Y-m-d');

        // Only active rules within their validity period, hard rules first
        $stmt = $this->db->prepare("
            SELECT
                id,
                kind,
                weekdays,
                start_time,
                end_time,
                strictness,
                only_available,
                description,
                valid_from,
                valid_until
            FROM availability_rules
            WHERE employee_id = :id
              AND active = 1
              AND (valid_from IS NULL OR valid_from <= :today)
              AND (valid_until IS NULL OR valid_until >= :today)
            ORDER BY strictness = 'hard' DESC, id ASC
        ");
        $stmt->execute([':id' => $user['employee_id'], ':today' => $today]);

        $rules = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rules as &$rule) {
            // Weekdays as readable abbreviations
            if (!empty($rule['weekdays'])) {
                $days = array_map(fn($t) => weekday_short_name((int)trim($t)) ?: $t, explode(',', $rule['weekdays']));
                $rule['weekdays_display'] = implode(', ', $days);
            } else {
                $rule['weekdays_display'] = '';
            }

            $rule['only_available'] = (bool)$rule['only_available'];
        }

        return $this->ok($rules);
    }

    /**
     * PUT /portal/profile {"email": "...", "password": "..."}
     * Change the own email address; it also applies to the account. Password
     * resets and invitations go to it, hence only with the password.
     */
    public function updateOwnProfile($params = []): ApiResponse {
        $user = $this->requireAuth();
        $employeeId = $this->scope($user)->ownEmployeeId();
        // An explicit null clears the address; without the field nothing changes
        if (!$this->body()->given('email')) {
            return $this->ok();
        }
        $email = $this->body()->stringOrNull('email');

        if ($this->auth->passwordAttemptsExceeded($user)) {
            $this->fail(t('common.too_many_attempts'), 429);
        }
        $stmt = $this->db->prepare("SELECT password_hash FROM users WHERE id = ?");
        $stmt->execute([$user['id']]);
        $password = $this->body()->string('password');
        if (!password_verify($password, (string)$stmt->fetchColumn())) {
            $this->auth->recordFailedAttempt('passwort:' . $user['id'], false);
            $this->fail(t('portal.password_confirm_required'), 403);
        }
        $this->auth->clearFailedAttempts('passwort:' . $user['id'], false);

        $this->checked(fn() => (new AccountService($this->db))->setEmail($employeeId, null, $email));
        $this->auditLog('employee_update_self', 'employee', $employeeId, null, null, ['email' => $email]);
        return $this->ok();
    }
    
    /**
     * GET /portal/schedule
     * Full schedule of a week (only if released) for the employee portal
     */
    public function getSchedule($params = []): ApiResponse {
        $user = $this->requireAuth();

        if (!$user['employee_id']) {
            $this->fail(t('common.no_employee'), 400);
        }

        [$year, $week] = $this->week($this->query()->raw('year'), $this->query()->raw('week'));

        // Released for at least one area? Only released areas are shown.
        $released = (new WeekReleaseService($this->db))->status($year, $week);
        $isReleased = $released !== [];

        $dto = new DateTime();
        $dto->setISODate($year, $week);
        $weekStart = clone $dto;
        $weekEnd = clone $dto;
        $weekEnd->modify('+6 days');

        $dates = [];
        $dateCopy = clone $weekStart;
        for ($i = 0; $i < 7; $i++) {
            $dates[] = [
                'date' => $dateCopy->format('Y-m-d'),
                'weekday_name' => weekday_name($i + 1),
                'weekday' => $i + 1,
                'date_short' => $dateCopy->format('d.m.')
            ];
            $dateCopy->modify('+1 day');
        }

        if (!$isReleased) {
            return $this->ok([
                'year' => intval($year),
                'week' => intval($week),
                'week_start' => $weekStart->format('Y-m-d'),
                'week_end' => $weekEnd->format('Y-m-d'),
                'dates' => $dates,
                'is_released' => false,
                'areas' => [],
                'shifts_by_day' => []
            ]);
        }

        $areasStmt = $this->db->query("SELECT id, name, color FROM areas ORDER BY name");
        $areas = array_values(array_filter(
            $areasStmt->fetchAll(PDO::FETCH_ASSOC),
            fn(array $b) => isset($released[$b['id']])
        ));
        $areaIndex = [];
        foreach ($areas as $b) {
            $areaIndex[$b['id']] = $b;
        }

        // Template-first: ALL shifts of this week (including unstaffed ones)
        $wsStmt = $this->db->prepare("
            SELECT
                ws.id, ws.name, ws.weekday, ws.start_time, ws.end_time,
                ws.hours, ws.area_id, ws.required_staff, ws.needs_lead,
                ws.group_id, ws.group_name
            FROM shifts ws
            WHERE ws.year = :year AND ws.week = :week
            AND " . WeekReleaseService::sqlReleased('ws.year', 'ws.week', 'ws.area_id') . "
            ORDER BY ws.start_time
        ");
        $wsStmt->execute([':year' => $year, ':week' => $week]);
        $allShifts = $wsStmt->fetchAll(PDO::FETCH_ASSOC);

        // Setting "own areas only": shifts of the own areas and those the
        // employee is assigned to
        if ((new CalendarService($this->db))->settings()['plan_visibility'] === 'own_areas') {
            $visible = $this->ownAreasAndShifts($user['employee_id'], $year, $week);
            $allShifts = array_values(array_filter(
                $allShifts,
                fn(array $ws) => in_array((string)$ws['area_id'], $visible['areas'], true)
                    || in_array((string)$ws['id'], $visible['shifts'], true)
            ));
            $areas = array_values(array_filter(
                $areas,
                fn(array $b) => in_array((string)$b['id'], array_map(fn($ws) => (string)$ws['area_id'], $allShifts), true)
                    || in_array((string)$b['id'], $visible['areas'], true)
            ));
        }

        // Team and shift lead per day and shift
        $assignmentStmt = $this->db->prepare("
            SELECT e.date, e.shift_id, e.as_lead, e.employee_id AS employee_id,
                   m.name AS employee_name, m.can_lead
            FROM assignments e
            JOIN employees m ON e.employee_id = m.id
            WHERE e.year = :year AND e.week = :week AND m.active = 1
        ");
        $assignmentStmt->execute([':year' => $year, ':week' => $week]);
        $assignIndex = [];
        $leadsIndex = [];
        foreach ($assignmentStmt->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $key = $e['date'] . '_' . $e['shift_id'];
            if ($e['as_lead']) {
                $leadsIndex[$key] = $e['employee_name'];
            } else {
                $assignIndex[$key][] = $e;
            }
        }

        // Weekday -> date
        $weekdayToDate = [];
        foreach ($dates as $dateInfo) {
            $weekdayToDate[$dateInfo['weekday']] = $dateInfo['date'];
        }

        $shiftsByDay = [];
        foreach ($dates as $dateInfo) {
            $date = $dateInfo['date'];
            $shiftsByDay[$date] = [
                'date' => $date,
                'weekday_name' => $dateInfo['weekday_name'],
                'date_short' => $dateInfo['date_short'],
                'areas' => []
            ];
        }

        $currentUserId = $user['employee_id'];
        // Apply the privacy settings here too
        $show = $this->getPortalDisplaySettings();

        foreach ($allShifts as $ws) {
            $date = $weekdayToDate[(int)$ws['weekday']] ?? null;
            if (!$date) continue;

            $areaId = $ws['area_id'];
            if (!isset($areaIndex[$areaId])) continue;

            $areaData = $areaIndex[$areaId];
            $shiftId = $ws['id'];
            // Lead and team are stored per day and shift
            $assignmentKey = $date . '_' . $shiftId;

            // With colleagues hidden, keep only the own entry
            $employees = [];
            if (isset($assignIndex[$assignmentKey])) {
                foreach ($assignIndex[$assignmentKey] as $a) {
                    $isOwn = ($a['employee_id'] === $currentUserId);
                    if (!$show['colleagues'] && !$isOwn) {
                        continue;
                    }
                    $employees[] = [
                        'id' => $a['employee_id'],
                        'name' => $a['employee_name'],
                        'can_lead' => (bool)$a['can_lead'],
                        'is_own' => $isOwn
                    ];
                }
                usort($employees, function($a, $b) {
                    if ($a['is_own'] !== $b['is_own']) return $b['is_own'] ? 1 : -1;
                    if ($a['can_lead'] !== $b['can_lead']) return $b['can_lead'] ? 1 : -1;
                    return strcmp($a['name'], $b['name']);
                });
            }

            if (!isset($shiftsByDay[$date]['areas'][$areaId])) {
                $shiftsByDay[$date]['areas'][$areaId] = [
                    'id' => $areaId,
                    'name' => $areaData['name'],
                    'color' => $areaData['color'],
                    'shifts' => []
                ];
            }

            $shiftsByDay[$date]['areas'][$areaId]['shifts'][] = [
                'shift_id' => $shiftId,
                'shift_name' => $ws['name'],
                'start_time' => $ws['start_time'],
                'end_time' => $ws['end_time'],
                'hours' => $ws['hours'],
                'required_staff' => (int)$ws['required_staff'],
                'needs_lead' => (bool)$ws['needs_lead'],
                'group_id' => $ws['group_id'] ?? null,
                'group_name' => $ws['group_name'] ?? null,
                'lead' => $show['lead'] ? ($leadsIndex[$assignmentKey] ?? null) : null,
                'employees' => $employees
            ];
        }

        // Areas as a list, sorted by name, shifts sorted by time
        foreach ($shiftsByDay as &$day) {
            $dayAreas = array_values($day['areas']);
            usort($dayAreas, function($a, $b) {
                return strcmp($a['name'], $b['name']);
            });
            foreach ($dayAreas as &$area) {
                usort($area['shifts'], function($a, $b) {
                    return strcmp($a['start_time'], $b['start_time']);
                });
            }
            $day['areas'] = $dayAreas;
        }

        return $this->ok([
            'year' => intval($year),
            'week' => intval($week),
            'week_start' => $weekStart->format('Y-m-d'),
            'week_end' => $weekEnd->format('Y-m-d'),
            'dates' => $dates,
            'is_released' => true,
            'areas' => $areas,
            'shifts_by_day' => array_values($shiftsByDay)
        ]);
    }

    /**
     * GET /portal/monthly-stats
     * Monthly hours of the logged-in employee
     */
    public function getMonthlyStats($params = []): ApiResponse {
        $user = $this->requireAuth();

        if (!$user['employee_id']) {
            $this->fail(t('common.no_employee'), 400);
        }

        $employeeId = $user['employee_id'];
        [$month, $year] = Input::month($this->query()->raw('month'), $this->query()->raw('year'));

        $stmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$employee) {
            $this->fail(t('common.employee_not_found'), 404);
        }

        // Same calculation model as the monthly report
        $reports = new ReportService($this->db);

        $contractHoursWeek = $reports->getWeeklyHours($employee);
        $daysInMonth = (int)date('t', strtotime("$year-$month-01"));
        $firstDay = sprintf('%04d-%02d-01', $year, $month);
        $lastDay = sprintf('%04d-%02d-%02d', $year, $month, $daysInMonth);

        // Target as in the admin monthly report (ReportService::targetInPeriod)
        $absenceStmt = $this->db->prepare("
            SELECT * FROM absences
            WHERE employee_id = ? AND start_date <= ? AND end_date >= ?
            AND " . AbsenceStatus::sqlEffective('status')
        );
        $absenceStmt->execute([$employeeId, $lastDay, $firstDay]);
        $target = $reports->targetInPeriod(
            $employee,
            $firstDay,
            $lastDay,
            $absenceStmt->fetchAll(\PDO::FETCH_ASSOC)
        );
        $contractHoursMonth = $target['contract_hours'];
        $absenceHours = $target['absence_hours'];
        $holidayHours = $target['holiday_hours'];
        $targetHours = $target['target'];

        // Actual hours from the schedule: net (breaks deducted), team and lead on
        // the same shift on the same day only once, as in the admin monthly report
        $actualStmt = $this->db->prepare("
            SELECT DISTINCT e.date, ws.id AS ws_id, ws.hours
            FROM assignments e
            JOIN shifts ws ON e.shift_id = ws.id
            WHERE e.employee_id = ? AND e.date >= ? AND e.date <= ?
            -- only released weeks count (like getOwnShifts/getSchedule),
            -- otherwise draft hours could be read in advance
            AND " . WeekReleaseService::sqlReleased('e.year', 'e.week', 'ws.area_id') . "
        ");
        $actualStmt->execute([$employeeId, $firstDay, $lastDay]);
        $assignments = $actualStmt->fetchAll(\PDO::FETCH_ASSOC);
        $breakMap = $reports->getBreakHoursMap(array_column($assignments, 'ws_id'));

        $actualHours = 0.0;
        foreach ($assignments as $z) {
            $actualHours += $reports->netHours(floatval($z['hours'] ?? 0), $z['ws_id'], $breakMap);
        }

        $utilization = $targetHours > 0
            ? ($actualHours / $targetHours) * 100
            : 0;

        return $this->ok([
            'employee_id' => $employeeId,
            'month' => $month,
            'year' => $year,
            'days_in_month' => $daysInMonth,
            'actual_hours' => $actualHours,
            'target_hours' => $targetHours,
            'contract_hours' => $contractHoursMonth,
            'working_day_count' => $target['working_day_count'],
            'hours_per_day' => $target['hours_per_day'],
            'contract_hours_week' => $contractHoursWeek,
            'absence_hours' => $absenceHours,
            'holiday_hours' => $holidayHours,
            'utilization_percent' => round($utilization, 1)
        ]);
    }
}
