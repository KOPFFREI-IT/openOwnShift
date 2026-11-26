<?php
/**
 * Nach dem Bearbeiten eines Mitarbeiters folgt der Urlaubsanspruch seinen
 * Daten: geänderte Arbeitstage (Teilzeit anteilig) und ein geleerter eigener
 * Jahresurlaub rechnen das laufende und schon angelegte künftige Kontingente neu.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class UrlaubsanspruchAenderungTest extends TestCase
{
    private const MO_FR = [1, 2, 3, 4, 5];

    private string $maId;
    private int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $this->year = (int)date('Y');
        $this->maId = $this->createMitarbeiter('Anna')['id'];
        $this->db->prepare("UPDATE employees SET work_days_strict = 1, annual_leave_days = NULL WHERE id = ?")->execute([$this->maId]);
        (new \LeaveAllowanceService($this->db))->updateEntitlement($this->maId, $this->year);
    }

    private function speichere(array $felder): void
    {
        $controller = new class($this->db) extends \EmployeesController { use EingabeSetzen; };
        $controller->setInput($felder + [
            'name' => 'Anna', 'weekly_hours' => 40, 'area_ids' => [], 'active' => 1,
            'work_days' => self::MO_FR, 'work_days_strict' => 1, 'email' => 'anna@test.local',
        ]);
        $this->assertSame(200, $this->antwort(fn() => $controller->update(['id' => $this->maId]))->status);
    }

    private function anspruch(int $jahr): float
    {
        $stmt = $this->db->prepare("SELECT entitlement FROM leave_allowances WHERE employee_id = ? AND absence_type_id = 'vacation' AND year = ?");
        $stmt->execute([$this->maId, $jahr]);
        return (float)$stmt->fetchColumn();
    }

    public function testGeaenderteArbeitstageGeltenErstAbHeute(): void
    {
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES (?, 'vacation', ?, 30)")
            ->execute([$this->maId, $this->year + 1]);
        $this->assertSame(30.0, $this->anspruch($this->year));

        $this->speichere(['work_days' => [1, 2, 3]]);

        // Old quota (30) until yesterday, new quota (18) from today on, by calendar days
        $tageImJahr = (int)date('L') ? 366 : 365;
        $restTage = $tageImJahr - (int)date('z');
        $this->assertSame(round(30 - 12 * $restTage / $tageImJahr, 1), $this->anspruch($this->year));
        $this->assertSame(18.0, $this->anspruch($this->year + 1));
    }

    public function testArbeitstageAbJuliHalbesJahrAlteQuote(): void
    {
        $this->db->prepare("UPDATE employees SET work_days = '1,2,3' WHERE id = ?")->execute([$this->maId]);

        // 184 of 365 days with 18 instead of 30: 30 - 12 * 184 / 365 = 23.95
        (new \LeaveAllowanceService($this->db))->updateEntitlement($this->maId, $this->year, 30.0, "{$this->year}-07-01");
        $erwartet = round(30 - 12 * 184 / ((int)date('L') ? 366 : 365), 1);
        $this->assertSame($erwartet, $this->anspruch($this->year));

        // A second change on 01.10. back to Mon-Fri only replaces the rest of the year
        $this->db->prepare("UPDATE employees SET work_days = '1,2,3,4,5' WHERE id = ?")->execute([$this->maId]);
        (new \LeaveAllowanceService($this->db))->updateEntitlement($this->maId, $this->year, 18.0, "{$this->year}-10-01");
        $this->assertSame(round($erwartet + 12 * 92 / ((int)date('L') ? 366 : 365), 1), $this->anspruch($this->year));
    }

    public function testGeaenderterJahresurlaubGiltFuersGanzeJahr(): void
    {
        $this->speichere(['annual_leave_days' => 25]);
        $this->assertSame(25.0, $this->anspruch($this->year));
    }

    public function testGeleerterJahresurlaubGiltWiederDerStandard(): void
    {
        $this->speichere(['annual_leave_days' => 25]);
        $this->assertSame(25.0, $this->anspruch($this->year));

        $this->speichere(['annual_leave_days' => '']);

        $this->assertSame(30.0, $this->anspruch($this->year));
    }
}
