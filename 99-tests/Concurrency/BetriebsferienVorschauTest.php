<?php
/**
 * Vorschau der Betriebsferien mit Urlaubsabzug: Sie speichert zum Vergleich
 * und rollt zurück, braucht also die Schreibsperre. Sie hält sie nur zum
 * Speichern und Vergleichen (die Konten davor liest sie ohne Sperre), nimmt
 * sie nur nach der vorigen Vorschau (Dateisperre neben der Datenbank) und
 * antwortet bei anhaltender Sperre mit 503 statt 500.
 *
 * Braucht eine Datei-DB mit zwei Verbindungen (In-Memory teilt keine Sperren).
 */

declare(strict_types=1);

namespace Tests\Concurrency;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\ControllerAntwort;

// VerbindungMitParallelerAnfrage
require_once __DIR__ . '/PruefenUndSchreibenTest.php';

class BetriebsferienVorschauTest extends TestCase
{
    private string $dir;
    private string $datei;
    private VerbindungMitParallelerAnfrage $db;
    private PDO $andere;
    private string|false $errorLog;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ownshift-vorschau-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->datei = $this->dir . '/test.db';
        $this->errorLog = ini_get('error_log');
        ini_set('error_log', $this->dir . '/error.log');

        $this->db = new VerbindungMitParallelerAnfrage('sqlite:' . $this->datei, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec('PRAGMA busy_timeout=200');
        $migration = (new \MigrationManager($this->db, BASE_PATH . '/migrations', $this->datei))->runMigrations();
        $this->assertTrue($migration['success']);
        $this->db->exec('PRAGMA foreign_keys = ON');
        // The migrations set a longer wait
        $this->db->exec('PRAGMA busy_timeout=200');
        $this->db->exec('DELETE FROM public_holidays');

        $this->andere = new PDO('sqlite:' . $this->datei);
        $this->andere->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->andere->exec('PRAGMA busy_timeout=100');

        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
        \Registry::set('currentUser', ['id' => 'planer-1', 'username' => 'planer', 'role' => 'planner']);
        $jahr = (int)date('Y') + 1;
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, work_days) VALUES ('ma-1', 'Anna', 40, '1,2,3,4,5')");
        $this->db->exec("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES ('ma-1', 'vacation', $jahr, 30)");
        $_GET = ['from' => "$jahr-07-05", 'to' => "$jahr-07-16", 'applies_to_all' => '1', 'deducts_leave' => '1'];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        \Registry::set('currentUser', null);
        \Registry::set('db_file', null);
        ini_set('error_log', $this->errorLog === false ? '' : $this->errorLog);
        unset($this->db, $this->andere);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function vorschau(): ControllerAntwort
    {
        $controller = new class($this->db) extends \CompanyHolidaysController {
            protected function previewTimeout(): float { return 0.3; }
        };
        try {
            $antwort = $controller->preview([]);
        } catch (\ApiError $fehler) {
            $antwort = $fehler->response;
        }
        return ControllerAntwort::aus($antwort);
    }

    public function testKontenDavorWerdenOhneSchreibsperreGelesen(): void
    {
        // Eine andere Anfrage speichert, während die Vorschau die Konten vor den Betriebsferien liest
        $this->db->ausloeser = '/SELECT MAX\(CAST\(substr\(end_date/';
        $this->db->paralleleAnfrage = fn() => $this->andere->exec("INSERT INTO settings (section, key, value) VALUES ('leave', 'auto_approve', '1')");

        $this->assertSame(200, $this->vorschau()->status);
        $this->assertSame('geschrieben', $this->db->ergebnis);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM company_holidays")->fetchColumn());
    }

    public function testGesperrteDatenbankErgibt503Statt500(): void
    {
        $this->andere->exec('BEGIN IMMEDIATE');
        try {
            $antwort = $this->vorschau();
        } finally {
            $this->andere->exec('ROLLBACK');
        }
        $this->assertSame(503, $antwort->status);
        $this->assertStringContainsString('gleichzeitig gespeichert', (string)$antwort->fehler());
    }

    public function testVorschauWartetAufDieVorige(): void
    {
        \Registry::set('db_file', $this->datei);
        $vorige = fopen($this->datei . '.preview-lock', 'c');
        $this->assertNotFalse($vorige);
        flock($vorige, LOCK_EX);
        try {
            $antwort = $this->vorschau();
        } finally {
            flock($vorige, LOCK_UN);
            fclose($vorige);
        }
        $this->assertSame(503, $antwort->status);

        $this->assertSame(200, $this->vorschau()->status, 'Ohne vorige Vorschau sofort');
    }

    public function testOhneDateisperrenOhneReihung(): void
    {
        // Ein Dateisystem ohne Sperren (z. B. Netzlaufwerk): flock scheitert, ohne dass jemand die Sperre hält
        \Registry::set('db_file', $this->datei);
        $versuche = 0;
        $controller = new class($this->db, $versuche) extends \CompanyHolidaysController {
            public function __construct($db, private int &$versuche) { parent::__construct($db); }
            protected function previewTimeout(): float { return 0.3; }
            protected function lockPreview($reihe, int &$belegt): bool { $this->versuche++; $belegt = 0; return false; }
        };
        $start = microtime(true);
        $antwort = ControllerAntwort::aus($controller->preview([]));

        $this->assertSame(200, $antwort->status);
        $this->assertSame(1, $versuche, 'Kein erneuter Versuch');
        $this->assertLessThan(0.3, microtime(true) - $start, 'Ohne Warten');
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM company_holidays")->fetchColumn());
    }
}
