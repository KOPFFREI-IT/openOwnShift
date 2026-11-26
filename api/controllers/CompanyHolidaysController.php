<?php
/**
 * CompanyHolidaysController - company holidays and closing periods
 *
 * Company holidays create absence entries for the affected employees
 * (CompanyHolidayService). Optionally they charge the leave allowance
 * (deducts_leave).
 */
class CompanyHolidaysController extends BaseController {
    /** Longest period of company holidays (days, both ends included) */
    private const MAX_DAYS = 366;

    private ValidationService $validationService;
    private CompanyHolidayService $companyHolidayService;

    public function __construct($db) {
        parent::__construct($db);
        $this->validationService = new ValidationService($db);
        $this->companyHolidayService = new CompanyHolidayService($db);
    }

    /**
     * GET /company-holidays
     */
    public function list($params = []): ApiResponse {
        $this->requireRole($this->requireAuth(), self::PLANNER_ROLES);

        $stmt = $this->db->query("
            SELECT bf.*,
                   (SELECT COUNT(*) FROM company_holiday_employees WHERE company_holiday_id = bf.id) as employee_count
            FROM company_holidays bf
            ORDER BY bf.start_date DESC
        ");

        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * GET /company-holidays/range?from=YYYY-MM-DD&to=YYYY-MM-DD
     * Company holidays within a date range (planning view, display).
     */
    public function range($params = []): ApiResponse {
        $this->requireAuth();
        [$from, $to] = $this->rangeFromQuery();

        $stmt = $this->db->prepare("
            SELECT id, label, start_date, end_date, deducts_leave
            FROM company_holidays
            WHERE start_date <= ? AND end_date >= ?
            ORDER BY start_date ASC
        ");
        $stmt->execute([$to, $from]);

        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * POST /company-holidays
     * With deduction from the vacation account: 409 allowance_overdrawn when an
     * account (also of a later year, through the lower carry-over) goes below
     * zero; saved anyway with confirm_overdrawn.
     */
    public function create($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $input = $this->validateInput();
        $this->checkSelfApproval($user, $input);
        $confirmed = $this->body()->bool('confirm_overdrawn');

        [$companyHolidayId, $affected, $skipped] = $this->transaction(function () use ($user, $input, $confirmed) {
            [$result, $overdrawn] = $this->withAccountCheck($input, null, fn() => $this->insert($user, $input));
            $this->stopUnlessConfirmed($overdrawn, $confirmed);
            return $result;
        });
        $this->logChange('company_holiday_create', $companyHolidayId, null, $input, $affected, $skipped);
        $this->reportPlannedShifts($user, $input, t('holidays.company_holiday_created_event', ['label' => $input['label']]),
            $affected, $skipped);

        return $this->ok([
            'id' => $companyHolidayId,
            'affected_count' => count($affected) - count($skipped),
            'skipped' => $skipped
        ]);
    }

    /**
     * PUT /company-holidays/{id}
     * Like create: 409 allowance_overdrawn unless confirm_overdrawn.
     */
    public function update($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $old = $this->companyHoliday($params['id'] ?? null);
        $companyHolidayId = (int)$old['id'];
        $input = $this->validateInput();
        $this->checkSelfApproval($user, $input, $old);
        $confirmed = $this->body()->bool('confirm_overdrawn');

        [$affected, $skipped] = $this->transaction(function () use ($old, $input, $confirmed) {
            [$result, $overdrawn] = $this->withAccountCheck($input, $old, fn() => $this->change($old, $input));
            $this->stopUnlessConfirmed($overdrawn, $confirmed);
            return $result;
        });
        $this->logChange('company_holiday_update', $companyHolidayId, $old, $input, $affected, $skipped);
        if ($old['start_date'] !== $input['start_date'] || $old['end_date'] !== $input['end_date']) {
            $this->reportPlannedShifts($user, $input, t('holidays.company_holiday_updated_event', ['label' => $input['label']]),
                $affected, $skipped);
        }

        return $this->ok([
            'affected_count' => count($affected) - count($skipped),
            'skipped' => $skipped
        ]);
    }

    /**
     * Stores new company holidays with their employees and absences
     *
     * @param array{start_date: string, end_date: string, label: string, deducts_leave: int, applies_to_all: int,
     *   employee_ids: list<string>} $input
     * @return array{0: int, 1: list<array{id: string, name: string}>, 2: list<array{id: string, name: string}>} id, affected, skipped
     */
    private function insert(array $user, array $input): array {
        $this->db->prepare("
            INSERT INTO company_holidays (start_date, end_date, label, deducts_leave, applies_to_all, created_by)
            VALUES (?, ?, ?, ?, ?, ?)
        ")->execute([$input['start_date'], $input['end_date'], $input['label'],
            $input['deducts_leave'], $input['applies_to_all'], $user['username']]);
        $companyHolidayId = (int)$this->db->lastInsertId();
        return [$companyHolidayId, ...$this->assign($companyHolidayId, $input)];
    }

    /**
     * Stores changed company holidays
     *
     * @param array<string, mixed> $old
     * @param array{start_date: string, end_date: string, label: string, deducts_leave: int, applies_to_all: int,
     *   employee_ids: list<string>} $input
     * @return array{0: list<array{id: string, name: string}>, 1: list<array{id: string, name: string}>} affected, skipped
     */
    private function change(array $old, array $input): array {
        $companyHolidayId = (int)$old['id'];
        // Only label or deduction changed: the employees' entries stay, including
        // those changed by hand and those of employees hired later (from their
        // start); otherwise only the entries from today on are rebuilt
        if (!$this->periodOrPeopleChanged($companyHolidayId, $old, $input)) {
            $this->db->prepare("
                UPDATE company_holidays SET label = ?, deducts_leave = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?
            ")->execute([$input['label'], $input['deducts_leave'], $companyHolidayId]);
            return [$this->affectedEmployees($companyHolidayId), []];
        }
        $previous = $this->affectedEmployees($companyHolidayId);
        $this->db->prepare("
            UPDATE company_holidays
            SET start_date = ?, end_date = ?, label = ?, deducts_leave = ?, applies_to_all = ?, updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ")->execute([$input['start_date'], $input['end_date'], $input['label'],
            $input['deducts_leave'], $input['applies_to_all'], $companyHolidayId]);
        $this->db->prepare("DELETE FROM company_holiday_employees WHERE company_holiday_id = ?")->execute([$companyHolidayId]);
        $this->saveSelection($companyHolidayId, $input['employee_ids']);
        // Entries from today on are rebuilt, past ones (also changed by hand) stay
        $affected = $this->affectedEmployees($companyHolidayId);
        return [$affected, $this->companyHolidayService->changePeriod(
            $companyHolidayId, $old, $input['start_date'], $input['end_date'], $previous, $affected
        )];
    }

    /**
     * Runs $save (inside a transaction) and compares the vacation accounts
     * of the employees concerned before and after it, from the first year of
     * the company holidays (old or new period) to the last year with a
     * booking: a deduction also lowers the carry-over derived into later
     * years. Company holidays apply to everyone, so they are not blocked; the
     * caller asks for confirmation. Without deduction an account cannot drop.
     *
     * @param array{start_date: string, end_date: string, deducts_leave: int, applies_to_all: int,
     *   employee_ids: list<string>} $input
     * @param array<string, mixed>|null $old previous row when changing
     * @template T
     * @param callable(): T $save
     * @return array{0: T, 1: list<array{id: string, name: string, years: list<array{year: int, available: float}>}>}
     *   result of $save, overdrawn accounts (sorted by name)
     */
    private function withAccountCheck(array $input, ?array $old, callable $save): array {
        if (!$input['deducts_leave']) {
            return [$save(), []];
        }
        [$employees, $fromYear] = $this->accountScope($input, $old);
        $before = $this->accountBalances($employees, $fromYear);
        $result = $save();
        return [$result, $this->overdrawn($employees, $fromYear, $before)];
    }

    /**
     * Employees whose vacation accounts company holidays with deduction may
     * change (new and, when changing, previous ones) and the first year concerned
     *
     * @param array{start_date: string, applies_to_all: int, employee_ids: list<string>} $input
     * @param array<string, mixed>|null $old
     * @return array{0: array<string, string>, 1: int} id => name, first year
     */
    private function accountScope(array $input, ?array $old): array {
        $circles = [$input['applies_to_all'] ? $this->allActiveEmployees() : $this->employeesByIds($input['employee_ids'])];
        if ($old) {
            $circles[] = $this->affectedEmployees((int)$old['id']);
        }
        $employees = [];
        foreach ($circles as $circle) {
            foreach ($circle as $employee) {
                $employees[(string)$employee['id']] = (string)$employee['name'];
            }
        }
        return [$employees, (int)substr(min($input['start_date'], $old['start_date'] ?? $input['start_date']), 0, 4)];
    }

    /**
     * Available vacation per employee and year from $fromYear on (see
     * LeaveAllowanceService::laterYearsAvailable)
     *
     * @param array<string, string> $employees
     * @return array<string, array<int, float>>
     */
    private function accountBalances(array $employees, int $fromYear): array {
        $accounts = new LeaveAllowanceService($this->db);
        $balances = [];
        foreach (array_keys($employees) as $employeeId) {
            $balances[(string)$employeeId] = $accounts->laterYearsAvailable((string)$employeeId, $fromYear - 1, 'available');
        }
        return $balances;
    }

    /**
     * Accounts below zero now and lower than in $before
     *
     * @param array<string, string> $employees
     * @param array<string, array<int, float>> $before
     * @return list<array{id: string, name: string, years: list<array{year: int, available: float}>}> sorted by name
     */
    private function overdrawn(array $employees, int $fromYear, array $before): array {
        $after = $this->accountBalances($employees, $fromYear);
        $overdrawn = [];
        foreach ($employees as $employeeId => $name) {
            $years = LeaveAllowanceService::overdrawnYears($before[(string)$employeeId], $after[(string)$employeeId]);
            if ($years) {
                $overdrawn[] = ['id' => (string)$employeeId, 'name' => $name, 'years' => array_map(
                    fn($year, $available) => ['year' => (int)$year, 'available' => $available], array_keys($years), $years)];
            }
        }
        usort($overdrawn, fn($a, $b) => strcmp($a['name'], $b['name']));
        return $overdrawn;
    }

    /**
     * 409 allowance_overdrawn with the overdrawn accounts (employees), unless confirmed
     *
     * @param list<array{id: string, name: string, years: list<array{year: int, available: float}>}> $overdrawn
     */
    private function stopUnlessConfirmed(array $overdrawn, bool $confirmed): void {
        if (!$overdrawn || $confirmed) {
            return;
        }
        $lines = [];
        foreach ($overdrawn as $employee) {
            foreach ($employee['years'] as $account) {
                $lines[] = t('holidays.allowance_overdrawn_line', [
                    'name' => $employee['name'], 'year' => $account['year'], 'days' => number_format(abs($account['available']), 1, ',', ''),
                ]);
            }
        }
        $this->fail(t('holidays.allowance_overdrawn', ['accounts' => implode("\n", $lines)]), 409, 'allowance_overdrawn',
            ['employees' => $overdrawn]);
    }

    /**
     * Whether period or circle of people of the company holidays change; only
     * then are the employees' absences rebuilt
     *
     * @param array<string, mixed> $old
     * @param array{start_date: string, end_date: string, applies_to_all: int, employee_ids: list<string>} $input
     */
    private function periodOrPeopleChanged(int $companyHolidayId, array $old, array $input): bool {
        if ($old['start_date'] !== $input['start_date'] || $old['end_date'] !== $input['end_date']
            || (int)$old['applies_to_all'] !== (int)$input['applies_to_all']) {
            return true;
        }
        $stmt = $this->db->prepare("SELECT employee_id FROM company_holiday_employees WHERE company_holiday_id = ?");
        $stmt->execute([$companyHolidayId]);
        $current = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $new = array_map('strval', $input['employee_ids']);
        sort($current);
        sort($new);
        return $current !== $new;
    }

    /**
     * DELETE /company-holidays/{id}
     */
    public function delete($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $old = $this->companyHoliday($params['id'] ?? null);
        $this->checkSelfApproval($user, null, $old);
        $companyHolidayId = (int)$old['id'];

        $this->transaction(function () use ($companyHolidayId) {
            $this->removeAbsences($companyHolidayId);
            $this->db->prepare("DELETE FROM company_holidays WHERE id = ?")->execute([$companyHolidayId]);
        });
        $this->auditLog('company_holiday_delete', 'company_holiday', (string)$companyHolidayId, $old['label'], [
            'start_date' => $old['start_date'], 'end_date' => $old['end_date'], 'deducts_leave' => (int)$old['deducts_leave'],
            'applies_to_all' => (int)$old['applies_to_all'],
        ]);

        return $this->ok();
    }

    /**
     * GET /company-holidays/preview?from=&to=&applies_to_all=1|0&employee_ids=a,b&deducts_leave=1|0&id=
     * Shows the computed days per employee without saving anything. With
     * deduction also the vacation accounts that go below zero, including
     * through the lower carry-over into later years (allowance_overdrawn, as
     * when saving); id: the previous company holidays when changing.
     */
    public function preview($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        [$startDate, $endDate] = $this->rangeFromQuery();
        $this->checkDuration($startDate, $endDate);
        $appliesToAll = $this->query()->bool('applies_to_all', true);
        // Comma-separated ("a,b") or as a list (employee_ids[]=a); list_from_query handles both
        $employeeIds = list_from_query($this->query()->raw('employee_ids')) ?? [];
        $oldId = (int)$this->query()->int('id', 0, 0);
        $old = $oldId > 0 ? $this->companyHoliday($oldId) : null;

        $employeeList = $appliesToAll
            ? $this->allActiveEmployees()
            : $this->employeesByIds($employeeIds);

        $result = [];
        $totalDays = 0;
        foreach ($employeeList as $employee) {
            $days = $this->validationService->calculateWorkdays($startDate, $endDate, false, false, $employee['id']);
            $result[] = ['id' => $employee['id'], 'name' => $employee['name'], 'days' => $days];
            $totalDays += $days;
        }

        // Saved only for the comparison and rolled back: the same calculation as when saving
        $input = [
            'start_date' => $startDate, 'end_date' => $endDate, 'label' => $old['label'] ?? '-',
            'deducts_leave' => $this->query()->bool('deducts_leave') ? 1 : 0, 'applies_to_all' => $appliesToAll ? 1 : 0,
            'employee_ids' => $appliesToAll ? [] : array_map('strval', array_column($employeeList, 'id')),
        ];
        $overdrawn = [];
        if ($input['deducts_leave'] && $employeeList) {
            // The accounts before are read without the write lock; it is held
            // only while the holidays are saved, compared and rolled back, and
            // by one preview at a time, so others saving wait at most for one
            [$employees, $fromYear] = $this->accountScope($input, $old);
            $before = $this->accountBalances($employees, $fromYear);
            $queue = $this->previewQueue();
            try {
                try {
                    $this->db->beginTransaction();
                } catch (PDOException $e) {
                    // Still locked after busy_timeout: a clear message instead of a 500
                    if (!str_contains($e->getMessage(), 'database is locked')) {
                        throw $e;
                    }
                    $this->fail(t('holidays.company_holiday_preview_busy'), 503);
                }
                try {
                    $old ? $this->change($old, $input) : $this->insert($user, $input);
                    $overdrawn = $this->overdrawn($employees, $fromYear, $before);
                } finally {
                    $this->db->rollBack();
                }
            } finally {
                if ($queue) {
                    // A request waiting to save (SQLite retries at least every 100 ms) goes before the next preview
                    usleep(150000);
                    flock($queue, LOCK_UN);
                    fclose($queue);
                }
            }
        }

        return $this->ok([
            'employees' => $result,
            'total_days' => $totalDays,
            'employee_count' => count($result),
            'allowance_overdrawn' => $overdrawn,
        ]);
    }

    /**
     * Previews take the write lock one after the other (file lock next to the
     * database), so a request that saves waits at most for one of them; after
     * previewTimeout() seconds 503. Without a database file, or where the
     * file system does not lock (e.g. some network file systems), no queue.
     *
     * @return resource|null the held lock, released by the caller
     */
    private function previewQueue() {
        $file = $this->databaseFile();
        $queue = $file !== null ? @fopen($file . '.preview-lock', 'c') : false;
        if ($queue === false) {
            return null;
        }
        $deadline = microtime(true) + $this->previewTimeout();
        while (true) {
            $held = 0;
            if ($this->lockPreview($queue, $held)) {
                return $queue;
            }
            if (!$held) {
                // Locking failed for another reason than a held lock: go on without the queue
                fclose($queue);
                return null;
            }
            if (microtime(true) > $deadline) {
                fclose($queue);
                $this->fail(t('holidays.company_holiday_preview_busy'), 503);
            }
            usleep(50000);
        }
    }

    /**
     * Tries to take the preview lock without waiting; $held tells whether it
     * failed because another preview holds it (tests replace this)
     *
     * @param resource $queue
     */
    protected function lockPreview($queue, int &$held): bool {
        return flock($queue, LOCK_EX | LOCK_NB, $held);
    }

    /** Longest wait of a preview for the one before it (seconds; tests shorten it) */
    protected function previewTimeout(): float {
        return 10.0;
    }

    /**
     * GET /company-holidays/{id}
     */
    public function get($params = []): ApiResponse {
        $this->requireRole($this->requireAuth(), self::PLANNER_ROLES);
        $companyHoliday = $this->companyHoliday($params['id'] ?? null);

        $stmt = $this->db->prepare("SELECT employee_id FROM company_holiday_employees WHERE company_holiday_id = ?");
        $stmt->execute([$companyHoliday['id']]);
        $companyHoliday['employee_ids'] = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'employee_id');

        return $this->ok($companyHoliday);
    }

    // ========== PRIVATE HELPERS ==========

    /** Company holidays by ID, otherwise 404 */
    /**
     * Company holidays for selected employees that include the user's own
     * employee record (before or after the change) work like an own absence
     * entered directly: only as the setting leave.self_approval allows.
     * Company holidays for everyone stay possible.
     */
    private function checkSelfApproval(array $user, ?array $input, ?array $old = null): void {
        if (empty($user['employee_id'])) {
            return;
        }
        $selected = [];
        if ($input !== null && !$input['applies_to_all']) {
            $selected = array_map('strval', $input['employee_ids']);
        }
        if ($old !== null && !(int)$old['applies_to_all']) {
            $stmt = $this->db->prepare("SELECT employee_id FROM company_holiday_employees WHERE company_holiday_id = ?");
            $stmt->execute([(int)$old['id']]);
            $selected = array_merge($selected, array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        }
        if (in_array((string)$user['employee_id'], $selected, true)) {
            SelfApproval::check($this->db, $user, $user['employee_id']);
        }
    }

    private function companyHoliday($id): array {
        $stmt = $this->db->prepare("SELECT * FROM company_holidays WHERE id = ?");
        $stmt->execute([is_scalar($id) ? (int)$id : 0]);
        $companyHoliday = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$companyHoliday) {
            $this->fail(t('holidays.company_holiday_not_found'), 404);
        }
        return $companyHoliday;
    }

    /**
     * Period from ?from=&to= (format YYYY-MM-DD, from <= to), otherwise 400
     *
     * @return array{0: string, 1: string}
     */
    private function rangeFromQuery(): array {
        $from = $this->query()->string('from');
        $to = $this->query()->string('to');
        if (!is_date($from) || !is_date($to) || $from > $to) {
            $this->fail(t('holidays.company_holiday_range_invalid'), 400);
        }
        return [$from, $to];
    }

    /** At most MAX_DAYS days, otherwise 400 */
    private function checkDuration(string $from, string $to): void {
        if ((new DateTime($from))->diff(new DateTime($to))->days + 1 > self::MAX_DAYS) {
            $this->fail(t('holidays.company_holiday_too_long', ['days' => self::MAX_DAYS]), 400);
        }
    }

    private function allActiveEmployees() {
        $stmt = $this->db->query("SELECT id, name FROM employees WHERE active = 1 ORDER BY name");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function employeesByIds(array $ids) {
        if (empty($ids)) return [];
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare("SELECT id, name FROM employees WHERE id IN ($placeholders) AND active = 1");
        $stmt->execute(array_values($ids));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Assigns the employees (when selected) and creates their absences
     *
     * @param array{start_date: string, end_date: string, employee_ids: list<string>} $input
     * @return array{0: list<array{id: string, name: string}>, 1: list<array{id: string, name: string}>} affected, skipped
     */
    private function assign(int $companyHolidayId, array $input): array {
        $this->saveSelection($companyHolidayId, $input['employee_ids']);
        $affected = $this->affectedEmployees($companyHolidayId);
        $skipped = $this->companyHolidayService->createAbsences($companyHolidayId, $input['start_date'], $input['end_date'], $affected);
        return [$affected, $skipped];
    }

    /** @param list<string> $employeeIds selected employees (empty when the holidays apply to all) */
    private function saveSelection(int $companyHolidayId, array $employeeIds): void {
        $stmtEmployee = $this->db->prepare("INSERT INTO company_holiday_employees (company_holiday_id, employee_id) VALUES (?, ?)");
        foreach ($employeeIds as $employeeId) {
            $stmtEmployee->execute([$companyHolidayId, $employeeId]);
        }
    }

    private function affectedEmployees(int $companyHolidayId) {
        $stmt = $this->db->prepare("SELECT applies_to_all FROM company_holidays WHERE id = ?");
        $stmt->execute([$companyHolidayId]);
        $companyHoliday = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$companyHoliday) return [];

        if ($companyHoliday['applies_to_all']) {
            return $this->allActiveEmployees();
        }

        $stmt = $this->db->prepare("
            SELECT m.id, m.name FROM employees m
            JOIN company_holiday_employees bfm ON m.id = bfm.employee_id
            WHERE bfm.company_holiday_id = ? AND m.active = 1
        ");
        $stmt->execute([$companyHolidayId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Validates period, label and employees of the input (otherwise 400).
     *
     * @return array{start_date: string, end_date: string, label: string, deducts_leave: int,
     *   applies_to_all: int, employee_ids: list<string>} employee IDs without duplicates, empty for "all"
     */
    private function validateInput(): array {
        $data = $this->body();
        $label = trim($data->string('label'));
        $from = $data->string('start_date');
        $to = $data->string('end_date');
        if ($from === '' || $to === '' || $label === '') {
            $this->fail(t('holidays.company_holiday_fields_required'), 400);
        }
        if (mb_strlen($label) > 100) {
            $this->fail(t('leave.label_too_long'), 400);
        }
        if (!is_date($from) || !is_date($to)) {
            $this->fail(t('leave.date_format_invalid'), 400);
        }
        if ($to < $from) {
            $this->fail(t('holidays.company_holiday_end_before_start'), 400);
        }
        $this->checkDuration($from, $to);

        $input = [
            'start_date' => $from,
            'end_date' => $to,
            'label' => $label,
            'deducts_leave' => $data->bool('deducts_leave') ? 1 : 0,
            'applies_to_all' => $data->bool('applies_to_all', true) ? 1 : 0,
            'employee_ids' => [],
        ];
        if ($input['applies_to_all']) {
            return $input;
        }

        $ids = array_values(array_unique($data->stringList('employee_ids')));
        if (!$ids) {
            $this->fail(t('holidays.company_holiday_employee_required'), 400);
        }
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM employees WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $stmt->execute($ids);
        if ((int)$stmt->fetchColumn() !== count($ids)) {
            $this->fail(t('holidays.company_holiday_employee_missing'), 400);
        }
        $input['employee_ids'] = $ids;
        return $input;
    }

    /**
     * Logs creating or changing; affected and skipped employees as counts
     *
     * @param array<string, mixed>|null $old previous row when changing
     */
    private function logChange(string $action, int $companyHolidayId, ?array $old, array $input, array $affected, array $skipped): void {
        $this->auditLog($action, 'company_holiday', (string)$companyHolidayId, $input['label'],
            $old ? ['start_date' => $old['start_date'], 'end_date' => $old['end_date'], 'deducts_leave' => (int)$old['deducts_leave'],
                'applies_to_all' => (int)$old['applies_to_all']] : null,
            ['start_date' => $input['start_date'], 'end_date' => $input['end_date'], 'deducts_leave' => $input['deducts_leave'],
                'applies_to_all' => $input['applies_to_all'], 'employee_count' => count($affected) - count($skipped),
                'skipped' => count($skipped)]);
    }

    /**
     * Reports to scheduling the future shifts of employees missing because of
     * the company holidays (skipped ones already have an absence of their own).
     */
    private function reportPlannedShifts(array $user, array $data, string $event, array $affected, array $skipped): void {
        $skippedIds = array_column($skipped, 'id');
        $perEmployee = [];
        foreach ($affected as $employee) {
            if (!in_array($employee['id'], $skippedIds, true)) {
                $perEmployee[$employee['id']] = $this->validationService->plannedShifts((string)$employee['id'], $data['start_date'], $data['end_date']);
            }
        }
        (new ShiftConflictService($this->db, $this->notifier()))->reportAffectedShifts($user, $event, $data['start_date'], $data['end_date'], $perEmployee);
    }

    /**
     * Removes all generated absence entries (the leave account follows from that).
     */
    private function removeAbsences(int $companyHolidayId) {
        $this->db->prepare("DELETE FROM absences WHERE company_holiday_id = ?")->execute([$companyHolidayId]);
    }
}
