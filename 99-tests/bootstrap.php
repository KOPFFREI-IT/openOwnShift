<?php
/**
 * PHPUnit Bootstrap
 * Initialisiert die Test-Umgebung mit In-Memory SQLite
 */

declare(strict_types=1);

// Fehler anzeigen in Test-Umgebung
error_reporting(E_ALL);
ini_set('display_errors', '1');

// Basis-Pfad setzen
define('BASE_PATH', dirname(__DIR__));
define('API_PATH', BASE_PATH . '/api');
define('TESTING', true);
// Zeitzone wie die Anwendung (api/bootstrap.php)
date_default_timezone_set('Europe/Berlin');

// Composer Autoloader (falls vorhanden)
$autoload = BASE_PATH . '/vendor/autoload.php';
if (file_exists($autoload)) {
    require_once $autoload;
}

// Offene Lese-Statements vor Schreibzugriffen als Fehler melden (SqliteConnection)
putenv('OWNSHIFT_DB_STRICT=1');

// App-Klassen wie in api/bootstrap.php laden
spl_autoload_register(function (string $klasse): void {
    foreach (['core', 'controllers', 'services', 'middleware', 'helpers'] as $verzeichnis) {
        $datei = API_PATH . "/{$verzeichnis}/{$klasse}.php";
        if (file_exists($datei)) {
            require_once $datei;
            return;
        }
    }
});
require_once API_PATH . '/helpers/functions.php';

/**
 * Schema und Standarddaten aus der echten Migrationskette, als SQL-Skript.
 * Wird einmal pro Testlauf in einer temporären Datei-DB erzeugt (DDL-Migrationen
 * brauchen eine Datei) und dann für jede In-Memory-Test-DB wiederverwendet.
 */
function migratedSchemaSql(): string {
    static $sql = null;
    if ($sql !== null) {
        return $sql;
    }

    $dir = sys_get_temp_dir() . '/ownshift-test-schema-' . uniqid();
    mkdir($dir);
    $file = $dir . '/schema.db';
    $errorLog = ini_get('error_log');
    ini_set('error_log', $dir . '/error.log');

    try {
        // Verbindung wie bei einer Neuinstallation über api/bootstrap.php
        $db = new SqliteConnection('sqlite:' . $file);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('PRAGMA foreign_keys=ON');
        $result = (new MigrationManager($db, BASE_PATH . '/migrations', $file))->runMigrations();
        if (!$result['success']) {
            throw new RuntimeException('Migrationen für die Test-DB fehlgeschlagen: ' . $result['message']
                . ' ' . ($result['failed'][0]['error'] ?? ''));
        }

        $statements = [];
        $objects = $db->query("
            SELECT type, name, sql FROM sqlite_master
            WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%'
            ORDER BY CASE type WHEN 'table' THEN 0 ELSE 1 END, rowid
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($objects as $object) {
            $statements[] = $object['sql'];
            if ($object['type'] !== 'table') {
                continue;
            }
            foreach ($db->query('SELECT * FROM "' . $object['name'] . '"')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $values = array_map(fn($v) => $v === null ? 'NULL' : $db->quote((string)$v), array_values($row));
                $statements[] = 'INSERT INTO "' . $object['name'] . '" ("' . implode('", "', array_keys($row)) . '") VALUES (' . implode(', ', $values) . ')';
            }
        }
        $db = null;
        $sql = implode(";\n", $statements) . ';';
    } finally {
        ini_set('error_log', $errorLog === false ? '' : $errorLog);
        $rest = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($rest as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }

    return $sql;
}

/**
 * Erstellt eine frische In-Memory-Datenbank mit dem vollständig migrierten Schema
 */
function createTestDatabase(): PDO {
    $db = new SqliteConnection('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec(migratedSchemaSql());
    // Foreign Keys wie in Produktion (erst nach dem Laden der Standarddaten)
    $db->exec('PRAGMA foreign_keys = ON');
    return $db;
}

/**
 * Erstellt einen Test-Admin-User
 * 2FA ist standardmäßig deaktiviert für Tests
 */
function createTestAdmin(PDO $db, bool $enable2FA = false): array {
    $userId = 'test-admin-' . uniqid();
    $stmt = $db->prepare("
        INSERT INTO users (id, username, email, password_hash, role, active, must_change_password, two_factor_enabled)
        VALUES (?, ?, ?, ?, ?, 1, 0, ?)
    ");
    $passwordHash = password_hash('Test123!', PASSWORD_DEFAULT);
    $stmt->execute([$userId, 'testadmin', 'admin@test.local', $passwordHash, 'admin', $enable2FA ? 1 : 0]);
    
    return [
        'id' => $userId,
        'username' => 'testadmin',
        'email' => 'admin@test.local',
        'password' => 'Test123!',
        'role' => 'admin',
        'two_factor_enabled' => $enable2FA
    ];
}

/**
 * Erstellt einen Test-Mitarbeiter
 */
function createTestMitarbeiter(PDO $db, string $name = 'Test Mitarbeiter'): array {
    $employeeId = 'ma-' . uniqid();
    $stmt = $db->prepare("
        INSERT INTO employees (id, name, weekly_hours, can_lead, email, active, work_days)
        VALUES (?, ?, ?, ?, ?, 1, ?)
    ");
    $stmt->execute([
        $employeeId, 
        $name, 
        40, 
        0, 
        strtolower(str_replace(' ', '.', $name)) . '@test.local',
        '1,2,3,4,5'
    ]);
    
    return [
        'id' => $employeeId,
        'name' => $name,
        'weekly_hours' => 40,
    ];
}

/**
 * Erstellt einen Test-Bereich
 */
function createTestBereich(PDO $db, string $name = 'Test Bereich'): array {
    $areaId = 'bereich-' . uniqid();
    $stmt = $db->prepare("INSERT INTO areas (id, name, color) VALUES (?, ?, ?)");
    $stmt->execute([$areaId, $name, '#3b82f6']);
    
    return [
        'id' => $areaId,
        'name' => $name,
        'color' => '#3b82f6'
    ];
}

/**
 * Erstellt eine Test-Wochenschicht (in der wochenschichten-Tabelle)
 * 
 * Gibt ein Array mit 'id' (INTEGER) zurück, das als shift_id 
 * für Dienstplan-Zuweisungen verwendet werden kann.
 */
function createTestSchicht(PDO $db, string $areaId, array $options = []): array {
    $defaults = [
        'year' => 2026,
        'week' => 1,
        'weekday' => 1,
        'name' => 'Testschicht',
        'start_time' => '08:00',
        'end_time' => '16:00',
        'hours' => 8.0,
        'required_staff' => 2,
        'needs_lead' => 0,
        'color' => '#3b82f6'
    ];
    $data = array_merge($defaults, $options);
    
    $stmt = $db->prepare("
        INSERT INTO shifts (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff, needs_lead, color)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $data['year'],
        $data['week'],
        $data['weekday'],
        $areaId,
        $data['name'],
        $data['start_time'],
        $data['end_time'],
        $data['hours'],
        $data['required_staff'],
        $data['needs_lead'],
        $data['color']
    ]);
    
    $schichtId = (int) $db->lastInsertId();
    
    return array_merge(['id' => $schichtId, 'area_id' => $areaId], $data);
}

/**
 * Erstellt eine Dienstplan-Zuweisung
 */
function createTestZuweisung(PDO $db, int $jahr, int $kw, string $employeeId, string $schichtId, string $datum): int {
    $stmt = $db->prepare("
        INSERT INTO assignments (year, week, employee_id, shift_id, date)
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmt->execute([$jahr, $kw, $employeeId, $schichtId, $datum]);
    return (int) $db->lastInsertId();
}

// Globale Test-DB Variable für einfachen Zugriff
$GLOBALS['test_db'] = null;

/**
 * Gibt die aktuelle Test-DB zurück oder erstellt eine neue
 */
function getTestDb(): PDO {
    if ($GLOBALS['test_db'] === null) {
        $GLOBALS['test_db'] = createTestDatabase();
    }
    return $GLOBALS['test_db'];
}

/**
 * Setzt die Test-DB zurück (für jeden Test)
 */
function resetTestDb(): PDO {
    $GLOBALS['test_db'] = createTestDatabase();
    return $GLOBALS['test_db'];
}
