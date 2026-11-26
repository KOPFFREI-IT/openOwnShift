<?php
/**
 * Das Ende eines Sonderurlaubs zählt der Server wie den Antrag: Urlaubstage
 * des Mitarbeiters ab dem Starttag, Wochenenden und Feiertage zählen nicht.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class SonderurlaubEndeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, work_days) VALUES ('ma-1', 'Max', 40, '1,2,3,4,5')");
        $this->db->exec("INSERT INTO special_leave_reasons (id, label, days, requestable_by_employee, active) VALUES (909, 'Umzug', 2, 1, 1)");
        $this->alsBenutzer(['id' => 'u-max', 'username' => 'max', 'role' => 'employee', 'employee_id' => 'ma-1']);
    }

    private function ende(string $von, int $grund = 909): ControllerAntwort
    {
        $_GET = ['start_date' => $von, 'reason_id' => (string)$grund];
        $c = new class($this->db) extends \LeaveController { use EingabeSetzen; };
        $antwort = $this->antwort(fn() => $c->specialLeaveEnd());
        $_GET = [];
        return $antwort;
    }

    public function testWochenendeZaehltNicht(): void
    {
        // Freitag 06.11.2026 + 1 Urlaubstag: Montag 09.11.
        $this->assertSame('2026-11-09', $this->ende('2026-11-06')->nutzdaten()['end_date']);
    }

    public function testFeiertagZaehltNicht(): void
    {
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-11-09', 'Testfeiertag', 1)");
        $this->assertSame('2026-11-10', $this->ende('2026-11-06')->nutzdaten()['end_date']);
    }

    public function testNurBeantragbareGruende(): void
    {
        $this->db->exec("INSERT INTO special_leave_reasons (id, label, days, requestable_by_employee, active) VALUES (910, 'Intern', 2, 0, 1)");
        $this->assertSame(400, $this->ende('2026-11-06', 910)->status);
    }
}
