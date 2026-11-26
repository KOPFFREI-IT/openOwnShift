<?php
/**
 * Anlegen und Umbenennen von Bereichen: Namen sind eindeutig, die ID vergibt
 * notfalls der Server.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class AreasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    private function rufe(string $aktion, array $input, array $params = []): ControllerAntwort
    {
        $controller = new class($this->db) extends \AreasController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    public function testOhneIdVergibtDerServerEine(): void
    {
        $antwort = $this->rufe('create', ['name' => '  Küche  ']);

        $this->assertSame(200, $antwort->status);
        $id = $antwort->nutzdaten()['id'];
        $this->assertMatchesRegularExpression('/^b_[0-9a-f]{32}$/', $id);
        $this->assertSame('Küche', $this->db->query("SELECT name FROM areas WHERE id = '$id'")->fetchColumn());
    }

    public function testDoppelterNameIst409(): void
    {
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);

        $antwort = $this->rufe('create', ['id' => 'b2', 'name' => 'Küche']);

        $this->assertSame(409, $antwort->status);
        $this->assertSame('Ein Bereich mit diesem Namen existiert bereits', $antwort->fehler());
        $this->assertSame('name_taken', $antwort->code());
    }

    public function testDoppelteIdIst409(): void
    {
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);
        $this->assertSame(409, $this->rufe('create', ['id' => 'b1', 'name' => 'Lager'])->status);
    }

    public function testUmbenennenAufVorhandenenNamenIst409(): void
    {
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);
        $this->rufe('create', ['id' => 'b2', 'name' => 'Lager']);

        $this->assertSame(409, $this->rufe('update', ['name' => 'Küche'], ['id' => 'b2'])->status);
        $this->assertSame(200, $this->rufe('update', ['name' => 'Lager', 'color' => '#ff0000'], ['id' => 'b2'])->status);
    }

    public function testLeererNameIst400(): void
    {
        $this->assertSame(400, $this->rufe('create', ['name' => '   '])->status);
    }

    public function testBereichMitSchichtenLaesstSichNichtLoeschen(): void
    {
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);
        $this->createSchicht('b1');

        $antwort = $this->rufe('delete', [], ['id' => 'b1']);

        $this->assertSame(409, $antwort->status);
        $this->assertStringContainsString('1 Schicht(en)', $antwort->fehler());
        $this->assertSame('in_use', $antwort->code());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM areas WHERE id = 'b1'")->fetchColumn());
    }

    public function testBereichOhneSchichtenWirdGeloescht(): void
    {
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);

        $this->assertSame(200, $this->rufe('delete', [], ['id' => 'b1'])->status);
        $this->assertSame(404, $this->rufe('delete', [], ['id' => 'b1'])->status);
    }

    public function testVorlagenUndUrlaubssperrenVerhindernDasLoeschen(): void
    {
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);
        $this->db->exec("INSERT INTO leave_blackouts (label, start_date, end_date, area_id) VALUES ('Inventur', '2026-12-28', '2026-12-31', 'b1')");

        $antwort = $this->rufe('delete', [], ['id' => 'b1']);

        $this->assertSame(409, $antwort->status);
        $this->assertStringContainsString('1 Urlaubssperre(n)', $antwort->fehler());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM leave_blackouts")->fetchColumn());
    }

    public function testLoeschenNenntDieFolgenImProtokoll(): void
    {
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);
        $ma = $this->createMitarbeiter('Anna')['id'];
        \EmployeeAreas::set($this->db, $ma, ['b1']);
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('u-leitung', 'leitung', 'x', 'area_manager')");
        $this->db->exec("INSERT INTO user_areas (user_id, area_id) VALUES ('u-leitung', 'b1')");

        $this->assertSame(200, $this->rufe('delete', [], ['id' => 'b1'])->status);

        $folgen = json_decode((string)$this->db->query("SELECT new_data FROM audit_log WHERE action = 'area_delete'")->fetchColumn(), true);
        $this->assertSame(['area_managers' => 1, 'employees' => 1], $folgen);
        $this->assertSame([], \EmployeeAreas::of($this->db, $ma));
    }

    public function testUnbekannterBereichLaesstSichNichtAendern(): void
    {
        $this->assertSame(404, $this->rufe('update', ['name' => 'Neu'], ['id' => 'gibt-es-nicht'])->status);
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);
        $this->assertSame(400, $this->rufe('update', ['name' => ['Neu']], ['id' => 'b1'])->status);
    }

    public function testWerDenBereichVerlaesstVerlaesstDessenPools(): void
    {
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);
        $ma = $this->createMitarbeiter('Anna')['id'];
        \EmployeeAreas::set($this->db, $ma, ['b1']);
        $this->db->exec("INSERT INTO area_pools (area_id, kind, employee_id) VALUES ('b1', 'weekend', '$ma')");
        $this->db->exec("INSERT INTO area_pools (area_id, kind, employee_id) VALUES ('b1', 'night', '$ma')");

        $this->assertSame(200, $this->rufe('bulkEmployees', ['remove' => [$ma]], ['id' => 'b1'])->status);

        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM area_pools")->fetchColumn());
    }

    public function testBereichImMitarbeiterdialogAbgewaehltVerlaesstDenPool(): void
    {
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);
        $this->rufe('create', ['id' => 'b2', 'name' => 'Lager']);
        $ma = $this->createMitarbeiter('Anna')['id'];
        \EmployeeAreas::set($this->db, $ma, ['b1', 'b2']);
        $this->db->exec("INSERT INTO area_pools (area_id, kind, employee_id) VALUES ('b1', 'night', '$ma'), ('b2', 'night', '$ma')");

        $controller = new class($this->db) extends \EmployeesController { use EingabeSetzen; };
        $controller->setInput(['name' => 'Anna', 'weekly_hours' => 40, 'area_ids' => ['b2'], 'email' => 'anna@test.local']);
        $this->assertSame(200, $this->antwort(fn() => $controller->update(['id' => $ma]))->status);

        $this->assertSame(['b2'], $this->db->query("SELECT area_id FROM area_pools WHERE kind = 'night'")->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testPoolZeigtNurMitgliederDesBereichs(): void
    {
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);
        $ma = $this->createMitarbeiter('Anna')['id'];
        // Zuordnung außerhalb der Bereichsverwaltung entfernt (ältere Daten)
        $this->db->exec("INSERT INTO area_pools (area_id, kind, employee_id) VALUES ('b1', 'weekend', '$ma')");

        $this->assertSame([], $this->rufe('getPool', [], ['id' => 'b1', 'kind' => 'weekend'])->nutzdaten());
    }

    public function testUnbekannteArtDesPoolsGibt404(): void
    {
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);
        $this->assertSame(404, $this->rufe('getPool', [], ['id' => 'b1', 'kind' => 'mittag'])->status);
        $this->assertSame(404, $this->rufe('updatePool', ['employee_ids' => []], ['id' => 'b1', 'kind' => 'mittag'])->status);
    }

    public function testSpeichernErsetztNurDenPoolDerEigenenArt(): void
    {
        $this->rufe('create', ['id' => 'b1', 'name' => 'Küche']);
        $ma = $this->createMitarbeiter('Anna')['id'];
        \EmployeeAreas::set($this->db, $ma, ['b1']);
        $this->db->exec("INSERT INTO area_pools (area_id, kind, employee_id) VALUES ('b1', 'night', '$ma')");

        $this->assertSame(200, $this->rufe('updatePool', ['employee_ids' => [$ma]], ['id' => 'b1', 'kind' => 'weekend'])->status);
        $this->assertSame(200, $this->rufe('updatePool', ['employee_ids' => []], ['id' => 'b1', 'kind' => 'weekend'])->status);

        $this->assertSame([['night', $ma]], $this->db->query("SELECT kind, employee_id FROM area_pools")->fetchAll(\PDO::FETCH_NUM));
    }
}
