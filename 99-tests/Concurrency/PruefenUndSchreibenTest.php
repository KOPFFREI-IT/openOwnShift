<?php
/**
 * Prüfen und Schreiben unter einer Sperre: Zwischen der Prüfung (Kontingent,
 * Überschneidung) und dem Einfügen darf keine parallele Anfrage schreiben,
 * sonst überziehen zwei Urlaubsanträge das Kontingent oder zwei Zuweisungen
 * belegen dieselbe Person doppelt.
 *
 * Simuliert wird die parallele Anfrage genau vor dem Einfügen: Sie schreibt
 * über eine zweite Verbindung und muss warten (hier: scheitert nach kurzer
 * Wartezeit), solange die erste ihre Schreibtransaktion hält.
 *
 * Braucht eine Datei-DB mit zwei Verbindungen (In-Memory teilt keine Sperren).
 */

declare(strict_types=1);

namespace Tests\Concurrency;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use SqliteConnection;
use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;

/** Führt vor der ersten Anweisung, auf die $ausloeser passt, eine parallele Anfrage aus */
class VerbindungMitParallelerAnfrage extends SqliteConnection
{
    public string $ausloeser = '/^$/';
    /** @var (callable(): void)|null */
    public $paralleleAnfrage = null;
    public ?string $ergebnis = null;

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if ($this->paralleleAnfrage && $this->ergebnis === null
            && preg_match($this->ausloeser, $query)) {
            try {
                ($this->paralleleAnfrage)();
                $this->ergebnis = 'geschrieben';
            } catch (PDOException $e) {
                $this->ergebnis = 'musste warten';
            }
        }
        return parent::prepare($query, $options);
    }
}

class PruefenUndSchreibenTest extends TestCase
{
    private string $dir;
    private VerbindungMitParallelerAnfrage $db;
    private PDO $andere;
    private string|false $errorLog;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ownshift-parallel-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $datei = $this->dir . '/test.db';
        // Meldungen der Migrationen (Sicherung) nicht in die Testausgabe
        $this->errorLog = ini_get('error_log');
        ini_set('error_log', $this->dir . '/error.log');

        $this->db = new VerbindungMitParallelerAnfrage('sqlite:' . $datei, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec('PRAGMA busy_timeout=2000');
        $migration = (new \MigrationManager($this->db, BASE_PATH . '/migrations', $datei))->runMigrations();
        $this->assertTrue($migration['success']);
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('DELETE FROM public_holidays');

        $this->andere = new PDO('sqlite:' . $datei);
        $this->andere->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->andere->exec('PRAGMA busy_timeout=100');

        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b1', 'Kasse')");
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, work_days) VALUES ('ma-1', 'Anna', 40, '1,2,3,4,5')");
        $this->db->exec("INSERT INTO employee_areas (employee_id, area_id) VALUES ('ma-1', 'b1')");
    }

    protected function tearDown(): void
    {
        \Registry::set('currentUser', null);
        ini_set('error_log', $this->errorLog === false ? '' : $this->errorLog);
        unset($this->db, $this->andere);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function antwort(callable $aktion): ControllerAntwort
    {
        try {
            $antwort = $aktion();
        } catch (\ApiError $fehler) {
            $antwort = $fehler->response;
        }
        if (!$antwort instanceof \ApiResponse) {
            $this->fail('Controller hat keine Antwort zurückgegeben');
        }
        return ControllerAntwort::aus($antwort);
    }

    public function testParallelerUrlaubsantragWartetAufDieKontingentpruefung(): void
    {
        $jahr = (int)date('Y') + 1;
        $this->db->exec("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES ('ma-1', 'vacation', $jahr, 5)");
        $this->db->exec("INSERT OR REPLACE INTO settings (section, key, value) VALUES ('leave', 'auto_approve', '0')");
        // Die parallele Anfrage hat ihre Prüfung ebenfalls bestanden und legt 5 Tage an
        $this->db->ausloeser = '/^\s*INSERT INTO absences\b/';
        $this->db->paralleleAnfrage = fn() => $this->andere->exec(
            "INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES ('ma-1', 'vacation', '$jahr-06-07', '$jahr-06-11', 'requested', 5)"
        );
        \Registry::set('currentUser', ['id' => 'u-anna', 'username' => 'anna', 'role' => 'employee', 'employee_id' => 'ma-1']);
        $controller = new class($this->db) extends \LeaveController { use EingabeSetzen; };
        $controller->setInput(['type_id' => 'vacation', 'start_date' => "$jahr-08-02", 'end_date' => "$jahr-08-06", 'note' => 'Sommer']);

        $this->assertSame(200, $this->antwort(fn() => $controller->request([]))->status);

        $this->assertSame('musste warten', $this->db->ergebnis);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM absences")->fetchColumn());
    }

    /** Zwei überlappende Schichten am Montag, 11.05.2026 (KW 20) */
    private function ueberlappendeSchichten(): array
    {
        $schicht = $this->db->prepare("INSERT INTO shifts (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff) VALUES (2026, 20, 1, 'b1', ?, ?, ?, 8, 2)");
        $schicht->execute(['Früh', '06:00', '14:00']);
        $frueh = (int)$this->db->lastInsertId();
        $schicht->execute(['Mittel', '10:00', '18:00']);
        $mittel = (int)$this->db->lastInsertId();
        \Registry::set('currentUser', ['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        return [$frueh, $mittel];
    }

    public function testParalleleZuweisungWartetAufDieUeberschneidungspruefung(): void
    {
        [$frueh, $mittel] = $this->ueberlappendeSchichten();
        $this->db->ausloeser = '/^\s*INSERT INTO assignments\b/';
        $this->db->paralleleAnfrage = fn() => $this->andere->exec(
            "INSERT INTO assignments (year, week, employee_id, shift_id, date) VALUES (2026, 20, 'ma-1', $mittel, '2026-05-11')"
        );
        $controller = new class($this->db) extends \AssignmentsController { use EingabeSetzen; };
        $controller->setInput(['year' => 2026, 'week' => 20, 'employee_id' => 'ma-1', 'shift_id' => $frueh, 'date' => '2026-05-11']);

        $this->assertSame(200, $this->antwort(fn() => $controller->add())->status);

        $this->assertSame('musste warten', $this->db->ergebnis);
        $this->assertSame([$frueh], array_map('intval', $this->db->query("SELECT shift_id FROM assignments WHERE as_lead = 0")->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function testParalleleLeadZuweisungWartetAufDieUeberschneidungspruefung(): void
    {
        [$frueh, $mittel] = $this->ueberlappendeSchichten();
        // Nach der Regelprüfung liest die Zuweisung den bisherigen Lead
        $this->db->ausloeser = '/SELECT employee_id FROM assignments WHERE as_lead = 1/';
        $this->db->paralleleAnfrage = fn() => $this->andere->exec(
            "INSERT INTO assignments (year, week, employee_id, shift_id, date) VALUES (2026, 20, 'ma-1', $mittel, '2026-05-11')"
        );
        $controller = new class($this->db) extends \AssignmentsController { use EingabeSetzen; };
        $controller->setInput(['year' => 2026, 'week' => 20, 'employee_id' => 'ma-1', 'shift_id' => $frueh, 'date' => '2026-05-11']);

        $this->assertSame(200, $this->antwort(fn() => $controller->addLead())->status);

        $this->assertSame('musste warten', $this->db->ergebnis);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM assignments WHERE as_lead = 0")->fetchColumn());
    }
}
