<?php
/**
 * UserController - user account management
 */
class UserController extends BaseController {
    
    /**
     * GET /users
     */
    public function list($params = []): ApiResponse {
        $user = $this->requireAuth();
        // Admins and planners see all accounts, an area manager those of the employees in their areas
        $this->requireRole($user, self::SCHEDULING_ROLES);

        $bindings = [];
        $scopeSql = $this->scope($user)->allowedAreas() === null ? '' : ' AND m.id IS NOT NULL' . $this->scope($user)->employeeSql('m.id', $bindings);
        $stmt = $this->db->prepare("
            SELECT
                u.id, u.username, u.email, u.role, u.employee_id,
                u.created_at, u.last_login, u.active,
                m.name as employee_name
            FROM users u
            LEFT JOIN employees m ON u.employee_id = m.id
            WHERE 1{$scopeSql}
            ORDER BY u.username
        ");
        $stmt->execute($bindings);
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Add the area permissions of area managers
        foreach ($users as &$userData) {
            if ($userData['role'] === 'area_manager') {
                $stmt = $this->db->prepare("
                    SELECT area_id FROM user_areas
                    WHERE user_id = :user_id
                ");
                $stmt->execute([':user_id' => $userData['id']]);
                $userData['area_permissions'] = $stmt->fetchAll(PDO::FETCH_COLUMN);
            }
        }
        
        return $this->ok($users);
    }
    
    /**
     * POST /users
     * Admins only
     */
    public function create($params = []): ApiResponse {
        $user = $this->requireAuth();
        // Only admins create accounts with a freely chosen role
        $this->requireRole($user, self::ADMIN, t('users.forbidden'));
        $input = $this->body();
        $data = [
            'username' => $input->string('username'),
            'password' => $input->string('password'),
            'email' => $input->stringOrNull('email'),
            'role' => $input->string('role'),
            'must_change_password' => $input->bool('must_change_password') ? 1 : 0,
            'area_permissions' => AreaScope::areaIdsFromInput($this->db, $input->raw('area_permissions')),
            'employee_id' => null,
        ];
        // Linked employee: must exist and have no account yet (otherwise the
        // anonymization would miss a second account)
        $employeeId = $input->string('employee_id');
        if ($employeeId !== '') {
            $stmt = $this->db->prepare("SELECT (SELECT anonymized FROM employees WHERE id = ?), (SELECT 1 FROM users WHERE employee_id = ?)");
            $stmt->execute([$employeeId, $employeeId]);
            [$anonymized, $hasAccount] = $stmt->fetch(PDO::FETCH_NUM);
            if ($anonymized === null) {
                $this->fail(t('common.employee_not_found'), 404);
            }
            if ((int)$anonymized === 1) {
                $this->fail(t('employees.anonymized_locked'), 409, 'anonymized');
            }
            if ($hasAccount) {
                $this->fail(t('users.employee_has_account'), 409);
            }
            $data['employee_id'] = $employeeId;
        }

        $result = $this->auth->createUser($data);
        if ($result['success']) {
            $this->auditLog('user_create', 'user', $result['id'] ?? null, $data['username'], null, [
                'username' => $data['username'],
                'role' => $data['role'],
                'email' => $data['email'] ?? '',
                'area_permissions' => $data['area_permissions'],
                'employee_id' => $data['employee_id'],
            ]);
            return $this->ok(['id' => $result['id']]);
        } else {
            $this->fail($result['error'] ?? t('users.create_failed'), 400);
        }
    }
    
    /**
     * PUT /users/{id}
     * Admins only. The role is required; e-mail, status, password and area
     * permissions change only if they are sent.
     */
    public function update($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('users.forbidden'));

        $userId = $params['id'] ?? null;
        if (!$userId) {
            $this->fail(t('users.id_required'), 400);
        }

        $stmt = $this->db->prepare("SELECT username, role, active, employee_id FROM users WHERE id = :id");
        $stmt->execute([':id' => $userId]);
        $oldUser = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$oldUser) {
            $this->fail(t('users.not_found'), 404);
        }
        // The account of an anonymized employee stays locked (no address, no reactivation)
        if ($oldUser['employee_id']) {
            $this->lockAnonymized((string)$oldUser['employee_id']);
        }

        $input = $this->body();
        $newRole = $input->stringOrNull('role');
        if (!in_array($newRole, Auth::ROLES, true)) {
            $this->fail(t('users.role_invalid'), 400);
        }
        $active = (int)$this->body()->bool('active', (bool)$oldUser['active']);
        $password = $this->body()->string('password');
        // The e-mail changes only if the field is sent; '' and null clear it
        // (the frontend sends null for accounts without an address)
        $email = $this->body()->given('email') ? $input->string('email') : null;

        $roleChanged = $oldUser['role'] !== $newRole;
        $deactivated = $active === 0 && (int)$oldUser['active'] === 1;
        if ($newRole !== 'admin' || $active === 0) {
            $this->checked(fn() => (new AccountService($this->db))->ensureAdminRemains($userId));
        }

        // Check the password rules and areas before any write
        if ($password !== '') {
            $complexity = $this->auth->validatePasswordComplexity($password, $oldUser['username'] ?? null);
            if (!$complexity['valid']) {
                $this->fail($complexity['error'], 400);
            }
        }
        // Touch area permissions only if the field is sent; a plain password
        // reset leaves them alone
        $areaIds = $newRole === 'area_manager' && $input->has('area_permissions')
            ? AreaScope::areaIdsFromInput($this->db, $input->raw('area_permissions'))
            : null;
        $mustChange = $input->bool('must_change_password');
        $oldAreas = $this->areaPermissions($userId);

        // All or nothing: no partial update if something fails
        $this->transaction(function () use ($userId, $oldUser, $newRole, $active, $password, $email, $roleChanged, $deactivated, $areaIds, $mustChange) {
            // The e-mail also applies to the linked employee
            if ($email !== null) {
                $this->checked(fn() => (new AccountService($this->db))->setEmail($oldUser['employee_id'] ?: null, $userId, $email));
            }
            $this->db->prepare("UPDATE users SET role = ?, active = ? WHERE id = ?")->execute([$newRole, $active, $userId]);

            // Sessions end on a role change or deactivation
            if ($roleChanged || $deactivated) {
                $this->db->prepare("DELETE FROM user_sessions WHERE user_id = ?")->execute([$userId]);
            }

            // A new password lifts a lockout and ends the sessions
            // (whoever knew the old password does not stay signed in)
            if ($password !== '') {
                $this->auth->setPassword($userId, $password, $mustChange);
            }

            // Area permissions apply only to area managers; switching back later must
            // not silently restore the old areas
            if ($newRole !== 'area_manager' || $areaIds !== null) {
                $this->db->prepare("DELETE FROM user_areas WHERE user_id = ?")->execute([$userId]);
            }
            $stmt = $this->db->prepare("INSERT INTO user_areas (user_id, area_id) VALUES (?, ?)");
            foreach ($areaIds ?? [] as $areaId) {
                $stmt->execute([$userId, $areaId]);
            }
        });

        $changes = [];
        if ($roleChanged) $changes['role'] = ['old' => $oldUser['role'], 'new' => $newRole];
        if ($active !== (int)$oldUser['active']) $changes['active'] = ['old' => (int)$oldUser['active'], 'new' => $active];
        if ($password !== '') $changes['password'] = 'changed';
        $newAreas = $this->areaPermissions($userId);
        if ($newAreas !== $oldAreas) $changes['area_permissions'] = ['old' => $oldAreas, 'new' => $newAreas];

        $this->auditLog('user_update', 'user', $userId, $oldUser['username'],
            ['role' => $oldUser['role'], 'active' => (int)$oldUser['active'], 'area_permissions' => $oldAreas],
            ['role' => $newRole, 'active' => $active, 'area_permissions' => $newAreas, 'changes' => $changes]
        );

        return $this->ok();
    }

    /** Anonymized employees get no account and keep theirs unchanged: 409 'anonymized' */
    private function lockAnonymized(string $employeeId): void {
        $stmt = $this->db->prepare("SELECT anonymized FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        if ((int)$stmt->fetchColumn() === 1) {
            $this->fail(t('employees.anonymized_locked'), 409, 'anonymized');
        }
    }

    /** @return list<string> area permissions of an account, sorted */
    private function areaPermissions(string $userId): array {
        $stmt = $this->db->prepare("SELECT area_id FROM user_areas WHERE user_id = ? ORDER BY area_id");
        $stmt->execute([$userId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * DELETE /users/{id}
     * Admins only
     */
    public function delete($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('users.forbidden'));

        $userId = $params['id'] ?? null;
        if (!$userId) {
            $this->fail(t('users.id_required'), 400);
        }

        // Data for the audit log before it is deleted
        $stmt = $this->db->prepare("SELECT username, role, email, employee_id FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $deletedUser = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$deletedUser) {
            $this->fail(t('users.not_found'), 404);
        }
        $this->checked(fn() => (new AccountService($this->db))->ensureAdminRemains($userId));

        $this->transaction(function () use ($userId) {
            $this->db->prepare("DELETE FROM user_sessions WHERE user_id = ?")->execute([$userId]);
            $this->db->prepare("DELETE FROM user_areas WHERE user_id = ?")->execute([$userId]);
            $this->db->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
        });

        $this->auditLog('user_delete', 'user', $userId, $deletedUser['username'], $deletedUser);

        return $this->ok();
    }
}
