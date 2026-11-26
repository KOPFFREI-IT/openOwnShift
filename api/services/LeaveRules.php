<?php
/**
 * Leave rules per year ("past years stay fixed"):
 * the leave settings that shape entitlement, carry-over and its expiry, as
 * they applied in a year. Before such a setting changes, the rules so far are
 * stored for the closed years (table leave_rules); the current settings are
 * the rule of the current and later years. The rule of a year sets its
 * entitlement, its counted weekdays and how its remaining vacation carries
 * into the next year (mode, expiry). Accounts stay derived from the bookings,
 * so later bookings in a closed year still count, under that year's rule.
 */
final class LeaveRules {
    /** Leave settings that belong to the rule of a year */
    public const KEYS = ['carry_over_mode', 'carry_over_expiry_months', 'default_annual_days', 'part_time_pro_rata', 'counted_weekdays'];

    /**
     * Leave settings with the rule of $year: its stored entry, else that of
     * the next later stored year (the rules held unchanged before it), else
     * the current settings
     *
     * @return array<string, string>
     */
    public static function forYear(PDO $db, int $year): array {
        $settings = Settings::all($db, 'leave');
        $stmt = $db->prepare("SELECT " . implode(', ', self::KEYS) . " FROM leave_rules WHERE year >= ? ORDER BY year LIMIT 1");
        $stmt->execute([$year]);
        $rule = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rule ? array_merge($settings, array_map('strval', $rule)) : $settings;
    }

    /**
     * Stores the current rule for every closed year (before $currentYear)
     * that has no entry yet, from the first year with data on (at least the
     * previous year). Call before saving changed settings. Years before the
     * first stored one follow it (see forYear), so nothing is lost for data
     * entered later.
     *
     * @return list<int> years stored
     */
    public static function keepClosedYears(PDO $db, int $currentYear): array {
        $first = (int)$db->query("
            SELECT MIN(first_year) FROM (
                SELECT MIN(year) AS first_year FROM leave_allowances
                UNION ALL SELECT MIN(CAST(substr(start_date, 1, 4) AS INTEGER)) FROM absences
                UNION ALL SELECT MIN(CAST(substr(date, 1, 4) AS INTEGER)) FROM assignments
            )
        ")->fetchColumn();
        $last = (int)$db->query("SELECT MAX(year) FROM leave_rules")->fetchColumn();
        $from = max($last + 1, min($first > 0 ? $first : $currentYear - 1, $currentYear - 1));

        $settings = Settings::all($db, 'leave');
        $values = array_map(fn(string $key) => $settings[$key], self::KEYS);
        $stmt = $db->prepare("INSERT INTO leave_rules (year, " . implode(', ', self::KEYS) . ") VALUES (?" . str_repeat(', ?', count(self::KEYS)) . ")");
        $years = [];
        for ($year = $from; $year < $currentYear; $year++) {
            $stmt->execute([$year, ...$values]);
            $years[] = $year;
        }
        return $years;
    }
}
