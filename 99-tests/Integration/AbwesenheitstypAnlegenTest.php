<?php
/**
 * Neuer Abwesenheitstyp: Die ID entsteht aus dem Namen und muss gültiges UTF-8
 * sein, sonst lassen sich die Typenlisten nicht mehr als JSON ausliefern.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class AbwesenheitstypAnlegenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    private function controller(): \AbsenceTypesController
    {
        return new class($this->db) extends \AbsenceTypesController { use EingabeSetzen; };
    }

    private function anlegen(array $input): ControllerAntwort
    {
        $controller = $this->controller();
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->create());
    }

    public function testGrosserUmlautErgibtLesbareId(): void
    {
        $antwort = $this->anlegen(['name' => 'Ärztliche Untersuchung']);

        $this->assertSame(200, $antwort->status);
        $this->assertSame('aerztliche_untersuchung', $antwort->nutzdaten()['id']);
        $liste = $this->antwort(fn() => $this->controller()->list());
        $this->assertNotFalse(json_encode($liste->nutzdaten()), 'Typenliste muss sich als JSON ausliefern lassen');
        $this->assertContains('Ärztliche Untersuchung', array_column($liste->nutzdaten(), 'name'));
    }

    public function testAndereSonderzeichenWerdenZuUnterstrichen(): void
    {
        $this->assertSame('fortbildung_extern_2026', $this->anlegen(['name' => '  Fortbildung (extern) – 2026 '])->nutzdaten()['id']);
        $this->assertSame('gruesse_strasse', $this->anlegen(['name' => 'Grüße Straße'])->nutzdaten()['id']);
        $this->assertSame('Grüße Straße', $this->db->query("SELECT name FROM absence_types WHERE id = 'gruesse_strasse'")->fetchColumn());
    }

    public function testVergebenerNameWirdGemeldet(): void
    {
        // "sick" heißt in der Grundausstattung "Abwesend": andere ID, gleicher Name
        $antwort = $this->anlegen(['name' => 'abwesend']);

        $this->assertSame(409, $antwort->status);
        $this->assertSame('name_taken', $antwort->code());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM absence_types WHERE LOWER(name) = 'abwesend'")->fetchColumn());
    }

    public function testNameOhneBuchstabenOderZiffernWirdAbgelehnt(): void
    {
        $antwort = $this->anlegen(['name' => 'é – ☀']);

        $this->assertSame(400, $antwort->status);
        $this->assertFalse($this->db->query("SELECT 1 FROM absence_types WHERE id = ''")->fetchColumn());
    }

    public function testGleicheIdWirdAbgelehnt(): void
    {
        $this->assertSame(200, $this->anlegen(['name' => 'Mütterzeit'])->status);
        $this->assertSame(400, $this->anlegen(['name' => 'Muetterzeit'])->status);
    }

    public function testNameMussTextSein(): void
    {
        $this->assertSame(400, $this->anlegen(['name' => ['x']])->status);
        $this->assertSame(400, $this->anlegen(['name' => '   '])->status);
    }

    public function testAnlegenAendernLoeschenWirdProtokolliert(): void
    {
        $id = $this->anlegen(['name' => 'Fortbildung extern'])->nutzdaten()['id'];
        $c = $this->controller();
        $c->setInput(['lead_time_days' => 14]);
        $this->assertSame(200, $this->antwort(fn() => $c->update(['id' => $id]))->status);
        $this->assertSame(200, $this->antwort(fn() => $this->controller()->delete(['id' => $id]))->status);

        $eintraege = $this->db->query("SELECT action, entity_id, old_data, new_data FROM audit_log WHERE entity_type = 'absence_type' ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame(['absence_type_create', 'absence_type_update', 'absence_type_delete'], array_column($eintraege, 'action'));
        $this->assertSame(['lead_time_days' => 0], json_decode($eintraege[1]['old_data'], true));
        $this->assertSame(['lead_time_days' => 14], json_decode($eintraege[1]['new_data'], true));
    }

    public function testUnbekannterTypErgibt404(): void
    {
        $c = $this->controller();
        $c->setInput(['lead_time_days' => 3]);
        $this->assertSame(404, $this->antwort(fn() => $c->update(['id' => 'gibt_es_nicht']))->status);
        $this->assertSame(404, $this->antwort(fn() => $this->controller()->delete(['id' => 'gibt_es_nicht']))->status);
    }

    private function grund(string $aktion, array $input, array $params = []): ControllerAntwort
    {
        $c = $this->controller();
        $c->setInput($input);
        return $this->antwort(fn() => $c->$aktion($params));
    }

    public function testSonderurlaubGrundWirdGeprueftUndProtokolliert(): void
    {
        $this->assertSame(400, $this->grund('createSpecialLeaveReason', ['label' => 'Umzug', 'days' => 'zwei'])->status);
        $this->assertSame(400, $this->grund('createSpecialLeaveReason', ['label' => 'Umzug', 'days' => 0.3])->status);
        $this->assertSame(400, $this->grund('createSpecialLeaveReason', ['label' => ['Umzug'], 'days' => 1])->status);

        // Schalter nur als true/false, 1/0: anderer Text endet mit 400
        $this->assertSame('invalid_input', $this->grund('createSpecialLeaveReason', ['label' => 'Umzug', 'days' => 1, 'requires_proof' => 'ja'])->code());

        $id = $this->grund('createSpecialLeaveReason', ['label' => ' Umzug ', 'days' => 1.5, 'active' => true, 'requires_proof' => '1'])->nutzdaten()['id'];
        $zeile = $this->db->query("SELECT label, days, active, requires_proof, requestable_by_employee FROM special_leave_reasons WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
        $this->assertEquals(['label' => 'Umzug', 'days' => 1.5, 'active' => 1, 'requires_proof' => 1, 'requestable_by_employee' => 1], $zeile);

        $this->assertSame(200, $this->grund('updateSpecialLeaveReason', ['label' => 'Umzug', 'days' => 1, 'active' => false], ['id' => $id])->status);
        $this->assertSame(404, $this->grund('updateSpecialLeaveReason', ['label' => 'Umzug', 'days' => 1], ['id' => 999])->status);
        $this->assertSame(200, $this->grund('deleteSpecialLeaveReason', [], ['id' => $id])->status);
        $this->assertSame(404, $this->grund('deleteSpecialLeaveReason', [], ['id' => $id])->status);

        $aktionen = $this->db->query("SELECT action FROM audit_log WHERE entity_type = 'special_leave_reason' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['special_leave_reason_create', 'special_leave_reason_update', 'special_leave_reason_delete'], $aktionen);
    }
}
