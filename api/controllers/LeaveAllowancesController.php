<?php
/**
 * Manage leave allowances: create and adjust. Usage comes from the absences
 * (LeaveAllowanceService::withUsage), the carry-over from the remaining
 * vacation of the previous year unless set by hand
 * (LeaveAllowanceService::withCarryOver).
 */
class LeaveAllowancesController extends BaseController {
    private LeaveAllowanceService $allowanceService;

    public function __construct($db) {
        parent::__construct($db);
        $this->allowanceService = new LeaveAllowanceService($db);
    }

    /**
     * GET /leave/admin/allowances
     * Allowances of all active employees for a year. For the current and future
     * years missing allowances are created (entitlement from the employee data);
     * earlier years only show stored ones.
     */
    public function list($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::LEAVE_ALLOWANCE_ROLES);
        $year = $this->yearFromInput($this->query());

        if ($year >= (int)date('Y')) {
            foreach ($this->db->query("SELECT id FROM employees WHERE active = 1")->fetchAll(PDO::FETCH_COLUMN) as $employeeId) {
                $this->allowanceService->initAllowancesForEmployee((string)$employeeId, $year);
            }
        }

        $stmt = $this->db->prepare("
            SELECT mk.*, m.name as employee_name,
                   at.name as type_name, at.color as type_color
            FROM leave_allowances mk
            JOIN employees m ON mk.employee_id = m.id
            JOIN absence_types at ON mk.absence_type_id = at.id
            WHERE mk.year = ?
            AND m.active = 1
            ORDER BY m.name, at.name
        ");
        $stmt->execute([$year]);

        return $this->ok($this->withCanEdit($user, $this->withAccount($stmt->fetchAll(PDO::FETCH_ASSOC))));
    }

    /**
     * can_edit per allowance: false for the user's own account when the
     * setting leave.self_approval does not allow changing it
     *
     * @param list<array<string, mixed>> $allowances
     * @return list<array<string, mixed>>
     */
    private function withCanEdit(array $user, array $allowances): array {
        $allowed = SelfApproval::allowed($this->db, $user);
        return array_map(function (array $allowance) use ($user, $allowed) {
            $allowance['can_edit'] = $allowed || !SelfApproval::isOwn($user, $allowance['employee_id']);
            return $allowance;
        }, $allowances);
    }

    /**
     * Carry-over, usage from the absences and availability including expiry
     *
     * @param list<array<string, mixed>> $allowances
     * @return list<array<string, mixed>>
     */
    private function withAccount(array $allowances): array {
        return array_map(
            [$this->allowanceService, 'calculateAvailability'],
            $this->allowanceService->withUsage($this->allowanceService->withCarryOver($allowances))
        );
    }

    /** Year from the input (default: the current one), 2000 to 2100, otherwise 400 */
    private function yearFromInput(Input $input): int {
        return $input->int('year', (int)date('Y'), 2000, 2100);
    }

    /**
     * Days ($min to 366) from the input, $default if not given. No value, empty
     * text or out of range: 400 with $message; not a number: 400 invalid_input.
     */
    private function daysFromInput(Input $input, string $field, ?float $default, string $message, float $min = 0.0): float {
        $days = $input->raw($field) === '' ? null : $input->float($field, $default);
        if ($days === null || $days < $min || $days > 366) {
            $this->fail(t($message), 400);
        }
        return $days;
    }

    /**
     * POST /leave/admin/allowances
     * Sets the leave entitlement of an employee for a year (new or changed).
     * It counts as set by hand: changed employee data leave it alone, and it
     * counts even without presence in the year (requires_presence = 0). Other
     * years keep following the annual leave from the employee data.
     */
    public function create($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::LEAVE_ALLOWANCE_ROLES);

        $input = $this->body();
        $employeeId = $input->string('employee_id');
        $year = $this->yearFromInput($input);

        if ($employeeId === '') {
            $this->fail(t('leave.employee_id_required'), 400);
        }
        $this->scope($user)->requireEmployee($employeeId);
        SelfApproval::check($this->db, $user, $employeeId);
        $entitlement = $this->daysFromInput($input, 'entitlement', 30.0, 'leave.entitlement_invalid');

        $checkStmt = $this->db->prepare("
            SELECT id FROM leave_allowances
            WHERE employee_id = ? AND absence_type_id = 'vacation' AND year = ?
        ");
        $checkStmt->execute([$employeeId, $year]);
        $existing = $checkStmt->fetch();

        if ($existing) {
            $this->db->prepare("
                UPDATE leave_allowances
                SET entitlement = ?, entitlement_manual = 1, requires_presence = 0, updated_at = CURRENT_TIMESTAMP
                WHERE id = ?
            ")->execute([$entitlement, $existing['id']]);
            $allowanceId = $existing['id'];
            $action = 'updated';
        } else {
            $this->db->prepare("
                INSERT INTO leave_allowances
                (employee_id, absence_type_id, year, entitlement, entitlement_manual)
                VALUES (?, 'vacation', ?, ?, 1)
            ")->execute([$employeeId, $year, $entitlement]);
            $allowanceId = $this->db->lastInsertId();
            $action = 'created';
        }

        AuditService::logForEmployee($this->db, $user, 'allowance_update', 'leave_allowance', (string)$allowanceId, $employeeId, [
            'year' => $year, 'entitlement' => $entitlement,
        ]);

        return $this->ok([
            'id' => $allowanceId,
            'action' => $action
        ]);
    }

    /**
     * GET /leave/admin/allowances/employee/{id}
     * Allowances of a single employee
     */
    public function listForEmployee($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::LEAVE_ALLOWANCE_ROLES);

        $employeeId = $params['id'];
        $this->scope($user)->requireEmployee($employeeId);
        $year = $this->yearFromInput($this->query());

        $stmt = $this->db->prepare("
            SELECT mk.*, at.name as type_name, at.color as type_color
            FROM leave_allowances mk
            JOIN absence_types at ON mk.absence_type_id = at.id
            WHERE mk.employee_id = ? AND mk.year = ?
            ORDER BY at.name
        ");
        $stmt->execute([$employeeId, $year]);
        return $this->ok($this->withCanEdit($user, $this->withAccount($stmt->fetchAll(PDO::FETCH_ASSOC))));
    }

    /**
     * PUT /leave/admin/allowances/{id}
     * Changes entitlement, carry-over and expiry date of an allowance. A changed
     * carry-over counts as set by hand and no longer follows the previous year;
     * carry_over_manual = 0 (with an unchanged value) releases it again.
     * Without carry_over_expires_on the stored date stays (without a date the
     * one from the settings applies); carry_over_no_expiry = 1 stores
     * "no expiry", a date lifts it. An account edited by hand counts even
     * without presence in the year (requires_presence = 0).
     */
    public function update($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::LEAVE_ALLOWANCE_ROLES);
        $allowanceId = $params['id'];
        $input = $this->body();

        $stmt = $this->db->prepare("SELECT * FROM leave_allowances WHERE id = ?");
        $stmt->execute([$allowanceId]);
        $allowance = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$allowance) {
            $this->fail(t('leave.allowance_not_found'), 404);
        }
        $this->scope($user)->requireEmployee($allowance['employee_id']);
        SelfApproval::check($this->db, $user, $allowance['employee_id']);
        $year = (int)$allowance['year'];
        $current = $this->allowanceService->withCarryOver([$allowance])[0];

        $entitlement = $this->daysFromInput($input, 'entitlement', null, 'leave.entitlement_invalid');
        // Without a value the previous carry-over stays (even a derived one)
        // Negative: leave taken in advance (overdrawn previous year)
        $carryOver = $this->daysFromInput($input, 'carry_over', (float)$current['carry_over'], 'leave.carry_over_invalid', -366.0);
        $entitlementManual = $input->bool('entitlement_manual', true) ? 1 : 0;
        $carryOverChanged = abs($carryOver - (float)$current['carry_over']) > 0.001;
        $carryOverManual = $input->bool('carry_over_manual', (bool)$current['carry_over_manual']) || $carryOverChanged;
        // A frozen value stays marked as frozen until someone changes it
        $frozen = $carryOverManual && !$carryOverChanged && (int)$current['carry_over_frozen'] === 1 ? 1 : 0;

        // Explicit null or empty clears the date; without the field the stored one stays.
        // carry_over_no_expiry = 1: no expiry, whatever the settings say
        $expiresOn = $allowance['carry_over_expires_on'];
        $noExpiry = $input->bool('carry_over_no_expiry', (bool)$allowance['carry_over_no_expiry']);
        if ($this->body()->given('carry_over_expires_on')) {
            $expiresOn = $input->stringOrNull('carry_over_expires_on');
            $expiresOn = $expiresOn === '' ? null : $expiresOn;
            if ($expiresOn !== null && (!is_date($expiresOn) || $expiresOn < "$year-01-01")) {
                $this->fail(t('leave.carry_over_expiry_invalid', ['year' => $year]), 400);
            }
            // A date ends "no expiry"
            $noExpiry = $noExpiry && $expiresOn === null;
        }
        if ($noExpiry) {
            $expiresOn = null;
        }

        $this->db->prepare("
            UPDATE leave_allowances
            SET entitlement = ?, carry_over = ?, carry_over_frozen = ?, carry_over_expires_on = ?, carry_over_no_expiry = ?,
                entitlement_manual = ?, requires_presence = 0, updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ")->execute([$entitlement, $carryOverManual ? $carryOver : null, $frozen, $expiresOn, $noExpiry ? 1 : 0,
            $entitlementManual, $allowanceId]);

        AuditService::logForEmployee($this->db, $user, 'allowance_update', 'leave_allowance', (string)$allowanceId, $allowance['employee_id'], [
            'year' => $year, 'entitlement' => $entitlement, 'carry_over' => $carryOverManual ? $carryOver : null,
            'carry_over_expires_on' => $expiresOn, 'carry_over_no_expiry' => $noExpiry,
        ]);

        return $this->ok();
    }
}
