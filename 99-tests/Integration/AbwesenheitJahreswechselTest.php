<?php
/**
 * Abwesenheiten über den Jahreswechsel belasten je Jahr nur ihren Teil:
 * Buchen, Löschen, Konsistenzprüfung und Verbrauch beim Jahreswechsel.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class AbwesenheitJahreswechselTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, work_days) VALUES ('ma-1', 'Max', 40, '1,2,3,4,5')");
        $this->alsBenutzer($this->createAdmin());
    }

    private function geplant(int $jahr): float
    {
        return $this->konto('ma-1', $jahr)['planned'];
    }

    public function testUrlaubUeberSilvesterWirdAufBeideJahreVerteilt(): void
    {
        $c = new class($this->db) extends \AbsencesController { use EingabeSetzen; };
        // Mo 28.12.2026 bis Fr 08.01.2027: 4 Tage 2026, 6 Tage 2027
        $c->setInput(['employee_id' => 'ma-1', 'type_id' => 'vacation', 'start_date' => '2026-12-28', 'end_date' => '2027-01-08']);
        $antwort = $this->antwort(fn() => $c->create());
        $this->assertSame(200, $antwort->status, json_encode($antwort->daten));

        $this->assertSame(4.0, $this->geplant(2026));
        $this->assertSame(6.0, $this->geplant(2027));

        $c2 = new class($this->db) extends \AbsencesController { use EingabeSetzen; };
        $this->assertSame(200, $this->antwort(fn() => $c2->delete(['id' => $antwort->nutzdaten()['id']]))->status);
        $this->assertSame(0.0, $this->geplant(2026));
        $this->assertSame(0.0, $this->geplant(2027));
    }

    public function testTageJeJahrSummiertSichAufDieGespeichertenTage(): void
    {
        $teile = (new \LeaveAllowanceService($this->db))->daysPerYear([
            'employee_id' => 'ma-1', 'start_date' => '2026-12-28', 'end_date' => '2027-01-08', 'days' => 9.5,
        ]);
        $this->assertSame([2026 => 4.0, 2027 => 5.5], $teile);
    }
}
