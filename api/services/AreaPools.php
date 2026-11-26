<?php
/**
 * Weekend and night pools of the areas: only employees assigned to the area
 * can be pool members.
 */
final class AreaPools {
    public const KINDS = ['weekend', 'night'];

    /**
     * Removes pool members no longer assigned to the area, only for
     * $employeeId or for everyone
     */
    public static function prune(PDO $db, ?string $employeeId = null): void {
        $db->prepare("
            DELETE FROM area_pools
            WHERE (? IS NULL OR employee_id = ?)
            AND NOT EXISTS (
                SELECT 1 FROM employee_areas ea
                WHERE ea.employee_id = area_pools.employee_id AND ea.area_id = area_pools.area_id
            )
        ")->execute([$employeeId, $employeeId]);
    }
}
