<?php
/**
 * SystemController: version, backup and database updates. All routes stay
 * reachable while migrations are pending (api/index.php) so the update
 * assistant (public/update.html) can work.
 */
class SystemController extends BaseController {
    /**
     * GET /system/migrations
     * Pending migrations. Without sign-in only has_pending and the count (the
     * login page uses it to redirect to the update assistant); the list of
     * migrations only for admins.
     */
    public function migrations($params = []): ApiResponse {
        $manager = $this->migrationManager();
        try {
            $pending = $manager->checkPendingMigrations();
            $user = $this->signedInUser();
            $all = $user && ($user['role'] ?? '') === 'admin' ? $manager->getMigrationStatus() : null;
        } catch (Exception $e) {
            $this->safeError(t('common.migrations_check_failed'), $e, 500, 'checking migrations');
        }
        return $this->ok([
            'has_pending' => !empty($pending),
            'pending_count' => count($pending),
            'pending' => $all !== null ? $pending : [],
            'all_migrations' => $all ?? [],
        ]);
    }

    /**
     * POST /system/migrations/run
     * Runs pending migrations. Admins only: before the update the assistant
     * downloads a backup with all password hashes, which only admins may get.
     * An admin with an initial or temporary password is already stopped by
     * the AuthMiddleware. { dry_run: true } only simulates.
     */
    public function runMigrations($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('common.migrations_admin_only'));
        $dryRun = $this->body()->bool('dry_run');

        $manager = $this->migrationManager();
        try {
            // Nothing pending: run nothing (and create no backup)
            $result = $manager->checkPendingMigrations()
                ? $manager->runMigrations($dryRun)
                : ['success' => true, 'executed' => [], 'failed' => [], 'message' => t('common.migrations_none')];
        } catch (Exception $e) {
            error_log('Running migrations failed: ' . $e->getMessage());
            $result = ['success' => false, 'executed' => [], 'failed' => [], 'message' => t('common.migrations_failed')];
        }

        $details = ['executed' => $result['executed'], 'failed' => $result['failed']];
        if (!$result['success']) {
            $this->fail($result['message'], 500, 'migration_failed', $details);
        }
        return $this->ok($details + ['message' => $result['message']]);
    }

    /** User of the session in the Authorization header, or null (for routes without AuthMiddleware) */
    private function signedInUser(): ?array {
        $token = Auth::tokenFromRequest();
        if (!$token) {
            return null;
        }
        try {
            return $this->auth->verifySession($token) ?: null;
        } catch (Exception $e) {
            // The public answer must not fail because of a broken session
            error_log('Session could not be verified: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * GET /system/version
     * Version details (changelog, history, exact versions) only for signed-in
     * users; anonymous requests get a minimal answer so the version does not leak.
     */
    public function getVersion($params = []): ApiResponse {
        $user = $this->signedInUser();
        if (!$user) {
            return $this->ok([
                'current_version' => null,
                'installed_version' => null,
                'previous_version' => null,
                'is_new_version' => false,
                'changelog' => null,
                'history' => []
            ]);
        }

        $currentVersion = defined('APP_VERSION') ? APP_VERSION : 'unknown';
        $changelog = defined('APP_CHANGELOG') ? APP_CHANGELOG : null;
        
        $installedVersion = null;
        $previousVersion = null;
        $versionHistory = [];
        $isNewVersion = false;
        
        try {
            // Last 5 versions for the changelog
            $stmtHistory = $this->db->prepare("SELECT version, installed_at, changelog, migrations_run FROM version_history ORDER BY id DESC LIMIT 5");
            $stmtHistory->execute();
            $versionHistory = $stmtHistory->fetchAll(PDO::FETCH_ASSOC);
            // Only admins see which database updates ran
            foreach ($versionHistory as &$entry) {
                $migrations = json_decode((string)$entry['migrations_run'], true);
                $entry['migrations_run'] = $user['role'] === 'admin' && is_array($migrations) ? $migrations : null;
            }
            unset($entry);

            if (!empty($versionHistory)) {
                $lastEntry = $versionHistory[0];
                $installedVersion = $lastEntry['version'];
                
                // New version: just registered
                ['is_new' => $isNewVersion, 'previous' => $previousVersion] = $this->versionChange();
            }
            
        } catch (Exception $e) {
            // History not readable: answer without a new-version notice
            error_log("Version check error: " . $e->getMessage());
        }
        
        return $this->ok([
            'current_version' => $currentVersion,
            'installed_version' => $installedVersion,
            'previous_version' => $previousVersion,
            'is_new_version' => $isNewVersion,
            'changelog' => $changelog,
            'history' => $versionHistory
        ]);
    }
    

    /**
     * GET /system/warnings (admin only)
     * Problems of the installation the admin must fix, shown after sign-in:
     * an encryption key that is missing although data encrypted with it
     * exists (2FA secrets, SMTP password). Reads only, never creates a key.
     *
     * @return ApiResponse list of { code, message }
     */
    public function warnings($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $warnings = [];
        $secrets = (int)$this->db->query("SELECT COUNT(*) FROM users WHERE two_factor_secret IS NOT NULL AND two_factor_secret <> ''")->fetchColumn();
        if ($secrets > 0) {
            try {
                // With secrets present this only reads the key
                $this->twoFactor()->ensureKey();
            } catch (RuntimeException $e) {
                $warnings[] = ['code' => 'two_factor_key', 'message' => $e->getMessage()];
            }
        }
        $mail = Settings::all($this->db, 'mail');
        if ($mail['enabled'] === '1' && $mail['password'] !== '') {
            try {
                // Decrypts the stored password; never creates a key
                new EmailService($this->db);
            } catch (RuntimeException $e) {
                $warnings[] = ['code' => 'smtp_key', 'message' => $e->getMessage()];
            }
        }
        return $this->ok($warnings);
    }

    /** Service of the two-factor sign-in (tests use their own key file) */
    protected function twoFactor(): TwoFactorService {
        require_once __DIR__ . '/../services/TwoFactorService.php';
        return new TwoFactorService($this->db);
    }

    /** GET /system/backup: download a database backup (admin only) */
    public function downloadBackup($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('settings.admin_only_backup'));

        // Path from the registry (respects DIENSTPLAN_TEST_DB)
        $dbPath = $this->databaseFile() ?: (__DIR__ . '/../../data/dienstplan.db');
        if (!file_exists($dbPath)) {
            $this->fail(t('settings.database_missing'), 404);
        }

        // Consistent copy next to the database (data/ is not public): VACUUM INTO
        // writes a snapshot, older SQLite versions copy after checkpointing the
        // WAL. Never the live file itself: it may change while it is sent.
        $copy = dirname($dbPath) . '/backup-' . bin2hex(random_bytes(8)) . '.db';
        // Clean up also on errors and aborted downloads
        register_shutdown_function(function () use ($copy) {
            if (is_file($copy)) {
                unlink($copy);
            }
        });
        try {
            MigrationManager::backupTo($this->db, $dbPath, $copy);
            chmod($copy, 0600);
        } catch (\Exception $e) {
            error_log('Backup failed: ' . $e->getMessage());
            if (is_file($copy)) {
                unlink($copy);
            }
            $this->fail(t('settings.backup_failed'), 500, 'backup_failed');
        }
        clearstatcache(true, $copy);

        $this->auditLog('backup_download', 'system', null, t('audit.backup'), null, ['size' => filesize($copy)]);

        return ApiResponse::file($copy, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="backup_dienstplan_' . date('Y-m-d_H-i-s') . '.db"',
            'Cache-Control' => 'no-cache, must-revalidate',
            'Pragma' => 'no-cache',
        ]);
    }
}
