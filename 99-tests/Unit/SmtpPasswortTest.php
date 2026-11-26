<?php
/**
 * Verschlüsseltes SMTP-Passwort: jedes gespeicherte Passwort lässt sich wieder
 * lesen, auch wenn der zufällige IV die Zeichen "::" enthält. Unverschlüsselt
 * gespeicherte Passwörter älterer Versionen bleiben lesbar.
 */

declare(strict_types=1);

namespace Tests\Unit;

use EmailService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class SmtpPasswortTest extends TestCase
{
    private ReflectionClass $klasse;

    protected function setUp(): void
    {
        $this->klasse = new ReflectionClass(EmailService::class);
        $this->klasse->setStaticPropertyValue('encryptionKey', str_repeat('k', 64));
    }

    protected function tearDown(): void
    {
        $this->klasse->setStaticPropertyValue('encryptionKey', null);
    }

    private function entschluessele(string $gespeichert): string
    {
        // Ohne Konstruktor: der lädt die SMTP-Einstellungen aus der Datenbank
        $service = $this->klasse->newInstanceWithoutConstructor();
        return $this->klasse->getMethod('decryptPassword')->invoke($service, $gespeichert);
    }

    public function testJedesVerschluesseltePasswortIstWiederLesbar(): void
    {
        // Ein IV mit "::" kommt etwa bei jedem 250. Passwort vor
        $fehler = 0;
        for ($i = 0; $i < 3000; $i++) {
            if ($this->entschluessele(EmailService::encryptPassword('Geheim:123!')) !== 'Geheim:123!') {
                $fehler++;
            }
        }
        $this->assertSame(0, $fehler);
    }

    public function testUnverschluesseltesPasswortBleibtLesbar(): void
    {
        $this->assertSame('altesPasswort', $this->entschluessele('altesPasswort'));
    }

    public function testPasswortDerFrueherenSpeicherungBleibtLesbar(): void
    {
        // AES-256-CBC mit dem Schlüsseltext als Schlüssel, Base64 aus IV, "::" und Text
        $iv = str_repeat("\x01", 16);
        $alt = base64_encode($iv . '::' . openssl_encrypt('Altes!Passwort', 'AES-256-CBC', str_repeat('k', 64), 0, $iv));

        $this->assertSame('Altes!Passwort', $this->entschluessele($alt));
    }

    public function testNeueSpeicherungMitVollemSchluesselUndPruefsumme(): void
    {
        $gespeichert = EmailService::encryptPassword('Geheim:123!');
        $this->assertStringStartsWith('gcm:', $gespeichert);

        // Ein anderer Schlüssel mit denselben ersten 32 Zeichen liest es nicht
        $this->klasse->setStaticPropertyValue('encryptionKey', str_repeat('k', 32) . str_repeat('x', 32));
        try {
            $this->entschluessele($gespeichert);
            $this->fail('Anderer Schlüssel darf nicht entschlüsseln');
        } catch (\RuntimeException) {
        }

        // Ein verändertes Byte fällt durch die Prüfsumme auf
        $this->klasse->setStaticPropertyValue('encryptionKey', str_repeat('k', 64));
        $daten = base64_decode(substr($gespeichert, 4));
        $daten[strlen($daten) - 1] = chr(ord($daten[strlen($daten) - 1]) ^ 1);
        $this->expectException(\RuntimeException::class);
        $this->entschluessele('gcm:' . base64_encode($daten));
    }
}
