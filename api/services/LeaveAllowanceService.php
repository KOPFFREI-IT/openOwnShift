<?php
/**
 * LeaveAllowanceService - central logic for leave allowances
 *
 * Allowance logic in one place:
 * - annual entitlement (individual annual_leave_days > default, part time pro
 *   rata by fixed working days)
 * - creating missing allowances (entitlement from the leave rule of the year)
 * - usage (requested, planned, taken) from the absences as the only source;
 *   only days of absences deleted by the data cleanup are kept in
 *   leave_allowances.taken_archived
 * - carry-over from the previous year: derived from its remaining vacation
 *   (carry_over NULL), unless set by hand or frozen by the data cleanup
 *   (carry_over with a value; carry_over_frozen = 1); an overdrawn year
 *   carries a negative carry-over (leave taken in advance), which never expires
 * - availability including expiry of the carry-over
 *
 * Each year is computed under its own leave rule (LeaveRules): entitlement and
 * counted weekdays of the year, mode and expiry of what it carries into the
 * next year. Changed settings therefore leave closed years as they were.
 */
class LeaveAllowanceService {
    private $db;

    /**
     * Absences assumed for a what-if calculation (see laterYearsOverdrawn):
     * 'add' rows count as if stored, absences with an id in 'skip' as if
     * they did not exist.
     *
     * @var array{add: list<array<string, mixed>>, skip: list<int>}
     */
    private array $assumption = ['add' => [], 'skip' => []];

    /**
     * Remaining vacation per "employee|year" while laterYearsAvailable runs
     * (the data do not change meanwhile); null: not remembered
     *
     * @var array<string, float>|null
     */
    private ?array $remainingCache = null;

    public function __construct($db) {
        $this->db = $db;
    }

    /**
     * Leave settings with defaults.
     */
    public function getSettings(): array {
        return Settings::all($this->db, 'leave');
    }

    /** Leave settings with the rule of the year (see LeaveRules) */
    public function rulesFor(int $year): array {
        return LeaveRules::forYear($this->db, $year);
    }

    /**
     * Annual entitlement of an employee.
     *
     * - An individual employees.annual_leave_days wins (already final, NOT
     *   reduced pro rata again).
     * - Otherwise the default from the settings, for part time pro rata by
     *   working days (BUrlG): entitlement × own leave days per week ÷ counted
     *   days per week. The same measure as for the deduction, so only fixed
     *   working days count; weekly hours play no role.
     * - $settings: the leave rule of the year (default: the current settings).
     */
    public function calculateEntitlement(array $employee, ?array $settings = null): float {
        $settings = $settings ?? $this->getSettings();

        if (isset($employee['annual_leave_days']) && (float)$employee['annual_leave_days'] > 0) {
            return (float)$employee['annual_leave_days'];
        }

        $entitlement = (float)($settings['default_annual_days']);
        if (!empty($settings['part_time_pro_rata']) && !empty($employee['id'])) {
            require_once __DIR__ . '/ValidationService.php';
            $entitlement = round($entitlement * (new ValidationService($this->db))->leaveDayShare((string)$employee['id'], $settings['counted_weekdays']), 1);
        }

        return $entitlement;
    }

    /**
     * Annual entitlement of another type with an allowance (e.g. educational
     * leave): its annual allowance, for part time pro rata like vacation.
     */
    public function calculateTypeEntitlement(array $employee, string $typeId, ?array $settings = null): float {
        $settings = $settings ?? $this->getSettings();
        $stmt = $this->db->prepare("SELECT annual_allowance FROM absence_types WHERE id = ?");
        $stmt->execute([$typeId]);
        $entitlement = (float)($stmt->fetchColumn() ?: 0);
        if ($entitlement > 0 && !empty($settings['part_time_pro_rata']) && !empty($employee['id'])) {
            require_once __DIR__ . '/ValidationService.php';
            $entitlement = round($entitlement * (new ValidationService($this->db))->leaveDayShare((string)$employee['id'], $settings['counted_weekdays']), 1);
        }
        return $entitlement;
    }

    /**
     * Resets the leave entitlement of the year and of later years already
     * created after changed employee data (as on creation); allowances adjusted
     * by hand stay.
     *
     * With $previous (the annual entitlement under the old data) and $from
     * (date of the change within $year), the change only counts from that day
     * on: the current year keeps the old quota for the days before and gets the
     * new one for the rest, by calendar days. Later years get the new
     * quota in full.
     */
    public function updateEntitlement(string $employeeId, int $year, ?float $previous = null, ?string $from = null): void {
        $stmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$employee) {
            return;
        }
        $new = $this->calculateEntitlement($employee);
        if ($previous === null || $from === null || (int)substr($from, 0, 4) !== $year) {
            $this->ensureAllowance($employeeId, 'vacation', $year);
            $this->db->prepare("
                UPDATE leave_allowances SET entitlement = ?, updated_at = CURRENT_TIMESTAMP
                WHERE employee_id = ? AND absence_type_id = 'vacation' AND year >= ? AND entitlement_manual = 0
            ")->execute([$new, $employeeId, $year]);
            return;
        }

        // A missing row of the year held the old quota until the change
        $this->db->prepare("
            INSERT OR IGNORE INTO leave_allowances (employee_id, absence_type_id, year, entitlement)
            VALUES (?, 'vacation', ?, ?)
        ")->execute([$employeeId, $year, $previous]);
        $daysInYear = (int)(new DateTime("$year-12-31"))->format('z') + 1;
        $remainingDays = (int)(new DateTime($from))->diff(new DateTime("$year-12-31"))->days + 1;
        $this->db->prepare("
            UPDATE leave_allowances SET entitlement = ROUND(entitlement + ?, 1), updated_at = CURRENT_TIMESTAMP
            WHERE employee_id = ? AND absence_type_id = 'vacation' AND year = ? AND entitlement_manual = 0
        ")->execute([($new - $previous) * $remainingDays / $daysInYear, $employeeId, $year]);
        $this->db->prepare("
            UPDATE leave_allowances SET entitlement = ?, updated_at = CURRENT_TIMESTAMP
            WHERE employee_id = ? AND absence_type_id = 'vacation' AND year > ? AND entitlement_manual = 0
        ")->execute([$new, $employeeId, $year]);
    }

    /**
     * Creates a missing allowance for an employee/type/year (with the correct
     * entitlement). Existing allowances stay untouched.
     */
    public function ensureAllowance(string $employeeId, string $typeId, int $year, ?array $settings = null): void {
        $stmt = $this->db->prepare("
            SELECT id FROM leave_allowances
            WHERE employee_id = ? AND absence_type_id = ? AND year = ?
        ");
        $stmt->execute([$employeeId, $typeId, $year]);
        $existing = $stmt->fetch();
        $stmt->closeCursor();
        if ($existing) return;
        $settings = $settings ?? $this->rulesFor($year);

        $stmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$employee) return;

        $entitlement = $typeId === 'vacation'
            ? $this->calculateEntitlement($employee, $settings)
            : $this->calculateTypeEntitlement($employee, $typeId, $settings);

        $stmt = $this->db->prepare("
            INSERT INTO leave_allowances
            (employee_id, absence_type_id, year, entitlement)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([$employeeId, $typeId, $year, $entitlement]);
    }

    /**
     * Expiry date of the carry-over into $year under the rule of the year it
     * comes from ($settings, by default the rule of $year - 1): in mode
     * "expire" the last day of the configured month, otherwise none.
     */
    public function defaultCarryOverExpiry(int $year, ?array $settings = null): ?string {
        $settings = $settings ?? $this->rulesFor($year - 1);
        if ($settings['carry_over_mode'] !== 'expire') {
            return null;
        }
        $months = (int)$settings['carry_over_expiry_months']; // 1 to 12 (settings)
        return (new DateTime(sprintf('%d-%02d-01', $year, $months)))->format('Y-m-t');
    }

    /**
     * Sets the effective carry-over in allowance rows: carry_over (days),
     * carry_over_manual (1 when set by hand) and carry_over_expires_on (the
     * stored date, else the one from the settings). A carry-over set by hand
     * (stored value) wins; otherwise vacation carries the remaining vacation of
     * the previous year (F2), so later bookings or cancellations there count
     * right away. Mode and expiry follow the rule of the previous year: in
     * mode "manual" only values set by hand exist.
     *
     * @template T of array<string, mixed>
     * @param array<array-key, T> $allowances rows from leave_allowances (or rows built like them)
     * @return array<array-key, T>
     */
    public function withCarryOver(array $allowances): array {
        $rules = [];
        foreach ($allowances as &$k) {
            $stored = $k['carry_over'] ?? null;
            $byHand = $stored !== null;
            $year = (int)$k['year'];
            $settings = $rules[$year] ??= $this->rulesFor($year - 1);
            if ($byHand) {
                $carryOver = (float)$stored;
            } elseif ($k['absence_type_id'] === 'vacation' && $settings['carry_over_mode'] !== 'manual') {
                $carryOver = $this->remainingVacation((string)$k['employee_id'], $year - 1);
            } else {
                $carryOver = 0.0;
            }
            $k['carry_over'] = round($carryOver, 2);
            $k['carry_over_manual'] = $byHand ? 1 : 0;
            // Stored by the data cleanup, not by a person
            $k['carry_over_frozen'] = $byHand && !empty($k['carry_over_frozen']) ? 1 : 0;
            // An explicit "no expiry" wins over a date from the settings; a
            // negative carry-over (leave taken in advance) never expires
            $k['carry_over_expires_on'] = !empty($k['carry_over_no_expiry']) || $carryOver < 0 ? null : (($k['carry_over_expires_on'] ?? null)
                ?: ($carryOver > 0 ? $this->defaultCarryOverExpiry($year, $settings) : null));
        }
        unset($k);
        return $allowances;
    }

    /**
     * Remaining vacation of a year that carries over into the next:
     * entitlement + carry-over − taken, planned and requested − expired
     * carry-over. An overdrawn account gives a negative value: the next year
     * starts with the days taken in advance as a negative carry-over.
     * Open requests count as used; if one is rejected, the carry-over grows by
     * itself. Without an allowance row the entitlement from the employee data
     * of the year's rule counts, but only if the employee was there that year
     * (otherwise 0); the same holds for a row the data cleanup created for an
     * employee not there (requires_presence).
     */
    public function remainingVacation(string $employeeId, int $year): float {
        if ($this->remainingCache === null) {
            return $this->computeRemaining($employeeId, $year);
        }
        return $this->remainingCache["$employeeId|$year"] ??= $this->computeRemaining($employeeId, $year);
    }

    /** Remaining vacation of a year (see remainingVacation) */
    private function computeRemaining(string $employeeId, int $year): float {
        $stmt = $this->db->prepare("SELECT * FROM leave_allowances WHERE employee_id = ? AND absence_type_id = 'vacation' AND year = ?");
        $stmt->execute([$employeeId, $year]);
        $k = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $stmt->closeCursor();
        if (!$k) {
            $stmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
            $stmt->execute([$employeeId]);
            $employee = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$employee || $year < 2000 || !$this->wasPresent($employeeId, $year)) {
                return 0.0;
            }
            $k = [
                'employee_id' => $employeeId, 'absence_type_id' => 'vacation', 'year' => $year,
                'entitlement' => $this->calculateEntitlement($employee, $this->rulesFor($year)), 'carry_over' => null,
                'carry_over_expires_on' => null, 'taken_archived' => 0,
            ];
        } elseif (!empty($k['requires_presence']) && !$this->wasPresent($employeeId, $year)) {
            return 0.0;
        }
        $k = $this->withUsage($this->withCarryOver([$k]))[0];
        // Open requests before the expiry use the carry-over like approved ones.
        // What carries over is what is left at the end of the year: a carry-over
        // expiring within the year counts as expired even if its date still
        // lies ahead today (past years keep today as the cutoff).
        $cutoff = max(date('Y-m-d'), sprintf('%04d-01-01', $year + 1));
        $expired = (float)$this->calculateAvailability($k, $cutoff, 0.0, true)['expired_days'];
        return (float)$k['entitlement'] + (float)$k['carry_over']
            - (float)$k['taken'] - (float)$k['planned'] - (float)$k['requested'] - $expired;
    }

    /**
     * Whether the employee was there in this year: an effective absence or an
     * assignment in the year itself. The employee data know no start date;
     * rejected requests and earlier years prove nothing (someone may have left
     * and come back later).
     */
    private function wasPresent(string $employeeId, int $year): bool {
        $start = "$year-01-01";
        $end = "$year-12-31";
        $stmt = $this->db->prepare("
            SELECT EXISTS(SELECT 1 FROM absences WHERE employee_id = ? AND start_date <= ? AND end_date >= ?
                          AND " . AbsenceStatus::sqlEffective('status') . "
                          AND id NOT IN (" . implode(',', array_map('intval', $this->assumption['skip'] ?: [0])) . "))
                OR EXISTS(SELECT 1 FROM assignments WHERE employee_id = ? AND date BETWEEN ? AND ?)
        ");
        $stmt->execute([$employeeId, $end, $start, $employeeId, $start, $end]);
        $present = (bool)$stmt->fetchColumn();
        $stmt->closeCursor();
        return $present;
    }

    /**
     * Carry-over into $year as withCarryOver derives it for a row without a
     * stored value: the remaining vacation of the previous year, none if the
     * rule of that year is mode "manual".
     */
    private function derivedCarryOver(string $employeeId, int $year): float {
        if ($this->rulesFor($year - 1)['carry_over_mode'] === 'manual') {
            return 0.0;
        }
        return round($this->remainingVacation($employeeId, $year - 1), 2);
    }

    /**
     * Data cleanup, before the data of the years before $year (and older
     * absences) are deleted: stores the carry-over into $year, which so far
     * follows from the previous year, as a fixed value (carry_over_frozen = 1),
     * so every remaining account stays the same. Zero is stored as well:
     * without a value the account would later derive the carry-over from what
     * is left; a negative carry-over (overdrawn previous year) too. A missing
     * row is created for an employee who was there in $year or the year
     * before, or who carries something over (also a negative value); it is marked
     * requires_presence only if he was not there in $year (it then counts,
     * like a missing row, once he is), so that deleting the shifts or
     * absences that prove his presence changes nothing. Returns the number
     * of rows set.
     */
    public function freezeCarryOver(int $year): int {
        $stmt = $this->db->prepare("
            SELECT employee_id, carry_over FROM leave_allowances
            WHERE absence_type_id = 'vacation' AND year = ?
        ");
        $stmt->execute([$year]);
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $set = $this->db->prepare("
            UPDATE leave_allowances SET carry_over = ?, carry_over_frozen = 1, updated_at = CURRENT_TIMESTAMP
            WHERE employee_id = ? AND absence_type_id = 'vacation' AND year = ? AND carry_over IS NULL
        ");
        $insert = $this->db->prepare("
            INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement, requires_presence)
            VALUES (?, 'vacation', ?, ?, ?)
        ");
        $employeeStmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $rule = $this->rulesFor($year);
        $count = 0;
        foreach ($this->db->query("SELECT id FROM employees")->fetchAll(PDO::FETCH_COLUMN) as $employeeId) {
            $employeeId = (string)$employeeId;
            $existing = array_key_exists($employeeId, $rows);
            if (!$existing || $rows[$employeeId] === null) {
                $carryOver = $this->derivedCarryOver($employeeId, $year);
                $present = $this->wasPresent($employeeId, $year);
                if (!$existing) {
                    if (abs($carryOver) < 0.005 && !$present && !$this->wasPresent($employeeId, $year - 1)) {
                        continue;
                    }
                    $employeeStmt->execute([$employeeId]);
                    $employee = $employeeStmt->fetch(PDO::FETCH_ASSOC);
                    $employeeStmt->closeCursor();
                    $insert->execute([$employeeId, $year, $this->calculateEntitlement($employee, $rule), $present ? 0 : 1]);
                }
                $set->execute([$carryOver, $employeeId, $year]);
                $count++;
            }
        }
        return $count;
    }

    /**
     * Runs $change, which saves changed leave settings, and applies the new
     * rule to the entitlement of $fromYear (the current year) and later years:
     * rows not adjusted by hand whose entitlement follows the old rule get the
     * one of the new rule. Rows with another value (adjusted by hand, or pro
     * rata after changed employee data) stay.
     *
     * @template T
     * @param callable(): T $change
     * @return array{0: T, 1: int} result of $change, number of rows changed
     */
    public function applyNewRule(int $fromYear, callable $change): array {
        $stmt = $this->db->prepare("
            SELECT e.*, la.id AS allowance_id, la.absence_type_id, la.year, la.entitlement
            FROM leave_allowances la JOIN employees e ON e.id = la.employee_id
            WHERE la.year >= ? AND la.entitlement_manual = 0
        ");
        $stmt->execute([$fromYear]);
        $entitlement = fn(array $row) => $row['absence_type_id'] === 'vacation'
            ? $this->calculateEntitlement($row, $this->rulesFor((int)$row['year']))
            : $this->calculateTypeEntitlement($row, (string)$row['absence_type_id'], $this->rulesFor((int)$row['year']));
        $affected = array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC),
            fn(array $row) => abs((float)$row['entitlement'] - $entitlement($row)) < 0.05));

        $result = $change();

        $set = $this->db->prepare("UPDATE leave_allowances SET entitlement = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $count = 0;
        foreach ($affected as $row) {
            $new = $entitlement($row);
            if (abs($new - (float)$row['entitlement']) >= 0.05) {
                $set->execute([$new, $row['allowance_id']]);
                $count++;
            }
        }
        return [$result, $count];
    }

    /**
     * Creates all missing allowances (all types with has_allowance) for an
     * employee and a year.
     */
    public function initAllowancesForEmployee(string $employeeId, int $year): void {
        $settings = $this->rulesFor($year);
        $stmt = $this->db->query("SELECT id FROM absence_types WHERE has_allowance = 1");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $type) {
            $this->ensureAllowance($employeeId, $type['id'], $year, $settings);
        }
    }

    /**
     * Allowances of an employee for a year, per type with an allowance. A
     * missing row holds the entitlement from the settings (without creating it).
     * With usage and availability.
     *
     * @return array<string, array<string, mixed>> type id => allowance
     */
    public function allowancesOf(string $employeeId, int $year): array {
        $stmt = $this->db->prepare("
            SELECT mk.*, at.name AS type_name, at.color AS type_color
            FROM leave_allowances mk
            JOIN absence_types at ON mk.absence_type_id = at.id
            WHERE mk.employee_id = ? AND mk.year = ?
        ");
        $stmt->execute([$employeeId, $year]);
        $existing = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'absence_type_id');

        $stmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['id' => $employeeId];
        $settings = $this->rulesFor($year);

        $rows = [];
        foreach ($this->db->query("SELECT id, name, color FROM absence_types WHERE has_allowance = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $type) {
            $rows[$type['id']] = $existing[$type['id']] ?? [
                'id' => null,
                'employee_id' => $employeeId,
                'absence_type_id' => $type['id'],
                'type_name' => $type['name'],
                'type_color' => $type['color'],
                'year' => $year,
                'entitlement' => $type['id'] === 'vacation'
                    ? $this->calculateEntitlement($employee, $settings)
                    : $this->calculateTypeEntitlement($employee, $type['id'], $settings),
                'carry_over' => null,
                'carry_over_expires_on' => null,
                'taken_archived' => 0,
            ];
        }
        return array_map([$this, 'calculateAvailability'], $this->withUsage($this->withCarryOver($rows)));
    }

    /**
     * Usage per employee, allowance type and year from the absences:
     * requested = open requests, planned = approved and not over yet,
     * taken = approved and over. A cancellation request counts as approved.
     * Across the turn of the year each part counts for its own year.
     *
     * @param list<string>|null $employeeIds null = all
     * @return array<string, array{requested: float, planned: float, taken: float, request_count: int}> "employee|type|year" =>
     */
    public function usage(?array $employeeIds = null, ?int $year = null): array {
        $sql = "
            SELECT a.id, a.employee_id, a.type_id, a.status, a.days, a.start_date, a.end_date,
                   a.half_day_start, a.company_holiday_id, bf.deducts_leave, at.has_allowance
            FROM absences a
            JOIN absence_types at ON a.type_id = at.id
            LEFT JOIN company_holidays bf ON a.company_holiday_id = bf.id
            WHERE a.status IN ('requested', 'approved', 'cancel_requested')
        ";
        $params = [];
        if ($employeeIds !== null) {
            if (!$employeeIds) {
                return [];
            }
            $sql .= " AND a.employee_id IN (" . implode(',', array_fill(0, count($employeeIds), '?')) . ")";
            $params = array_values($employeeIds);
        }
        if ($year !== null) {
            $sql .= " AND a.start_date <= ? AND a.end_date >= ?";
            array_push($params, "$year-12-31", "$year-01-01");
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $this->withAssumption($stmt->fetchAll(PDO::FETCH_ASSOC), $employeeIds, $year, ['requested', 'approved', 'cancel_requested']);

        $today = date('Y-m-d');
        $result = [];
        foreach ($rows as $absence) {
            $type = !empty($absence['company_holiday_id'])
                ? ($absence['deducts_leave'] ? 'vacation' : null)
                : ($absence['has_allowance'] ? $absence['type_id'] : null);
            if ($type === null) {
                continue;
            }
            $column = $absence['status'] === AbsenceStatus::REQUESTED ? 'requested' : ($absence['end_date'] < $today ? 'taken' : 'planned');
            foreach ($this->daysPerYear($absence) as $absenceYear => $days) {
                if ($year !== null && $absenceYear !== $year) {
                    continue;
                }
                $key = "{$absence['employee_id']}|{$type}|{$absenceYear}";
                $result[$key] ??= ['requested' => 0.0, 'planned' => 0.0, 'taken' => 0.0, 'request_count' => 0];
                $result[$key][$column] += $days;
                if ($column === 'requested') {
                    $result[$key]['request_count']++;
                }
            }
        }
        return $result;
    }

    /**
     * Sets requested, planned and taken (including the archive) in allowance rows
     *
     * @template T of array<string, mixed>
     * @param array<array-key, T> $allowances rows from leave_allowances
     * @return array<array-key, T>
     */
    public function withUsage(array $allowances): array {
        if (!$allowances) {
            return $allowances;
        }
        $employeeIds = array_values(array_unique(array_map(fn($k) => (string)$k['employee_id'], $allowances)));
        $years = array_unique(array_map(fn($k) => (int)$k['year'], $allowances));
        $usage = $this->usage($employeeIds, count($years) === 1 ? reset($years) : null);
        foreach ($allowances as &$k) {
            $v = $usage["{$k['employee_id']}|{$k['absence_type_id']}|{$k['year']}"]
                ?? ['requested' => 0.0, 'planned' => 0.0, 'taken' => 0.0, 'request_count' => 0];
            $k['requested'] = round($v['requested'], 2);
            $k['planned'] = round($v['planned'], 2);
            $k['taken'] = round($v['taken'] + (float)($k['taken_archived'] ?? 0), 2);
            $k['open_requests'] = $v['request_count'];
        }
        return $allowances;
    }

    /**
     * Before old absences are deleted (data cleanup): moves their taken days
     * into the archive of the allowances so the account stays the same. A
     * missing allowance row of the year is created, otherwise the days would be
     * lost.
     * The archived days prove that the employee was there (requires_presence = 0).
     * Days after the expiry date of the year's carry-over are archived as late
     * as well (taken_archived_late): they did not use the carry-over, so the
     * expired part stays the same without the dated absences. Rows of years
     * before $fromYear are deleted right after, they only get the days.
     *
     * @param list<array<string, mixed>> $absences
     */
    public function archive(array $absences, int $fromYear = 0): void {
        $today = date('Y-m-d');
        $increase = $this->db->prepare("
            UPDATE leave_allowances SET taken_archived = taken_archived + ?, taken_archived_late = taken_archived_late + ?,
                requires_presence = 0
            WHERE employee_id = ? AND absence_type_id = ? AND year = ?
        ");
        $accounts = [];
        foreach ($absences as $absence) {
            if (!in_array($absence['status'], AbsenceStatus::EFFECTIVE, true) || $absence['end_date'] >= $today) {
                continue;
            }
            $type = $this->allowanceTypeOf($absence);
            if ($type === null) {
                continue;
            }
            foreach ($this->daysPerYear($absence) as $year => $days) {
                $employeeId = (string)$absence['employee_id'];
                $this->ensureAllowance($employeeId, $type, $year);
                $account = $year < $fromYear ? [] : ($accounts["$employeeId|$type|$year"] ??= $this->allowancesOf($employeeId, $year)[$type] ?? []);
                $cutoff = (float)($account['carry_over'] ?? 0) > 0 ? ($account['carry_over_expires_on'] ?? null) : null;
                $late = $cutoff === null ? 0.0 : $days - $this->daysUntil($absence, $year, $cutoff);
                $increase->execute([$days, $late, $employeeId, $type, $year]);
            }
        }
    }

    /**
     * Adds computed fields to an allowance row:
     * total, carry_over_expired, expired_days, available, available_after_requests.
     *
     * Expiry semantics: the carry-over is used first, but only by days up to and
     * including the expiry date. Once that date has passed, whatever was not
     * used of the carry-over by then expires (taken days are not deducted
     * twice).
     *
     * @param float $requestDaysBeforeExpiry days of a request not booked yet
     *                                       before the expiry date (they still use
     *                                       the carry-over)
     * @param bool $countOpen                open requests before the expiry date use
     *                                       the carry-over like approved ones (for
     *                                       checking another request, which already
     *                                       deducts them as requested)
     */
    public function calculateAvailability(array $k, ?string $cutoff = null, float $requestDaysBeforeExpiry = 0.0, bool $countOpen = false): array {
        $cutoff = $cutoff ?? date('Y-m-d');

        $entitlement = (float)($k['entitlement'] ?? 0);
        $carryOver = (float)($k['carry_over'] ?? 0);
        $taken = (float)($k['taken'] ?? 0);
        $planned = (float)($k['planned'] ?? 0);
        $requested = (float)($k['requested'] ?? 0);

        $total = $entitlement + $carryOver;
        $used = $taken + $planned;

        $expired = false;
        $expiredDays = 0.0;
        $expiresOn = $k['carry_over_expires_on'] ?? null;
        if ($carryOver > 0 && $expiresOn && $expiresOn < $cutoff) {
            $expired = true;

            // Usage up to the expiry date from the dated absences; without keys
            // (a mere calculation row) the whole usage
            $usedBeforeExpiry = $used + $requestDaysBeforeExpiry;
            if (isset($k['employee_id'], $k['absence_type_id'], $k['year'])) {
                $untilExpiry = $this->usageUntil(
                    (string)$k['employee_id'],
                    (string)$k['absence_type_id'],
                    (int)$k['year'],
                    (string)$expiresOn,
                    $countOpen
                );
                // Days of absences deleted by the data cleanup (archive) up to the expiry date
                $archivedDays = (float)($k['taken_archived'] ?? 0) - (float)($k['taken_archived_late'] ?? 0);
                $usedBeforeExpiry = min($used + ($countOpen ? $requested : 0.0), $untilExpiry + $archivedDays) + $requestDaysBeforeExpiry;
            }

            $expiredDays = max(0.0, $carryOver - $usedBeforeExpiry);
        }

        $k['total'] = $total;
        $k['carry_over_expired'] = $expired;
        $k['expired_days'] = $expiredDays;
        $k['available'] = $total - $used - $expiredDays;
        $k['available_after_requests'] = $k['available'] - $requested;

        return $k;
    }

    /**
     * Days still available in allowance $k for a new request ($k with usage
     * and availability, e.g. from allowancesOf). The carry-over only covers days
     * up to its expiry date: if the request reaches beyond, only what is used of
     * the carry-over by then counts (including the request itself), the rest
     * counts as expired.
     *
     * @param array{employee_id: string, start_date: string, end_date: string, half_day_start?: mixed} $request
     */
    public function availableForRequest(array $k, array $request): float {
        $expiresOn = $k['carry_over_expires_on'] ?? null;
        $to = min($request['end_date'], "{$k['year']}-12-31");
        if ((float)($k['carry_over'] ?? 0) <= 0 || !$expiresOn || $to <= $expiresOn) {
            return (float)$k['available_after_requests'];
        }
        require_once __DIR__ . '/ValidationService.php';
        $from = max($request['start_date'], "{$k['year']}-01-01");
        $daysBeforeExpiry = $from <= $expiresOn
            ? (float)(new ValidationService($this->db))->calculateWorkdays(
                $from, $expiresOn, $from === $request['start_date'] && !empty($request['half_day_start']), false,
                $request['employee_id']
            )
            : 0.0;
        return (float)$this->calculateAvailability($k, $to, $daysBeforeExpiry, true)['available_after_requests'];
    }

    /**
     * Allowance usage of an employee/type in the year up to and including the
     * cutoff date: days of effective absences (approved/cancel_requested, with
     * $withOpen also open requests); one reaching beyond the cutoff only counts
     * its days until then. Company holidays with deducts_leave only count for
     * the type 'vacation'.
     */
    private function usageUntil(string $employeeId, string $typeId, int $year, string $cutoff, bool $withOpen = false): float {
        $untilExpiry = 0.0;
        foreach ($this->effectiveAbsencesInYear($employeeId, $typeId, $year, $withOpen) as $absence) {
            $untilExpiry += $this->daysUntil($absence, $year, $cutoff);
        }
        return $untilExpiry;
    }

    /**
     * Days of an absence in $year up to and including $cutoff (if it
     * reaches beyond, only its days until then)
     *
     * @param array<string, mixed> $absence
     */
    private function daysUntil(array $absence, int $year, string $cutoff): float {
        $days = $this->daysPerYear($absence)[$year] ?? 0.0;
        $from = max((string)$absence['start_date'], "$year-01-01");
        if ($from > $cutoff) {
            return 0.0;
        }
        if (min((string)$absence['end_date'], "$year-12-31") <= $cutoff) {
            return $days;
        }
        require_once __DIR__ . '/ValidationService.php';
        return min($days, (float)(new ValidationService($this->db))->calculateWorkdays(
            $from, $cutoff, $from === $absence['start_date'] && !empty($absence['half_day_start']), false, (string)$absence['employee_id']
        ));
    }

    /**
     * Approved absences of an employee (with $withOpen also open requests) that
     * charge allowance $typeId and reach into the year (also across the turn of
     * the year). Company holidays with deducts_leave only count for the type
     * 'vacation'.
     *
     * @return list<array<string, mixed>>
     */
    public function effectiveAbsencesInYear(string $employeeId, string $typeId, int $year, bool $withOpen = false): array {
        $status = $withOpen ? "'approved', 'cancel_requested', 'requested'" : "'approved', 'cancel_requested'";
        $stmt = $this->db->prepare("
            SELECT a.*
            FROM absences a
            LEFT JOIN company_holidays bf ON a.company_holiday_id = bf.id
            WHERE a.employee_id = ?
            AND a.status IN ($status)
            AND a.start_date <= ? AND a.end_date >= ?
            AND (
                (a.company_holiday_id IS NOT NULL AND bf.deducts_leave = 1 AND ? = 'vacation')
                OR (a.company_holiday_id IS NULL AND a.type_id = ?)
            )
        ");
        $stmt->execute([$employeeId, "$year-12-31", "$year-01-01", $typeId, $typeId]);
        $status = $withOpen ? ['approved', 'cancel_requested', 'requested'] : ['approved', 'cancel_requested'];
        return $this->withAssumption($stmt->fetchAll(PDO::FETCH_ASSOC), [$employeeId], $year, $status,
            fn($absence) => $this->allowanceTypeOf($absence) === $typeId);
    }

    /**
     * Absence rows with the assumptions of a what-if calculation: assumed
     * absences of these employees, statuses and year added, skipped ones left out.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string>|null $employeeIds
     * @param list<string> $status
     * @param (callable(array<string, mixed>): bool)|null $matches further condition for assumed rows
     * @return list<array<string, mixed>>
     */
    private function withAssumption(array $rows, ?array $employeeIds, ?int $year, array $status, ?callable $matches = null): array {
        if ($this->assumption['skip']) {
            $rows = array_values(array_filter($rows, fn($absence) => !in_array((int)($absence['id'] ?? 0), $this->assumption['skip'], true)));
        }
        foreach ($this->assumption['add'] as $absence) {
            if (($employeeIds === null || in_array((string)$absence['employee_id'], $employeeIds, true))
                && in_array($absence['status'], $status, true)
                && ($year === null || ($absence['start_date'] <= "$year-12-31" && $absence['end_date'] >= "$year-01-01"))
                && ($matches === null || $matches($absence))) {
                $rows[] = $absence;
            }
        }
        return $rows;
    }

    /**
     * Allowances of a year (as allowancesOf) as if the absences in $add
     * were stored and those with an id in $skip did not exist
     *
     * @param list<array<string, mixed>> $add
     * @param list<int> $skip
     * @return array<string, array<string, mixed>> type id => allowance
     */
    public function allowancesAssuming(string $employeeId, int $year, array $add, array $skip = []): array {
        $this->assumption = ['add' => $add, 'skip' => $skip];
        try {
            return $this->allowancesOf($employeeId, $year);
        } finally {
            $this->assumption = ['add' => [], 'skip' => []];
        }
    }

    /**
     * The part of an absence in the years before $year, as an absence row of
     * its own (null if it starts in $year or later): the same days per year as
     * the whole absence there (see daysPerYear).
     *
     * @param array<string, mixed> $absence
     * @return array<string, mixed>|null
     */
    public function partBeforeYear(array $absence, int $year): ?array {
        if ((int)substr((string)$absence['start_date'], 0, 4) >= $year) {
            return null;
        }
        $parts = array_filter($this->daysPerYear($absence), fn(int $partYear) => $partYear < $year, ARRAY_FILTER_USE_KEY);
        return ['end_date' => min((string)$absence['end_date'], ($year - 1) . '-12-31'), 'days' => array_sum($parts), 'half_day_end' => 0] + $absence;
    }

    /**
     * Vacation still available in the years after $fromYear up to the last one
     * with a booking of the employee. Requests and company holidays reduce
     * the remaining vacation and so the carry-over derived into the following
     * years, which may already be booked. With assumptions ($add: absence
     * rows counted as if stored, $skip: ids of absences counted as if they did
     * not exist) for comparing an account without and with a change.
     * $field: 'available_after_requests' (open requests of that year count as
     * used) or 'available'.
     *
     * @param list<array<string, mixed>> $add
     * @param list<int> $skip
     * @return array<int, float> year => available
     */
    public function laterYearsAvailable(string $employeeId, int $fromYear, string $field, array $add = [], array $skip = []): array {
        $stmt = $this->db->prepare("
            SELECT MAX(CAST(substr(end_date, 1, 4) AS INTEGER)) FROM absences
            WHERE employee_id = ? AND status IN ('requested', 'approved', 'cancel_requested')
        ");
        $stmt->execute([$employeeId]);
        $lastYear = (int)$stmt->fetchColumn();
        $stmt->closeCursor();

        $available = [];
        $this->assumption = ['add' => $add, 'skip' => $skip];
        $this->remainingCache = [];
        try {
            for ($year = $fromYear + 1; $year <= $lastYear; $year++) {
                $available[$year] = round((float)($this->allowancesOf($employeeId, $year)['vacation'][$field] ?? 0), 2);
            }
        } finally {
            $this->assumption = ['add' => [], 'skip' => []];
            $this->remainingCache = null;
        }
        return $available;
    }

    /**
     * Years a change overdraws: below zero after it and lower than before
     * (see laterYearsAvailable)
     *
     * @param array<int, float> $before
     * @param array<int, float> $after
     * @return array<int, float> year => available after the change
     */
    public static function overdrawnYears(array $before, array $after): array {
        return array_filter($after, fn(float $value, int $year) => $value < -0.001 && $value < ($before[$year] ?? 0.0) - 0.001,
            ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Which allowance type an absence charges. Company holidays with
     * deducts_leave charge 'vacation', otherwise none. Normal absences charge
     * their type if it has_allowance.
     *
     * @return string|null type id or null (no allowance affected)
     */
    public function allowanceTypeOf(array $absence): ?string {
        if (!empty($absence['company_holiday_id'])) {
            $stmt = $this->db->prepare("SELECT deducts_leave FROM company_holidays WHERE id = ?");
            $stmt->execute([$absence['company_holiday_id']]);
            $companyHoliday = $stmt->fetch(PDO::FETCH_ASSOC);
            return ($companyHoliday && $companyHoliday['deducts_leave']) ? 'vacation' : null;
        }

        $stmt = $this->db->prepare("SELECT has_allowance FROM absence_types WHERE id = ?");
        $stmt->execute([$absence['type_id']]);
        $type = $stmt->fetch(PDO::FETCH_ASSOC);
        return ($type && $type['has_allowance']) ? $absence['type_id'] : null;
    }

    /**
     * Spreads the days of an absence over the calendar years: across the turn
     * of the year each part counts for its own year. The sum is always days (the
     * rest goes to the last year), so reversing and rebooking add up.
     *
     * @param array<string, mixed> $absence row from absences
     * @return array<int, float> year => days
     */
    public function daysPerYear(array $absence): array {
        $days = (float)($absence['days'] ?? 0);
        $from = (string)$absence['start_date'];
        $firstYear = (int)substr($from, 0, 4);
        $lastYear = (int)substr((string)$absence['end_date'], 0, 4);
        if ($firstYear >= $lastYear) {
            return [$firstYear => $days];
        }
        require_once __DIR__ . '/ValidationService.php';
        $validation = new ValidationService($this->db);
        $result = [];
        $remaining = $days;
        for ($year = $firstYear; $year < $lastYear; $year++) {
            $part = (float)$validation->calculateWorkdays(
                max($from, "$year-01-01"), "$year-12-31",
                $year === $firstYear && !empty($absence['half_day_start']), false,
                $absence['employee_id'] ?? null
            );
            $result[$year] = min($part, $remaining);
            $remaining -= $result[$year];
        }
        $result[$lastYear] = $remaining;
        return $result;
    }

    /**
     * Current and future absences whose day count differs from the stored one
     * after changed foundations (working days, public holidays, state, counted
     * weekdays).
     *
     * @param string|null $employeeId only this employee (null = all)
     * @return list<array{id: int, employee_id: string, type_name: string, type_id: string, start_date: string, end_date: string,
     *   status: string, old_days: float, new_days: float, delta: float, absence: array<string, mixed>}>
     */
    public function changedDayCounts(?string $employeeId = null): array {
        require_once __DIR__ . '/ValidationService.php';
        $validation = new ValidationService($this->db);
        $sql = "
            SELECT a.*, t.name AS type_name
            FROM absences a
            JOIN absence_types t ON a.type_id = t.id
            WHERE a.end_date >= ? AND a.status IN ('approved', 'requested', 'cancel_requested')
        ";
        $params = [date('Y-m-d')];
        if ($employeeId !== null) {
            $sql .= " AND a.employee_id = ?";
            $params[] = $employeeId;
        }
        $stmt = $this->db->prepare($sql . " ORDER BY a.employee_id, a.start_date");
        $stmt->execute($params);

        $changed = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $absence) {
            $old = (float)$absence['days'];
            $new = (float)$validation->calculateWorkdays(
                $absence['start_date'], $absence['end_date'],
                !empty($absence['half_day_start']), !empty($absence['half_day_end']),
                $absence['employee_id']
            );
            if (abs($new - $old) < 0.01) {
                continue;
            }
            $changed[] = [
                'id' => (int)$absence['id'],
                'employee_id' => (string)$absence['employee_id'],
                'type_name' => (string)$absence['type_name'],
                'type_id' => (string)$absence['type_id'],
                'start_date' => (string)$absence['start_date'],
                'end_date' => (string)$absence['end_date'],
                'status' => (string)$absence['status'],
                'old_days' => $old,
                'new_days' => $new,
                'delta' => round($new - $old, 1),
                'absence' => $absence,
            ];
        }
        return $changed;
    }

    /**
     * Applies the recounted days (see changedDayCounts); the allowance follows
     * by itself.
     *
     * @return list<array{id: int, old: float, new: float}>
     */
    public function recountDays(?string $employeeId = null): array {
        $update = $this->db->prepare("UPDATE absences SET days = ? WHERE id = ?");
        $details = [];
        foreach ($this->changedDayCounts($employeeId) as $a) {
            $update->execute([$a['new_days'], $a['id']]);
            $details[] = ['id' => $a['id'], 'old' => $a['old_days'], 'new' => $a['new_days']];
        }
        return $details;
    }

    /**
     * After changed foundations for leave days (public holidays, state,
     * counted weekdays): recount current and future absences in one
     * transaction and log the adjustments. Returns the number of adjusted
     * absences.
     */
    public function recalculateDays(string $reason, ?array $user): int {
        $this->db->beginTransaction();
        try {
            $details = $this->recountDays();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        if ($details) {
            AuditService::log($this->db, $user, 'absences_recalculate', 'absence', null, $reason, null, [
                'adjusted' => count($details), 'details' => $details,
            ]);
        }
        return count($details);
    }
}
