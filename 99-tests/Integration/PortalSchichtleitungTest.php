<?php
/**
 * "Meine Schichten" im Portal zeigt auch Schichten, die man nur leitet
 * (wie Kalender und Monatsstunden), mit Kennzeichen as_lead.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class PortalSchichtleitungTest extends TestCase
{
    public function testReineSchichtleitungErscheintUnterMeineSchichten(): void
    {
        $bereich = $this->createBereich('Kasse')['id'];
        $lea = $this->createMitarbeiter('Lea');
        $schicht = (string)$this->createSchicht($bereich, ['year' => 2026, 'week' => 20, 'name' => 'Früh'])['id'];
        $this->db->prepare("INSERT INTO assignments (as_lead, year, week, shift_id, date, employee_id) VALUES (1, 2026, 20, ?, '2026-05-11', ?)")
            ->execute([$schicht, $lea['id']]);
        $this->db->prepare("INSERT INTO week_releases (year, week, area_id) VALUES (2026, 20, ?)")->execute([$bereich]);

        $this->alsBenutzer(['id' => 'u-lea', 'username' => 'lea', 'role' => 'employee', 'employee_id' => $lea['id']]);
        $_GET = ['year' => '2026', 'week' => '20'];
        $c = new class($this->db) extends \PortalController { use EingabeSetzen; };
        $schichten = $this->antwort(fn() => $c->getOwnShifts())->nutzdaten()['shifts'];
        $_GET = [];

        $this->assertCount(1, $schichten);
        $this->assertSame('Früh', $schichten[0]['name']);
        $this->assertSame(1, (int)$schichten[0]['as_lead']);
    }

    public function testAndereVariantenNurFreigegebenUndMitAktivenKollegen(): void
    {
        // Gruppe über zwei Bereiche: Kasse freigegeben, Lager nicht
        $kasse = $this->createBereich('Kasse')['id'];
        $lager = $this->createBereich('Lager')['id'];
        $anna = $this->createMitarbeiter('Anna')['id'];
        $alt = $this->createMitarbeiter('Ausgeschieden')['id'];
        $lena = $this->createMitarbeiter('Lena')['id'];
        $this->db->exec("UPDATE employees SET active = 0 WHERE id = '$alt'");
        $frueh = (string)$this->createSchicht($kasse, ['year' => 2026, 'week' => 20, 'name' => 'Früh'])['id'];
        $spaet = (string)$this->createSchicht($kasse, ['year' => 2026, 'week' => 20, 'name' => 'Spät', 'start_time' => '14:00', 'end_time' => '22:00'])['id'];
        $lagerSchicht = (string)$this->createSchicht($lager, ['year' => 2026, 'week' => 20, 'name' => 'Lager geheim'])['id'];
        $this->db->exec("UPDATE shifts SET group_id = 'g1' WHERE id IN ($frueh, $spaet, $lagerSchicht)");
        $this->createZuweisung(2026, 20, $anna, $frueh, '2026-05-11');
        $this->createZuweisung(2026, 20, $alt, $spaet, '2026-05-11');
        $this->createZuweisung(2026, 20, $lena, $lagerSchicht, '2026-05-11');
        $this->db->prepare("INSERT INTO week_releases (year, week, area_id) VALUES (2026, 20, ?)")->execute([$kasse]);

        $this->alsBenutzer(['id' => 'u-anna', 'username' => 'anna', 'role' => 'employee', 'employee_id' => $anna]);
        $_GET = ['year' => '2026', 'week' => '20'];
        $c = new class($this->db) extends \PortalController { use EingabeSetzen; };
        $schicht = $this->antwort(fn() => $c->getOwnShifts())->nutzdaten()['shifts'][0];
        $_GET = [];

        $this->assertSame(['Spät'], array_column($schicht['other_variants'], 'name'));
        $this->assertSame([], $schicht['other_variants'][0]['employees']);
        $this->assertSame([], $schicht['colleagues']);
    }
}
