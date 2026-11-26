<?php
/**
 * Nachrichten anlegen und ändern: dieselben Prüfungen, Typwechsel beim
 * Bearbeiten, nicht mitgeschickte Felder bleiben, Protokoll.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class NachrichtenBearbeitenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('u-planer', 'planner', 'x', 'planner')");
        $this->alsBenutzer(['id' => 'u-planer', 'username' => 'planner', 'role' => 'planner']);
    }

    private function rufe(string $aktion, array $input = [], ?string $id = null): ControllerAntwort
    {
        $controller = new class($this->db) extends \MessagesController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($id === null ? [] : ['id' => $id]));
    }

    private function anlegen(array $input): string
    {
        $antwort = $this->rufe('create', $input);
        $this->assertSame(200, $antwort->status, json_encode($antwort->daten));
        return (string)$antwort->nutzdaten()['id'];
    }

    private function nachricht(string $id): array
    {
        return $this->db->query("SELECT * FROM messages WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
    }

    public function testTypwechselBeimBearbeitenWirdGespeichert(): void
    {
        $id = $this->anlegen(['kind' => 'announcement', 'title' => 'Inventur', 'show_as_modal' => true]);

        $antwort = $this->rufe('update', ['kind' => 'day_note', 'title' => 'Inventur', 'date' => '2026-11-02'], $id);

        $this->assertSame(200, $antwort->status);
        $nachricht = $this->nachricht($id);
        $this->assertSame('day_note', $nachricht['kind']);
        $this->assertSame('2026-11-02', $nachricht['date']);
        $this->assertSame(0, (int)$nachricht['show_as_modal']);
    }

    public function testTypwechselVerlangtDieAngabenDesNeuenTyps(): void
    {
        $id = $this->anlegen(['kind' => 'announcement', 'title' => 'Inventur']);

        $this->assertSame(400, $this->rufe('update', ['kind' => 'week_note', 'title' => 'Inventur'], $id)->status);
        $this->assertSame('announcement', $this->nachricht($id)['kind']);
    }

    public function testNichtMitgeschickteFelderBleiben(): void
    {
        $id = $this->anlegen(['kind' => 'announcement', 'title' => 'Alt', 'show_as_modal' => false, 'show_on_display' => true, 'priority' => 3]);

        $this->assertSame(200, $this->rufe('update', ['title' => 'Neu'], $id)->status);

        $nachricht = $this->nachricht($id);
        $this->assertSame('Neu', $nachricht['title']);
        $this->assertSame([0, 1, 3], [(int)$nachricht['show_as_modal'], (int)$nachricht['show_on_display'], (int)$nachricht['priority']]);
    }

    public function testFensterNachDemLoginNurFuerAnkuendigungen(): void
    {
        $id = $this->anlegen(['kind' => 'event', 'title' => 'Sommerfest', 'date' => '2026-07-03', 'show_as_modal' => true]);
        $this->assertSame(0, (int)$this->nachricht($id)['show_as_modal']);
    }

    public function testUngueltigeAngabenGeben400(): void
    {
        foreach ([
            ['kind' => 'day_note', 'title' => 'X', 'date' => '2026-02-30'],
            ['kind' => 'week_note', 'title' => 'X', 'week' => 54, 'year' => 2026],
            ['kind' => 'event', 'title' => 'X', 'date' => '2026-07-03', 'event_start_time' => '25:00'],
            ['kind' => 'announcement', 'title' => 'X', 'valid_from' => 'morgen'],
            ['kind' => 'announcement', 'title' => 'X', 'valid_from' => '2026-07-03T10:00', 'valid_until' => '2026-07-02T10:00'],
            ['kind' => 'announcement', 'title' => ['X']],
            ['kind' => 'announcement', 'title' => 'X', 'area_id' => ['a']],
        ] as $eingabe) {
            $this->assertSame(400, $this->rufe('create', $eingabe)->status, json_encode($eingabe));
        }
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM messages")->fetchColumn());
    }

    public function testUnbekannteNachrichtGibt404(): void
    {
        $this->assertSame(404, $this->rufe('update', ['title' => 'X'], '999')->status);
        $this->assertSame(404, $this->rufe('delete', [], '999')->status);
    }

    public function testAnlegenAendernUndLoeschenWerdenProtokolliert(): void
    {
        $id = $this->anlegen(['kind' => 'announcement', 'title' => 'Inventur']);
        $this->rufe('update', ['title' => 'Inventur verschoben'], $id);
        $this->rufe('delete', [], $id);

        $aktionen = $this->db->query("SELECT action FROM audit_log WHERE entity_type = 'message' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['message_create', 'message_update', 'message_delete'], $aktionen);
    }
}
