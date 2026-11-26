<?php
/**
 * Mitarbeiter sehen nur Nachrichten fürs Portal und Ankündigungen erst ab ihrem
 * Start, in allen Abfragen gleich (Liste, Woche, Archiv, einzeln, ungelesen).
 * Planende Rollen sehen auch interne Notizen, die Bereichsleitung nur ihre Bereiche.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class NachrichtenSichtbarkeitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b-kasse', 'Kasse'), ('b-lager', 'Lager')");
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours) VALUES ('ma-paula', 'Paula', 40)");
        $this->db->exec("INSERT INTO employee_areas (employee_id, area_id) VALUES ('ma-paula', 'b-kasse')");
        $this->nachricht('day_note', 'Öffentliche Notiz', ['date' => '2026-05-11']);
        $this->nachricht('day_note', 'Interne Notiz', ['date' => '2026-05-11', 'show_in_portal' => 0]);
        $this->nachricht('announcement', 'Aktuell');
        $this->nachricht('announcement', 'Geplant', ['valid_from' => date('Y-m-d H:i:s', strtotime('+2 days'))]);
        $this->nachricht('announcement', 'Nur Display', ['show_in_portal' => 0, 'show_on_display' => 1]);
        $this->nachricht('announcement', 'Lager intern', ['area_id' => 'b-lager']);
    }

    private function nachricht(string $typ, string $titel, array $felder = []): int
    {
        $daten = $felder + ['kind' => $typ, 'title' => $titel, 'active' => 1, 'show_in_portal' => 1, 'show_as_modal' => 1];
        $spalten = implode(', ', array_keys($daten));
        $platzhalter = implode(', ', array_fill(0, count($daten), '?'));
        $this->db->prepare("INSERT INTO messages ($spalten) VALUES ($platzhalter)")->execute(array_values($daten));
        return (int)$this->db->lastInsertId();
    }

    private function controller(string $rolle, ?string $employeeId = 'ma-paula', array $bereiche = []): \MessagesController
    {
        $this->alsBenutzer(['id' => 'u1', 'username' => 'u', 'role' => $rolle, 'employee_id' => $employeeId, 'area_permissions' => $bereiche]);
        return new class($this->db) extends \MessagesController { use EingabeSetzen; };
    }

    /** @return list<string> */
    private function titel(callable $aufruf): array
    {
        $titel = array_column($this->antwort($aufruf)->nutzdaten(), 'title');
        sort($titel);
        return $titel;
    }

    public function testMitarbeiterSiehtKeineInternenNotizen(): void
    {
        $c = $this->controller('employee');
        $_GET = ['year' => '2026', 'week' => '20'];
        $this->assertSame(['Öffentliche Notiz'], $this->titel(fn() => $c->schedule()));
        $_GET = ['kind' => 'day_note'];
        $this->assertSame(['Öffentliche Notiz'], $this->titel(fn() => $c->list()));
    }

    public function testPlanerSiehtInterneNotizenUndGeplanteAnkuendigungen(): void
    {
        $c = $this->controller('planner', null);
        $_GET = ['year' => '2026', 'week' => '20'];
        $this->assertSame(['Interne Notiz', 'Öffentliche Notiz'], $this->titel(fn() => $c->schedule()));
        $_GET = ['kind' => 'announcement'];
        $this->assertSame(['Aktuell', 'Geplant', 'Lager intern', 'Nur Display'], $this->titel(fn() => $c->list()));
        $_GET = [];
    }

    public function testArchivDesPortalsOhneGeplanteUndDisplayAnkuendigungen(): void
    {
        $c = $this->controller('employee');
        $this->assertSame(['Aktuell'], $this->titel(fn() => $c->archive()));
    }

    public function testArchivdauerAusDenPortalEinstellungen(): void
    {
        $this->nachricht('announcement', 'Vor zwei Monaten', ['created_at' => date('Y-m-d H:i:s', strtotime('-2 months'))]);
        $c = $this->controller('employee');
        $this->assertSame(['Aktuell', 'Vor zwei Monaten'], $this->titel(fn() => $c->archive()), 'Standard: 6 Monate');

        $this->setting('portal', 'announcement_archive_months', '1');
        $this->assertSame(['Aktuell'], $this->titel(fn() => $c->archive()));
    }

    public function testBereichsleitungSiehtImArchivNurIhreBereiche(): void
    {
        $c = $this->controller('area_manager', null, ['b-kasse']);
        $this->assertSame(['Aktuell', 'Geplant', 'Nur Display'], $this->titel(fn() => $c->archive()));
    }

    public function testAlleGelesenLaesstGeplanteAnkuendigungUngelesen(): void
    {
        $c = $this->controller('employee');
        $this->antwort(fn() => $c->markAllRead());
        $this->assertSame([], $this->titel(fn() => $c->unread()));

        // Die geplante Ankündigung beginnt: Sie erscheint jetzt als ungelesen
        $this->db->exec("UPDATE messages SET valid_from = '2020-01-01 00:00:00' WHERE title = 'Geplant'");
        $this->assertSame(['Geplant'], $this->titel(fn() => $c->unread()));
    }
}
