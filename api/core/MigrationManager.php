<?php

// Messages come from the language files (t()), also when the manager runs on its own
require_once __DIR__ . '/../helpers/functions.php';

/**
 * Database migrations: finds new files in migrations/, runs them under a lock
 * against parallel execution and backs up the database first.
 *
 * Usage:
 *   $manager = new MigrationManager($db);
 *   $pending = $manager->checkPendingMigrations();
 *   if (!empty($pending)) {
 *       $result = $manager->runMigrations();
 *   }
 */
class MigrationManager {
    /** Subdirectory of migrations/ with the operator's own migrations */
    public const LOCAL_DIR = 'local';

    private $db;
    private $migrationsDir;
    private $dbFile;

    public function __construct($db, $migrationsDir = null, $dbFile = null) {
        $this->db = $db;
        $this->migrationsDir = $migrationsDir ?? __DIR__ . '/../../migrations';
        $this->dbFile = $dbFile ?? __DIR__ . '/../../data/dienstplan.db';
        $this->initMigrationsTable();
    }
    
    private function initMigrationsTable() {
        $this->db->exec("CREATE TABLE IF NOT EXISTS migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            version TEXT UNIQUE NOT NULL,
            name TEXT NOT NULL,
            executed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            execution_time_ms INTEGER
        )");
        
        // Lock against parallel runs
        $this->db->exec("CREATE TABLE IF NOT EXISTS migration_lock (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            locked_at DATETIME,
            locked_by TEXT,
            process_id TEXT
        )");
    }
    
    /**
     * All migration files, without server paths: the list goes to the browser
     * through the update assistant. First the core migrations of OwnShift
     * (migrations/NNN_name.sql|php, version "NNN"), then the operator's own
     * migrations (migrations/local/local_NNN_name.sql|php, version
     * "local/NNN"). Local migrations have their own numbering, so they never
     * collide with later core migrations; they run after the core ones of the
     * same update.
     *
     * @return array [['version' => '001', 'name' => 'schema', 'filename' => '001_schema.sql'], ...]
     */
    private function findMigrationFiles(bool $withDescription = true) {
        return array_merge(
            $this->findIn('', '/^(\d{3})_(.+)\.(sql|php)$/', '', $withDescription),
            $this->findIn(self::LOCAL_DIR . '/', '/^local_(\d{3})_(.+)\.(sql|php)$/', self::LOCAL_DIR . '/', $withDescription)
        );
    }

    /**
     * Migration files of one directory, sorted by number
     *
     * @return list<array{version: string, name: string, type: string, description: ?string, filename: string}>
     */
    private function findIn(string $subdir, string $pattern, string $versionPrefix, bool $withDescription): array {
        $dir = $this->migrationsDir . '/' . $subdir;
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        foreach (new DirectoryIterator($dir) as $file) {
            if ($file->isFile() && preg_match($pattern, $file->getFilename(), $matches)) {
                $files[] = [
                    'version' => $versionPrefix . $matches[1],
                    'name' => $matches[2],
                    'type' => $matches[3],
                    'description' => $withDescription ? $this->extractMigrationDescription($file->getPathname()) : null,
                    'filename' => $subdir . $file->getFilename(),
                ];
            }
        }
        usort($files, fn($a, $b) => strcmp($a['version'], $b['version']));
        return $files;
    }

    /**
     * Migration files that share their number with another one of the same
     * kind (e.g. 005_a.sql and 005_b.sql, or local_002_… twice). Only one of
     * them would ever run: once the number counts as done, the other is
     * skipped for good. Such a set of files must not be run at all.
     *
     * @return list<string> file names, sorted
     */
    public function duplicateVersions(): array {
        $byVersion = [];
        foreach ($this->findMigrationFiles(false) as $migration) {
            $byVersion[$migration['version']][] = $migration['filename'];
        }
        $duplicates = [];
        foreach ($byVersion as $files) {
            if (count($files) > 1) {
                array_push($duplicates, ...$files);
            }
        }
        sort($duplicates);
        return $duplicates;
    }

    /**
     * Description of a migration from the line "@description: text"
     * (SQL: "-- @description:", PHP: " * @description:")
     */
    private function extractMigrationDescription($filepath) {
        $content = file_get_contents($filepath);
        if ($content && preg_match('#^\s*(?:--|/?\*+)\s*@description:\s*(.+?)(?:\s*\*/)?\s*$#m', $content, $matches)) {
            return trim($matches[1]);
        }
        return null;
    }
    
    /**
     * Migrations already run
     * @return array ['001' => true, '002' => true, ...]
     */
    private function getExecutedMigrations() {
        $executed = [];
        
        $stmt = $this->db->query("SELECT version FROM migrations ORDER BY version");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $executed[$row['version']] = true;
        }
        
        return $executed;
    }
    
    /**
     * Migrations not run yet
     * @return array
     */
    public function checkPendingMigrations() {
        $allMigrations = $this->findMigrationFiles();
        $executedMigrations = $this->getExecutedMigrations();
        
        $pending = [];
        
        foreach ($allMigrations as $migration) {
            if (!isset($executedMigrations[$migration['version']])) {
                $pending[] = $migration;
            }
        }
        
        return $pending;
    }
    
    /**
     * Status of all migrations
     * @return array [['version' => '001', 'name' => '...', 'status' => 'executed|pending', 'executed_at' => '...'], ...]
     */
    public function getMigrationStatus() {
        $allMigrations = $this->findMigrationFiles();
        $executedMigrations = $this->getExecutedMigrations();
        
        $status = [];
        
        foreach ($allMigrations as $migration) {
            $version = $migration['version'];
            $isExecuted = isset($executedMigrations[$version]);
            
            $info = [
                'version' => $version,
                'name' => $migration['name'],
                'status' => $isExecuted ? 'executed' : 'pending',
                'executed_at' => null
            ];
            
            if ($isExecuted) {
                $stmt = $this->db->prepare("SELECT executed_at, execution_time_ms FROM migrations WHERE version = ?");
                $stmt->execute([$version]);
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($result) {
                    $info['executed_at'] = $result['executed_at'];
                    $info['execution_time_ms'] = $result['execution_time_ms'];
                }
            }
            
            $status[] = $info;
        }
        
        return $status;
    }
    
    /**
     * Tries to acquire the lock
     * @return bool false if another process holds it
     */
    private function acquireLock() {
        try {
            // First remove expired locks (older than 5 minutes), so a hanging
            // process does not block the system for good. Threshold computed in
            // PHP because locked_at is local time (date()).
            $threshold = date('Y-m-d H:i:s', time() - 300);
            $stmt = $this->db->prepare("DELETE FROM migration_lock WHERE id = 1 AND locked_at < ?");
            $stmt->execute([$threshold]);

            // Atomic: the primary key id=1 turns a second INSERT into a UNIQUE
            // error while the lock exists, so of parallel processes exactly one
            // wins.
            $processId = uniqid('migration_', true);
            $stmt = $this->db->prepare("INSERT INTO migration_lock (id, locked_at, locked_by, process_id) VALUES (1, ?, ?, ?)");
            $stmt->execute([date('Y-m-d H:i:s'), $_SERVER['REMOTE_ADDR'] ?? 'unknown', $processId]);

            return true;

        } catch (PDOException $e) {
            // UNIQUE constraint: another process holds the lock
            return false;
        }
    }
    
    private function releaseLock() {
        try {
            $this->db->exec("DELETE FROM migration_lock WHERE id = 1");
        } catch (Exception $e) {
            // ignored
        }
    }
    
    /**
     * Runs a single migration
     * @param array $migration
     * @return array ['success' => bool, 'error' => string|null, 'execution_time_ms' => int]
     */
    private function executeMigration($migration) {
        $startTime = microtime(true);

        try {
            if (($migration['type'] ?? 'sql') === 'php') {
                $executionTime = $this->executePhpMigration($migration, $startTime);
                return [
                    'success' => true,
                    'error' => null,
                    'execution_time_ms' => $executionTime
                ];
            }

            $sql = file_get_contents($this->migrationsDir . '/' . $migration['filename']);

            if ($sql === false) {
                throw new Exception(t('migrations.file_unreadable', ['file' => $migration['filename']]));
            }

            // Make ADD COLUMN idempotent (SQLite has no "ADD COLUMN IF NOT EXISTS"):
            // existing columns are filtered out, so a partly applied migration runs
            // through instead of failing with "duplicate column".
            $sql = $this->skipExistingAddColumns($sql);

            // Migrations with DROP TABLE or RENAME run on a separate connection
            // where foreign keys can be switched off
            $isDDLMigration = preg_match('/\b(DROP\s+TABLE|ALTER\s+TABLE\s+\w+\s+RENAME)\b/i', $sql);

            if ($isDDLMigration) {
                $ddlDb = new PDO('sqlite:' . $this->dbFile);
                $ddlDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $ddlDb->setAttribute(PDO::ATTR_TIMEOUT, 60);
                $ddlDb->exec("PRAGMA busy_timeout = 60000");
                $ddlDb->exec("PRAGMA journal_mode = WAL");

                // Foreign keys off for rebuilding tables. Must be set outside the
                // transaction, inside it the pragma has no effect.
                $ddlDb->exec("PRAGMA foreign_keys = OFF");

                // SQLite supports DDL in transactions: a failing migration is
                // rolled back completely
                $ddlDb->beginTransaction();
                try {
                    $ddlDb->exec($sql);

                    $executionTime = round((microtime(true) - $startTime) * 1000);
                    $stmt = $ddlDb->prepare("INSERT INTO migrations (version, name, executed_at, execution_time_ms) VALUES (?, ?, ?, ?)");
                    $stmt->execute([
                        $migration['version'],
                        $migration['name'],
                        date('Y-m-d H:i:s'),
                        $executionTime
                    ]);

                    $ddlDb->commit();
                } catch (Exception $e) {
                    if ($ddlDb->inTransaction()) {
                        $ddlDb->rollBack();
                    }
                    throw $e;
                } finally {
                    // Foreign keys on again (outside the transaction)
                    $ddlDb->exec("PRAGMA foreign_keys = ON");
                }

                $ddlDb = null;
            } else {
                // Other migrations: in a transaction on the main connection
                $this->db->setAttribute(PDO::ATTR_TIMEOUT, 30);
                $this->db->exec("PRAGMA busy_timeout = 30000");

                $this->db->beginTransaction();

                $this->db->exec($sql);

                $executionTime = round((microtime(true) - $startTime) * 1000);
                $stmt = $this->db->prepare("INSERT INTO migrations (version, name, executed_at, execution_time_ms) VALUES (?, ?, ?, ?)");
                $stmt->execute([
                    $migration['version'],
                    $migration['name'],
                    date('Y-m-d H:i:s'),
                    $executionTime
                ]);

                $this->db->commit();
            }

            return [
                'success' => true,
                'error' => null,
                'execution_time_ms' => $executionTime
            ];

        } catch (Exception $e) {
            // Only a transaction on the main connection can still be open
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            $executionTime = round((microtime(true) - $startTime) * 1000);
            error_log("Migration {$migration['filename']} failed: " . $e->getMessage());

            return [
                'success' => false,
                'error' => $e->getMessage(),
                'execution_time_ms' => $executionTime
            ];
        }
    }

    /**
     * Runs a PHP migration. The file returns a function that receives the
     * database connection: return function (PDO $db): void { ... };
     * For data corrections that cannot be expressed in SQL. Runs in a
     * transaction; if the function throws, it is rolled back and not marked.
     *
     * @return int execution time in ms
     */
    private function executePhpMigration(array $migration, float $startTime): int {
        self::loadApplicationCode();
        $callback = require $this->migrationsDir . '/' . $migration['filename'];
        if (!is_callable($callback)) {
            throw new Exception(t('migrations.php_not_callable', ['file' => $migration['filename']]));
        }

        $this->db->beginTransaction();
        try {
            $callback($this->db);

            $executionTime = (int)round((microtime(true) - $startTime) * 1000);
            $stmt = $this->db->prepare("INSERT INTO migrations (version, name, executed_at, execution_time_ms) VALUES (?, ?, ?, ?)");
            $stmt->execute([$migration['version'], $migration['name'], date('Y-m-d H:i:s'), $executionTime]);

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw new Exception($e->getMessage(), 0, $e);
        }

        return $executionTime;
    }

    /**
     * PHP migrations may use services and helper functions of the application;
     * they are loaded here because migrations also run without
     * api/bootstrap.php (setup.php, 99-tests/migrate-test-db.sh)
     */
    private static function loadApplicationCode(): void {
        $api = __DIR__ . '/..';
        require_once $api . '/helpers/functions.php';
        static $registered = false;
        if (!$registered) {
            spl_autoload_register(function (string $class) use ($api) {
                foreach (['core', 'services', 'helpers'] as $folder) {
                    if (is_file($file = "$api/$folder/$class.php")) {
                        require_once $file;
                        return;
                    }
                }
            });
            $registered = true;
        }
    }

    /**
     * Replaces "ALTER TABLE t ADD COLUMN c ..." statements with a comment if the
     * column already exists. Makes ADD COLUMN migrations idempotent, since
     * SQLite has no "ADD COLUMN IF NOT EXISTS".
     */
    private function skipExistingAddColumns($sql) {
        return preg_replace_callback(
            '/ALTER\s+TABLE\s+[`"]?(\w+)[`"]?\s+ADD\s+(?:COLUMN\s+)?[`"]?(\w+)[`"]?[^;]*;/i',
            function ($m) {
                $table = $m[1];
                $column = $m[2];
                if ($this->columnExists($table, $column)) {
                    return "-- [MigrationManager] skipped: column {$table}.{$column} already exists";
                }
                return $m[0];
            },
            $sql
        );
    }

    /**
     * Whether a column exists in a table. $table matches \w+ and is therefore
     * safe to interpolate; PRAGMA allows no bound parameter for the table name.
     */
    private function columnExists($table, $column) {
        if (!preg_match('/^\w+$/', $table)) {
            return false;
        }
        try {
            $stmt = $this->db->query("PRAGMA table_info(" . $table . ")");
            if ($stmt === false) {
                return false;
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
                if (strcasecmp($col['name'], $column) === 0) {
                    return true;
                }
            }
        } catch (Exception $e) {
            // Table does not exist (yet), so neither does the column
            return false;
        }
        return false;
    }

    /**
     * Backs up the database to data/backups/ before the migrations.
     *
     * @return string|null path of the backup or null if none was possible
     */
    private function createPreMigrationBackup() {
        if (!file_exists($this->dbFile)) {
            return null;
        }

        // Only the web server user may read the backups, like the database itself
        $backupDir = dirname($this->dbFile) . '/backups';
        if (!is_dir($backupDir)) {
            mkdir($backupDir, 0700, true);
        }
        // VACUUM INTO does not overwrite: tell apart two backups in the same second
        $name = $backupDir . '/pre-migration_' . date('Y-m-d_H-i-s');
        $backupFile = $name . '.db';
        for ($i = 2; file_exists($backupFile); $i++) {
            $backupFile = "{$name}_{$i}.db";
        }

        try {
            self::backupTo($this->db, $this->dbFile, $backupFile);
            chmod($backupFile, 0600);
            // The copy is taken under our own lock; restored as it is, it would
            // block the next update for five minutes
            $copy = new PDO('sqlite:' . $backupFile);
            $copy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $copy->exec('DELETE FROM migration_lock');
            $copy = null;
        } catch (Exception $e) {
            error_log("Pre-migration backup failed: " . $e->getMessage());
            if (is_file($backupFile)) {
                unlink($backupFile);
            }
            return null;
        }
        $this->cleanupOldBackups($backupDir, 5);
        return $backupFile;
    }

    /**
     * Consistent copy even during other requests: VACUUM INTO reads a snapshot.
     * Older SQLite versions (before 3.27) copy the file after the WAL is fully
     * checkpointed; if another reader holds it, the copy would lack the latest
     * changes, so there is no backup then.
     * Also used for the backup download (SystemController).
     *
     * @throws PDOException|RuntimeException if no consistent copy could be written
     */
    public static function backupTo(PDO $db, string $dbFile, string $target): void {
        try {
            $db->prepare('VACUUM INTO ?')->execute([$target]);
            return;
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'syntax error') === false) {
                throw $e;
            }
        }
        $stmt = $db->query('PRAGMA wal_checkpoint(TRUNCATE)');
        $checkpoint = $stmt->fetch(PDO::FETCH_NUM);
        $stmt->closeCursor();
        if ($checkpoint && (int)$checkpoint[0] !== 0) {
            throw new RuntimeException(t('migrations.wal_busy'));
        }
        if (!copy($dbFile, $target)) {
            throw new RuntimeException(t('migrations.copy_failed', ['target' => $target]));
        }
    }

    /**
     * Removes old backup files (keeps the newest $keep)
     */
    private function cleanupOldBackups($backupDir, $keep = 5) {
        $files = glob($backupDir . '/pre-migration_*.db');
        if (!$files || count($files) <= $keep) {
            return;
        }

        // Newest first
        usort($files, function($a, $b) {
            return filemtime($b) - filemtime($a);
        });

        for ($i = $keep; $i < count($files); $i++) {
            @unlink($files[$i]);
        }
    }

    /**
     * Runs all pending migrations after backing up the database.
     *
     * @param bool $dryRun only report what would run
     * @return array ['success' => bool, 'executed' => array, 'failed' => array, 'message' => string]
     */
    public function runMigrations($dryRun = false) {
        $duplicates = $this->duplicateVersions();
        if ($duplicates) {
            return [
                'success' => false,
                'executed' => [],
                'failed' => [],
                'message' => t('migrations.duplicate_numbers', ['files' => implode(', ', $duplicates)])
            ];
        }
        if (!$this->acquireLock()) {
            return [
                'success' => false,
                'executed' => [],
                'failed' => [],
                'message' => t('migrations.locked')
            ];
        }

        try {
            $pending = $this->checkPendingMigrations();

            if (empty($pending)) {
                $this->releaseLock();
                return [
                    'success' => true,
                    'executed' => [],
                    'failed' => [],
                    'message' => t('migrations.none_pending')
                ];
            }

            if ($dryRun) {
                $this->releaseLock();
                return [
                    'success' => true,
                    'executed' => $pending,
                    'failed' => [],
                    'message' => t('migrations.dry_run', ['count' => count($pending)])
                ];
            }

            // Backup before the migrations; without one it goes on, the update
            // assistant downloaded one before. A fresh install (no migration
            // run yet) has nothing to back up.
            if ($this->getExecutedMigrations() && $this->createPreMigrationBackup() === null) {
                error_log("Warning: could not create a pre-migration backup");
            }

            $executed = [];
            $failed = [];

            foreach ($pending as $migration) {
                $result = $this->executeMigration($migration);

                if ($result['success']) {
                    $executed[] = array_merge($migration, $result);
                } else {
                    $failed[] = array_merge($migration, $result);
                    // Stop at the first failure
                    break;
                }
            }

            $this->releaseLock();

            $success = empty($failed);
            $message = $success
                ? t('migrations.executed', ['count' => count($executed)])
                : t('migrations.failed', ['name' => $failed[0]['name']]);

            return [
                'success' => $success,
                'executed' => $executed,
                'failed' => $failed,
                'message' => $message
            ];

        } catch (Exception $e) {
            $this->releaseLock();
            error_log('Running migrations failed: ' . $e->getMessage());

            return [
                'success' => false,
                'executed' => [],
                'failed' => [],
                'message' => t('migrations.error', ['message' => $e->getMessage()])
            ];
        }
    }
    
    /**
     * Executed migrations that do not exist in migrations/ (under this name):
     * the database then comes from another code line and cannot be continued
     * with this version.
     *
     * @return list<string> "version_name" per foreign migration
     */
    public function foreignMigrations(): array {
        $known = [];
        foreach ($this->findMigrationFiles(false) as $migration) {
            $known[$migration['version'] . '_' . $migration['name']] = true;
        }
        $foreign = [];
        foreach ($this->db->query("SELECT version, name FROM migrations ORDER BY version")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!isset($known[$row['version'] . '_' . $row['name']])) {
                $foreign[] = $row['version'] . '_' . $row['name'];
            }
        }
        return $foreign;
    }

    /**
     * @return bool
     */

    public function hasPendingMigrations() {
        $executed = $this->getExecutedMigrations();
        foreach ($this->findMigrationFiles(false) as $migration) {
            if (!isset($executed[$migration['version']])) {
                return true;
            }
        }
        return false;
    }
    
}

