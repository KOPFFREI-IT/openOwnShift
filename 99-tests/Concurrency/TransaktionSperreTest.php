<?php
/**
 * Transaktionen, die erst lesen und dann schreiben, dürfen nicht an einem
 * parallelen Schreiber scheitern (api/core/SqliteConnection.php).
 *
 * Mit PDOs "BEGIN" (deferred) hält die Transaktion nach dem Lesen nur einen
 * Snapshot. Schreibt dann eine andere Verbindung, scheitert der eigene
 * Schreibzugriff sofort mit "database is locked". Mit "BEGIN IMMEDIATE" hat die
 * Transaktion die Schreibsperre von Anfang an; warten muss der andere Schreiber.
 *
 * Braucht eine Datei-DB mit zwei Verbindungen (In-Memory teilt keine Sperren).
 */

declare(strict_types=1);

namespace Tests\Concurrency;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use SqliteConnection;

class TransaktionSperreTest extends TestCase
{
    private string $datei;

    protected function setUp(): void
    {
        $this->datei = tempnam(sys_get_temp_dir(), 'ownshift-tx-') . '.db';
        $db = $this->verbinde(PDO::class);
        $db->exec('CREATE TABLE schichten (id INTEGER PRIMARY KEY, name TEXT)');
        $db->exec("INSERT INTO schichten (name) VALUES ('Früh')");
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $endung) {
            @unlink($this->datei . $endung);
        }
    }

    private function verbinde(string $klasse): PDO
    {
        $db = new $klasse('sqlite:' . $this->datei);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('PRAGMA busy_timeout=200');
        return $db;
    }

    /**
     * Liest in einer Transaktion, lässt eine zweite Verbindung schreiben und
     * schreibt danach selbst.
     *
     * @return array{eigeneTransaktion: string, andererSchreiber: string}
     */
    private function lesenParallelSchreibenSchreiben(string $klasse): array
    {
        $db = $this->verbinde($klasse);
        $andere = $this->verbinde(PDO::class);
        $ergebnis = ['eigeneTransaktion' => 'ok', 'andererSchreiber' => 'ok'];

        $db->beginTransaction();
        $db->query('SELECT name FROM schichten WHERE id = 1')->fetchAll();
        try {
            $andere->exec("INSERT INTO schichten (name) VALUES ('Spät')");
        } catch (PDOException $e) {
            $ergebnis['andererSchreiber'] = 'gesperrt';
        }
        try {
            $db->exec("UPDATE schichten SET name = 'Früh 2' WHERE id = 1");
            $db->commit();
        } catch (PDOException $e) {
            $db->rollBack();
            $ergebnis['eigeneTransaktion'] = 'gesperrt';
        }
        return $ergebnis;
    }

    public function testMitDeferredTransaktionScheitertDerEigeneSchreibzugriff(): void
    {
        $this->assertSame(
            ['eigeneTransaktion' => 'gesperrt', 'andererSchreiber' => 'ok'],
            $this->lesenParallelSchreibenSchreiben(PDO::class)
        );
    }

    public function testMitSqliteConnectionWartetDerAndereSchreiber(): void
    {
        $this->assertSame(
            ['eigeneTransaktion' => 'ok', 'andererSchreiber' => 'gesperrt'],
            $this->lesenParallelSchreibenSchreiben(SqliteConnection::class)
        );
    }

    /**
     * Liest eine einzelne Zeile (Statement bleibt offen), lässt eine zweite
     * Verbindung schreiben und schreibt danach ohne Transaktion selbst.
     */
    private function einzelzeileParallelSchreibenSchreiben(string $klasse): string
    {
        $db = $this->verbinde($klasse);
        $andere = $this->verbinde(PDO::class);

        $lesen = $db->prepare('SELECT name FROM schichten WHERE id = ?');
        $lesen->execute([1]);
        $lesen->fetch();
        $andere->exec("INSERT INTO schichten (name) VALUES ('Spät')");
        try {
            $db->prepare("UPDATE schichten SET name = 'Früh 2' WHERE id = ?")->execute([1]);
            return 'ok';
        } catch (PDOException $e) {
            return 'gesperrt';
        }
    }

    public function testOffenesLeseStatementBlockiertMitPdoDenSchreibzugriff(): void
    {
        $this->assertSame('gesperrt', $this->einzelzeileParallelSchreibenSchreiben(PDO::class));
    }

    public function testSqliteConnectionSchliesstOffeneLeseStatementsVorDemSchreiben(): void
    {
        $this->assertSame('ok', $this->einzelzeileParallelSchreibenSchreiben(SqliteConnection::class));
    }

    public function testWeiterlesenNachAutomatischemSchliessenFaelltImTestbetriebAuf(): void
    {
        $db = $this->verbinde(SqliteConnection::class);
        $db->exec("INSERT INTO schichten (name) VALUES ('Spät')");
        $lesen = $db->query('SELECT name FROM schichten ORDER BY id');
        $lesen->fetch();
        $db->exec("UPDATE schichten SET name = 'X' WHERE id = 1");

        $this->expectException(\LogicException::class);
        $lesen->fetch();
    }

    public function testTransaktionsstatusWirdKorrektGemeldet(): void
    {
        $db = $this->verbinde(SqliteConnection::class);

        $this->assertFalse($db->inTransaction());
        $db->beginTransaction();
        $this->assertTrue($db->inTransaction());
        $db->rollBack();
        $this->assertFalse($db->inTransaction());
        $db->beginTransaction();
        $db->commit();
        $this->assertFalse($db->inTransaction());
    }

    public function testRollbackNachSelbstBeendeterTransaktionVerdecktKeinenFehler(): void
    {
        // Wie nach einem Fehler, bei dem SQLite die Transaktion selbst zurückrollt
        $db = $this->verbinde(SqliteConnection::class);
        $db->beginTransaction();
        $db->exec("INSERT INTO schichten (name) VALUES ('Spät')");
        $db->exec('ROLLBACK');

        $this->assertFalse($db->rollBack());
        $this->assertFalse($db->inTransaction());
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM schichten')->fetchColumn());
    }
}
