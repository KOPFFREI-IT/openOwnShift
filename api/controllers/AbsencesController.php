<?php
/**
 * AbsencesController - absences entered by planning, and the list of
 * absence types. Entered absences count as approved right away and charge
 * the allowance of their type.
 */
class AbsencesController extends BaseController {
    private $validationService;

    public function __construct($db) {
        parent::__construct($db);
        $this->validationService = new ValidationService($db);
    }


    /**
     * GET /absence-types
     * All absence types
     */
    public function listTypes($params = []): ApiResponse {
        $stmt = $this->db->query("SELECT * FROM absence_types ORDER BY name");
        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * GET /absences
     * All absences (area managers: those of their areas)
     */
    public function list($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);

        // Area managers see the absences of the employees in their areas
        $sqlParams = [];
        $stmt = $this->db->prepare("
            SELECT a.*, t.name as type_name, t.color as type_color, m.name as employee_name
            FROM absences a
            JOIN absence_types t ON a.type_id = t.id
            JOIN employees m ON a.employee_id = m.id
            WHERE 1" . $this->scope($user)->employeeSql('m.id', $sqlParams) . "
            ORDER BY a.start_date DESC
        ");
        $stmt->execute($sqlParams);
        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
    
    /**
     * GET /absences/week/{year}/{week}
     * Absences of a week (planning roles only)
     */
    public function listByWeek($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);

        [$year, $week] = $this->week($params['year'] ?? null, $params['week'] ?? null);

        return $this->ok($this->absencesForWeek($year, $week, $user));
    }

    /**
     * The absences of a week that matter for planning.
     *
     * Only effective + open absences: rejected or cancelled ones must not block
     * planning any more. 'requested' is included; the frontend treats it as a
     * hint, not as a hard absence.
     */
    public function absencesForWeek(int $year, int $week, ?array $user = null): array {
        $date = new DateTime();
        $date->setISODate($year, $week);
        $from = $date->format('Y-m-d');
        $date->modify('+6 days');
        $to = $date->format('Y-m-d');

        $statusFilter = AbsenceStatus::sqlEffectiveOrOpen();
        $sqlParams = [$to, $from, $from, $to];
        $scopeSql = $user ? $this->scope($user)->employeeSql('m.id', $sqlParams) : '';
        $stmt = $this->db->prepare("
            SELECT a.*, t.name as type_name, t.color as type_color
            FROM absences a
            JOIN absence_types t ON a.type_id = t.id
            JOIN employees m ON m.id = a.employee_id
            WHERE ((a.start_date <= ? AND a.end_date >= ?)
               OR (a.start_date >= ? AND a.start_date <= ?))
              AND {$statusFilter}{$scopeSql}
            ORDER BY a.employee_id, a.start_date
        ");
        $stmt->execute($sqlParams);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    

    /**
     * Half days (first, last) from the input, only if the type allows them.
     * Without a value $previous applies (e.g. the stored values when changing).
     * A single day is at most a half one, otherwise 400.
     *
     * @param array{0: int, 1: int} $previous
     * @return array{0: int, 1: int}
     */
    private function halfDays(string $typeId, Input $source, string $from, string $to, array $previous = [0, 0]): array {
        $stmt = $this->db->prepare("SELECT half_days_allowed FROM absence_types WHERE id = ?");
        $stmt->execute([$typeId]);
        if ((int)$stmt->fetchColumn() !== 1) {
            return [0, 0];
        }
        $halves = [
            $source->bool('half_day_start', (bool)$previous[0]) ? 1 : 0,
            $source->bool('half_day_end', (bool)$previous[1]) ? 1 : 0,
        ];
        if ($from === $to && $halves === [1, 1]) {
            $this->fail(t('leave.single_day_half'), 400);
        }
        return $halves;
    }

    /**
     * Required fields of an absence from the input, otherwise 400
     *
     * @return array{0: string, 1: string, 2: string, 3: string, 4: ?string} start, end, employee, type, note
     */
    private function fieldsFromInput(): array {
        $input = $this->body();
        $from = $input->string('start_date');
        $to = $input->string('end_date');
        $employeeId = $input->string('employee_id');
        $typeId = $input->string('type_id');
        if ($from === '' || $to === '' || $employeeId === '' || $typeId === '') {
            $this->fail(t('absences.fields_required'), 400);
        }
        if (!is_date($from) || !is_date($to)) {
            $this->fail(t('leave.date_format_invalid'), 400);
        }
        if ($to < $from) {
            $this->fail(t('absences.end_before_start'), 400);
        }
        $note = $input->stringOrNull('note');
        if ($note !== null && mb_strlen($note) > 1000) {
            $this->fail(t('absences.note_too_long'), 400);
        }
        return [$from, $to, $employeeId, $typeId, $note !== null && trim($note) !== '' ? trim($note) : null];
    }

    /** 400 if the absence type does not exist */
    private function requireType($typeId): void {
        $stmt = $this->db->prepare("SELECT 1 FROM absence_types WHERE id = ?");
        $stmt->execute([(string)$typeId]);
        if (!$stmt->fetchColumn()) {
            $this->fail(t('absences.type_unknown'), 400);
        }
    }

    /**
     * GET /absences/check
     * Computes the actual absence days for the admin preview
     */
    public function check($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);

        $query = $this->query();
        $startDate = $query->string('start_date');
        $endDate = $query->string('end_date');
        $employeeId = $query->string('employee_id');

        if ($startDate === '' || $endDate === '' || $employeeId === '') {
            $this->fail(t('absences.check_fields_required'), 400);
        }
        $this->scope($user)->requireEmployee($employeeId);
        if (!is_date($startDate) || !is_date($endDate)) {
            $this->fail(t('leave.date_format_invalid'), 400);
        }

        if ($endDate < $startDate) {
            $this->fail(t('absences.end_before_start'), 400);
        }

        [$halfStart, $halfEnd] = $this->halfDays($query->string('type_id'), $query, $startDate, $endDate);
        $days = $this->validationService->calculateWorkdays($startDate, $endDate, (bool)$halfStart, (bool)$halfEnd, $employeeId);

        $excludeId = $query->int('exclude_id');
        $overlaps = $this->validationService->overlappingAbsences($employeeId, $startDate, $endDate, $excludeId);

        $response = [
            'days' => $days
        ];

        if ($overlaps) {
            $response['overlap'] = [
                'count' => count($overlaps),
                'details' => ValidationService::overlapTexts($overlaps)
            ];
        }

        return $this->ok($response);
    }
    
    /**
     * POST /absences
     * Create a new absence (planning roles only; approved right away)
     */
    public function create($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);

        [$startDate, $endDate, $employeeId, $typeId, $note] = $this->fieldsFromInput();
        $this->scope($user)->requireEmployee($employeeId);
        $this->requireType($typeId);
        SelfApproval::check($this->db, $user, $employeeId);

        // Half days only if the type allows them
        [$halfStart, $halfEnd] = $this->halfDays($typeId, $this->body(), $startDate, $endDate);

        // Working days (respects the employee's own working days and half days)
        $days = $this->validationService->calculateWorkdays($startDate, $endDate, (bool)$halfStart, (bool)$halfEnd, $employeeId);

        // Check and insert under a write lock: two simultaneous entries (double
        // click, two planners) see each other
        $insertId = $this->transaction(function () use ($employeeId, $typeId, $startDate, $endDate, $note, $days, $halfStart, $halfEnd) {
            $overlaps = $this->validationService->overlappingAbsences($employeeId, $startDate, $endDate);
            if ($overlaps) {
                $this->fail(ValidationService::overlapMessage($overlaps), 400);
            }
            // status approved, because entered by planning
            $this->db->prepare("
                INSERT INTO absences
                (employee_id, type_id, start_date, end_date, note, status, days, half_day_start, half_day_end)
                VALUES (?, ?, ?, ?, ?, 'approved', ?, ?, ?)
            ")->execute([$employeeId, $typeId, $startDate, $endDate, $note, $days, $halfStart, $halfEnd]);
            return $this->db->lastInsertId();
        });
        AuditService::logForEmployee($this->db, $user, 'absence_create', 'absence', (string)$insertId, $employeeId, [
            'start_date' => $startDate, 'end_date' => $endDate, 'type_id' => $typeId, 'days' => $days,
        ]);

        $response = [
            'id' => $insertId,
            'days' => $days
        ];
        // Shifts planned in the period: warning and mail to scheduling
        $warning = (new ShiftConflictService($this->db, $this->notifier()))->checkAbsence($user, (string)$employeeId, $startDate, $endDate,
            t('absences.created_event'), t('absences.shifts_planned'));
        if ($warning) {
            $response['warning'] = $warning;
        }

        return $this->ok($response);
    }
    
    /**
     * PUT /absences/{id}
     * Change an absence (planning roles only)
     */
    public function update($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);

        $absenceId = $params['id'] ?? null;
        if (!$absenceId) {
            $this->fail(t('absences.id_required'), 400);
        }
        [$startDate, $endDate, $employeeId, $typeId, $note] = $this->fieldsFromInput();

        // Previous absence (area check, comparison, audit log)
        $stmt = $this->db->prepare("SELECT * FROM absences WHERE id = ?");
        $stmt->execute([$absenceId]);
        $oldAbsence = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$oldAbsence) {
            $this->fail(t('absences.not_found'), 404);
        }

        $this->scope($user)->requireEmployee($oldAbsence['employee_id']);
        $this->scope($user)->requireEmployee($employeeId);
        $this->requireType($typeId);
        SelfApproval::check($this->db, $user, $oldAbsence['employee_id']);
        SelfApproval::check($this->db, $user, $employeeId);

        // New working days (the employee's own working days, half days from the
        // input or as before)
        [$halfStart, $halfEnd] = $this->halfDays($typeId, $this->body(), $startDate, $endDate,
            [(int)($oldAbsence['half_day_start'] ?? 0), (int)($oldAbsence['half_day_end'] ?? 0)]);
        $newDays = $this->validationService->calculateWorkdays($startDate, $endDate, (bool)$halfStart, (bool)$halfEnd, $employeeId);

        // Overlap check (without the absence itself) and saving under a write lock
        $this->transaction(function () use ($absenceId, $employeeId, $typeId, $startDate, $endDate, $note, $newDays, $halfStart, $halfEnd) {
            $overlaps = $this->validationService->overlappingAbsences($employeeId, $startDate, $endDate, (int)$absenceId);
            if ($overlaps) {
                $this->fail(ValidationService::overlapMessage($overlaps), 400);
            }
            $this->db->prepare("
                UPDATE absences
                SET employee_id = ?, type_id = ?, start_date = ?, end_date = ?, note = ?, days = ?,
                    half_day_start = ?, half_day_end = ?
                WHERE id = ?
            ")->execute([
                $employeeId, $typeId, $startDate, $endDate, $note, $newDays,
                $halfStart, $halfEnd, $absenceId
            ]);
        });
        AuditService::logForEmployee($this->db, $user, 'absence_update', 'absence', (string)$absenceId, (string)$employeeId, [
            'start_date' => $startDate, 'end_date' => $endDate, 'type_id' => $typeId, 'days' => $newDays,
        ]);
        $this->fillCompanyHolidayGaps($oldAbsence);

        // Shifts planned in the new period; only reported for an effective absence
        // whose employee or period changed
        $moved = (string)$oldAbsence['employee_id'] !== (string)$employeeId
            || $oldAbsence['start_date'] !== $startDate || $oldAbsence['end_date'] !== $endDate;
        $warning = (new ShiftConflictService($this->db, $this->notifier()))->checkAbsence($user, (string)$employeeId, $startDate, $endDate,
            t('absences.updated_event'), t('absences.shifts_planned'),
            $moved && in_array($oldAbsence['status'], AbsenceStatus::EFFECTIVE, true));
        return $this->ok($warning ? ['warning' => $warning] : null);
    }

    /**
     * DELETE /absences/{id}
     * Delete an absence (planning roles only)
     */
    public function delete($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);

        $absenceId = $params['id'] ?? null;
        if (!$absenceId) {
            $this->fail(t('absences.id_required'), 400);
        }

        // Load the absence (area check, audit log)
        $stmt = $this->db->prepare("SELECT * FROM absences WHERE id = ?");
        $stmt->execute([$absenceId]);
        $absence = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$absence) {
            $this->fail(t('absences.not_found'), 404);
        }
        $this->scope($user)->requireEmployee($absence['employee_id']);
        SelfApproval::check($this->db, $user, $absence['employee_id']);

        $this->db->prepare("DELETE FROM absences WHERE id = ?")->execute([$absenceId]);
        $this->fillCompanyHolidayGaps($absence);
        AuditService::logForEmployee($this->db, $user, 'absence_delete', 'absence', (string)$absenceId, $absence['employee_id'], [
            'start_date' => $absence['start_date'], 'end_date' => $absence['end_date'], 'type_id' => $absence['type_id'],
        ]);

        return $this->ok();
    }

    /**
     * Days freed by a changed or deleted effective absence (not an entry of
     * company holidays itself) get the company holidays that apply there
     *
     * @param array<string, mixed> $old the absence before the change
     */
    private function fillCompanyHolidayGaps(array $old): void {
        if (empty($old['company_holiday_id']) && in_array($old['status'], AbsenceStatus::EFFECTIVE, true)) {
            (new CompanyHolidayService($this->db))->fillGaps((string)$old['employee_id'], (string)$old['start_date'], (string)$old['end_date']);
        }
    }
}
