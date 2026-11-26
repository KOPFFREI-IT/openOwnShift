<?php
/**
 * Notizen und Termine mit Bereich sehen außer Admin und Planer nur Mitarbeiter
 * dieses Bereichs, auch über die Dienstplan-Ansicht der Woche.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class NachrichtenBereicheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b-kasse', 'Kasse'), ('b-lager', 'Lager')");
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours) VALUES ('ma-paula', 'Paula', 40)");
        $this->db->exec("INSERT INTO employee_areas (employee_id, area_id) VALUES ('ma-paula', 'b-kasse')");
        $notiz = $this->db->prepare("INSERT INTO messages (kind, title, date, area_id, active) VALUES ('day_note', ?, '2026-05-11', ?, 1)");
        $notiz->execute(['Kasse zählen', 'b-kasse']);
        $notiz->execute(['Lager-Inventur', 'b-lager']);
        $notiz->execute(['Für alle', null]);
    }

    /** @return list<string> */
    private function titelAlsRolle(string $rolle, ?string $employeeId): array
    {
        $this->alsBenutzer(['id' => 'u1', 'username' => 'u', 'role' => $rolle, 'employee_id' => $employeeId]);
        $_GET = ['year' => '2026', 'week' => '20'];
        $controller = new class($this->db) extends \MessagesController { use EingabeSetzen; };
        $titel = array_column($this->antwort(fn() => $controller->schedule())->nutzdaten(), 'title');
        $_GET = [];
        sort($titel);
        return $titel;
    }

    public function testMitarbeiterSiehtNurEigenenBereich(): void
    {
        $this->assertSame(['Für alle', 'Kasse zählen'], $this->titelAlsRolle('employee', 'ma-paula'));
    }

    public function testUrlaubsverwalterMitMitarbeiterprofilEbenso(): void
    {
        $this->assertSame(['Für alle', 'Kasse zählen'], $this->titelAlsRolle('leave_manager', 'ma-paula'));
    }

    public function testPlanerSiehtAlles(): void
    {
        $this->assertSame(['Für alle', 'Kasse zählen', 'Lager-Inventur'], $this->titelAlsRolle('planner', null));
    }
}
