<?php
/**
 * AbsencesController (Admin-Pfad):
 * Datumsvalidierung, delete-404, halbe Tage.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class AbwesenheitenHarness extends \AbsencesController {
    use EingabeSetzen;
}

class AbwesenheitenAdminCrudTest extends TestCase
{
    private AbwesenheitenHarness $c;
    private string $maId;

    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
        $this->alsBenutzer($this->createAdmin());
        // 'vacation' ist durch die Migrationen bereits angelegt: Flags für den Test setzen
        $this->db->exec("UPDATE absence_types SET half_days_allowed=1, has_allowance=1 WHERE id='vacation'");
        $ma = $this->createMitarbeiter('Max');
        $this->maId = $ma['id'];
        $this->c = new AbwesenheitenHarness($this->db);
    }

    protected function tearDown(): void { \Registry::set('currentUser', null); parent::tearDown(); }

    public function testCreateMitUngueltigemDatumAbgelehnt(): void
    {
        $this->c->setInput(['start_date' => '2026-13-40', 'end_date' => '2026-13-41', 'employee_id' => $this->maId, 'type_id' => 'vacation']);
        $this->assertSame(400, $this->statusVon(fn() => $this->c->create()));
    }

    public function testCreateOhnePflichtfelderAbgelehnt(): void
    {
        $this->c->setInput(['start_date' => '2026-05-01']);
        $this->assertSame(400, $this->statusVon(fn() => $this->c->create()));
    }

    public function testHalberTagWirdGespeichertUndBerechnet(): void
    {
        // Mo 04.05.2026 – Fr 08.05.2026, halber Tag am Ende
        $this->c->setInput([
            'start_date' => '2026-05-04', 'end_date' => '2026-05-08',
            'employee_id' => $this->maId, 'type_id' => 'vacation',
            'half_day_end' => 1,
        ]);
        $r = $this->antwort(fn() => $this->c->create());
        $this->assertSame(200, $r->status);
        $this->assertEqualsWithDelta(4.5, (float)$r->nutzdaten()['days'], 0.01);
        $row = $this->db->query("SELECT half_day_end FROM absences WHERE employee_id='{$this->maId}'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(1, (int)$row['half_day_end']);
    }

    public function testDeleteUnbekannteIdLiefert404(): void
    {
        $this->c->setInput([]);
        $this->assertSame(404, $this->statusVon(fn() => $this->c->delete(['id' => 999999])));
    }

    private function statusVon(callable $aktion): int
    {
        return $this->antwort($aktion)->status;
    }

    public function testEinzelnerTagMitBeidenHalbenTagenAbgelehnt(): void
    {
        $this->c->setInput(['start_date' => '2026-05-05', 'end_date' => '2026-05-05', 'employee_id' => $this->maId,
            'type_id' => 'vacation', 'half_day_start' => 1, 'half_day_end' => 1]);
        $this->assertSame(400, $this->statusVon(fn() => $this->c->create()));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM absences")->fetchColumn());
    }

    public function testUngueltigeAngabenErgeben400(): void
    {
        $gueltig = ['start_date' => '2026-05-05', 'end_date' => '2026-05-05', 'employee_id' => $this->maId, 'type_id' => 'vacation'];
        $this->c->setInput(['type_id' => ['vacation']] + $gueltig);
        $this->assertSame(400, $this->statusVon(fn() => $this->c->create()));
        $this->c->setInput(['note' => ['x']] + $gueltig);
        $this->assertSame(400, $this->statusVon(fn() => $this->c->create()));
        $this->assertSame(400, $this->statusVon(fn() => $this->c->listByWeek(['year' => 2026, 'week' => 99])));
        $this->assertSame(400, $this->statusVon(fn() => $this->c->listByWeek(['year' => 'abc', 'week' => 3])));
    }
}
