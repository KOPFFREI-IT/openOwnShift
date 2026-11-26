<?php
/**
 * Sets up the API environment: headers, autoloader, error handling,
 * database, migrations, Auth and the version history.
 */

error_reporting(E_ALL);
// Do not display errors in production, they go to logs/ (ErrorHandler)
ini_set('display_errors', 0);

// Marks files included through the API
define('INCLUDED_FROM_API', true);

// Set the time zone explicitly: date and week calculations must not depend on
// the host's php.ini (the app is built for Germany)
date_default_timezone_set('Europe/Berlin');

header('Content-Type: application/json');
// Also without mod_headers: responses must not be sniffed as another type or embedded
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

spl_autoload_register(function($class) {
    $paths = [
        __DIR__ . '/core/',
        __DIR__ . '/controllers/',
        __DIR__ . '/services/',
        __DIR__ . '/middleware/',
        __DIR__ . '/helpers/'
    ];
    
    foreach ($paths as $path) {
        $file = $path . $class . '.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }
});

// Helper functions (also t() for the messages of the ErrorHandler)
require_once __DIR__ . '/helpers/functions.php';

// CORS: only the app's own origin (scheme, host and port; is_same_origin).
// Other origins get no header, so the browser blocks them. Same-origin
// requests need no CORS header.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if (is_same_origin($origin, $_SERVER['HTTP_HOST'] ?? '', $https)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

// Preflight request (OPTIONS)
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

// Before anything else, so errors opening the database are logged too
ErrorHandler::init(__DIR__ . '/../logs/api-errors.log');


require_once __DIR__ . '/config/version.php';

// Database connection (a test database can be set through the environment)
$db_file = getenv('DIENSTPLAN_TEST_DB') ?: __DIR__ . '/../data/dienstplan.db';
// Detect a fresh install before connecting: new PDO creates the file at once
$isFreshInstall = !file_exists($db_file) || filesize($db_file) === 0;
$db = new SqliteConnection('sqlite:' . $db_file);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// WAL mode for better concurrency and performance
$db->exec('PRAGMA journal_mode=WAL');
$db->exec('PRAGMA busy_timeout=10000');
$db->exec('PRAGMA synchronous=NORMAL');

// Foreign keys are off by default in SQLite; without them ON DELETE CASCADE does nothing
$db->exec('PRAGMA foreign_keys=ON');

// A file without tables (e.g. created by a failed request) is a fresh install too
if (!$isFreshInstall) {
    $isFreshInstall = (int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")->fetchColumn() === 0;
}

$migrationManager = new MigrationManager($db, null, $db_file);

// A database from another code line (e.g. an older version with its own
// migration sequence) cannot be continued: stop with a clear message
$foreign = $migrationManager->foreignMigrations();
if ($foreign) {
    error_log('Database with unknown migrations: ' . implode(', ', array_slice($foreign, 0, 5)));
    ApiResponse::error(t('common.foreign_database'), 503, 'foreign_database')->send();
    exit;
}
// Two migration files with the same number: only one of them would ever run.
// Nothing runs until one of them is renamed.
$duplicates = $migrationManager->duplicateVersions();
if ($duplicates) {
    error_log('Migrations with the same number: ' . implode(', ', $duplicates));
    ApiResponse::error(t('migrations.duplicate_numbers', ['files' => implode(', ', $duplicates)]), 503, 'duplicate_migrations')->send();
    exit;
}

Registry::set('db', $db);
// Path of the database (also DIENSTPLAN_TEST_DB) for backups
Registry::set('db_file', $db_file);
Registry::set('migrations', $migrationManager);

// Schema: the migrations in migrations/ are the only source of the schema. A
// fresh install is migrated completely right away. Existing installations
// update through the update assistant (public/update.html); until then
// api/index.php answers other requests with 503.
if ($isFreshInstall) {
    $result = $migrationManager->runMigrations();
    if (!$result['success']) {
        error_log('Fresh install: migrations failed: ' . $result['message']);
    }
}

// Auth reads the settings in its constructor, so only after the schema exists
$auth = new Auth($db);
Registry::set('auth', $auth);

// Record a new version in the version history once the update is complete
// (before that the update assistant shows "from X to Y")
try {
    $stmt = $db->prepare("SELECT version, installed_at FROM version_history ORDER BY id DESC LIMIT 1");
    $stmt->execute();
    $latest = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $stmt->closeCursor();
    $lastVersion = $latest['version'] ?? false;

    if ($lastVersion !== APP_VERSION && !$migrationManager->hasPendingMigrations()) {
        // Only this version's section: older ones are in their own entries
        $section = defined('APP_CHANGELOG') ? preg_split('/\n\s*\n(?=v\d+\.\d+)/', APP_CHANGELOG)[0] : null;
        // Migrations run since the last version (installed_at is UTC,
        // executed_at local time)
        $since = $latest ? local_time_from_utc($latest['installed_at']) : '0000-00-00';
        $stmt = $db->prepare("SELECT version FROM migrations WHERE executed_at >= ? ORDER BY version");
        $stmt->execute([$since]);
        $ran = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt = $db->prepare("INSERT INTO version_history (version, changelog, migrations_run) VALUES (?, ?, ?)");
        $stmt->execute([APP_VERSION, $section, $ran ? json_encode($ran) : null]);

        // For the "What's new?" banner
        Registry::set('is_new_version', true);
        Registry::set('previous_version', $lastVersion ?: null);
    } else {
        Registry::set('is_new_version', false);
        Registry::set('previous_version', null);
    }
} catch (Exception $e) {
    // Without a readable version history (no schema) no new-version notice

    Registry::set('is_new_version', false);
    Registry::set('previous_version', null);
}
