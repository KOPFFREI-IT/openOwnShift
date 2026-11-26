<?php
/**
 * Info display for screens on site: login by PIN, token or user account and
 * retrieval of the display data (see DisplayDataService).
 */
class DisplayController extends BaseController {
    private DisplayDataService $data;

    public function __construct(?PDO $db = null, ?Auth $auth = null) {
        parent::__construct($db, $auth);
        $this->data = new DisplayDataService($this->db);
    }

    /**
     * Display settings without security-relevant keys.
     *
     * getAllConfig() contains pin and allowed_ips in plain text. They must NEVER
     * reach a display session (neither in /display/data nor in the auth
     * responses), otherwise any session, or anyone with a display URL, could
     * read the PIN and the IP allowlist and bypass the PIN login. Sensitive keys
     * only in the admin context.
     */
    private function getPublicConfig() {
        $config = $this->data->getAllConfig();
        unset($config['pin'], $config['allowed_ips']);
        return $config;
    }

    /**
     * Global display settings; a token sets the areas and (if set) view and
     * theme
     *
     * @param array{name: string, area_ids: ?string, mode: ?string, theme: ?string} $tokenData
     */
    private function tokenConfig(array $tokenData): array {
        return array_merge($this->getPublicConfig(), array_filter([
            'default_mode' => $tokenData['mode'],
            'theme' => $tokenData['theme'],
        ]), [
            'area_ids' => $tokenData['area_ids'] ? json_decode($tokenData['area_ids'], true) : null,
            'token_name' => $tokenData['name'],
        ]);
    }

    /** Settings that apply to a session (for token sessions including the token's) */
    private function sessionConfig(array $session): array {
        if (empty($session['display_token_id'])) {
            return $this->getPublicConfig();
        }
        $stmt = $this->db->prepare("SELECT name, area_ids, mode, theme FROM display_tokens WHERE id = ?");
        $stmt->execute([$session['display_token_id']]);
        return $this->tokenConfig($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /**
     * Creates a display session and returns its token; the database keeps only
     * its hash (Auth::tokenHash)
     */
    private function generateSessionToken($hours = 24, ?int $displayTokenId = null, ?array $user = null, ?string $areaIds = null): string {
        $token = bin2hex(random_bytes(32));
        // UTC, checked against datetime('now')
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $hours * 3600);

        $this->db->exec("DELETE FROM display_sessions WHERE expires_at < datetime('now')");

        $stmt = $this->db->prepare("
            INSERT INTO display_sessions (session_token, expires_at, display_token_id, user_id, password_stamp, area_ids)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([Auth::tokenHash($token), $expiresAt, $displayTokenId, $user['id'] ?? null, $user ? self::passwordStamp($user['password_hash']) : null, $areaIds]);

        return $token;
    }

    private static function passwordStamp(string $hash): string {
        return substr($hash, -16);
    }

    /**
     * Verifies a display session token. The session ends with its origin:
     * display token deactivated or expired, account locked or without display
     * access, password changed. Changing the PIN ends PIN sessions
     * (DisplayAdminController); they are only valid from allowed addresses.
     * The session is sent in the X-Display-Session header, not in the URL
     * (there it would end up in logs and the browser history).
     */
    private function verifyDisplaySession() {
        $token = $_SERVER['HTTP_X_DISPLAY_SESSION'] ?? null;

        if (!$token) {
            $this->fail(t('display.session_required'), 401);
        }

        $stmt = $this->db->prepare("
            SELECT s.* FROM display_sessions s
            LEFT JOIN display_tokens t ON t.id = s.display_token_id
            LEFT JOIN users u ON u.id = s.user_id
            LEFT JOIN employees m ON m.id = u.employee_id
            WHERE s.session_token = ? AND s.expires_at > datetime('now')
            AND (s.display_token_id IS NULL OR (t.active = 1 AND (t.expires_at IS NULL OR t.expires_at > datetime('now'))))
            AND (s.user_id IS NULL OR (
                u.active = 1 AND u.role IN ('admin', 'planner')
                AND (u.employee_id IS NULL OR m.active = 1)
                AND s.password_stamp = substr(u.password_hash, -16)
            ))
        ");
        $stmt->execute([Auth::tokenHash((string)$token)]);
        $session = $stmt->fetch(PDO::FETCH_ASSOC);

        $pinSession = $session && $session['display_token_id'] === null && $session['user_id'] === null;
        if (!$session || ($pinSession && !$this->pinAccessFromHere())) {
            $this->fail(t('display.session_invalid'), 401);
        }

        return $session;
    }

    // ==========================================
    // AUTHENTICATION
    // ==========================================

    /**
     * Client IP address
     *
     * Security: uses only REMOTE_ADDR to prevent header spoofing. Behind a
     * reverse proxy (nginx, Apache, Cloudflare) the proxy must be configured to
     * set REMOTE_ADDR correctly:
     * - nginx: set_real_ip_from and real_ip_header directives
     * - Apache: mod_remoteip
     * - Cloudflare: configure the Cloudflare IP ranges as trusted
     */
    private function getClientIp() {
        // Only REMOTE_ADDR: X-Forwarded-For etc. can be forged
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /**
     * Is the client IP in the list of allowed addresses? Without a list all are allowed.
     */
    private function isIpAllowed(): bool {
        $allowedIps = $this->data->getConfig('allowed_ips');
        return trim($allowedIps) === '' || IpList::contains($allowedIps, $this->getClientIp());
    }

    /**
     * PIN login only with a configured IP restriction and from an allowed
     * address (restrictive default on first use)
     */
    private function pinAccessFromHere(): bool {
        return trim($this->data->getConfig('allowed_ips')) !== '' && $this->isIpAllowed();
    }

    /**
     * GET /display/auth-info
     * Which auth method is available
     */
    public function getAuthInfo($params = []): ApiResponse {
        $ipAllowed = $this->isIpAllowed();
        $clientIp = $this->getClientIp();
        $allowedIps = $this->data->getConfig('allowed_ips');
        $pinCode = $this->data->getConfig('pin');

        // PIN auth only if (restrictive default):
        // 1. an IP restriction is explicitly configured AND
        // 2. the client IP is allowed by it AND
        // 3. a PIN is actually configured (not the empty default)
        // Without configuration (first use) only the admin/planner login remains.
        $ipRestrictionActive = !empty(trim($allowedIps));
        $pinAvailable = $ipRestrictionActive && $ipAllowed && !empty(trim($pinCode));

        return $this->ok([
            'client_ip' => $clientIp,
            'ip_allowed' => $ipAllowed,
            'ip_restriction_active' => $ipRestrictionActive,
            'pin_configured' => !empty(trim($pinCode)),
            'auth_method' => $pinAvailable ? 'pin' : 'password',
            'message' => $pinAvailable
                ? t('display.pin_available')
                : (!empty(trim($pinCode))
                    ? t('display.login_required_from_ip')
                    : t('display.not_configured'))
        ]);
    }

    /**
     * POST /display/auth
     * Check PIN, token or password and return a session token
     */
    public function authenticate($params = []): ApiResponse {
        // Empty text counts as not given, a list or an object yields 400. PIN and
        // token only come from the request body, never from the URL: that would end up in logs.
        $text = function (Input $input, string $field): ?string {
            $value = $input->stringOrNull($field);
            return $value !== '' ? $value : null;
        };
        $pin = $text($this->body(), 'pin');
        $token = $text($this->body(), 'token');
        $username = $text($this->body(), 'username');
        $password = $text($this->body(), 'password');

        // Throttling per IP as for the login (password) or with its own counter
        // (PIN), not for tokens. The PIN has 6 to 8 digits: at most 10 wrong in
        // 15 minutes and 30 per day, so with a million combinations about 90 years
        // to brute-force from an allowed address. The separate counter does not
        // block the login of everyone behind that address.
        if ($pin !== null && ($this->auth->isThrottled(10, 'display-pin') || $this->auth->isThrottled(30, 'display-pin', true, 1440))) {
            $this->fail(t('display.too_many_pin_attempts'), 429);
        }
        if ($username && $password && $this->auth->isThrottled(10)) {
            $this->fail(t('display.too_many_login_attempts'), 429);
        }

        // Token auth always works (for kiosk URLs)
        if ($token) {
            $stmt = $this->db->prepare("SELECT * FROM display_tokens WHERE token = ? AND active = 1");
            $stmt->execute([Auth::tokenHash($token)]);
            $tokenData = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$tokenData) {
                $this->fail(t('display.token_invalid'), 401);
            }

            // expires_at is UTC
            if ($tokenData['expires_at'] && strtotime($tokenData['expires_at'] . ' UTC') < time()) {
                $this->fail(t('display.token_expired'), 401);
            }

            $this->db->prepare("UPDATE display_tokens SET last_used = datetime('now') WHERE id = ?")->execute([$tokenData['id']]);

            // One week for token auth; the token's areas limit the session's data
            $sessionToken = $this->generateSessionToken(168, (int)$tokenData['id'], null, $tokenData['area_ids']);

            return $this->ok([
                'session_token' => $sessionToken,
                'auth_method' => 'token',
                'config' => $this->tokenConfig($tokenData),
            ]);
        }

        // PIN auth only from allowed IPs and with a configured PIN. Without an
        // explicitly configured IP restriction the PIN login is disabled entirely
        // (restrictive default on first use); token or admin/planner login remain.
        if ($pin) {
            $allowedIps = trim($this->data->getConfig('allowed_ips'));
            if (empty($allowedIps)) {
                $this->fail(t('display.pin_without_ip_restriction'), 403);
            }
            if (!$this->isIpAllowed()) {
                $this->fail(t('display.pin_ip_forbidden'), 403);
            }

            $correctPin = $this->data->getConfig('pin');
            if (empty(trim($correctPin))) {
                $this->fail(t('display.pin_not_set'), 400);
            }
            // constant-time comparison against timing attacks
            if (hash_equals((string)$correctPin, (string)$pin)) {
                // Typos shortly before the correct entry no longer count. Older ones stay:
                // otherwise every display login behind the same address would lift the
                // daily limit for someone brute-forcing the PIN there.
                $this->auth->clearFailedAttempts('display-pin', true, 15);
                $sessionToken = $this->generateSessionToken();

                return $this->ok([
                    'session_token' => $sessionToken,
                    'auth_method' => 'pin',
                    'config' => $this->getPublicConfig()
                ]);
            } else {
                $this->auth->recordFailedAttempt('display-pin');
                $this->auditLog('display_pin_failed', 'display', null, t('audit.display_pin_failed'));
                $this->fail(t('display.pin_wrong'), 401);
            }
        }

        // Password auth (for addresses not allowed, or in general)
        if ($username && $password) {
            // Same check as the login (active account, lockout, failed attempts
            // count towards the lockout)
            [$user, $error] = $this->auth->checkCredentials((string)$username, (string)$password);
            if (!$user) {
                $this->auth->recordFailedAttempt();
                $this->fail($error, 401);
            }

            // Only planners and admins may access the display
            if (!in_array($user['role'], self::PLANNER_ROLES, true)) {
                $this->fail(t('display.forbidden'), 403);
            }

            // With 2FA enabled the password alone is not enough, and the
            // display login has no code input, so reject
            if (!empty($user['two_factor_enabled'])) {
                $this->fail(t('display.password_login_with_2fa'), 403);
            }

            // Enforce the password change: set a new password in the main app first
            if (!empty($user['must_change_password'])) {
                $this->fail(t('display.password_change_required'), 403);
            }

            // Success: reset the counter like the main login
            $this->auth->markLoginSuccess($user['id']);
            $sessionToken = $this->generateSessionToken(24, null, $user); // 24 h for user auth

            return $this->ok([
                'session_token' => $sessionToken,
                'auth_method' => 'password',
                'user' => $user['username'],
                'config' => $this->getPublicConfig()
            ]);
        }

        $this->fail(t('display.credentials_required'), 400);
    }

    // ==========================================
    // DISPLAY DATA
    // ==========================================

    /**
     * Areas the display may show. Areas stored in the session (token) are
     * binding; the URL parameter "area_ids" can only narrow them.
     *
     * @return list<string>|null null = all areas
     */
    private function areaFilter(array $session): ?array {
        // Stored as a JSON list, in the URL as "1,2" or area_ids[]=1
        $list = function (?string $value): ?array {
            if ($value === null || $value === '') {
                return null;
            }
            $values = json_decode($value, true) ?: explode(',', $value);
            // Nested values yield 400 like area_ids[]=…
            return (new Input(['area_ids' => array_values((array)$values)]))->stringList('area_ids');
        };
        $allowed = $list($session['area_ids'] ?? null);
        $requested = is_array($this->query()->raw('area_ids'))
            ? ($this->query()->stringList('area_ids') ?: null)
            : $list($this->query()->stringOrNull('area_ids'));
        if ($allowed === null) {
            return $requested;
        }
        $intersection = array_values(array_intersect($requested ?? [], $allowed));
        // Empty would mean "all areas" to the data queries
        return $intersection ?: $allowed;
    }

    /**
     * GET /display/data
     * All display data
     */
    public function getData($params = []): ApiResponse {
        $session = $this->verifyDisplaySession();
        $areaFilter = $this->areaFilter($session);

        // Optional week/year for the week view
        [$selectedYear, $selectedWeek] = $this->week($this->query()->raw('year'), $this->query()->raw('week'));

        // The display picks up the settings on every request, so changes apply without a new login
        $config = $this->sessionConfig($session);
        $data = [
            'timestamp' => date('c'),
            'date' => date('Y-m-d'),
            'week' => (int)date('W'),
            // ISO year to match the ISO week: around New Year the calendar year
            // and the ISO year differ (e.g. 2027-01-01 = week 53/2026)
            'year' => (int)date('o'),
            'weekday' => (int)date('N'),
            'weekday_name' => weekday_name((int)date('N')),
            'config' => $config,
            'in_house' => $this->data->getEmployeesInHouse($areaFilter),
            'today' => $this->data->getTodayShifts($areaFilter),
            'week_plan' => $this->data->getWeekShifts($areaFilter, $selectedWeek, $selectedYear),
            // Only what the display shows: absence reason and birthdays depending on the settings
            'absent' => $config['widget_absences'] === '1' && $config['absences_mode'] !== 'off'
                ? $this->data->getAbsentToday($areaFilter, $config['absences_mode'] === 'with_type')
                : [],
            'birthdays' => $config['widget_birthdays'] === '1' ? $this->data->getBirthdaysToday($areaFilter) : [],
            'next_holiday' => $this->data->getNextHoliday(),
            'next_event' => $this->data->getNextEvent($areaFilter),
            'notes' => $this->data->getDisplayNotes($selectedWeek, $selectedYear, $areaFilter),
            'company_holidays_week' => $this->data->getCompanyHolidaysWeek($selectedWeek, $selectedYear)
        ];

        return $this->ok($data);
    }

}
