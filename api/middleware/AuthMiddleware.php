<?php
/**
 * Checks authentication for protected routes and sets the current user.
 */
class AuthMiddleware {
    /**
     * Routes that accept a token in the URL (exports open in a new window,
     * where there is no header). Only a short-lived export token is accepted
     * there, never a session token: URLs end up in logs and browser history.
     * All other routes require the Authorization header.
     */
    private static $queryTokenAllowedRoutes = [
        '/export/',
    ];

    public function handle() {
        $auth = Registry::get('auth');
        $db = Registry::get('db');

        $tokenSource = 'header'; // 'header' or 'query'

        // The Authorization header first (preferred, the token stays out of the URL)
        $token = Auth::tokenFromRequest();

        // Token in the URL: only on export routes and only as an export token
        if (!$token && isset($_GET['token']) && is_string($_GET['token']) && $_GET['token'] !== '') {
            $requestPath = $_SERVER['PATH_INFO'] ?? '';
            if (self::isQueryTokenAllowed($requestPath)) {
                $token = $_GET['token'];
                $tokenSource = 'query';
            } else {
                // Rejected so no session leaks through the URL
                error_log("Security: Query-Token rejected for route: " . $requestPath);
            }
        }

        if (!$token) {
            throw new ApiError(ApiResponse::error(t('common.login_required'), 401));
        }

        $user = $tokenSource === 'query'
            ? self::verifyExportToken($db, $auth, $token, $_SERVER['PATH_INFO'] ?? '')
            : $auth->verifySession($token);

        if (!$user) {
            throw new ApiError(ApiResponse::error(t('common.session_invalid'), 401));
        }

        // While must_change_password is set, the session only allows changing
        // the password, signing out and querying the own status: an initial or
        // temporary password opens nothing else.
        $path = '/' . ltrim($_SERVER['PATH_INFO'] ?? '', '/');
        if (self::mustBlockForPasswordChange($user, $path)) {
            throw new ApiError(ApiResponse::error(t('common.password_change_required'), 403, 'password_change_required'));
        }

        Registry::set('currentUser', $user);
    }

    /**
     * Routes still allowed while must_change_password is set: change password,
     * sign out, query the own status.
     */
    private static $passwordChangeAllowedRoutes = [
        '/auth/change-password',
        '/auth/logout',
        '/auth/me',
    ];

    /**
     * Whether a request must be blocked because of a required password change.
     * Separate method so the rule can be tested on its own.
     *
     * @param array $user  the authenticated user (a session user contains must_change_password)
     * @param string $path the requested route (with leading slash)
     * @return bool true = block (403)
     */
    public static function mustBlockForPasswordChange(array $user, string $path): bool {
        if (empty($user['must_change_password'])) {
            return false;
        }
        $normalizedPath = '/' . ltrim($path, '/');
        return !in_array($normalizedPath, self::$passwordChangeAllowedRoutes, true);
    }

    private static function isQueryTokenAllowed(string $path): bool {
        // Strict prefix match instead of substring (no accidental matches)
        $normalizedPath = '/' . ltrim($path, '/');
        foreach (self::$queryTokenAllowedRoutes as $prefix) {
            if (str_starts_with($normalizedPath, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks an export token (short-lived and bound to a scope).
     *
     * @param PDO $db
     * @param Auth $auth
     * @param string $token
     * @param string $requestPath requested route, checked against the scope
     * @return array|null user data or null
     */
    public static function verifyExportToken($db, $auth, $token, $requestPath = '') {
        try {
            // Opportunistic cleanup of expired tokens
            $db->exec("DELETE FROM export_tokens WHERE expires_at < datetime('now')");

            $stmt = $db->prepare("
                SELECT et.user_id, et.scope, et.expires_at, et.used_at
                FROM export_tokens et
                WHERE et.token = ?
                AND et.expires_at > datetime('now')
            ");
            $stmt->execute([Auth::tokenHash($token)]);
            $exportToken = $stmt->fetch(PDO::FETCH_ASSOC);
            // Close the statement: an open SELECT holds the read snapshot and the
            // UPDATE below would fail at once on parallel writes
            $stmt->closeCursor();

            if (!$exportToken) {
                return null;
            }

            // The scope must be a prefix of the route ("/export/employees" matches
            // "/export/employees/2026/4"); without a scope the token is valid nowhere
            $scope = '/' . ltrim((string)$exportToken['scope'], '/');
            $path = '/' . ltrim($requestPath, '/');
            if ($scope === '/' || strpos($path, $scope) !== 0) {
                error_log("Export-Token scope mismatch: scope={$exportToken['scope']}, path={$requestPath}");
                return null;
            }

            // Mark as used (it stays usable until it expires)
            if (!$exportToken['used_at']) {
                $updateStmt = $db->prepare("UPDATE export_tokens SET used_at = datetime('now') WHERE token = ?");
                $updateStmt->execute([Auth::tokenHash($token)]);
            }

            $stmt = $db->prepare("
                SELECT u.id, u.username, u.role, u.employee_id, u.email, u.active
                FROM users u
                LEFT JOIN employees m ON m.id = u.employee_id
                WHERE u.id = ?
                AND u.active = 1
                AND (u.employee_id IS NULL OR m.active = 1)
            ");
            $stmt->execute([$exportToken['user_id']]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            return $user ?: null;
        } catch (PDOException $e) {
            // No access on database errors

            error_log("verifyExportToken warning: " . $e->getMessage());
            return null;
        }
    }
}

