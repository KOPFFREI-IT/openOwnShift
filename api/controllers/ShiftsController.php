<?php
/**
 * Week shifts (shifts per year and calendar week)
 */
class ShiftsController extends BaseController {

    /**
     * GET /shifts/{year}/{week}
     */
    public function listByWeek($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);

        if (empty($params['year']) || empty($params['week'])) {
            $this->fail(t('shifts.week_required'), 400);
        }
        [$year, $week] = $this->week($params['year'], $params['week']);

        $sqlParams = [$year, $week];
        $stmt = $this->db->prepare("SELECT * FROM shifts WHERE year = ? AND week = ?"
            . $this->scope($user)->areaSql('area_id', $sqlParams) . " ORDER BY weekday, start_time");
        $stmt->execute($sqlParams);
        $shifts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $this->ok($this->withBreaks($shifts));
    }

    /**
     * Name, times, weekday, required staff, area and breaks of a shift from
     * the input, checked. The values appear in the interface and on the
     * display; unchecked they would be a way for XSS. Without $allFields
     * (variants) the result only contains the given fields; given fields
     * must not be empty.
     *
     * @return array{start_time?: string, end_time?: string, weekday?: int, name?: string,
     *     required_staff?: int, area_id?: string, needs_lead: int, breaks: list<mixed>}
     */
    private function shiftFromInput(bool $allFields): array {
        $input = $this->body();
        $shift = [];
        foreach (['start_time', 'end_time'] as $field) {
            if ($allFields || $input->has($field)) {
                $value = $input->stringOrNull($field);
                if (!is_time($value)) {
                    $this->fail(t('common.times_invalid'), 400);
                }
                $shift[$field] = $value;
            }
        }
        if (isset($shift['start_time'], $shift['end_time']) && $shift['start_time'] === $shift['end_time']) {
            $this->fail(t('shifts.start_equals_end'), 400);
        }
        if ($allFields || $input->has('weekday')) {
            $weekday = $input->int('weekday');
            if ($weekday === null || $weekday < 1 || $weekday > 7) {
                $this->fail(t('shifts.weekday_invalid'), 400);
            }
            $shift['weekday'] = $weekday;
        }
        if ($allFields || $input->has('name')) {
            $name = $input->string('name');
            if (trim($name) === '' || mb_strlen($name) > 100) {
                $this->fail(t('shifts.name_invalid'), 400);
            }
            $shift['name'] = trim($name);
        }
        $area = $input->string('area_id');
        if ($allFields && ($input->string('required_staff') === '' || empty($area))) {
            $this->fail(t('shifts.fields_required'), 400);
        }
        $this->checked(fn() => ShiftValues::check($this->input));
        if ($input->has('required_staff')) {
            $shift['required_staff'] = (int)$input->int('required_staff');
        }
        if ($allFields) {
            AreaScope::requireAreaExists($this->db, $area);
            $shift['area_id'] = $area;
        }
        $shift['needs_lead'] = $input->bool('needs_lead') ? 1 : 0;
        $shift['breaks'] = $input->list('breaks');
        return $shift;
    }

    /** Own color of the shift from the input; null without one (color of the area) */
    private function colorFromInput(): ?string {
        $color = $this->body()->stringOrNull('color');
        return $color === null || $color === '' ? null : color_from_input($color);
    }

    /**
     * A shift may only join a group whose shifts all lie in the user's areas.
     * Otherwise an area manager could reach other areas' shifts via "delete
     * whole group".
     */
    private function checkGroup(array $user, $groupId): void {
        if ($groupId === null || $groupId === '') {
            return;
        }
        $allowed = $this->scope($user)->allowedAreas();
        if ($allowed === null) {
            return;
        }
        $params = [(string)$groupId];
        $foreign = $allowed
            ? " AND area_id NOT IN (" . implode(',', array_fill(0, count($allowed), '?')) . ")"
            : '';
        array_push($params, ...$allowed);
        $stmt = $this->db->prepare("SELECT 1 FROM shifts WHERE group_id = ?{$foreign} LIMIT 1");
        $stmt->execute($params);
        if ($stmt->fetchColumn()) {
            $this->fail(t('shifts.group_forbidden'), 403);
        }
    }

    /**
     * Group from the input, checked (otherwise 400): group_id (empty = none)
     * and group_name (null = none)
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function groupFromInput(): array {
        $group = $this->body()->stringOrNull('group_id');
        if ($group !== null && $group !== '' && !is_id($group)) {
            $this->fail(t('shifts.group_invalid'), 400);
        }
        $name = $this->body()->stringOrNull('group_name');
        if ($name !== null && mb_strlen($name) > 100) {
            $this->fail(t('shifts.group_name_too_long'), 400);
        }
        return [$group ?: null, $name];
    }

    /**
     * POST /shifts
     */
    public function create($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        $shift = $this->shiftFromInput(true);
        [$groupId, $groupName] = $this->groupFromInput();
        if (!$this->body()->has('year') || !$this->body()->has('week')) {
            $this->fail(t('shifts.week_required'), 400);
        }
        [$year, $week] = $this->week($this->body()->raw('year'), $this->body()->raw('week'));
        $this->scope($user)->requireArea($shift['area_id']);
        $this->checkGroup($user, $groupId);
        $qualification = $this->checked(fn() => (new QualificationService($this->db))->shiftValue($this->body()->stringOrNull('qualification_id')));

        try {
            $id = $this->transaction(function () use ($shift, $year, $week, $groupId, $groupName, $qualification) {
                $this->db->prepare("
                    INSERT INTO shifts (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff,
                        needs_lead, color, group_id, group_name, qualification_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $year,
                    $week,
                    $shift['weekday'],
                    $shift['area_id'],
                    $shift['name'],
                    $shift['start_time'],
                    $shift['end_time'],
                    shift_hours($shift['start_time'], $shift['end_time'], date_of_week($year, $week, (int)$shift['weekday'])),
                    $shift['required_staff'],
                    $shift['needs_lead'],
                    $this->colorFromInput(),
                    $groupId,
                    $groupName,
                    $qualification,
                ]);
                $id = (string)$this->db->lastInsertId();
                (new ShiftService($this->db, $this->currentUser()))->addBreaks($id, $shift['breaks']);
                (new WeekReleaseService($this->db, $this->currentUser()))->shiftAdded($id);
                return $id;
            });
        } catch (Exception $e) {
            $this->safeError(t('shifts.create_failed'), $e);
        }
        return $this->ok(['id' => $id]);
    }

    /**
     * PUT /shifts/{id}
     * If existing assignments no longer fit changed times or the
     * qualification, the answer is 409: always when blocked (e.g. time
     * conflict), for exceptions (e.g. hard availability rule) without
     * "exception": true with "exception_possible".
     */
    public function update($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);

        $id = $params['id'] ?? null;
        if (!$id) {
            $this->fail(t('shifts.id_required'), 400);
        }
        $shift = $this->shiftFromInput(true);
        [$groupId, $groupName] = $this->groupFromInput();
        // Previous and new area must both belong to the area manager
        $this->scope($user)->requireShift($id);
        $this->scope($user)->requireArea($shift['area_id']);
        $this->checkGroup($user, $groupId);
        // null removes the required qualification, without the field it stays
        $qualification = $this->body()->given('qualification_id')
            ? ['value' => $this->checked(fn() => (new QualificationService($this->db))->shiftValue($this->body()->stringOrNull('qualification_id')))]
            : null;

        $stmt = $this->db->prepare("SELECT * FROM shifts WHERE id = ?");
        $stmt->execute([$id]);
        $before = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$before) {
            $this->fail(t('common.shift_not_found'), 404);
        }

        try {
            $exceptions = $this->transaction(function () use ($id, $before, $shift, $groupId, $groupName, $qualification) {
                $assignments = $this->db->prepare("SELECT DISTINCT employee_id, date FROM assignments WHERE shift_id = ?");
                $assignments->execute([$id]);
                $assignments = $assignments->fetchAll(PDO::FETCH_ASSOC);

                // Assignments carry the date of the day; on another day they would be orphaned
                if ($assignments && (int)$before['weekday'] !== $shift['weekday']) {
                    $this->fail(t('shifts.weekday_change_has_assignments'), 409);
                }

                // Changed times, name or area concern the planned employees of a released week
                $new = [
                    'shift_name' => $shift['name'],
                    'start_time' => $shift['start_time'],
                    'end_time' => $shift['end_time'],
                ];
                $areaChanged = (string)$before['area_id'] !== $shift['area_id'];
                $timesChanged = substr($before['start_time'], 0, 5) !== $new['start_time'] || substr($before['end_time'], 0, 5) !== $new['end_time'];
                if ($areaChanged || $timesChanged || $before['name'] !== $new['shift_name']) {
                    (new WeekReleaseService($this->db, $this->currentUser()))->recordShiftChanges([$id], 'assignment_change', $new);
                }

                $previousQualification = $before['qualification_id'] === null ? null : (int)$before['qualification_id'];
                $recheck = $assignments && ($timesChanged || ($qualification !== null && $qualification['value'] !== $previousQualification));
                $previous = $recheck ? $this->checkAssignments($assignments, $id) : [];

                $fields = [
                    'weekday' => $shift['weekday'],
                    'area_id' => $shift['area_id'],
                    'name' => $new['shift_name'],
                    'start_time' => $new['start_time'],
                    'end_time' => $new['end_time'],
                    'hours' => shift_hours($new['start_time'], $new['end_time'],
                        date_of_week((int)$before['year'], (int)$before['week'], (int)$shift['weekday'])),
                    'required_staff' => $shift['required_staff'],
                    'needs_lead' => $shift['needs_lead'],
                ];
                if ($this->body()->given('color')) {
                    $fields['color'] = $this->colorFromInput();
                }
                if ($this->body()->given('group_id')) {
                    $fields['group_id'] = $groupId;
                }
                if ($this->body()->given('group_name')) {
                    $fields['group_name'] = $groupName;
                }
                if ($qualification !== null) {
                    $fields['qualification_id'] = $qualification['value'];
                }
                $this->db->prepare("UPDATE shifts SET " . implode(' = ?, ', array_keys($fields)) . " = ? WHERE id = ?")
                    ->execute([...array_values($fields), $id]);
                // The new area goes into draft mode as well
                if ($areaChanged) {
                    (new WeekReleaseService($this->db, $this->currentUser()))->shiftAdded((string)$id);
                }

                if ($this->body()->has('breaks')) {
                    $this->db->prepare("DELETE FROM shift_breaks WHERE shift_id = ?")->execute([$id]);
                    (new ShiftService($this->db, $this->currentUser()))->addBreaks($id, $shift['breaks']);
                }

                return $recheck ? $this->newViolations($previous, $this->checkAssignments($assignments, $id)) : [];
            });
        } catch (Exception $e) {
            $this->safeError(t('shifts.update_failed'), $e);
        }

        foreach ($exceptions as ['person' => $person, 'date' => $date, 'reasons' => $reasons]) {
            AuditService::logForEmployee($this->db, $user, 'assignment_exception', 'assignment', (string)$id, $person, [
                'date' => $date, 'reasons' => $reasons,
            ]);
        }
        return $this->ok();
    }

    /**
     * Check (AssignmentCheck) of all assignments of the shift
     *
     * @param list<array{employee_id: string, date: string}> $assignments
     * @return array<string, array{person: string, date: string, blocked: list<string>, exception: list<string>}>
     */
    private function checkAssignments(array $assignments, $shiftId): array {
        $check = new AssignmentCheck($this->db);
        $result = [];
        foreach ($assignments as $e) {
            $p = $check->check((string)$e['employee_id'], $shiftId, $e['date']);
            $result[$e['employee_id'] . '|' . $e['date']] = [
                'person' => (string)$e['employee_id'], 'date' => $e['date'], 'blocked' => $p['blocked'], 'exception' => $p['exception'],
            ];
        }
        return $result;
    }

    /**
     * What the change newly violates in the assignments: blocked = 409,
     * exceptions without confirmation = 409 with "exception_possible"
     *
     * @return list<array{person: string, date: string, reasons: list<string>}> confirmed exceptions
     */
    private function newViolations(array $before, array $after): array {
        $blocked = [];
        $exceptions = [];
        $name = $this->db->prepare("SELECT name FROM employees WHERE id = ?");
        foreach ($after as $key => $p) {
            $newBlocked = array_values(array_diff($p['blocked'], $before[$key]['blocked'] ?? []));
            $newException = array_values(array_diff($p['exception'], $before[$key]['exception'] ?? []));
            if (!$newBlocked && !$newException) {
                continue;
            }
            $name->execute([$p['person']]);
            $person = ['name' => $name->fetchColumn() ?: $p['person'], 'date' => date('d.m.', strtotime($p['date']))];
            $name->closeCursor();
            if ($newBlocked) {
                $blocked[] = t('shifts.assignment_reasons', $person + ['reasons' => implode('; ', $newBlocked)]);
            }
            if ($newException) {
                $exceptions[] = ['person' => $p['person'], 'date' => $p['date'], 'reasons' => $newException,
                    'text' => t('shifts.assignment_reasons', $person + ['reasons' => implode('; ', $newException)])];
            }
        }
        if ($blocked) {
            $this->fail(t('shifts.change_blocked', ['reasons' => implode(' | ', $blocked)]), 409);
        }
        if ($exceptions && !$this->body()->bool('exception')) {
            $this->fail(t('shifts.change_exception_only', ['reasons' => implode(' | ', array_column($exceptions, 'text'))]), 409,
                'exception_possible', ['reasons' => array_column($exceptions, 'text')]);
        }
        return array_map(fn($a) => array_diff_key($a, ['text' => true]), $exceptions);
    }

    /**
     * POST /shifts/variant
     * New time variant within a shift group
     */
    public function createVariant($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);

        $parentShiftId = $this->body()->string('parent_shift_id');
        if (!$parentShiftId) {
            $this->fail(t('shifts.parent_required'), 400);
        }
        $this->scope($user)->requireShift($parentShiftId);
        $shift = $this->shiftFromInput(false);

        $stmt = $this->db->prepare("SELECT * FROM shifts WHERE id = ?");
        $stmt->execute([$parentShiftId]);
        $parent = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$parent) {
            $this->fail(t('common.shift_not_found'), 404);
        }
        $from = $shift['start_time'] ?? $parent['start_time'];
        $to = $shift['end_time'] ?? $parent['end_time'];
        if (substr($from, 0, 5) === substr($to, 0, 5)) {
            $this->fail(t('shifts.start_equals_end'), 400);
        }
        // null: no qualification, without the field the one of the parent shift
        $qualification = $this->body()->given('qualification_id')
            ? $this->checked(fn() => (new QualificationService($this->db))->shiftValue($this->body()->stringOrNull('qualification_id')))
            : $parent['qualification_id'];

        try {
            [$newId, $groupId] = $this->transaction(function () use ($parent, $parentShiftId, $shift, $from, $to, $qualification) {
                $groupId = $parent['group_id'];
                if (!$groupId) {
                    $groupId = ShiftService::newGroupId();
                    $this->db->prepare("UPDATE shifts SET group_id = ?, group_name = COALESCE(group_name, name) WHERE id = ?")
                        ->execute([$groupId, $parentShiftId]);
                }

                $this->db->prepare("
                    INSERT INTO shifts
                    (year, week, weekday, area_id, name, start_time, end_time, hours,
                     required_staff, needs_lead, color, group_id, group_name, qualification_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $parent['year'],
                    $parent['week'],
                    $parent['weekday'],
                    $parent['area_id'],
                    $shift['name'] ?? trim($parent['name']),
                    $from,
                    $to,
                    shift_hours($from, $to, date_of_week((int)$parent['year'], (int)$parent['week'], (int)$parent['weekday'])),
                    $shift['required_staff'] ?? 1,
                    $shift['needs_lead'],
                    $parent['color'],
                    $groupId,
                    $parent['group_name'] ?? $parent['name'],
                    $qualification,
                ]);
                $newId = (string)$this->db->lastInsertId();

                // Without own breaks the variant takes over the breaks of the parent shift
                $service = new ShiftService($this->db, $this->currentUser());
                $breaks = $shift['breaks'] ?: $service->breaks($parentShiftId);
                $service->addBreaks($newId, $breaks);
                (new WeekReleaseService($this->db, $this->currentUser()))->shiftAdded($newId);
                return [$newId, $groupId];
            });
        } catch (Exception $e) {
            $this->safeError(t('shifts.variant_create_failed'), $e);
        }
        return $this->ok(['id' => $newId, 'group_id' => $groupId]);
    }

    /**
     * DELETE /shifts/{id}
     * Deletes a week shift, with "delete_group" all variants of its group
     */
    public function delete($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);

        $id = $params['id'] ?? null;
        if (!$id) {
            $this->fail(t('shifts.id_required'), 400);
        }
        $service = new ShiftService($this->db, $this->currentUser());
        $this->scope($user)->requireShift($id);
        $wholeGroup = $this->body()->bool('delete_group');
        try {
            $this->transaction(function () use ($service, $id, $user, $wholeGroup) {
                $stmt = $this->db->prepare("SELECT group_id FROM shifts WHERE id = ?");
                $stmt->execute([$id]);
                $groupId = $stmt->fetchColumn();

                if ($wholeGroup && $groupId) {
                    // An area manager only deletes the variants in their areas
                    $params = [$groupId];
                    $service->delete('group_id = ?' . $this->scope($user)->areaSql('area_id', $params), $params);
                } else {
                    $service->delete('id = ?', [$id]);
                }

                // With only one variant left it is no longer a group
                if ($groupId) {
                    $stmt = $this->db->prepare("SELECT COUNT(*) FROM shifts WHERE group_id = ?");
                    $stmt->execute([$groupId]);
                    if ((int)$stmt->fetchColumn() === 1) {
                        $this->db->prepare("UPDATE shifts SET group_id = NULL WHERE group_id = ?")->execute([$groupId]);
                    }
                }
            });
        } catch (\Exception $e) {
            $this->safeError(t('shifts.delete_failed'), $e);
        }
        return $this->ok();
    }

    /**
     * Adds breaks, break minutes and net hours to the shifts
     *
     * @param list<array<string, mixed>> $shifts
     * @return list<array<string, mixed>>
     */
    private function withBreaks(array $shifts): array {
        $shiftIds = array_column($shifts, 'id');
        if (empty($shiftIds)) {
            return $shifts;
        }

        $placeholders = implode(',', array_fill(0, count($shiftIds), '?'));
        $stmt = $this->db->prepare("SELECT * FROM shift_breaks WHERE shift_id IN ($placeholders) ORDER BY start_time");
        $stmt->execute($shiftIds);
        $breaksByShift = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $break) {
            $breaksByShift[$break['shift_id']][] = $break;
        }

        foreach ($shifts as &$shift) {
            $breaks = $breaksByShift[$shift['id']] ?? [];
            $shift['breaks'] = $breaks;
            $shift['break_minutes'] = break_minutes($breaks);
            $shift['net_hours'] = net_hours((float)($shift['hours'] ?? 0), $shift['break_minutes']);
        }

        return $shifts;
    }
}
