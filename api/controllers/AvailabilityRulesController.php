<?php
/**
 * AvailabilityRulesController - employee availability rules
 * (evaluation: class AvailabilityRules)
 */
class AvailabilityRulesController extends BaseController {

    /** Rule kinds: whole weekdays or times of day on weekdays */
    private const RULE_KINDS = ['weekday', 'time_window'];

    /** Fields of a rule as stored and audit-logged */
    private const FIELDS = ['kind', 'weekdays', 'start_time', 'end_time', 'strictness', 'description', 'only_available', 'active', 'valid_from', 'valid_until'];

    /**
     * Validated rule from the request; invalid input ends with 400
     *
     * @return array<string, mixed> values for FIELDS
     */
    private function ruleFromInput(): array {
        $input = $this->body();
        $kind = $input->stringOrNull('kind');
        if (!in_array($kind, self::RULE_KINDS, true)) {
            $this->fail(t('availability.kind_invalid'), 400);
        }

        // Weekdays as a list or comma-separated text ("1,3"); both validated
        $days = $input->raw('weekdays');
        $days = is_array($days) ? $days : explode(',', is_scalar($days) ? (string)$days : '');
        $days = array_map(fn($t) => is_scalar($t) ? trim((string)$t) : '', $days);
        if (!$days || array_filter($days, fn($t) => !preg_match('/^[1-7]$/', $t))) {
            $this->fail(t('availability.weekdays_invalid'), 400);
        }
        $days = array_unique(array_map('intval', $days));
        sort($days);

        $startTime = null;
        $endTime = null;
        if ($kind === 'time_window') {
            $startTime = $input->stringOrNull('start_time');
            $endTime = $input->stringOrNull('end_time');
            if (!is_time($startTime) || !is_time($endTime)) {
                $this->fail(t('availability.times_invalid'), 400);
            }
        }

        $strictness = $input->string('strictness', 'hard');
        if (!in_array($strictness, ['hard', 'soft'], true)) {
            $this->fail(t('availability.strictness_invalid'), 400);
        }

        $validity = [];
        foreach (['valid_from', 'valid_until'] as $field) {
            $value = $input->stringOrNull($field);
            if ($value !== null && $value !== '' && !is_date($value)) {
                $this->fail(t('availability.validity_invalid'), 400);
            }
            $validity[$field] = $value ?: null;
        }
        if ($validity['valid_from'] && $validity['valid_until'] && $validity['valid_from'] > $validity['valid_until']) {
            $this->fail(t('availability.validity_reversed'), 400);
        }

        $description = trim($input->string('description'));
        if (mb_strlen($description) > 200) {
            $this->fail(t('availability.description_too_long'), 400);
        }

        return [
            'kind' => $kind,
            'weekdays' => implode(',', $days),
            'start_time' => $startTime,
            'end_time' => $endTime,
            'strictness' => $strictness,
            'description' => $description !== '' ? $description : null,
            'only_available' => (int)$this->body()->bool('only_available', false),
            'active' => (int)$this->body()->bool('active', true),
        ] + $validity;
    }

    /**
     * Future planned shifts (team and lead) of the employee that violate the
     * rule, as a warning (response field "warning")
     */
    private function conflictWarning(string $employeeId, array $rule): ?array {
        if (!$rule['active']) {
            return null;
        }
        $bindings = [$employeeId, max(date('Y-m-d'), $rule['valid_from'] ?? '')];
        $untilSql = '';
        if ($rule['valid_until']) {
            $untilSql = ' AND e.date <= ?';
            $bindings[] = $rule['valid_until'];
        }
        $stmt = $this->db->prepare("
            SELECT DISTINCT e.date, e.shift_id, e.week, e.year, ws.name AS shift_name, ws.start_time, ws.end_time
            FROM assignments e JOIN shifts ws ON ws.id = e.shift_id
            WHERE e.employee_id = ? AND e.date >= ?{$untilSql}
            ORDER BY e.date, ws.start_time
        ");
        $stmt->execute($bindings);
        $affected = array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), function (array $shift) use ($rule) {
            $violations = AvailabilityRules::violations([$rule], $shift['date'], $shift['start_time'], $shift['end_time']);
            return $violations['hard'] || $violations['soft'];
        }));
        return ShiftConflictService::warning($affected, t('availability.shifts_conflict'));
    }

    /**
     * Loads a rule; 404 if it does not exist, 403 if it belongs to no employee
     * in the user's areas
     */
    private function loadRule(array $user, $id): array {
        $stmt = $this->db->prepare("SELECT * FROM availability_rules WHERE id = ?");
        $stmt->execute([$id]);
        $rule = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$rule) {
            $this->fail(t('availability.not_found'), 404);
        }
        $this->scope($user)->requireEmployee($rule['employee_id']);
        return $rule;
    }

    /** Audit log entry for a rule (employee ID in the data, for anonymization) */
    private function logRule(array $user, string $action, string $id, string $employeeId, ?array $old, ?array $new): void {
        $onlyFields = fn(?array $rule) => $rule === null ? null : array_intersect_key($rule, array_flip(self::FIELDS));
        AuditService::logForEmployee($this->db, $user, $action, 'availability_rule', $id, $employeeId,
            array_filter(['before' => $onlyFields($old), 'after' => $onlyFields($new)], fn($v) => $v !== null));
    }

    /**
     * GET /availability-rules
     * Admin/planner: all rules (optionally filtered by employee_id),
     * area manager: employees of their areas, everyone else only their own rules
     */
    public function list($params = []): ApiResponse {
        $user = $this->requireAuth();

        if (in_array($user['role'], self::SCHEDULING_ROLES, true)) {
            $bindings = [];
            $scopeSql = $this->scope($user)->employeeSql('m.id', $bindings);
            $employeeFilter = $this->query()->stringOrNull('employee_id');
            if ($employeeFilter !== null) {
                $stmt = $this->db->prepare("
                    SELECT v.* FROM availability_rules v JOIN employees m ON m.id = v.employee_id
                    WHERE v.employee_id = ?{$scopeSql}
                    ORDER BY v.active DESC, v.created_at DESC
                ");
                $stmt->execute(array_merge([$employeeFilter], $bindings));
            } else {
                $stmt = $this->db->prepare("
                    SELECT v.* FROM availability_rules v JOIN employees m ON m.id = v.employee_id
                    WHERE 1{$scopeSql} ORDER BY v.employee_id, v.active DESC
                ");
                $stmt->execute($bindings);
            }
        } else {
            $employeeId = $user['employee_id'] ?? null;
            if (!$employeeId) {
                return $this->ok([]);
            }
            $stmt = $this->db->prepare("
                SELECT * FROM availability_rules
                WHERE employee_id = ?
                ORDER BY active DESC, created_at DESC
            ");
            $stmt->execute([$employeeId]);
        }
        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * POST /availability-rules
     */
    public function create($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        $employeeId = $this->body()->string('employee_id');
        if ($employeeId === '') {
            $this->fail(t('availability.employee_required'), 400);
        }
        $this->scope($user)->requireEmployee($employeeId);
        $rule = $this->ruleFromInput();

        $this->db->prepare("
            INSERT INTO availability_rules (employee_id, " . implode(', ', self::FIELDS) . ")
            VALUES (?" . str_repeat(', ?', count(self::FIELDS)) . ")
        ")->execute(array_merge([$employeeId], array_values($rule)));
        $id = (string)$this->db->lastInsertId();
        $this->logRule($user, 'availability_rule_create', $id, $employeeId, null, $rule);

        $response = ['id' => $id];
        if ($warning = $this->conflictWarning($employeeId, $rule)) {
            $response['warning'] = $warning;
        }
        return $this->ok($response);
    }

    /**
     * PUT /availability-rules/{id}
     */
    public function update($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        $old = $this->loadRule($user, $params['id'] ?? null);
        $rule = $this->ruleFromInput();

        $this->db->prepare("
            UPDATE availability_rules
            SET " . implode(' = ?, ', self::FIELDS) . " = ?, updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ")->execute(array_merge(array_values($rule), [$old['id']]));
        $this->logRule($user, 'availability_rule_update', (string)$old['id'], $old['employee_id'], $old, $rule);

        $response = [];
        if ($warning = $this->conflictWarning($old['employee_id'], $rule)) {
            $response['warning'] = $warning;
        }
        return $this->ok($response ?: null);
    }

    /**
     * PUT /availability-rules/{id}/toggle
     * Toggles the active flag
     */
    public function toggle($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        $rule = $this->loadRule($user, $params['id'] ?? null);

        $this->db->prepare("UPDATE availability_rules SET active = NOT active, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
            ->execute([$rule['id']]);
        $this->logRule($user, 'availability_rule_update', (string)$rule['id'], $rule['employee_id'],
            $rule, ['active' => (int)$rule['active'] ? 0 : 1] + $rule);
        return $this->ok();
    }

    /**
     * DELETE /availability-rules/{id}
     */
    public function delete($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        $rule = $this->loadRule($user, $params['id'] ?? null);

        $this->db->prepare("DELETE FROM availability_rules WHERE id = ?")->execute([$rule['id']]);
        $this->logRule($user, 'availability_rule_delete', (string)$rule['id'], $rule['employee_id'], $rule, null);
        return $this->ok();
    }
}
