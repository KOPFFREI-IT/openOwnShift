<?php
/**
 * Assignments in the schedule (team and lead) and week information
 */
class AssignmentsController extends BaseController {

    /**
     * SQL condition " AND shift_id IN (shifts of the own areas)" for an area
     * manager, empty for admin and planner.
     */
    private function shiftsSql(array $user, array &$params, string $column = 'shift_id'): string {
        $innerParams = [];
        $condition = $this->scope($user)->areaSql('area_id', $innerParams);
        if ($condition === '') {
            return '';
        }
        array_push($params, ...$innerParams);
        return " AND {$column} IN (SELECT id FROM shifts WHERE 1{$condition})";
    }

    /**
     * Year and week as numbers; 400 if they are missing (there is no default
     * of the current week here) or the week does not exist
     *
     * @return array{0: int, 1: int}
     */
    private function requiredWeek(mixed $year, mixed $week): array {
        if ($year === null || $year === '' || $week === null || $week === '') {
            $this->fail(t('shifts.week_required'), 400);
        }
        return $this->week($year, $week);
    }

    /**
     * Fields of an assignment from the input: week, person ($personField),
     * shift and date; 400 if something is missing or invalid
     *
     * @return array{0: int, 1: int, 2: string, 3: string, 4: string} year, week, person, shift, date
     */
    private function assignmentFromInput(string $personField): array {
        $input = $this->body();
        $person = $input->string($personField);
        $shift = $input->string('shift_id');
        $date = $input->date('date');
        if ($person === '' || $shift === '' || $date === null) {
            $this->fail(t('assignments.fields_required', ['field' => $personField]), 400);
        }
        [$year, $week] = $this->requiredWeek($input->raw('year'), $input->raw('week'));
        return [$year, $week, $person, $shift, $date];
    }

    /**
     * Name and status of the employees, also deactivated and anonymized ones
     * (for assigned employees who are no longer in the employee list)
     *
     * @param list<string> $ids
     * @return array<string, array{name: string, active: bool, anonymized: bool}>
     */
    private function employeeInfo(array $ids): array {
        if (!$ids) {
            return [];
        }
        $stmt = $this->db->prepare("SELECT id, name, active, anonymized FROM employees WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $stmt->execute($ids);
        $info = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $employee) {
            $info[$employee['id']] = ['name' => $employee['name'], 'active' => (bool)$employee['active'], 'anonymized' => (bool)$employee['anonymized']];
        }
        return $info;
    }

    /**
     * GET /assignments/{year}/{week}
     * Team assignments of a week
     */
    public function list($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        [$year, $week] = $this->requiredWeek($params['year'] ?? null, $params['week'] ?? null);

        $sqlParams = [$year, $week];
        $stmt = $this->db->prepare("SELECT id, employee_id, shift_id, date FROM assignments WHERE as_lead = 0 AND year = ? AND week = ?"
            . $this->shiftsSql($user, $sqlParams) . " ORDER BY id");
        $stmt->execute($sqlParams);

        // The id gives the order of assignment (places of a shift)
        $schedule = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $schedule[$row['employee_id']][] = ['id' => (int)$row['id'], 'shift_id' => $row['shift_id'], 'date' => $row['date']];
        }

        return $this->ok([
            'assignments' => empty($schedule) ? new stdClass() : $schedule,
            'employees' => $this->employeeInfo(array_map('strval', array_keys($schedule))),
        ]);
    }

    /**
     * GET /weeks/current
     */
    public function getCurrentWeek($params = []): ApiResponse {
        $now = new DateTime();
        // ISO year of the ISO week: at the turn of the year the calendar year differs (01.01.2027 = week 53/2026)
        return $this->ok([
            'year' => (int)$now->format('o'),
            'week' => (int)$now->format('W')
        ]);
    }

    /**
     * GET /weeks/{year}/{week}
     * Week with its dates
     */
    public function getWeek($params = []): ApiResponse {
        [$year, $week] = $this->requiredWeek($params['year'] ?? null, $params['week'] ?? null);

        $date = (new DateTime())->setISODate($year, $week);
        $dates = [];
        for ($i = 0; $i < 7; $i++) {
            $dates[] = [
                'date' => $date->format('Y-m-d'),
                'weekday' => $i + 1,
                'weekday_name' => weekday_name($i + 1),
                'date_short' => $date->format('d.m.')
            ];
            $date->modify('+1 day');
        }

        return $this->ok([
            'year' => $year,
            'week' => $week,
            'dates' => $dates
        ]);
    }

    /**
     * GET /assignments/leads/{year}/{week}
     */
    public function listLeads($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        [$year, $week] = $this->requiredWeek($params['year'] ?? null, $params['week'] ?? null);

        $sqlParams = [$year, $week];
        $stmt = $this->db->prepare("SELECT id, year, week, shift_id, date, employee_id FROM assignments WHERE as_lead = 1 AND year = ? AND week = ?" . $this->shiftsSql($user, $sqlParams));
        $stmt->execute($sqlParams);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $this->ok([
            'leads' => $rows,
            'employees' => $this->employeeInfo(array_values(array_unique(array_map('strval', array_column($rows, 'employee_id'))))),
        ]);
    }

    /**
     * 409 if the person already works another variant of the same shift
     * group on that day, in the team or as lead
     */
    private function checkGroup(?string $groupId, string $person, string $shiftId, string $date, string $message): void {
        if (!$groupId) {
            return;
        }
        $stmt = $this->db->prepare("
            SELECT 1 FROM assignments e
            JOIN shifts ws ON e.shift_id = ws.id
            WHERE ws.group_id = ? AND e.employee_id = ? AND e.date = ? AND e.shift_id != ?
            LIMIT 1
        ");
        $stmt->execute([$groupId, $person, $date, $shiftId]);
        if ($stmt->fetchColumn()) {
            $this->fail($message, 409);
        }
    }

    /**
     * POST /assignments/lead
     * Assigns the lead of a shift; a previous lead is replaced
     */
    public function addLead($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        [$year, $week, $leadId, $shiftId, $date] = $this->assignmentFromInput('employee_id');
        $this->scope($user)->requireShift($shiftId);
        $this->scope($user)->requireEmployee($leadId);

        $stmt = $this->db->prepare("SELECT * FROM shifts WHERE id = ? AND year = ? AND week = ?");
        $stmt->execute([$shiftId, $year, $week]);
        $shift = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$shift) {
            $this->fail(t('common.shift_not_found'), 404);
        }
        $this->requireShiftDate($shift, $date);

        // Check and write under a write lock (parallel assignments see each other)
        $exceptions = $this->transaction(function () use ($year, $week, $shiftId, $date, $leadId, $shift, $user) {
            $this->checkGroup($shift['group_id'], $leadId, $shiftId, $date,
                t('assignments.lead_in_other_variant'));
            $exceptions = $this->checkAssignment($leadId, $shiftId, $date, true);

            // A shift has at most one lead (the table does not enforce it)
            $previous = $this->db->prepare("SELECT employee_id FROM assignments WHERE as_lead = 1 AND shift_id = ? AND date = ? AND employee_id != ?");
            $previous->execute([$shiftId, $date, $leadId]);
            $previousLeads = $previous->fetchAll(PDO::FETCH_COLUMN);
            $this->db->prepare("DELETE FROM assignments WHERE as_lead = 1 AND shift_id = ? AND date = ? AND employee_id != ?")
                ->execute([$shiftId, $date, $leadId]);
            $this->db->prepare("INSERT OR REPLACE INTO assignments (year, week, shift_id, date, employee_id, as_lead) VALUES (?, ?, ?, ?, ?, 1)")
                ->execute([$year, $week, $shiftId, $date, $leadId]);
            // Released week: old and new lead are notified
            foreach ($previousLeads as $old) {
                $this->trackChange($year, $week, 'lead_remove', $old, $date, $shiftId, null, null, $user['username']);
            }
            $this->trackChange($year, $week, 'lead_add', $leadId, $date, $shiftId, null, null, $user['username']);
            return $exceptions;
        });
        $this->logException($user, $exceptions, $leadId, $shiftId, $date);
        return $this->ok();
    }

    /**
     * DELETE /assignments/lead
     */
    public function removeLead($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        [$year, $week, $leadId, $shiftId, $date] = $this->assignmentFromInput('employee_id');
        $this->scope($user)->requireShift($shiftId);

        $stmt = $this->db->prepare("DELETE FROM assignments WHERE as_lead = 1 AND year = ? AND week = ? AND shift_id = ? AND date = ? AND employee_id = ?");
        $stmt->execute([$year, $week, $shiftId, $date, $leadId]);
        if ($stmt->rowCount() > 0) {
            $this->trackChange($year, $week, 'lead_remove', $leadId, $date, $shiftId, null, null, $user['username']);
        }
        return $this->ok();
    }

    /**
     * POST /assignments
     * Adds a team assignment. With "replaces" (employee id) that employee's
     * assignment to the same shift on the day is removed in the same step;
     * if the new one is not allowed, the previous one stays.
     */
    public function add($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        [$year, $week, $employeeId, $shiftId, $date] = $this->assignmentFromInput('employee_id');
        $replaces = $this->body()->stringOrNull('replaces');
        if ($replaces !== null && ($replaces === '' || $replaces === $employeeId)) {
            $this->fail(t('assignments.replaces_invalid'), 400);
        }
        // An area manager only plans their shifts with employees of their areas
        $this->scope($user)->requireShift($shiftId);
        $this->scope($user)->requireEmployee($employeeId);

        // Check and insert under a write lock: parallel assignments see each
        // other (no overlapping double booking)
        [$insertId, $exceptions, $removed] = $this->transaction(function () use ($year, $week, $employeeId, $shiftId, $date, $replaces) {
            $removed = 0;
            if ($replaces !== null) {
                $delete = $this->db->prepare("DELETE FROM assignments WHERE as_lead = 0 AND year = ? AND week = ? AND employee_id = ? AND shift_id = ? AND date = ?");
                $delete->execute([$year, $week, $replaces, $shiftId, $date]);
                $removed = $delete->rowCount();
            }
            return [...$this->insertAssignment($year, $week, $employeeId, $shiftId, $date), $removed];
        });

        // The change log is secondary: an error in it must neither roll back
        // the saved assignment nor be reported as 500.
        try {
            if ($removed > 0) {
                $this->trackChange($year, $week, 'assignment_remove', $replaces, $date, $shiftId, [
                    'employee_id' => $replaces,
                    'shift_id' => $shiftId
                ], null, $user['username']);
            }
            $this->trackChange($year, $week, 'assignment_add', $employeeId, $date, $shiftId, null, [
                'employee_id' => $employeeId,
                'shift_id' => $shiftId
            ], $user['username']);
        } catch (Exception $e) {
            error_log('addAssignment: change log failed (assignment stays valid): ' . $e->getMessage());
        }

        $this->logException($user, $exceptions, $employeeId, $shiftId, $date);
        return $this->ok(['id' => $insertId]);
    }

    /**
     * Checks a team assignment (duplicate, week and day of the shift, rules,
     * shift group) and inserts it.
     *
     * @return array{0: string, 1: list<string>} [id of the assignment, reasons of an approved exception]
     */
    private function insertAssignment(int $year, int $week, string $employeeId, string $shiftId, string $date): array {
        $stmt = $this->db->prepare("
            SELECT COUNT(*) FROM assignments
            WHERE as_lead = 0 AND year = ? AND week = ? AND employee_id = ? AND shift_id = ? AND date = ?
        ");
        $stmt->execute([$year, $week, $employeeId, $shiftId, $date]);
        if ($stmt->fetchColumn() > 0) {
            $this->fail(t('assignments.already_assigned'), 409);
        }

        // The shift must belong to the given week and day
        $shiftStmt = $this->db->prepare("SELECT year, week, weekday, group_id FROM shifts WHERE id = ?");
        $shiftStmt->execute([$shiftId]);
        $shift = $shiftStmt->fetch(PDO::FETCH_ASSOC);
        if (!$shift) {
            $this->fail(t('common.shift_not_found'), 404);
        }
        if ((int)$shift['year'] !== $year || (int)$shift['week'] !== $week) {
            $this->fail(t('assignments.shift_not_in_week'), 400);
        }
        $this->requireShiftDate($shift, $date);

        $exceptions = $this->checkAssignment($employeeId, $shiftId, $date, false);
        $this->checkGroup($shift['group_id'], $employeeId, $shiftId, $date,
            t('assignments.employee_in_other_variant'));

        $this->db->prepare("INSERT INTO assignments (year, week, employee_id, shift_id, date, as_lead) VALUES (?, ?, ?, ?, ?, 0)")
            ->execute([$year, $week, $employeeId, $shiftId, $date]);
        return [(string)$this->db->lastInsertId(), $exceptions];
    }

    /**
     * DELETE /assignments
     * Removes a team assignment
     */
    public function remove($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        [$year, $week, $employeeId, $shiftId, $date] = $this->assignmentFromInput('employee_id');
        $this->scope($user)->requireShift($shiftId);

        $stmt = $this->db->prepare("
            DELETE FROM assignments
            WHERE as_lead = 0 AND year = ? AND week = ? AND employee_id = ? AND shift_id = ? AND date = ?
        ");
        $stmt->execute([$year, $week, $employeeId, $shiftId, $date]);
        // Only an assignment that was actually removed is a change of the released week
        if ($stmt->rowCount() > 0) {
            $this->trackChange($year, $week, 'assignment_remove', $employeeId, $date, $shiftId, [
                'employee_id' => $employeeId,
                'shift_id' => $shiftId
            ], null, $user['username']);
        }

        return $this->ok(['deleted' => $stmt->rowCount()]);
    }

    /** The date must be the day of the shift in its week, otherwise 400 */
    private function requireShiftDate(array $shift, string $date): void {
        $day = (new DateTimeImmutable())->setISODate((int)$shift['year'], (int)$shift['week'], (int)$shift['weekday']);
        if ($day->format('Y-m-d') !== $date) {
            $this->fail(t('assignments.date_not_shift_day'), 400);
        }
    }

    /** Area of a week shift (for the change log) */
    private function areaOfShift(string $shiftId): ?string {
        $stmt = $this->db->prepare("SELECT area_id FROM shifts WHERE id = ?");
        $stmt->execute([$shiftId]);
        $area = $stmt->fetchColumn();
        return $area === false ? null : (string)$area;
    }

    /**
     * Rules of an assignment (AssignmentCheck). Blocked = 409. Exceptions
     * (e.g. a substitute on a day off) only with "exception": true, otherwise
     * 409 with "exception_possible".
     *
     * @return list<string> reasons of the approved exception (for the audit log)
     */
    private function checkAssignment(string $employeeId, string $shiftId, string $date, bool $asLead): array {
        $check = (new AssignmentCheck($this->db))->check($employeeId, $shiftId, $date, $asLead);
        if ($check['blocked']) {
            $this->fail(t('assignments.blocked', ['reasons' => implode('; ', $check['blocked'])]), 409);
        }
        if (!$check['exception']) {
            return [];
        }
        if (!$this->body()->bool('exception')) {
            $this->fail(t('assignments.exception_only', ['reasons' => implode('; ', $check['exception'])]), 409,
                'exception_possible', ['reasons' => $check['exception']]);
        }
        return $check['exception'];
    }

    /** Logs an assignment saved as an exception */
    private function logException(array $user, array $reasons, string $employeeId, string $shiftId, string $date): void {
        if ($reasons) {
            AuditService::logForEmployee($this->db, $user, 'assignment_exception', 'assignment', $shiftId, $employeeId, [
                'date' => $date, 'reasons' => $reasons,
            ]);
        }
    }

    /** Records a change to a released week (WeekReleaseService) */
    private function trackChange(int $year, int $week, string $type, string $employeeId, string $date, string $shiftId, ?array $oldValue, ?array $newValue, string $username): void {
        (new WeekReleaseService($this->db))->recordChange(
            $year, $week, $this->areaOfShift($shiftId), $type, $username,
            $employeeId, $date, $shiftId, $oldValue, $newValue
        );
    }
}
