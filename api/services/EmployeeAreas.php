<?php
/**
 * Areas an employee is assigned to (table employee_areas). The order of the
 * list is the order in which the areas were assigned (column id).
 */
final class EmployeeAreas {
    /** @return list<string> area ids of one employee */
    public static function of(PDO $db, ?string $employeeId): array {
        if ($employeeId === null || $employeeId === '') {
            return [];
        }
        $stmt = $db->prepare("SELECT area_id FROM employee_areas WHERE employee_id = ? ORDER BY id");
        $stmt->execute([$employeeId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return array<string, list<string>> area ids per employee id (employees without areas are missing) */
    public static function all(PDO $db): array {
        $result = [];
        foreach ($db->query("SELECT employee_id, area_id FROM employee_areas ORDER BY id")->fetchAll(PDO::FETCH_NUM) as [$employeeId, $areaId]) {
            $result[(string)$employeeId][] = (string)$areaId;
        }
        return $result;
    }

    /** Replaces the areas of an employee (ids must exist; caller validates) */
    public static function set(PDO $db, string $employeeId, array $areaIds): void {
        $db->prepare("DELETE FROM employee_areas WHERE employee_id = ?")->execute([$employeeId]);
        $insert = $db->prepare("INSERT OR IGNORE INTO employee_areas (employee_id, area_id) VALUES (?, ?)");
        foreach ($areaIds as $areaId) {
            $insert->execute([$employeeId, (string)$areaId]);
        }
    }

    /**
     * SQL condition "the employee in column $employeeColumn belongs to one of
     * $count areas"; the caller binds the area ids
     */
    public static function inAreasSql(string $employeeColumn, int $count): string {
        return "EXISTS (SELECT 1 FROM employee_areas ea_filter WHERE ea_filter.employee_id = {$employeeColumn}"
            . " AND ea_filter.area_id IN (" . implode(',', array_fill(0, $count, '?')) . "))";
    }
}
