<?php
/**
 * Datenschutz-Einstellungen "Kollegen anzeigen" und "Lead anzeigen"
 * (Kalender-Einstellungen) gelten auch für die eigenen Schichten im Portal.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class PortalAnzeigeSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $bereich = $this->createBereich('Kasse');
        $paula = $this->createMitarbeiter('Paula Portal');
        $karl = $this->createMitarbeiter('Karl Kasse');
        $lena = $this->createMitarbeiter('Lena Lead');

        $this->db->prepare("
            INSERT INTO shifts (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff, needs_lead)
            VALUES (2026, 20, 1, ?, 'Früh', '06:00', '14:00', 8, 2, 1)
        ")->execute([$bereich['id']]);
        $schichtId = $this->db->lastInsertId();
        $zuweisen = $this->db->prepare("INSERT INTO assignments (year, week, employee_id, shift_id, date) VALUES (2026, 20, ?, ?, '2026-05-11')");
        $zuweisen->execute([$paula['id'], $schichtId]);
        $zuweisen->execute([$karl['id'], $schichtId]);
        $this->db->prepare("INSERT INTO assignments (as_lead, year, week, shift_id, date, employee_id) VALUES (1, 2026, 20, ?, '2026-05-11', ?)")
            ->execute([$schichtId, $lena['id']]);
        $this->db->prepare("INSERT INTO week_releases (year, week, area_id) VALUES (2026, 20, ?)")->execute([$bereich['id']]);

        $this->alsBenutzer(['id' => 'u-paula', 'username' => 'paula', 'role' => 'employee', 'employee_id' => $paula['id']]);
    }

    private function eigeneSchicht(): array
    {
        $_GET = ['year' => '2026', 'week' => '20'];
        $controller = new class($this->db) extends \PortalController { use EingabeSetzen; };
        $schichten = $this->antwort(fn() => $controller->getOwnShifts())->nutzdaten()['shifts'];
        $this->assertCount(1, $schichten);
        return $schichten[0];
    }

    public function testStandardZeigtKollegenUndLead(): void
    {
        $schicht = $this->eigeneSchicht();
        $this->assertSame(['Karl Kasse'], $schicht['colleagues']);
        $this->assertSame('Lena Lead', $schicht['lead_name']);
    }

    public function testKollegenAusgeblendet(): void
    {
        $this->setting('portal', 'show_colleagues', '0');
        $schicht = $this->eigeneSchicht();
        $this->assertSame([], $schicht['colleagues']);
        $this->assertSame('Lena Lead', $schicht['lead_name']);
    }

    public function testLeadAusgeblendet(): void
    {
        $this->setting('portal', 'show_lead', '0');
        $schicht = $this->eigeneSchicht();
        $this->assertSame(['Karl Kasse'], $schicht['colleagues']);
        $this->assertNull($schicht['lead_name']);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }
}
