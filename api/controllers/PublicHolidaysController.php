<?php
/**
 * PublicHolidaysController - create, change, delete public holidays and
 * import them from feiertage-api.de. After each change current and future
 * absences are recounted (LeaveAllowanceService::recalculateDays).
 */
class PublicHolidaysController extends BaseController {
    /** State codes (as used by feiertage-api.de) */
    private const STATES = ['BW', 'BY', 'BE', 'BB', 'HB', 'HH', 'HE', 'MV', 'NI', 'NW', 'RP', 'SL', 'SN', 'ST', 'SH', 'TH'];

    /**
     * GET /public-holidays
     * All public holidays, optionally filtered
     */
    public function list($params = []): ApiResponse {
        $query = $this->query();
        $year = $query->int('year', null, 2000, 2100);
        $year = $year !== null ? (string)$year : null;
        $state = $query->string('state');
        $active = $query->has('active') ? $query->bool('active') : null;
        if ($state !== '' && !in_array($state, self::STATES, true)) {
            $this->fail(t('holidays.state_unknown'), 400);
        }

        $sql = "SELECT * FROM public_holidays WHERE 1=1";
        $bindings = [];

        if ($year) {
            // Entries of this year OR recurring ones from other years
            $sql .= " AND (substr(date, 1, 4) = ? OR recurring = 1)";
            $bindings[] = $year;
        }

        if ($state) {
            $sql .= " AND (state IS NULL OR state LIKE ?)";
            $bindings[] = '%' . $state . '%';
        }

        if ($active !== null) {
            $sql .= " AND active = ?";
            $bindings[] = $active ? 1 : 0;
        }

        $sql .= " ORDER BY date ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($bindings);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Project recurring holidays from other years into the requested year.
        // Collect the year's own entries first, then project: a recurring entry of
        // another year does not duplicate an own entry on the same day.
        $seen = [];
        $result = [];
        $toProject = [];
        foreach ($rows as $row) {
            $row['recurring'] = (bool)$row['recurring'];
            $row['half_day'] = (bool)$row['half_day'];
            $row['active'] = (bool)$row['active'];

            if ($year && $row['recurring'] && substr($row['date'], 0, 4) !== $year) {
                $toProject[] = $row;
                continue;
            }

            $seen[$row['date']] = true;
            $result[] = $row;
        }

        foreach ($toProject as $row) {
            $projected = $year . substr($row['date'], 4);
            if (isset($seen[$projected])) continue;
            $row['date'] = $projected;
            $row['_projected'] = true;
            $seen[$projected] = true;
            $result[] = $row;
        }

        usort($result, fn($a, $b) => strcmp($a['date'], $b['date']));

        return $this->ok($result);
    }

    /**
     * GET /public-holidays/{id}
     * A single public holiday
     */
    public function get($params = []): ApiResponse {
        $row = $this->holiday($params['id'] ?? null);
        $row['recurring'] = (bool)$row['recurring'];
        $row['half_day'] = (bool)$row['half_day'];
        $row['active'] = (bool)$row['active'];

        return $this->ok($row);
    }

    /** Public holiday by ID, otherwise 404 */
    private function holiday($id): array {
        $stmt = $this->db->prepare("SELECT * FROM public_holidays WHERE id = ?");
        $stmt->execute([is_scalar($id) ? (int)$id : 0]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $this->fail(t('holidays.not_found'), 404);
        }
        return $row;
    }

    /**
     * 409 if a holiday for the same region is already entered on that day: on
     * the same date or, if either is recurring, on the same month and day;
     * nationwide holidays apply to every state. The own check is needed because
     * the UNIQUE index (date, state) does not catch state NULL. $exceptId: the
     * entry being edited.
     */
    private function checkDuplicate(string $date, ?string $state, bool $recurring, $exceptId = null): void {
        $stmt = $this->db->prepare("
            SELECT date, name FROM public_holidays
            WHERE id IS NOT ?
              AND (date = ? OR ((recurring = 1 OR ? = 1) AND substr(date, 6) = ?))
              AND (state IS NULL OR state = '' OR ? IS NULL OR state = ?)
            LIMIT 1
        ");
        $stmt->execute([$exceptId, $date, (int)$recurring, substr($date, 5), $state, $state]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $this->fail(t('holidays.day_taken', ['name' => $existing['name']]), 409);
        }
    }

    /**
     * Validated fields of a public holiday from the input, otherwise 400
     *
     * @return array{date: string, name: string, state: ?string, recurring: int, half_day: int, active: int}
     */
    private function holidayFromInput(): array {
        $input = $this->body();
        $date = $input->string('date');
        $name = trim($input->string('name'));
        if ($date === '' || $name === '') {
            $this->fail(t('holidays.fields_required'), 400);
        }
        // Format YYYY-MM-DD, otherwise the year filters using substr() break
        if (!is_date($date)) {
            $this->fail(t('leave.date_format_invalid'), 400);
        }
        if (mb_strlen($name) > 100) {
            $this->fail(t('holidays.name_too_long'), 400);
        }
        // One state or a list ("BY,BW"), empty = nationwide
        $states = array_values(array_filter(array_map('trim', explode(',', $input->string('state')))));
        if (array_diff($states, self::STATES)) {
            $this->fail(t('holidays.state_unknown'), 400);
        }
        $state = $states ? implode(',', $states) : null;
        return [
            'date' => $date,
            'name' => $name,
            'state' => $state,
            'recurring' => $input->bool('recurring') ? 1 : 0,
            'half_day' => $input->bool('half_day') ? 1 : 0,
            'active' => $input->bool('active', true) ? 1 : 0,
        ];
    }

    /**
     * POST /public-holidays
     * Create a new public holiday
     */
    public function create($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $holiday = $this->holidayFromInput();
        $this->checkDuplicate($holiday['date'], $holiday['state'], (bool)$holiday['recurring']);

        try {
            $this->db->prepare("
                INSERT INTO public_holidays (date, name, recurring, state, half_day, active, source)
                VALUES (?, ?, ?, ?, ?, ?, 'manual')
            ")->execute([$holiday['date'], $holiday['name'], $holiday['recurring'], $holiday['state'],
                $holiday['half_day'], $holiday['active']]);
        } catch (PDOException $e) {
            // Created at the same time: the UNIQUE index (date, state) applies
            if (str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
                $this->fail(t('holidays.date_taken'), 409);
            }
            throw $e;
        }
        $id = (int)$this->db->lastInsertId();
        $this->auditLog('public_holiday_create', 'public_holiday', (string)$id, $holiday['name'], null, $holiday);

        return $this->ok([
            'id' => $id,
            'date' => $holiday['date'],
            'name' => $holiday['name'],
            'recalculated' => (new LeaveAllowanceService($this->db))->recalculateDays(t('audit.recalc_holiday_created'), $this->currentUser()),
        ]);
    }

    /**
     * PUT /public-holidays/{id}
     * Change a public holiday (same checks as on creation)
     */
    public function update($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $old = $this->holiday($params['id'] ?? null);
        $holiday = $this->holidayFromInput();
        $this->checkDuplicate($holiday['date'], $holiday['state'], (bool)$holiday['recurring'], $old['id']);

        $this->db->prepare("
            UPDATE public_holidays SET
                date = ?, name = ?, recurring = ?, state = ?, half_day = ?, active = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ")->execute([$holiday['date'], $holiday['name'], $holiday['recurring'], $holiday['state'],
            $holiday['half_day'], $holiday['active'], $old['id']]);
        $this->auditLog('public_holiday_update', 'public_holiday', (string)$old['id'], $holiday['name'], $this->auditFields($old), $holiday);

        return $this->ok(['recalculated' => (new LeaveAllowanceService($this->db))->recalculateDays(t('audit.recalc_holiday_updated'), $this->currentUser())]);
    }

    /**
     * DELETE /public-holidays/{id}
     * Delete a public holiday
     */
    public function delete($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $old = $this->holiday($params['id'] ?? null);

        $this->db->prepare("DELETE FROM public_holidays WHERE id = ?")->execute([$old['id']]);
        $this->auditLog('public_holiday_delete', 'public_holiday', (string)$old['id'], $old['name'], $this->auditFields($old));

        return $this->ok(['recalculated' => (new LeaveAllowanceService($this->db))->recalculateDays(t('audit.recalc_holiday_deleted'), $this->currentUser())]);
    }

    /** Fields of a stored public holiday for the audit log */
    private function auditFields(array $row): array {
        return [
            'date' => $row['date'], 'name' => $row['name'], 'state' => $row['state'],
            'recurring' => (int)$row['recurring'], 'half_day' => (int)$row['half_day'],
            'active' => (int)$row['active'],
        ];
    }

    /**
     * GET /public-holidays/check
     * Years without regional holidays of the selected state (current and next)
     */
    public function check($params = []): ApiResponse {
        $this->requireRole($this->requireAuth(), self::PLANNER_ROLES);
        $service = new PublicHolidayService($this->db);
        return $this->ok([
            'state' => $service->state(),
            'years_without_regional' => $service->yearsWithoutRegionalHolidays(),
        ]);
    }

    /**
     * GET /public-holidays/range?from=&to=
     * Public holidays in the range (for caching in the UI).
     */
    public function range($params = []): ApiResponse {
        $from = $this->query()->string('from');
        $to = $this->query()->string('to');
        if (!is_date($from) || !is_date($to) || $from > $to) {
            $this->fail(t('holidays.range_invalid'), 400);
        }

        $byDate = (new PublicHolidayService($this->db))->inRange($from, $to);
        return $this->ok([
            'holidays' => array_values($byDate),
            'by_date' => $byDate,
        ]);
    }

    /**
     * Year and state for import and preview from the input, otherwise 400
     *
     * @return array{0: string, 1: ?string}
     */
    private function importFromInput(): array {
        $input = $this->body();
        $year = $input->int('year', (int)date('Y'), 2000, 2100);
        $state = $input->string('state');
        if ($state === '') {
            $state = null;
        }
        if ($state !== null && !in_array($state, self::STATES, true)) {
            $this->fail(t('holidays.state_unknown'), 400);
        }
        return [(string)$year, $state];
    }

    /**
     * Public holidays of a year from feiertage-api.de: those of the state,
     * without a state the nationwide ones (in all states), plus the dates of
     * the nationwide ones. These apply regardless of the state (state NULL).
     *
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, int>} name => {datum, hinweis}; nationwide dates as keys
     */
    private function holidaysFromApi(string $year, ?string $state): array {
        $nationwide = $this->fetchHolidays($year, 'NATIONAL');
        $inState = $state ? $this->fetchHolidays($year, $state) : $nationwide;
        if ($nationwide === null || $inState === null) {
            $this->fail(t('holidays.api_failed'), 503);
        }
        return [$inState, array_flip(array_filter(array_column($nationwide, 'datum')))];
    }

    /**
     * Response of feiertage-api.de for a state ("NATIONAL" = nationwide) as
     * name => {datum, hinweis}, null on failure. Without a state the API answers
     * nested by state, so always ask with one. The API is German: its parameter
     * names (jahr, nur_land) and fields (datum, hinweis) are part of its format
     * and must not be translated.
     *
     * @return array<string, array<string, mixed>>|null
     */
    protected function fetchHolidays(string $year, string $state): ?array {
        $response = $this->httpGet(
            'https://feiertage-api.de/api/?jahr=' . urlencode($year) . '&nur_land=' . urlencode($state)
        );
        $data = $response === null ? null : json_decode($response, true);
        return is_array($data) && $data ? $data : null;
    }

    /**
     * The note of feiertage-api.de on a holiday ("hinweis", empty for most),
     * null without one. A note means the day is not a public holiday
     * everywhere in the state: only in some municipalities, or only a day
     * off at schools.
     *
     * @param array<string, mixed> $data
     */
    private static function note(array $data): ?string {
        $note = trim((string)($data['hinweis'] ?? ''));
        return $note === '' ? null : $note;
    }

    /** Body of a GET request, null on failure (separate so tests can replace the network) */
    protected function httpGet(string $url): ?string {
        $context = stream_context_create(['http' => ['timeout' => 10, 'user_agent' => 'OwnShift/1.0']]);
        $response = @file_get_contents($url, false, $context);
        return $response === false ? null : $response;
    }

    /**
     * Whether a holiday on this date already exists for the state (or
     * nationwide), active or not: an entry of that date, or a recurring entry
     * on the same month and day from any year. Deactivated entries count, so
     * an import does not bring them back.
     */
    private function exists(string $date, ?string $state): bool {
        $stmt = $this->db->prepare("
            SELECT 1 FROM public_holidays
            WHERE (date = ? OR (recurring = 1 AND substr(date, 5) = ?))
              AND (state IS NULL OR state = ''
                   OR (? IS NOT NULL AND (',' || REPLACE(state, ' ', '') || ',') LIKE ?))
            LIMIT 1
        ");
        $stmt->execute([$date, substr($date, 4), $state, '%,' . $state . ',%']);
        $existing = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        return $existing;
    }

    /**
     * POST /public-holidays/import
     * Import public holidays from an external API (feiertage-api.de)
     */
    public function import($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        [$year, $state] = $this->importFromInput();
        // Import only the dates selected in the preview; without a value all of them
        $datesOnly = null;
        if ($this->body()->has('dates_only')) {
            $dates = $this->body()->stringList('dates_only');
            if (array_filter($dates, fn($d) => !is_date($d))) {
                $this->fail(t('holidays.dates_only_invalid'), 400);
            }
            $datesOnly = array_flip($dates);
        }

        [$apiData, $nationwide] = $this->holidaysFromApi($year, $state);

        $imported = 0;
        $skipped = 0;
        $results = [];

        foreach ($apiData as $name => $data) {
            if (!is_array($data)) continue;
            $date = $data['datum'] ?? null;
            if (!is_string($date) || !is_date($date)) continue;
            $note = self::note($data);

            // Skip holidays deselected in the preview.
            if ($datesOnly !== null && !isset($datesOnly[$date])) {
                continue;
            }
            if ($this->exists($date, $state)) {
                $skipped++;
                $results[] = [
                    'date' => $date,
                    'name' => $name,
                    'status' => 'skipped'
                ];
                continue;
            }

            // A holiday with a note applies only in part (only some
            // municipalities, only schools): imported only when picked in the
            // preview, never by an import without a selection.
            if ($datesOnly === null && $note !== null) {
                $results[] = [
                    'date' => $date,
                    'name' => $name,
                    'note' => $note,
                    'status' => 'needs_review'
                ];
                continue;
            }

            $stmt = $this->db->prepare("
                INSERT INTO public_holidays (date, name, recurring, state, active, source)
                VALUES (?, ?, ?, ?, 1, 'api')
            ");

            // Recurring? (fixed dates like 01-01, 12-25 etc.)
            $fixedDates = ['01-01', '05-01', '10-03', '12-25', '12-26', '12-24', '12-31', '01-06', '03-08', '08-15', '09-20', '10-31', '11-01'];
            // A holiday with a note is entered for this year only: whether it
            // applies may change (Reformation Day 2017 was nationwide once).
            $monthDay = substr($date, 5); // MM-DD
            $recurring = $note === null && in_array($monthDay, $fixedDates) ? 1 : 0;

            $stmt->execute([
                $date,
                $name,
                $recurring,
                isset($nationwide[$date]) ? null : $state,
            ]);

            $imported++;
            $results[] = [
                'date' => $date,
                'name' => $name,
                'status' => 'imported'
            ];
        }
        if ($imported > 0) {
            $this->auditLog('public_holidays_import', 'public_holiday', null, $state ? t('audit.holidays_import_state', ['year' => $year, 'state' => $state]) : t('audit.holidays_import', ['year' => $year]), null, [
                'year' => $year, 'state' => $state, 'imported' => $imported, 'skipped' => $skipped,
                'dates' => array_column(array_filter($results, fn($r) => $r['status'] === 'imported'), 'date'),
            ]);
        }

        return $this->ok([
            'imported' => $imported,
            'skipped' => $skipped,
            'needs_review' => count(array_filter($results, fn($r) => $r['status'] === 'needs_review')),
            'holidays' => $results,
            'recalculated' => $imported > 0 ? (new LeaveAllowanceService($this->db))->recalculateDays(t('audit.recalc_holidays_imported'), $this->currentUser()) : 0,
        ]);
    }

    /**
     * POST /public-holidays/import-preview
     * Preview of the holidays to import (without importing)
     */
    public function importPreview($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        [$year, $state] = $this->importFromInput();

        [$apiData] = $this->holidaysFromApi($year, $state);

        $preview = [];

        foreach ($apiData as $name => $data) {
            if (!is_array($data)) continue;
            $date = $data['datum'] ?? null;
            if (!is_string($date) || !is_date($date)) continue;

            $preview[] = [
                'date' => $date,
                'name' => $name,
                'note' => self::note($data),
                'already_exists' => $this->exists($date, $state)
            ];
        }

        usort($preview, function($a, $b) {
            return strcmp($a['date'], $b['date']);
        });

        return $this->ok([
            'year' => (int)$year,
            'state' => $state,
            'holidays' => $preview,
            'count_total' => count($preview),
            'count_new' => count(array_filter($preview, fn($f) => !$f['already_exists']))
        ]);
    }
}
