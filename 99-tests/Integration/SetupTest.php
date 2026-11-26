<?php
/**
 * setup.php läuft im Neuinstallations-Paket aus public/ (tools/build-dist.sh
 * kopiert es dorthin): Es legt Datenbank und ersten Administrator an und
 * entfernt sich danach. Läuft in einem eigenen PHP-Prozess.
 */

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

class SetupTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ownshift-setup-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/public', 0777, true);
        mkdir($this->dir . '/data');
        foreach (['api', 'migrations', 'lib'] as $ordner) {
            symlink(BASE_PATH . '/' . $ordner, $this->dir . '/' . $ordner);
        }
        copy(BASE_PATH . '/tools/setup.php', $this->dir . '/public/setup.php');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testErstinstallationAusPublic(): void
    {
        $setup = $this->dir . '/public/setup.php';
        $code = '$_SERVER["REQUEST_METHOD"] = "POST";'
            . '$_POST = ["username" => "chefin", "password" => "Start!2026x", "password_confirm" => "Start!2026x"];'
            . 'include ' . var_export($setup, true) . ';';
        // Viele Webhoster stellen PHP auf UTC
        exec('php -d date.timezone=UTC -r ' . escapeshellarg($code) . ' 2>&1', $ausgabe, $exitCode);
        $text = implode("\n", $ausgabe);

        $this->assertSame(0, $exitCode, $text);
        $this->assertStringNotContainsString('Fatal error', $text);
        $db = new PDO('sqlite:' . $this->dir . '/data/dienstplan.db');
        $this->assertSame(['chefin'], $db->query("SELECT username FROM users WHERE role = 'admin'")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertFileDoesNotExist($setup, 'setup.php entfernt sich nach der Einrichtung');
        // Ausführungszeit der Migrationen in Ortszeit wie bei Updates über die Anwendung
        $ausgefuehrt = (string)$db->query("SELECT MAX(executed_at) FROM migrations")->fetchColumn();
        $this->assertEqualsWithDelta(time(), strtotime($ausgefuehrt), 300, "executed_at $ausgefuehrt ist keine Ortszeit");
    }

    public function testFehlgeschlageneMigrationLegtKeinenAdministratorAn(): void
    {
        unlink($this->dir . '/migrations');
        mkdir($this->dir . '/migrations');
        foreach (glob(BASE_PATH . '/migrations/[0-9][0-9][0-9]_*') as $migration) {
            copy($migration, $this->dir . '/migrations/' . basename($migration));
        }
        file_put_contents($this->dir . '/migrations/999_kaputt.sql', "-- @description: Test\nINSERT INTO gibt_es_nicht VALUES (1);");
        $setup = $this->dir . '/public/setup.php';
        $code = '$_SERVER["REQUEST_METHOD"] = "POST";'
            . '$_POST = ["username" => "chefin", "password" => "Start!2026x", "password_confirm" => "Start!2026x"];'
            . 'include ' . var_export($setup, true) . ';';
        exec('php -d error_log=' . escapeshellarg($this->dir . '/error.log') . ' -r ' . escapeshellarg($code) . ' 2>&1', $ausgabe);
        $text = implode("\n", $ausgabe);

        $this->assertStringContainsString('Setup-Fehler: Migration fehlgeschlagen', $text);
        $this->assertStringContainsString('no such table: gibt_es_nicht', $text);
        $db = new PDO('sqlite:' . $this->dir . '/data/dienstplan.db');
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM users")->fetchColumn());
        $this->assertFileExists($setup, 'setup.php bleibt für einen neuen Versuch');
    }

    public function testChecksEveryExtensionTheReadmeRequires(): void
    {
        // README: "PHP 8.3 or newer with `pdo_sqlite`, `openssl` and `mbstring`."
        preg_match('/PHP 8\.3 or newer with ([^.]+)\./', (string)file_get_contents(BASE_PATH . '/README.md'), $line);
        $this->assertNotEmpty($line, 'Requirements line in the README');
        preg_match_all('/`([a-z_0-9]+)`/', $line[1], $required);

        $setup = (string)file_get_contents(BASE_PATH . '/tools/setup.php');
        $this->assertMatchesRegularExpression('/const REQUIRED_EXTENSIONS = \[([^\]]*)\]/', $setup);
        preg_match('/const REQUIRED_EXTENSIONS = \[([^\]]*)\]/', $setup, $constant);
        preg_match_all("/'([a-z_0-9]+)'/", $constant[1], $checked);
        $this->assertEqualsCanonicalizing($required[1], $checked[1]);
    }

    public function testMinimumPhpVersionIsTheSameEverywhere(): void
    {
        $composer = json_decode((string)file_get_contents(BASE_PATH . '/composer.json'), true);
        $this->assertSame('>=8.3', $composer['require']['php']);
        $this->assertSame('8.3.0', $composer['config']['platform']['php']);
        $this->assertStringContainsString("version_compare(PHP_VERSION, '8.3.0', '<')", (string)file_get_contents(BASE_PATH . '/tools/setup.php'));
        $this->assertStringContainsString('PHP 8.3 oder neuer', (require BASE_PATH . '/api/lang/de/setup.php')['php_too_old']);
        $this->assertMatchesRegularExpression('/phpVersion:\s*80300\b/', (string)file_get_contents(BASE_PATH . '/phpstan.neon'));
    }
}
