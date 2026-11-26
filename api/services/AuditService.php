<?php
/**
 * Writes security-relevant actions to the table audit_log. Never throws:
 * logging must never block the actual action.
 */
class AuditService {
    
    /**
     * Writes an audit log entry
     *
     * @param PDO $db
     * @param array|null $user authenticated user (null on a failed login)
     * @param string $action e.g. 'login_success', 'user_create', 'settings_general_update'
     * @param string $entityType e.g. 'user', 'employee', 'settings', 'area'
     * @param string|null $entityId ID of the affected entity
     * @param string|null $entityName readable name of the entity
     * @param mixed $oldData previous state (stored as JSON)
     * @param mixed $newData new state (stored as JSON)
     * @return bool success
     */
    public static function log(
        PDO $db,
        ?array $user,
        string $action,
        string $entityType,
        ?string $entityId = null,
        ?string $entityName = null,
        $oldData = null,
        $newData = null
    ): bool {
        // The retention period also applies while logging is switched off:
        // entries written before must still expire
        try {
            self::purgeIfDue($db);
        } catch (\Exception $e) {
            error_log("AuditService purge error: " . $e->getMessage());
        }
        try {
            if (!self::isEnabled($db)) {
                return false;
            }

            $userId = $user['id'] ?? null;
            $username = $user['username'] ?? ($user['name'] ?? 'system');
            
            // Only REMOTE_ADDR (trustworthy). X-Forwarded-For is NOT used: without
            // validating a trusted proxy the client can forge the header (IP
            // spoofing in the audit trail).
            $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null;
            
            $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
            
            // Arrays and objects as JSON
            $oldDataJson = $oldData !== null ? (is_string($oldData) ? $oldData : json_encode($oldData, JSON_UNESCAPED_UNICODE)) : null;
            $newDataJson = $newData !== null ? (is_string($newData) ? $newData : json_encode($newData, JSON_UNESCAPED_UNICODE)) : null;
            
            // Remove sensitive data
            $oldDataJson = self::sanitizeData($oldDataJson);
            $newDataJson = self::sanitizeData($newDataJson);
            
            $stmt = $db->prepare("
                INSERT INTO audit_log (user_id, username, action, entity_type, entity_id, entity_name, old_data, new_data, ip_address, user_agent)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            
            $stmt->execute([
                $userId,
                $username,
                $action,
                $entityType,
                $entityId,
                $entityName,
                $oldDataJson,
                $newDataJson,
                $ipAddress,
                $userAgent
            ]);

            return true;
        } catch (PDOException $e) {
            // Audit log errors must never block the actual action
            error_log("AuditService::log() error: " . $e->getMessage());
            return false;
        } catch (\Exception $e) {
            error_log("AuditService::log() error: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Whether audit logging is enabled
     */
    public static function isEnabled(PDO $db): bool {
        try {
            return Settings::enabled($db, 'general', 'audit_log_enabled');
        } catch (PDOException $e) {
            return true; // when in doubt, log
        }
    }

    /** Retention period of the audit log in months (default 36) */
    public static function retentionMonths(PDO $db): int {
        return (int)Settings::get($db, 'general', 'audit_log_retention_months');
    }

    /**
     * Enforces the retention period: once a day (on the first call of log(),
     * whether logging is switched on or not) older entries are deleted. The
     * deletion is logged as a system entry while logging is switched on.
     */
    private static function purgeIfDue(PDO $db): void {
        $today = date('Y-m-d');
        if (Settings::get($db, 'general', 'audit_log_purged_on') === $today) {
            return;
        }
        // Set the date first: purge() writes an entry itself
        Settings::save($db, 'general', ['audit_log_purged_on' => $today]);
        self::purge($db, ['id' => null, 'username' => 'system'], self::retentionMonths($db));
    }

    /**
     * Masks sensitive fields in JSON data
     */
    private static function sanitizeData(?string $jsonData): ?string {
        if ($jsonData === null) {
            return null;
        }
        
        $sensitiveFields = ['password', 'password_hash', 'token', 'secret', 'two_factor_secret', 'backup_codes'];
        
        $data = json_decode($jsonData, true);
        if (!is_array($data)) {
            return $jsonData; // not a JSON array, unchanged
        }
        
        foreach ($sensitiveFields as $field) {
            if (isset($data[$field])) {
                $data[$field] = '***REDACTED***';
            }
        }
        
        return json_encode($data, JSON_UNESCAPED_UNICODE);
    }
    
    /**
     * Deletes old audit log entries.
     *
     * audit_log_purge entries are NEVER deleted; the purge itself is logged
     * BEFORE deleting.
     *
     * @param PDO $db
     * @param array $user the admin running it
     * @param int $olderThanMonths entries older than this many months
     * @return array ['deleted_count' => int, 'cutoff_date' => string]
     */
    public static function purge(PDO $db, array $user, int $olderThanMonths): array {
        $cutoffDate = date('Y-m-d H:i:s', strtotime("-{$olderThanMonths} months"));
        
        // Count the affected entries first
        $countStmt = $db->prepare("
            SELECT COUNT(*) as cnt FROM audit_log 
            WHERE timestamp < ? AND action != 'audit_log_purge'
        ");
        $countStmt->execute([$cutoffDate]);
        $count = (int)$countStmt->fetch(PDO::FETCH_ASSOC)['cnt'];
        
        if ($count === 0) {
            return ['deleted_count' => 0, 'cutoff_date' => $cutoffDate];
        }
        
        // Log the purge FIRST (before deleting)
        self::log(
            $db,
            $user,
            'audit_log_purge',
            'audit_log',
            null,
            t('audit.purge_entries', ['count' => $count, 'date' => date('d.m.Y', strtotime($cutoffDate))]),
            ['deleted_count' => $count, 'cutoff_date' => $cutoffDate, 'older_than_months' => $olderThanMonths],
            null
        );
        
        // Delete old entries (NOT the audit_log_purge entries)

        $deleteStmt = $db->prepare("
            DELETE FROM audit_log 
            WHERE timestamp < ? AND action != 'audit_log_purge'
        ");
        $deleteStmt->execute([$cutoffDate]);
        
        return ['deleted_count' => $count, 'cutoff_date' => $cutoffDate];
    }

    /**
     * Logs a decision about absences or allowances of an employee. If it
     * concerns the employee the editor is linked to, the action ends in
     * "_self" (self-approval, highlighted in the audit log). The employee id
     * is part of the data so that anonymisation finds the entry.
     */
    public static function logForEmployee(
        PDO $db,
        array $user,
        string $action,
        string $entityType,
        ?string $entityId,
        string $employeeId,
        array $data = []
    ): void {
        if (!empty($user['employee_id']) && (string)$user['employee_id'] === $employeeId) {
            $action .= '_self';
        }
        $stmt = $db->prepare("SELECT name FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $name = $stmt->fetchColumn();
        self::log($db, $user, $action, $entityType, $entityId, $name === false ? $employeeId : (string)$name, null,
            ['employee_id' => $employeeId] + $data);
    }

    /**
     * One entry for an action on a whole week (deleting its shifts, release,
     * export, mails to everyone): the week as ISO notation ("2026-W47") and only
     * counts and IDs in the data, never names or e-mail addresses.
     *
     * @param array<string, mixed> $data e.g. ['shifts' => 12] or ['areas' => 2, 'emails_sent' => 5]
     */
    public static function logWeek(PDO $db, ?array $user, string $action, string $entityType, int $year, int $week, array $data = []): void {
        self::log($db, $user, $action, $entityType, null, sprintf('%04d-W%02d', $year, $week), null,
            ['year' => $year, 'week' => $week] + $data);
    }
}
