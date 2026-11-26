<?php
/**
 * Which messages a user sees, as an SQL condition over the alias n
 * (messages). Used by the communication API and the exports.
 *
 * Scheduling roles without area restriction (admin, planner) see everything.
 * Area managers see messages without an area plus those of their own and
 * managed areas, including internal notes and scheduled announcements. Everyone
 * else sees messages without an area and those of their areas, and of these only
 * active portal messages, and announcements only once they have started.
 */
final class MessageVisibility {
    /** Announcement has started (one placeholder: now); other kinds always */
    public const STARTED = "(n.kind != 'announcement' OR n.valid_from IS NULL OR REPLACE(n.valid_from, 'T', ' ') <= ?)";

    /**
     * @param bool $scheduling role schedules (admin, planner, area manager)
     * @param list<string>|null $managedAreas areas of the area manager, otherwise null
     * @return array{0: string, 1: list<string>} condition and placeholder values
     */
    public static function condition(PDO $db, array $user, bool $scheduling, ?array $managedAreas): array {
        [$condition, $values] = $scheduling && $managedAreas === null
            ? ['1 = 1', []]
            : self::areas($db, $user['employee_id'] ?? null, $managedAreas ?? []);
        if ($scheduling) {
            return [$condition, $values];
        }
        return [
            "$condition AND n.active = 1 AND n.show_in_portal = 1 AND " . self::STARTED,
            array_merge($values, [date('Y-m-d H:i:s')]),
        ];
    }

    /**
     * Messages without an area and those of the own and managed areas
     *
     * @param list<string> $managedAreas
     * @return array{0: string, 1: list<string>}
     */
    private static function areas(PDO $db, ?string $employeeId, array $managedAreas): array {
        $areas = $managedAreas;
        if ($employeeId) {
            $areas = array_merge($areas, EmployeeAreas::of($db, $employeeId));
        }
        $areas = array_values(array_unique($areas));
        if (!$areas) {
            return ['n.area_id IS NULL', []];
        }
        $placeholders = implode(',', array_fill(0, count($areas), '?'));
        return ["(n.area_id IS NULL OR n.area_id IN ($placeholders))", $areas];
    }
}
