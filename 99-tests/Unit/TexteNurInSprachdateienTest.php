<?php
/**
 * Sichtbare Texte des Servers stehen nur in den Sprachdateien (api/lang/de/).
 * Grober Wächter: keine Zeichenkette mit Umlaut oder ß im übrigen PHP-Code
 * unter api/ (auch keine Protokolltexte, die gespeichert und angezeigt
 * werden). Ausgenommen sind Kommentare, die Umschrift-Tabellen für
 * Dateinamen und Kennungen und der deutsche Änderungsverlauf.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class TexteNurInSprachdateienTest extends TestCase
{
    /** Transliteration tables (umlauts as data) and the changelog, which is German by design (AGENTS.md) */
    private const AUSNAHMEN = ['api/controllers/ExportController.php', 'api/services/AbsenceTypes.php', 'api/config/version.php'];

    public function testKeineDeutschenZeichenkettenAusserhalbDerSprachdateien(): void
    {
        $funde = [];
        $dateien = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(BASE_PATH . '/api'));
        foreach ($dateien as $datei) {
            $pfad = substr($datei->getPathname(), strlen(BASE_PATH) + 1);
            if ($datei->getExtension() !== 'php' || str_starts_with($pfad, 'api/lang/') || in_array($pfad, self::AUSNAHMEN, true)) {
                continue;
            }
            foreach (token_get_all((string)file_get_contents($datei->getPathname())) as $token) {
                if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                    && preg_match('/[äöüÄÖÜß]/u', $token[1])) {
                    $funde[] = "$pfad:{$token[2]} {$token[1]}";
                }
            }
        }
        $this->assertSame([], $funde, 'Texte gehören in api/lang/de/ und werden mit t() gelesen');
    }
}
