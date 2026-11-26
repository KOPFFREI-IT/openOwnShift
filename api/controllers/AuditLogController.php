<?php
/**
 * AuditLogController: access to the audit log (admin only): paginated list,
 * statistics, CSV export and controlled purging of old entries.
 */
class AuditLogController extends BaseController {

    /** Maximum number of entries in the CSV export (the newest) */
    private const EXPORT_LIMIT = 10000;

    /**
     * Filters from the request, the same for list and export:
     * action, entity_type, user_id, search (user, object, action),
     * date_from and date_to (YYYY-MM-DD, local time; stored as UTC)
     *
     * @return array{0: string, 1: list<string>} WHERE clause (possibly empty) and values
     */
    private function filter(): array {
        $query = $this->query();
        $text = function (string $name) use ($query): ?string {
            $value = $query->stringOrNull($name);
            return $value === '' ? null : $value;
        };
        $where = [];
        $values = [];
        foreach (['action' => 'a.action', 'entity_type' => 'a.entity_type', 'user_id' => 'a.user_id'] as $name => $column) {
            if (($value = $text($name)) !== null) {
                $where[] = "$column = ?";
                $values[] = $value;
            }
        }
        if (($search = $text('search')) !== null) {
            $where[] = "(a.username LIKE ? OR a.entity_name LIKE ? OR a.action LIKE ?)";
            array_push($values, "%$search%", "%$search%", "%$search%");
        }
        // A local day from 00:00 to before 00:00 of the next day, as UTC
        foreach (['date_from' => ['>=', ''], 'date_to' => ['<', ' +1 day']] as $name => [$operator, $offset]) {
            if (($date = $query->date($name)) === null) {
                continue;
            }
            $where[] = "a.timestamp $operator ?";
            $values[] = gmdate('Y-m-d H:i:s', strtotime($date . ' 00:00:00' . $offset));
        }
        return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $values];
    }

    /**
     * Filters sent along, for the audit entry of the export (already validated in filter())
     *
     * @return array<string, string>
     */
    private function filterValues(): array {
        $values = [];
        foreach (['action', 'entity_type', 'user_id', 'search', 'date_from', 'date_to'] as $name) {
            if (($value = $this->query()->stringOrNull($name)) !== null) {
                $values[$name] = $value;
            }
        }
        return $values;
    }

    /**
     * GET /admin/audit-log
     * Paginated entries (page, per_page up to 200, filters see filter())
     */
    public function list($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $page = max(1, $this->query()->int('page', 1));
        $perPage = min(200, max(1, $this->query()->int('per_page', 50)));
        [$whereClause, $bindings] = $this->filter();

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM audit_log a {$whereClause}");
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();

        $stmt = $this->db->prepare("
            SELECT a.id, a.user_id, a.username, a.action, a.entity_type,
                   a.entity_id, a.entity_name, a.old_data, a.new_data,
                   a.ip_address, a.timestamp
            FROM audit_log a
            {$whereClause}
            ORDER BY a.timestamp DESC, a.id DESC
            LIMIT ? OFFSET ?
        ");
        $stmt->execute(array_merge($bindings, [$perPage, ($page - 1) * $perPage]));
        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Decode the stored JSON for display
        foreach ($entries as &$entry) {
            foreach (['old_data', 'new_data'] as $field) {
                if ($entry[$field]) {
                    $entry[$field] = json_decode($entry[$field], true) ?? $entry[$field];
                }
            }
        }
        unset($entry);

        return $this->ok([
            'items' => $entries,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => (int)ceil($total / $perPage),
                'export_limit' => self::EXPORT_LIMIT,
            ]
        ]);
    }

    /** GET /admin/audit-log/stats */
    public function getStats($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $totalStmt = $this->db->query("SELECT COUNT(*) as total FROM audit_log");
        $total = (int)$totalStmt->fetch(PDO::FETCH_ASSOC)['total'];

        // timestamp is UTC: from midnight local time
        $todayStmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM audit_log WHERE timestamp >= ?");
        $todayStmt->execute([gmdate('Y-m-d H:i:s', strtotime('today'))]);
        $today = (int)$todayStmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        $weekStmt = $this->db->query("SELECT COUNT(*) as cnt FROM audit_log WHERE timestamp >= datetime('now', '-7 days')");
        $week = (int)$weekStmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        $monthStmt = $this->db->query("SELECT COUNT(*) as cnt FROM audit_log WHERE timestamp >= datetime('now', '-30 days')");
        $month = (int)$monthStmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        $oldestStmt = $this->db->query("SELECT MIN(timestamp) as oldest FROM audit_log");
        $oldest = $oldestStmt->fetch(PDO::FETCH_ASSOC)['oldest'];

        $actionsStmt = $this->db->query("
            SELECT action, COUNT(*) as cnt
            FROM audit_log
            GROUP BY action
            ORDER BY cnt DESC
            LIMIT 10
        ");
        $topActions = $actionsStmt->fetchAll(PDO::FETCH_ASSOC);

        $usersStmt = $this->db->query("
            SELECT username, COUNT(*) as cnt
            FROM audit_log
            WHERE username IS NOT NULL
            GROUP BY username
            ORDER BY cnt DESC
            LIMIT 10
        ");
        $topUsers = $usersStmt->fetchAll(PDO::FETCH_ASSOC);

        // Values for the filters
        $entityTypesStmt = $this->db->query("SELECT DISTINCT entity_type FROM audit_log ORDER BY entity_type");
        $entityTypes = $entityTypesStmt->fetchAll(PDO::FETCH_COLUMN);

        $actionTypesStmt = $this->db->query("SELECT DISTINCT action FROM audit_log ORDER BY action");
        $actionTypes = $actionTypesStmt->fetchAll(PDO::FETCH_COLUMN);

        $retentionMonths = AuditService::retentionMonths($this->db);

        return $this->ok([
            'total' => $total,
            'today' => $today,
            'last_7_days' => $week,
            'last_30_days' => $month,
            'oldest_entry' => $oldest,
            'top_actions' => $topActions,
            'top_users' => $topUsers,
            'available_entity_types' => $entityTypes,
            'available_actions' => $actionTypes,
            'retention_months' => $retentionMonths
        ]);
    }

    /**
     * GET /admin/audit-log/export
     * CSV export with the same filters as the list, at most the newest
     * EXPORT_LIMIT entries. Truncated exports say so in the last line and in
     * the header X-Export-Total.
     */
    public function export($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);
        [$whereClause, $bindings] = $this->filter();

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM audit_log a {$whereClause}");
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();

        $stmt = $this->db->prepare("
            SELECT a.id, a.timestamp, a.username, a.action, a.entity_type, a.entity_id, a.entity_name, a.ip_address
            FROM audit_log a
            {$whereClause}
            ORDER BY a.timestamp DESC, a.id DESC
            LIMIT " . self::EXPORT_LIMIT
        );
        $stmt->execute($bindings);
        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->auditLog('audit_log_export', 'audit_log', null, t('audit.export_entries', ['count' => count($entries)]), null,
            ['filter' => $this->filterValues(), 'total' => $total]);

        return ApiResponse::content(self::csv($entries, $total), [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="audit-log_' . date('Y-m-d_H-i-s') . '.csv"',
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Export-Total' => (string)$total,
        ]);
    }

    /**
     * CSV of the audit log with BOM (so Excel detects UTF-8). Times in local
     * time as in the interface; they are stored as UTC.
     *
     * @param list<array<string, mixed>> $entries
     * @param int $total number of matching entries (more than exported: note at the end)
     */
    private static function csv(array $entries, int $total = 0): string {
        $csv = "\xEF\xBB\xBF" . t('audit.csv_header') . "\n";
        foreach ($entries as $entry) {
            $csv .= implode(';', [
                $entry['id'],
                local_time_from_utc((string)$entry['timestamp']),
                csv_cell($entry['username'] ?? ''),
                csv_cell($entry['action']),
                csv_cell($entry['entity_type']),
                csv_cell($entry['entity_id'] ?? ''),
                csv_cell($entry['entity_name'] ?? ''),
                csv_cell($entry['ip_address'] ?? '')
            ]) . "\n";
        }
        if ($total > count($entries)) {
            $csv .= csv_cell(t('audit.csv_truncated', ['count' => count($entries), 'total' => $total])) . "\n";
        }
        return $csv;
    }

    /**
     * POST /admin/audit-log/purge { "older_than_months": 36, "confirm": true }
     * Deletes old entries; audit_log_purge entries are never deleted.
     * Without confirm only a preview.
     */
    public function purge($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $olderThanMonths = $this->body()->int('older_than_months', 0);
        $confirm = $this->body()->bool('confirm');

        if ($olderThanMonths < 6) {
            $this->fail(t('audit.retention_too_short'), 400);
        }

        if (!$confirm) {
            // Preview: how many entries would be affected (cutoff as in AuditService::purge)
            $cutoffDate = date('Y-m-d H:i:s', strtotime("-{$olderThanMonths} months"));
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as cnt FROM audit_log
                WHERE timestamp < ? AND action != 'audit_log_purge'
            ");
            $stmt->execute([$cutoffDate]);
            $count = (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];

            return $this->ok([
                'preview' => true,
                'affected_count' => $count,
                'cutoff_date' => $cutoffDate,
                'older_than_months' => $olderThanMonths
            ]);
        }

        $result = AuditService::purge($this->db, $user, $olderThanMonths);

        return $this->ok([
            'deleted_count' => $result['deleted_count'],
            'cutoff_date' => $result['cutoff_date'],
        ]);
    }

    /** GET /admin/audit-log/retention */
    public function getRetention($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        return $this->ok([
            'retention_months' => AuditService::retentionMonths($this->db),
            'active' => AuditService::isEnabled($this->db),
        ]);
    }

    /** PUT /admin/audit-log/retention */
    public function updateRetention($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $months = $this->body()->int('retention_months', AuditService::retentionMonths($this->db));
        if ($months < 6) {
            $this->fail(t('audit.retention_too_short'), 400);
        }
        // Without a value the switch stays as it is
        $active = $this->body()->bool('active', AuditService::isEnabled($this->db));

        $logChange = fn() => $this->auditLog('audit_retention_update', 'settings', 'audit_log_retention_months',
            t('audit.retention_settings'), null, ['retention_months' => $months, 'active' => $active]);
        // Switching off is logged before saving, otherwise afterwards
        if (!$active) {
            $logChange();
        }
        $this->saveSettings('general', ['audit_log_retention_months' => $months, 'audit_log_enabled' => $active]);
        if ($active) {
            $logChange();
        }

        return $this->ok(['retention_months' => $months, 'active' => $active]);
    }
}
