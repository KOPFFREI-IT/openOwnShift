<?php
/**
 * Filter des Protokolls: Datum in Ortszeit gegen die in UTC gespeicherten
 * Zeitpunkte, ungültige Filter, Hinweis beim gekürzten CSV-Export.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class AuditLogFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        // 13.10.2026 00:30 und 23:30 in Berlin (Sommerzeit, UTC+2)
        $this->db->exec("INSERT INTO audit_log (username, action, entity_type, timestamp) VALUES
            ('anna', 'login_success', 'auth', '2026-10-12 22:30:00'),
            ('ben', 'login_success', 'auth', '2026-10-13 21:30:00'),
            ('carl', 'logout', 'auth', '2026-10-13 22:30:00')");
    }

    private function liste(array $get): ControllerAntwort
    {
        $_GET = $get;
        try {
            $controller = new class($this->db) extends \AuditLogController { use EingabeSetzen; };
            return $this->antwort(fn() => $controller->list());
        } finally {
            $_GET = [];
        }
    }

    public function testDatumsfilterGiltFuerDenTagInOrtszeit(): void
    {
        $daten = $this->liste(['date_from' => '2026-10-13', 'date_to' => '2026-10-13'])->nutzdaten();

        $this->assertSame(['ben', 'anna'], array_column($daten['items'], 'username'));
    }

    public function testSucheUndBenutzerWirkenZusammen(): void
    {
        $this->assertSame(['carl'], array_column($this->liste(['search' => 'logout'])->nutzdaten()['items'], 'username'));
    }

    public function testUngueltigeFilterGeben400(): void
    {
        $this->assertSame(400, $this->liste(['date_from' => '13.10.2026'])->status);
        $this->assertSame(400, $this->liste(['search' => ['x']])->status);
    }

    public function testGekuerzterExportNenntDieGesamtzahl(): void
    {
        $csv = \Closure::bind(fn(array $eintraege, int $gesamt) => \AuditLogController::csv($eintraege, $gesamt), null, \AuditLogController::class)(
            [['id' => 1, 'timestamp' => '2026-10-13 08:00:00', 'username' => 'anna', 'action' => 'logout', 'entity_type' => 'auth']],
            12000
        );

        $this->assertStringEndsWith("\"Hinweis: gekürzt auf die neuesten 1 von 12000 Einträgen\"\n", $csv);
    }
}
