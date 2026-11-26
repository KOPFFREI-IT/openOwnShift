<?php
/**
 * Kontingente in der Urlaubsverwaltung anlegen und ändern: Der Anspruch eines
 * Jahres bleibt auf dieses Jahr beschränkt, Eingaben und IDs werden geprüft.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class KontingentVerwaltungTest extends TestCase
{
    private string $maId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->maId = $this->createMitarbeiter('Anna')['id'];
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    private function rufe(string $aktion, array $input = [], array $params = []): ControllerAntwort
    {
        $controller = new class($this->db) extends \LeaveAllowancesController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    private function kontingent(int $jahr): int
    {
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES (?, 'vacation', ?, 30)")
            ->execute([$this->maId, $jahr]);
        return (int)$this->db->lastInsertId();
    }

    public function testAnspruchDesLaufendenJahresGiltNichtFuerFolgejahre(): void
    {
        $jahr = (int)date('Y');
        // z. B. anteiliger Anspruch im Eintrittsjahr
        $this->assertSame(200, $this->rufe('create', ['employee_id' => $this->maId, 'year' => $jahr, 'entitlement' => 12.5])->status);

        $this->assertSame(30.0, (float)$this->db->query("SELECT annual_leave_days FROM employees WHERE id = '{$this->maId}'")->fetchColumn());
        $service = new \LeaveAllowanceService($this->db);
        $this->assertSame(12.5, (float)$service->allowancesOf($this->maId, $jahr)['vacation']['entitlement']);
        $this->assertSame(30.0, (float)$service->allowancesOf($this->maId, $jahr + 1)['vacation']['entitlement']);
    }

    public function testUngueltigesJahrWirdAbgelehnt(): void
    {
        $this->assertSame(400, $this->rufe('create', ['employee_id' => $this->maId, 'year' => 'nächstes', 'entitlement' => 30])->status);
        $this->assertSame(400, $this->rufe('create', ['employee_id' => $this->maId, 'year' => 1999, 'entitlement' => 30])->status);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM leave_allowances")->fetchColumn());
        $_GET = ['year' => '20x6'];
        $this->assertSame(400, $this->rufe('list')->status);
    }

    public function testUnbekannterMitarbeiterOderUnbekanntesKontingentErgeben404(): void
    {
        $this->assertSame(404, $this->rufe('create', ['employee_id' => 'gibt-es-nicht', 'entitlement' => 30])->status);
        $this->assertSame(404, $this->rufe('listForEmployee', [], ['id' => 'gibt-es-nicht'])->status);
        $this->assertSame(404, $this->rufe('update', ['entitlement' => 30], ['id' => 999])->status);
    }

    public function testVerfallsdatumDesUebertragsWirdGeprueft(): void
    {
        $id = $this->kontingent(2026);

        $this->assertSame(400, $this->rufe('update',
            ['entitlement' => 30, 'carry_over' => 5, 'carry_over_expires_on' => '31.03.2026'], ['id' => $id])->status);
        $this->assertSame(400, $this->rufe('update',
            ['entitlement' => 30, 'carry_over' => 5, 'carry_over_expires_on' => '2025-12-31'], ['id' => $id])->status);
        $this->assertSame(200, $this->rufe('update',
            ['entitlement' => 30, 'carry_over' => 5, 'carry_over_expires_on' => '2026-06-30'], ['id' => $id])->status);
        $this->assertSame('2026-06-30', $this->db->query("SELECT carry_over_expires_on FROM leave_allowances WHERE id = $id")->fetchColumn());
    }

    public function testOhneVerfallsdatumBleibtDasGespeicherte(): void
    {
        $id = $this->kontingent(2026);
        $this->db->exec("UPDATE leave_allowances SET carry_over = 4, carry_over_expires_on = '2026-05-31' WHERE id = $id");

        $this->assertSame(200, $this->rufe('update', ['entitlement' => 28, 'carry_over' => 6], ['id' => $id])->status);

        $zeile = $this->db->query("SELECT entitlement, carry_over, carry_over_expires_on, entitlement_manual FROM leave_allowances WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
        $this->assertEquals(['entitlement' => 28, 'carry_over' => 6, 'carry_over_expires_on' => '2026-05-31', 'entitlement_manual' => 1], $zeile);
    }
}
