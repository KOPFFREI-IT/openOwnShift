<?php
/**
 * Fehlerbehandlung der API (api/core/ErrorHandler.php). Jeder Fall läuft in
 * einem eigenen PHP-Prozess wie eine Anfrage, weil der ErrorHandler die
 * Anfrage beendet.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase as BaseTestCase;

class ErrorHandlerTest extends BaseTestCase
{
    private string $verzeichnis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->verzeichnis = sys_get_temp_dir() . '/ownshift-fehler-' . uniqid();
        mkdir($this->verzeichnis);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->verzeichnis . '/*') ?: [] as $datei) {
            unlink($datei);
        }
        rmdir($this->verzeichnis);
        parent::tearDown();
    }

    /** Führt $code nach ErrorHandler::init() aus; liefert Ausgabe und Inhalt beider Protokolle */
    private function anfrage(string $code): array
    {
        $skript = 'error_reporting(E_ALL); ini_set("display_errors", "0");'
            . ' require ' . var_export(realpath(__DIR__ . '/../../api/core/ErrorHandler.php'), true) . ';'
            . ' ErrorHandler::init(' . var_export($this->verzeichnis . '/api-errors.log', true) . ');'
            . $code;
        $ausgabe = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($skript) . ' 2>&1');
        $lies = fn(string $name) => is_file($this->verzeichnis . "/$name") ? (string)file_get_contents($this->verzeichnis . "/$name") : '';
        return [$ausgabe, $lies('api-errors.log'), $lies('php-errors.log')];
    }

    public function testDeprecationWirdNurProtokolliert(): void
    {
        [$ausgabe, , $phpLog] = $this->anfrage('trigger_error("veraltete Funktion", E_USER_DEPRECATED); echo "weiter";');

        $this->assertSame('weiter', $ausgabe);
        $this->assertStringContainsString('veraltete Funktion', $phpLog);
    }

    public function testWarnungBeendetDieAnfrageMit500(): void
    {
        [$ausgabe, $apiLog] = $this->anfrage('trigger_error("echte Warnung", E_USER_WARNING); echo "weiter";');

        $this->assertStringNotContainsString('weiter', $ausgabe);
        $fehler = json_decode($ausgabe, true)['error'] ?? null;
        $this->assertSame('internal_error', $fehler['code'] ?? null);
        $this->assertSame('Ein interner Fehler ist aufgetreten', $fehler['message'] ?? null);
        $this->assertStringStartsWith('ERR_', $fehler['error_id'] ?? '');
        $this->assertArrayNotHasKey('trace', $fehler, 'Ohne APP_ENV=development keine Details');
        $this->assertStringContainsString('echte Warnung', $apiLog);
    }

    public function testFehlerNachGesendeterAntwortWirdUnverfaelschtProtokolliert(): void
    {
        // Wie nach antwortVorab: Die Antwort ist raus, danach scheitert etwas
        [$ausgabe, $apiLog] = $this->anfrage('echo "antwort"; flush(); throw new RuntimeException("eigentlicher Fehler");');

        $this->assertSame('antwort', $ausgabe);
        $this->assertStringContainsString('eigentlicher Fehler', $apiLog);
        $this->assertStringNotContainsString('headers already sent', $apiLog);
    }

    public function testStacktraceEnthaeltKeinePasswoerter(): void
    {
        [, $apiLog] = $this->anfrage('function pruefe($passwort) { throw new RuntimeException("falsch"); } pruefe("Geheim#2026");');

        $this->assertStringContainsString('pruefe(', $apiLog);
        $this->assertStringNotContainsString('Geheim#2026', $apiLog);
    }

    public function testErrorLogLandetImLogVerzeichnis(): void
    {
        [, , $phpLog] = $this->anfrage('error_log("Meldung eines Dienstes");');

        $this->assertStringContainsString('Meldung eines Dienstes', $phpLog);
    }
}
