<?php
/**
 * Manage absence types (vacation, sick, …) and reasons for special leave.
 */
class AbsenceTypesController extends BaseController {

    /** Built-in types that leave requests, special leave and company holidays rely on */
    private const PROTECTED_TYPES = ['vacation', 'special_leave', 'company_holiday'];

    /**
     * GET /leave/admin/absence-types
     * All absence types with their configuration
     */
    public function list(): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::LEAVE_ALLOWANCE_ROLES);
        
        $stmt = $this->db->query("
            SELECT id, name, color, requestable_by_employee, has_allowance, annual_allowance,
                   half_days_allowed, lead_time_days, requires_approval, requires_substitute,
                   max_concurrent_per_area, max_concurrent_total
            FROM absence_types 
            ORDER BY CASE id WHEN 'vacation' THEN 1 ELSE 2 END, name
        ");
        
        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * PUT /leave/admin/absence-types/{id}
     * Update the configuration of an absence type
     */
    public function update($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);

        $old = $this->type($params['id'] ?? null);
        $id = $old['id'];
        $input = $this->body();

        // Only change fields actually sent: the switch in the list sends only
        // requestable_by_employee, the other properties stay as they are.
        $new = [];
        foreach (['requestable_by_employee', 'has_allowance', 'half_days_allowed', 'requires_approval', 'requires_substitute'] as $flag) {
            if ($input->has($flag)) {
                $new[$flag] = $input->bool($flag) ? 1 : 0;
            }
        }
        // Vacation cannot be disabled (only checked if the field is sent)
        if ($id === 'vacation' && ($new['requestable_by_employee'] ?? 1) === 0) {
            $this->fail(t('absences.vacation_cannot_disable'), 400);
        }
        $new += $this->numberFields($input);
        if ($input->has('name')) {
            $new['name'] = $this->nameFromInput($input);
            $this->checkNameFree($new['name'], $id);
        }
        if ($input->has('color')) {
            $new['color'] = color_from_input($input->string('color'));
        }

        if ($new) {
            $sets = implode(', ', array_map(fn($field) => "$field = ?", array_keys($new)));
            $this->db->prepare("UPDATE absence_types SET $sets WHERE id = ?")->execute([...array_values($new), $id]);
            $this->auditLog('absence_type_update', 'absence_type', $id, $new['name'] ?? $old['name'],
                array_intersect_key($old, $new), $new);
        }

        return $this->ok();
    }

    /** 409 if another type already has this name (case-insensitive) */
    private function checkNameFree(string $name, ?string $exceptId = null): void {
        $stmt = $this->db->prepare("SELECT 1 FROM absence_types WHERE LOWER(name) = LOWER(?) AND id IS NOT ?");
        $stmt->execute([$name, $exceptId]);
        if ($stmt->fetchColumn()) {
            $this->fail(t('absences.type_name_taken'), 409, 'name_taken');
        }
    }

    /** Absence type by ID, otherwise 404 */
    private function type($id): array {
        $stmt = $this->db->prepare("SELECT * FROM absence_types WHERE id = ?");
        $stmt->execute([is_string($id) ? $id : '']);
        $type = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$type) {
            $this->fail(t('absences.type_not_found'), 404);
        }
        return $type;
    }

    /** Name of a type from the input (trimmed, at most 60 characters), otherwise 400 */
    private function nameFromInput(Input $input): string {
        $name = trim($input->string('name'));
        if ($name === '' || mb_strlen($name) > 60) {
            $this->fail(t('absences.type_name_invalid'), 400);
        }
        return $name;
    }

    /**
     * Validated numbers of an absence type from the input (only those sent):
     * lead time in days, annual allowance, maximum concurrent absences
     * (empty = no limit).
     *
     * @return array<string, int|float|null>
     */
    private function numberFields(Input $input): array {
        $fields = [];
        foreach (['lead_time_days' => 365, 'annual_allowance' => 366, 'max_concurrent_per_area' => 1000, 'max_concurrent_total' => 1000] as $field => $max) {
            // Explicit null or empty means "no limit" and differs from a missing field
            if (!$this->body()->given($field)) {
                continue;
            }
            $fields[$field] = $field === 'annual_allowance'
                ? $input->float($field, null, 0, $max)
                : $input->int($field, $field === 'lead_time_days' ? 0 : null, 0, $max);
        }
        return $fields;
    }

    /**
     * POST /leave/admin/absence-types
     * Create a new absence type
     */
    public function create(): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        
        $input = $this->body();
        $name = $this->nameFromInput($input);
        $id = AbsenceTypes::idFromName($name);
        if ($id === '') {
            $this->fail(t('absences.type_name_no_letter'), 400);
        }

        // Does the ID exist already?
        $stmt = $this->db->prepare("SELECT id FROM absence_types WHERE id = ?");
        $stmt->execute([$id]);
        if ($stmt->fetch()) {
            $this->fail(t('absences.type_name_taken'), 400, 'name_taken');
        }
        $this->checkNameFree($name);
        
        $numbers = $this->numberFields($input) + ['lead_time_days' => 0, 'annual_allowance' => null,
            'max_concurrent_per_area' => null, 'max_concurrent_total' => null];
        $type = [
            'id' => $id,
            'name' => $name,
            'color' => color_from_input($input->string('color'), '#6b7280'),
            'requestable_by_employee' => $input->bool('requestable_by_employee') ? 1 : 0,
            'has_allowance' => $input->bool('has_allowance') ? 1 : 0,
            'half_days_allowed' => $input->bool('half_days_allowed') ? 1 : 0,
            'requires_approval' => $input->bool('requires_approval', true) ? 1 : 0,
            'requires_substitute' => $input->bool('requires_substitute') ? 1 : 0,
        ] + $numbers;
        $this->db->prepare("
            INSERT INTO absence_types (" . implode(', ', array_keys($type)) . ")
            VALUES (" . implode(', ', array_fill(0, count($type), '?')) . ")
        ")->execute(array_values($type));
        $this->auditLog('absence_type_create', 'absence_type', $id, $name, null, $type);

        return $this->ok(['id' => $id]);
    }

    /**
     * DELETE /leave/admin/absence-types/{id}
     * Delete an absence type (only if no absences use it)
     */
    public function delete($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $type = $this->type($params['id'] ?? null);
        $id = $type['id'];

        if (in_array($id, self::PROTECTED_TYPES, true)) {
            $this->fail(t('absences.type_protected'), 400);
        }

        // Do absences with this type exist?
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM absences WHERE type_id = ?");
        $stmt->execute([$id]);
        $count = $stmt->fetchColumn();

        if ($count > 0) {
            $this->fail(t('absences.type_in_use_absences', ['count' => $count]), 409);
        }

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM leave_allowances WHERE absence_type_id = ?");
        $stmt->execute([$id]);
        $count = (int)$stmt->fetchColumn();
        if ($count > 0) {
            $this->fail(t('absences.type_in_use_allowances', ['count' => $count]), 409);
        }

        $this->db->prepare("DELETE FROM absence_types WHERE id = ?")->execute([$id]);
        $this->auditLog('absence_type_delete', 'absence_type', $id, $type['name'], $type);

        return $this->ok();
    }

    // ============================================
    // Special leave reasons (admin)
    // ============================================

    /**
     * GET /leave/admin/special-leave-reasons
     * All special leave reasons
     */
    public function listSpecialLeaveReasons(): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::LEAVE_ALLOWANCE_ROLES);

        $stmt = $this->db->query("
            SELECT id, label, days, requestable_by_employee, requires_proof, active
            FROM special_leave_reasons
            ORDER BY label
        ");

        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Validated fields of a special leave reason from the input: label, days
     * (above 0 up to 366, in half days), switches as 0/1; otherwise 400
     *
     * @return array{label: string, days: float, requestable_by_employee: int, requires_proof: int, active: int}
     */
    private function reasonFromInput(): array {
        $input = $this->body();
        $label = trim($input->string('label'));
        if ($label === '' || mb_strlen($label) > 100) {
            $this->fail(t('absences.reason_label_invalid'), 400);
        }
        $days = $input->float('days');
        if ($days === null || $days <= 0 || $days > 366 || fmod($days * 2, 1.0) !== 0.0) {
            $this->fail(t('absences.reason_days_invalid'), 400);
        }
        return [
            'label' => $label,
            'days' => $days,
            'requestable_by_employee' => $input->bool('requestable_by_employee', true) ? 1 : 0,
            'requires_proof' => $input->bool('requires_proof') ? 1 : 0,
            'active' => $input->bool('active', true) ? 1 : 0,
        ];
    }

    /** Special leave reason by ID, otherwise 404 */
    private function reason($id): array {
        $stmt = $this->db->prepare("SELECT * FROM special_leave_reasons WHERE id = ?");
        $stmt->execute([is_scalar($id) ? (int)$id : 0]);
        $reason = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$reason) {
            $this->fail(t('absences.reason_not_found'), 404);
        }
        return $reason;
    }

    /**
     * POST /leave/admin/special-leave-reasons
     * Create a new special leave reason
     */
    public function createSpecialLeaveReason(): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $reason = $this->reasonFromInput();

        $this->db->prepare("
            INSERT INTO special_leave_reasons (label, days, requestable_by_employee, requires_proof, active)
            VALUES (?, ?, ?, ?, ?)
        ")->execute(array_values($reason));
        $id = (int)$this->db->lastInsertId();
        $this->auditLog('special_leave_reason_create', 'special_leave_reason', (string)$id, $reason['label'], null, $reason);

        return $this->ok(['id' => $id]);
    }

    /**
     * PUT /leave/admin/special-leave-reasons/{id}
     * Update a special leave reason
     */
    public function updateSpecialLeaveReason($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $old = $this->reason($params['id'] ?? null);
        $reason = $this->reasonFromInput();

        $this->db->prepare("
            UPDATE special_leave_reasons
            SET label = ?, days = ?, requestable_by_employee = ?, requires_proof = ?, active = ?
            WHERE id = ?
        ")->execute([...array_values($reason), $old['id']]);
        $this->auditLog('special_leave_reason_update', 'special_leave_reason', (string)$old['id'], $reason['label'],
            array_intersect_key($old, $reason), $reason);

        return $this->ok();
    }

    /**
     * DELETE /leave/admin/special-leave-reasons/{id}
     * Delete a special leave reason (only if no absences use it)
     */
    public function deleteSpecialLeaveReason($params): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $reason = $this->reason($params['id'] ?? null);

        // Do absences with this reason exist?
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM absences WHERE special_leave_reason_id = ?");
        $stmt->execute([$reason['id']]);
        $count = $stmt->fetchColumn();

        if ($count > 0) {
            $this->fail(t('absences.reason_in_use', ['count' => $count]), 409);
        }

        $this->db->prepare("DELETE FROM special_leave_reasons WHERE id = ?")->execute([$reason['id']]);
        $this->auditLog('special_leave_reason_delete', 'special_leave_reason', (string)$reason['id'], $reason['label'], $reason);

        return $this->ok();
    }
}
