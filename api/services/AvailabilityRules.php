<?php
/**
 * Evaluates availability rules (availability_rules) for a shift on a day.
 * Same rules as the frontend (public/js/services/verfuegbarkeitsregeln.js):
 * - kind 'weekday': unavailable on the rule days, or available only on them;
 *   the day the shift starts on decides
 * - kind 'time_window': on the rule days not within the window, or on the
 *   rule days available only within it
 *
 * Times lie on an axis starting at midnight of the shift day: a shift past
 * midnight reaches into the next day, and so does a window past midnight
 * (Monday 22:00 - 02:00 ends Tuesday 02:00). Something that ends at its start
 * time lasts 24 hours.
 */
class AvailabilityRules {
    private const DAY = 1440;

    /** "HH:MM" as minutes since midnight, empty = null */
    private static function minutes($time): ?int {
        if (!is_string($time) || !preg_match('/^(\d{1,2}):(\d{2})/', $time, $parts)) {
            return null;
        }
        return (int)$parts[1] * 60 + (int)$parts[2];
    }

    /** [start, end) in minutes since midnight; the end may fall on the next day */
    private static function interval($from, $to): ?array {
        $start = self::minutes($from);
        $end = self::minutes($to);
        if ($start === null || $end === null) {
            return null;
        }
        return [$start, $end <= $start ? $end + self::DAY : $end];
    }

    /** ISO weekday (1-7) $offset days after $day */
    private static function weekday(int $day, int $offset): int {
        return ($day - 1 + $offset + 7) % 7 + 1;
    }

    /**
     * The rule's time windows on the previous day, the shift day and the next
     * day, as far as these are rule days, on the shift day's axis (merged, sorted)
     *
     * @param list<int> $days
     * @return list<array{0: int, 1: int}>
     */
    private static function windows(array $rule, array $days, int $day): array {
        $window = self::interval($rule['start_time'] ?? null, $rule['end_time'] ?? null);
        if ($window === null) {
            return [];
        }
        $result = [];
        foreach ([-1, 0, 1] as $offset) {
            if (in_array(self::weekday($day, $offset), $days, true)) {
                $shifted = [$window[0] + $offset * self::DAY, $window[1] + $offset * self::DAY];
                $last = count($result) - 1;
                if ($last >= 0 && $shifted[0] <= $result[$last][1]) {
                    $result[$last][1] = max($result[$last][1], $shifted[1]);
                } else {
                    $result[] = $shifted;
                }
            }
        }
        return $result;
    }

    /** Does the shift overlap one of the windows? */
    private static function overlapsWindow(array $shift, array $windows): bool {
        foreach ($windows as [$start, $end]) {
            if ($shift[0] < $end && $shift[1] > $start) {
                return true;
            }
        }
        return false;
    }

    /** Does the part of the shift that falls on rule days lie entirely within the windows? */
    private static function withinWindows(array $shift, array $windows, array $days, int $day): bool {
        foreach ([0, 1] as $offset) {
            if (!in_array(self::weekday($day, $offset), $days, true)) {
                continue;
            }
            $start = max($shift[0], $offset * self::DAY);
            $end = min($shift[1], ($offset + 1) * self::DAY);
            if ($start >= $end) {
                continue;
            }
            $covered = false;
            foreach ($windows as [$from, $to]) {
                $covered = $covered || ($start >= $from && $end <= $to);
            }
            if (!$covered) {
                return false;
            }
        }
        return true;
    }

    /**
     * Active rules a shift on the given day violates
     *
     * @param list<array<string, mixed>> $rules rows from availability_rules
     * @return array{hard: list<string>, soft: list<string>}
     */
    public static function violations(array $rules, string $date, ?string $from, ?string $to): array {
        $result = ['hard' => [], 'soft' => []];
        $day = (int)date('N', strtotime($date));
        $shift = self::interval($from, $to);
        foreach ($rules as $rule) {
            if ((int)$rule['active'] !== 1
                || (!empty($rule['valid_from']) && $date < $rule['valid_from'])
                || (!empty($rule['valid_until']) && $date > $rule['valid_until'])) {
                continue;
            }
            $days = array_map('intval', array_filter(array_map('trim', explode(',', (string)$rule['weekdays'])), fn(string $t) => $t !== ''));
            $only = (int)$rule['only_available'] === 1;
            $violated = match ($rule['kind']) {
                'weekday' => in_array($day, $days, true) ? !$only : $only,
                'time_window' => $shift !== null && ($only
                    ? !self::withinWindows($shift, self::windows($rule, $days, $day), $days, $day)
                    : self::overlapsWindow($shift, self::windows($rule, $days, $day))),
                default => false,
            };
            if ($violated) {
                $result[$rule['strictness'] === 'hard' ? 'hard' : 'soft'][] = self::summary($rule, $days);
            }
        }
        return $result;
    }

    /** Readable rule, e.g. "Verfügbarkeitsregel Samstag: 18:00 - 23:00 Uhr (Studium)" */
    private static function summary(array $rule, array $days): string {
        $values = ['days' => implode(', ', array_map(fn($t) => weekday_name((int)$t) ?: $t, $days))];
        $described = !empty($rule['description']);
        if ($described) {
            $values['description'] = $rule['description'];
        }
        if ($rule['kind'] === 'time_window') {
            $values += ['from' => $rule['start_time'], 'to' => $rule['end_time']];
            return $described ? t('availability.summary_time_described', $values) : t('availability.summary_time', $values);
        }
        return $described ? t('availability.summary_described', $values) : t('availability.summary', $values);
    }
}
