<?php
/**
 * Communication: announcements, day and week notes, events with responses
 */
class MessagesController extends BaseController {

    /**
     * Which messages the user sees (see MessageVisibility)
     *
     * @return array{0: string, 1: list<string>} condition and placeholder values
     */
    private function visibility(array $user): array {
        return MessageVisibility::condition(
            $this->db, $user, in_array($user['role'], self::SCHEDULING_ROLES, true), $this->scope($user)->allowedAreas()
        );
    }

    private const CATEGORIES = ['info', 'appointment', 'important', 'warning'];

    /**
     * Category (default info) and area (empty = for everyone) from the input, otherwise 400
     *
     * @return array{0: string, 1: ?string}
     */
    private function categoryAndArea(Input $input): array {
        $category = $input->string('category', 'info');
        if (!in_array($category, self::CATEGORIES, true)) {
            $this->fail(t('messages.category_invalid'), 400);
        }
        $areaId = $input->string('area_id');
        if ($areaId === '') {
            return [$category, null];
        }
        AreaScope::requireAreaExists($this->db, $areaId);
        return [$category, $areaId];
    }

    /** Converts the flags of a message row to booleans */
    private static function asBooleans(array $row): array {
        foreach (['is_read', 'show_on_display', 'show_in_portal', 'show_as_modal', 'pinned', 'active', 'ask_response'] as $field) {
            if (array_key_exists($field, $row)) {
                $row[$field] = (bool)$row[$field];
            }
        }
        return $row;
    }


    /**
     * GET /messages
     * All visible messages, optionally filtered by kind
     */
    public function list($params = []): ApiResponse {
        $user = $this->requireAuth();
        [$condition, $values] = $this->visibility($user);
        $where = ['n.active = 1', $condition];
        // Count acceptances like the response list: active employees the user may see
        $bindings = [];
        $acceptedFilter = $this->scope($user)->employeeSql('m.id', $bindings);
        $bindings = array_merge($bindings, [$user['employee_id'] ?? null], $values);
        $kind = $this->query()->string('kind');
        if ($kind !== '') {
            $where[] = 'n.kind = ?';
            $bindings[] = $kind;
        }

        $stmt = $this->db->prepare("
            SELECT n.*,
                   CASE WHEN ng.id IS NOT NULL THEN 1 ELSE 0 END as is_read,
                   b.name as area_name,
                   (SELECT COUNT(*) FROM event_responses et JOIN employees m ON m.id = et.employee_id
                    WHERE et.message_id = n.id AND et.status = 'accepted' AND m.active = 1 $acceptedFilter) AS accepted_count
            FROM messages n
            LEFT JOIN message_reads ng ON n.id = ng.message_id
                AND ng.employee_id = ?
            LEFT JOIN areas b ON n.area_id = b.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY n.pinned DESC, n.priority DESC, n.created_at DESC
        ");
        $stmt->execute($bindings);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($messages as &$n) {
            if (!$this->responsesVisible($user, $n)) {
                $n['accepted_count'] = null;
            }
        }
        unset($n);
        return $this->ok(array_map([self::class, 'asBooleans'], $messages));
    }

    /**
     * Admin and planner always see the responses to an event, area managers
     * for events without an area and for events of the areas they manage
     */
    private function responsesVisible(array $user, array $event): bool {
        // AreaScope::allowedAreas() only knows the area manager restriction; all other roles would count as "all areas"
        if (!in_array($user['role'], self::SCHEDULING_ROLES, true)) {
            return false;
        }
        $managedAreas = $this->scope($user)->allowedAreas();
        return $managedAreas === null
            || $event['area_id'] === null || $event['area_id'] === ''
            || in_array((string)$event['area_id'], $managedAreas, true);
    }

    /**
     * GET /messages/unread
     * Unread, valid announcements for the portal (modal after login)
     */
    public function unread($params = []): ApiResponse {
        $user = $this->requireAuth();
        $employeeId = $user['employee_id'] ?? null;
        if (!$employeeId) {
            return $this->ok([]);
        }
        $now = date('Y-m-d H:i:s');
        [$condition, $values] = $this->visibility($user);

        $stmt = $this->db->prepare("
            SELECT n.*
            FROM messages n
            LEFT JOIN message_reads ng ON n.id = ng.message_id
                AND ng.employee_id = ?
            WHERE n.kind = 'announcement'
            AND n.active = 1
            AND n.show_in_portal = 1
            AND n.show_as_modal = 1
            AND ng.id IS NULL
            AND " . MessageVisibility::STARTED . "
            AND (n.valid_until IS NULL OR REPLACE(n.valid_until, 'T', ' ') >= ?)
            AND $condition
            ORDER BY n.pinned DESC, n.priority DESC, n.created_at DESC
        ");
        $stmt->execute(array_merge([$employeeId, $now, $now], $values));
        return $this->ok(array_map([self::class, 'asBooleans'], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * GET /messages/archive
     * Visible announcements of the last months (period from the settings)
     */
    public function archive($params = []): ApiResponse {
        $user = $this->requireAuth();
        $months = (int)(new CalendarService($this->db))->settings()['announcement_archive_months'] ?: 6;
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$months} months"));
        [$condition, $values] = $this->visibility($user);

        $stmt = $this->db->prepare("
            SELECT n.*,
                   CASE WHEN ng.id IS NOT NULL THEN 1 ELSE 0 END as is_read,
                   b.name as area_name
            FROM messages n
            LEFT JOIN message_reads ng ON n.id = ng.message_id
                AND ng.employee_id = ?
            LEFT JOIN areas b ON n.area_id = b.id
            WHERE n.kind = 'announcement'
            AND n.active = 1
            AND n.created_at >= ?
            AND $condition
            ORDER BY n.created_at DESC
        ");
        $stmt->execute(array_merge([$user['employee_id'] ?? null, $cutoff], $values));
        return $this->ok(array_map([self::class, 'asBooleans'], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * GET /messages/schedule?week=1&year=2025
     * Notes for the schedule view (day notes, week notes, events)
     */
    public function schedule($params = []): ApiResponse {
        $user = $this->requireAuth();
        [$year, $week] = $this->week($this->query()->raw('year'), $this->query()->raw('week'));

        $dto = new DateTime();
        $dto->setISODate((int)$year, (int)$week);
        $monday = $dto->format('Y-m-d');
        $dto->modify('+6 days');
        $sunday = $dto->format('Y-m-d');
        [$condition, $values] = $this->visibility($user);

        $stmt = $this->db->prepare("
            SELECT n.*, b.name as area_name, et.status AS my_response, et.comment AS my_comment
            FROM messages n
            LEFT JOIN areas b ON n.area_id = b.id
            LEFT JOIN event_responses et ON et.message_id = n.id AND et.employee_id = ?
            WHERE n.active = 1
            AND (
                (n.kind = 'day_note' AND n.date BETWEEN ? AND ?)
                OR (n.kind = 'week_note' AND n.week = ? AND n.year = ?)
                OR (n.kind = 'event' AND n.date BETWEEN ? AND ?)
            )
            AND $condition
            ORDER BY n.kind, n.date, n.priority DESC
        ");
        $stmt->execute(array_merge([$user['employee_id'] ?? null, $monday, $sunday, $week, $year, $monday, $sunday], $values));

        return $this->ok(array_map([self::class, 'asBooleans'], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    private const KINDS = ['announcement', 'day_note', 'week_note', 'event'];

    /**
     * Timestamp from the input ('2026-07-23T08:15' from datetime-local or
     * 'Y-m-d H:i:s') as 'Y-m-d H:i:s', empty null, otherwise 400. Stored with a
     * space so comparisons with date('Y-m-d H:i:s') work.
     */
    private function dateTime($value, string $field): ?string {
        if ($value === null || $value === '') {
            return null;
        }
        $value = is_string($value) ? str_replace('T', ' ', trim($value)) : '';
        if (strlen($value) === 16) {
            $value .= ':00';
        }
        $parsed = DateTime::createFromFormat('!Y-m-d H:i:s', $value);
        if (!$parsed || $parsed->format('Y-m-d H:i:s') !== $value) {
            $this->fail(t('messages.datetime_invalid', ['field' => $field]), 400);
        }
        return $value;
    }

    /** Time "HH:MM" (also when stored with seconds), empty null, otherwise 400 */
    private function timeOfDay($value, string $field): ?string {
        if ($value === null || $value === '') {
            return null;
        }
        $value = is_string($value) ? substr($value, 0, 5) : '';
        if (!is_time($value)) {
            $this->fail(t('messages.time_invalid', ['field' => $field]), 400);
        }
        return $value;
    }

    /** Text from the input (empty null), at most $maxLength characters, otherwise 400 */
    private function text($value, string $field, int $maxLength): ?string {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_int($value)) {
            $this->fail(t('messages.value_invalid', ['field' => $field]), 400);
        }
        $value = trim((string)$value);
        if (mb_strlen($value) > $maxLength) {
            $this->fail(t('messages.too_long', ['field' => $field, 'max' => $maxLength]), 400);
        }
        return $value !== '' ? $value : null;
    }

    /**
     * Stored values of a message from the input, validated the same way for
     * create and update. Fields that do not belong to the kind stay empty
     * (e.g. date of an announcement, "show as modal" for notes).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed> column => value
     */
    private function messageFromInput(array $input): array {
        $e = new Input($input);
        $kind = $e->stringOrNull('kind');
        if (!in_array($kind, self::KINDS, true)) {
            $this->fail($kind ? t('messages.kind_invalid') : t('messages.kind_title_required'), 400);
        }
        $title = $this->text($e->raw('title'), t('messages.field_title'), 200);
        if ($title === null) {
            $this->fail(t('messages.title_required'), 400);
        }
        [$category, $areaId] = $this->categoryAndArea($e);
        $flag = fn(string $field, bool $default) => (int)$e->bool($field, $default);

        $values = [
            'kind' => $kind,
            'title' => $title,
            'body' => $this->text($e->raw('body'), t('messages.field_body'), 10000),
            'category' => $category,
            'color' => color_from_input($e->stringOrNull('color')),
            'area_id' => $areaId,
            'show_on_display' => $flag('show_on_display', false),
            'show_in_portal' => $flag('show_in_portal', true),
            'pinned' => $flag('pinned', false),
            'priority' => $e->int('priority', 0),
            'date' => null, 'week' => null, 'year' => null,
            'valid_from' => null, 'valid_until' => null, 'show_as_modal' => 0,
            'event_start_time' => null, 'event_end_time' => null, 'event_location' => null, 'ask_response' => 0,
        ];

        if ($kind === 'day_note' || $kind === 'event') {
            $date = $e->stringOrNull('date');
            if (!is_date($date)) {
                $this->fail($kind === 'event' ? t('messages.date_required_event') : t('messages.date_required_day_note'), 400);
            }
            $values['date'] = $date;
        }
        if ($kind === 'week_note') {
            if ($e->int('week') === null || $e->int('year') === null) {
                $this->fail(t('messages.week_required'), 400);
            }
            [$year, $week] = $this->week($e->int('year'), $e->int('week'));
            $values['week'] = $week;
            $values['year'] = $year;
        }
        if ($kind === 'announcement') {
            $values['valid_from'] = $this->dateTime($e->raw('valid_from'), t('messages.field_valid_from'));
            $values['valid_until'] = $this->dateTime($e->raw('valid_until'), t('messages.field_valid_until'));
            if ($values['valid_from'] && $values['valid_until'] && $values['valid_until'] < $values['valid_from']) {
                $this->fail(t('messages.end_before_start'), 400);
            }
            $values['show_as_modal'] = $flag('show_as_modal', true);
        }
        if ($kind === 'event') {
            $values['event_start_time'] = $this->timeOfDay($e->raw('event_start_time'), t('messages.field_start'));
            $values['event_end_time'] = $this->timeOfDay($e->raw('event_end_time'), t('messages.field_end'));
            $values['event_location'] = $this->text($e->raw('event_location'), t('messages.field_location'), 200);
            $values['ask_response'] = $flag('ask_response', false);
        }
        return $values;
    }

    /** Audit log entry for a message (without its body) */
    private function logMessage(string $action, string $id, array $values): void {
        $this->auditLog($action, 'message', $id, $values['title'], null, array_intersect_key($values, array_flip([
            'kind', 'area_id', 'date', 'week', 'year', 'valid_from', 'valid_until', 'show_on_display', 'show_in_portal',
        ])));
    }

    /**
     * POST /messages
     * Create a message
     */
    public function create($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);

        $values = $this->messageFromInput($this->input) + ['created_by' => $user['id']];
        $this->db->prepare("
            INSERT INTO messages (" . implode(', ', array_keys($values)) . ")
            VALUES (" . implode(', ', array_fill(0, count($values), '?')) . ")
        ")->execute(array_values($values));
        $id = (string)$this->db->lastInsertId();
        $this->logMessage('message_create', $id, $values);

        return $this->ok(['id' => $id]);
    }

    /**
     * PUT /messages/{id}
     * Update a message, including its kind. Fields not sent keep their value.
     */
    public function update($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);

        $stmt = $this->db->prepare("SELECT * FROM messages WHERE id = ? AND active = 1");
        $stmt->execute([$params['id'] ?? null]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$current) {
            $this->fail(t('messages.not_found'), 404);
        }

        $values = $this->messageFromInput($this->input + $current);
        $this->db->prepare("
            UPDATE messages SET " . implode(' = ?, ', array_keys($values)) . " = ?, updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ")->execute(array_merge(array_values($values), [$current['id']]));
        $this->logMessage('message_update', (string)$current['id'], $values);

        return $this->ok();
    }

    /**
     * DELETE /messages/{id}
     * Delete a message (kept as inactive)
     */
    public function delete($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);

        $stmt = $this->db->prepare("SELECT * FROM messages WHERE id = ? AND active = 1");
        $stmt->execute([$params['id'] ?? null]);
        $message = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$message) {
            $this->fail(t('messages.not_found'), 404);
        }
        $this->db->prepare("UPDATE messages SET active = 0 WHERE id = ?")->execute([$message['id']]);
        $this->logMessage('message_delete', (string)$message['id'], $message);

        return $this->ok();
    }

    /** Possible responses to an event */
    private const RESPONSES = ['accepted', 'declined', 'maybe'];

    /** An active event visible to the user (otherwise 404) */
    private function visibleEvent(array $user, $id): array {
        [$condition, $values] = $this->visibility($user);
        $stmt = $this->db->prepare("SELECT n.* FROM messages n WHERE n.id = ? AND n.kind = 'event' AND n.active = 1 AND $condition");
        $stmt->execute(array_merge([$id], $values));
        $event = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$event) {
            $this->fail(t('messages.event_not_found'), 404);
        }
        return $event;
    }

    /**
     * POST /messages/{id}/response {status, comment?}
     * Response of the logged-in employee, as long as the event is not over
     */
    public function respond($params = []): ApiResponse {
        $user = $this->requireAuth();
        if (empty($user['employee_id'])) {
            $this->fail(t('messages.response_requires_employee'), 403);
        }
        $status = $this->body()->stringOrNull('status');
        if (!in_array($status, self::RESPONSES, true)) {
            $this->fail(t('messages.response_invalid'), 400);
        }
        $event = $this->visibleEvent($user, $params['id'] ?? null);
        if (empty($event['ask_response'])) {
            $this->fail(t('messages.response_not_requested'), 400);
        }
        if ($event['date'] < date('Y-m-d')) {
            $this->fail(t('messages.event_over'), 400);
        }
        $comment = mb_substr(trim($this->body()->string('comment')), 0, 500);

        $this->db->prepare("
            INSERT INTO event_responses (message_id, employee_id, status, comment, updated_at)
            VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)
            ON CONFLICT(message_id, employee_id) DO UPDATE SET
                status = excluded.status, comment = excluded.comment, updated_at = CURRENT_TIMESTAMP
        ")->execute([$event['id'], $user['employee_id'], $status, $comment !== '' ? $comment : null]);

        return $this->ok(['status' => $status]);
    }

    /**
     * GET /messages/{id}/responses
     * Responses to an event: all active employees who see it (all without an
     * area, otherwise those of the area), status "open" without an answer.
     * Area managers only see employees of the areas they manage.
     */
    public function responses($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        $event = $this->visibleEvent($user, $params['id'] ?? null);
        if (!$this->responsesVisible($user, $event)) {
            $this->fail(t('common.area_forbidden'), 403);
        }

        $values = [$event['id']];
        $areaFilter = '';
        if ($event['area_id'] !== null && $event['area_id'] !== '') {
            $areaFilter = 'AND ' . EmployeeAreas::inAreasSql('m.id', 1);
            $values[] = (string)$event['area_id'];
        }
        $areaFilter .= $this->scope($user)->employeeSql('m.id', $values);
        $stmt = $this->db->prepare("
            SELECT m.id AS employee_id, m.name, COALESCE(et.status, 'open') AS status, et.comment, et.updated_at
            FROM employees m
            LEFT JOIN event_responses et ON et.employee_id = m.id AND et.message_id = ?
            WHERE m.active = 1 $areaFilter
            ORDER BY CASE COALESCE(et.status, 'open') WHEN 'accepted' THEN 0 WHEN 'maybe' THEN 1 WHEN 'declined' THEN 2 ELSE 3 END, m.name
        ");
        $stmt->execute($values);
        $participants = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $counts = array_fill_keys(array_merge(self::RESPONSES, ['open']), 0);
        foreach ($participants as $t) {
            $counts[$t['status']]++;
        }
        return $this->ok(['responses' => $participants, 'counts' => $counts]);
    }

    /**
     * POST /messages/{id}/read
     * Mark a message as read
     */
    public function markRead($params = []): ApiResponse {
        $user = $this->requireAuth();
        $employeeId = $user['employee_id'] ?? null;

        if (!$employeeId) {
            $this->fail(t('messages.no_employee'), 400);
        }

        $id = $params['id'] ?? null;
        if (!$id) {
            $this->fail(t('messages.id_required'), 400);
        }
        [$condition, $values] = $this->visibility($user);
        $stmt = $this->db->prepare("SELECT 1 FROM messages n WHERE n.id = ? AND $condition");
        $stmt->execute(array_merge([$id], $values));
        if (!$stmt->fetchColumn()) {
            $this->fail(t('messages.not_found'), 404);
        }

        $stmt = $this->db->prepare("
            INSERT OR IGNORE INTO message_reads (message_id, employee_id)
            VALUES (?, ?)
        ");
        $stmt->execute([$id, $employeeId]);

        return $this->ok();
    }

    /**
     * POST /messages/read-all
     * Mark all visible announcements that have started as read
     * (scheduled ones stay unread and appear once they start)
     */
    public function markAllRead($params = []): ApiResponse {
        $user = $this->requireAuth();
        $employeeId = $user['employee_id'] ?? null;
        if (!$employeeId) {
            $this->fail(t('messages.no_employee'), 400);
        }
        [$condition, $values] = $this->visibility($user);

        $stmt = $this->db->prepare("
            INSERT OR IGNORE INTO message_reads (message_id, employee_id)
            SELECT n.id, ?
            FROM messages n
            WHERE n.kind = 'announcement'
            AND n.active = 1
            AND " . MessageVisibility::STARTED . "
            AND $condition
        ");
        $stmt->execute(array_merge([$employeeId, date('Y-m-d H:i:s')], $values));
        return $this->ok();
    }
}
