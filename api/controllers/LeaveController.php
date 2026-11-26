<?php
/**
 * LeaveController - employees' absence requests (portal): submit, check,
 * withdraw, request cancellation, leave account and team calendar
 */

class LeaveController extends BaseController {
    /** Longest note and longest cancellation reason (characters) */
    private const MAX_TEXT = 1000;

    private LeaveRequestService $requestService;
    private ValidationService $validationService;
    private NotificationService $notificationService;
    private LeaveAllowanceService $allowanceService;

    public function __construct($db) {
        parent::__construct($db);
        $this->requestService = new LeaveRequestService($db);
        $this->validationService = new ValidationService($db);
        $this->notificationService = new NotificationService($db);
        $this->allowanceService = new LeaveAllowanceService($db);
    }

    /**
     * GET /leave/allowance
     * Allowances of the employee
     */
    public function allowance($params): ApiResponse {
        $user = $this->requireAuth();
        $employeeId = $this->scope($user)->ownEmployeeId();
        $year = $this->query()->int('year', (int)date('Y'), 2000, 2100);

        $allowances = array_values($this->allowanceService->allowancesOf((string)$employeeId, $year));
        $settings = Settings::all($this->db, 'leave');

        return $this->ok([
            'year' => $year,
            'allowances' => $allowances,
            // What the portal offers (team calendar, cancellation)
            'portal' => [
                'team_calendar' => $settings['employees_see_team_calendar'] === '1',
                'cancellation' => $settings['employee_cancellation'] !== 'none',
                'cancellation_deadline_days' => (int)$settings['cancellation_deadline_days'],
            ],
        ]);
    }

    /**
     * GET /leave/requests/mine[?from=YYYY-MM-DD&to=YYYY-MM-DD]
     * All own absences (including those entered by planning); with from/to
     * only those touching the range
     */
    public function myRequests($params): ApiResponse {
        $user = $this->requireAuth();
        $employeeId = $this->scope($user)->ownEmployeeId();

        $sqlParams = [$employeeId];
        $rangeSql = '';
        $query = $this->query();
        if ($query->has('from') || $query->has('to')) {
            $from = $query->stringOrNull('from');
            $to = $query->stringOrNull('to');
            if (!is_date($from) || !is_date($to) || $from > $to) {
                $this->fail(t('leave.range_invalid'), 400);
            }
            $rangeSql = ' AND a.start_date <= ? AND a.end_date >= ?';
            array_push($sqlParams, $to, $from);
        }

        $stmt = $this->db->prepare("
            SELECT a.*, at.name as type_name, at.color as type_color,
                   m_substitute.name as substitute_name,
                   CASE WHEN a.requested_by IS NULL THEN 1 ELSE 0 END as entered_by_planner
            FROM absences a
            JOIN absence_types at ON a.type_id = at.id
            LEFT JOIN employees m_substitute ON a.substitute_id = m_substitute.id
            WHERE a.employee_id = ?{$rangeSql}
            ORDER BY COALESCE(a.requested_at, a.start_date) DESC
        ");
        $stmt->execute($sqlParams);

        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * POST /leave/requests
     * Creates a new absence request (vacation, special leave, overtime reduction, etc.)
     */
    public function request($params): ApiResponse {
        $user = $this->requireAuth();
        $employeeId = $this->scope($user)->ownEmployeeId();
        $data = $this->requestFromInput($this->body());

        $comment = $this->body()->string('note');
        if (mb_strlen($comment) > self::MAX_TEXT) {
            $this->fail(t('leave.comment_too_long', ['max' => self::MAX_TEXT]), 400);
        }
        // Comment required for normal vacation only (at least 3 characters)
        $comment = trim($comment);
        if (($data['type_id'] ?? null) === 'vacation' && mb_strlen($comment) < 3) {
            $this->fail(t('leave.comment_required'), 400);
        }

        // Check and insert under a write lock: parallel requests see each other
        // and do not overdraw the allowance
        $id = $this->transaction(function () use ($employeeId, $data, $comment) {
            // Same rules as the preview (GET /leave/check)
            $assessment = $this->assessRequest($employeeId, $data);
            if ($assessment['error'] !== null) {
                $this->fail($assessment['error'], 400, null, $assessment['details'] ?? []);
            }
            $type = $assessment['type'];
            return $this->requestService->submit([
                'employee_id' => $employeeId,
                'type_id' => $type['id'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'note' => $comment,
                // Substitute checked by assessRequest (colleague, active, not absent)
                'substitute_id' => ($data['substitute_id'] ?? '') !== '' ? $data['substitute_id'] : null,
                'days' => $assessment['days'],
                'half_day_start' => $assessment['half_day_start'],
                'half_day_end' => $assessment['half_day_end'],
                'special_leave_reason_id' => $type['id'] === 'special_leave' ? $data['special_leave_reason_id'] : null,
            ]);
        });

        $result = ['id' => $id];
        if ($this->shouldAutoApprove($employeeId, $data, Settings::all($this->db, 'leave'))) {
            $warning = $this->autoApprove($user, $id);
            $result['auto_approved'] = true;
            if ($warning) {
                $result['warning'] = $warning;
            }
        } else {
            // Notify planners (NotificationService checks the switch)
            $this->notificationService->notifyRequestSubmitted($id);
        }

        return $this->ok($result);
    }

    /**
     * DELETE /leave/requests/{id}
     * The employee withdraws an open request. If someone decided it in the
     * meantime, 409.
     */
    public function withdraw($params): ApiResponse {
        $user = $this->requireAuth();
        $employeeId = $this->scope($user)->ownEmployeeId();
        $request = $this->ownRequest($employeeId, $params['id'] ?? null);

        if ($request['status'] !== AbsenceStatus::REQUESTED || !$this->requestService->withdraw((int)$request['id'])) {
            $this->fail(t('leave.withdraw_too_late'), 409);
        }
        $this->logOwnRequest($user, 'request_withdraw', $request);

        return $this->ok();
    }

    /**
     * GET /leave/team-calendar
     * Team calendar (approved absences in the team) for the employee portal:
     * for all signed-in users if enabled, only with the columns needed (no notes
     * or reasons of colleagues).
     */
    public function teamCalendar($params): ApiResponse {
        $user = $this->requireAuth();
        if ((Settings::all($this->db, 'leave')['employees_see_team_calendar'] ?? '1') !== '1'
            && !in_array($user['role'] ?? '', self::MANAGING_ROLES, true)) {
            $this->fail(t('leave.team_calendar_disabled'), 403);
        }

        // With a year filter the whole year, otherwise twelve months from today, so
        // that near the end of the year January's absences show as well
        $year = $this->query()->int('year', null, 2000, 2100);
        if ($year !== null) {
            $startDate = "$year-01-01";
            $endDate = "$year-12-31";
        } else {
            $startDate = date('Y-m-d');
            $endDate = date('Y-m-d', strtotime('+12 months'));
        }

        $privileged = in_array($user['role'] ?? '', self::LEAVE_ALLOWANCE_ROLES, true);

        // Set to "own areas only": only colleagues sharing an area with the employee
        $sqlParams = [$startDate, $startDate, $endDate];
        $colleaguesSql = '';
        if (!$privileged && (new CalendarService($this->db))->settings()['plan_visibility'] === 'own_areas') {
            $ownAreas = EmployeeAreas::of($this->db, $user['employee_id'] ?? null);
            $colleaguesSql = " AND (a.employee_id = ? OR " . ($ownAreas ? EmployeeAreas::inAreasSql('m.id', count($ownAreas)) : '0') . ")";
            $sqlParams = array_merge($sqlParams, [$user['employee_id'] ?? ''], $ownAreas);
        }

        $stmt = $this->db->prepare("
            SELECT a.id, a.start_date, a.end_date, a.days,
                   m.name as employee_name,
                   at.name as type_name, at.color as type_color,
                   COALESCE(at.requestable_by_employee, 0) as requestable_by_employee
            FROM absences a
            JOIN employees m ON a.employee_id = m.id
            JOIN absence_types at ON a.type_id = at.id
            WHERE " . AbsenceStatus::sqlEffective() . "
            AND (a.start_date >= ? OR a.end_date >= ?)
            AND a.start_date <= ?{$colleaguesSql}
            ORDER BY a.start_date ASC
        ");
        $stmt->execute($sqlParams);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // For normal employees, sensitive types (not requestable themselves) like
        // sick leave or rehab are not named (health data, GDPR); only admin,
        // planner and leave manager see the actual type.
        if (!$privileged) {
            foreach ($rows as &$row) {
                if ((int)$row['requestable_by_employee'] !== 1) {
                    $row['type_name'] = t('leave.absent');
                    $row['type_color'] = '#9ca3af';
                }
                unset($row['requestable_by_employee']);
            }
            unset($row);
        }

        return $this->ok($rows);
    }

    /**
     * GET /leave/check
     * Checks a request before submission
     */
    public function check($params): ApiResponse {
        $user = $this->requireAuth();
        $employeeId = $this->scope($user)->ownEmployeeId();
        $assessment = $this->assessRequest($employeeId, $this->requestFromInput($this->query()), true);
        $allowance = $assessment['allowance'];

        return $this->ok([
            'ok' => $assessment['error'] === null,
            'days' => $assessment['days'],
            'available' => $allowance['available'] ?? null,
            'requested' => $allowance['requested'] ?? null,
            'still_requestable' => $allowance['available_after_requests'] ?? null,
            'warnings' => $assessment['warnings'],
            'error' => $assessment['error'],
        ]);
    }

    /**
     * GET /leave/deadline-status
     * Whether requests for a given year are still possible (employee portal)
     * Optional: ?year=2027
     */
    public function deadlineStatus($params): ApiResponse {
        $this->requireAuth();

        return $this->ok($this->checkRequestDeadline($this->query()->int('year', null, 2000, 2100)));
    }

    /**
     * POST /leave/requests/{id}/cancel-request
     * The employee requests cancellation of an approved absence
     */
    public function requestCancellation($params): ApiResponse {
        $user = $this->requireAuth();
        $employeeId = $this->scope($user)->ownEmployeeId();
        $reason = $this->body()->stringOrNull('reason');
        if ($reason !== null && mb_strlen($reason) > self::MAX_TEXT) {
            $this->fail(t('leave.reason_invalid', ['max' => self::MAX_TEXT]), 400);
        }
        $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
        $request = $this->ownRequest($employeeId, $params['id'] ?? null);

        if ($request['status'] !== AbsenceStatus::APPROVED) {
            $this->fail(t('leave.cancel_only_approved'), 409);
        }
        if ($request['end_date'] < date('Y-m-d')) {
            $this->fail(t('leave.cancel_past'), 400);
        }

        // Own requests only: planning changes company holidays and its own entries
        if (!empty($request['company_holiday_id']) || empty($request['requested_by'])) {
            $this->fail(t('leave.cancel_entered_by_planner'), 400);
        }

        // Settings: cancellation by employees and deadline before the start
        $settings = Settings::all($this->db, 'leave');
        if ($settings['employee_cancellation'] === 'none') {
            $this->fail(t('leave.cancel_by_admin_only'), 400);
        }
        $deadlineDays = (int)$settings['cancellation_deadline_days'];
        if ($deadlineDays > 0 && $request['start_date'] < date('Y-m-d', strtotime("+$deadlineDays days"))) {
            $this->fail(t('leave.cancel_deadline_passed', ['days' => $deadlineDays]), 400);
        }

        // Only from "approved": a parallel transition does not win twice
        $stmt = $this->db->prepare("UPDATE absences SET status = ?, cancellation_reason = ? WHERE id = ? AND status = ?");
        $stmt->execute([AbsenceStatus::CANCEL_REQUESTED, $reason, $request['id'], AbsenceStatus::APPROVED]);
        if ($stmt->rowCount() === 0) {
            $this->fail(t('leave.request_changed'), 409);
        }
        $this->logOwnRequest($user, 'cancellation_request', $request, ['reason' => $reason]);
        $this->notificationService->notifyCancellationRequested($request['id']);

        return $this->ok();
    }

    /**
     * GET /leave/types/requestable
     * All absence types employees can request
     */
    public function requestableTypes(): ApiResponse {
        $this->requireAuth();

        $stmt = $this->db->query("
            SELECT id, name, color, has_allowance, half_days_allowed, lead_time_days, requires_substitute
            FROM absence_types
            WHERE requestable_by_employee = 1
            ORDER BY CASE id WHEN 'vacation' THEN 1 ELSE 2 END, name
        ");

        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * GET /leave/substitutes
     * Possible substitutes: active colleagues from the same areas
     */
    public function substitutes($params = []): ApiResponse {
        $user = $this->requireAuth();
        return $this->ok(empty($user['employee_id']) ? [] : $this->colleagues((string)$user['employee_id']));
    }

    /**
     * GET /leave/special-leave-end?start_date=YYYY-MM-DD&reason_id=N
     * Last day of special leave: from "start_date" as many leave days of the
     * employee as the reason grants (public holidays and fixed working days as
     * when counting the request)
     */
    public function specialLeaveEnd($params = []): ApiResponse {
        $user = $this->requireAuth();
        $employeeId = $this->scope($user)->ownEmployeeId();
        $from = $this->query()->string('start_date');
        if (!is_date($from)) {
            $this->fail(t('leave.date_invalid'), 400);
        }
        $stmt = $this->db->prepare("SELECT days FROM special_leave_reasons WHERE id = ? AND active = 1 AND requestable_by_employee = 1");
        $stmt->execute([$this->query()->stringOrNull('reason_id')]);
        $days = (float)$stmt->fetchColumn();
        if ($days <= 0) {
            $this->fail(t('leave.special_reason_invalid'), 400);
        }

        $day = new DateTimeImmutable($from);
        $counted = 0.0;
        for ($i = 0; $i < 366; $i++, $day = $day->modify('+1 day')) {
            $counted += (float)$this->validationService->calculateWorkdays($day->format('Y-m-d'), $day->format('Y-m-d'), false, false, $employeeId);
            if ($counted >= $days) {
                return $this->ok(['end_date' => $day->format('Y-m-d'), 'days' => $days]);
            }
        }
        $this->fail(t('leave.no_leave_days_in_range'), 400);
    }

    /**
     * GET /leave/special-leave-reasons
     * All active special leave reasons
     */
    public function specialLeaveReasons(): ApiResponse {
        $this->requireAuth();

        $stmt = $this->db->query("
            SELECT id, label, days, requires_proof
            FROM special_leave_reasons
            WHERE active = 1 AND requestable_by_employee = 1
            ORDER BY label
        ");

        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // ========== PRIVATE HELPERS ==========

    /**
     * Fields of a request from the body (submit) or the query (preview); wrong
     * types end with 400. Date format and sense are checked by assessRequest so
     * the preview shows errors as a result.
     *
     * @return array{start_date: ?string, end_date: ?string, type_id: ?string, half_day_start: bool,
     *   half_day_end: bool, special_leave_reason_id: ?string, substitute_id: ?string}
     */
    private function requestFromInput(Input $input): array {
        return [
            'start_date' => $input->stringOrNull('start_date'),
            'end_date' => $input->stringOrNull('end_date'),
            'type_id' => $input->stringOrNull('type_id'),
            'half_day_start' => $input->bool('half_day_start'),
            'half_day_end' => $input->bool('half_day_end'),
            'special_leave_reason_id' => $input->stringOrNull('special_leave_reason_id'),
            'substitute_id' => $input->stringOrNull('substitute_id'),
        ];
    }

    /**
     * The single check of an absence request, for the preview and for
     * submitting: period, type, request deadline, lead time, overlaps, leave
     * blackouts, special leave reason and allowance (per calendar year).
     * $preview: without a selected special leave reason only a hint.
     *
     * @return array{error: ?string, details: ?array, days: float, type: ?array, allowance: ?array,
     *   warnings: list<array{kind: string, text: string, blocking: bool}>, half_day_start: int, half_day_end: int}
     */
    private function assessRequest(string $employeeId, array $data, bool $preview = false): array {
        $result = ['error' => null, 'details' => null, 'days' => 0.0, 'type' => null, 'allowance' => null,
            'warnings' => [], 'half_day_start' => 0, 'half_day_end' => 0];
        $error = function (string $text, ?array $details = null) use (&$result): array {
            $result['error'] = $text;
            $result['details'] = $details;
            return $result;
        };

        // Period: format YYYY-MM-DD, from <= to, plausible year
        $from = $data['start_date'] ?? '';
        $to = $data['end_date'] ?? '';
        if (!is_date($from) || !is_date($to)) {
            return $error(t('leave.date_format_invalid'));
        }
        if ($from > $to) {
            return $error(t('leave.start_after_end'));
        }
        $year = (int)substr($from, 0, 4);
        if ($year < 2000 || $year > 2100) {
            return $error(t('leave.year_out_of_range'));
        }

        $stmt = $this->db->prepare("SELECT * FROM absence_types WHERE id = ?");
        $stmt->execute([$data['type_id'] ?? null]);
        $type = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $result['type'] = $type;
        if (!$type || !$type['requestable_by_employee']) {
            return $error(t('leave.type_not_requestable'));
        }

        // Half days only if the type allows them; a single day is at most a half one
        $halfDays = (int)($type['half_days_allowed'] ?? 0) === 1;
        $result['half_day_start'] = $halfDays && !empty($data['half_day_start']) ? 1 : 0;
        $result['half_day_end'] = $halfDays && !empty($data['half_day_end']) ? 1 : 0;
        if ($from === $to && $result['half_day_start'] && $result['half_day_end']) {
            return $error(t('leave.single_day_half'));
        }
        $result['days'] = (float)$this->validationService->calculateWorkdays(
            $from, $to, (bool)$result['half_day_start'], (bool)$result['half_day_end'], $employeeId
        );
        if ($type['has_allowance'] && $result['days'] <= 0) {
            return $error(t('leave.no_leave_days'));
        }

        // Availability warnings (planned shifts, rules); overlaps with absences are
        // an error and are checked below
        foreach ($this->validationService->checkAvailability($employeeId, $from, $to)['conflicts'] ?? [] as $conflict) {
            if ($conflict['kind'] !== 'absence') {
                $result['warnings'][] = $conflict + ['blocking' => false];
            }
        }

        $overlaps = $this->validationService->overlappingAbsences((string)$employeeId, $from, $to);
        if ($overlaps) {
            return $error(ValidationService::overlapMessage($overlaps));
        }

        if ($type['id'] === 'vacation') {
            $deadline = $this->checkRequestDeadline($year);
            if (!$deadline['allowed']) {
                return $error($deadline['message']);
            }
        }

        if ($type['lead_time_days'] > 0) {
            $minDate = date('Y-m-d', strtotime("+{$type['lead_time_days']} days"));
            if ($from < $minDate) {
                return $error(t('leave.lead_time_required', [
                    'days' => $type['lead_time_days'], 'date' => date('d.m.Y', strtotime($minDate)),
                ]));
            }
        }

        // Leave blackouts only apply to vacation: special leave (wedding,
        // bereavement) and other types cannot be moved to another period.
        // Kind 'block' blocks, 'warning' is a hint
        foreach ($type['id'] === 'vacation' ? $this->checkBlackouts($from, $to, $employeeId) : [] as $blackout) {
            if ($blackout['kind'] === 'block') {
                return $error(t('leave.blackout_blocked', [
                    'start' => date('d.m.Y', strtotime($blackout['start_date'])),
                    'end' => date('d.m.Y', strtotime($blackout['end_date'])),
                    'label' => $blackout['label'],
                ]));
            }
            $result['warnings'][] = ['kind' => 'blackout', 'text' => t('leave.blackout_warning', ['label' => $blackout['label']]), 'blocking' => false];
        }

        if ($type['id'] === 'special_leave') {
            $reasonId = $data['special_leave_reason_id'] ?? null;
            if (!$reasonId) {
                if (!$preview) {
                    return $error(t('leave.special_reason_required'));
                }
            } else {
                // The reason must exist, be active and requestable by the employee
                $stmt = $this->db->prepare("SELECT days FROM special_leave_reasons WHERE id = ? AND active = 1 AND requestable_by_employee = 1");
                $stmt->execute([$reasonId]);
                $reasonDays = $stmt->fetchColumn();
                if ($reasonDays === false) {
                    return $error(t('leave.special_reason_invalid'));
                }
                if ($result['days'] > (float)$reasonDays) {
                    return $error(t('leave.special_reason_max_days', ['days' => $reasonDays]));
                }
            }
        }

        // Substitute: required if the type asks for one; a colleague from an own
        // area who is present in the period. The message does not reveal why
        // someone does not qualify (e.g. an absence).
        $substitute = $data['substitute_id'] ?? null;
        if ($substitute) {
            if (!in_array((string)$substitute, array_column($this->colleagues($employeeId), 'id'), true)
                || $this->validationService->overlappingAbsences((string)$substitute, $from, $to)) {
                return $error(t('leave.substitute_unavailable'));
            }
        } elseif (!empty($type['requires_substitute']) && !$preview) {
            return $error(t('leave.substitute_required'));
        }

        // At most N absent at the same time (this type, approved or requested)
        $limit = $this->checkConcurrentLimit($employeeId, $type, $from, $to);
        if ($limit !== null) {
            return $error($limit);
        }

        // Allowance per calendar year (across the turn of the year each year counts its part)
        if ($type['has_allowance']) {
            $new = [
                'id' => 0, 'employee_id' => $employeeId, 'type_id' => $type['id'], 'status' => AbsenceStatus::REQUESTED,
                'days' => $result['days'], 'start_date' => $from, 'end_date' => $to,
                'half_day_start' => $result['half_day_start'], 'half_day_end' => $result['half_day_end'],
                'company_holiday_id' => null, 'deducts_leave' => null, 'has_allowance' => 1,
            ];
            $parts = $this->allowanceService->daysPerYear($new);
            foreach ($parts as $partYear => $days) {
                // The part in earlier years already lowers the carry-over into this one
                $earlier = $this->allowanceService->partBeforeYear($new, (int)$partYear);
                $allowance = ($earlier
                    ? $this->allowanceService->allowancesAssuming($employeeId, (int)$partYear, [$earlier])
                    : $this->allowanceService->allowancesOf($employeeId, (int)$partYear))[$type['id']] ?? null;
                $result['allowance'] ??= $allowance;
                if (!$allowance) {
                    continue;
                }
                $available = $this->allowanceService->availableForRequest($allowance, [
                    'employee_id' => $employeeId, 'start_date' => $from, 'end_date' => $to,
                    'half_day_start' => $result['half_day_start'],
                ]);
                if ($available < $days) {
                    return $error(t('leave.not_enough_remaining', ['year' => $partYear]), [
                        'available' => $available,
                        'required' => $days,
                    ]);
                }
            }
            // The request also lowers the carry-over into later years that are already booked
            if ($type['id'] === 'vacation') {
                $lastYear = max(array_keys($parts));
                $field = 'available_after_requests';
                $overdrawn = LeaveAllowanceService::overdrawnYears(
                    $this->allowanceService->laterYearsAvailable($employeeId, $lastYear, $field),
                    $this->allowanceService->laterYearsAvailable($employeeId, $lastYear, $field, [$new])
                );
                $laterYear = array_key_first($overdrawn);
                if ($laterYear !== null) {
                    return $error(t('leave.not_enough_remaining_later', [
                        'year' => $laterYear, 'days' => number_format(abs($overdrawn[$laterYear]), 1, ',', ''),
                    ]), ['year' => $laterYear, 'available' => $overdrawn[$laterYear]]);
                }
            }
        }

        return $result;
    }

    /**
     * Checks the type's "at most N absent at the same time" limits for every
     * day of the period: in total and in each area of the employee.
     *
     * @return string|null error message or null
     */
    private function checkConcurrentLimit(string $employeeId, array $type, string $from, string $to): ?string {
        $global = (int)($type['max_concurrent_total'] ?? 0);
        $perArea = (int)($type['max_concurrent_per_area'] ?? 0);
        if ($global <= 0 && $perArea <= 0) {
            return null;
        }
        $stmt = $this->db->prepare("
            SELECT a.start_date, a.end_date, a.employee_id
            FROM absences a JOIN employees m ON m.id = a.employee_id
            WHERE a.type_id = ? AND a.employee_id != ? AND m.active = 1
              AND a.start_date <= ? AND a.end_date >= ?
              AND " . AbsenceStatus::sqlEffectiveOrOpen() . "
        ");
        $stmt->execute([$type['id'], $employeeId, $to, $from]);
        $others = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$others) {
            return null;
        }
        $ownAreas = EmployeeAreas::of($this->db, $employeeId);
        $areasByEmployee = EmployeeAreas::all($this->db);
        $areaNames = $this->db->query("SELECT id, name FROM areas")->fetchAll(PDO::FETCH_KEY_PAIR);

        for ($day = new DateTimeImmutable($from); $day->format('Y-m-d') <= $to; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $onDay = array_filter($others, fn($a) => $a['start_date'] <= $date && $a['end_date'] >= $date);
            $dayText = $day->format('d.m.Y');
            if ($global > 0 && count($onDay) >= $global) {
                return t('leave.concurrent_limit_total', ['date' => $dayText, 'count' => $global, 'type' => $type['name']]);
            }
            foreach ($perArea > 0 ? $ownAreas : [] as $area) {
                $inArea = array_filter($onDay, fn($a) => in_array($area, $areasByEmployee[$a['employee_id']] ?? [], true));
                if (count($inArea) >= $perArea) {
                    $name = $areaNames[$area] ?? $area;
                    return t('leave.concurrent_limit_area', [
                        'date' => $dayText, 'area' => $name, 'count' => $perArea, 'type' => $type['name'],
                    ]);
                }
            }
        }
        return null;
    }

    /**
     * Active colleagues from the same areas (possible substitutes)
     *
     * @return list<array{id: string, name: string}>
     */
    private function colleagues(string $employeeId): array {
        $stmt = $this->db->prepare("
            SELECT DISTINCT k.id, k.name
            FROM employees k, employees ich
            WHERE ich.id = ? AND k.id != ich.id AND k.active = 1
              AND EXISTS (
                  SELECT 1 FROM employee_areas kb JOIN employee_areas ib ON ib.area_id = kb.area_id
                  WHERE kb.employee_id = k.id AND ib.employee_id = ich.id
              )
            ORDER BY k.name
        ");
        $stmt->execute([$employeeId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * A type that needs no approval is approved right away; otherwise per the
     * settings (auto-approval, only without planned shifts, only types with an
     * allowance, whose coverage assessRequest has already checked).
     */
    private function shouldAutoApprove(string $employeeId, array $data, array $settings): bool {
        $stmt = $this->db->prepare("SELECT requires_approval, has_allowance FROM absence_types WHERE id = ?");
        $stmt->execute([$data['type_id']]);
        $type = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$type) {
            return false;
        }
        if ((int)$type['requires_approval'] === 0) {
            return true;
        }
        if ($settings['auto_approve'] !== '1') {
            return false;
        }
        if ($settings['auto_approve_only_without_shift'] !== '0'
            && !empty($this->validationService->checkAvailability($employeeId, $data['start_date'], $data['end_date'])['conflicts'])) {
            return false;
        }
        return $settings['auto_approve_only_with_allowance'] === '0' || !empty($type['has_allowance']);
    }

    /**
     * Approves a request just submitted: logs it and notifies the employee and
     * scheduling (planned shifts in the period).
     *
     * @return array<string, mixed>|null warning about planned shifts
     */
    private function autoApprove(array $user, int $id): ?array {
        if (!$this->requestService->approve($id, 'system')) {
            return null;
        }
        $stmt = $this->db->prepare("SELECT * FROM absences WHERE id = ?");
        $stmt->execute([$id]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->logOwnRequest($user, 'request_auto_approve', $request);
        $this->notificationService->notifyRequestDecided($id, true);
        return (new ShiftConflictService($this->db, $this->notifier()))->checkAbsence($user, (string)$request['employee_id'], $request['start_date'], $request['end_date'],
            t('leave.auto_approved_event'), t('leave.auto_approved_shifts_planned'));
    }

    /** The employee's own request, otherwise 404 */
    private function ownRequest(string $employeeId, $requestId): array {
        $stmt = $this->db->prepare("SELECT * FROM absences WHERE id = ? AND employee_id = ?");
        $stmt->execute([is_scalar($requestId) ? (int)$requestId : 0, $employeeId]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$request) {
            $this->fail(t('leave.request_not_found'), 404);
        }
        return $request;
    }

    /**
     * Logs an action of the employee on his own request (the employee ID is in
     * the data so the anonymisation finds it)
     */
    private function logOwnRequest(array $user, string $action, array $request, array $data = []): void {
        $stmt = $this->db->prepare("SELECT name FROM employees WHERE id = ?");
        $stmt->execute([$request['employee_id']]);
        $this->auditLog($action, 'absence', (string)$request['id'], (string)($stmt->fetchColumn() ?: $request['employee_id']), null, [
            'employee_id' => $request['employee_id'], 'type_id' => $request['type_id'],
            'start_date' => $request['start_date'], 'end_date' => $request['end_date'], 'days' => $request['days'],
        ] + $data, $user);
    }

    /** Leave blackouts touching the period that apply to the employee's areas */
    private function checkBlackouts($startDate, $endDate, $employeeId) {
        $stmt = $this->db->prepare("
            SELECT * FROM leave_blackouts
            WHERE start_date <= ? AND end_date >= ?
        ");
        $stmt->execute([$endDate, $startDate]);
        $blackouts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($blackouts)) return [];

        // Area-specific blackouts apply only to employees of the area
        $employeeAreas = null;
        $relevant = [];
        foreach ($blackouts as $blackout) {
            if (empty($blackout['area_id'])) {
                $relevant[] = $blackout;
                continue;
            }
            if ($employeeAreas === null) {
                $employeeAreas = EmployeeAreas::of($this->db, $employeeId);
            }
            if (in_array((string)$blackout['area_id'], $employeeAreas, true)) {
                $relevant[] = $blackout;
            }
        }
        return $relevant;
    }

    /**
     * Whether the request deadline for vacation of a year is still open
     * (null = current year). With the deadline 1 November no vacation for the
     * current year can be requested from 1 November on; vacation for later
     * years is always possible.
     */
    private function checkRequestDeadline($leaveYear = null) {
        $settings = Settings::all($this->db, 'leave');

        // Is the feature enabled?
        $deadlineEnabled = $settings['request_deadline_enabled'] === '1';
        if (!$deadlineEnabled) {
            return [
                'allowed' => true,
                'active' => false,
                'message' => t('leave.deadline_check_disabled')
            ];
        }

        $deadlineDay = (int)$settings['request_deadline_day'];
        $deadlineMonth = (int)$settings['request_deadline_month'];

        $currentYear = (int)date('Y');
        $leaveYear = $leaveYear ?? $currentYear;

        // Vacation for future years is always allowed
        if ($leaveYear > $currentYear) {
            return [
                'allowed' => true,
                'active' => true,
                'year' => $leaveYear
            ];
        }

        // Deadline in the year of the vacation
        $deadlineDate = sprintf('%04d-%02d-%02d', $leaveYear, $deadlineMonth, $deadlineDay);
        $today = date('Y-m-d');

        // Block once the deadline has passed
        if ($today >= $deadlineDate) {
            $monthNames = ['', t('leave.month_january'), t('leave.month_february'), t('leave.month_march'),
                t('leave.month_april'), t('leave.month_may'), t('leave.month_june'), t('leave.month_july'),
                t('leave.month_august'), t('leave.month_september'), t('leave.month_october'),
                t('leave.month_november'), t('leave.month_december')];
            return [
                'allowed' => false,
                'active' => true,
                'year' => $leaveYear,
                'message' => t('leave.request_deadline_passed', [
                    'year' => $leaveYear, 'day' => $deadlineDay, 'month' => $monthNames[$deadlineMonth],
                ]),
                'deadline' => $deadlineDate
            ];
        }

        return [
            'allowed' => true,
            'active' => true,
            'year' => $leaveYear,
            'deadline' => $deadlineDate
        ];
    }
}
