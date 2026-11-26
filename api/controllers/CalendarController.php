<?php
/**
 * Calendar subscription (ICS) for employees: personal tokens, feed output and
 * the settings deciding what the feed contains.
 */
class CalendarController extends BaseController {

    /**
     * GET /settings/portal
     */
    public function getSettings($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $settings = (new CalendarService($this->db))->settings();

        return $this->ok($settings);
    }

    /**
     * PUT /settings/portal
     */
    public function updateSettings($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $saved = $this->saveSettings('portal', $this->input);
        $this->auditLog('settings_portal_update', 'settings', 'portal', t('audit.calendar_settings'), null, $saved);
        return $this->ok();
    }

    /**
     * GET /admin/calendar-tokens
     * Token overview of all active employees for admins
     */
    public function getAdminTokens($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);
        $stmt = $this->db->query("
            SELECT 
                m.id as employee_id,
                m.name as employee_name,
                m.calendar_feed_allowed,
                mct.id as token_id,
                mct.created_at,
                mct.last_access,
                mct.active as token_active
            FROM employees m
            LEFT JOIN calendar_tokens mct ON m.id = mct.employee_id AND mct.active = 1
            WHERE m.active = 1
            ORDER BY m.name
        ");

        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Employee ID from the route and the employee's name, 404 if there is no such employee */
    private function employeeName(array $params): array {
        $employeeId = (string)($params['employee_id'] ?? '');
        $stmt = $this->db->prepare("SELECT name FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            $this->fail(t('common.employee_not_found'), 404);
        }
        return [$employeeId, (string)$name];
    }

    /**
     * POST /admin/calendar-tokens/{employee_id}/revoke
     */
    public function revokeToken($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);
        [$employeeId, $name] = $this->employeeName($params);

        $this->db->prepare("UPDATE calendar_tokens SET active = 0 WHERE employee_id = ?")->execute([$employeeId]);
        $this->auditLog('calendar_token_revoke', 'calendar', $employeeId, $name);

        return $this->ok();
    }

    /**
     * PUT /admin/calendar-tokens/{employee_id}/toggle-access
     * Allows or blocks an employee's calendar subscription ({"allowed": true|false},
     * toggles without a value)
     */
    public function toggleEmployeeAccess($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);
        [$employeeId, $name] = $this->employeeName($params);

        if ($this->body()->given('allowed')) {
            // An explicit null is not a toggle but an invalid value
            if ($this->body()->raw('allowed') === null) {
                $this->fail(t('common.value_invalid', ['field' => 'allowed']), 400, null, ['field' => 'allowed']);
            }
            $allowed = $this->body()->bool('allowed');
        } else {
            $stmt = $this->db->prepare("SELECT calendar_feed_allowed FROM employees WHERE id = ?");
            $stmt->execute([$employeeId]);
            $allowed = !$stmt->fetchColumn();
        }

        $this->db->prepare("UPDATE employees SET calendar_feed_allowed = ? WHERE id = ?")->execute([(int)$allowed, $employeeId]);
        $this->auditLog('calendar_access_update', 'calendar', $employeeId, $name, null, ['allowed' => $allowed]);
        return $this->ok(['allowed' => $allowed]);
    }

    /** Employee of the logged-in user whose calendar subscription is allowed, else 400/403 */
    private function requireFeedAllowed(array $user): string {
        $employeeId = $user['employee_id'] ?? null;
        if (!$employeeId) {
            $this->fail(t('calendar.no_employee'), 400);
        }
        $stmt = $this->db->prepare("SELECT calendar_feed_allowed FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        if (!$stmt->fetchColumn()) {
            $this->fail(t('calendar.subscription_disabled'), 403);
        }
        return (string)$employeeId;
    }

    /**
     * GET /portal/calendar-token
     * Whether the logged-in employee has an active subscription address. The
     * address itself is only shown when it is created.
     */
    public function getEmployeeTokenStatus($params = []): ApiResponse {
        $employeeId = $this->requireFeedAllowed($this->requireAuth());
        $stmt = $this->db->prepare("SELECT created_at, last_access FROM calendar_tokens WHERE employee_id = ? AND active = 1");
        $stmt->execute([$employeeId]);
        $active = $stmt->fetch(PDO::FETCH_ASSOC);
        return $this->ok([
            'active' => $active !== false,
            'created_at' => $active['created_at'] ?? null,
            'last_access' => $active['last_access'] ?? null,
        ]);
    }

    /**
     * POST /portal/calendar-token
     * New subscription address for the logged-in employee; a previous one stops
     * working. Only the hash of the token is stored, so the address is in this
     * answer and nowhere else.
     */
    public function createEmployeeToken($params = []): ApiResponse {
        $employeeId = $this->requireFeedAllowed($this->requireAuth());

        $token = bin2hex(random_bytes(32));
        $this->transaction(function () use ($employeeId, $token) {
            $this->db->prepare("UPDATE calendar_tokens SET active = 0 WHERE employee_id = ?")->execute([$employeeId]);
            $this->db->prepare("INSERT INTO calendar_tokens (employee_id, token) VALUES (?, ?)")
                ->execute([$employeeId, Auth::tokenHash($token)]);
        });

        // Calendar apps send no headers, so the token stays in the feed path
        $url = Auth::urlFromRequest() . '/api.php/calendar/' . $token . '.ics';

        return $this->ok([
            'url' => $url,
            'webcal_url' => str_replace(['http://', 'https://'], 'webcal://', $url)
        ]);
    }

    /**
     * Employee of a valid calendar subscription, otherwise null: token active,
     * subscription allowed, employee active and their account (if any) not disabled.
     */
    private function feedEmployee(string $token): ?string {
        if (strlen($token) !== 64) {
            return null;
        }
        $stmt = $this->db->prepare("
            SELECT mct.employee_id
            FROM calendar_tokens mct
            JOIN employees m ON mct.employee_id = m.id
            WHERE mct.token = ? AND mct.active = 1 AND m.active = 1 AND m.calendar_feed_allowed = 1
              AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id = m.id AND u.active = 0)
        ");
        $stmt->execute([Auth::tokenHash($token)]);
        $employeeId = $stmt->fetchColumn();
        return $employeeId === false ? null : (string)$employeeId;
    }

    /**
     * GET /calendar/{token}.ics
     * Public ICS feed (protected by the token)
     */
    public function getICSFeed($params = []): ApiResponse {
        $token = $params['token'] ?? null;

        // Strip the .ics suffix if present
        if ($token && substr($token, -4) === '.ics') {
            $token = substr($token, 0, -4);
        }

        $employeeId = $this->feedEmployee((string)$token);
        if ($employeeId === null) {
            return ApiResponse::content(t('calendar.not_found'), [], 404);
        }

        $stmt = $this->db->prepare("UPDATE calendar_tokens SET last_access = CURRENT_TIMESTAMP WHERE token = ?");
        $stmt->execute([Auth::tokenHash((string)$token)]);

        $calendar = (new CalendarService($this->db))->feed($employeeId);
        return ApiResponse::content((string)$calendar?->text(), [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="dienstplan.ics"',
            'Cache-Control' => 'no-cache, must-revalidate',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
