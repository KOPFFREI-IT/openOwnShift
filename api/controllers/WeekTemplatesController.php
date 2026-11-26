<?php
/**
 * Week templates: the saved shift structure of a week (with breaks and
 * groups) that can be applied to any calendar week.
 */
class WeekTemplatesController extends BaseController {

    private function requirePlanner(): void {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
    }

    /** Viewing and applying also for area managers (only their areas) */
    private function requireScheduling(): array {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        return $user;
    }

    /**
     * GET /week-templates
     */
    public function list(): ApiResponse {
        $user = $this->requireScheduling();

        // Area managers see count and hours of their areas (the only ones they apply)
        $params = [];
        $ownAreasOnly = $this->scope($user)->areaSql('wts.area_id', $params);
        $stmt = $this->db->prepare("
            SELECT wt.id, wt.name, wt.description, wt.is_favorite,
                   wt.source_week, wt.source_year, wt.created_at, wt.updated_at,
                   COUNT(wts.id) AS shift_count,
                   SUM(wts.hours) AS total_hours
            FROM week_templates wt
            LEFT JOIN week_template_shifts wts ON wts.template_id = wt.id{$ownAreasOnly}
            GROUP BY wt.id
            ORDER BY wt.is_favorite DESC, wt.name ASC
        ");
        $stmt->execute($params);
        $templates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($templates as &$template) {
            $template['id'] = (int)$template['id'];
            $template['is_favorite'] = (bool)$template['is_favorite'];
            $template['shift_count'] = (int)$template['shift_count'];
            $template['total_hours'] = round((float)$template['total_hours'], 2);
        }

        return $this->ok($templates);
    }

    /**
     * GET /week-templates/{id}
     */
    public function get($params): ApiResponse {
        $user = $this->requireScheduling();

        $stmt = $this->db->prepare("
            SELECT id, name, description, is_favorite, source_week, source_year, created_at, updated_at
            FROM week_templates
            WHERE id = ?
        ");
        $stmt->execute([$params['id']]);
        $template = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$template) {
            $this->fail(t('week_templates.not_found'), 404);
        }

        // Area managers only see the shifts of their areas
        $queryParams = [$params['id']];
        $ownAreasOnly = $this->scope($user)->areaSql('s.area_id', $queryParams);
        $stmt = $this->db->prepare("
            SELECT s.id, s.weekday, s.name, s.start_time, s.end_time, s.hours,
                   s.required_staff, s.area_id, s.needs_lead, s.color, s.group_id, s.qualification_id,
                   COALESCE(b.name, s.area_id) AS area_name,
                   COALESCE(b.color, '#94a3b8') AS area_color
            FROM week_template_shifts s
            LEFT JOIN areas b ON b.id = s.area_id
            WHERE s.template_id = ?{$ownAreasOnly}
            ORDER BY s.weekday, s.start_time
        ");
        $stmt->execute($queryParams);
        $template['shifts'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $this->ok($template);
    }

    /**
     * POST /week-templates
     * Saves the shifts of a calendar week as a template.
     *
     * Body: { "name", "description"?, "source_week", "source_year", "is_favorite"? }
     */
    public function create(): ApiResponse {
        $this->requirePlanner();

        $input = $this->body();
        $name = trim($input->string('name'));
        if ($name === '') {
            $this->fail(t('week_templates.name_required'));
        }
        if (empty($input->raw('source_week')) || empty($input->raw('source_year'))) {
            $this->fail(t('week_templates.week_required'));
        }
        [$year, $week] = $this->week($input->raw('source_year'), $input->raw('source_week'));
        if (mb_strlen($name) > 100) {
            $this->fail(t('week_templates.name_too_long'));
        }
        $description = $input->stringOrNull('description');
        $favorite = $input->bool('is_favorite') ? 1 : 0;

        if ($this->nameTaken($name)) {
            $this->fail(t('week_templates.name_taken'), 409, 'name_taken');
        }

        $stmt = $this->db->prepare("SELECT * FROM shifts WHERE year = ? AND week = ? ORDER BY weekday, start_time");
        $stmt->execute([$year, $week]);
        $weekShifts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($weekShifts)) {
            $this->fail(t('week_templates.week_empty', ['week' => $week, 'year' => $year]));
        }

        try {
            $templateId = $this->transaction(function () use ($name, $description, $favorite, $week, $year, $weekShifts) {
                $this->db->prepare("
                    INSERT INTO week_templates (name, description, is_favorite, source_week, source_year)
                    VALUES (?, ?, ?, ?, ?)
                ")->execute([$name, $description, $favorite, $week, $year]);
                $templateId = (int)$this->db->lastInsertId();

                $insertShift = $this->db->prepare("
                    INSERT INTO week_template_shifts (
                        template_id, weekday, name, start_time, end_time, hours, required_staff,
                        area_id, needs_lead, color, group_id, group_name, qualification_id
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $insertBreak = $this->db->prepare("
                    INSERT INTO week_template_breaks (template_shift_id, start_time, end_time) VALUES (?, ?, ?)
                ");
                $service = new ShiftService($this->db, $this->currentUser());

                foreach ($weekShifts as $shift) {
                    $insertShift->execute([
                        $templateId,
                        $shift['weekday'],
                        $shift['name'],
                        $shift['start_time'],
                        $shift['end_time'],
                        $shift['hours'],
                        $shift['required_staff'],
                        $shift['area_id'],
                        $shift['needs_lead'] ?? 0,
                        $shift['color'],
                        $shift['group_id'],
                        $shift['group_name'] ?? null,
                        $shift['qualification_id'] ?? null,
                    ]);
                    $templateShiftId = $this->db->lastInsertId();
                    foreach ($service->breaks((string)$shift['id']) as $break) {
                        $insertBreak->execute([$templateShiftId, $break['start_time'], $break['end_time']]);
                    }
                }
                return $templateId;
            });
        } catch (Exception $e) {
            $this->safeError(t('week_templates.create_failed'), $e);
        }

        return $this->ok(['id' => $templateId, 'name' => $name, 'shift_count' => count($weekShifts)], 201);
    }

    /**
     * PUT /week-templates/{id}
     * Body: { "name"?, "description"?, "is_favorite"? }
     */
    public function update($params): ApiResponse {
        $this->requirePlanner();
        $id = $params['id'];

        if (!$this->templateName($id)) {
            $this->fail(t('week_templates.not_found'), 404);
        }

        $input = $this->body();
        $fields = [];
        $values = [];
        if ($input->has('name')) {
            $name = trim($input->string('name'));
            if ($name === '' || mb_strlen($name) > 100) {
                $this->fail(t('shift_templates.name_invalid'));
            }
            if ($this->nameTaken($name, $id)) {
                $this->fail(t('week_templates.name_taken_other'), 409, 'name_taken');
            }
            $fields[] = 'name = ?';
            $values[] = $name;
        }
        if ($input->has('description')) {
            $fields[] = 'description = ?';
            $values[] = $input->string('description');
        }
        if ($input->has('is_favorite')) {
            $fields[] = 'is_favorite = ?';
            $values[] = $input->bool('is_favorite') ? 1 : 0;
        }
        if (empty($fields)) {
            $this->fail(t('week_templates.no_fields'));
        }

        $values[] = $id;
        $this->db->prepare("UPDATE week_templates SET " . implode(', ', $fields) . ", updated_at = CURRENT_TIMESTAMP WHERE id = ?")
            ->execute($values);

        return $this->ok();
    }

    /**
     * DELETE /week-templates/{id}
     * Shifts and breaks of the template are deleted via ON DELETE CASCADE.
     */
    public function delete($params): ApiResponse {
        $this->requirePlanner();

        $name = $this->templateName($params['id']);
        if (!$name) {
            $this->fail(t('week_templates.not_found'), 404);
        }

        $this->db->prepare("DELETE FROM week_templates WHERE id = ?")->execute([$params['id']]);
        return $this->ok();
    }

    /**
     * POST /week-templates/{id}/apply
     * Body: { "target_week", "target_year", "overwrite"? (delete the week's existing shifts) }
     */
    public function apply($params): ApiResponse {
        $user = $this->requireScheduling();
        $templateId = $params['id'];

        $input = $this->body();
        if (empty($input->raw('target_week')) || empty($input->raw('target_year'))) {
            $this->fail(t('import.target_required'));
        }
        [$targetYear, $targetWeek] = $this->week($input->raw('target_year'), $input->raw('target_week'));
        $overwrite = $input->bool('overwrite');

        $name = $this->templateName($templateId);
        if (!$name) {
            $this->fail(t('week_templates.not_found'), 404);
        }

        // Area managers only take over shifts of their areas and only overwrite those
        $ownAreas = [];
        $ownAreasOnly = $this->scope($user)->areaSql('area_id', $ownAreas);
        $stmt = $this->db->prepare("SELECT * FROM week_template_shifts WHERE template_id = ?" . $ownAreasOnly);
        $stmt->execute(array_merge([$templateId], $ownAreas));
        $templateShifts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($templateShifts)) {
            $this->fail(t('week_templates.empty'));
        }

        try {
            [$created, $deleted] = $this->transaction(function () use ($templateShifts, $targetYear, $targetWeek, $overwrite, $ownAreasOnly, $ownAreas) {
                $service = new ShiftService($this->db, $this->currentUser());
                $deleted = $overwrite ? $service->delete('year = ? AND week = ?' . $ownAreasOnly, array_merge([$targetYear, $targetWeek], $ownAreas)) : 0;

                $readBreaks = $this->db->prepare("SELECT start_time, end_time FROM week_template_breaks WHERE template_shift_id = ?");
                $groups = [];
                foreach ($templateShifts as $shift) {
                    $newId = $service->copy($shift, $targetYear, $targetWeek, (int)$shift['weekday'], $groups);
                    $readBreaks->execute([$shift['id']]);
                    $service->addBreaks($newId, $readBreaks->fetchAll(PDO::FETCH_ASSOC));
                }
                if ($deleted > 0) {
                    AuditService::logWeek($this->db, $this->currentUser(), 'week_shifts_delete', 'shift', $targetYear, $targetWeek,
                        ['shifts' => $deleted, 'source' => 'week_template']);
                }
                return [count($templateShifts), $deleted];
            });
        } catch (Exception $e) {
            $this->safeError(t('week_templates.apply_failed'), $e);
        }

        return $this->ok([
            'created_count' => $created,
            'deleted_count' => $deleted,
            'template_name' => $name,
            'target_week' => $targetWeek,
            'target_year' => $targetYear,
        ]);
    }

    private function templateName($id): ?string {
        $stmt = $this->db->prepare("SELECT name FROM week_templates WHERE id = ?");
        $stmt->execute([$id]);
        $name = $stmt->fetchColumn();
        return $name === false ? null : (string)$name;
    }

    private function nameTaken(string $name, $exceptId = null): bool {
        $stmt = $this->db->prepare("SELECT 1 FROM week_templates WHERE name = ? AND id IS NOT ?");
        $stmt->execute([$name, $exceptId]);
        return $stmt->fetchColumn() !== false;
    }
}
