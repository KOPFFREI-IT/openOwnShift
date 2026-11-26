<?php
/**
 * AuthController - sign-in, sessions, passwords and two-factor authentication
 */
class AuthController extends BaseController {

    /**
     * POST /auth/login
     * Sign-in with optional 2FA, no auth required
     */
    public function login($params = []): ApiResponse {
        $username = $this->body()->string('username');
        $password = $this->body()->string('password');
        $twoFactorCode = $this->body()->string('two_factor_code');

        if ($this->auth->isThrottled()) {
            $this->fail(t('auth.login_ip_throttled'), 429);
        }

        $result = $this->auth->login($username, $password);

        if (!$result['success']) {
            $this->auth->recordFailedAttempt();
            AuditService::log($this->db, null, 'login_failed', 'auth', null, $username, null, ['reason' => $result['error'] ?? 'Login failed']);
            $this->fail($result['error'] ?? t('auth.login_failed'), 401);
        }

        $user = $result['user'];
        $twoFactorEnabled = $result['two_factor_enabled'];

        if ($twoFactorEnabled) {
            $twoFactorService = $this->twoFactor();
            if ($twoFactorCode === '') {
                // No code entered yet: invalidate the token and ask for the code
                $this->auth->logout($result['token']);
                return $this->ok(['requires_2fa' => true]);
            }

            // Rate limit: the brute-force counter in Auth::login() only applies to a
            // wrong password. Without a counter of its own an attacker with a valid
            // password could guess the 6-digit TOTP code (or backup codes) endlessly.
            if (!$this->check2FARateLimit($user['id'])) {
                $this->auth->logout($result['token']);
                AuditService::log($this->db, $user, 'login_2fa_locked', 'auth', $user['id'], $user['username']);
                $this->fail(t('auth.two_factor_locked'), 429);
            }

            $isValid = $this->verifyTwoFactorCode($twoFactorService, $user['id'], $twoFactorCode, function () use ($user, $result) {
                $this->record2FAAttempt($user['id'], false);
                $this->auth->logout($result['token']);
            });

            if (!$isValid) {
                $this->record2FAAttempt($user['id'], false);
                $this->auth->logout($result['token']);
                AuditService::log($this->db, $user, 'login_2fa_failed', 'auth', $user['id'], $user['username']);
                $this->fail(t('auth.two_factor_code_invalid'), 401);
            }

            // Success: reset this user's failure counter
            $this->record2FAAttempt($user['id'], true);

            // Sign-in complete now: Auth::login() deliberately deferred the lockout
            // reset and last_login for 2FA users
            $this->auth->markLoginSuccess($user['id']);
        }

        AuditService::log($this->db, $user, 'login_success', 'auth', $user['id'], $user['username']);

        return $this->ok([
            'token' => $result['token'],
            'user' => $user,
            'must_change_password' => $result['must_change_password'],
        ]);
    }
    
    /**
     * Confirmation for changes to two-factor sign-in: password and a current
     * code (or backup code), so a hijacked session alone cannot turn 2FA off.
     * Failures count as at sign-in.
     */
    private function confirmWithPasswordAndCode(array $user): TwoFactorService {
        $password = $this->body()->string('password');
        $code = trim($this->body()->string('code'));
        if ($password === '' || $code === '') {
            $this->fail(t('auth.two_factor_confirm_required'), 400);
        }

        $twoFactorService = $this->twoFactor();
        if (!$twoFactorService->is2FAEnabled($user['id'])) {
            $this->fail(t('auth.two_factor_not_enabled'), 400);
        }
        if (!$this->check2FARateLimit($user['id'])) {
            $this->fail(t('auth.two_factor_too_many_failures'), 429);
        }

        $stmt = $this->db->prepare("SELECT password_hash FROM users WHERE id = ?");
        $stmt->execute([$user['id']]);
        $valid = password_verify($password, (string)$stmt->fetchColumn())
            && $this->verifyTwoFactorCode($twoFactorService, $user['id'], $code, fn() => $this->record2FAAttempt($user['id'], false));
        $this->record2FAAttempt($user['id'], $valid);
        if (!$valid) {
            $this->fail(t('auth.two_factor_confirm_invalid'), 400);
        }
        return $twoFactorService;
    }

    /** Service of the two-factor sign-in (tests use their own key file) */
    protected function twoFactor(): TwoFactorService {
        require_once __DIR__ . '/../services/TwoFactorService.php';
        return new TwoFactorService($this->db);
    }

    /**
     * TOTP code or else backup code of the user. An unreadable or incomplete
     * key file only stops TOTP codes (backup codes do not need it); if no
     * backup code matches either, the clear message two_factor_key_unavailable
     * instead of a generic 500, after $beforeError (e.g. count the attempt).
     */
    private function verifyTwoFactorCode(TwoFactorService $service, $userId, #[\SensitiveParameter] string $code, callable $beforeError): bool {
        $keyError = null;
        try {
            if ($service->verifyUserCode($userId, $code)) {
                return true;
            }
        } catch (RuntimeException $e) {
            $keyError = $e;
        }
        if ($service->verifyBackupCode($userId, $code)) {
            return true;
        }
        if ($keyError !== null) {
            $beforeError();
            $this->fail($keyError->getMessage(), 500, 'two_factor_key_unavailable');
        }
        return false;
    }

    /**
     * Whether this user may still try 2FA codes: at most 5 failures within
     * 15 minutes.
     * @return bool true = allowed, false = locked
     */
    private function check2FARateLimit($userId): bool {
        $maxAttempts = 5;
        $windowMinutes = 15;
        try {
            // Clean up old entries
            $this->db->exec("DELETE FROM two_factor_attempts WHERE attempted_at < datetime('now', '-1 day')");

            $stmt = $this->db->prepare("
                SELECT COUNT(*) FROM two_factor_attempts
                WHERE user_id = ? AND success = 0
                AND attempted_at > datetime('now', '-{$windowMinutes} minutes')
            ");
            $stmt->execute([$userId]);
            return (int)$stmt->fetchColumn() < $maxAttempts;
        } catch (PDOException $e) {
            // Do NOT let through on database errors: 2FA protection takes precedence over availability
            error_log("2FA rate-limit check failed: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Records a 2FA attempt. On success the failures are deleted.
     */
    private function record2FAAttempt($userId, bool $success): void {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        try {
            $stmt = $this->db->prepare("INSERT INTO two_factor_attempts (user_id, ip, success) VALUES (?, ?, ?)");
            $stmt->execute([$userId, $ip, $success ? 1 : 0]);
            if ($success) {
                $this->db->prepare("DELETE FROM two_factor_attempts WHERE user_id = ? AND success = 0")->execute([$userId]);
            }
        } catch (PDOException $e) {
            error_log("2FA attempt recording failed: " . $e->getMessage());
        }
    }

    /**
     * POST /auth/logout
     * No auth required
     */
    public function logout($params = []): ApiResponse {
        $token = $this->getAuthToken();
        $user = $token ? $this->auth->verifySession($token) : null;
        if ($token) {
            if ($user) {
                AuditService::log($this->db, $user, 'logout', 'auth', $user['id'], $user['username']);
            }
            $this->auth->logout($token);
        }
        return $this->ok();
    }
    
    /**
     * GET /auth/sessions
     * Own signed-in sessions with device, address and last activity
     */
    public function sessions($params = []): ApiResponse {
        $user = $this->requireAuth();
        $sessions = $this->auth->sessions((string)$user['id'], $this->getAuthToken());
        foreach ($sessions as &$s) {
            $s['device'] = self::device((string)$s['user_agent']);
            unset($s['user_agent']);
        }
        unset($s);
        return $this->ok($sessions);
    }

    /**
     * DELETE /auth/sessions/{id} ends one of the own sessions,
     * DELETE /auth/sessions all own sessions except the current one
     */
    public function endSessions($params = []): ApiResponse {
        $user = $this->requireAuth();
        $count = $this->auth->endSessions((string)$user['id'], $params['id'] ?? null, $this->getAuthToken());
        AuditService::log($this->db, $user, 'sessions_ended', 'auth', $user['id'], $user['username'], null,
            ['count' => $count, 'session' => $params['id'] ?? 'alle anderen']);
        return $this->ok(['ended' => $count]);
    }

    /** Short device description from the user agent, e.g. "Firefox auf Windows" */
    private static function device(string $userAgent): string {
        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'OPR/') => 'Opera',
            str_contains($userAgent, 'Firefox/') => 'Firefox',
            str_contains($userAgent, 'Chrome/') || str_contains($userAgent, 'Chromium/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $system = match (true) {
            str_contains($userAgent, 'iPhone') || str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS X') || str_contains($userAgent, 'Macintosh') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => null,
        };
        if ($userAgent === '') {
            return t('auth.device_unknown');
        }
        return $system ? t('auth.device_on_system', ['browser' => $browser, 'system' => $system]) : $browser;
    }

    /**
     * GET /auth/me
     * The signed-in user, without auth middleware (the token is still checked)
     */
    public function me($params = []): ApiResponse {
        $token = $this->getAuthToken();
        if (!$token) {
            $this->fail(t('auth.not_logged_in'), 401);
        }
        
        $user = $this->auth->verifySession($token);
        if (!$user) {
            $this->fail(t('common.session_invalid'), 401);
        }
        
        return $this->ok(['user' => $user]);
    }
    
    /**
     * POST /auth/change-password
     * Requires auth
     */
    public function changePassword($params = []): ApiResponse {
        $user = $this->requireAuth();
        if ($this->auth->passwordAttemptsExceeded($user)) {
            $this->fail(t('common.too_many_attempts'), 429);
        }

        $result = $this->auth->changePassword(
            $user['id'],
            $this->body()->string('old_password'),
            $this->body()->string('new_password'),
            $this->getAuthToken()
        );

        if ($result['success']) {
            $this->auth->clearFailedAttempts('passwort:' . $user['id'], false);
            $this->auditLog('password_change', 'auth', $user['id'], $user['username']);
            return $this->ok();
        } else {
            // Only a wrong old password counts, not a too weak new one
            if (!empty($result['wrong_old_password'])) {
                $this->auth->recordFailedAttempt('passwort:' . $user['id'], false);
            }
            $this->auditLog('password_change_failed', 'auth', $user['id'], $user['username']);
            $this->fail($result['error'] ?? t('auth.password_change_failed'), 400);
        }
    }

    /**
     * POST /auth/forgot-password
     * Requests a password reset, no auth required. The response is always the
     * same and is sent before the mail: its duration does not reveal whether
     * the account exists.
     */
    public function forgotPassword($params = []): ApiResponse {
        $usernameOrEmail = trim($this->body()->string('username') ?: $this->body()->string('email'));

        if ($usernameOrEmail === '') {
            $this->fail(t('auth.reset_identifier_required'), 400);
        }
        // Limited per address: every request can trigger a mail
        if ($this->auth->isThrottled(5, 'reset')) {
            $this->fail(t('auth.too_many_requests'), 429);
        }
        $this->auth->recordFailedAttempt('reset');

        $this->respondEarly(['data' => ['message' => t('auth.reset_requested')]]);
        $this->auth->requestPasswordReset($usernameOrEmail);
        return ApiResponse::alreadySent();
    }

    /**
     * POST /auth/validate-reset-token
     * Checks a password reset token, no auth required
     */
    public function validateResetToken($params = []): ApiResponse {
        // Only from the body: a token in the address would end up in access logs
        $token = $this->body()->string('token');

        if ($token === '') {
            $this->fail(t('auth.token_missing'), 400);
        }

        $result = $this->auth->validateResetToken($token);

        if ($result['valid']) {
            return $this->ok(['username' => $result['username']]);
        } else {
            $this->fail($result['error'], 400);
        }
    }

    /**
     * POST /auth/reset-password
     * Resets the password with a token, no auth required
     */
    public function resetPassword($params = []): ApiResponse {
        $token = $this->body()->string('token');
        $newPassword = $this->body()->string('password') ?: $this->body()->string('new_password');

        if ($token === '') {
            $this->fail(t('auth.token_missing'), 400);
        }

        if ($newPassword === '') {
            $this->fail(t('auth.new_password_required'), 400);
        }

        $result = $this->auth->resetPasswordWithToken($token, $newPassword);

        if ($result['success']) {
            // No user context: not signed in
            AuditService::log($this->db, null, 'password_reset', 'auth', null, $result['username'] ?? 'unknown');
            return $this->ok();
        } else {
            $this->fail($result['error'], 400);
        }
    }

    // =========================================
    // 2FA endpoints
    // =========================================

    /**
     * GET /auth/2fa/status
     * Requires auth
     */
    public function get2FAStatus($params = []): ApiResponse {
        $user = $this->requireAuth();

        $twoFactorService = $this->twoFactor();

        $enabled = $twoFactorService->is2FAEnabled($user['id']);
        $backupCodesCount = $enabled ? $twoFactorService->countBackupCodes($user['id']) : 0;

        return $this->ok([
            'enabled' => $enabled,
            'backup_codes_count' => $backupCodesCount
        ]);
    }

    /** Without a stored encryption key 2FA cannot be set up: clear message instead of a generic 500 */
    private function requireTwoFactorKey(TwoFactorService $service): void {
        try {
            $service->ensureKey();
        } catch (RuntimeException $e) {
            $this->fail($e->getMessage(), 500, 'two_factor_key_unavailable');
        }
    }

    /**
     * POST /auth/2fa/setup
     * Starts the 2FA setup (secret and provisioning URI; the frontend draws the QR code)
     */
    public function setup2FA($params = []): ApiResponse {
        $user = $this->requireAuth();

        $twoFactorService = $this->twoFactor();

        if ($twoFactorService->is2FAEnabled($user['id'])) {
            $this->fail(t('auth.two_factor_already_enabled'), 400);
        }
        $this->requireTwoFactorKey($twoFactorService);

        $secret = $twoFactorService->generateSecret();

        $provisioningUri = $twoFactorService->getProvisioningUri($secret, $user['username']);

        return $this->ok([
            'secret' => $secret,
            'provisioning_uri' => $provisioningUri,
            'manual_entry_key' => $secret
        ]);
    }

    /**
     * POST /auth/2fa/verify-setup
     * Verifies the setup with a code and enables 2FA
     */
    public function verifySetup2FA($params = []): ApiResponse {
        $user = $this->requireAuth();
        $secret = $this->body()->string('secret');
        $code = $this->body()->string('code');
        $password = $this->body()->string('password');

        if ($secret === '' || $code === '' || $password === '') {
            $this->fail(t('auth.two_factor_setup_fields_required'), 400);
        }

        $twoFactorService = $this->twoFactor();

        if ($twoFactorService->is2FAEnabled($user['id'])) {
            $this->fail(t('auth.two_factor_already_enabled'), 400);
        }
        if (!$this->check2FARateLimit($user['id'])) {
            $this->fail(t('auth.two_factor_too_many_failures'), 429);
        }

        // The password confirms the owner: otherwise a hijacked session alone could
        // enable 2FA with a foreign key and lock the owner out
        $stmt = $this->db->prepare("SELECT password_hash FROM users WHERE id = ?");
        $stmt->execute([$user['id']]);
        if (!password_verify($password, (string)$stmt->fetchColumn())) {
            $this->record2FAAttempt($user['id'], false);
            $this->fail(t('auth.password_invalid'), 400);
        }

        if (!$twoFactorService->verifyCode($secret, $code)) {
            $this->record2FAAttempt($user['id'], false);
            $this->fail(t('auth.two_factor_setup_code_invalid'), 400);
        }

        $this->requireTwoFactorKey($twoFactorService);
        $twoFactorService->enable2FA($user['id'], $secret, $code);

        // Backup codes are not critical: 2FA is already active
        $backupCodes = [];
        try {
            $backupCodes = $twoFactorService->generateBackupCodes($user['id']);
        } catch (Exception $e) {
            error_log("2FA backup codes generation failed for user {$user['id']}: " . $e->getMessage());
        }

        $this->auditLog('2fa_enabled', 'auth', $user['id'], $user['username']);

        return $this->ok(['backup_codes' => $backupCodes]);
    }

    /**
     * POST /auth/2fa/disable
     * Disables 2FA, confirmed with password and current code
     */
    public function disable2FA($params = []): ApiResponse {
        $user = $this->requireAuth();
        $twoFactorService = $this->confirmWithPasswordAndCode($user);

        $twoFactorService->disable2FA($user['id']);

        $this->auditLog('2fa_disabled', 'auth', $user['id'], $user['username']);

        return $this->ok();
    }

    /**
     * POST /auth/2fa/regenerate-backup-codes
     * New backup codes, confirmed with password and current code
     */
    public function regenerateBackupCodes($params = []): ApiResponse {
        $user = $this->requireAuth();
        $twoFactorService = $this->confirmWithPasswordAndCode($user);

        $backupCodes = $twoFactorService->generateBackupCodes($user['id']);

        return $this->ok(['backup_codes' => $backupCodes]);
    }

    /**
     * POST /auth/2fa/admin-reset
     * Resets another user's 2FA, admins only
     */
    public function adminReset2FA($params = []): ApiResponse {
        $user = $this->requireAuth();

        $this->requireRole($user, self::ADMIN, t('auth.two_factor_reset_admin_only'));

        $userId = $this->body()->string('user_id');

        if ($userId === '') {
            $this->fail(t('auth.two_factor_reset_user_id_required'), 400);
        }
        // The own account only via "Mein Konto" with password and code: otherwise a
        // hijacked admin session could simply turn two-factor sign-in off
        if ((string)$userId === (string)$user['id']) {
            $this->fail(t('auth.two_factor_reset_self'), 400);
        }

        $stmt = $this->db->prepare("SELECT id, username FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $targetUser = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetUser) {
            $this->fail(t('auth.two_factor_reset_user_not_found'), 404);
        }

        $twoFactorService = $this->twoFactor();

        $twoFactorService->adminReset2FA($userId);

        $this->auditLog('2fa_admin_reset', 'auth', $userId, $targetUser['username']);

        return $this->ok(['message' => t('auth.two_factor_reset_done', ['username' => $targetUser['username']])]);
    }

    /**
     * GET /auth/2fa/users
     * All users with their 2FA status, admins only
     */
    public function get2FAUsers($params = []): ApiResponse {
        $user = $this->requireAuth();

        $this->requireRole($user, self::ADMIN, t('auth.two_factor_users_admin_only'));

        $twoFactorService = $this->twoFactor();

        $users = $twoFactorService->getAll2FAStatus();

        return $this->ok(['users' => $users]);
    }

}

