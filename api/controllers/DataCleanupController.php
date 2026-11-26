<?php
/**
 * Data cleanup: preview, export and delete old schedules, absences,
 * allowances, messages and the change log of week releases.
 *
 * - The audit log is managed by AuditLogController and never deleted here.
 * - Master data (employees, areas, accounts) and settings stay.
 * - Every cleanup and every export is written to the audit log.
 *
 * Admins only.
 */
class DataCleanupController extends BaseController {

    /**
     * Categories that can be cleaned up. Per table, "where" (with the table
     * name before the columns) selects the rows that counting, deleting and
     * exporting all use; "cutoff" says what fills the placeholders:
     * - date: cutoff date (Monday of its week, local time)
     * - year_week: ISO year and week of the cutoff date (year < ?1 OR year = ?1 AND week < ?2)
     * - year: calendar year of the cutoff date (the same boundary up to which
     *   the carry-over is frozen before deleting)
     * - none: no placeholders (orphaned rows)
     * Tables with "export" provide their rows as CSV before deleting.
     */
    private const CATEGORIES = [
        'schedule' => [
            'label' => 'cleanup.schedule_label',
            'description' => 'cleanup.schedule_description',
            'tables' => [
                [
                    'table' => 'assignments',
                    'where' => 'assignments.date < ?',
                    'cutoff' => 'date',
                    'export' => [
                        'columns' => 'assignments.*, m.name AS employee_name, ws.name AS shift_name',
                        'joins' => 'LEFT JOIN employees m ON assignments.employee_id = m.id LEFT JOIN shifts ws ON assignments.shift_id = ws.id',
                        'order' => 'assignments.date, assignments.as_lead DESC',
                        'header' => 'cleanup.schedule_csv_header',
                        'fields' => ['id', 'year', 'week', 'employee_id', 'employee_name', 'shift_id', 'shift_name', 'date', 'as_lead'],
                    ],
                ],
                [
                    'table' => 'shifts',
                    'where' => '(shifts.year < ?1 OR (shifts.year = ?1 AND shifts.week < ?2))',
                    'cutoff' => 'year_week',
                ],
            ],
        ],
        'absences' => [
            'label' => 'cleanup.absences_label',
            'description' => 'cleanup.absences_description',
            'tables' => [
                [
                    'table' => 'absences',
                    'where' => 'absences.end_date < ?',
                    'cutoff' => 'date',
                    'export' => [
                        'columns' => 'absences.*, m.name AS employee_name, t.name AS type_name',
                        'joins' => 'LEFT JOIN employees m ON absences.employee_id = m.id LEFT JOIN absence_types t ON absences.type_id = t.id',
                        'order' => 'absences.start_date',
                        'header' => 'cleanup.absences_csv_header',
                        'fields' => ['id', 'employee_id', 'employee_name', 'type_name', 'start_date', 'end_date', 'status', 'note'],
                    ],
                ],
            ],
        ],
        'allowances' => [
            'label' => 'cleanup.allowances_label',
            'description' => 'cleanup.allowances_description',
            'tables' => [
                [
                    'table' => 'leave_allowances',
                    'where' => 'leave_allowances.year < ?',
                    'cutoff' => 'year',
                    'export' => [
                        'columns' => 'leave_allowances.*, m.name AS employee_name',
                        'joins' => 'LEFT JOIN employees m ON leave_allowances.employee_id = m.id',
                        'order' => 'leave_allowances.year, m.name',
                        'header' => 'cleanup.allowances_csv_header',
                        'fields' => ['id', 'employee_id', 'employee_name', 'absence_type_id', 'year', 'entitlement', 'carry_over', 'taken', 'planned'],
                        // taken and planned come from the absences, carry_over (unless set by hand) from the previous year
                        'with_usage' => true,
                    ],
                ],
            ],
        ],
        'messages' => [
            'label' => 'cleanup.messages_label',
            'description' => 'cleanup.messages_description',
            'tables' => [
                [
                    'table' => 'messages',
                    // An announcement without end date has no expiry: it stays while it is active
                    'where' => "messages.created_at < ?1 AND COALESCE(messages.pinned, 0) = 0
                             AND (REPLACE(messages.valid_until, 'T', ' ') < ?1
                                  OR (messages.valid_until IS NULL
                                      AND (messages.kind != 'announcement' OR COALESCE(messages.active, 1) = 0)))",
                    'cutoff' => 'date',
                    'export' => [
                        'columns' => 'messages.id, messages.kind, messages.title, messages.created_by, messages.created_at',
                        'joins' => '',
                        'order' => 'messages.created_at',
                        'header' => 'cleanup.messages_csv_header',
                        'fields' => ['id', 'kind', 'title', 'created_by', 'created_at'],
                    ],
                ],
                // Read markers of deleted messages
                [
                    'table' => 'message_reads',
                    'where' => 'message_reads.message_id NOT IN (SELECT id FROM messages)',
                    'cutoff' => 'none',
                ],
            ],
        ],
        'release_changes' => [
            'label' => 'cleanup.release_changes_label',
            'description' => 'cleanup.release_changes_description',
            'tables' => [
                [
                    'table' => 'schedule_changes',
                    'where' => 'schedule_changes.updated_at < ?',
                    'cutoff' => 'date',
                    'export' => [
                        'columns' => 'schedule_changes.id, schedule_changes.year, schedule_changes.week, schedule_changes.change_type, schedule_changes.updated_at',
                        'joins' => '',
                        'order' => 'schedule_changes.updated_at',
                        'header' => 'cleanup.release_changes_csv_header',
                        'fields' => ['id', 'year', 'week', 'change_type', 'updated_at'],
                    ],
                ],
            ],
        ],
    ];

    /**
     * Cutoff date for a period in months: the Monday of the week it falls in.
     * This way assignments (by date) and shifts (by week) end at the same
     * boundary; the week of the cutoff date stays complete.
     */
    private function getCutoffDate(int $months): string {
        return date('Y-m-d', strtotime('monday this week', strtotime("-{$months} months", $this->now())));
    }

    /** Current time (tests set a fixed date) */
    protected function now(): int {
        return time();
    }

    /**
     * First year that keeps its allowances: the calendar year of the cutoff
     * date. The carry-over into it is frozen before deleting, so the frozen
     * row is never deleted with the older ones.
     */
    private function cutoffYear(int $months): int {
        return (int)substr($this->getCutoffDate($months), 0, 4);
    }

    /**
     * Values for the placeholders of a table condition ("cutoff")
     *
     * @return list<int|string>
     */
    private function cutoffParams(array $tableDef, int $months): array {
        $monday = strtotime($this->getCutoffDate($months));
        return match ($tableDef['cutoff']) {
            // ISO year of the ISO week: 01.01.2027 is in week 53/2026
            'year_week' => [(int)date('o', $monday), (int)date('W', $monday)],
            'year' => [$this->cutoffYear($months)],
            'none' => [],
            default => [date('Y-m-d', $monday)],
        };
    }

    /** Number of rows a cleanup would delete from the table */
    private function countForTable(array $tableDef, int $months): int {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM {$tableDef['table']} WHERE {$tableDef['where']}");
        $stmt->execute($this->cutoffParams($tableDef, $months));
        return (int)$stmt->fetchColumn();
    }

    /** Deletes the affected rows of the table and returns their number */
    private function deleteForTable(array $tableDef, int $months): int {
        $stmt = $this->db->prepare("DELETE FROM {$tableDef['table']} WHERE {$tableDef['where']}");
        $stmt->execute($this->cutoffParams($tableDef, $months));
        return $stmt->rowCount();
    }

    /** Months from the request (6 to 600, otherwise 400; $default if missing) */
    private function monthsFromInput(Input $input, int $default): int {
        $months = $input->int('months');
        if ($months === null) {
            return $default;
        }
        if ($months < 6 || $months > 600) {
            $this->fail(t('cleanup.months_too_few'), 400);
        }
        return $months;
    }

    /**
     * GET /admin/data-cleanup/preview?months=24
     * Data that could be cleaned up per category (older than months)
     */
    public function preview($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $months = $this->monthsFromInput($this->query(), 24);
        $result = [];
        $totalCount = 0;

        foreach (self::CATEGORIES as $key => $category) {
            $categoryCount = 0;
            $tableDetails = [];
            foreach ($category['tables'] as $tableDef) {
                $count = $this->countForTable($tableDef, $months);
                $categoryCount += $count;
                $tableDetails[] = ['table' => $tableDef['table'], 'count' => $count];
            }
            $result[$key] = [
                'label' => t($category['label']),
                'description' => t($category['description']),
                'count' => $categoryCount,
                'tables' => $tableDetails,
            ];
            $totalCount += $categoryCount;
        }

        return $this->ok([
            'cutoff_date' => $this->getCutoffDate($months),
            'older_than_months' => $months,
            'total_count' => $totalCount,
            'categories' => $result,
        ]);
    }

    /**
     * POST /admin/data-cleanup/execute {"months": 24, "categories": ["schedule"], "confirm": true}
     * Deletes the data of the selected categories older than months
     */
    public function execute($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $input = $this->body();
        $months = $this->monthsFromInput($input, 0);
        $selectedCategories = $input->stringList('categories');
        if ($selectedCategories === []) {
            $this->fail(t('cleanup.categories_required'), 400);
        }
        if ($months === 0) {
            $this->fail(t('cleanup.months_too_few'), 400);
        }
        $unknown = array_diff($selectedCategories, array_keys(self::CATEGORIES));
        if ($unknown) {
            $this->fail(t('cleanup.category_unknown', ['categories' => implode(', ', $unknown)]), 400);
        }
        if (!$input->bool('confirm')) {
            $this->fail(t('cleanup.confirm_required'), 400);
        }

        $cutoffDate = $this->getCutoffDate($months);
        $results = [];
        $totalDeleted = 0;

        $this->transaction(function () use ($selectedCategories, $cutoffDate, $months, &$results, &$totalDeleted) {
            // The carry-over into the first remaining year follows from older data: keep it as a fixed value
            if (array_intersect($selectedCategories, ['schedule', 'absences', 'allowances'])) {
                (new LeaveAllowanceService($this->db))->freezeCarryOver($this->cutoffYear($months));
            }
            // Taken days of deleted absences stay in the leave account (archive)
            if (in_array('absences', $selectedCategories, true)) {
                $old = $this->db->prepare("SELECT * FROM absences WHERE end_date < ?");
                $old->execute([$cutoffDate]);
                (new LeaveAllowanceService($this->db))->archive($old->fetchAll(PDO::FETCH_ASSOC), $this->cutoffYear($months));
            }
            foreach (array_unique($selectedCategories) as $catKey) {
                $category = self::CATEGORIES[$catKey];
                $categoryDeleted = 0;
                foreach ($category['tables'] as $tableDef) {
                    $categoryDeleted += $this->deleteForTable($tableDef, $months);
                }
                $results[$catKey] = ['label' => t($category['label']), 'deleted' => $categoryDeleted];
                $totalDeleted += $categoryDeleted;
            }
        });
        $this->auditLog('data_cleanup_execute', 'system', null,
            t('audit.cleanup_done', ['count' => $totalDeleted, 'months' => $months]), null, [
                'months' => $months,
                'cutoff_date' => $cutoffDate,
                'total_deleted' => $totalDeleted,
                'categories' => $results,
            ]);

        // Free disk space; if this fails, the cleanup has still happened
        try {
            $this->db->exec('VACUUM');
        } catch (PDOException $e) {
            error_log("VACUUM after data cleanup failed: " . $e->getMessage());
        }

        return $this->ok([
            'total_deleted' => $totalDeleted,
            'cutoff_date' => $cutoffDate,
            'older_than_months' => $months,
            'categories' => $results,
        ]);
    }

    /**
     * GET /admin/data-cleanup/export?months=24&category=schedule
     * The rows a cleanup of the category would delete, as CSV
     */
    public function export($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $months = $this->monthsFromInput($this->query(), 24);
        $categoryKey = $this->query()->string('category');
        if (!isset(self::CATEGORIES[$categoryKey])) {
            $this->fail(t('cleanup.category_invalid'), 400);
        }
        $category = self::CATEGORIES[$categoryKey];

        $this->auditLog('data_cleanup_export', 'system', null, t('audit.cleanup_export', ['category' => t($category['label']), 'months' => $months]));

        // BOM so Excel detects UTF-8; each category has exactly one exported table
        $csv = "\xEF\xBB\xBF";
        foreach ($category['tables'] as $tableDef) {
            if (empty($tableDef['export'])) {
                continue;
            }
            $csv .= t($tableDef['export']['header']) . "\n";
            foreach ($this->exportRows($tableDef, $months) as $row) {
                $csv .= implode(';', array_map(fn($field) => csv_cell($row[$field] ?? ''), $tableDef['export']['fields'])) . "\n";
            }
        }
        return ApiResponse::content($csv, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="datenbereinigung_' . $categoryKey . '_' . date('Y-m-d_H-i-s') . '.csv"',
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * Rows of a table the data cleanup would delete (same condition as when
     * deleting), for the CSV export
     *
     * @return list<array<string, mixed>>
     */
    private function exportRows(array $tableDef, int $months): array {
        $export = $tableDef['export'];
        $stmt = $this->db->prepare("
            SELECT {$export['columns']} FROM {$tableDef['table']} {$export['joins']}
            WHERE {$tableDef['where']}
            ORDER BY {$export['order']}
        ");
        $stmt->execute($this->cutoffParams($tableDef, $months));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($export['with_usage'])) {
            return $rows;
        }
        $service = new LeaveAllowanceService($this->db);
        return $service->withUsage($service->withCarryOver($rows));
    }

    /**
     * GET /admin/data-cleanup/stats: database size and age of the data
     */
    public function stats($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $stats = [];

        $dbPath = $this->databaseFile() ?: realpath(__DIR__ . '/../../data/dienstplan.db');
        $stats['db_size_bytes'] = $dbPath && file_exists($dbPath) ? filesize($dbPath) : null;
        $stats['db_size_human'] = $stats['db_size_bytes'] ? $this->formatBytes($stats['db_size_bytes']) : t('cleanup.size_unknown');

        $stmt = $this->db->query("SELECT MIN(date) as oldest FROM assignments");
        $stats['oldest_assignment'] = $stmt->fetch(PDO::FETCH_ASSOC)['oldest'];

        $stmt = $this->db->query("SELECT MIN(start_date) as oldest FROM absences");
        $stats['oldest_absence'] = $stmt->fetch(PDO::FETCH_ASSOC)['oldest'];

        $tableCounts = [];
        $countableTables = [
            'assignments',
            'shifts', 'absences', 'messages',
            'user_sessions', 'password_reset_tokens', 'export_tokens',
            'audit_log',
        ];
        foreach ($countableTables as $table) {
            $stmt = $this->db->query("SELECT COUNT(*) as cnt FROM {$table}");
            $tableCounts[$table] = (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];
        }
        $stats['table_counts'] = $tableCounts;

        $stats['retention_months'] = $this->getDataRetentionMonths();

        $stmt = $this->db->query("
            SELECT timestamp, new_data FROM audit_log 
            WHERE action = 'data_cleanup_execute' 
            ORDER BY timestamp DESC LIMIT 1
        ");
        $lastCleanup = $stmt->fetch(PDO::FETCH_ASSOC);
        $stats['last_cleanup'] = $lastCleanup ? $lastCleanup['timestamp'] : null;
        if ($lastCleanup && $lastCleanup['new_data']) {
            $data = json_decode($lastCleanup['new_data'], true);
            $stats['last_cleanup_deleted'] = $data['total_deleted'] ?? null;
        }

        // Reminder: is there data older than the configured retention?
        $retentionMonths = $stats['retention_months'];
        $cutoffDate = $this->getCutoffDate($retentionMonths);
        $oldDataCount = 0;
        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM assignments WHERE date < ?");
        $stmt->execute([$cutoffDate]);
        $oldDataCount += (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM absences WHERE end_date < ?");
        $stmt->execute([$cutoffDate]);
        $oldDataCount += (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];
        $stats['cleanup_recommended'] = $oldDataCount > 0;
        $stats['old_data_count'] = $oldDataCount;

        return $this->ok($stats);
    }

    /** GET /admin/data-cleanup/retention */
    public function getRetention($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $months = $this->getDataRetentionMonths();
        return $this->ok(['retention_months' => $months]);
    }

    /** PUT /admin/data-cleanup/retention { "retention_months": 24 } */
    public function updateRetention($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $months = $this->body()->int('retention_months', 24);
        if ($months < 6) {
            $this->fail(t('cleanup.retention_too_short'), 400);
        }
        if ($months > 120) {
            $this->fail(t('cleanup.retention_too_long'), 400);
        }

        $this->saveSettings('general', ['data_retention_months' => $months]);

        $this->auditLog('data_retention_update', 'settings', 'data_retention_months', t('audit.data_retention'), null, ['retention_months' => $months]);

        return $this->ok(['retention_months' => $months]);
    }

    /**
     * GET /admin/data-cleanup/check
     * Is there old data that should be cleaned up? Drives the reminder banner;
     * deliberately minimal because it is called on every login.
     */
    public function check($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $retentionMonths = $this->getDataRetentionMonths();

        $cutoffDate = $this->getCutoffDate($retentionMonths);
        $oldDataCount = 0;

        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM assignments WHERE date < ?");
        $stmt->execute([$cutoffDate]);
        $oldDataCount += (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM absences WHERE end_date < ?");
        $stmt->execute([$cutoffDate]);
        $oldDataCount += (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        return $this->ok([
            'cleanup_needed' => $oldDataCount > 0,
            'old_data_count' => $oldDataCount,
            'retention_months' => $retentionMonths,
            'cutoff_date' => $cutoffDate,
        ]);
    }

    private function getDataRetentionMonths(): int {
        return (int)Settings::get($this->db, 'general', 'data_retention_months');
    }

    private function formatBytes(int $bytes): string {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2) . ' GB';
        } elseif ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        } elseif ($bytes >= 1024) {
            return number_format($bytes / 1024, 2) . ' KB';
        }
        return $bytes . ' Bytes';
    }
}
