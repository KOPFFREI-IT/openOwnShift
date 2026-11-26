<?php
/**
 * Fehlerprotokolle sind nicht über das Web abrufbar: weder die eigenen
 * (*.log) noch die Datei error_log, die manche Hoster neben das Skript legen.
 * Geprüft werden beide .htaccess-Dateien, weil manche Installationen
 * public/ direkt als Web-Verzeichnis eintragen.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;

class ProtokollSperreTest extends BaseTestCase
{
    /** @return array<string, array{string}> */
    public static function htaccessDateien(): array
    {
        return ['Hauptverzeichnis' => ['.htaccess'], 'public' => ['public/.htaccess']];
    }

    /** Muster aller FilesMatch-Blöcke mit "Require all denied" */
    private function gesperrteMuster(string $datei): array
    {
        preg_match_all('#<FilesMatch "([^"]+)">\s*Require all denied\s*</FilesMatch>#', (string)file_get_contents(BASE_PATH . '/' . $datei), $treffer);
        return $treffer[1];
    }

    #[DataProvider('htaccessDateien')]
    public function testFehlerprotokolleSindGesperrt(string $datei): void
    {
        $muster = $this->gesperrteMuster($datei);
        foreach (['error_log', 'php_errorlog', 'api-errors.log', 'php-errors.log'] as $name) {
            $gesperrt = array_filter($muster, fn(string $m) => preg_match('#' . $m . '#', $name) === 1);
            $this->assertNotEmpty($gesperrt, "$name ist in $datei nicht gesperrt");
        }
        foreach (['index.php', 'login.html', 'app.js'] as $name) {
            $gesperrt = array_filter($muster, fn(string $m) => preg_match('#' . $m . '#', $name) === 1);
            $this->assertEmpty($gesperrt, "$name darf in $datei nicht gesperrt sein");
        }
    }
}
