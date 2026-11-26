<?php
/**
 * Base of all controllers: input, responses, transactions, sign-in and roles,
 * audit log and the request context (Registry). Business rules live in
 * api/services/, area access in AreaScope ($this->scope($user)).
 */
class BaseController {
    protected $db;
    protected $auth;
    protected $input;
    
    public function __construct(?PDO $db = null, ?Auth $auth = null) {
        $this->db = $db ?: Registry::get('db');
        $this->auth = $auth ?: Registry::get('auth');
        // A value like "5" instead of a JSON object yields no fields
        $decoded = json_decode((string)file_get_contents('php://input'), true);
        $this->input = is_array($decoded) ? $decoded : [];
    }

    /** Typed values of the JSON body (see Input) */
    protected function body(): Input {
        return new Input($this->input);
    }

    /** Typed values of the query string (see Input) */
    protected function query(): Input {
        return new Input($_GET);
    }

    /**
     * ISO year and week from route or query values; missing means the current
     * week, a week the year does not have ends with 400 (see Input::week).
     *
     * @return array{0: int, 1: int}
     */
    protected function week(mixed $year, mixed $week): array {
        return Input::week($year, $week);
    }

    /** Runs $callback in a transaction; any error rolls back and is rethrown */
    protected function transaction(callable $callback) {
        $this->db->beginTransaction();
        try {
            $result = $callback();
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            // Also on PHP errors and aborted responses nothing is saved halfway
            $this->db->rollBack();
            throw $e;
        }
    }
    
    // Response forms (docs/api.md): actions return ok(),
    // fail() ends the action by throwing ApiError.

    /** Success: { "data": ... } (docs/api.md) */
    protected function ok(mixed $data = null, int $status = 200): ApiResponse {
        return ApiResponse::data($data, $status);
    }

    /**
     * Error: { "error": { "code", "message", ...extra } }. Ends the action.
     *
     * @param array<string, mixed> $extra Further fields the caller needs (e.g. reasons)
     * @return never
     */
    protected function fail(string $message, int $status = 400, ?string $code = null, array $extra = []) {
        throw new ApiError(ApiResponse::error($message, $status, $code, $extra));
    }

    /**
     * Sends the response and closes the connection to the browser; the request
     * keeps running afterwards (e.g. for sending a mail whose duration must not
     * be measurable). Without PHP-FPM, Content-Length and a flush are enough.
     * The action then returns ApiResponse::alreadySent().
     */
    protected function respondEarly(array $data, int $code = 200): void {
        ignore_user_abort(true);
        $text = json_encode($data, ApiResponse::JSON_FLAGS);
        http_response_code($code);
        header('Content-Length: ' . strlen($text));
        header('Connection: close');
        echo $text;
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            return;
        }
        while (ob_get_level()) {
            ob_end_flush();
        }
        flush();
    }

    /**
     * Safe error response: logs the exception, answers the client with a
     * generic message, so no details (SQL, paths, internals) leak.
     *
     * @param string $genericMessage message safe to show to the user
     * @param \Exception $e the actual exception (only logged)
     * @param int $code HTTP status code
     * @param string|null $logContext optional context for error_log
     * @return never
     */

    protected function safeError(string $genericMessage, \Exception $e, int $code = 500, ?string $logContext = null) {
        $context = $logContext ?? debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? 'unknown';
        error_log("[{$context}] {$e->getMessage()}");
        $this->fail($genericMessage, $code);
    }
    
    protected function requireAuth() {
        // AuthMiddleware may already have set the user
        $existingUser = $this->currentUser();
        if ($existingUser) {
            return $existingUser;
        }

        $token = $this->getAuthToken();
        if (!$token) {
            $this->fail(t('common.login_required'), 401);
        }
        
        $user = $this->auth->verifySession($token);
        if (!$user) {
            $this->fail(t('common.session_invalid'), 401);
        }
        
        return $user;
    }
    
    protected function requireRole($user, array $allowedRoles, ?string $message = null) {
        if (!in_array($user['role'], $allowedRoles, true)) {
            $this->fail($message ?? t('common.forbidden'), 403);
        }
    }
    
    /**
     * Writes an audit log entry for the current user (wrapper around
     * AuditService::log()).
     */
    protected function auditLog(
        string $action,
        string $entityType,
        ?string $entityId = null,
        ?string $entityName = null,
        $oldData = null,
        $newData = null,
        ?array $user = null
    ) {
        $user = $user ?: $this->currentUser();
        AuditService::log($this->db, $user, $action, $entityType, $entityId, $entityName, $oldData, $newData);
    }
    
    /**
     * Validates and saves settings (Settings::save); unknown keys and invalid
     * values end with 400
     *
     * @return array<string, string> saved values for the audit log
     */
    protected function saveSettings(string $section, array $values, ?array $allowed = null): array {
        return $this->checked(fn() => Settings::save($this->db, $section, $values, $allowed));
    }

    // Role groups for requireRole(): every permission check names one of them
    /** Administrators only (system, user accounts, security) */
    protected const ADMIN = ['admin'];
    /** All of planning: master data, templates, communication, calendar */
    protected const PLANNER_ROLES = ['admin', 'planner'];
    /** Scheduling (area managers only in their areas) */
    protected const SCHEDULING_ROLES = ['admin', 'planner', 'area_manager'];
    /** Leave allowances and leave settings */
    protected const LEAVE_ALLOWANCE_ROLES = ['admin', 'planner', 'leave_manager'];
    /** The planning interface at all: deciding requests, overviews, exports */
    protected const MANAGING_ROLES = ['admin', 'planner', 'leave_manager', 'area_manager'];

    /** Area access of the user (area managers only reach their areas) */
    protected function scope(array $user): AreaScope {
        return new AreaScope($this->db, $user);
    }

    /**
     * Runs a service call and answers its rule violations:
     * InvalidArgumentException with 400, RuleConflict with 409 (the service's
     * message from the language file).
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    protected function checked(callable $call): mixed {
        try {
            return $call();
        } catch (InvalidArgumentException $e) {
            $this->fail($e->getMessage(), 400);
        } catch (RuleConflict $e) {
            $this->fail($e->getMessage(), 409);
        }
    }

    /** Sending of notifications (replaceable in tests) */
    protected function notifier(): NotificationService {
        return new NotificationService($this->db);
    }

    // Request context from the Registry (set by bootstrap.php and AuthMiddleware)

    /** User of the request as set by AuthMiddleware, null without sign-in */
    protected function currentUser(): ?array {
        return Registry::has('currentUser') ? Registry::get('currentUser') : null;
    }

    /** Path of the database file (also DIENSTPLAN_TEST_DB), null if unknown */
    protected function databaseFile(): ?string {
        return Registry::has('db_file') ? Registry::get('db_file') : null;
    }

    protected function migrationManager(): MigrationManager {
        return Registry::get('migrations');
    }

    /**
     * Whether this request registered a new version in the version history
     *
     * @return array{is_new: bool, previous: ?string}
     */
    protected function versionChange(): array {
        return [
            'is_new' => (bool)(Registry::has('is_new_version') ? Registry::get('is_new_version') : false),
            'previous' => Registry::has('previous_version') ? Registry::get('previous_version') : null,
        ];
    }

    protected function getAuthToken() {
        // Only AuthMiddleware checks tokens in the URL (export tokens for /export/)

        return Auth::tokenFromRequest();
    }
}
