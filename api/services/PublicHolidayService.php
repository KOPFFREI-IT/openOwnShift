<?php
/**
 * Which days are public holidays. The only place for this rule:
 *  - only active entries,
 *  - recurring holidays apply every year on the same month and day,
 *  - holidays without a state apply everywhere, regional ones only if their
 *    state is selected in the settings,
 *  - if several entries fall on one day, a full holiday wins over a half one
 *    (e.g. Christmas Eve),
 *  - a half holiday is half a working day: leave counts 0.5 days there
 *    (ValidationService::calculateWorkdays); for shifts the free part starts
 *    at the configured time (shifts.half_holiday_free_from, appliesToShift).
 */
class PublicHolidayService {
    private PDO $db;
    private bool $stateLoaded = false;
    private ?string $state = null;
    private ?string $halfDayFrom = null;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    /** Configured state (e.g. "BE") or null. */
    public function state(): ?string {
        if (!$this->stateLoaded) {
            $value = Settings::get($this->db, 'shifts', 'state');
            $this->state = $value !== '' ? $value : null;
            $this->stateLoaded = true;
        }
        return $this->state;
    }

    /**
     * Public holidays in the range, sorted by date. For recurring entries
     * "date" holds the date in the respective year.
     *
     * @return array<string, array<string, mixed>> date => holiday (row from public_holidays,
     *         half_day/recurring/active as bool)
     */
    public function inRange(string $from, string $to): array {
        $filter = "AND (state IS NULL OR state = ''";
        $params = [$from, $to, substr($from, 0, 4), substr($to, 0, 4)];
        if ($this->state()) {
            $filter .= " OR (',' || REPLACE(state, ' ', '') || ',') LIKE ?";
            $params[] = '%,' . $this->state() . ',%';
        }
        $filter .= ')';
        $stmt = $this->db->prepare("
            SELECT * FROM public_holidays
            WHERE active = 1
              AND ((date BETWEEN ? AND ?) OR (recurring = 1 AND ? <= ?))
              $filter
            ORDER BY half_day ASC, date ASC
        ");
        $stmt->execute($params);

        $result = [];
        $fromYear = (int)substr($from, 0, 4);
        $toYear = (int)substr($to, 0, 4);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['recurring'] = (bool)$row['recurring'];
            $row['half_day'] = (bool)$row['half_day'];
            $row['active'] = (bool)$row['active'];

            $dates = $row['recurring']
                ? array_map(fn(int $year) => $year . substr($row['date'], 4), range($fromYear, $toYear))
                : [$row['date']];
            foreach ($dates as $date) {
                // Full holidays come first (ORDER BY), a half one on the same day changes nothing
                if ($date >= $from && $date <= $to && !isset($result[$date]) && strtotime($date) !== false && date('Y-m-d', strtotime($date)) === $date) {
                    $result[$date] = ['date' => $date] + $row;
                }
            }
        }
        ksort($result);
        return $result;
    }

    /**
     * States whose regional holidays all fall on a fixed date and are entered
     * as recurring right after installation (Reformation Day, in
     * Saxony-Anhalt also Epiphany) or become so with the first import (Berlin:
     * Women's Day). One recurring entry covers every year there.
     * Mecklenburg-Western Pomerania is left out on purpose: Women's Day is not
     * preset there, so Reformation Day alone tells nothing.
     * All other states have movable regional holidays (Corpus Christi, Day of
     * Repentance, in Brandenburg Easter and Whit Sunday), which only exist
     * through the import of the respective year.
     */
    private const ONLY_FIXED_REGIONAL = ['BE', 'HB', 'HH', 'NI', 'SH', 'ST'];

    /**
     * Years (current and next) for which the selected state probably lacks
     * regional holidays: no regional entry with a date in that year (the
     * import creates them per year). For states with only fixed regional
     * holidays a recurring entry suffices. Empty without a state.
     *
     * @return list<int>
     */
    public function yearsWithoutRegionalHolidays(?int $fromYear = null): array {
        $state = $this->state();
        if (!$state) {
            return [];
        }
        $fromYear ??= (int)date('Y');
        $stmt = $this->db->prepare("
            SELECT 1 FROM public_holidays
            WHERE active = 1 AND (substr(date, 1, 4) = ? OR (recurring = 1 AND CAST(? AS INTEGER) = 1))
              AND (',' || REPLACE(state, ' ', '') || ',') LIKE ?
            LIMIT 1
        ");
        $recurringSuffices = in_array($state, self::ONLY_FIXED_REGIONAL, true) ? 1 : 0;
        $missing = [];
        foreach ([$fromYear, $fromYear + 1] as $year) {
            $stmt->execute([(string)$year, $recurringSuffices, '%,' . $state . ',%']);
            if ($stmt->fetchColumn() === false) {
                $missing[] = $year;
            }
            $stmt->closeCursor();
        }
        return $missing;
    }

    /**
     * Whether the holiday rules (skip when generating, "no work on public
     * holidays" when checking) apply to a shift starting at $startTime: always
     * on a full holiday, on a half holiday only for shifts starting in its free
     * half (from the setting shifts.half_holiday_free_from); earlier shifts are
     * ordinary work.
     *
     * @param array<string, mixed> $holiday row from inRange()/on()
     */
    public function appliesToShift(array $holiday, string $startTime): bool {
        if (empty($holiday['half_day'])) {
            return true;
        }
        $this->halfDayFrom ??= Settings::get($this->db, 'shifts', 'half_holiday_free_from');
        return substr($startTime, 0, 5) >= $this->halfDayFrom;
    }

    /** @return array<string, mixed>|null */
    public function on(string $date): ?array {
        return $this->inRange($date, $date)[$date] ?? null;
    }
}
