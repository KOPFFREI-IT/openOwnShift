<?php
/**
 * EmployeesController - employee master data, accounts, deletion and anonymization
 */
class EmployeesController extends BaseController {

    /**
     * Future shifts of an employee on days removed from their work days
     *
     * @param string $employeeId
     * @param array $oldWorkDays e.g. [1, 2, 3, 4, 5] (ISO weekdays)
     * @param array $newWorkDays e.g. [1, 2, 3, 4]
     * @return array the affected shifts
     */
    private function getShiftsOnRemovedWorkDays($employeeId, $oldWorkDays, $newWorkDays) {
        $removedDays = array_diff($oldWorkDays, $newWorkDays);
        
        if (empty($removedDays)) {
            return [];
        }
        
        // ISO weekday to SQLite strftime('%w') (0=Sun, 1=Mon, ..., 6=Sat)
        $sqliteDays = array_map(fn(int $day) => $day % 7, $removedDays);
        
        if (empty($sqliteDays)) {
            return [];
        }
        
        $placeholders = implode(',', array_fill(0, count($sqliteDays), '?'));
        $today = date('Y-m-d');
        
        $sql = "
            SELECT DISTINCT d.date, d.shift_id, d.week, d.year,
                   COALESCE(ws.name, ?) as shift_name
            FROM assignments d
            LEFT JOIN shifts ws ON d.shift_id = ws.id
            WHERE d.employee_id = ?
            AND d.date >= ?
            AND CAST(strftime('%w', d.date) AS INTEGER) IN ($placeholders)
            ORDER BY d.date ASC
        ";
        
        $params = [t('employees.shift_fallback'), $employeeId, $today];
        $params = array_merge($params, $sqliteDays);
        
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    /**
     * Warning object for shifts on removed work days
     */
    private function createWorkDaysConflictWarning($affectedShifts, $removedDays) {
        if (empty($affectedShifts)) {
            return null;
        }
        
        $removedShort = array_map(fn(int $t) => mb_substr(weekday_name($t), 0, 2), $removedDays);
        $daysText = implode(', ', $removedShort);
        
        return ShiftConflictService::warning(
            $affectedShifts,
            t('employees.shifts_on_removed_workdays', ['days' => $daysText]),
            ['removed_weekdays' => $removedDays]
        );
    }

    /**
     * An area manager changes master data, but not status and annual leave
     * (they stay central), and area memberships only for their own areas.
     *
     * @param array<string, mixed> $data from masterDataFromInput()
     * @return array<string, mixed> $data with status and annual leave as before
     */
    private function limitAreaManagerChanges(array $user, array $old, array $data): array {
        $data['active'] = (int)$old['active'];
        $data['annual_leave_days'] = $old['annual_leave_days'] === null ? null : (float)$old['annual_leave_days'];

        $ownAreas = $this->scope($user)->allowedAreas() ?? [];
        $foreignBefore = array_diff($old['area_ids'], $ownAreas);
        $foreignAfter = array_diff($data['area_ids'], $ownAreas);
        if (array_diff($foreignBefore, $foreignAfter) || array_diff($foreignAfter, $foreignBefore)) {
            $this->fail(t('employees.foreign_areas_locked'), 403);
        }
        return $data;
    }

    /**
     * Only admins hand out admin and area manager accounts (so planners cannot
     * give themselves or others more rights). An area manager needs at least
     * one area.
     *
     * @return list<string> area permissions of the account (area managers only)
     */
    private function checkRoleAssignment(array $user, string $role): array {
        if (in_array($role, ['admin', 'area_manager'], true) && $user['role'] !== 'admin') {
            $this->fail(t('employees.role_admin_only'), 403);
        }
        if ($role !== 'area_manager') {
            return [];
        }
        $areaIds = AreaScope::areaIdsFromInput($this->db, $this->body()->raw('area_permissions'));
        if (!$areaIds) {
            $this->fail(t('employees.area_manager_area_required'), 400);
        }
        return $areaIds;
    }

    /**
     * Invitation and "forgot password" go to the stored e-mail address. So only
     * an admin (or the employee in the portal) changes the address of an account
     * already in use; otherwise planning could set it to their own address and
     * take the account over. Planners may also correct a never used account
     * (they send the invitation anyway). An area manager changes the address
     * only as long as the employee has no user account.
     */
    private function checkEmailChange(array $user, $employeeId): void {
        if ($user['role'] === 'admin') {
            return;
        }
        $stmt = $this->db->prepare("SELECT last_login FROM users WHERE employee_id = ?");
        $stmt->execute([$employeeId]);
        $accountLogins = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($accountLogins && $user['role'] !== 'planner') {
            $this->fail(t('employees.email_change_planners_only'), 403);
        }
        if (array_filter($accountLogins, fn($lastLogin) => $lastLogin !== null)) {
            $this->fail(t('employees.email_change_used_account'), 403);
        }
    }

    /**
     * If the employee is linked to an account with more rights than "employee",
     * only an admin may change what affects the account: e-mail, status,
     * deletion, invitation (resets the password). Otherwise a planner could take
     * over an admin account via the invitation mail or remove it by deleting.
     */
    private function checkAccountProtection(array $user, $employeeId): void {
        if ($user['role'] === 'admin') {
            return;
        }
        $stmt = $this->db->prepare("SELECT 1 FROM users WHERE employee_id = ? AND role != 'employee'");
        $stmt->execute([$employeeId]);
        if ($stmt->fetchColumn()) {
            $this->fail(t('employees.account_protected'), 403);
        }
    }

    /**
     * Master data from the request, validated the same for create and update
     * (otherwise 400): name, weekly hours (0 to 80, with decimals), e-mail,
     * areas, work days (at least one; all if not given), flags, annual leave
     * (empty = default from the leave settings) and birth date.
     *
     * @return array<string, mixed> column => value
     */
    private function masterDataFromInput(): array {
        $e = $this->body();
        $name = trim($e->string('name'));
        if ($name === '' || mb_strlen($name) > 100) {
            $this->fail(t('employees.name_invalid'), 400);
        }
        // An empty field is not a number of hours (a missing one means 0)
        $hours = $e->raw('weekly_hours') === '' ? -1.0 : $e->float('weekly_hours', 0.0);
        if ($hours < 0 || $hours > 80) {
            $this->fail(t('employees.weekly_hours_invalid'), 400);
        }
        $email = $e->stringOrNull('email');
        if ($email !== null && ($email = trim($email)) !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->fail(t('common.email_invalid'), 400);
        }
        $work_days = $e->has('work_days') ? weekdays_from_input($e->list('work_days')) : [1, 2, 3, 4, 5, 6, 7];
        if ($work_days === null) {
            $this->fail(t('employees.work_days_invalid'), 400);
        }
        if ($work_days === []) {
            $this->fail(t('employees.work_days_required'), 400);
        }
        $annual_leave_days = $e->float('annual_leave_days');
        if ($annual_leave_days !== null && ($annual_leave_days < 0 || $annual_leave_days > 366)) {
            $this->fail(t('employees.annual_leave_invalid'), 400);
        }
        $birth_date = $e->stringOrNull('birth_date');
        if ($birth_date !== null && $birth_date !== '' && !is_date($birth_date)) {
            $this->fail(t('employees.birth_date_invalid'), 400);
        }
        $flag = fn(string $field, bool $default) => $e->bool($field, $default) ? 1 : 0;

        return [
            'name' => $name,
            'weekly_hours' => $hours,
            'email' => $email ?: null,
            'area_ids' => AreaScope::areaIdsFromInput($this->db, $e->raw('area_ids')),
            'can_lead' => $flag('can_lead', false),
            'active' => $flag('active', true),
            'work_days' => implode(',', $work_days),
            'work_days_strict' => $flag('work_days_strict', true),
            'works_holidays' => $flag('works_holidays', true),
            'works_holidays_strict' => $flag('works_holidays_strict', false),
            'annual_leave_days' => $annual_leave_days,
            'birth_date' => $birth_date ?: null,
        ];
    }

    /**
     * Changed master data for the audit log: old and new values of the changed
     * fields (the birth date only as "geändert")
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function changesForAudit(array $old, array $new): array {
        $before = [];
        $after = [];
        foreach ($new as $field => $value) {
            if (is_array($value) ? ($old[$field] ?? []) === $value : (string)($old[$field] ?? '') === (string)$value) {
                continue;
            }
            $secret = $field === 'birth_date';
            $before[$field] = $secret ? null : ($old[$field] ?? null);
            $after[$field] = $secret ? t('audit.value_changed') : $value;
        }
        return [$before, $after];
    }

    /**
     * GET /employees
     */
    public function list($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::MANAGING_ROLES);
        // Active or all employees; an area manager sees the employees of their areas
        $activeOnly = $this->query()->string('active_only') !== '0';
        $params = [];
        $stmt = $this->db->prepare(
            "SELECT * FROM employees WHERE " . ($activeOnly ? 'active = 1' : '1')
            . $this->scope($user)->employeeSql('employees.id', $params) . " ORDER BY name"
        );
        $stmt->execute($params);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $qualifications = (new QualificationService($this->db))->byEmployee();
        $areasByEmployee = EmployeeAreas::all($this->db);
        foreach ($rows as &$row) {
            $row['qualifications'] = $qualifications[$row['id']] ?? [];
            $row['area_ids'] = $areasByEmployee[$row['id']] ?? [];
            $row['can_lead'] = (bool)$row['can_lead'];
            $row['active'] = (bool)($row['active'] ?? 1);
            $row['anonymized'] = (bool)$row['anonymized'];

            $row['weekly_hours'] = (float)$row['weekly_hours'];

            $row['work_days'] = weekdays_of($row['work_days']) ?: [1, 2, 3, 4, 5, 6, 7];
            $row['work_days_strict'] = (bool)($row['work_days_strict'] ?? 1);

            $row['works_holidays'] = (bool)($row['works_holidays'] ?? 1);
            $row['works_holidays_strict'] = (bool)($row['works_holidays_strict'] ?? 0);
        }
        
        return $this->ok($rows);
    }
    
    /**
     * POST /employees
     * Admins and planners only
     */
    public function create($params = []): ApiResponse {
        $user = $this->requireAuth();
        if (!in_array($user['role'], self::PLANNER_ROLES, true)) {
            $this->fail(t('employees.forbidden'), 403);
        }

        $input = $this->body();
        $newId = $input->string('id');
        if (!is_id($newId)) {
            $this->fail(t('employees.id_invalid'), 400);
        }
        $stmt = $this->db->prepare("SELECT 1 FROM employees WHERE id = ?");
        $stmt->execute([$newId]);
        if ($stmt->fetchColumn()) {
            $this->fail(t('employees.id_taken'), 409);
        }

        $data = $this->masterDataFromInput();
        $qualifications = $this->qualificationsFromInput();

        // An active employee with the same name only after confirmation
        if (!$input->bool('confirm_duplicate_name')) {
            $stmtDup = $this->db->prepare("SELECT name FROM employees WHERE LOWER(name) = LOWER(?) AND active = 1");
            $stmtDup->execute([$data['name']]);
            $existing = $stmtDup->fetchColumn();
            if ($existing !== false) {
                $this->fail(t('employees.name_duplicate', ['name' => $existing]), 409, 'duplicate_name',
                    ['existing_name' => $existing]);
            }
        }

        // An account needs user name and password; only one of them is an input error
        $skipUserCreation = $input->bool('skip_user_creation');
        $username = $input->string('username');
        $password = $input->string('password');
        $role = $input->string('role', 'employee');
        // Read the flags before writing: an invalid value must not leave anything half created
        $mustChangePassword = $input->bool('must_change_password', true);
        $sendInvitation = $input->bool('send_invitation_email', $this->invitationByDefault());
        $createUser = !$skipUserCreation && !empty($username) && !empty($password);
        if (!$skipUserCreation && !$createUser && (!empty($username) || !empty($password))) {
            $this->fail(t('employees.account_credentials_incomplete'), 400);
        }

        // Check the account before the employee: role (only an admin hands out admin and area manager) and credentials
        $accountAreas = [];
        if ($createUser) {
            $accountAreas = $this->checkRoleAssignment($user, $role);
            $userValidation = $this->auth->validateNewUser([
                'username' => $username,
                'email' => $data['email'],
                'password' => $password
            ]);
            if (!$userValidation['valid']) {
                $this->fail($userValidation['error'], 400);
            }
        }

        $this->transaction(function () use ($newId, $data, $qualifications) {
            $columns = ['id' => $newId] + array_diff_key($data, ['area_ids' => true]);
            $this->db->prepare("INSERT INTO employees (" . implode(', ', array_keys($columns)) . ") VALUES ("
                . implode(', ', array_fill(0, count($columns), '?')) . ")")->execute(array_values($columns));
            EmployeeAreas::set($this->db, $newId, $data['area_ids']);
            if ($qualifications !== null) {
                (new QualificationService($this->db))->setForEmployee($newId, $qualifications);
            }
            // Allowances for the current year; without own annual leave the default applies (pro rata for part time)
            (new LeaveAllowanceService($this->db))->initAllowancesForEmployee($newId, (int)date('Y'));
            // Current and future company holidays for everyone apply to them as well
            (new CompanyHolidayService($this->db))->addForEmployee($newId);
        });

        $this->auditLog('employee_create', 'employee', $newId, $data['name'], null,
            array_diff_key($data, ['birth_date' => true]) + ['qualifications' => $qualifications]);

        if ($createUser) {
            try {
                $userResult = $this->auth->createUser([
                    'username' => $username,
                    'email' => $data['email'],
                    'password' => $password,
                    'role' => $role,
                    'employee_id' => $newId,
                    'must_change_password' => $mustChangePassword ? 1 : 0,
                    'area_permissions' => $accountAreas
                ]);

                if ($userResult['success']) {
                    $this->auditLog('user_create', 'user', $userResult['id'] ?? null, $username, null, [
                        'role' => $role, 'employee_id' => $newId,
                    ]);
                } else {
                    // The credentials were checked above; if it fails anyway, the employee stays without an account
                    $errorMsg = $userResult['error'] ?? $userResult['message'] ?? t('employees.unknown_error');
                    return $this->ok([
                        'warning' => t('employees.created_account_failed_reason', ['reason' => $errorMsg])
                    ]);
                }

                if ($sendInvitation && $data['email']) {
                    $emailWarning = $this->trySendInvitationEmail(
                        $data['email'],
                        $data['name'],
                        $username,
                        $password
                    );

                    if ($emailWarning) {
                        return $this->ok([
                            'warning' => $emailWarning
                        ]);
                    }
                }
            } catch (Exception $e) {
                error_log('Account for employee ' . $newId . ' not created: ' . $e->getMessage());
                return $this->ok([
                    'warning' => t('employees.created_account_failed')
                ]);
            }
        }

        return $this->ok();
    }
    
    /**
     * PUT /employees/{id}
     * Admins, planners and area managers for their areas
     */
    public function update($params = []): ApiResponse {
        $user = $this->requireAuth();
        if (!in_array($user['role'], self::SCHEDULING_ROLES, true)) {
            $this->fail(t('employees.forbidden'), 403);
        }

        $employeeId = $params['id'] ?? null;
        if (!$employeeId) {
            $this->fail(t('employees.id_required'), 400);
        }
        $this->scope($user)->requireEmployee($employeeId);

        $stmtOld = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $stmtOld->execute([$employeeId]);
        $oldData = $stmtOld->fetch(PDO::FETCH_ASSOC);
        if (!$oldData) {
            $this->fail(t('common.employee_not_found'), 404);
        }
        $this->lockAnonymized($oldData);
        $oldData['area_ids'] = EmployeeAreas::of($this->db, (string)$employeeId);
        $data = $this->masterDataFromInput();
        if ($user['role'] === 'area_manager') {
            $data = $this->limitAreaManagerChanges($user, $oldData, $data);
        }
        $emailChanged = (string)$data['email'] !== (string)$oldData['email'];
        if ($emailChanged || $data['active'] !== (int)$oldData['active']) {
            $this->checkAccountProtection($user, $employeeId);
        }
        if ($data['active'] === 0) {
            $this->checked(fn() => (new AccountService($this->db))->ensureAdminRemains(null, $employeeId));
        }
        if ($emailChanged) {
            $this->checkEmailChange($user, $employeeId);
        }
        // Annual leave and work days set the own leave entitlement: like the
        // leave account itself only as the setting leave.self_approval allows
        if ((float)($data['annual_leave_days'] ?? -1) !== (float)($oldData['annual_leave_days'] ?? -1)
            || $data['work_days'] !== (string)$oldData['work_days']
            || $data['work_days_strict'] !== (int)$oldData['work_days_strict']) {
            SelfApproval::check($this->db, $user, $employeeId);
        }
        $oldWorkDays = weekdays_of($oldData['work_days']) ?: [1, 2, 3, 4, 5, 6, 7];
        $newWorkDays = weekdays_of($data['work_days']);
        $qualifications = $this->qualificationsFromInput();
        // Annual leave under the old data, for a change of work days during the year
        $previousEntitlement = (new LeaveAllowanceService($this->db))->calculateEntitlement($oldData);
        $qualificationService = new QualificationService($this->db);
        $oldQualifications = $qualificationService->byEmployee()[$employeeId] ?? [];

        // Master data, e-mail (also in the account) and qualifications together or not at all
        $this->transaction(function () use ($qualifications, $qualificationService, $emailChanged, $employeeId, $data) {
            if ($emailChanged) {
                $this->checked(fn() => (new AccountService($this->db))->setEmail($employeeId, null, $data['email']));
            }
            $fields = array_diff_key($data, ['email' => true, 'area_ids' => true]);
            $this->db->prepare("UPDATE employees SET " . implode(' = ?, ', array_keys($fields)) . " = ? WHERE id = ?")
                ->execute(array_merge(array_values($fields), [$employeeId]));
            EmployeeAreas::set($this->db, (string)$employeeId, $data['area_ids']);
            if ($qualifications !== null) {
                $qualificationService->setForEmployee((string)$employeeId, $qualifications);
            }
            // Whoever leaves an area also leaves its pools
            AreaPools::prune($this->db, (string)$employeeId);
        });

        // Leave entitlement from the current year after a changed own (or cleared)
        // annual leave or changed work days (pro rata for part time). Changed
        // annual leave applies to the whole year, changed work days only from
        // today.
        $annualLeaveChanged = (float)($data['annual_leave_days'] ?? 0) !== (float)($oldData['annual_leave_days'] ?? 0);
        if ($annualLeaveChanged) {
            (new LeaveAllowanceService($this->db))->updateEntitlement((string)$employeeId, (int)date('Y'));
        } elseif ($data['annual_leave_days'] !== null || $oldData['annual_leave_days'] !== null
            || $data['work_days'] !== (string)$oldData['work_days'] || $data['work_days_strict'] !== (int)$oldData['work_days_strict']) {
            (new LeaveAllowanceService($this->db))->updateEntitlement((string)$employeeId, (int)date('Y'), $previousEntitlement, date('Y-m-d'));
        }
        // Reactivated: current and future company holidays for everyone apply to them as well
        if ($data['active'] === 1 && (int)$oldData['active'] !== 1) {
            (new CompanyHolidayService($this->db))->addForEmployee((string)$employeeId);
        }

        [$before, $after] = self::changesForAudit($oldData, $data);
        $newQualifications = $qualificationService->byEmployee()[$employeeId] ?? [];
        if ($newQualifications != $oldQualifications) {
            $before['qualifications'] = $oldQualifications;
            $after['qualifications'] = $newQualifications;
        }
        $this->auditLog('employee_update', 'employee', $employeeId, $data['name'], $before ?: null, $after);

        $response = [];
        
        $removedDays = array_diff($oldWorkDays, $newWorkDays);
        if (!empty($removedDays)) {
            $affectedShifts = $this->getShiftsOnRemovedWorkDays(
                $employeeId, 
                $oldWorkDays, 
                $newWorkDays
            );
            
            if (!empty($affectedShifts)) {
                $response['warning'] = $this->createWorkDaysConflictWarning($affectedShifts, array_values($removedDays));
            }
        }

        // Changed work days: preview of the absences whose day count would change
        $workDaysChanged = (array_diff($oldWorkDays, $newWorkDays) || array_diff($newWorkDays, $oldWorkDays));
        if ($workDaysChanged) {
            try {
                $preview = $this->buildRecalcPreview($employeeId);
                if (!empty($preview)) {
                    $response['recalc_preview'] = $preview;
                }
            } catch (\Exception $e) {
                // The preview is an extra; saving itself has succeeded
                error_log('buildRecalcPreview: ' . $e->getMessage());
            }
        }
        
        return $this->ok($response ?: null);
    }

    /**
     * Preview of the absences that changed work days would alter.
     */
    private function buildRecalcPreview(string $employeeId): array {
        return array_map(
            fn($a) => array_diff_key($a, ['absence' => true, 'employee_id' => true]),
            (new LeaveAllowanceService($this->db))->changedDayCounts($employeeId)
        );
    }

    /**
     * POST /employees/{id}/recalculate-absences
     * Recalculates all current and future absences after a change of work days.
     */
    public function recalculateAbsences($params = []): ApiResponse {
        $user = $this->requireAuth();
        if (!in_array($user['role'], self::SCHEDULING_ROLES, true)) {
            $this->fail(t('employees.forbidden'), 403);
        }

        $employeeId = $params['id'] ?? null;
        if (!$employeeId) {
            $this->fail(t('employees.id_required'), 400);
        }
        $this->scope($user)->requireEmployee($employeeId);

        try {
            $details = $this->transaction(fn() => (new LeaveAllowanceService($this->db))->recountDays($employeeId));
        } catch (\Exception $e) {
            $this->safeError(t('employees.recalculation_failed'), $e);
        }

        $this->auditLog('absences_recalculate', 'employee', $employeeId, null, null, [
            'adjusted' => count($details),
            'details' => $details
        ]);

        return $this->ok(['adjusted' => count($details), 'details' => $details]);
    }

    /**
     * POST /employees/{id}/create-user
     * Account for an existing employee, admins and planners only
     */
    public function createUserAccount($params = []): ApiResponse {
        $user = $this->requireAuth();
        if (!in_array($user['role'], self::PLANNER_ROLES, true)) {
            $this->fail(t('employees.forbidden'), 403);
        }

        $employeeId = $params['id'] ?? null;
        if (!$employeeId) {
            $this->fail(t('employees.id_required'), 400);
        }

        $stmt = $this->db->prepare("SELECT id, name, email, anonymized FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$employee) {
            $this->fail(t('common.employee_not_found'), 404);
        }
        $this->lockAnonymized($employee);

        if ($this->accountOf((string)$employeeId)) {
            $this->fail(t('employees.account_exists'), 400);
        }

        $input = $this->body();
        $username = $input->string('username');
        $password = $input->string('password');
        // The account takes over the employee's address: invitation and
        // "forgot password" go to the address the administration sees
        $email = $employee['email'];
        $inputEmail = trim($input->string('email'));
        if ($inputEmail !== '' && strcasecmp($inputEmail, (string)$email) !== 0) {
            $this->fail(t('employees.account_email_from_employee'), 400);
        }
        $role = $input->string('role', 'employee');
        $accountAreas = $this->checkRoleAssignment($user, $role);
        $mustChangePassword = $input->bool('must_change_password', true) ? 1 : 0;
        $sendInvitation = $input->bool('send_invitation_email', $this->invitationByDefault());

        if (empty($username) || empty($password)) {
            $this->fail(t('employees.credentials_required'), 400);
        }

        $userValidation = $this->auth->validateNewUser([
            'username' => $username,
            'email' => $email,
            'password' => $password
        ]);

        if (!$userValidation['valid']) {
            $this->fail($userValidation['error'], 400);
        }

        // Check and create under the write lock: two concurrent requests do not
        // create two accounts for the same employee
        try {
            $userResult = $this->transaction(function () use ($employeeId, $username, $email, $password, $role, $mustChangePassword, $accountAreas) {
                if ($this->accountOf((string)$employeeId)) {
                    $this->fail(t('employees.account_exists'), 409);
                }
                return $this->auth->createUser([
                    'username' => $username,
                    'email' => $email,
                    'password' => $password,
                    'role' => $role,
                    'employee_id' => $employeeId,
                    'must_change_password' => $mustChangePassword,
                    'area_permissions' => $accountAreas
                ]);
            });

            if (!$userResult['success']) {
                $errorMsg = $userResult['error'] ?? $userResult['message'] ?? t('employees.unknown_error');
                $this->fail(t('employees.account_create_failed_reason', ['reason' => $errorMsg]), 400);
            }
            $this->auditLog('user_create', 'user', $userResult['id'] ?? null, $username, null, [
                'role' => $role, 'employee_id' => $employeeId,
            ]);

            if ($sendInvitation && !empty($email)) {
                $emailWarning = $this->trySendInvitationEmail(
                    $email,
                    $employee['name'],
                    $username,
                    $password
                );

                if ($emailWarning) {
                    return $this->ok([
                        'warning' => $emailWarning
                    ]);
                }
            }

            return $this->ok();
        } catch (Exception $e) {
            error_log('Account for employee ' . $employeeId . ' not created: ' . $e->getMessage());
            $this->fail(t('employees.account_create_failed'), 500);
        }
    }
    
    /**
     * DELETE /employees/{id}
     * Admins and planners only
     *
     * Deletes all linked personal data in one transaction and removes the name
     * from the logs as the anonymization does.
     */
    public function delete($params = []): ApiResponse {
        $user = $this->requireAuth();
        if (!in_array($user['role'], self::PLANNER_ROLES, true)) {
            $this->fail(t('employees.forbidden'), 403);
        }

        $employeeId = $params['id'] ?? null;
        $this->checkAccountProtection($user, $employeeId);
        if (!$employeeId) {
            $this->fail(t('employees.id_required'), 400);
        }

        $this->checked(fn() => (new AccountService($this->db))->ensureAdminRemains(null, $employeeId));

        $stmt = $this->db->prepare("SELECT id, name FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$employee) {
            $this->fail(t('common.employee_not_found'), 404);
        }

        $placeholderName = t('employees.deleted_placeholder', ['id' => substr(hash('sha256', $employeeId . microtime()), 0, 8)]);
        try {
            $this->transaction(function () use ($employeeId, $employee, $placeholderName) {
                $account = $this->accountOf($employeeId);
                $this->anonymizeLogs($employeeId, (string)$employee['name'], $account, $placeholderName);
                $this->deleteEmployeeData($employeeId, $account);
                $this->auditLog('employee_delete', 'employee', $employeeId, $placeholderName);
            });
        } catch (\Exception $e) {
            error_log('Deleting employee failed: ' . $e->getMessage());
            $this->fail(t('employees.delete_failed'), 500);
        }

        return $this->ok();
    }

    /**
     * User account of an employee (null without one)
     *
     * @return array{id: string, username: string, email: ?string}|null
     */
    private function accountOf(string $employeeId): ?array {
        $stmt = $this->db->prepare("SELECT id, username, email FROM users WHERE employee_id = ?");
        $stmt->execute([$employeeId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Removes sessions, codes and sign-in attempts of an account
     *
     * @param array{id: string, username: string, email: ?string} $account
     */
    private function removeAccountData(array $account): void {
        foreach ([
            "DELETE FROM user_sessions WHERE user_id = ?",
            "DELETE FROM password_reset_tokens WHERE user_id = ?",
            "DELETE FROM user_backup_codes WHERE user_id = ?",
            "DELETE FROM two_factor_attempts WHERE user_id = ?",
            "DELETE FROM display_sessions WHERE user_id = ?",
            "DELETE FROM user_areas WHERE user_id = ?",
        ] as $sql) {
            $this->db->prepare($sql)->execute([$account['id']]);
        }
    }

    /**
     * Deletes the personal data an anonymization removes as well
     * (absences, allowances, rules, calendar, messages, pools)
     */
    private function removePersonalData(string $employeeId): void {
        foreach ([
            "DELETE FROM absences WHERE employee_id = ?",
            "DELETE FROM leave_allowances WHERE employee_id = ?",
            "DELETE FROM availability_rules WHERE employee_id = ?",
            "DELETE FROM calendar_tokens WHERE employee_id = ?",
            "DELETE FROM message_reads WHERE employee_id = ?",
            "DELETE FROM event_responses WHERE employee_id = ?",
            "DELETE FROM area_pools WHERE employee_id = ?",
        ] as $sql) {
            $this->db->prepare($sql)->execute([$employeeId]);
        }
    }

    /**
     * Deletes all data linked to an employee. Explicitly instead of via
     * ON DELETE CASCADE, because most tables have no foreign key.
     *
     * @param array{id: string, username: string, email: ?string}|null $account
     */
    private function deleteEmployeeData(string $employeeId, ?array $account): void {
        $this->db->prepare("DELETE FROM assignments WHERE employee_id = ?")->execute([$employeeId]);
        $this->removePersonalData($employeeId);
        // The change log of released weeks stays, without reference to the person
        $this->db->prepare("UPDATE schedule_changes SET employee_id = NULL WHERE employee_id = ?")->execute([$employeeId]);

        if ($account) {
            $this->removeAccountData($account);
            $this->db->prepare("DELETE FROM users WHERE id = ?")->execute([$account['id']]);
        }

        $this->db->prepare("DELETE FROM employee_areas WHERE employee_id = ?")->execute([$employeeId]);
        $this->db->prepare("DELETE FROM employees WHERE id = ?")->execute([$employeeId]);
    }

    /**
     * Anonymized records stay as they are: no new name, no reactivation, no account
     *
     * @param array<string, mixed> $employee row from employees
     */
    private function lockAnonymized(array $employee): void {
        if ((int)($employee['anonymized'] ?? 0) === 1) {
            $this->fail(t('employees.anonymized_locked'), 409, 'anonymized');
        }
    }

    /**
     * POST /employees/{id}/anonymize
     * Anonymizes an employee (GDPR Art. 17 "right to be forgotten")
     *
     * Instead of deleting the employee, personal data is removed, but the
     * schedule assignments stay for historical reports.
     */
    public function anonymize($params = []): ApiResponse {
        $user = $this->requireAuth();
        if (!in_array($user['role'], self::ADMIN, true)) {
            $this->fail(t('employees.anonymize_admin_only'), 403);
        }

        $employeeId = $params['id'] ?? null;
        if (!$employeeId) {
            $this->fail(t('employees.id_required'), 400);
        }

        $this->checked(fn() => (new AccountService($this->db))->ensureAdminRemains(null, $employeeId));

        $stmt = $this->db->prepare("SELECT id, name, anonymized FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$employee) {
            $this->fail(t('common.employee_not_found'), 404);
        }
        if ((int)$employee['anonymized'] === 1) {
            $this->fail(t('employees.already_anonymized'), 409, 'anonymized');
        }

        $anonName = t('employees.anonymized_placeholder', ['id' => substr(hash('sha256', $employeeId . time()), 0, 8)]);

        $this->transaction(function () use ($employeeId, $employee, $anonName) {
            $account = $this->accountOf($employeeId);
            $this->anonymizeLogs($employeeId, (string)$employee['name'], $account, $anonName);

            // Remove name, e-mail and birth date; the assignments stay for reports
            // anonymized = 0: two simultaneous requests anonymize only once
            $stmt = $this->db->prepare("
                UPDATE employees
                SET name = ?, email = NULL, birth_date = NULL, active = 0, anonymized = 1
                WHERE id = ? AND anonymized = 0
            ");
            $stmt->execute([$anonName, $employeeId]);
            if ($stmt->rowCount() === 0) {
                $this->fail(t('employees.already_anonymized'), 409, 'anonymized');
            }

            if ($account) {
                $this->removeAccountData($account);
                $anonUsername = 'anon_' . substr(hash('sha256', $employeeId . time()), 0, 12);
                $stmt = $this->db->prepare("
                    UPDATE users
                    SET username = ?, email = NULL, password_hash = 'ANONYMIZED',
                        active = 0, two_factor_secret = NULL, two_factor_enabled = 0
                    WHERE id = ?
                ");
                $stmt->execute([$anonUsername, $account['id']]);
            }

            $this->removePersonalData($employeeId);

            // This entry keeps the acting admin
            $this->auditLog('employee_anonymize', 'employee', $employeeId, $anonName, null, ['anonymized_name' => $anonName]);
        });

        return $this->ok(['anonymized_name' => $anonName]);
    }

    /**
     * Removes the employee's name and personal details from the audit log and
     * the change log of released weeks: entries about the employee, their
     * account, absences, allowances and assignments, and their own actions.
     * The entries stay as proof that something happened. Must run while
     * absences and allowances still exist: entries are found via their IDs.
     *
     * @param array{id: string, username: string, email: ?string}|null $account
     */
    private function anonymizeLogs(string $employeeId, string $name, ?array $account, string $anonName): void {
        $ids = function (string $table) use ($employeeId): array {
            $stmt = $this->db->prepare("SELECT id FROM $table WHERE employee_id = ?");
            $stmt->execute([$employeeId]);
            return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        };
        $absenceIds = $ids('absences');
        $allowanceIds = $ids('leave_allowances');
        $in = fn(array $values) => $values ? implode(',', array_fill(0, count($values), '?')) : 'NULL';
        // Names of system entries stand for no person
        $isPerson = fn($value) => is_string($value) && $value !== '' && !in_array(strtolower($value), ['system', 'unknown'], true);
        // Compared with the value itself and its ASCII lower case (like LOWER in SQLite);
        // sign-in treats e-mail addresses case-insensitively, and failed attempts
        // are logged as typed
        $variants = fn(array $names) => array_values(array_unique(array_merge($names, array_map('strtolower', $names))));
        $matches = function (string $column, array $names) use ($in): array {
            return ["($column IN ({$in($names)}) OR LOWER($column) IN ({$in($names)}))", array_merge($names, $names)];
        };

        // Current account: no other existing account has its name or e-mail
        $currentNames = $account ? $variants(array_values(array_filter([$account['username'], $account['email']], $isPerson))) : [];
        $currentIds = $account ? [(string)$account['id']] : [];

        // Former, already deleted accounts of the employee: their entries name them in employee_id.
        // Their names may belong to others by now; so they apply only to entries without an
        // account ID from the time the account existed, and only while no existing account has them.
        $stmt = $this->db->prepare("
            SELECT entity_id, entity_name, action, timestamp,
                   CASE WHEN json_valid(new_data) THEN json_extract(new_data, '$.email') END AS new_email,
                   CASE WHEN json_valid(old_data) THEN json_extract(old_data, '$.email') END AS old_email
            FROM audit_log
            WHERE entity_type = 'user' AND entity_id IN (
                SELECT entity_id FROM audit_log WHERE entity_type = 'user' AND entity_id IS NOT NULL AND (
                    (json_valid(new_data) AND CAST(json_extract(new_data, '$.employee_id') AS TEXT) = ?)
                    OR (json_valid(old_data) AND CAST(json_extract(old_data, '$.employee_id') AS TEXT) = ?)))
            ORDER BY timestamp
        ");
        $stmt->execute([$employeeId, $employeeId]);
        // NOT IN (NULL) would never be true: without a current account no exception
        $taken = $this->db->prepare("SELECT 1 FROM users WHERE (LOWER(username) = LOWER(?) OR LOWER(email) = LOWER(?))"
            . ($currentIds ? " AND id NOT IN ({$in($currentIds)})" : ''));
        $former = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $entry) {
            $id = (string)$entry['entity_id'];
            // Without the create entry (already removed by the retention period) the start stays open
            $former[$id] ??= ['names' => [], 'from' => '', 'until' => null];
            if ($entry['action'] === 'user_create') {
                $former[$id]['from'] = $entry['timestamp'];
            }
            if ($entry['action'] === 'user_delete') {
                $former[$id]['until'] = $entry['timestamp'];
            }
            foreach ([$entry['entity_name'], $entry['new_email'], $entry['old_email']] as $value) {
                if (!$isPerson($value)) {
                    continue;
                }
                $taken->execute(array_merge([$value, $value], $currentIds));
                if ($taken->fetchColumn() === false) {
                    $former[$id]['names'][] = $value;
                }
                $taken->closeCursor();
            }
        }
        unset($former[$account['id'] ?? '']);
        $allIds = array_values(array_unique(array_merge($currentIds, array_map('strval', array_keys($former)))));

        // Conditions for entries without an account ID from the time of a former account
        $withinPeriod = function (string $nameColumn, string $timeColumn, string $idCondition) use ($former, $variants, $matches): array {
            $parts = [];
            $values = [];
            foreach ($former as $formerAccount) {
                if (!$formerAccount['names']) {
                    continue;
                }
                [$name, $nameValues] = $matches($nameColumn, $variants($formerAccount['names']));
                $parts[] = "($idCondition AND $name AND $timeColumn >= ?" . ($formerAccount['until'] !== null ? " AND $timeColumn <= ?" : '') . ')';
                $values = array_merge($values, $nameValues, [$formerAccount['from']], $formerAccount['until'] !== null ? [$formerAccount['until']] : []);
            }
            return [$parts ? ' OR ' . implode(' OR ', $parts) : '', $values];
        };

        [$currentName, $currentNameValues] = $matches('entity_name', $currentNames);
        [$formerName, $formerNameValues] = $withinPeriod('entity_name', 'timestamp', 'entity_id IS NULL');
        $this->db->prepare("
            UPDATE audit_log SET entity_name = ?, old_data = NULL, new_data = NULL
            WHERE (entity_type IN ('employee', 'calendar') AND entity_id = ?)
               OR (entity_type IN ('absence', 'leave_allowance', 'assignment', 'availability_rule')
                   AND json_valid(new_data) AND CAST(json_extract(new_data, '$.employee_id') AS TEXT) = ?)
               OR (entity_type = 'absence' AND entity_id IN ({$in($absenceIds)}))
               OR (entity_type = 'leave_allowance' AND entity_id IN ({$in($allowanceIds)}))
               OR (entity_type = 'assignment' AND entity_name = ?)
               OR (entity_type IN ('user', 'auth') AND (entity_id IN ({$in($allIds)}) OR $currentName $formerName))
        ")->execute(array_merge(
            [$anonName, $employeeId, $employeeId],
            $absenceIds,
            $allowanceIds,
            [$name],
            $allIds,
            $currentNameValues,
            $formerNameValues
        ));

        // The accounts' own entries: user name, IP address and user agent.
        // After an account is deleted user_id is empty, the user name stays.
        [$formerAccountSql, $formerAccountValues] = $withinPeriod('username', 'timestamp', 'user_id IS NULL');
        $this->db->prepare("
            UPDATE audit_log SET username = ?, ip_address = NULL, user_agent = NULL
            WHERE user_id IN ({$in($allIds)}) $formerAccountSql
        ")->execute(array_merge([$anonName], $allIds, $formerAccountValues));

        [$currentChanger, $currentChangerValues] = $matches('changed_by', $currentNames);
        [$formerChanger, $formerChangerValues] = $withinPeriod('changed_by', 'updated_at', '1 = 1');
        $this->db->prepare("UPDATE schedule_changes SET changed_by = ? WHERE $currentChanger $formerChanger")
            ->execute(array_merge([$anonName], $currentChangerValues, $formerChangerValues));
    }

    /**
     * GET /employees/{id}/future-assignments
     * Future assignments of an employee (from today)
     */
    public function futureAssignments($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);

        $employeeId = $params['id'] ?? null;
        if (!$employeeId) {
            $this->fail(t('employees.id_required'), 400);
        }

        $today = date('Y-m-d');

        // Future assignments in the team and as lead, with calendar week
        $stmt = $this->db->prepare("
            SELECT e.date, e.year, e.week, e.shift_id, e.as_lead, w.name AS shift_name
            FROM assignments e
            LEFT JOIN shifts w ON w.id = e.shift_id
            WHERE e.employee_id = ? AND e.date >= ?
            ORDER BY e.date ASC
        ");
        $stmt->execute([$employeeId, $today]);
        $teamAssignments = [];
        $leadAssignments = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $assignment) {
            $asLead = (bool)$assignment['as_lead'];
            unset($assignment['as_lead']);
            if ($asLead) {
                $leadAssignments[] = $assignment;
            } else {
                $teamAssignments[] = $assignment;
            }
        }

        $affectedWeeks = [];
        foreach (array_merge($teamAssignments, $leadAssignments) as $a) {
            $weekKey = $a['year'] . '/KW' . $a['week'];
            if (!in_array($weekKey, $affectedWeeks)) {
                $affectedWeeks[] = $weekKey;
            }
        }

        return $this->ok([
            'team_count' => count($teamAssignments),
            'lead_count' => count($leadAssignments),
            'total' => count($teamAssignments) + count($leadAssignments),
            'team' => array_slice($teamAssignments, 0, 10),
            'lead' => array_slice($leadAssignments, 0, 10),
            'has_more_team' => count($teamAssignments) > 10,
            'has_more_lead' => count($leadAssignments) > 10,
            'affected_weeks' => $affectedWeeks
        ]);
    }

    /**
     * GET /employees/{id}/monthly-shifts
     * All shifts of an employee in a month
     */
    public function getMonthlyShifts($params = []): ApiResponse {
        $user = $this->requireAuth();

        $employeeId = $params['id'] ?? null;
        if (!$employeeId) {
            $this->fail(t('employees.id_required'), 400);
        }

        // Only admins, planners, leave managers, area managers for their employees
        // or the employee themselves. Whoever does not plan sees only released
        // weeks, as in the portal.
        $privileged = in_array($user['role'], self::LEAVE_ALLOWANCE_ROLES, true);
        if ($user['role'] === 'area_manager' && ($user['employee_id'] ?? null) !== $employeeId) {
            $this->scope($user)->requireEmployee($employeeId);
            $privileged = true;
        }
        if (!$privileged && ($user['employee_id'] ?? null) !== $employeeId) {
            $this->fail(t('employees.forbidden'), 403);
        }

        [$month, $year] = Input::month($this->query()->raw('month'), $this->query()->raw('year'));

        $daysInMonth = (int)date('t', strtotime("$year-$month-01"));
        $firstDay = sprintf('%04d-%02d-01', $year, $month);
        $lastDay = sprintf('%04d-%02d-%02d', $year, $month, $daysInMonth);

        // Assignments in the team and as lead
        $stmt = $this->db->prepare("
            SELECT e.date, e.shift_id, ws.name AS shift_name, ws.start_time, ws.end_time, ws.hours,
                   ws.area_id, b.name AS area_name,
                   CASE WHEN e.as_lead = 1 THEN 'Lead' ELSE 'Team' END AS role
            FROM assignments e
            JOIN shifts ws ON e.shift_id = ws.id
            LEFT JOIN areas b ON ws.area_id = b.id
            WHERE e.employee_id = ? AND e.date >= ? AND e.date <= ?
            " . (in_array($user['role'], self::MANAGING_ROLES, true) ? '' : 'AND ' . WeekReleaseService::sqlReleased('e.year', 'e.week', 'ws.area_id')) . "
            ORDER BY e.date, ws.start_time, e.as_lead
        ");
        $stmt->execute([$employeeId, $firstDay, $lastDay]);
        $allShifts = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return $this->ok([
            'employee_id' => $employeeId,
            'month' => $month,
            'year' => $year,
            'first_day' => $firstDay,
            'last_day' => $lastDay,
            'shifts' => $allShifts
        ]);
    }

    /**
     * Qualifications from the request (null = not sent, unchanged)
     *
     * @return array<int, ?string>|null
     */
    private function qualificationsFromInput(): ?array {
        $input = $this->body();
        if (!$input->has('qualifications')) {
            return null;
        }
        $entries = $input->list('qualifications');
        // Entries {id, valid_until}: number or date text, other types end with 400
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                $this->fail(t('qualifications.list_invalid'), 400);
            }
            $fields = new Input($entry);
            $fields->int('id');
            $fields->stringOrNull('valid_until');
        }
        try {
            return (new QualificationService($this->db))->normalize($entries);
        } catch (InvalidArgumentException $e) {
            $this->fail($e->getMessage(), 400);
        }
    }

    /** Send the invitation mail for new accounts by default (System > E-Mail) */
    private function invitationByDefault(): bool {
        return Settings::enabled($this->db, 'general', 'auto_send_invitation_email');
    }

    /**
     * Tries to send an invitation e-mail without failing the request
     *
     * @param string $password temporary password
     * @return string|null warning on failure, null on success
     */
    private function trySendInvitationEmail($email, $name, $username, $password) {
        if (!EmailService::isEmailEnabled($this->db)) {
            // E-mail not configured: skip silently
            return null;
        }

        try {
            $emailService = new EmailService($this->db);
            $result = $emailService->sendInvitationEmail($email, $name, $username, $password);

            if (!$result['success']) {
                error_log("Failed to send invitation email to {$email}: " . ($result['error'] ?? 'Unknown error'));
                return t('employees.created_invitation_failed');
            }

            return null;

        } catch (Exception $e) {
            error_log("EmailService error for invitation: " . $e->getMessage());
            return t('employees.created_invitation_failed');
        }
    }

    /**
     * POST /employees/{id}/send-invitation
     * Sends the invitation e-mail to an existing employee with an account
     */
    public function sendInvitation($params = []): ApiResponse {
        $user = $this->requireAuth();
        if (!in_array($user['role'], self::PLANNER_ROLES, true)) {
            $this->fail(t('employees.forbidden'), 403);
        }

        $employeeId = $params['id'] ?? null;
        $this->checkAccountProtection($user, $employeeId);
        if (!$employeeId) {
            $this->fail(t('employees.invitation_id_required'), 400);
        }

        $stmt = $this->db->prepare("SELECT id, name, email, active FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$employee) {
            $this->fail(t('common.employee_not_found'), 404);
        }

        // No invitation to deactivated employees (sign-in fails anyway on
        // m.active=1); their password would be reset for nothing.
        if ((int)$employee['active'] !== 1) {
            $this->fail(t('employees.invitation_inactive'), 400);
        }

        if (empty($employee['email'])) {
            $this->fail(t('employees.invitation_no_email'), 400);
        }

        $stmt = $this->db->prepare("SELECT id, username FROM users WHERE employee_id = ?");
        $stmt->execute([$employeeId]);
        $userAccount = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$userAccount) {
            $this->fail(t('employees.invitation_no_account'), 400);
        }

        if (!EmailService::isEmailEnabled($this->db)) {
            $this->fail(t('employees.email_not_configured'), 400);
        }

        $tempPassword = $this->auth->randomPassword();

        // Send the e-mail FIRST and store the new password ONLY on success.
        // Otherwise a failed send would already invalidate the old password with
        // nobody knowing the new one: the employee would be locked out.
        try {
            $emailService = new EmailService($this->db);
            $result = $emailService->sendInvitationEmail(
                $employee['email'],
                $employee['name'],
                $userAccount['username'],
                $tempPassword
            );

            if (!$result['success']) {
                // SMTP diagnostics only go to the error log; the admin checks sending with the test mail
                error_log('Invitation to ' . $employee['email'] . ' not sent: ' . ($result['error'] ?? 'unknown'));
                $this->fail(t('employees.invitation_send_failed_check_settings'), 500);
            }

            // Sent: now set the password (must be changed at sign-in); like every
            // password change this ends old sessions
            $passwordSet = $this->auth->setPassword((string)$userAccount['id'], $tempPassword, true);
            if (!$passwordSet['success']) {
                $this->fail(t('employees.invitation_password_failed', ['reason' => $passwordSet['error']]), 500);
            }
            $this->auditLog('user_invitation', 'user', $userAccount['id'], $userAccount['username'], null, [
                'email' => $employee['email'],
            ]);

            return $this->ok();

        } catch (Exception $e) {
            error_log("Failed to send invitation email: " . $e->getMessage());
            $this->fail(t('employees.invitation_send_failed'), 500);
        }
    }
}
