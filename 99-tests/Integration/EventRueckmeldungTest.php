<?php
/**
 * Zu- und Absagen zu Events: nur bei erbetener Rückmeldung, nur für sichtbare
 * Events, nicht nach dem Eventtag. Die Planung sieht alle Mitarbeiter, die das
 * Event sehen, mit ihrer Antwort oder "open"; die Bereichsleitung nur die
 * Mitarbeiter der Bereiche, die sie leitet.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class EventRueckmeldungTest extends TestCase
{
    private int $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b-kasse', 'Kasse'), ('b-lager', 'Lager')");
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, active) VALUES
            ('ma-paula', 'Paula', 40, 1),
            ('ma-karl', 'Karl', 40, 1),
            ('ma-lena', 'Lena', 40, 1),
            ('ma-alt', 'Alt', 40, 0)");
        $this->db->exec("INSERT INTO employee_areas (employee_id, area_id) VALUES ('ma-paula', 'b-kasse'), ('ma-karl', 'b-kasse'), ('ma-lena', 'b-lager'), ('ma-alt', 'b-kasse')");
        $this->event = $this->event(['area_id' => 'b-kasse']);
    }

    private function event(array $felder = []): int
    {
        $daten = $felder + ['kind' => 'event', 'title' => 'Sommerfest', 'date' => date('Y-m-d', strtotime('+7 days')),
            'active' => 1, 'show_in_portal' => 1, 'ask_response' => 1];
        $this->db->prepare("INSERT INTO messages (" . implode(', ', array_keys($daten)) . ") VALUES ("
            . implode(', ', array_fill(0, count($daten), '?')) . ")")->execute(array_values($daten));
        return (int)$this->db->lastInsertId();
    }

    private function controller(string $rolle, ?string $employeeId): \MessagesController
    {
        $this->alsBenutzer(['id' => 'u-' . $rolle, 'username' => $rolle, 'role' => $rolle, 'employee_id' => $employeeId]);
        return new class($this->db) extends \MessagesController { use EingabeSetzen; };
    }

    private function melde(string $employeeId, int $event, string $status, string $kommentar = ''): ControllerAntwort
    {
        $c = $this->controller('employee', $employeeId);
        $c->setInput(['status' => $status, 'comment' => $kommentar]);
        return $this->antwort(fn() => $c->respond(['id' => $event]));
    }

    public function testZusageWirdGespeichertUndLaesstSichAendern(): void
    {
        $this->assertSame(200, $this->melde('ma-paula', $this->event, 'accepted')->status);
        $this->assertSame(200, $this->melde('ma-paula', $this->event, 'declined', 'Urlaub')->status);

        $zeile = $this->db->query("SELECT status, comment FROM event_responses WHERE employee_id = 'ma-paula'")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame([['status' => 'declined', 'comment' => 'Urlaub']], $zeile);
    }

    public function testDienstplanLiefertDieEigeneRueckmeldung(): void
    {
        $this->melde('ma-paula', $this->event, 'maybe');
        $c = $this->controller('employee', 'ma-paula');
        $datum = date('Y-m-d', strtotime('+7 days'));
        $_GET = ['year' => date('o', strtotime($datum)), 'week' => date('W', strtotime($datum))];
        $events = array_values(array_filter($this->antwort(fn() => $c->schedule())->nutzdaten(), fn($n) => $n['kind'] === 'event'));
        $_GET = [];

        $this->assertSame('maybe', $events[0]['my_response']);
        $this->assertTrue($events[0]['ask_response']);
    }

    public function testNurSichtbareEventsMitErbetenerRueckmeldungUndNichtVorbei(): void
    {
        $this->assertSame(404, $this->melde('ma-lena', $this->event, 'accepted')->status, 'Anderer Bereich');
        $ohne = $this->event(['ask_response' => 0]);
        $this->assertSame(400, $this->melde('ma-paula', $ohne, 'accepted')->status);
        $vorbei = $this->event(['date' => date('Y-m-d', strtotime('-1 day'))]);
        $this->assertSame(400, $this->melde('ma-paula', $vorbei, 'accepted')->status);
        $this->assertSame(400, $this->melde('ma-paula', $this->event, 'egal')->status);
        $intern = $this->event(['show_in_portal' => 0]);
        $this->assertSame(404, $this->melde('ma-paula', $intern, 'accepted')->status);
    }

    public function testPlanungSiehtAlleAktivenDesBereichsMitStatus(): void
    {
        $this->melde('ma-paula', $this->event, 'accepted');
        $daten = $this->antwort(fn() => $this->controller('planner', null)->responses(['id' => $this->event]))->nutzdaten();

        $this->assertSame([['Paula', 'accepted'], ['Karl', 'open']],
            array_map(fn($t) => [$t['name'], $t['status']], $daten['responses']));
        $this->assertSame(['accepted' => 1, 'declined' => 0, 'maybe' => 0, 'open' => 1], $daten['counts']);
    }

    public function testBereichsleitungSiehtNurRueckmeldungenIhrerBereiche(): void
    {
        // Die Leitung Lager ist selbst Mitarbeiterin der Kasse
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, active) VALUES ('ma-leitung', 'Leitung', 40, 1)");
        $this->db->exec("INSERT INTO employee_areas (employee_id, area_id) VALUES ('ma-leitung', 'b-kasse')");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('u-area_manager', 'area_manager', 'x', 'area_manager')");
        $this->db->exec("INSERT INTO user_areas (user_id, area_id) VALUES ('u-area_manager', 'b-lager')");
        $fuerAlle = $this->event(['title' => 'Betriebsversammlung']);
        $this->melde('ma-paula', $fuerAlle, 'declined', 'Arzttermin');
        $this->melde('ma-lena', $fuerAlle, 'accepted');
        $this->melde('ma-paula', $this->event, 'accepted');
        $leitung = fn() => $this->controller('area_manager', 'ma-leitung');

        $daten = $this->antwort(fn() => $leitung()->responses(['id' => $fuerAlle]))->nutzdaten();
        $this->assertSame([['Lena', 'accepted']], array_map(fn($t) => [$t['name'], $t['status']], $daten['responses']));
        $this->assertSame(403, $this->antwort(fn() => $leitung()->responses(['id' => $this->event]))->status, 'Bereich Kasse leitet sie nicht');

        $liste = array_column($this->antwort(fn() => $leitung()->list())->nutzdaten(), 'accepted_count', 'title');
        ksort($liste);
        $this->assertSame(['Betriebsversammlung' => 1, 'Sommerfest' => null], $liste);
    }

    public function testZusagenInDerListeWieImDialogNurVonAktiven(): void
    {
        $this->melde('ma-paula', $this->event, 'accepted');
        $this->melde('ma-alt', $this->event, 'accepted');

        $liste = array_column($this->antwort(fn() => $this->controller('planner', null)->list())->nutzdaten(), 'accepted_count', 'id');
        $dialog = $this->antwort(fn() => $this->controller('planner', null)->responses(['id' => $this->event]))->nutzdaten()['counts']['accepted'];

        $this->assertSame(1, $dialog);
        $this->assertSame($dialog, (int)$liste[$this->event]);
    }

    public function testMitarbeiterSehenDieTeilnehmerlisteNicht(): void
    {
        $this->assertSame(403, $this->antwort(fn() => $this->controller('employee', 'ma-paula')->responses(['id' => $this->event]))->status);
    }
}
