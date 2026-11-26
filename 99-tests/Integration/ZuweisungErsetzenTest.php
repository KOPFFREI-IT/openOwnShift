<?php
/**
 * POST /assignments mit "replaces": einen Slot in einem Schritt neu
 * besetzen. Ist die neue Person nicht zulässig, bleibt die bisherige stehen.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class ZuweisungErsetzenTest extends TestCase
{
    private string $alt;
    private string $neu;
    private string $schicht;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $bereich = $this->createBereich('B1')['id'];
        $this->alt = $this->createMitarbeiter('Alt Anna')['id'];
        $this->neu = $this->createMitarbeiter('Neu Nora')['id'];
        $this->schicht = (string)$this->createSchicht($bereich, ['year' => 2026, 'week' => 20])['id'];
        $this->createZuweisung(2026, 20, $this->alt, $this->schicht, '2026-05-11');
    }

    private function zuweisen(array $input): ControllerAntwort
    {
        $controller = new class($this->db) extends \AssignmentsController { use EingabeSetzen; };
        $controller->setInput($input + ['year' => 2026, 'week' => 20, 'shift_id' => $this->schicht, 'date' => '2026-05-11']);
        return $this->antwort(fn() => $controller->add());
    }

    /** @return list<string> */
    private function eingeplant(): array
    {
        $stmt = $this->db->prepare("SELECT employee_id FROM assignments WHERE as_lead = 0 AND shift_id = ?");
        $stmt->execute([$this->schicht]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testErsetztDieBisherigeZuweisung(): void
    {
        $antwort = $this->zuweisen(['employee_id' => $this->neu, 'replaces' => $this->alt]);

        $this->assertSame(200, $antwort->status, json_encode($antwort->daten));
        $this->assertSame([$this->neu], $this->eingeplant());
    }

    public function testAbgelehnteNeuePersonLaesstDieBisherigeStehen(): void
    {
        $this->db->prepare("UPDATE employees SET active = 0 WHERE id = ?")->execute([$this->neu]);

        $antwort = $this->zuweisen(['employee_id' => $this->neu, 'replaces' => $this->alt]);

        $this->assertSame(409, $antwort->status);
        $this->assertSame([$this->alt], $this->eingeplant());
    }

    public function testAusnahmeRueckfrageLaesstDieBisherigeStehen(): void
    {
        $this->db->prepare("UPDATE employees SET work_days = 2, work_days_strict = 1 WHERE id = ?")->execute([$this->neu]);

        $antwort = $this->zuweisen(['employee_id' => $this->neu, 'replaces' => $this->alt]);

        $this->assertSame(409, $antwort->status);
        $this->assertSame('exception_possible', $antwort->code());
        $this->assertSame([$this->alt], $this->eingeplant());
    }

    public function testErsetztSichSelbstIst400(): void
    {
        $antwort = $this->zuweisen(['employee_id' => $this->alt, 'replaces' => $this->alt]);
        $this->assertSame(400, $antwort->status);
    }
}
