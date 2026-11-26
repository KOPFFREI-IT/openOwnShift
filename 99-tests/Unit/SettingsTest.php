<?php
/**
 * Einstellungen: Standardwerte und Prüfregeln beim Speichern.
 */

declare(strict_types=1);

namespace Tests\Unit;

use Settings;
use InvalidArgumentException;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    public function testOhneGespeichertenWertGiltDerStandard(): void
    {
        $this->setting('portal', 'past_weeks_limit', null);
        $this->assertSame('3', Settings::get($this->db, 'portal', 'past_weeks_limit'));
    }

    public function testSpeichertGepruefteWerteUndMaskiertGeheime(): void
    {
        $protokoll = Settings::save($this->db, 'mail', ['port' => '25', 'enabled' => true, 'password' => 'xyz']);

        $this->assertSame(['port' => '25', 'enabled' => '1', 'password' => '********'], $protokoll);
        $this->assertSame('xyz', Settings::get($this->db, 'mail', 'password'));
        $this->assertSame('********', Settings::forDisplay($this->db, 'mail')['password']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ungueltigeWerte')]
    public function testUngueltigeWerteWerdenAbgelehntUndNichtsGespeichert(string $bereich, array $werte): void
    {
        $vorher = $this->db->query("SELECT COUNT(*) FROM settings")->fetchColumn();
        try {
            Settings::save($this->db, $bereich, $werte);
            $this->fail('Ungültige Werte müssen abgelehnt werden');
        } catch (InvalidArgumentException $e) {
            // Bereich und Schlüssel müssen gültig sein, sonst prüft der Fall keine Regel
            $erwartet = array_key_exists('gibt_es_nicht', $werte) ? 'Unbekannte Einstellung: gibt_es_nicht' : 'Ungültiger Wert für ';
            $this->assertStringContainsString($erwartet, $e->getMessage());
            $this->assertSame($vorher, $this->db->query("SELECT COUNT(*) FROM settings")->fetchColumn());
        }
    }

    public static function ungueltigeWerte(): array
    {
        return [
            'unbekannter Schlüssel' => ['general', ['session_lifetime' => '3600', 'gibt_es_nicht' => '1']],
            'außerhalb des Bereichs' => ['general', ['session_lifetime' => '60']],
            'keine Zahl' => ['general', ['max_login_attempts' => 'fünf']],
            'nicht in der Liste' => ['display', ['theme' => 'bunt']],
            'Schalter' => ['leave', ['auto_approve' => '2']],
            'Wochentage' => ['leave', ['counted_weekdays' => 'Montag,Feiertag']],
            'E-Mail' => ['mail', ['notify_leave' => 'keine-adresse']],
            'Farbe' => ['general', ['primary_color' => 'blau']],
            'Uhrzeit' => ['shifts', ['night_starts_after' => '25:00']],
            'PIN' => ['display', ['pin' => '12345']],
            'PIN mit 4 Ziffern' => ['display', ['pin' => '1234']],
            'PIN mit 9 Ziffern' => ['display', ['pin' => '123456789']],
            'Text zu lang' => ['general', ['app_name' => str_repeat('x', 51)]],
            'Liste statt Text' => ['general', ['app_name' => ['OwnShift']]],
            'Objekt statt Schalter' => ['leave', ['auto_approve' => ['an' => 1]]],
        ];
    }

    public function testErlaubteSchluesselBegrenzenDasSpeichern(): void
    {
        $this->expectExceptionMessage('Unbekannte Einstellung: app_logo');
        Settings::save($this->db, 'general', ['app_logo' => 'uploads/x.png'], ['app_name', 'primary_color']);
    }
}
