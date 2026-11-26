<?php
/**
 * Robustheit bei Einrichtungsfehlern des Servers: klare
 * Meldungen statt allgemeiner 500, keine Live-Datei als Sicherung, das alte
 * Logo bleibt, bis das neue gespeichert ist.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;

class RobustheitTest extends TestCase
{
    private string $ordner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $this->ordner = sys_get_temp_dir() . '/ownshift-robust-' . bin2hex(random_bytes(4));
        mkdir($this->ordner, 0700);
    }

    protected function tearDown(): void
    {
        chmod($this->ordner, 0700);
        foreach (glob($this->ordner . '/*') ?: [] as $datei) {
            unlink($datei);
        }
        rmdir($this->ordner);
        $_FILES = [];
        \Registry::set('db_file', null);
        parent::tearDown();
    }

    public function testZipExportOhneErweiterungMeldetDasKlar(): void
    {
        $c = new class($this->db) extends \ExportController {
            protected function zipAvailable(): bool
            {
                return false;
            }
        };
        $antwort = $this->antwort(fn() => $c->exportICSBulk(['year' => '2026', 'week' => '20']));
        $this->assertSame(500, $antwort->status);
        $this->assertSame('zip_unavailable', $antwort->code());
        $this->assertSame(t('exports.zip_unavailable'), $antwort->fehler());
    }

    public function testSicherungLiefertOhneKopieNichtDieLiveDatei(): void
    {
        $datei = $this->ordner . '/dienstplan.db';
        $db = new \PDO('sqlite:' . $datei);
        $db->exec('CREATE TABLE t (x INTEGER)');
        \Registry::set('db_file', $datei);
        // Ohne Schreibrecht im Ordner entsteht keine Kopie (VACUUM INTO scheitert)
        chmod($this->ordner, 0500);
        $this->expectErrorLog();

        $antwort = $this->antwort(fn() => (new \SystemController($db))->downloadBackup());
        $this->assertSame(500, $antwort->status);
        $this->assertSame('backup_failed', $antwort->code());
        $this->assertSame(t('settings.backup_failed'), $antwort->fehler());
    }

    /** Controller, dessen Logo im Testordner liegt; $verschieben ersetzt move_uploaded_file */
    private function logoController(bool $verschiebenGelingt): \SettingsController
    {
        $c = new class($this->db) extends \SettingsController {
            public string $ordner = '';
            public bool $gelingt = true;
            protected function logoDir(): string
            {
                return $this->ordner . '/';
            }
            protected function moveUpload(string $from, string $to): bool
            {
                return $this->gelingt && copy($from, $to);
            }
        };
        $c->ordner = $this->ordner;
        $c->gelingt = $verschiebenGelingt;
        $hochgeladen = $this->ordner . '/hochgeladen.tmp';
        file_put_contents($hochgeladen, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>');
        $_FILES['logo'] = ['name' => 'logo.svg', 'tmp_name' => $hochgeladen, 'error' => UPLOAD_ERR_OK, 'size' => filesize($hochgeladen)];
        return $c;
    }

    public function testAltesLogoBleibtWennDasNeueNichtGespeichertWird(): void
    {
        file_put_contents($this->ordner . '/logo.png', 'altes Logo');
        file_put_contents($this->ordner . '/favicon.png', 'altes Favicon');

        $antwort = $this->antwort(fn() => $this->logoController(false)->uploadLogo());
        $this->assertSame(500, $antwort->status);
        $this->assertSame('altes Logo', file_get_contents($this->ordner . '/logo.png'));
        $this->assertFileExists($this->ordner . '/favicon.png');
        $this->assertSame([], glob($this->ordner . '/upload-*') ?: []);
    }

    public function testNeuesLogoErsetztDasAlte(): void
    {
        file_put_contents($this->ordner . '/logo.png', 'altes Logo');
        file_put_contents($this->ordner . '/favicon.png', 'altes Favicon');

        $antwort = $this->antwort(fn() => $this->logoController(true)->uploadLogo());
        $this->assertSame(200, $antwort->status);
        $this->assertFileExists($this->ordner . '/logo.svg');
        $this->assertFileDoesNotExist($this->ordner . '/logo.png');
        $this->assertFileDoesNotExist($this->ordner . '/favicon.png', 'ein SVG hat kein Favicon');
        $this->assertSame([], glob($this->ordner . '/upload-*') ?: []);
    }
}
