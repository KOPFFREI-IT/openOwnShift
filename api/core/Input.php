<?php
/**
 * Typed access to request values (JSON body or query string).
 *
 * A missing field (or null) yields the default. A present field of the wrong
 * type ends the action with 400 invalid_input naming the field, so a list
 * where a text is expected never reaches PHP code as an array (formerly a 500).
 */
final class Input {
    /** @param array<string, mixed> $values */
    public function __construct(private readonly array $values) {}

    /** Present with a value other than null */
    public function has(string $name): bool {
        return isset($this->values[$name]);
    }

    /** Present at all, also as an explicit null (e.g. "reset this field") */
    public function given(string $name): bool {
        return array_key_exists($name, $this->values);
    }

    /** Raw value for cases the typed getters do not cover */
    public function raw(string $name): mixed {
        return $this->values[$name] ?? null;
    }

    /** Text; numbers and booleans are accepted as text, lists and objects are not */
    public function string(string $name, string $default = ''): string {
        return $this->stringOrNull($name) ?? $default;
    }

    public function stringOrNull(string $name): ?string {
        $value = $this->values[$name] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_scalar($value)) {
            self::invalid($name);
        }
        return is_bool($value) ? ($value ? '1' : '0') : (string)$value;
    }

    /** Whole number (also as text like "12"); outside $min/$max ends with 400 */
    public function int(string $name, ?int $default = null, ?int $min = null, ?int $max = null): ?int {
        $value = $this->values[$name] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        $int = is_int($value) ? $value : (is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false);
        if ($int === false || ($min !== null && $int < $min) || ($max !== null && $int > $max)) {
            self::invalid($name);
        }
        return $int;
    }

    /** Number with decimals (also as text like "7.5") */
    public function float(string $name, ?float $default = null, ?float $min = null, ?float $max = null): ?float {
        $value = $this->values[$name] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        $float = is_int($value) || is_float($value) ? (float)$value
            : (is_string($value) ? filter_var($value, FILTER_VALIDATE_FLOAT) : false);
        if ($float === false || ($min !== null && $float < $min) || ($max !== null && $float > $max)) {
            self::invalid($name);
        }
        return $float;
    }

    /** Switch: true/false, 1/0, "1"/"0", "true"/"false" */
    public function bool(string $name, bool $default = false): bool {
        $value = $this->values[$name] ?? null;
        if ($value === null) {
            return $default;
        }
        return match (true) {
            in_array($value, [true, 1, '1', 'true'], true) => true,
            in_array($value, [false, 0, '0', 'false', ''], true) => false,
            default => self::invalid($name),
        };
    }

    /** Date "Y-m-d" */
    public function date(string $name, ?string $default = null): ?string {
        $value = $this->stringOrNull($name);
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_date($value)) {
            self::invalid($name);
        }
        return $value;
    }

    /**
     * List (JSON array without keys); a missing field is an empty list.
     *
     * @return list<mixed>
     */
    public function list(string $name): array {
        $value = $this->values[$name] ?? null;
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            self::invalid($name);
        }
        return $value;
    }

    /** @return list<string> */
    public function stringList(string $name): array {
        $list = $this->list($name);
        foreach ($list as $item) {
            if (!is_scalar($item)) {
                self::invalid($name);
            }
        }
        return array_map('strval', $list);
    }

    /** @return list<int> */
    public function intList(string $name): array {
        $list = $this->list($name);
        $ints = [];
        foreach ($list as $item) {
            $int = is_int($item) ? $item : (is_string($item) ? filter_var($item, FILTER_VALIDATE_INT) : false);
            if ($int === false) {
                self::invalid($name);
            }
            $ints[] = $int;
        }
        return $ints;
    }

    /**
     * Object (JSON object); a missing field is an empty array.
     *
     * @return array<string, mixed>
     */
    public function object(string $name): array {
        $value = $this->values[$name] ?? null;
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            self::invalid($name);
        }
        return $value;
    }

    /**
     * ISO year and calendar week, e.g. from a route or the query string.
     * Missing values mean the current week; a week the year does not have
     * (53 only in long years) or a year outside 2000-2100 ends with 400.
     *
     * @return array{0: int, 1: int}
     */
    public static function week(mixed $year, mixed $week): array {
        $today = new DateTimeImmutable();
        $year = ($year === null || $year === '') ? (int)$today->format('o') : self::wholeNumber($year, 'year');
        $week = ($week === null || $week === '') ? (int)$today->format('W') : self::wholeNumber($week, 'week');
        if ($year < 2000 || $year > 2100) {
            throw new ApiError(ApiResponse::error(t('common.year_out_of_range'), 400, null, ['field' => 'year']));
        }
        if ($week < 1 || $week > iso_weeks_in_year($year)) {
            throw new ApiError(ApiResponse::error(
                t('common.week_not_in_year', ['week' => $week, 'year' => $year]), 400, null, ['field' => 'week']
            ));
        }
        return [$year, $week];
    }

    /**
     * Month and year, e.g. from ?month=&year=; missing values mean the current
     * month, invalid ones end with 400.
     *
     * @return array{0: int, 1: int}
     */
    public static function month(mixed $month, mixed $year): array {
        $month ??= date('n');
        $year ??= date('Y');
        $month = is_scalar($month) ? filter_var($month, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) : false;
        $year = is_scalar($year) ? filter_var($year, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) : false;
        if ($month === false || $year === false) {
            throw new ApiError(ApiResponse::error(t('common.month_invalid'), 400));
        }
        return [$month, $year];
    }

    private static function wholeNumber(mixed $value, string $name): int {
        $int = is_int($value) ? $value : (is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false);
        if ($int === false) {
            self::invalid($name);
        }
        return $int;
    }

    /** @return never */
    private static function invalid(string $name) {
        throw new ApiError(ApiResponse::error(t('common.value_invalid', ['field' => $name]), 400, null, ['field' => $name]));
    }
}
