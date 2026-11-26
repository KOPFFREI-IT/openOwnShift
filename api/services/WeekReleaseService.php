<?php
/**
 * Week releases per area. The only place for the rule of what employees see:
 * a shift, as soon as its week is released for the shift's area (status
 * "released" or "draft").
 *
 * Status per week and area:
 *  - no row:   not released, only visible in the planner
 *  - released: released
 *  - draft:    released, changed since; changes are collected and reported
 *              on the next release (stays visible)
 */
class WeekReleaseService {
    private PDO $db;
    /** User of the request; their user name goes into the change log */
    private ?array $user;

    public function __construct(PDO $db, ?array $user = null) {
        $this->db = $db;
        $this->user = $user;
    }

    /**
     * SQL condition "week is released for the area", e.g.
     * sqlReleased('d.year', 'd.week', 'ws.area_id').
     */
    public static function sqlReleased(string $year, string $week, string $area): string {
        return "EXISTS (SELECT 1 FROM week_releases kf WHERE kf.year = {$year} AND kf.week = {$week} AND kf.area_id = {$area})";
    }

    /** @return array<string, string> area id => status of the released areas of the week */
    public function status(int $year, int $week): array {
        $stmt = $this->db->prepare("SELECT area_id, status FROM week_releases WHERE year = ? AND week = ?");
        $stmt->execute([$year, $week]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Is the week released for at least one area? */
    public function isReleasedAnywhere(int $year, int $week): bool {
        return $this->status($year, $week) !== [];
    }

    /**
     * Releases the week for the areas (first time or again).
     *
     * @param list<string> $areaIds
     * @return list<string> areas that were not released before
     */
    public function release(int $year, int $week, array $areaIds, string $username): array {
        $before = $this->status($year, $week);
        $stmt = $this->db->prepare("
            INSERT INTO week_releases (year, week, area_id, status, released_at, released_by)
            VALUES (?, ?, ?, 'released', CURRENT_TIMESTAMP, ?)
            ON CONFLICT (year, week, area_id) DO UPDATE SET
                status = 'released', released_at = CURRENT_TIMESTAMP, released_by = excluded.released_by
        ");
        foreach ($areaIds as $areaId) {
            $stmt->execute([$year, $week, $areaId, $username]);
        }
        return array_values(array_diff($areaIds, array_keys($before)));
    }

    /**
     * Puts released areas into draft mode (they stay visible).
     *
     * @param list<string> $areaIds
     */
    public function markDraft(int $year, int $week, array $areaIds): void {
        if (!$areaIds) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($areaIds), '?'));
        $this->db->prepare("
            UPDATE week_releases SET status = 'draft'
            WHERE year = ? AND week = ? AND area_id IN ($placeholders)
        ")->execute(array_merge([$year, $week], $areaIds));
    }

    /**
     * Logs a change to a released week and puts the area (without an area:
     * all released areas of the week) into draft mode. Nothing happens for
     * weeks that are not released.
     */
    public function recordChange(
        int $year,
        int $week,
        ?string $areaId,
        string $type,
        string $username,
        ?string $employeeId = null,
        ?string $date = null,
        ?string $shiftId = null,
        ?array $old = null,
        ?array $new = null
    ): void {
        $released = $this->status($year, $week);
        $affected = $areaId === null ? array_keys($released) : array_intersect([$areaId], array_keys($released));
        if (!$affected) {
            return;
        }
        $this->db->prepare("
            INSERT INTO schedule_changes
            (year, week, area_id, change_type, employee_id, date, shift_id, old_value, new_value, changed_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $year, $week, $areaId, $type, $employeeId, $date, $shiftId,
            $old ? json_encode($old) : null,
            $new ? json_encode($new) : null,
            $username,
        ]);
        $this->markDraft($year, $week, array_values($affected));
    }

    /** User name for the change log ("system" without a user) */
    public function changedBy(): string {
        return (string)($this->user['username'] ?? 'system');
    }

    /**
     * New shift in a released week: puts its area into draft mode.
     */
    public function shiftAdded(string $shiftId): void {
        $stmt = $this->db->prepare("SELECT year, week, area_id, name FROM shifts WHERE id = ?");
        $stmt->execute([$shiftId]);
        if ($s = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $this->recordChange((int)$s['year'], (int)$s['week'], (string)$s['area_id'], 'shift_add', $this->changedBy(),
                null, null, $shiftId, null, ['shift_name' => $s['name']]);
        }
    }

    /**
     * Shifts are about to be changed or deleted ($type assignment_change or
     * assignment_remove): every assignment (team and lead) is recorded
     * separately so the employees are notified on the next release. Shifts
     * without assignments only put their area into draft mode. Call before
     * changing or deleting.
     *
     * @param list<int|string> $shiftIds
     * @param array<string, mixed>|null $new new values (on change)
     */
    public function recordShiftChanges(array $shiftIds, string $type, ?array $new = null): void {
        if (!$shiftIds) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($shiftIds), '?'));
        $stmt = $this->db->prepare("
            SELECT ws.id, ws.year, ws.week, ws.area_id, ws.name, ws.start_time, ws.end_time,
                   z.person, z.date
            FROM shifts ws
            LEFT JOIN (SELECT DISTINCT shift_id, employee_id AS person, date FROM assignments) z ON z.shift_id = ws.id
            WHERE ws.id IN ($placeholders)
        ");
        $stmt->execute(array_map('strval', $shiftIds));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $username = $this->changedBy();
        foreach ($rows as $row) {
            $old = ['shift_name' => $row['name'], 'start_time' => $row['start_time'], 'end_time' => $row['end_time']];
            $this->recordChange((int)$row['year'], (int)$row['week'], (string)$row['area_id'],
                $row['person'] === null ? ($type === 'assignment_remove' ? 'shift_remove' : 'shift_change') : $type,
                $username, $row['person'], $row['date'], (string)$row['id'], $old, $new);
        }
    }

    /**
     * Pending changes of the week in the areas (entries without an area concern all).
     *
     * @param list<string> $areaIds
     * @return list<array<string, mixed>>
     */
    public function pendingChanges(int $year, int $week, array $areaIds): array {
        if (!$areaIds) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($areaIds), '?'));
        $stmt = $this->db->prepare("
            SELECT ka.*, m.name AS employee_name, m.email AS employee_email,
                   COALESCE(ws.name, json_extract(ka.old_value, '$.shift_name'), json_extract(ka.new_value, '$.shift_name')) AS shift_name
            FROM schedule_changes ka
            LEFT JOIN employees m ON ka.employee_id = m.id
            LEFT JOIN shifts ws ON ka.shift_id = ws.id
            WHERE ka.year = ? AND ka.week = ? AND ka.status = 'pending'
              AND (ka.area_id IS NULL OR ka.area_id IN ($placeholders))
            ORDER BY ka.employee_id, ka.updated_at DESC
        ");
        $stmt->execute(array_merge([$year, $week], $areaIds));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Marks reported changes; employees whose mail failed stay pending.
     *
     * @param list<string> $areaIds
     * @param list<string> $notNotified
     */
    public function markChangesNotified(int $year, int $week, array $areaIds, array $notNotified): void {
        if (!$areaIds) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($areaIds), '?'));
        $sql = "UPDATE schedule_changes SET status = 'notified'
                WHERE year = ? AND week = ? AND status = 'pending'
                  AND (area_id IS NULL OR area_id IN ($placeholders))";
        $params = array_merge([$year, $week], $areaIds);
        if ($notNotified) {
            $sql .= " AND (employee_id IS NULL OR employee_id NOT IN (" . implode(',', array_fill(0, count($notNotified), '?')) . "))";
            $params = array_merge($params, $notNotified);
        }
        $this->db->prepare($sql)->execute($params);
    }
}
