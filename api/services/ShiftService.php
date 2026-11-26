<?php
/**
 * Copies and deletes week shifts with everything attached to a shift (breaks,
 * team and lead assignments). The tables are not linked by foreign keys, so
 * every deletion of shifts must go through here; otherwise assignments are
 * left behind and keep showing up in reports.
 */
class ShiftService {
    private PDO $db;
    /** User of the request, for the change log of released weeks */
    private ?array $user;

    public function __construct(PDO $db, ?array $user) {
        $this->db = $db;
        $this->user = $user;
    }

    /**
     * Deletes the shifts matching $where with their breaks and assignments.
     *
     * @return int number of deleted shifts
     */
    public function delete(string $where, array $params): int {
        $stmt = $this->db->prepare("SELECT id FROM shifts WHERE $where");
        $stmt->execute($params);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (empty($ids)) {
            return 0;
        }

        // Released weeks: affected employees are notified on the next release
        (new WeekReleaseService($this->db, $this->user))->recordShiftChanges($ids, 'assignment_remove');

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        foreach (['assignments', 'shift_breaks'] as $table) {
            $this->db->prepare("DELETE FROM $table WHERE shift_id IN ($placeholders)")->execute($ids);
        }
        $delete = $this->db->prepare("DELETE FROM shifts WHERE id IN ($placeholders)");
        $delete->execute($ids);
        return $delete->rowCount();
    }

    /**
     * Creates a copy of $shift as a week shift (without breaks and assignments).
     * Group ids are mapped to new ids via $groups: variants of a group stay
     * together in the copy but are not linked to the source.
     *
     * @param array<string> $groups old group_id => new group_id
     * @return string id of the new shift
     */
    public function copy(array $shift, int $year, int $week, int $weekday, array &$groups): string {
        $groupId = null;
        if (!empty($shift['group_id'])) {
            $groups[$shift['group_id']] ??= self::newGroupId();
            $groupId = $groups[$shift['group_id']];
        }

        $this->db->prepare("
            INSERT INTO shifts (
                year, week, weekday, area_id, name,
                start_time, end_time, hours, required_staff, needs_lead, color, group_id, group_name, qualification_id
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $year,
            $week,
            $weekday,
            $shift['area_id'],
            $shift['name'],
            $shift['start_time'],
            $shift['end_time'],
            // Recalculated for the new day: a night shift may fall on a change of daylight saving time
            shift_hours($shift['start_time'], $shift['end_time'], date_of_week($year, $week, $weekday)),
            $shift['required_staff'],
            $shift['needs_lead'] ?? 0,
            $shift['color'] ?? null,
            $groupId,
            $shift['group_name'] ?? null,
            $shift['qualification_id'] ?? null,
        ]);
        $id = (string)$this->db->lastInsertId();
        (new WeekReleaseService($this->db, $this->user))->shiftAdded($id);
        return $id;
    }

    /**
     * Adds breaks to a week shift. Incomplete entries are skipped.
     *
     * @param array<array{start_time?: string, end_time?: string}> $breaks
     */
    public function addBreaks(string $shiftId, array $breaks): void {
        $insert = $this->db->prepare("INSERT INTO shift_breaks (shift_id, start_time, end_time) VALUES (?, ?, ?)");
        foreach ($breaks as $break) {
            if (!empty($break['start_time']) && !empty($break['end_time'])) {
                $insert->execute([$shiftId, $break['start_time'], $break['end_time']]);
            }
        }
    }

    /** @return list<array{start_time: string, end_time: string}> */
    public function breaks(string $shiftId): array {
        $stmt = $this->db->prepare("SELECT start_time, end_time FROM shift_breaks WHERE shift_id = ? ORDER BY start_time");
        $stmt->execute([$shiftId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function newGroupId(): string {
        return 'grp_' . time() . '_' . bin2hex(random_bytes(4));
    }
}
