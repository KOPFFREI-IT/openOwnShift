<?php
/**
 * Link auf den Quelltext neben dem Lizenzhinweis (AGPL § 13): Ab Werk zeigt er auf das
 * veröffentlichte openOwnShift. Administratoren tragen die Adresse ihrer geänderten
 * Fassung ein oder leeren sie (dann gibt es keinen Link); sie steht ohne Anmeldung
 * in den Branding-Daten und ist immer ein gewöhnlicher Web-Link.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class QuelltextHinweisTest extends TestCase
{
    private function rufe(string $aktion, array $input = []): ControllerAntwort
    {
        $controller = new class($this->db) extends \SettingsController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion([]));
    }

    public function testDefaultPointsToThePublishedSource(): void
    {
        $this->assertSame('https://github.com/KOPFFREI-IT/openOwnShift', $this->rufe('getBranding')->nutzdaten()['source_url']);
    }

    public function testAdminTraegtDieAdresseEinUndKannSieWiederLeeren(): void
    {
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);

        $this->assertSame(200, $this->rufe('updateBranding', ['source_url' => 'https://git.example.org/betrieb/ownshift'])->status);
        $this->assertSame('https://git.example.org/betrieb/ownshift', $this->rufe('getBranding')->nutzdaten()['source_url']);

        foreach (['javascript:alert(1)', 'git.example.org', ['https://example.org'], 'https://example.org/"><script>'] as $ungueltig) {
            $this->assertSame(400, $this->rufe('updateBranding', ['source_url' => $ungueltig])->status);
        }
        $this->assertSame('https://git.example.org/betrieb/ownshift', $this->rufe('getBranding')->nutzdaten()['source_url']);

        // Andere Aufrufer (Einrichtungsassistent) schicken das Feld nicht und ändern es nicht
        $this->rufe('updateBranding', ['app_name' => 'Markt']);
        $this->assertSame('https://git.example.org/betrieb/ownshift', $this->rufe('getBranding')->nutzdaten()['source_url']);

        $this->assertSame(200, $this->rufe('updateBranding', ['source_url' => ''])->status);
        $this->assertSame('', $this->rufe('getBranding')->nutzdaten()['source_url']);
    }
}
