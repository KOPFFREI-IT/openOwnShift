<?php
/**
 * LeaveAdminController - leave management: decide requests and
 * cancellations, leave settings, leave blackouts, team overview
 */

class LeaveAdminController extends BaseController {
    /** Longest rejection reason (characters) */
    private const MAX_REASON = 1000;

    private LeaveRequestService $requestService;
    private NotificationService $notificationService;
    private LeaveAllowanceService $allowanceService;
    private ValidationService $validationService;

    public function __construct($db) {
        parent::__construct($db);
        $this->requestService = new LeaveRequestService($db);
        $this->notificationService = new NotificationService($db);
        $this->allowanceService = new LeaveAllowanceService($db);
        $this->validationService = new ValidationService($db);
    }

    /**
     * GET /leave/admin/requests
     * All requests with optional pagination and filters
     *
     * Query parameters:
     * - status: comma-separated list of statuses (default: 'requested')
     * - type_id: optional, filter by absence type
     * - page: optional, page number (1-based)
     * - per_page: optional, entries per page (default: 20)
     * - year: optional, filter by year (by start_date)
     * - month: optional, filter by month (1-12)
     * - week: optional, filter by calendar week (1-53)
     */
    public function listRequests($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::MANAGING_ROLES);

        $query = $this->query();
        // Statuses comma-separated ("a,b") or as a list (status[]=a); list_from_query handles both
        $statuses = list_from_query($query->raw('status')) ?? [AbsenceStatus::REQUESTED];
        $typeId = $query->stringOrNull('type_id');
        $page = $query->has('page') ? max(1, $query->int('page', 1)) : null;
        $perPage = max(1, min(100, $query->int('per_page', 20)));
        $year = $query->int('year', null, 2000, 2100);
        $month = $query->int('month', null, 1, 12);
        $week = $query->int('week', null, 1, 53);

        $placeholders = implode(',', array_fill(0, count($statuses), '?'));

        $filters = '';
        $queryParams = $statuses;

        if ($typeId) {
            $filters .= ' AND a.type_id = ?';
            $queryParams[] = $typeId;
        }

        // Year filter (not with a week filter: ISO week 1 may start in December of
        // the previous year, the week's date range already defines the year)
        if ($year && !$week) {
            $filters .= ' AND strftime("%Y", a.start_date) = ?';
            $queryParams[] = (string)$year;
        }

        // Month filter (only with a year)
        if ($month && $year) {
            $filters .= ' AND strftime("%m", a.start_date) = ?';
            $queryParams[] = sprintf('%02d', $month);
        }

        // Week filter (only with a year): Monday to Sunday of the ISO week
        if ($week && $year) {
            [$year, $week] = $this->week($year, $week);
            $monday = new DateTime();
            $monday->setISODate($year, $week, 1);
            $sunday = (clone $monday)->modify('+6 days');
            $filters .= ' AND a.start_date BETWEEN ? AND ?';
            $queryParams[] = $monday->format('Y-m-d');
            $queryParams[] = $sunday->format('Y-m-d');
        }

        // Area managers see the requests of the employees in their areas
        $filters .= $this->scope($user)->employeeSql('m.id', $queryParams);

        // With pagination
        if ($page !== null) {
            // Total count first
            $countStmt = $this->db->prepare("
                SELECT COUNT(*) as total
                FROM absences a
                JOIN absence_types at ON a.type_id = at.id
                JOIN employees m ON a.employee_id = m.id
                WHERE a.status IN ($placeholders)
                $filters
            ");
            $countStmt->execute($queryParams);
            $total = (int)$countStmt->fetch(PDO::FETCH_ASSOC)['total'];

            $totalPages = ceil($total / $perPage);
            $offset = ($page - 1) * $perPage;

            // Rows with LIMIT/OFFSET
            $stmt = $this->db->prepare("
                SELECT a.*, at.name as type_name, at.color as type_color,
                       m.name as employee_name,
                       m_substitute.name as substitute_name,
                       sg.label as special_leave_reason, sg.requires_proof
                FROM absences a
                JOIN absence_types at ON a.type_id = at.id
                JOIN employees m ON a.employee_id = m.id
                LEFT JOIN employees m_substitute ON a.substitute_id = m_substitute.id
                LEFT JOIN special_leave_reasons sg ON a.special_leave_reason_id = sg.id
                WHERE a.status IN ($placeholders)
                $filters
                ORDER BY a.start_date DESC, COALESCE(a.requested_at, a.start_date) DESC
                LIMIT ? OFFSET ?
            ");
            $queryParams[] = $perPage;
            $queryParams[] = $offset;
            $stmt->execute($queryParams);

            return $this->ok([
                'items' => $this->withCanDecide($user, $stmt->fetchAll(PDO::FETCH_ASSOC)),
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'total_pages' => $totalPages
                ]
            ]);
        } else {
            // Without pagination: the open requests, oldest first
            $stmt = $this->db->prepare("
                SELECT a.*, at.name as type_name, at.color as type_color,
                       m.name as employee_name,
                       m_substitute.name as substitute_name,
                       sg.label as special_leave_reason, sg.requires_proof
                FROM absences a
                JOIN absence_types at ON a.type_id = at.id
                JOIN employees m ON a.employee_id = m.id
                LEFT JOIN employees m_substitute ON a.substitute_id = m_substitute.id
                LEFT JOIN special_leave_reasons sg ON a.special_leave_reason_id = sg.id
                WHERE a.status IN ($placeholders)
                $filters
                ORDER BY COALESCE(a.requested_at, a.start_date) ASC, a.start_date ASC
            ");
            $stmt->execute($queryParams);

            return $this->ok($this->withCanDecide($user, $stmt->fetchAll(PDO::FETCH_ASSOC)));
        }
    }

    /**
     * can_decide per request: false for the user's own requests when the
     * setting leave.self_approval does not allow deciding them
     *
     * @param list<array<string, mixed>> $requests
     * @return list<array<string, mixed>>
     */
    private function withCanDecide(array $user, array $requests): array {
        $allowed = SelfApproval::allowed($this->db, $user);
        return array_map(function (array $request) use ($user, $allowed) {
            $request['can_decide'] = $allowed || !SelfApproval::isOwn($user, $request['employee_id']);
            return $request;
        }, $requests);
    }

    /**
     * Request for a decision: 404 if it does not exist, 403 if it belongs to no
     * employee of the user's areas, 403 self_approval if it is the user's own
     * and the setting leave.self_approval does not allow that
     *
     * @return array<string, mixed> row from absences
     */
    private function requestInScope(array $user, $requestId): array {
        $stmt = $this->db->prepare("SELECT * FROM absences WHERE id = ?");
        $stmt->execute([is_scalar($requestId) ? (int)$requestId : 0]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$request) {
            $this->fail(t('leave.request_not_found'), 404);
        }
        $this->scope($user)->requireEmployee($request['employee_id']);
        SelfApproval::check($this->db, $user, $request['employee_id']);
        return $request;
    }

    /** Reason from the input (empty = none), otherwise 400 */
    private function reasonFromInput(): ?string {
        $reason = $this->body()->stringOrNull('reason');
        if ($reason !== null && mb_strlen($reason) > self::MAX_REASON) {
            $this->fail(t('leave.decision_reason_invalid', ['max' => self::MAX_REASON]), 400);
        }
        return $reason !== null && trim($reason) !== '' ? trim($reason) : null;
    }

    /** @return never */
    private function alreadyDecided() {
        $this->fail(t('leave.request_already_decided'), 409);
    }

    /**
     * POST /leave/admin/requests/{id}/approve
     * Approves an open request. Warns about planned shifts in the period and
     * about an overdrawn allowance (in every year the request touches).
     */
    public function approve($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::MANAGING_ROLES);
        $request = $this->requestInScope($user, $params['id'] ?? null);
        $requestId = (int)$request['id'];
        if ($request['status'] !== AbsenceStatus::REQUESTED) {
            $this->alreadyDecided();
        }

        // Check and approve under a write lock so that no company holidays or
        // absences entered by planning come in between
        $this->transaction(function () use ($request, $requestId, $user) {
            // Effective absences entered meanwhile (e.g. company holidays) in the period
            $overlaps = $this->validationService->overlappingAbsences((string)$request['employee_id'],
                $request['start_date'], $request['end_date'], exceptId: $requestId, effectiveOnly: true);
            if ($overlaps) {
                $this->fail(ValidationService::overlapMessage($overlaps), 409);
            }
            if (!$this->requestService->approve($requestId, $user['username'])) {
                $this->alreadyDecided();
            }
        });
        AuditService::logForEmployee($this->db, $user, 'request_approve', 'absence', (string)$requestId, $request['employee_id'], [
            'start_date' => $request['start_date'], 'end_date' => $request['end_date'], 'days' => $request['days'],
        ]);

        // Notify the employee (NotificationService checks the switch)
        $this->notificationService->notifyRequestDecided($requestId, true);

        $result = ['warning' => null, 'allowance_warning' => null];
        // Shifts planned in the period: warning and mail to scheduling
        $warning = (new ShiftConflictService($this->db, $this->notifier()))->checkAbsence($user, (string)$request['employee_id'], $request['start_date'], $request['end_date'],
            t('leave.approved_event'), t('leave.approved_shifts_planned'));
        if ($warning) {
            $result['warning'] = $warning;
        }
        $allowanceWarning = $this->allowanceWarning($request);
        if ($allowanceWarning) {
            $result['allowance_warning'] = $allowanceWarning;
        }

        return $this->ok($result);
    }

    /**
     * Warning when an approved request overdraws its allowance (e.g. a request
     * from before the allowance was cut, or several open requests in parallel):
     * per year the request touches and, for vacation, per later year that goes
     * below zero through the lower carry-over
     *
     * @return array{kind: string, message: string, years: array<int, float>}|null years: year => available
     */
    private function allowanceWarning(array $request): ?array {
        $typeId = $this->allowanceService->allowanceTypeOf($request);
        if ($typeId === null) {
            return null;
        }
        $texts = [];
        $years = [];
        $requestYears = array_keys($this->allowanceService->daysPerYear($request));
        foreach ($requestYears as $year) {
            $allowance = $this->allowanceService->allowancesOf((string)$request['employee_id'], $year)[$typeId] ?? null;
            if ($allowance && $allowance['available'] < -0.001) {
                $years[$year] = $allowance['available'];
                $texts[] = t('leave.allowance_exceeded', [
                    'type' => $allowance['type_name'], 'year' => (int)$year,
                    'days' => number_format(abs($allowance['available']), 1, ',', ''),
                ]);
            }
        }
        // Less remaining vacation also means less carry-over into later years that are already booked
        if ($typeId === 'vacation') {
            $employeeId = (string)$request['employee_id'];
            $lastYear = max($requestYears);
            $overdrawn = LeaveAllowanceService::overdrawnYears(
                $this->allowanceService->laterYearsAvailable($employeeId, $lastYear, 'available', [], [(int)$request['id']]),
                $this->allowanceService->laterYearsAvailable($employeeId, $lastYear, 'available')
            );
            foreach ($overdrawn as $year => $available) {
                $years[$year] = $available;
                $texts[] = t('leave.allowance_exceeded_later', [
                    'year' => $year, 'days' => number_format(abs($available), 1, ',', ''),
                ]);
            }
        }
        return $texts ? ['kind' => 'allowance_exceeded', 'message' => implode(' ', $texts), 'years' => $years] : null;
    }

    /**
     * POST /leave/admin/requests/{id}/reject
     * Rejects an open request
     */
    public function reject($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::MANAGING_ROLES);
        $request = $this->requestInScope($user, $params['id'] ?? null);
        $reason = $this->reasonFromInput();

        if (!$this->requestService->reject((int)$request['id'], $user['username'], $reason)) {
            $this->alreadyDecided();
        }
        AuditService::logForEmployee($this->db, $user, 'request_reject', 'absence', (string)$request['id'], $request['employee_id'], [
            'start_date' => $request['start_date'], 'end_date' => $request['end_date'], 'reason' => $reason,
        ]);
        $this->notificationService->notifyRequestDecided($request['id'], false, $reason);

        return $this->ok();
    }

    /**
     * GET /leave/admin/count
     * Counts open requests (for the badge)
     */
    public function countPending($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::MANAGING_ROLES);

        // Open are requests and cancellation requests (both wait for a decision)
        $sqlParams = [AbsenceStatus::REQUESTED, AbsenceStatus::CANCEL_REQUESTED];
        $stmt = $this->db->prepare("
            SELECT COUNT(*) FROM absences a JOIN employees m ON m.id = a.employee_id
            WHERE a.status IN (?, ?)" . $this->scope($user)->employeeSql('m.id', $sqlParams)
            . $this->notOwnSql($user, $sqlParams));
        $stmt->execute($sqlParams);

        return $this->ok(['count' => (int)$stmt->fetchColumn()]);
    }

    /** SQL condition without the user's own requests if they may not decide them (leave.self_approval) */
    private function notOwnSql(array $user, array &$params): string {
        if (empty($user['employee_id']) || SelfApproval::allowed($this->db, $user)) {
            return '';
        }
        $params[] = (string)$user['employee_id'];
        return ' AND a.employee_id != ?';
    }

    /**
     * GET /settings/leave
     * Leave settings
     */
    public function getSettings($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::MANAGING_ROLES);

        $settings = Settings::all($this->db, 'leave');

        return $this->ok($settings);
    }

    /**
     * PUT /settings/leave
     * Saves the leave settings. If a setting of the leave rule changes
     * (LeaveRules::KEYS), the closed years keep the rules so far
     * (rules_kept_years: years newly stored for that); the entitlement of the
     * current and later years follows the new rule unless adjusted by hand or
     * otherwise (entitlements_updated).
     * Changes that would set the entitlement of accounts end with 409
     * entitlements_change (count, year) and save nothing, unless
     * confirm_entitlements is set.
     */
    public function updateSettings($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $confirmed = $this->body()->bool('confirm_entitlements');
        $values = $this->input;
        unset($values['confirm_entitlements']);
        $newValues = $this->checked(fn() => Settings::check('leave', $values));
        $currentYear = (int)date('Y');
        $changed = [];
        $oldRule = [];
        // Past years stay fixed: the rules so far are kept for the
        // closed years, the new ones apply from the current year (the carry-over into it still
        // expires under the rule of the previous year)
        [[$checked, $keptYears], $entitlementsUpdated] = $this->transaction(function () use ($values, $newValues, $currentYear, $confirmed, &$changed, &$oldRule) {
            $oldValues = Settings::all($this->db, 'leave');
            foreach (array_intersect_key($newValues, array_flip(LeaveRules::KEYS)) as $key => $value) {
                if ($value !== $oldValues[$key]) {
                    $changed[] = $key;
                }
            }
            if (!$changed) {
                return [[$this->saveSettings('leave', $values), []], 0];
            }
            $oldRule = array_intersect_key($oldValues, array_flip(LeaveRules::KEYS));
            $keptYears = LeaveRules::keepClosedYears($this->db, $currentYear);
            $result = $this->allowanceService->applyNewRule($currentYear,
                fn() => [$this->saveSettings('leave', $values), $keptYears]);
            // Ask first: the failure rolls the whole change back
            if ($result[1] > 0 && !$confirmed) {
                $this->fail(t('leave.entitlements_change', ['count' => $result[1], 'year' => $currentYear]), 409,
                    'entitlements_change', ['count' => $result[1], 'year' => $currentYear]);
            }
            return $result;
        });
        $this->auditLog('settings_leave_update', 'settings', 'leave', t('audit.leave_settings'), null, $checked);
        if ($keptYears) {
            $this->auditLog('leave_rules_keep', 'settings', 'leave', t('audit.leave_rules_kept'), null, [
                'years' => $keptYears, 'rules' => $oldRule, 'changed_settings' => $changed, 'entitlements_updated' => $entitlementsUpdated,
            ]);
        }
        $recalculated = isset($checked['counted_weekdays']) ? $this->allowanceService->recalculateDays(t('audit.recalc_counted_weekdays'), $this->currentUser()) : 0;

        return $this->ok([
            'recalculated' => $recalculated,
            'rules_kept_years' => $keptYears,
            'entitlements_updated' => $entitlementsUpdated,
        ]);
    }

    // ========== LEAVE BLACKOUTS ==========

    /**
     * GET /leave/admin/blackouts
     * Leave blackouts
     */
    public function listBlackouts($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::LEAVE_ALLOWANCE_ROLES);

        $stmt = $this->db->query("
            SELECT s.*, b.name as area_name
            FROM leave_blackouts s
            LEFT JOIN areas b ON s.area_id = b.id
            ORDER BY s.start_date ASC
        ");

        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * POST /leave/admin/blackouts
     * Creates a leave blackout (for all or for one area). It only applies to
     * vacation requests, not to special leave and other types.
     */
    public function createBlackout($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::LEAVE_ALLOWANCE_ROLES);
        $input = $this->body();

        // Required fields + date format + kind whitelist
        $from = $input->string('start_date');
        $to = $input->string('end_date');
        $label = trim($input->string('label'));
        $kind = $input->string('kind', 'block');
        $areaId = $input->stringOrNull('area_id');
        if ($from === '' || $to === '' || $label === '') {
            $this->fail(t('leave.blackout_fields_required'), 400);
        }
        if (mb_strlen($label) > 100) {
            $this->fail(t('leave.label_too_long'), 400);
        }
        if (!is_date($from) || !is_date($to)) {
            $this->fail(t('leave.date_format_invalid'), 400);
        }
        if ($from > $to) {
            $this->fail(t('leave.start_after_end'), 400);
        }
        if (!in_array($kind, ['block', 'warning'], true)) {
            $this->fail(t('leave.blackout_kind_invalid'), 400);
        }
        if ($areaId === '' || $areaId === null) {
            $areaId = null;
        } else {
            AreaScope::requireAreaExists($this->db, $areaId);
        }

        $this->db->prepare("
            INSERT INTO leave_blackouts
            (start_date, end_date, label, area_id, kind, created_by)
            VALUES (?, ?, ?, ?, ?, ?)
        ")->execute([$from, $to, $label, $areaId, $kind, $user['username']]);
        $id = (int)$this->db->lastInsertId();
        $this->auditLog('leave_blackout_create', 'leave_blackout', (string)$id, $label, null, [
            'start_date' => $from, 'end_date' => $to, 'kind' => $kind, 'area_id' => $areaId,
        ]);

        return $this->ok(['id' => $id]);
    }

    /**
     * DELETE /leave/admin/blackouts/{id}
     * Deletes a leave blackout
     */
    public function deleteBlackout($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::LEAVE_ALLOWANCE_ROLES);

        $stmt = $this->db->prepare("SELECT * FROM leave_blackouts WHERE id = ?");
        $stmt->execute([$params['id'] ?? null]);
        $blackout = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$blackout) {
            $this->fail(t('leave.blackout_not_found'), 404);
        }

        $this->db->prepare("DELETE FROM leave_blackouts WHERE id = ?")->execute([$blackout['id']]);
        $this->auditLog('leave_blackout_delete', 'leave_blackout', (string)$blackout['id'], $blackout['label'], [
            'start_date' => $blackout['start_date'], 'end_date' => $blackout['end_date'], 'kind' => $blackout['kind'], 'area_id' => $blackout['area_id'],
        ]);

        return $this->ok();
    }

    // ========== CANCELLATIONS ==========

    /**
     * POST /leave/admin/requests/{id}/cancel-approve
     * Approves the cancellation of an approved absence. If it has started, it
     * ends yesterday and the days taken until then stay booked; if it is over
     * already, it stays as it is.
     */
    public function approveCancellation($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::MANAGING_ROLES);
        $request = $this->requestInScope($user, $params['id'] ?? null);
        $requestId = (int)$request['id'];
        if ($request['status'] !== AbsenceStatus::CANCEL_REQUESTED) {
            $this->alreadyDecided();
        }

        $today = date('Y-m-d');
        $started = $request['start_date'] < $today;
        $over = $request['end_date'] < $today;
        $newEnd = min($request['end_date'], date('Y-m-d', strtotime('-1 day')));
        // If the absence ends as planned (already over), its half last day stays
        $halfDayEnd = $over ? (int)$request['half_day_end'] : 0;

        if ($started) {
            $remainingDays = (float)$this->validationService->calculateWorkdays(
                $request['start_date'], $newEnd, !empty($request['half_day_start']), (bool)$halfDayEnd, $request['employee_id']
            );
            $stmt = $this->db->prepare("
                UPDATE absences
                SET status = ?, end_date = ?, days = ?, half_day_end = ?,
                    decided_by = ?, decided_at = CURRENT_TIMESTAMP
                WHERE id = ? AND status = ?
            ");
            $stmt->execute([AbsenceStatus::APPROVED, $newEnd, $remainingDays, $halfDayEnd,
                $user['username'], $requestId, AbsenceStatus::CANCEL_REQUESTED]);
        } else {
            $stmt = $this->db->prepare("
                UPDATE absences SET status = ?, decided_by = ?, decided_at = CURRENT_TIMESTAMP
                WHERE id = ? AND status = ?
            ");
            $stmt->execute([AbsenceStatus::CANCELLED, $user['username'], $requestId, AbsenceStatus::CANCEL_REQUESTED]);
        }
        if ($stmt->rowCount() === 0) {
            $this->alreadyDecided();
        }

        // Freed days get the company holidays that apply there (no gap)
        $freeFrom = $started ? $today : $request['start_date'];
        if ($freeFrom <= $request['end_date']) {
            (new CompanyHolidayService($this->db))->fillGaps((string)$request['employee_id'], $freeFrom, $request['end_date']);
        }
        AuditService::logForEmployee($this->db, $user, 'cancellation_approve', 'absence', (string)$requestId, $request['employee_id'], [
            'start_date' => $request['start_date'], 'end_date' => $request['end_date'],
        ] + ($started ? ['new_end_date' => $newEnd] : []));
        $this->notificationService->notifyCancellationApproved($requestId);

        return $this->ok([
            'message' => match (true) {
                $over => t('leave.cancellation_approved_past'),
                $started => t('leave.cancellation_approved_started', ['date' => date('d.m.Y', strtotime($newEnd))]),
                default => t('leave.cancellation_approved'),
            },
        ]);
    }

    /**
     * POST /leave/admin/requests/{id}/cancel-reject
     * Rejects the cancellation: the absence stays approved
     */
    public function rejectCancellation($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::MANAGING_ROLES);
        $request = $this->requestInScope($user, $params['id'] ?? null);
        $reason = $this->reasonFromInput();

        // Only from "cancel_requested": a parallel approveCancellation does not win twice
        $stmt = $this->db->prepare("
            UPDATE absences
            SET status = ?, rejection_reason = ?, decided_by = ?, decided_at = CURRENT_TIMESTAMP
            WHERE id = ? AND status = ?
        ");
        $stmt->execute([AbsenceStatus::APPROVED, $reason, $user['username'], $request['id'], AbsenceStatus::CANCEL_REQUESTED]);
        if ($stmt->rowCount() === 0) {
            $this->alreadyDecided();
        }
        AuditService::logForEmployee($this->db, $user, 'cancellation_reject', 'absence', (string)$request['id'], $request['employee_id'], [
            'start_date' => $request['start_date'], 'end_date' => $request['end_date'], 'reason' => $reason,
        ]);
        $this->notificationService->notifyCancellationRejected($request['id'], $reason);

        return $this->ok();
    }

    /** Longest request period the team overview shows (days) */
    private const TEAM_OVERVIEW_MAX_DAYS = 366;
    /** Largest margin before and after the request period (days) */
    private const TEAM_OVERVIEW_MAX_MARGIN = 31;

    /**
     * GET /leave/admin/area-absences
     * Team overview for a request: absences of the other employees in the
     * period (± offset_days) for the calendar view. Area managers only see
     * employees of their areas.
     */
    public function areaAbsences($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::MANAGING_ROLES);

        $query = $this->query();
        $employeeId = $query->string('employee_id');
        $startDate = $query->string('start_date');
        $endDate = $query->string('end_date');
        $excludeId = $query->int('exclude_id');
        $offsetDays = filter_var($query->string('offset_days', '3'), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => self::TEAM_OVERVIEW_MAX_MARGIN]]);

        if ($employeeId === '' || $startDate === '' || $endDate === '') {
            $this->fail(t('leave.team_overview_fields_required'), 400);
        }
        if (!is_date($startDate) || !is_date($endDate) || $startDate > $endDate) {
            $this->fail(t('leave.team_overview_range_invalid'), 400);
        }
        if ((new DateTime($startDate))->diff(new DateTime($endDate))->days >= self::TEAM_OVERVIEW_MAX_DAYS) {
            $this->fail(t('leave.team_overview_range_too_long'), 400);
        }
        if ($offsetDays === false) {
            $this->fail(t('leave.team_overview_offset_invalid', ['max' => self::TEAM_OVERVIEW_MAX_MARGIN]), 400);
        }
        $this->scope($user)->requireEmployee($employeeId);

        // Extended period with offset
        $startDateTime = new DateTime($startDate);
        $endDateTime = new DateTime($endDate);
        $rangeFrom = (clone $startDateTime)->modify("-{$offsetDays} days")->format('Y-m-d');
        $rangeUntil = (clone $endDateTime)->modify("+{$offsetDays} days")->format('Y-m-d');

        // 1. Areas of the requester
        $stmt = $this->db->prepare("SELECT name FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$employee) {
            $this->fail(t('common.employee_not_found'), 404);
        }

        $areaIds = EmployeeAreas::of($this->db, (string)$employeeId);
        $requesterName = $employee['name'];

        // Area names
        $areaNames = [];
        if (!empty($areaIds)) {
            $areaPlaceholders = implode(',', array_fill(0, count($areaIds), '?'));
            $stmt = $this->db->prepare("SELECT id, name FROM areas WHERE id IN ($areaPlaceholders)");
            $stmt->execute($areaIds);
            $areaNames = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        }

        // 2. Absences of the other active employees in the extended period
        //    (area managers: only in their areas)
        $queryParams = [$employeeId, $rangeUntil, $rangeFrom];
        $sql = "
            SELECT a.id, a.employee_id, a.start_date, a.end_date, a.status, a.days,
                   m.name as employee_name,
                   at.name as type_name, at.color as type_color
            FROM absences a
            JOIN employees m ON a.employee_id = m.id
            JOIN absence_types at ON a.type_id = at.id
            WHERE a.employee_id != ? AND m.active = 1
            AND " . AbsenceStatus::sqlEffectiveOrOpen() . "
            AND a.start_date <= ?
            AND a.end_date >= ?
        " . $this->scope($user)->employeeSql('m.id', $queryParams);

        // Not the displayed request itself
        if ($excludeId !== null) {
            $sql .= " AND a.id != ?";
            $queryParams[] = $excludeId;
        }

        $stmt = $this->db->prepare($sql . " ORDER BY a.start_date ASC, m.name ASC");
        $stmt->execute($queryParams);
        $absences = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Colleagues: employees from an area of the requester
        $areasByEmployee = EmployeeAreas::all($this->db);
        foreach ($absences as &$a) {
            $a['is_colleague'] = (bool)array_intersect($areasByEmployee[$a['employee_id']] ?? [], $areaIds);
        }
        unset($a);

        // 3. Calendar data: every day of the range
        $calendarDays = [];
        $current = new DateTime($rangeFrom);
        $end = new DateTime($rangeUntil);
        while ($current <= $end) {
            $dateStr = $current->format('Y-m-d');
            $calendarDays[] = [
                'date' => $dateStr,
                'weekday' => (int)$current->format('N'), // 1=Mon, 7=Sun
                'in_request_range' => ($dateStr >= $startDate && $dateStr <= $endDate)
            ];
            $current->modify('+1 day');
        }

        // 4. Planned shifts of the requester in the request period
        $plannedShifts = $this->validationService->plannedShifts((string)$employeeId, $startDate, $endDate);

        return $this->ok([
            'requester' => $requesterName,
            'request_from' => $startDate,
            'request_until' => $endDate,
            'range_from' => $rangeFrom,
            'range_until' => $rangeUntil,
            'offset_days' => $offsetDays,
            'area_ids' => $areaIds,
            'area_names' => array_values($areaNames),
            'calendar_days' => $calendarDays,
            'absences' => $absences,
            'total_count' => count($absences),
            'colleague_count' => count(array_filter($absences, fn($a) => $a['is_colleague'])),
            'planned_shifts' => $plannedShifts,
            'shift_count' => count($plannedShifts)
        ]);
    }
}

