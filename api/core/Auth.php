<?php
/**
 * Authentication, sessions, passwords and failed-attempt throttling.
 */

class Auth {
    /** All valid roles of a user account */
    public const ROLES = ['admin', 'planner', 'area_manager', 'leave_manager', 'employee'];

    private $db;
    private $config;

    public function __construct($db) {
        $this->db = $db;
        $this->loadConfig();
    }

    private function loadConfig() {
        if (!class_exists('Settings')) {
            require_once __DIR__ . '/../services/Settings.php';
        }
        $this->config = Settings::all($this->db, 'general');
    }

    /**
     * Removes expired sessions, reset tokens and export tokens. Runs on every
     * successful login.
     */
    private function cleanupExpiredTokens(): void {
        try {
            // Sessions expired by lifetime or by idle timeout
            $this->db->prepare("DELETE FROM user_sessions WHERE expires_at < datetime('now') OR last_activity <= ?")
                ->execute([$this->idleCutoff()]);

            $this->db->exec("DELETE FROM password_reset_tokens WHERE expires_at < datetime('now') OR used_at IS NOT NULL");

            $this->db->exec("DELETE FROM export_tokens WHERE expires_at < datetime('now')");
        } catch (\PDOException $e) {
            // Not critical, the next login tries again
            error_log("Token cleanup failed: " . $e->getMessage());
        }
    }

    /**
     * Bearer token from the Authorization header of the request. Under
     * PHP-FPM/FastCGI the header is only in $_SERVER (passed on by .htaccess),
     * under mod_php also in getallheaders(); case does not matter.
     */
    public static function tokenFromRequest(): ?string {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if ($header === null && function_exists('getallheaders')) {
            foreach (getallheaders() ?: [] as $name => $value) {
                if (strcasecmp($name, 'Authorization') === 0) {
                    $header = $value;
                    break;
                }
            }
        }
        if ($header !== null && preg_match('/^\s*Bearer\s+(\S+)\s*$/i', (string)$header, $match)) {
            return $match[1];
        }
        return null;
    }

    /**
     * Tokens (session, password reset, export, display, calendar feed, team
     * link) are stored only as a hash: whoever reads the database (e.g. from a
     * backup) cannot take over a session. The plain text exists only on the
     * client.
     */
    public static function tokenHash(#[\SensitiveParameter] string $token): string {
        return hash('sha256', $token);
    }

    private function generateToken($length = 32) {
        return bin2hex(random_bytes($length));
    }

    private function generateSessionToken() {
        return $this->generateToken(32);
    }

    private function hashPassword(#[\SensitiveParameter] $password) {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    private function verifyPassword(#[\SensitiveParameter] $password, $hash) {
        return password_verify($password, $hash);
    }

    /**
     * Fixed hashes of a random password for the default cost of
     * PASSWORD_DEFAULT (bcrypt 10 up to PHP 8.3, 12 from PHP 8.4)
     */
    private const DUMMY_HASHES = [
        '$2y$10$uZRs5QCdFeom2ulu2TSDpOiSKLGDmFkDM7m4LQc2Cj.98X81CLS5a',
        '$2y$12$gOJJxC8ZFDpyifpr7q9EwulF7dRK/ARnhzgFIlqUc7XtAoJQSsZrG',
    ];

    /**
     * Hash to verify against when the user does not exist. It has the same cost
     * as real password hashes and is not created during the request: otherwise
     * the response time would reveal whether the username exists. Only with a
     * different default cost is it created once per request.
     */
    private static function dummyHash(): string {
        foreach (self::DUMMY_HASHES as $hash) {
            if (!password_needs_rehash($hash, PASSWORD_DEFAULT)) {
                return $hash;
            }
        }
        static $created = null;
        return $created ??= password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    }

    /**
     * Checks username (or email) and password for login and display login:
     * only active accounts with an active employee, not locked. A wrong
     * password counts towards the account lockout; success does not reset it
     * (markLoginSuccess does that after all checks).
     *
     * @return array{0: ?array, 1: ?string} [user row, error message]
     */
    public function checkCredentials(string $username, #[\SensitiveParameter] string $password): array {
        // Only active users whose employee (if any) is active
        $stmt = $this->db->prepare("
            SELECT u.* FROM users u
            LEFT JOIN employees m ON u.employee_id = m.id
            WHERE (u.username = :username OR LOWER(u.email) = LOWER(:username))
            AND u.active = 1
            AND (u.employee_id IS NULL OR m.active = 1)
        ");
        $stmt->execute([':username' => $username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        // Close the statement, otherwise the read transaction stays open and the
        // following writes fail at once with "database is locked" on parallel
        // logins (WAL: upgrade of a stale snapshot, busy_timeout does not apply)
        $stmt->closeCursor();

        // Timing attacks: always verify a hash so the response time does not
        // reveal whether the user exists
        $hashToVerify = $user ? $user['password_hash'] : self::dummyHash();
        $passwordValid = $this->verifyPassword($password, $hashToVerify);

        // Account locked? (locked_until is UTC)
        if (!$user || ($user['locked_until'] && strtotime($user['locked_until'] . ' UTC') > time())) {
            return [null, t('auth.login_failed_generic')];
        }

        if (!$passwordValid) {
            $this->markLoginFailure($user['id']);
            return [null, t('auth.login_failed_generic')];
        }
        // Bring older hashes (e.g. lower cost before PHP 8.4) to today's
        // default: all accounts then take as long as the dummy hash
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $user['password_hash'] = $this->hashPassword($password);
            $this->db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
                ->execute([$user['password_hash'], $user['id']]);
        }
        return [$user, null];
    }

    /**
     * Login with username (or email) and password
     */
    public function login($username, #[\SensitiveParameter] $password) {
        [$user, $error] = $this->checkCredentials((string)$username, (string)$password);
        if (!$user) {
            return ['success' => false, 'error' => $error];
        }

        // Reset failed attempts and set last_login. With 2FA only after the code
        // check (AuthController then calls markLoginSuccess()): the password
        // alone does not reset the lockout
        $twoFactor = !empty($user['two_factor_enabled']);
        if (!$twoFactor) {
            $this->markLoginSuccess($user['id']);
        }

        $sessionToken = $this->generateSessionToken();
        $sessionId = uniqid('sess_', true);
        // UTC like datetime('now'), which verifySession() compares against
        $expiresAt = gmdate('Y-m-d H:i:s', time() + intval($this->config['session_lifetime']));

        $stmt = $this->db->prepare("
            INSERT INTO user_sessions
            (id, user_id, token, expires_at, ip_address, user_agent)
            VALUES (:id, :user_id, :token, :expires_at, :ip_address, :user_agent)
        ");
        $stmt->execute([
            ':id' => $sessionId,
            ':user_id' => $user['id'],
            ':token' => self::tokenHash($sessionToken),
            ':expires_at' => $expiresAt,
            ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            ':user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);

        // Cheap (uses indexes), so on every successful login
        $this->cleanupExpiredTokens();

        $userData = $this->getUserData($user['id']);

        return [
            'success' => true,
            'token' => $sessionToken,
            'user' => $userData,
            'must_change_password' => (bool) $user['must_change_password'],
            // From the row the password was checked against
            'two_factor_enabled' => $twoFactor,
        ];
    }

    /**
     * Before a password check in a signed-in session (change password, change
     * own data): after five wrong entries in 15 minutes further attempts are
     * refused (the caller answers 429). Counted per account, independent of
     * the address; a correct entry resets the counter.
     */
    public function passwordAttemptsExceeded(array $user): bool {
        return $this->isThrottled(5, 'passwort:' . $user['id'], false);
    }

    /**
     * Too many failed attempts in the last 15 minutes. Without $counter, login,
     * display PIN and display password count together per address; this
     * complements the per-account lockout, otherwise one address could try or
     * lock any number of accounts. Every named $counter stands on its own (team
     * link, forgotten password, ...): invalid team link calls thus do not lock
     * the login of everyone behind the same address. With $perAddress = false
     * the counter is independent of the address (e.g. per account). $minutes
     * widens the window up to one day (attempts are not kept longer).
     */
    public function isThrottled(int $limit = 20, string $counter = '', bool $perAddress = true, int $minutes = 15): bool {
        $this->db->exec("DELETE FROM login_attempts WHERE attempted_at < datetime('now', '-1 day')");
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > datetime('now', ?)");
        $stmt->execute([self::counterKey($counter, $perAddress), '-' . max(1, min(1440, $minutes)) . ' minutes']);
        return (int)$stmt->fetchColumn() >= $limit;
    }

    public function recordFailedAttempt(string $counter = '', bool $perAddress = true): void {
        $this->db->prepare("INSERT INTO login_attempts (ip) VALUES (?)")->execute([self::counterKey($counter, $perAddress)]);
    }

    /**
     * Resets a named counter (after a correct entry). With $minutes only the
     * attempts of these last minutes: older ones keep counting towards a longer
     * limit (e.g. per day).
     */
    public function clearFailedAttempts(string $counter, bool $perAddress = true, ?int $minutes = null): void {
        $sql = "DELETE FROM login_attempts WHERE ip = ?";
        $values = [self::counterKey($counter, $perAddress)];
        if ($minutes !== null) {
            $sql .= " AND attempted_at > datetime('now', ?)";
            $values[] = '-' . max(1, $minutes) . ' minutes';
        }
        $this->db->prepare($sql)->execute($values);
    }

    /** Key in login_attempts: the address; a named counter is prefixed to it or stands alone */
    private static function counterKey(string $counter, bool $perAddress = true): string {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if ($counter === '') {
            return $ip;
        }
        return $perAddress ? "$counter:$ip" : $counter;
    }

    /**
     * Marks a completed login: resets the failed-attempt counter, lifts the
     * lockout, sets last_login. For users with 2FA only called after the code
     * check.
     */
    public function markLoginSuccess($userId) {
        $stmt = $this->db->prepare("
            UPDATE users
            SET failed_login_attempts = 0,
                locked_until = NULL,
                last_login = CURRENT_TIMESTAMP
            WHERE id = :id
        ");
        $stmt->execute([':id' => $userId]);

        $stmt = $this->db->prepare("SELECT role FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        if ($stmt->fetchColumn() === 'admin') {
            $this->rememberAppUrl();
        }
    }

    /**
     * Base URL for links in emails. If not set yet, it is taken from the
     * request of a signing-in admin: the admin's browser sets that Host header.
     * It must never come from anonymous requests (forgotten password), or a
     * reset link with a foreign domain could be produced.
     */
    private function rememberAppUrl(): void {
        if ($this->getAppUrl() !== null) {
            return;
        }
        try {
            Settings::save($this->db, 'general', ['app_url' => self::urlFromRequest()]);
            $this->config['app_url'] = Settings::get($this->db, 'general', 'app_url');
        } catch (InvalidArgumentException $e) {
            // An address that is no valid URL (unusual Host header) is not
            // stored; the sign-in must not fail because of it
            error_log('app_url not stored: ' . $e->getMessage());
        }
    }

    /**
     * Base URL as the browser calls the application (without /public and /api).
     * Only use in requests of a signed-in user.
     */
    public static function urlFromRequest(): string {
        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $directory = dirname($_SERVER['SCRIPT_NAME'] ?? '/');
        // .htaccess hides public/: /path/public/api.php is called as /path/
        while (in_array(basename($directory), ['api', 'public'], true)) {
            $directory = dirname($directory);
        }
        $directory = in_array($directory, ['/', '\\', '.'], true) ? '' : $directory;
        // SCRIPT_NAME is decoded: a directory "Dienst Plan" must become a valid
        // address ("Dienst%20Plan"), otherwise it would not be stored
        $directory = implode('/', array_map('rawurlencode', explode('/', $directory)));
        return rtrim("{$protocol}://{$host}{$directory}", '/');
    }

    /**
     * Records a failed password attempt: increments the counter and locks the
     * account for lockout_duration seconds after max_login_attempts. Used by
     * the main login and the display password login, so both share one
     * counter.
     */
    public function markLoginFailure($userId) {
        $stmt = $this->db->prepare("SELECT failed_login_attempts, locked_until FROM users WHERE id = :id");
        $stmt->execute([':id' => $userId]);
        $state = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['failed_login_attempts' => 0, 'locked_until' => null];
        $stmt->closeCursor();
        // Count afresh after an expired lockout: otherwise every single failure
        // would lock again at once and an account could be blocked from outside
        // for good
        $expired = $state['locked_until'] && strtotime($state['locked_until'] . ' UTC') <= time();
        $attempts = ($expired ? 0 : (int)$state['failed_login_attempts']) + 1;

        $locked_until = null;
        if ($attempts >= intval($this->config['max_login_attempts'] ?? 5)) {
            // UTC like all database timestamps
            $locked_until = gmdate('Y-m-d H:i:s', time() + intval($this->config['lockout_duration'] ?? 900));
        }

        $stmt = $this->db->prepare("
            UPDATE users
            SET failed_login_attempts = :attempts,
                locked_until = :locked_until
            WHERE id = :id
        ");
        $stmt->execute([
            ':attempts' => $attempts,
            ':locked_until' => $locked_until,
            ':id' => $userId
        ]);
    }

    public function logout(#[\SensitiveParameter] $token) {
        $stmt = $this->db->prepare("DELETE FROM user_sessions WHERE token = :token");
        $stmt->execute([':token' => self::tokenHash((string)$token)]);

        return ['success' => true];
    }

    /**
     * Sessions without activity since this time (UTC) have expired
     * (session_idle_timeout in seconds, 0 = off)
     */
    private function idleCutoff(): string {
        $seconds = (int)($this->config['session_idle_timeout'] ?? 0);
        return $seconds > 0 ? gmdate('Y-m-d H:i:s', time() - $seconds) : '0000-00-00 00:00:00';
    }

    /**
     * Signed-in sessions of a user, most recent activity first
     *
     * @return list<array{id: string, created_at: string, last_activity: string, ip_address: ?string, user_agent: ?string, current: bool}>
     */
    public function sessions(string $userId, #[\SensitiveParameter] ?string $currentToken): array {
        $stmt = $this->db->prepare("
            SELECT id, token, created_at, last_activity, ip_address, user_agent
            FROM user_sessions
            WHERE user_id = ? AND expires_at > datetime('now') AND last_activity > ?
            ORDER BY last_activity DESC
        ");
        $stmt->execute([$userId, $this->idleCutoff()]);
        $current = $currentToken !== null ? self::tokenHash($currentToken) : null;
        return array_map(function (array $s) use ($current) {
            $s['current'] = $s['token'] === $current;
            unset($s['token']);
            return $s;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Ends sessions of a user: a given one or (without ID) all except the
     * current one. Returns the number of ended sessions.
     */
    public function endSessions(string $userId, ?string $sessionId, #[\SensitiveParameter] ?string $currentToken): int {
        if ($sessionId !== null) {
            $stmt = $this->db->prepare("DELETE FROM user_sessions WHERE user_id = ? AND id = ?");
            $stmt->execute([$userId, $sessionId]);
        } else {
            $stmt = $this->db->prepare("DELETE FROM user_sessions WHERE user_id = ? AND token != ?");
            $stmt->execute([$userId, self::tokenHash((string)$currentToken)]);
        }
        return $stmt->rowCount();
    }

    /**
     * Verifies a session token; returns the user data or false
     */
    public function verifySession(#[\SensitiveParameter] $token) {
        if (!$token) {
            return false;
        }

        $stmt = $this->db->prepare("
            SELECT s.*, u.*
            FROM user_sessions s
            JOIN users u ON s.user_id = u.id
            LEFT JOIN employees m ON m.id = u.employee_id
            WHERE s.token = :token
            AND s.expires_at > datetime('now')
            AND s.last_activity > :idle_cutoff
            AND u.active = 1
            AND (u.employee_id IS NULL OR m.active = 1)
        ");
        $stmt->execute([':token' => self::tokenHash((string)$token), ':idle_cutoff' => $this->idleCutoff()]);
        $session = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$session) {
            return false;
        }

        // Write last_activity at most every 60 seconds to save writes
        // (last_activity is CURRENT_TIMESTAMP, i.e. UTC)
        $lastActivity = strtotime(($session['last_activity'] ?? '1970-01-01') . ' UTC');
        if (time() - $lastActivity > 60) {
            try {
                $stmt = $this->db->prepare("
                    UPDATE user_sessions
                    SET last_activity = CURRENT_TIMESTAMP
                    WHERE token = :token
                ");
                $stmt->execute([':token' => self::tokenHash((string)$token)]);
            } catch (PDOException $e) {
                // Ignore lock errors, the activity update is not critical
            }
        }

        return $this->getUserData($session['user_id']);
    }

    private function getUserData($userId) {
        $stmt = $this->db->prepare("
            SELECT
                u.id,
                u.username,
                u.email,
                u.role,
                u.employee_id,
                u.created_at,
                u.last_login,
                u.active,
                u.must_change_password,
                m.name as employee_name,
                m.email as employee_email
            FROM users u
            LEFT JOIN employees m ON u.employee_id = m.id
            WHERE u.id = :id
        ");
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        // Areas of an area manager
        if ($user['role'] === 'area_manager') {
            $stmt = $this->db->prepare("
                SELECT b.*
                FROM user_areas p
                JOIN areas b ON p.area_id = b.id
                WHERE p.user_id = :user_id
            ");
            $stmt->execute([':user_id' => $userId]);
            $user['area_permissions'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return $user;
    }

    /**
     * Validates user data without creating the user (checked before an
     * employee is created together with an account)
     *
     * @param array $data - username, email (optional), password
     * @return array ['valid' => bool, 'error' => string|null]
     */
    public function validateNewUser(#[\SensitiveParameter] $data) {
        if (!empty($data['username'])) {
            $stmt = $this->db->prepare("SELECT id FROM users WHERE username = :username");
            $stmt->execute([':username' => $data['username']]);
            if ($stmt->fetch() || $this->emailTaken((string)$data['username'])) {
                return ['valid' => false, 'error' => t('users.username_taken')];
            }
        }

        if (!empty($data['email']) && $this->emailTaken((string)$data['email'])) {
            return ['valid' => false, 'error' => t('users.email_used_by_other')];
        }

        if (!empty($data['password'])) {
            $pwCheck = $this->validatePasswordComplexity($data['password'], $data['username'] ?? null);
            if (!$pwCheck['valid']) {
                return $pwCheck;
            }
        }

        return ['valid' => true];
    }

    /**
     * Whether an account already uses this value as email address or username
     * (case-insensitive). Login accepts both, so one account's username and
     * another account's email must not be equal.
     */
    private function emailTaken(string $email): bool {
        $stmt = $this->db->prepare("SELECT 1 FROM users WHERE LOWER(email) = LOWER(?) OR LOWER(username) = LOWER(?)");
        $stmt->execute([trim($email), trim($email)]);
        return $stmt->fetchColumn() !== false;
    }

    public function createUser(#[\SensitiveParameter] $data) {
        if (empty($data['username']) || empty($data['password']) || empty($data['role'])) {
            return ['success' => false, 'error' => t('users.required_fields_missing')];
        }

        if (!in_array($data['role'], self::ROLES, true)) {
            return ['success' => false, 'error' => t('users.role_invalid')];
        }

        $stmt = $this->db->prepare("SELECT id FROM users WHERE username = :username");
        $stmt->execute([':username' => $data['username']]);
        if ($stmt->fetch()) {
            return ['success' => false, 'error' => t('users.username_taken')];
        }

        // Login accepts username or email: a username that is another account's
        // address would make it ambiguous
        if ($this->emailTaken((string)$data['username'])) {
            return ['success' => false, 'error' => t('users.username_taken')];
        }

        if (!empty($data['email']) && $this->emailTaken((string)$data['email'])) {
            return ['success' => false, 'error' => t('users.email_taken')];
        }

        $pwCheck = $this->validatePasswordComplexity($data['password'], $data['username']);
        if (!$pwCheck['valid']) {
            return ['success' => false, 'error' => $pwCheck['error']];
        }

        $userId = uniqid('user_', true);
        $stmt = $this->db->prepare("
            INSERT INTO users
            (id, username, email, password_hash, role, employee_id, must_change_password)
            VALUES (:id, :username, :email, :password_hash, :role, :employee_id, :must_change_password)
        ");

        try {
            $stmt->execute([
                ':id' => $userId,
                ':username' => $data['username'],
                ':email' => $data['email'] ?? null,
                ':password_hash' => $this->hashPassword($data['password']),
                ':role' => $data['role'],
                ':employee_id' => $data['employee_id'] ?? null,
                ':must_change_password' => $data['must_change_password'] ?? 0
            ]);

            // Areas only for area managers
            if ($data['role'] === 'area_manager' && !empty($data['area_permissions'])) {
                $stmt = $this->db->prepare("
                    INSERT INTO user_areas (user_id, area_id)
                    VALUES (:user_id, :area_id)
                ");
                foreach ($data['area_permissions'] as $areaId) {
                    $stmt->execute([
                        ':user_id' => $userId,
                        ':area_id' => $areaId
                    ]);
                }
            }

            return ['success' => true, 'id' => $userId];
        } catch (Exception $e) {
            // Database messages name tables and columns; error log only
            error_log('Creating user failed: ' . $e->getMessage());
            return ['success' => false, 'error' => t('users.user_create_failed')];
        }
    }

    /**
     * Changes the password and ends all other sessions of the user (whoever
     * knew the old password must not stay signed in).
     */
    public function changePassword($userId, #[\SensitiveParameter] $oldPassword, #[\SensitiveParameter] $newPassword, #[\SensitiveParameter] ?string $currentToken = null) {
        $stmt = $this->db->prepare("SELECT password_hash, username FROM users WHERE id = :id");
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            return ['success' => false, 'error' => t('users.not_found')];
        }

        if (!$this->verifyPassword($oldPassword, $user['password_hash'])) {
            return ['success' => false, 'error' => t('auth.old_password_wrong'), 'wrong_old_password' => true];
        }

        // The own session stays, all others end
        return $this->setPassword($userId, $newPassword, false, $currentToken);
    }

    /**
     * The only way to set a password (own change, reset link, administrator,
     * invitation): checks the rules, lifts a lockout and ends the user's
     * sessions except $keepSession (on an own change). Display sessions end by
     * themselves through the password stamp.
     *
     * @return array{success: bool, error?: string}
     */
    public function setPassword(string $userId, #[\SensitiveParameter] string $password, bool $mustChange, #[\SensitiveParameter] ?string $keepSession = null): array {
        $stmt = $this->db->prepare("SELECT username FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $username = $stmt->fetchColumn();
        if ($username === false) {
            return ['success' => false, 'error' => t('users.not_found')];
        }
        $rules = $this->validatePasswordComplexity($password, (string)$username);
        if (!$rules['valid']) {
            return ['success' => false, 'error' => $rules['error']];
        }

        $this->db->prepare("
            UPDATE users
            SET password_hash = ?, must_change_password = ?, failed_login_attempts = 0, locked_until = NULL
            WHERE id = ?
        ")->execute([$this->hashPassword($password), $mustChange ? 1 : 0, $userId]);
        $this->db->prepare("DELETE FROM user_sessions WHERE user_id = ? AND token != ?")
            ->execute([$userId, $keepSession !== null ? self::tokenHash($keepSession) : '']);

        return ['success' => true];
    }

    /**
     * Random password that meets the rules (e.g. for invitations): at least one
     * upper- and lowercase letter, digit and special character each, without
     * easily confused characters.
     */
    public function randomPassword(): string {
        $groups = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!#%+-=?@'];
        $length = max(12, intval($this->config['password_min_length'] ?? 8));
        $chars = array_map(fn($g) => $g[random_int(0, strlen($g) - 1)], $groups);
        $all = implode('', $groups);
        while (count($chars) < $length) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }
        return implode('', $chars);
    }

    /**
     * Requests a password reset: creates a token and sends the mail (if mail
     * is configured)
     *
     * @param string $usernameOrEmail
     * @return array ['success' => bool, 'message' => string]
     */
    public function requestPasswordReset($usernameOrEmail) {
        $stmt = $this->db->prepare("
            SELECT u.*, m.name as employee_name, m.email as employee_email
            FROM users u
            LEFT JOIN employees m ON u.employee_id = m.id
            WHERE (u.username = :input OR LOWER(u.email) = LOWER(:input) OR LOWER(m.email) = LOWER(:input))
            AND u.active = 1
        ");
        $stmt->execute([':input' => $usernameOrEmail]);
        $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Always report success so nobody can find out whether a user exists
        $successMessage = t('auth.reset_requested');

        // Exactly one account: an address that leads to several (older data,
        // e.g. an employee address equal to another account's) sends nothing,
        // rather than a link for an arbitrary one of them
        if (count($matches) !== 1) {
            return ['success' => true, 'message' => $successMessage];
        }
        $user = $matches[0];

        $email = $user['email'] ?: $user['employee_email'];
        if (!$email) {
            return ['success' => true, 'message' => $successMessage];
        }

        // At most one reset mail per account every 90 seconds: prevents mail
        // bombing and repeatedly invalidating a legitimate link just requested.
        // The caller still gets the generic message.
        $stmt = $this->db->prepare("
            SELECT COUNT(*) FROM password_reset_tokens
            WHERE user_id = :user_id AND created_at > datetime('now', '-90 seconds')
        ");
        $stmt->execute([':user_id' => $user['id']]);
        if ((int)$stmt->fetchColumn() > 0) {
            return ['success' => true, 'message' => $successMessage];
        }

        // Discard earlier tokens of this user
        $stmt = $this->db->prepare("DELETE FROM password_reset_tokens WHERE user_id = :user_id");
        $stmt->execute([':user_id' => $user['id']]);

        $tokenId = uniqid('prt_', true);
        $token = $this->generateToken(32);
        // UTC, compared with datetime('now') in validateResetToken(); valid for one hour
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 3600);

        $stmt = $this->db->prepare("
            INSERT INTO password_reset_tokens (id, user_id, token, expires_at)
            VALUES (:id, :user_id, :token, :expires_at)
        ");
        $stmt->execute([
            ':id' => $tokenId,
            ':user_id' => $user['id'],
            ':token' => self::tokenHash($token),
            ':expires_at' => $expiresAt
        ]);

        try {
            require_once __DIR__ . '/../services/EmailService.php';

            if (!EmailService::isEmailEnabled($this->db)) {
                error_log("[Auth] Password reset requested for {$user['username']} but email is not configured");
                return ['success' => true, 'message' => $successMessage];
            }

            $appUrl = $this->getAppUrl();
            if ($appUrl === null) {
                error_log("[Auth] Password reset for {$user['username']} not sent: base URL unknown (taken on the next admin login)");
                return ['success' => true, 'message' => $successMessage];
            }

            $emailService = new EmailService($this->db);
            // Token in the fragment: the browser does not send it to the server
            $resetUrl = "{$appUrl}/reset-password.html#token={$token}";
            $userName = $user['employee_name'] ?: $user['username'];

            $subject = t('auth.reset_mail_subject');
            $body = $this->buildResetEmailBody($userName, $resetUrl);

            $emailService->sendEmail($email, $userName, $subject, $body);

            return ['success' => true, 'message' => $successMessage];

        } catch (Exception $e) {
            error_log("[Auth] Failed to send password reset email: " . $e->getMessage());
            return ['success' => true, 'message' => $successMessage];
        }
    }

    /**
     * Validates a reset token
     *
     * @param string $token
     * @return array ['valid' => bool, 'user_id' => string|null, 'error' => string|null]
     */
    public function validateResetToken(#[\SensitiveParameter] $token) {
        if (empty($token)) {
            return ['valid' => false, 'error' => t('auth.token_missing')];
        }

        $stmt = $this->db->prepare("
            SELECT prt.*, u.username
            FROM password_reset_tokens prt
            JOIN users u ON prt.user_id = u.id
            WHERE prt.token = :token
            AND prt.expires_at > datetime('now')
            AND prt.used_at IS NULL
            AND u.active = 1
        ");
        $stmt->execute([':token' => self::tokenHash((string)$token)]);
        $resetToken = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$resetToken) {
            return ['valid' => false, 'error' => t('auth.reset_link_invalid')];
        }

        return [
            'valid' => true,
            'user_id' => $resetToken['user_id'],
            'username' => $resetToken['username']
        ];
    }

    /**
     * Resets the password with a valid token
     *
     * @param string $token
     * @param string $newPassword
     * @return array ['success' => bool, 'error' => string|null]
     */
    public function resetPasswordWithToken(#[\SensitiveParameter] $token, #[\SensitiveParameter] $newPassword) {
        $validation = $this->validateResetToken($token);
        if (!$validation['valid']) {
            return ['success' => false, 'error' => $validation['error']];
        }

        // Claim the token before hashing the password: of several simultaneous
        // requests with the same token only one gets it
        $hash = self::tokenHash((string)$token);
        $stmt = $this->db->prepare("
            UPDATE password_reset_tokens
            SET used_at = datetime('now')
            WHERE token = :token AND used_at IS NULL
        ");
        $stmt->execute([':token' => $hash]);
        if ($stmt->rowCount() !== 1) {
            return ['success' => false, 'error' => t('auth.reset_link_invalid')];
        }

        $result = $this->setPassword((string)$validation['user_id'], (string)$newPassword, false);
        if (!$result['success']) {
            // Rejected password (e.g. too short): the link stays usable for a second try
            $this->db->prepare("UPDATE password_reset_tokens SET used_at = NULL WHERE token = :token")
                ->execute([':token' => $hash]);
            return $result;
        }

        // username for the audit log entry
        return [
            'success' => true,
            'username' => $validation['username'],
            'message' => t('auth.password_reset_done')
        ];
    }

    /**
     * Configured base URL of the application or null.
     */
    public function getAppUrl(): ?string {
        $url = trim($this->config['app_url'] ?? '');
        return preg_match('#^https?://#i', $url) ? rtrim($url, '/') : null;
    }

    private function buildResetEmailBody($userName, $resetUrl) {
        return t('auth.reset_mail_body', ['name' => $userName, 'url' => $resetUrl]);
    }

    /**
     * Validates password complexity
     *
     * @param string $password
     * @param string|null $username optional, the password must not equal or contain it
     * @return array ['valid' => bool, 'error' => string|null]
     */
    public function validatePasswordComplexity(#[\SensitiveParameter] $password, $username = null) {
        $error = self::passwordRuleError((string)$password, $username, intval($this->config['password_min_length'] ?? 8));
        return $error === null ? ['valid' => true] : ['valid' => false, 'error' => $error];
    }

    /**
     * Password rules without a database (also for the first installation):
     * minimum length, upper- and lowercase letter, digit, special character,
     * not the username.
     *
     * @return string|null error message or null if the password is fine
     */
    public static function passwordRuleError(#[\SensitiveParameter] string $password, ?string $username, int $minLength): ?string {
        $rules = [
            [mb_strlen($password) >= $minLength, t('auth.password_min_length', ['min' => $minLength])],
            [preg_match('/[A-Z]/', $password) === 1, t('auth.password_needs_uppercase')],
            [preg_match('/[a-z]/', $password) === 1, t('auth.password_needs_lowercase')],
            [preg_match('/[0-9]/', $password) === 1, t('auth.password_needs_digit')],
            [preg_match('/[^A-Za-z0-9]/', $password) === 1, t('auth.password_needs_special')],
            [!$username || strtolower($password) !== strtolower($username), t('auth.password_equals_username')],
            [!$username || strlen($username) < 4 || stripos($password, $username) === false, t('auth.password_contains_username')],
        ];
        foreach ($rules as [$met, $message]) {
            if (!$met) {
                return $message;
            }
        }
        return null;
    }
}
