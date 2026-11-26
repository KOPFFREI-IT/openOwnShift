<?php
/**
 * Unit Tests für MigrationManager (Robustheit)
 *
 * Testet:
 * - ADD COLUMN ist idempotent (bereits vorhandene Spalten werden übersprungen,
 *   der Rest der Migration läuft trotzdem durch)
 * - echte Fehler markieren die Migration NICHT als ausgeführt (kein stiller
 *   Halb-Migrations-Zustand)
 * - DDL-Migrationen (DROP/RENAME) laufen transaktional (Rollback bei Abbruch)
 * - Lock ist atomar / respektiert und verfällt nach Ablauf
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase as BaseTestCase;
use MigrationManager;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;


class MigrationManagerTest extends BaseTestCase
{
    private string $dbFile;
    private string $migrationsDir;
    private ?PDO $db = null;
    private string $errorLog;
    private $prevErrorLog;

    protected function setUp(): void
    {
        parent::setUp();
        // MigrationManager loggt via error_log() (z.B. Backup-Pfad). Im strikten
        // Output-Modus von PHPUnit sonst als "unexpected output" gewertet. Wir
        // deklarieren daher explizit, dass beliebige Ausgabe erwartet ist.
        $this->expectOutputRegex('/.*/s');
        $this->errorLog = tempnam(sys_get_temp_dir(), 'mmlog_');
        $this->prevErrorLog = ini_get('error_log');
        ini_set('error_log', $this->errorLog);

        $this->dbFile = tempnam(sys_get_temp_dir(), 'mmtest_') . '.db';
        $this->migrationsDir = sys_get_temp_dir() . '/mmtest_migrations_' . uniqid();
        mkdir($this->migrationsDir);

        $this->db = new PDO('sqlite:' . $this->dbFile);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec('PRAGMA busy_timeout=10000');
    }

    protected function tearDown(): void
    {
        $this->db = null;
        @unlink($this->dbFile);
        @unlink($this->dbFile . '-wal');
        @unlink($this->dbFile . '-shm');
        exec('rm -rf ' . escapeshellarg($this->migrationsDir));
        // Von der Migration angelegtes Backup-Verzeichnis aufräumen
        $backupDir = dirname($this->dbFile) . '/backups';
        if (is_dir($backupDir)) {
            foreach (glob($backupDir . '/pre-migration_*.db') as $f) {
                @unlink($f);
            }
        }
        ini_set('error_log', $this->prevErrorLog === false ? '' : (string)$this->prevErrorLog);
        @unlink($this->errorLog);
        parent::tearDown();
    }

    private function writeMigration(string $version, string $name, string $sql): void
    {
        file_put_contents($this->migrationsDir . "/{$version}_{$name}.sql", $sql);
    }

    private function manager(): MigrationManager
    {
        return new MigrationManager($this->db, $this->migrationsDir, $this->dbFile);
    }

    /**
     * Führt runMigrations() aus und schluckt die error_log()-Ausgaben
     * (Backup-Pfad etc.), die PHPUnit sonst als "unexpected output" wertet.
     */
    private function runMig(MigrationManager $m): array
    {
        ob_start();
        try {
            return $m->runMigrations();
        } finally {
            ob_end_clean();
        }
    }

    private function executedVersions(): array
    {
        $out = [];
        $stmt = $this->db->query("SELECT version FROM migrations ORDER BY version");
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $v) {
            $out[] = $v;
        }
        return $out;
    }

    private function columnExists(string $table, string $col): bool
    {
        foreach ($this->db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (strcasecmp($c['name'], $col) === 0) {
                return true;
            }
        }
        return false;
    }

    private function tableExists(string $table): bool
    {
        $stmt = $this->db->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }

    public function testAddColumnIsIdempotentAndRestOfMigrationStillRuns(): void
    {
        // Ausgangslage: Tabelle mit bereits vorhandener Spalte "a"
        $this->db->exec("CREATE TABLE t1 (id INTEGER PRIMARY KEY, a TEXT)");

        // Migration versucht dieselbe Spalte erneut anzulegen UND legt eine neue Tabelle an
        $this->writeMigration('050', 'mixed', "
            ALTER TABLE t1 ADD COLUMN a TEXT;
            CREATE TABLE t2 (id INTEGER PRIMARY KEY);
        ");

        $result = $this->runMig($this->manager());

        $this->assertTrue($result['success'], 'Migration sollte trotz bereits vorhandener Spalte erfolgreich sein');
        $this->assertContains('050', $this->executedVersions(), 'Migration 050 sollte als ausgeführt markiert sein');
        $this->assertTrue($this->tableExists('t2'), 'Das zweite Statement (CREATE TABLE t2) muss trotz übersprungenem ADD COLUMN ausgeführt worden sein');
    }

    public function testErgebnisNenntKeineServerpfade(): void
    {
        // Der Update-Assistent zeigt das Ergebnis im Browser
        $this->writeMigration('050', 'tabelle', 'CREATE TABLE t1 (id INTEGER PRIMARY KEY);');
        $manager = $this->manager();

        $ausgabe = json_encode([$manager->checkPendingMigrations(), $this->runMig($manager)]);

        $this->assertStringContainsString('050_tabelle.sql', $ausgabe);
        $this->assertStringNotContainsString(trim(json_encode($this->migrationsDir), '"'), $ausgabe);
    }

    public function testPureRepeatedAddColumnSucceedsWithoutError(): void
    {
        // 031-Repair-Szenario: Migration besteht nur aus bereits vorhandenen Spalten
        $this->db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, two_factor_secret TEXT, two_factor_enabled INTEGER)");

        $this->writeMigration('031', 'repair', "
            ALTER TABLE users ADD COLUMN two_factor_secret TEXT;
            ALTER TABLE users ADD COLUMN two_factor_enabled INTEGER DEFAULT 0;
        ");

        $result = $this->runMig($this->manager());

        $this->assertTrue($result['success']);
        $this->assertContains('031', $this->executedVersions());
    }

    public function testGenuineErrorDoesNotMarkMigrationAsExecuted(): void
    {
        // Migration mit echtem Fehler (Verweis auf nicht existierende Tabelle)
        $this->writeMigration('060', 'broken', "
            CREATE TABLE ok_table (id INTEGER PRIMARY KEY);
            INSERT INTO does_not_exist (x) VALUES (1);
        ");

        $result = $this->runMig($this->manager());

        $this->assertFalse($result['success'], 'Echter Fehler darf nicht als Erfolg gewertet werden');
        $this->assertNotContains('060', $this->executedVersions(), 'Fehlgeschlagene Migration darf NICHT markiert werden');
        $this->assertFalse($this->tableExists('ok_table'), 'Transaktion muss zurückgerollt sein (ok_table darf nicht existieren)');
    }

    public function testDdlMigrationRollsBackOnFailure(): void
    {
        // DROP TABLE -> DDL-Pfad. Zweites Statement schlägt fehl -> alles zurückrollen.
        $this->db->exec("CREATE TABLE keep_me (id INTEGER PRIMARY KEY)");
        $this->writeMigration('061', 'ddl_fail', "
            DROP TABLE keep_me;
            DROP TABLE also_missing_xyz;
        ");

        $result = $this->runMig($this->manager());

        $this->assertFalse($result['success']);
        $this->assertNotContains('061', $this->executedVersions());
        $this->assertTrue($this->tableExists('keep_me'), 'DDL-Migration muss transaktional zurückgerollt werden - keep_me darf nicht gedroppt sein');
    }

    public function testDdlMigrationSucceeds(): void
    {
        $this->db->exec("CREATE TABLE alt (id INTEGER PRIMARY KEY)");
        $this->writeMigration('062', 'rename', "ALTER TABLE alt RENAME TO neu;");

        $result = $this->runMig($this->manager());

        $this->assertTrue($result['success']);
        $this->assertContains('062', $this->executedVersions());
        $this->assertTrue($this->tableExists('neu'));
        $this->assertFalse($this->tableExists('alt'));
    }

    public function testPhpMigrationRunsInOrderAfterSqlMigration(): void
    {
        $this->writeMigration('070', 'tabelle', "CREATE TABLE werte (id INTEGER PRIMARY KEY, wert INTEGER);");
        file_put_contents($this->migrationsDir . '/071_daten.php', '<?php
            /** @description: Füllt die Tabelle werte */
            return function (PDO $db): void {
                $db->exec("INSERT INTO werte (wert) VALUES (42)");
            };
        ');

        $manager = $this->manager();
        $pending = $manager->checkPendingMigrations();
        $this->assertSame(['070', '071'], array_column($pending, 'version'));
        $this->assertSame('Füllt die Tabelle werte', $pending[1]['description']);

        $result = $this->runMig($manager);

        $this->assertTrue($result['success']);
        $this->assertSame(['070', '071'], $this->executedVersions());
        $this->assertSame(42, (int)$this->db->query("SELECT wert FROM werte")->fetchColumn());
    }

    /** Eigene Migration des Betreibers in migrations/local/ */
    private function writeLocalMigration(string $nummer, string $name, string $sql): void
    {
        @mkdir($this->migrationsDir . '/local');
        file_put_contents($this->migrationsDir . "/local/local_{$nummer}_{$name}.sql", $sql);
    }

    public function testLokaleMigrationenLaufenNachDenKernMigrationenMitEigenemSchluessel(): void
    {
        $this->writeMigration('001', 'schema', "-- @description: Grundschema\nCREATE TABLE daten (id INTEGER PRIMARY KEY);");
        $this->writeLocalMigration('001', 'telefon', "-- @description: Telefonnummer\nALTER TABLE daten ADD COLUMN telefon TEXT;");
        // Not in the local namespace: ignored
        file_put_contents($this->migrationsDir . '/local/002_falsch.sql', 'CREATE TABLE falsch (id INTEGER);');
        file_put_contents($this->migrationsDir . '/local/README.md', 'Eigene Migrationen');

        $manager = $this->manager();
        $pending = $manager->checkPendingMigrations();
        $this->assertSame(['001', 'local/001'], array_column($pending, 'version'));
        $this->assertSame(['schema', 'telefon'], array_column($pending, 'name'));
        $this->assertSame('Telefonnummer', $pending[1]['description']);
        $this->assertSame('local/local_001_telefon.sql', $pending[1]['filename']);

        $this->assertTrue($this->runMig($manager)['success']);
        $this->assertSame(['001', 'local/001'], $this->executedVersions());
        $this->assertTrue($this->columnExistsIn('daten', 'telefon'));
        $this->assertFalse($this->tableExists('falsch'));
        $this->assertSame([], $manager->foreignMigrations());
        $this->assertSame(['executed', 'executed'], array_column($manager->getMigrationStatus(), 'status'));
    }

    public function testKuenftigeKernMigrationMitGleicherNummerKollidiertNicht(): void
    {
        $this->writeMigration('001', 'schema', 'CREATE TABLE daten (id INTEGER PRIMARY KEY);');
        $this->writeLocalMigration('001', 'eigene_tabelle', 'CREATE TABLE eigene (id INTEGER PRIMARY KEY);');
        $this->assertTrue($this->runMig($this->manager())['success']);

        // The next OwnShift version brings its own 002, and the operator adds local 002
        $this->writeMigration('002', 'kern', 'CREATE TABLE kern (id INTEGER PRIMARY KEY);');
        $this->writeLocalMigration('002', 'noch_eine', 'CREATE TABLE noch_eine (id INTEGER PRIMARY KEY);');
        $manager = $this->manager();
        $this->assertSame(['002', 'local/002'], array_column($manager->checkPendingMigrations(), 'version'));
        $this->assertTrue($this->runMig($manager)['success']);
        $this->assertSame(['001', '002', 'local/001', 'local/002'], $this->executedVersions());
        $this->assertTrue($this->tableExists('kern'));
        $this->assertTrue($this->tableExists('noch_eine'));
        $this->assertSame([], $manager->foreignMigrations());
        $this->assertFalse($manager->hasPendingMigrations());
    }

    public function testFehlendeLokaleMigrationGiltAlsFremd(): void
    {
        $this->writeMigration('001', 'schema', 'CREATE TABLE daten (id INTEGER PRIMARY KEY);');
        $this->writeLocalMigration('001', 'eigene', 'CREATE TABLE eigene (id INTEGER PRIMARY KEY);');
        $this->assertTrue($this->runMig($this->manager())['success']);

        // Code without the operator's adaptations must not continue the database
        unlink($this->migrationsDir . '/local/local_001_eigene.sql');
        $this->assertSame(['local/001_eigene'], $this->manager()->foreignMigrations());
    }

    private function columnExistsIn(string $tabelle, string $spalte): bool
    {
        return in_array($spalte, $this->db->query("SELECT name FROM pragma_table_info('$tabelle')")->fetchAll(PDO::FETCH_COLUMN), true);
    }

    public function testJedeMigrationHatEineBeschreibung(): void
    {
        $ohne = [];
        $dateien = array_merge(
            glob(BASE_PATH . '/migrations/[0-9][0-9][0-9]_*.{sql,php}', GLOB_BRACE) ?: [],
            glob(BASE_PATH . '/migrations/local/local_[0-9][0-9][0-9]_*.{sql,php}', GLOB_BRACE) ?: []
        );
        foreach ($dateien as $datei) {
            if (!preg_match('#^\s*(?:--|/?\*+)\s*@description:\s*\S#m', (string)file_get_contents($datei))) {
                $ohne[] = basename($datei);
            }
        }
        $this->assertSame([], $ohne, 'Der Update-Assistent zeigt die Zeile "@description:" an');
    }

    public function testFailingPhpMigrationIsRolledBackAndNotMarked(): void
    {
        $this->db->exec("CREATE TABLE werte (id INTEGER PRIMARY KEY, wert INTEGER)");
        file_put_contents($this->migrationsDir . '/072_kaputt.php', '<?php
            return function (PDO $db): void {
                $db->exec("INSERT INTO werte (wert) VALUES (1)");
                throw new RuntimeException("Abbruch");
            };
        ');

        // PHPUnit leitet error_log je Test um; hier soll es in die eigene Datei
        ini_set('error_log', $this->errorLog);
        $result = $this->runMig($this->manager());

        $this->assertFalse($result['success']);
        $this->assertSame('Abbruch', $result['failed'][0]['error']);
        $this->assertNotContains('072', $this->executedVersions());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM werte")->fetchColumn());
        $this->assertStringContainsString('Migration 072_kaputt.php failed: Abbruch', (string)file_get_contents($this->errorLog),
            'Die Ursache steht im Fehlerprotokoll');
    }

    public function testSicherungEnthaeltAuchAenderungenNachDemSnapshotEinesLesers(): void
    {
        // Alles bleibt in der WAL; ein anderer Leser hält einen älteren Stand fest,
        // die WAL lässt sich also nicht einarbeiten
        $this->db->exec('PRAGMA wal_autocheckpoint=0');
        $this->db->exec('PRAGMA busy_timeout=100');
        // Eine Datenbank, auf der schon eine Migration lief (eine frische wird nicht gesichert)
        $this->writeMigration('001', 'schema', 'CREATE TABLE daten (id INTEGER PRIMARY KEY);');
        $this->assertTrue($this->runMig($this->manager())['success']);
        $leser = new PDO('sqlite:' . $this->dbFile);
        $leser->beginTransaction();
        $leser->query('SELECT COUNT(*) FROM daten')->fetchColumn();
        $this->db->exec('INSERT INTO daten DEFAULT VALUES; INSERT INTO daten DEFAULT VALUES; INSERT INTO daten DEFAULT VALUES');
        $this->writeMigration('070', 'neu', 'CREATE TABLE neu (id INTEGER);');

        $vorher = glob(dirname($this->dbFile) . '/backups/pre-migration_*.db') ?: [];
        $result = $this->runMig($this->manager());
        $leser->rollBack();

        $this->assertTrue($result['success']);
        $neu = array_values(array_diff(glob(dirname($this->dbFile) . '/backups/pre-migration_*.db') ?: [], $vorher));
        $this->assertCount(1, $neu);
        clearstatcache();
        $this->assertSame('600', decoct(fileperms($neu[0]) & 0777), 'Sicherung nur für den Webserver lesbar, wie die Datenbank');
        $sicherung = new PDO('sqlite:' . $neu[0]);
        $this->assertSame(3, (int)$sicherung->query('SELECT COUNT(*) FROM daten')->fetchColumn());
        $this->assertSame(0, (int)$sicherung->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'neu'")->fetchColumn(),
            'Stand vor der Migration');
    }

    public function testZweiteSicherungInDerselbenSekunde(): void
    {
        $verzeichnis = dirname($this->dbFile) . '/backups';
        @mkdir($verzeichnis);
        $vorhanden = $verzeichnis . '/pre-migration_' . date('Y-m-d_H-i-s') . '.db';
        $this->writeMigration('001', 'schema', 'CREATE TABLE daten (id INTEGER);');
        $this->assertTrue($this->runMig($this->manager())['success']);
        file_put_contents($vorhanden, 'ältere Sicherung');
        $this->writeMigration('070', 'neu', 'CREATE TABLE neu (id INTEGER);');

        ini_set('error_log', $this->errorLog);
        $result = $this->runMig($this->manager());

        $this->assertTrue($result['success']);
        $this->assertCount(2, glob($verzeichnis . '/pre-migration_*.db') ?: [], 'Neue Sicherung neben der vorhandenen');
        $this->assertSame('ältere Sicherung', file_get_contents($vorhanden));
        $this->assertStringNotContainsString('backup failed', (string)file_get_contents($this->errorLog));
    }

    public function testBackupDoesNotContainTheOwnLock(): void
    {
        $this->writeMigration('001', 'schema', 'CREATE TABLE daten (id INTEGER);');
        $this->assertTrue($this->runMig($this->manager())['success']);
        $this->writeMigration('002', 'neu', 'CREATE TABLE neu (id INTEGER);');

        $this->assertTrue($this->runMig($this->manager())['success']);

        $backups = glob(dirname($this->dbFile) . '/backups/pre-migration_*.db') ?: [];
        $this->assertCount(1, $backups);
        $copy = new PDO('sqlite:' . $backups[0]);
        $this->assertSame(0, (int)$copy->query('SELECT COUNT(*) FROM migration_lock')->fetchColumn(),
            'A restored backup must not block the next update');
        $this->assertSame(1, (int)$copy->query("SELECT COUNT(*) FROM migrations WHERE version = '001'")->fetchColumn());
        $copy = null;
        clearstatcache();
        $this->assertSame('600', decoct(fileperms($backups[0]) & 0777));
    }

    /** @return array<string, array{0: string}> */
    public static function duplicateNumbers(): array
    {
        return ['core' => ['core'], 'local' => ['local']];
    }

    #[DataProvider('duplicateNumbers')]
    public function testTwoMigrationsWithTheSameNumberRunNothing(string $kind): void
    {
        $this->writeMigration('001', 'schema', 'CREATE TABLE daten (id INTEGER);');
        if ($kind === 'core') {
            $this->writeMigration('002', 'erste', 'CREATE TABLE erste (id INTEGER);');
            $this->writeMigration('002', 'zweite', 'CREATE TABLE zweite (id INTEGER);');
            $expected = ['002_erste.sql', '002_zweite.sql'];
        } else {
            $this->writeLocalMigration('001', 'erste', 'CREATE TABLE erste (id INTEGER);');
            $this->writeLocalMigration('001', 'zweite', 'CREATE TABLE zweite (id INTEGER);');
            $expected = ['local/local_001_erste.sql', 'local/local_001_zweite.sql'];
        }
        $manager = $this->manager();
        $this->assertSame($expected, $manager->duplicateVersions());

        $result = $this->runMig($manager);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('dieselbe Nummer: ' . implode(', ', $expected), $result['message']);
        $this->assertSame([], $this->executedVersions(), 'Nothing runs, not even the migrations before');
        $this->assertFalse($this->tableExists('daten'));
    }

    public function testDifferentKindsMayShareANumber(): void
    {
        $this->writeMigration('001', 'schema', 'CREATE TABLE daten (id INTEGER);');
        $this->writeLocalMigration('001', 'eigene', 'CREATE TABLE eigene (id INTEGER);');

        $this->assertSame([], $this->manager()->duplicateVersions());
    }

    public function testNeuinstallationLegtKeineSicherungAn(): void
    {
        $this->writeMigration('001', 'schema', 'CREATE TABLE daten (id INTEGER);');

        $this->assertTrue($this->runMig($this->manager())['success']);
        $this->assertSame([], glob(dirname($this->dbFile) . '/backups/pre-migration_*.db') ?: []);
    }

    public function testActiveLockBlocksExecution(): void
    {
        $this->manager(); // legt migration_lock-Tabelle an
        // Frischen Lock setzen
        $stmt = $this->db->prepare("INSERT INTO migration_lock (id, locked_at, locked_by, process_id) VALUES (1, ?, 'other', 'p1')");
        $stmt->execute([date('Y-m-d H:i:s')]);

        $this->writeMigration('070', 'blocked', "CREATE TABLE should_not_exist (id INTEGER);");
        $result = $this->runMig($this->manager());

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('bereits', strtolower($result['message']));
        $this->assertFalse($this->tableExists('should_not_exist'), 'Bei gehaltenem Lock darf nichts ausgeführt werden');
    }

    public function testExpiredLockIsBrokenAndExecutionProceeds(): void
    {
        $this->manager();
        // Abgelaufener Lock (älter als 5 Minuten)
        $stmt = $this->db->prepare("INSERT INTO migration_lock (id, locked_at, locked_by, process_id) VALUES (1, ?, 'stale', 'p0')");
        $stmt->execute([date('Y-m-d H:i:s', time() - 600)]);

        $this->writeMigration('071', 'proceeds', "CREATE TABLE now_exists (id INTEGER);");
        $result = $this->runMig($this->manager());

        $this->assertTrue($result['success'], 'Abgelaufener Lock muss überschrieben werden');
        $this->assertTrue($this->tableExists('now_exists'));
    }
}
