<?php
/**
 * Shift templates: recurring single shifts (weekly, every X weeks or monthly)
 * from which the shifts of a period are generated.
 */
class ShiftTemplatesController extends BaseController {

    private const RECURRENCES = ['weekly', 'every_x_weeks', 'monthly'];

    /** Template fields taken from the input (checked by validateTemplate); qualification_id is handled separately */
    private const FIELDS = [
        'name', 'area_id', 'recurrence', 'recurrence_interval',
        'weekdays', 'day_of_month', 'start_time', 'end_time',
        'required_staff', 'needs_lead', 'valid_from', 'valid_until',
        'skip_holidays', 'active',
    ];

    /** Generating from an existing template: values from the dialog that override the template. */
    private const OVERRIDABLE = ['name', 'area_id', 'start_time', 'end_time', 'weekdays', 'recurrence', 'recurrence_interval', 'day_of_month'];

    /**
     * Template fields (FIELDS) as given in the input, including null
     * (e.g. valid_until: null removes the end; Input::has() treats null as
     * missing). validateTemplate checks the values and deliberately accepts
     * several types (weekdays as a list or "1,3,5", flags as 0/1 or true/false).
     *
     * @return array<string, mixed>
     */
    private function templateFieldsFromInput(): array {
        return array_intersect_key($this->input, array_flip(self::FIELDS));
    }


    private function requirePlanner(): void {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
    }

    /**
     * GET /shift-templates
     */
    public function list(): ApiResponse {
        $this->requirePlanner();

        $templates = $this->db->query("
            SELECT sv.id, sv.name, sv.area_id, b.name AS area_name, b.color AS area_color,
                   sv.recurrence, sv.recurrence_interval, sv.weekdays, sv.day_of_month,
                   sv.start_time, sv.end_time, sv.required_staff, sv.needs_lead,
                   sv.qualification_id, sv.valid_from, sv.valid_until, sv.skip_holidays,
                   sv.active, sv.created_at, sv.updated_at,
                   h.generated_at AS last_generated_at, h.to_week AS last_to_week, h.to_year AS last_to_year
            FROM shift_templates sv
            LEFT JOIN areas b ON b.id = sv.area_id
            -- Latest run (up to which week shifts exist)
            LEFT JOIN shift_template_runs h ON h.id = (
                SELECT MAX(id) FROM shift_template_runs WHERE template_id = sv.id
            )
            ORDER BY sv.active DESC, sv.name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $special = new SpecialShiftService($this->db);
        foreach ($templates as &$template) {
            $template['id'] = (int)$template['id'];
            $template['recurrence_interval'] = (int)$template['recurrence_interval'];
            $template['day_of_month'] = $template['day_of_month'] ? (int)$template['day_of_month'] : null;
            // From the times and the night shift setting (System > shift detection)
            $template['is_night_shift'] = $special->isNightShift($template['start_time'], $template['end_time']);
            $template['required_staff'] = (int)$template['required_staff'];
            $template['qualification_id'] = $template['qualification_id'] !== null ? (int)$template['qualification_id'] : null;
            $template['needs_lead'] = (bool)$template['needs_lead'];
            $template['skip_holidays'] = (bool)$template['skip_holidays'];
            $template['active'] = (bool)$template['active'];
        }

        return $this->ok($templates);
    }

    /**
     * POST /shift-templates
     * With "generate": true, shifts are generated right away from
     * generate_from_week/-year to generate_to_week/-year (default: up to the
     * last week of the year). "breaks": [{start_time, end_time}] apply to all
     * generated shifts.
     */
    public function create(): ApiResponse {
        // Area managers too (recurring shifts from "quick create"), only for their areas
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        $input = $this->body();
        $this->scope($user)->requireArea($input->stringOrNull('area_id'));
        $this->checked(fn() => ShiftValues::check($this->input));
        $template = $this->validateTemplate($this->templateFieldsFromInput() + ['active' => 1]);
        $template['qualification_id'] = $this->checked(fn() => (new QualificationService($this->db))->shiftValue($input->stringOrNull('qualification_id')));
        $breaks = $input->list('breaks');
        $skipExisting = $input->bool('skip_existing');

        $period = null;
        if ($input->bool('generate')) {
            $toYear = $input->int('generate_to_year', (int)date('Y'), 2000, 2100);
            $period = $this->period(
                $input->int('generate_from_year', (int)date('Y')),
                $input->int('generate_from_week', 1),
                $toYear,
                $input->int('generate_to_week') ?? iso_weeks_in_year($toYear)
            );
        }

        try {
            [$templateId, $generated] = $this->transaction(function () use ($template, $period, $breaks, $skipExisting) {
                $this->db->prepare("INSERT INTO shift_templates (" . implode(', ', array_keys($template)) . ")
                    VALUES (" . implode(', ', array_fill(0, count($template), '?')) . ")")->execute(array_values($template));
                $templateId = (int)$this->db->lastInsertId();
                $this->saveBreaks($templateId, $breaks);

                $generated = 0;
                if ($period) {
                    $generated = $this->generateShifts([$this->loadTemplate($templateId)], $period, $skipExisting)['total'];
                    $this->recordRun($templateId, $period, $generated);
                }
                return [$templateId, $generated];
            });
        } catch (Exception $e) {
            $this->safeError(t('shift_templates.create_failed'), $e);
        }

        return $this->ok(['id' => $templateId, 'generated_count' => $generated], 201);
    }

    /**
     * PUT /shift-templates/{id}
     * Changes the given fields; the resulting template is then checked as a whole.
     */
    public function update($params): ApiResponse {
        $this->requirePlanner();
        $id = $params['id'];

        $template = $this->loadTemplate($id);
        if (!$template) {
            $this->fail(t('shift_templates.not_found'), 404);
        }
        $changes = $this->templateFieldsFromInput();
        if (!$changes && !$this->body()->given('qualification_id')) {
            $this->fail(t('shift_templates.no_fields'));
        }
        $this->checked(fn() => ShiftValues::check($this->input));
        $updated = $this->validateTemplate($changes + array_intersect_key($template, array_flip(self::FIELDS)));
        if ($this->body()->given('qualification_id')) {
            $updated['qualification_id'] = $this->checked(fn() => (new QualificationService($this->db))->shiftValue($this->body()->stringOrNull('qualification_id')));
        }

        $this->db->prepare("UPDATE shift_templates SET " . implode(' = ?, ', array_keys($updated)) . " = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
            ->execute([...array_values($updated), $id]);

        return $this->ok();
    }

    /** Yes/no value as 0 or 1 (true/false, 0/1, "0"/"1"), otherwise 400 */
    private function flag(array $template, string $field, int $default): int {
        $value = $template[$field] ?? $default;
        if (!in_array($value, [0, 1, '0', '1', true, false], true)) {
            $this->fail(t('common.flag_invalid', ['field' => $field]));
        }
        return (int)$value;
    }

    /**
     * Checks a complete template (fields from FIELDS) and returns it in stored
     * form; invalid or missing values end with 400. Without weekdays (for
     * weekly recurrence) or with equal times, no or useless shifts would be
     * created silently.
     *
     * @return array<string, mixed>
     */
    private function validateTemplate(array $v): array {
        $name = is_string($v['name'] ?? null) ? trim($v['name']) : '';
        if ($name === '' || mb_strlen($name) > 100) {
            $this->fail(t('shift_templates.name_invalid'));
        }
        $areaId = $v['area_id'] ?? null;
        if (!is_scalar($areaId) || (string)$areaId === '') {
            $this->fail(t('shift_templates.area_required'));
        }
        AreaScope::requireAreaExists($this->db, $areaId);

        $recurrence = $v['recurrence'] ?? null;
        if (!in_array($recurrence, self::RECURRENCES, true)) {
            $this->fail(t('shift_templates.recurrence_invalid'));
        }
        $interval = filter_var($v['recurrence_interval'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 52]]);
        if ($interval === false) {
            $this->fail(t('shift_templates.interval_invalid'));
        }
        $weekdays = $v['weekdays'] ?? null;
        $weekdays = is_array($weekdays) ? implode(',', array_filter($weekdays, 'is_scalar')) : (is_scalar($weekdays) ? str_replace(' ', '', (string)$weekdays) : '');
        if ($weekdays !== '' && !preg_match('/^[1-7](,[1-7])*$/', $weekdays)) {
            $this->fail(t('common.weekdays_invalid'));
        }
        if ($weekdays === '' && $recurrence !== 'monthly') {
            $this->fail(t('shift_templates.weekdays_required'));
        }
        $dayOfMonth = $v['day_of_month'] ?? null;
        $this->checkDayOfMonth($recurrence, $dayOfMonth);

        foreach (['start_time', 'end_time'] as $field) {
            if (!is_time(is_string($v[$field] ?? null) ? substr($v[$field], 0, 5) : null)) {
                $this->fail(t('shift_templates.times_invalid'));
            }
        }
        $start = substr($v['start_time'], 0, 5);
        $end = substr($v['end_time'], 0, 5);
        if ($start === $end) {
            $this->fail(t('shifts.start_equals_end'));
        }
        $requiredStaff = filter_var($v['required_staff'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($requiredStaff === false) {
            $this->fail(t('common.required_staff_invalid'));
        }

        $validFrom = $v['valid_from'] ?? null;
        if (!is_date($validFrom)) {
            $this->fail(t('shift_templates.valid_from_invalid'));
        }
        $validUntil = $v['valid_until'] ?? null;
        $validUntil = $validUntil === '' ? null : $validUntil;
        if ($validUntil !== null && (!is_date($validUntil) || $validUntil < $validFrom)) {
            $this->fail(t('shift_templates.valid_until_invalid'));
        }

        return [
            'name' => $name,
            'area_id' => (string)$areaId,
            'recurrence' => $recurrence,
            'recurrence_interval' => $interval,
            'weekdays' => $weekdays !== '' ? $weekdays : null,
            'day_of_month' => $dayOfMonth === null || $dayOfMonth === '' ? null : (int)$dayOfMonth,
            'start_time' => $start,
            'end_time' => $end,
            'required_staff' => $requiredStaff,
            'needs_lead' => $this->flag($v, 'needs_lead', 0),
            'valid_from' => $validFrom,
            'valid_until' => $validUntil,
            'skip_holidays' => $this->flag($v, 'skip_holidays', 0),
            'active' => $this->flag($v, 'active', 1),
        ];
    }

    /**
     * DELETE /shift-templates/{id}
     * Shifts generated earlier remain.
     */
    public function delete($params): ApiResponse {
        $this->requirePlanner();

        $template = $this->loadTemplate($params['id']);
        if (!$template) {
            $this->fail(t('shift_templates.not_found'), 404);
        }

        $this->transaction(function () use ($params) {
            // Generated shifts remain, but without a reference to the deleted template
            $this->db->prepare("UPDATE shifts SET template_id = NULL WHERE template_id = ?")->execute([$params['id']]);
            $this->db->prepare("DELETE FROM shift_templates WHERE id = ?")->execute([$params['id']]);
        });
        return $this->ok();
    }

    /**
     * POST /shift-templates/{id}/toggle
     */
    public function toggle($params): ApiResponse {
        $this->requirePlanner();

        $template = $this->loadTemplate($params['id']);
        if (!$template) {
            $this->fail(t('shift_templates.not_found'), 404);
        }

        $active = $template['active'] ? 0 : 1;
        $this->db->prepare("UPDATE shift_templates SET active = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
            ->execute([$active, $params['id']]);

        return $this->ok([
            'active' => (bool)$active,
            'message' => $active ? t('shift_templates.activated') : t('shift_templates.deactivated'),
        ]);
    }

    /**
     * POST /shift-templates/generate
     * Generates shifts from active templates.
     *
     * Body: {
     *   "from_week", "from_year", "to_week", "to_year",
     *   "template_ids": [1, 2]?,       // empty = all active
     *   "skip_existing": true?,       // do not create the same shift twice on the same day
     *   "override_<field>": ...       // values from the dialog that override the templates for this run
     * }
     */
    public function generate(): ApiResponse {
        $this->requirePlanner();
        $this->checked(fn() => ShiftValues::check($this->input, 'override_'));
        $period = $this->periodFromInput();

        $ids = $this->body()->list('template_ids');
        if (array_filter($ids, fn($id) => !is_int($id) && !(is_string($id) && ctype_digit($id)))) {
            $this->fail(t('shift_templates.ids_invalid'));
        }
        if ($ids) {
            // Loaded with breaks: generated shifts take over the template's breaks
            $templates = [];
            foreach (array_unique($ids) as $id) {
                $template = $this->loadTemplate($id) ?? $this->fail(t('shift_templates.not_found'), 404);
                if (!$template['active']) {
                    $this->fail(t('shift_templates.inactive', ['name' => $template['name']]));
                }
                $templates[] = $template;
            }
        } else {
            $templates = array_map(fn($id) => $this->loadTemplate($id),
                $this->db->query("SELECT id FROM shift_templates WHERE active = 1")->fetchAll(PDO::FETCH_COLUMN));
        }
        if (empty($templates)) {
            $this->fail(t('shift_templates.none_active'));
        }

        $sunday = (clone $period['to'])->modify('+6 days')->format('Y-m-d');
        // If the period ends before every template becomes valid, nothing would be created silently
        $earliest = min(array_column($templates, 'valid_from'));
        if ($earliest > $sunday) {
            $this->fail(t('shift_templates.range_before_valid', ['date' => date('d.m.Y', strtotime($earliest))]));
        }
        $extended = [];
        // Qualification from the dialog, including "none" (empty)
        $qualification = $this->body()->given('override_qualification_id')
            ? ['value' => $this->checked(fn() => (new QualificationService($this->db))->shiftValue($this->body()->stringOrNull('override_qualification_id')))]
            : null;
        $skipExisting = $this->body()->bool('skip_existing');
        foreach ($templates as &$template) {
            foreach (self::OVERRIDABLE as $field) {
                // Raw: validateTemplate then checks the whole template (weekdays as a list or text)
                $value = $this->body()->raw("override_$field");
                if ($value !== null && $value !== '') {
                    $template[$field] = $value;
                }
            }
            // With the values from the dialog the template must still be valid
            $template = $this->validateTemplate($template) + $template;
            if ($qualification !== null) {
                $template['qualification_id'] = $qualification['value'];
            }
            // Explicitly generated for a later period: extend the validity,
            // otherwise no shifts would be created silently
            if (!empty($template['valid_until']) && $template['valid_until'] < $sunday) {
                $template['valid_until'] = $sunday;
                $extended[] = (int)$template['id'];
            }
        }
        unset($template);

        try {
            $result = $this->transaction(function () use ($templates, $period, $extended, $sunday, $skipExisting) {
                if ($extended) {
                    $this->db->prepare("UPDATE shift_templates SET valid_until = ?, updated_at = CURRENT_TIMESTAMP WHERE id IN ("
                        . implode(',', array_fill(0, count($extended), '?')) . ")")->execute(array_merge([$sunday], $extended));
                }
                $result = $this->generateShifts($templates, $period, $skipExisting);
                foreach ($templates as $template) {
                    $this->recordRun((int)$template['id'], $period, $result['per_template'][$template['id']] ?? 0);
                }
                return $result;
            });
        } catch (Exception $e) {
            $this->safeError(t('shift_templates.generate_failed'), $e);
        }

        return $this->ok([
            'generated_count' => $result['total'],
            'skipped_count' => $result['skipped'],
            'template_count' => count($templates),
            'valid_until_extended_to' => $extended ? $sunday : null,
            'message' => t('shift_templates.generated', ['count' => $result['total'], 'templates' => count($templates)]),
        ]);
    }

    /**
     * POST /shift-templates/generate-manual
     * Generates shifts from the values in the dialog; with "save_as_template"
     * they are also saved as a template.
     */
    public function generateManual(): ApiResponse {
        $this->requirePlanner();
        $this->checked(fn() => ShiftValues::check($this->input));
        $period = $this->periodFromInput();

        $input = $this->body();
        // Without a name the shifts get the stored name from the language file
        $name = trim($input->string('name'));
        $template = $this->validateTemplate([
            'name' => $name !== '' ? $name : t('shift_templates.manual_name'),
            'recurrence' => $input->string('recurrence', 'weekly'),
            'valid_from' => $period['from']->format('Y-m-d'),
            'valid_until' => (clone $period['to'])->modify('+6 days')->format('Y-m-d'),
        ] + $this->templateFieldsFromInput());
        $template['qualification_id'] = $this->checked(fn() => (new QualificationService($this->db))->shiftValue($input->stringOrNull('qualification_id')));
        $saveAsTemplate = $input->bool('save_as_template');
        $skipExisting = $input->bool('skip_existing');

        try {
            [$templateId, $result] = $this->transaction(function () use ($template, $saveAsTemplate, $period, $skipExisting) {
                $templateId = null;
                if ($saveAsTemplate) {
                    $this->db->prepare("INSERT INTO shift_templates (" . implode(', ', array_keys($template)) . ")
                        VALUES (" . implode(', ', array_fill(0, count($template), '?')) . ")")->execute(array_values($template));
                    $templateId = (int)$this->db->lastInsertId();
                }

                $result = $this->generateShifts([$template + ['id' => $templateId]], $period, $skipExisting);
                if ($templateId) {
                    $this->recordRun($templateId, $period, $result['total']);
                }
                return [$templateId, $result];
            });
        } catch (Exception $e) {
            $this->safeError(t('shift_templates.generate_failed'), $e);
        }

        return $this->ok([
            'generated_count' => $result['total'],
            'skipped_count' => $result['skipped'],
            'template_created' => $templateId !== null,
            'template_id' => $templateId,
            'message' => $templateId !== null
                ? t('shift_templates.generated_saved', ['count' => $result['total']])
                : t('shift_templates.generated_manual', ['count' => $result['total']]),
        ]);
    }

    private function loadTemplate($id): ?array {
        $stmt = $this->db->prepare("
            SELECT sv.*, b.name AS area_name, b.color AS area_color
            FROM shift_templates sv
            LEFT JOIN areas b ON b.id = sv.area_id
            WHERE sv.id = ?
        ");
        $stmt->execute([$id]);
        $template = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$template) {
            return null;
        }

        $stmt = $this->db->prepare("SELECT start_time, end_time FROM shift_template_breaks WHERE template_id = ? ORDER BY start_time");
        $stmt->execute([$id]);
        $template['breaks'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $template;
    }

    /** Monthly recurrence needs a day from 1 to 31 */
    private function checkDayOfMonth(?string $recurrence, $dayOfMonth): void {
        $empty = $dayOfMonth === null || $dayOfMonth === '';
        if (($recurrence === 'monthly' || !$empty)
            && filter_var($dayOfMonth, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 31]]) === false) {
            $this->fail(t('shift_templates.day_of_month_invalid'));
        }
    }

    /**
     * Dates in the period on which a template gets shifts: weekly and "every
     * X weeks" on its weekdays (rhythm counted from the start of validity),
     * monthly on the day of month (in shorter months on the last day).
     *
     * @param array{from: DateTime, to: DateTime} $period
     * @return list<string> dates (Y-m-d)
     */
    private function occurrences(array $template, array $period): array {
        $first = $period['from']->format('Y-m-d');
        $last = (clone $period['to'])->modify('+6 days')->format('Y-m-d');
        $dates = [];

        if ($template['recurrence'] === 'monthly') {
            $day = max(1, min(31, (int)$template['day_of_month']));
            for ($month = new DateTime(substr($first, 0, 7) . '-01'); $month->format('Y-m-d') <= $last; $month->modify('+1 month')) {
                $date = $month->format('Y-m-') . sprintf('%02d', min($day, (int)$month->format('t')));
                if ($date >= $first && $date <= $last) {
                    $dates[] = $date;
                }
            }
            return $dates;
        }

        $interval = $template['recurrence'] === 'every_x_weeks' ? max(1, (int)$template['recurrence_interval']) : 1;
        $weekdays = array_filter(array_map('intval', explode(',', (string)($template['weekdays'] ?? ''))), fn($d) => $d >= 1 && $d <= 7);
        // "Every X weeks" counts from the week the template becomes valid, so
        // the rhythm does not depend on the chosen generation period
        $firstWeek = (new DateTime($template['valid_from'] ?: $first))->modify('monday this week');
        for ($monday = clone $period['from']; $monday <= $period['to']; $monday->modify('+7 days')) {
            $weeksSinceStart = intdiv((int)$firstWeek->diff($monday)->format('%r%a'), 7);
            if ($weeksSinceStart < 0 || $weeksSinceStart % $interval !== 0) {
                continue;
            }
            foreach ($weekdays as $weekday) {
                $dates[] = (clone $monday)->modify('+' . ($weekday - 1) . ' days')->format('Y-m-d');
            }
        }
        return $dates;
    }

    /** @param list<mixed> $breaks checked by ShiftValues::check */
    private function saveBreaks(int $templateId, array $breaks): void {
        $insert = $this->db->prepare("INSERT INTO shift_template_breaks (template_id, start_time, end_time) VALUES (?, ?, ?)");
        foreach ($breaks as $break) {
            if (!empty($break['start_time']) && !empty($break['end_time'])) {
                $insert->execute([$templateId, $break['start_time'], $break['end_time']]);
            }
        }
    }

    private function recordRun(int $templateId, array $period, int $count): void {
        $this->db->prepare("
            INSERT INTO shift_template_runs (template_id, from_week, from_year, to_week, to_year, shift_count, user_id)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $templateId,
            (int)$period['from']->format('W'), (int)$period['from']->format('o'),
            (int)$period['to']->format('W'), (int)$period['to']->format('o'),
            $count,
            $this->currentUser()['id'] ?? null,
        ]);
    }

    /** @return array{from: DateTime, to: DateTime} */
    private function periodFromInput(): array {
        $values = [];
        foreach (['from_week', 'from_year', 'to_week', 'to_year'] as $field) {
            $values[$field] = $this->body()->int($field);
            if (empty($values[$field])) {
                $this->fail(t('shift_templates.range_required'));
            }
        }
        return $this->period($values['from_year'], $values['from_week'], $values['to_year'], $values['to_week']);
    }

    /**
     * Monday of the first and Monday of the last week. Limited to about two
     * years so that a typo in the year does not create tens of thousands of shifts.
     *
     * @return array{from: DateTime, to: DateTime}
     */
    private function period(int $fromYear, int $fromWeek, int $toYear, int $toWeek): array {
        if (min($fromYear, $toYear) < 2000 || max($fromYear, $toYear) > 2100) {
            $this->fail(t('shift_templates.year_out_of_range'));
        }
        $this->week($fromYear, $fromWeek);
        $this->week($toYear, $toWeek);
        $from = (new DateTime())->setISODate($fromYear, $fromWeek)->setTime(0, 0);
        $to = (new DateTime())->setISODate($toYear, $toWeek)->setTime(0, 0);
        if ($to < $from) {
            $this->fail(t('shift_templates.range_reversed'));
        }
        if ($from->diff($to)->days / 7 > 104) {
            $this->fail(t('shift_templates.range_too_long'));
        }
        return ['from' => $from, 'to' => $to];
    }

    /**
     * Whether the template already has a shift on this day ("skip existing").
     * When in doubt a shift counts as existing: duplicates are more annoying
     * than a missing shift that the next run adds.
     *
     * A shift on the same day, in the same area and with the same times does
     * NOT count as existing if it clearly belongs to another template that
     * would get a shift with the same times on this day itself ($otherTemplates):
     *  - it references such a template, or
     *  - it references no such template but has the name of one.
     * In all other cases it counts: generated from this template (also after
     * renaming), same name, created by hand, from a deleted, deactivated or
     * since changed template, from a copied week.
     * This way two templates with equal times both get their shift, without
     * the successor of a deactivated template creating duplicates.
     *
     * @param list<array{name: string, template_id: int|string|null}> $shifts same day, area and times
     * @param array<int, string> $otherTemplates ID => name of the other active templates with an occurrence on this day and the same times
     */
    private function alreadyGenerated(array $template, array $shifts, array $otherTemplates): bool {
        $ownId = isset($template['id']) ? (int)$template['id'] : null;
        foreach ($shifts as $shift) {
            $reference = $shift['template_id'] !== null ? (int)$shift['template_id'] : null;
            if ($reference !== null && $reference === $ownId) {
                return true;
            }
            if ($shift['name'] === $template['name']) {
                return true;
            }
            $belongsToOther = ($reference !== null && isset($otherTemplates[$reference]))
                || in_array($shift['name'], $otherTemplates, true);
            if (!$belongsToOther) {
                return true;
            }
        }
        return false;
    }

    /**
     * Creates shifts for every template on its occurrences (occurrences()),
     * within its validity. The shifts have no color of their own (the area's).
     *
     * @param array{from: DateTime, to: DateTime} $period
     * @return array{total: int, skipped: int, per_template: array<int|string, int>}
     */
    private function generateShifts(array $templates, array $period, bool $skipExisting): array {
        $insert = $this->db->prepare("
            INSERT INTO shifts (year, week, weekday, name, start_time, end_time, hours, required_staff, area_id, needs_lead, qualification_id, color, template_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?)
        ");
        // "Skip existing": shifts on the same day, in the same area and with the same times
        $existing = $this->db->prepare("
            SELECT name, template_id FROM shifts
            WHERE year = ? AND week = ? AND weekday = ? AND area_id = ? AND start_time = ? AND end_time = ?
        ");
        $service = new ShiftService($this->db, $this->currentUser());
        $releases = new WeekReleaseService($this->db, $this->currentUser());
        $holidayService = new PublicHolidayService($this->db);
        $holidays = $holidayService->inRange(
            $period['from']->format('Y-m-d'),
            (clone $period['to'])->modify('+6 days')->format('Y-m-d')
        );
        // For "skip existing": on which days of the period each active template
        // would get a shift itself (occurrence, validity, holidays). Only such a
        // template can compete with an existing shift for its slot.
        $activeOccurrences = [];
        if ($skipExisting) {
            foreach ($this->db->query("SELECT * FROM shift_templates WHERE active = 1")->fetchAll(PDO::FETCH_ASSOC) as $v) {
                $days = array_filter($this->occurrences($v, $period), fn(string $date) =>
                    $date >= $v['valid_from'] && (empty($v['valid_until']) || $date <= $v['valid_until'])
                    && (empty($v['skip_holidays']) || !isset($holidays[$date])
                        || !$holidayService->appliesToShift($holidays[$date], (string)$v['start_time'])));
                $activeOccurrences[(int)$v['id']] = [
                    'slot' => "{$v['area_id']}|{$v['start_time']}|{$v['end_time']}", 'name' => $v['name'], 'days' => array_flip($days),
                ];
            }
        }
        $result = ['total' => 0, 'skipped' => 0, 'per_template' => []];

        foreach ($templates as $template) {
            $breaks = $template['breaks'] ?? [];

            foreach ($this->occurrences($template, $period) as $date) {
                if ($date < $template['valid_from'] || (!empty($template['valid_until']) && $date > $template['valid_until'])) {
                    continue;
                }
                if (!empty($template['skip_holidays']) && isset($holidays[$date])
                    && $holidayService->appliesToShift($holidays[$date], (string)$template['start_time'])) {
                    continue;
                }
                $day = new DateTime($date);
                $year = (int)$day->format('o');
                $week = (int)$day->format('W');
                $weekday = (int)$day->format('N');
                if ($skipExisting) {
                    $existing->execute([$year, $week, $weekday, $template['area_id'], $template['start_time'], $template['end_time']]);
                    $shifts = $existing->fetchAll(PDO::FETCH_ASSOC);
                    $existing->closeCursor();
                    $slot = "{$template['area_id']}|{$template['start_time']}|{$template['end_time']}";
                    // Other active templates that would get a shift with the same times on this day themselves
                    $otherTemplates = [];
                    foreach ($activeOccurrences as $id => $other) {
                        if ($id !== (int)($template['id'] ?? 0) && $other['slot'] === $slot && isset($other['days'][$date])) {
                            $otherTemplates[$id] = $other['name'];
                        }
                    }
                    if ($this->alreadyGenerated($template, $shifts, $otherTemplates)) {
                        $result['skipped']++;
                        continue;
                    }
                }

                $insert->execute([
                    $year, $week, $weekday, $template['name'], $template['start_time'], $template['end_time'],
                    shift_hours($template['start_time'], $template['end_time'], $date), $template['required_staff'], $template['area_id'], $template['needs_lead'] ?? 0,
                    $template['qualification_id'] ?? null, $template['id'] ?? null,
                ]);
                $newId = (string)$this->db->lastInsertId();
                $service->addBreaks($newId, $breaks);
                $releases->shiftAdded($newId);
                $result['total']++;
                $key = $template['id'] ?? 0;
                $result['per_template'][$key] = ($result['per_template'][$key] ?? 0) + 1;
            }
        }
        return $result;
    }
}
