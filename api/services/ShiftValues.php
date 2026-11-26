<?php
/**
 * Checks the values of a shift or shift template (times, breaks, required
 * staff, weekdays). They appear in the interface, the display and exports;
 * unchecked they would be a way for XSS.
 */
final class ShiftValues {
    /**
     * Missing fields are skipped. $prefix e.g. 'override_' for the overrides
     * when generating from a template.
     *
     * @throws InvalidArgumentException with a message from the language file
     */
    public static function check(array $values, string $prefix = ''): void {
        foreach (['start_time', 'end_time'] as $field) {
            $value = $values[$prefix . $field] ?? null;
            if ($value !== null && $value !== '' && !is_time($value)) {
                throw new InvalidArgumentException(t('common.times_invalid'));
            }
        }
        $required = $values[$prefix . 'required_staff'] ?? null;
        if ($required !== null && $required !== '' && filter_var($required, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw new InvalidArgumentException(t('common.required_staff_invalid'));
        }
        foreach ((array)($values[$prefix . 'breaks'] ?? []) as $break) {
            $from = is_array($break) ? ($break['start_time'] ?? null) : false;
            $to = is_array($break) ? ($break['end_time'] ?? null) : false;
            // Empty rows from the form are skipped when saving
            if (empty($from) && empty($to) && $from !== false) {
                continue;
            }
            if (!is_time($from) || !is_time($to)) {
                throw new InvalidArgumentException(t('common.breaks_invalid'));
            }
        }
        $days = $values[$prefix . 'weekdays'] ?? null;
        if ($days !== null && $days !== '' && !preg_match('/^[1-7](,[1-7])*$/', is_array($days) ? implode(',', $days) : (string)$days)) {
            throw new InvalidArgumentException(t('common.weekdays_invalid'));
        }
    }
}
