<?php
/**
 * Der Weg durch den Update-Assistenten, wenn eine neue Version eine Migration
 * mitbringt: anmelden, ausstehende Migration sehen, Sicherung laden, Update
 * ausführen, weiterarbeiten. Läuft über einen echten PHP-Server auf einer Kopie
 * der Anwendung, deren migrations/ eine zusätzliche Migration enthält, weil
 * bootstrap.php und api/index.php genau so durchlaufen werden müssen.
 *
 * Der Vorstand ist der jetzige Stand mit allen Migrationen (auch eigenen in
 * migrations/local/), die Testmigration hat eine eigene, hohe Nummer: Der Test
 * bleibt grün, wenn Betreiber oder neue Versionen Migrationen hinzufügen.
 */

declare(strict_types=1);

namespace Tests\Integration;

use MigrationManager;
use PDO;
use PHPUnit\Framework\TestCase;

class UpdateAssistentTest extends TestCase
{
    private const PASSWORT = 'Update#Test2026';
    /** Number of the test migration: far above the core migrations of the coming versions */
    private const TESTMIGRATION = '999';

    private string $dir;
    /** @var resource|null */
    private $server = null;
    private string $url = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ownshift-assistent-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testAnmeldenUndAktualisieren(): void
    {
        $this->kopiereAnwendungMitNeuerMigration();
        $datei = $this->dir . '/app/data/test.db';
        $this->baueDatenbankDesVorstands($datei);
        $this->starteServer($datei);

        $login = $this->anfrage('POST', '/api.php/auth/login', ['username' => 'admin', 'password' => self::PASSWORT]);
        $this->assertSame(200, $login['status'], 'Anmeldung vor dem Update: ' . $login['body'] . $this->serverLog());
        $token = json_decode($login['body'], true)['data']['token'];

        foreach (['/api.php/auth/me', '/api.php/system/version', '/api.php/settings/branding', '/api.php/settings/password-requirements'] as $pfad) {
            $antwort = $this->anfrage('GET', $pfad, null, $token);
            $this->assertSame(200, $antwort['status'], "$pfad vor dem Update: " . $antwort['body'] . $this->serverLog());
        }
        $this->assertSame(503, $this->anfrage('GET', '/api.php/employees', null, $token)['status'], 'Fachliche Anfragen warten auf das Update');

        // "Passwort vergessen" bleibt erreichbar (Admin ohne Passwort kommt sonst nicht zum Update)
        $this->assertSame(200, $this->anfrage('POST', '/api.php/auth/forgot-password', ['username' => 'admin'])['status'], $this->serverLog());
        $this->assertSame(400, $this->anfrage('POST', '/api.php/auth/validate-reset-token', ['token' => 'unbekannt'])['status']);
        $this->assertSame(400, $this->anfrage('POST', '/api.php/auth/reset-password', ['token' => 'unbekannt', 'password' => 'Neu#Passwort2026'])['status']);

        // Ohne Anmeldung nur, ob ein Update aussteht; ausführen nur angemeldet
        $oeffentlich = json_decode($this->anfrage('GET', '/api.php/system/migrations')['body'], true)['data'];
        $this->assertTrue($oeffentlich['has_pending']);
        $this->assertSame([], $oeffentlich['pending']);
        $this->assertSame([], $oeffentlich['all_migrations']);
        $ohneAnmeldung = $this->anfrage('POST', '/api.php/system/migrations/run', ['dry_run' => false]);
        $this->assertSame(401, $ohneAnmeldung['status']);
        $this->assertSame('unauthenticated', json_decode($ohneAnmeldung['body'], true)['error']['code']);

        $pruefung = json_decode($this->anfrage('GET', '/api.php/system/migrations', null, $token)['body'], true)['data'];
        $this->assertTrue($pruefung['has_pending']);
        $this->assertSame([self::TESTMIGRATION], array_column($pruefung['pending'], 'version'));
        $this->assertSame('Testspalte für den Update-Assistenten', $pruefung['pending'][0]['description']);

        $sicherung = $this->anfrage('GET', '/api.php/system/backup', null, $token);
        $this->assertSame(200, $sicherung['status'], 'Sicherung vor dem Update: ' . substr($sicherung['body'], 0, 300) . $this->serverLog());
        $this->assertStringStartsWith('SQLite format 3', $sicherung['body']);

        $update = $this->anfrage('POST', '/api.php/system/migrations/run', ['dry_run' => false], $token);
        $this->assertSame(200, $update['status'], $update['body'] . $this->serverLog());
        $ergebnis = json_decode($update['body'], true)['data'];
        $this->assertSame([self::TESTMIGRATION], array_column($ergebnis['executed'], 'version'), $update['body']);
        $this->assertSame([], $ergebnis['failed']);

        $this->assertFalse(json_decode($this->anfrage('GET', '/api.php/system/migrations', null, $token)['body'], true)['data']['has_pending']);
        $this->assertSame(200, $this->anfrage('GET', '/api.php/employees', null, $token)['status'], $this->serverLog());
        $spalten = (new PDO('sqlite:' . $datei))->query("SELECT name FROM pragma_table_info('areas')")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('update_assistant_test', $spalten);
        $this->assertCount(1, glob($this->dir . '/app/data/backups/pre-migration_*.db') ?: [], 'Sicherung vor dem Update in data/backups: '
            . implode(', ', array_map('basename', glob($this->dir . '/app/data/backups/*') ?: [])));
        $this->assertSame([], $this->fehlerImLog(), 'Keine verschluckten Fehler im Server-Log');
    }

    /** Kopie der Anwendung, deren migrations/ zusätzlich die Testmigration enthält */
    private function kopiereAnwendungMitNeuerMigration(): void
    {
        $app = $this->dir . '/app';
        mkdir($app);
        foreach (['api', 'lib', 'public', 'exports', 'migrations'] as $ordner) {
            exec('cp -R ' . escapeshellarg(BASE_PATH . '/' . $ordner) . ' ' . escapeshellarg($app . '/' . $ordner));
        }
        // data/ und logs/ ohne Laufzeitdateien der Entwicklungsumgebung (Datenbanken, Sicherungen, Protokolle)
        foreach (['data', 'logs'] as $ordner) {
            mkdir($app . '/' . $ordner);
            copy(BASE_PATH . '/' . $ordner . '/.htaccess', $app . '/' . $ordner . '/.htaccess');
        }
        $this->assertFileDoesNotExist($app . '/migrations/' . self::TESTMIGRATION . '_update_assistant_test.sql');
        file_put_contents($app . '/migrations/' . self::TESTMIGRATION . '_update_assistant_test.sql',
            "-- @description: Testspalte für den Update-Assistenten\nALTER TABLE areas ADD COLUMN update_assistant_test TEXT;\n");
    }

    /** Datenbank mit allen Migrationen des jetzigen Stands (ohne die Testmigration), mit einem Admin */
    private function baueDatenbankDesVorstands(string $datei): void
    {
        exec('cp -R ' . escapeshellarg(BASE_PATH . '/migrations') . ' ' . escapeshellarg($this->dir . '/vorstand'));
        $db = new PDO('sqlite:' . $datei);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $ergebnis = (new MigrationManager($db, $this->dir . '/vorstand', $datei))->runMigrations();
        $this->assertTrue($ergebnis['success'], $ergebnis['message']);

        $db->prepare("INSERT INTO users (id, username, password_hash, role, must_change_password) VALUES ('admin-1', 'admin', ?, 'admin', 0)")
            ->execute([password_hash(self::PASSWORT, PASSWORD_DEFAULT)]);
    }

    private function starteServer(string $datei): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr((string)stream_socket_get_name($sock, false), strrpos((string)stream_socket_get_name($sock, false), ':') + 1);
        fclose($sock);

        $befehl = sprintf('exec php -S 127.0.0.1:%d -t %s', $port, escapeshellarg($this->dir . '/app/public'));
        $umgebung = ['DIENSTPLAN_TEST_DB' => $datei, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
        $this->server = proc_open($befehl, [1 => ['file', '/dev/null', 'w'], 2 => ['file', $this->dir . '/server.log', 'w']], $pipes, null, $umgebung);
        $this->url = "http://127.0.0.1:$port";

        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', $port)) {
                return;
            }
            usleep(100000);
        }
        $this->fail('PHP-Server startet nicht: ' . file_get_contents($this->dir . '/server.log'));
    }

    /** Fehlermeldungen des Servers (ohne Zugriffszeilen) für die Fehlerausgabe */
    private function serverLog(): string
    {
        $zeilen = preg_grep('/ (Accepted|Closing|\[\d{3}\]: )/', file($this->dir . '/server.log') ?: [], PREG_GREP_INVERT);
        return "\nServer-Log:\n" . implode('', array_slice($zeilen ?: [], -15));
    }

    /** Zeilen im Server-Log und in den Protokollen der Kopie, die einen Fehler melden */
    private function fehlerImLog(): array
    {
        $zeilen = file($this->dir . '/server.log') ?: [];
        foreach (glob($this->dir . '/app/logs/*.log') ?: [] as $protokoll) {
            array_push($zeilen, ...(file($protokoll) ?: []));
        }
        return array_values(preg_grep('/Fehler|Error|Warning|Fatal|no such/i', $zeilen) ?: []);
    }

    /** @return array{status: int, body: string} */
    private function anfrage(string $methode, string $pfad, ?array $daten = null, ?string $token = null): array
    {
        $kopf = ['Content-Type: application/json'];
        if ($token !== null) {
            $kopf[] = "Authorization: Bearer $token";
        }
        $kontext = stream_context_create(['http' => [
            'method' => $methode,
            'header' => implode("\r\n", $kopf),
            'content' => $daten !== null ? json_encode($daten) : '',
            'ignore_errors' => true,
            'timeout' => 60,
        ]]);
        $body = (string)file_get_contents($this->url . $pfad, false, $kontext);
        preg_match('#^HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $treffer);
        return ['status' => (int)($treffer[1] ?? 0), 'body' => $body];
    }
}
