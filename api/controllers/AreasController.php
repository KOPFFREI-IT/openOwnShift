<?php
/**
 * Areas: create, update, delete, employee membership and the weekend and
 * night pools
 */
class AreasController extends BaseController {
    
    /**
     * GET /areas
     */
    public function list($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::MANAGING_ROLES);

        // An area manager sees only their areas
        $params = [];
        $stmt = $this->db->prepare("SELECT * FROM areas WHERE 1" . $this->scope($user)->areaSql('id', $params) . " ORDER BY name");
        $stmt->execute($params);
        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
    
    /** Name from the request (not empty, at most 100 characters), otherwise 400 */
    private function nameFromInput(): string {
        $name = trim($this->body()->string('name'));
        if ($name === '' || mb_strlen($name) > 100) {
            $this->fail(t('areas.name_invalid'), 400);
        }
        return $name;
    }

    private function isNameTaken(string $name, ?string $exceptId = null): bool {
        $stmt = $this->db->prepare("SELECT 1 FROM areas WHERE name = ? AND id IS NOT ?");
        $stmt->execute([$name, $exceptId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Filters a list of employee IDs down to those actually assigned to the
     * area (employee_areas), so direct API calls cannot put employees of other
     * areas or invalid IDs into the weekend or night pools.
     */
    private function filterAreaMembers($areaId, array $ids): array {
        if (empty($ids)) return [];
        $stmt = $this->db->prepare("SELECT m.id FROM employees m JOIN employee_areas ea ON ea.employee_id = m.id WHERE m.active = 1 AND ea.area_id = ?");
        $stmt->execute([(string)$areaId]);
        $allowed = array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
        return array_values(array_filter($ids, fn($id) => isset($allowed[(string)$id])));
    }

    /**
     * POST /areas
     */
    public function create($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        
        $name = $this->nameFromInput();
        if ($this->isNameTaken($name)) {
            $this->fail(t('areas.name_taken'), 409, 'name_taken');
        }

        $id = trim($this->body()->string('id')) ?: 'b_' . bin2hex(random_bytes(16));
        if (!is_id($id)) {
            $this->fail(t('areas.id_invalid'), 400);
        }
        $exists = $this->db->prepare("SELECT 1 FROM areas WHERE id = ?");
        $exists->execute([$id]);
        if ($exists->fetchColumn()) {
            $this->fail(t('areas.id_taken'), 409);
        }

        $color = color_from_input($this->body()->stringOrNull('color'));
        $this->db->prepare("INSERT INTO areas (id, name, color) VALUES (?, ?, ?)")->execute([$id, $name, $color]);

        $this->auditLog('area_create', 'area', $id, $name);

        return $this->ok(['id' => $id]);
    }
    
    /**
     * PUT /areas/{id}
     */
    public function update($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);

        $areaId = (string)($params['id'] ?? '');
        $stmt = $this->db->prepare("SELECT name, color FROM areas WHERE id = ?");
        $stmt->execute([$areaId]);
        $previous = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$previous) {
            $this->fail(t('areas.not_found'), 404);
        }

        $name = $this->nameFromInput();
        if ($this->isNameTaken($name, $areaId)) {
            $this->fail(t('areas.name_taken'), 409, 'name_taken');
        }

        $color = color_from_input($this->body()->stringOrNull('color'));
        $this->db->prepare("UPDATE areas SET name = ?, color = ? WHERE id = ?")->execute([$name, $color, $areaId]);
        $this->auditLog('area_update', 'area', $areaId, $name, $previous, ['name' => $name, 'color' => $color]);

        return $this->ok();
    }

    /** Number of rows in a table referencing this area */
    private function countInArea(string $table, string $areaId): int {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM $table WHERE area_id = ?");
        $stmt->execute([$areaId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * DELETE /areas/{id}
     * As long as shifts, shift templates, week templates or leave blackouts use
     * the area, the answer is 409 with the reasons. Employee memberships, pools,
     * week releases and area manager rights go with it, the area's messages
     * then apply to everyone; the audit log records the counts.
     */
    public function delete($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);

        $areaId = (string)($params['id'] ?? '');
        $stmtName = $this->db->prepare("SELECT name FROM areas WHERE id = ?");
        $stmtName->execute([$areaId]);
        $areaName = $stmtName->fetchColumn();
        if ($areaName === false) {
            $this->fail(t('areas.not_found'), 404);
        }

        $reasons = [];
        foreach ([
            'shifts' => 'areas.in_use_shifts',
            'shift_templates' => 'areas.in_use_shift_templates',
            'week_template_shifts' => 'areas.in_use_week_template_shifts',
            'leave_blackouts' => 'areas.in_use_leave_blackouts',
        ] as $table => $text) {
            $count = $this->countInArea($table, $areaId);
            if ($count > 0) {
                $reasons[] = t($text, ['count' => $count]);
            }
        }
        if ($reasons) {
            $this->fail(t('areas.in_use', ['reasons' => implode(', ', $reasons)]), 409, 'in_use');
        }

        $consequences = $this->transaction(function () use ($areaId) {
            $consequences = [];
            foreach ([
                'user_areas' => 'area_managers',
                'area_pools' => 'pool_members',
                'week_releases' => 'releases',
            ] as $table => $key) {
                $consequences[$key] = $this->countInArea($table, $areaId);
                $this->db->prepare("DELETE FROM $table WHERE area_id = ?")->execute([$areaId]);
            }
            $consequences['messages_for_all'] = $this->countInArea('messages', $areaId);
            $this->db->prepare("UPDATE messages SET area_id = NULL WHERE area_id = ?")->execute([$areaId]);

            $consequences['employees'] = $this->countInArea('employee_areas', $areaId);
            $this->db->prepare("DELETE FROM employee_areas WHERE area_id = ?")->execute([$areaId]);

            $this->db->prepare("DELETE FROM areas WHERE id = ?")->execute([$areaId]);
            return $consequences;
        });

        $this->auditLog('area_delete', 'area', $areaId, $areaName, null, array_filter($consequences));
        return $this->ok(['consequences' => $consequences]);
    }

    /**
     * GET /areas/{id}/employees
     * All employees with their membership in this area
     */
    public function getEmployees($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        
        $areaId = $params['id'] ?? null;
        if (!$areaId) {
            $this->fail(t('areas.id_required'), 400);
        }
        
        // Active employees only; nobody assigns deactivated or anonymized ones any more
        $stmt = $this->db->query("SELECT * FROM employees WHERE active = 1 ORDER BY name");
        $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $areaIdsByEmployee = EmployeeAreas::all($this->db);
        foreach ($employees as &$m) {
            $m['area_ids'] = $areaIdsByEmployee[$m['id']] ?? [];
            $m['is_assigned'] = in_array((string)$areaId, $m['area_ids'], true) ? 1 : 0;
        }
        
        return $this->ok($employees);
    }
    
    /**
     * POST /areas/{id}/employees/bulk
     * Adds employees to or removes them from the area in bulk
     */
    public function bulkEmployees($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        
        $areaId = $params['id'] ?? null;
        if (!$areaId) {
            $this->fail(t('areas.id_required'), 400);
        }
        
        $stmt = $this->db->prepare("SELECT 1 FROM areas WHERE id = ?");
        $stmt->execute([$areaId]);
        if (!$stmt->fetchColumn()) {
            $this->fail(t('areas.not_found'), 404);
        }
        $toAdd = $this->body()->stringList('add');
        $toRemove = $this->body()->stringList('remove');

        // All or nothing; whoever leaves the area also leaves its pools
        $this->transaction(function () use ($toAdd, $toRemove, $areaId) {
            // Unknown employees are skipped
            $add = $this->db->prepare("
                INSERT OR IGNORE INTO employee_areas (employee_id, area_id)
                SELECT id, ? FROM employees WHERE id = ?
            ");
            foreach ($toAdd as $mid) {
                $add->execute([(string)$areaId, (string)$mid]);
            }
            $remove = $this->db->prepare("DELETE FROM employee_areas WHERE employee_id = ? AND area_id = ?");
            foreach ($toRemove as $mid) {
                $remove->execute([(string)$mid, (string)$areaId]);
            }
            AreaPools::prune($this->db);
        });

        $this->auditLog('area_employees_update', 'area', $areaId, $areaId, null, [
            'added' => array_values($toAdd),
            'removed' => array_values($toRemove)
        ]);

        return $this->ok();
    }
    
    /**
     * Members of a pool with their weekend or night duties in the area:
     * "assignment_dates" (newest first, including planned ones), "last_date" and
     * "days_since_last" relative to today.
     */
    private function poolWithAssignments(string $kind, string $areaId): array {
        $specialKind = $kind === 'weekend' ? 'we' : 'nacht';
        $stmt = $this->db->prepare("
            SELECT p.employee_id, m.name AS employee_name
            FROM area_pools p JOIN employees m ON p.employee_id = m.id
            WHERE p.area_id = ? AND p.kind = ? AND m.active = 1
            AND EXISTS (SELECT 1 FROM employee_areas ea WHERE ea.employee_id = m.id AND ea.area_id = p.area_id)
        ");
        $stmt->execute([$areaId, $kind]);
        $pool = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $assignments = (new SpecialShiftService($this->db))->assignmentDates($areaId, array_column($pool, 'employee_id'), $specialKind);
        $today = date('Y-m-d');
        foreach ($pool as &$member) {
            $member['assignment_dates'] = $assignments[$member['employee_id']] ?? [];
            $past = array_values(array_filter($member['assignment_dates'], fn(string $d) => $d <= $today));
            $member['last_date'] = $past[0] ?? null;
            // Calendar days (across a DST change a day is not 86400 seconds)
            $member['days_since_last'] = $member['last_date']
                ? (new DateTime($member['last_date']))->diff(new DateTime($today))->days
                : null;
        }
        unset($member);
        usort($pool, fn($a, $b) => strcmp((string)$a['last_date'], (string)$b['last_date']));
        return $pool;
    }

    /**
     * Employees of the area eligible for a pool: those whose hard availability
     * rules allow at least one of the shifts (same evaluation as for an
     * assignment, class AvailabilityRules)
     *
     * @param list<array{0: string, 1: string, 2: string}> $shifts [date, from, to]
     * @return list<array{id: string, name: string}>
     */
    private function poolCandidates(string $areaId, array $shifts): array {
        $stmt = $this->db->prepare("
            SELECT m.id, m.name FROM employees m JOIN employee_areas ea ON ea.employee_id = m.id
            WHERE m.active = 1 AND ea.area_id = ? ORDER BY m.name
        ");
        $stmt->execute([$areaId]);
        $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $rulesStmt = $this->db->prepare("SELECT * FROM availability_rules WHERE employee_id = ?");
        $candidates = [];
        foreach ($employees as $m) {
            $rulesStmt->execute([$m['id']]);
            $rules = $rulesStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($shifts as [$date, $from, $to]) {
                if (AvailabilityRules::violations($rules, $date, $from, $to)['hard'] === []) {
                    $candidates[] = $m;
                    break;
                }
            }
        }
        return $candidates;
    }

    /** Pool kind from the route (weekend or night), otherwise 404 */
    private function poolKind(array $params): string {
        $kind = (string)($params['kind'] ?? '');
        if (!in_array($kind, AreaPools::KINDS, true)) {
            $this->fail(t('areas.pool_not_found'), 404);
        }
        return $kind;
    }

    /**
     * GET /areas/{id}/pools/{kind}
     * Members of an area's weekend or night pool with their duties; with
     * ?eligible=true the employees of the area who could join instead
     */
    public function getPool($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        $kind = $this->poolKind($params);

        $areaId = $params['id'] ?? null;
        $this->scope($user)->requireArea($areaId);
        if (!$areaId) {
            $this->fail(t('areas.id_required'), 400);
        }

        if ($this->query()->string('eligible') !== 'true') {
            return $this->ok($this->poolWithAssignments($kind, (string)$areaId));
        }
        if ($kind === 'weekend') {
            // All day on the next Saturday or Sunday
            $saturday = date('Y-m-d', strtotime('next saturday'));
            $sunday = date('Y-m-d', strtotime($saturday . ' +1 day'));
            $windows = [[$saturday, '00:00', '00:00'], [$sunday, '00:00', '00:00']];
        } else {
            // The night window on one of the next seven days
            $shiftSettings = Settings::all($this->db, 'shifts');
            $windows = array_map(
                fn(int $day) => [date('Y-m-d', strtotime("+$day day")), $shiftSettings['night_starts_after'], $shiftSettings['night_ends_before']],
                range(1, 7)
            );
        }
        return $this->ok($this->poolCandidates((string)$areaId, $windows));
    }

    /**
     * POST /areas/{id}/pools/{kind}
     * Replaces the members of a pool (only employees of the area) in one step;
     * if anything fails, the previous pool stays
     */
    public function updatePool($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $kind = $this->poolKind($params);
        $areaId = $params['id'] ?? null;
        if (!$areaId) {
            $this->fail(t('areas.id_required'), 400);
        }
        $members = array_values(array_unique($this->filterAreaMembers($areaId, $this->body()->stringList('employee_ids'))));
        $this->transaction(function () use ($kind, $areaId, $members) {
            $this->db->prepare("DELETE FROM area_pools WHERE area_id = ? AND kind = ?")->execute([$areaId, $kind]);
            $insert = $this->db->prepare("INSERT INTO area_pools (area_id, kind, employee_id) VALUES (?, ?, ?)");
            foreach ($members as $employeeId) {
                $insert->execute([$areaId, $kind, $employeeId]);
            }
        });
        $label = $kind === 'weekend' ? t('audit.pool_weekend') : t('audit.pool_night');
        $this->auditLog('area_pool_update', 'area', (string)$areaId, $label, null, ['employee_ids' => $members]);
        return $this->ok();
    }
}

