<?php
/**
 * Der Bootstrap baut auf einer leeren oder fehlenden Datenbank das Schema auf,
 * bevor irgendetwas Einstellungen liest, und trägt die laufende Version in den
 * Versionsverlauf ein. Eine Datenbank aus einer anderen Programmlinie lehnt er ab.
 *
 * Läuft den echten Bootstrap in einem eigenen PHP-Prozess (eigene Globals/Konstanten).
 */

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use PDO;

class FreshInstallBootstrapTest extends TestCase
{
    private string $dir;

    private static function version(): string
    {
        require_once __DIR__ . '/../../api/config/version.php';
        return APP_VERSION;
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ownshift-fresh-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testBootstrapAufLeererDbBautSchemaAuf(): void
    {
        $this->assertBootstrapBautSchema($this->dir . '/fresh.db');
    }

    public function testBootstrapAufDbDateiOhneTabellenBautSchemaAuf(): void
    {
        // Rest eines frueheren, gescheiterten Requests: Datei mit SQLite-Header, aber ohne Tabellen
        $dbFile = $this->dir . '/leer.db';
        (new PDO('sqlite:' . $dbFile))->exec('PRAGMA journal_mode=WAL');
        $this->assertGreaterThan(0, filesize($dbFile));

        $this->assertBootstrapBautSchema($dbFile);
    }

    private function assertBootstrapBautSchema(string $dbFile): void
    {
        [$out, $exitCode] = $this->bootstrap($dbFile);

        $this->assertSame(0, $exitCode, $out);
        $this->assertStringContainsString('BOOTSTRAP_OK', $out);
        $this->assertStringNotContainsString('no such table', $out);

        $db = new PDO('sqlite:' . $dbFile);
        $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('settings', $tables);
        $this->assertContains('users', $tables);
        $this->assertContains('shifts', $tables);
        $this->assertSame([self::version()], $db->query("SELECT version FROM version_history")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testDatenbankEinerAnderenProgrammlinieWirdAbgelehnt(): void
    {
        // Wie eine Installation der alten Linie: Migration 001 unter anderem Namen, weitere Migrationen
        $dbFile = $this->dir . '/alt.db';
        $db = new PDO('sqlite:' . $dbFile);
        $db->exec("CREATE TABLE migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, version TEXT UNIQUE NOT NULL, name TEXT NOT NULL,
            executed_at DATETIME DEFAULT CURRENT_TIMESTAMP, execution_time_ms INTEGER)");
        $db->exec("INSERT INTO migrations (version, name) VALUES ('001', 'initial_schema'), ('002', 'rename_columns')");
        $db->exec("CREATE TABLE users (id TEXT PRIMARY KEY)");

        [$out, $exitCode] = $this->bootstrap($dbFile);

        $this->assertSame(0, $exitCode, $out);
        $this->assertStringContainsString('aus einer anderen Programmversion', $out);
        $this->assertStringNotContainsString('BOOTSTRAP_OK', $out);
        $this->assertEqualsCanonicalizing(['users', 'migrations', 'sqlite_sequence', 'migration_lock'],
            (new PDO('sqlite:' . $dbFile))->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN),
            'An der fremden Datenbank wird nichts angelegt außer den Verwaltungstabellen der Migrationen');
    }

    /** @return array{0: string, 1: int} Ausgabe und Exit-Code eines Bootstraps in eigenem Prozess */
    private function bootstrap(string $dbFile): array
    {
        $bootstrap = realpath(__DIR__ . '/../../api/bootstrap.php');
        $cmd = 'DIENSTPLAN_TEST_DB=' . escapeshellarg($dbFile) . ' '
             . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export($bootstrap, true) . '; echo "BOOTSTRAP_OK";')
             . ' 2>&1';
        exec($cmd, $output, $exitCode);
        return [implode("\n", $output), $exitCode];
    }
}
