<?php
/**
 * Eingabeprüfung und Bereichsgrenzen verschiedener Endpunkte: Urlaubssperren,
 * Nachrichten, Ankündigungen, Mitarbeiterliste und Pools.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class UAH extends \LeaveAdminController { use EingabeSetzen; }
class NH extends \MessagesController { use EingabeSetzen; }
class BH extends \AreasController { use EingabeSetzen; }

class EingabepruefungTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
        $this->alsBenutzer($this->createAdmin());
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('1', 'Bereich 1'), ('2', 'Bereich 2')");
    }

    protected function tearDown(): void { \Registry::set('currentUser', null); parent::tearDown(); }

    public function testCreateSperreUngueltigerTyp(): void
    {
        $c = new UAH($this->db);
        $c->setInput(['start_date' => '2026-05-01', 'end_date' => '2026-05-10', 'label' => 'X', 'kind' => 'quatsch']);
        $this->assertSame(400, $this->antwort(fn() => $c->createBlackout([]))->status);
    }
    public function testCreateSperreBisVorVon(): void
    {
        $c = new UAH($this->db);
        $c->setInput(['start_date' => '2026-05-10', 'end_date' => '2026-05-01', 'label' => 'X', 'kind' => 'block']);
        $this->assertSame(400, $this->antwort(fn() => $c->createBlackout([]))->status);
    }

    public function testNachrichtUpdateOhneTitel(): void
    {
        $this->db->exec("INSERT INTO messages (id, kind, title, active) VALUES (1,'announcement','Alt',1)");
        $c = new NH($this->db);
        $c->setInput(['title' => '']);
        $this->assertSame(400, $this->antwort(fn() => $c->update(['id' => 1]))->status);
    }
    public function testNachrichtUpdateUnbekannteId(): void
    {
        $c = new NH($this->db);
        $c->setInput(['title' => 'Neu']);
        $this->assertSame(404, $this->antwort(fn() => $c->update(['id' => 999]))->status);
    }

    public function testMarkAlleGelesenNurEigeneBereiche(): void
    {
        $this->db->exec("INSERT INTO employees (id,name,weekly_hours) VALUES ('ma-1','Max',40)");
        $this->db->exec("INSERT INTO employee_areas (employee_id, area_id) VALUES ('ma-1', '1')");
        $this->db->exec("INSERT INTO messages (id, kind, title, area_id, active) VALUES (10,'announcement','Eigen','1',1)");
        $this->db->exec("INSERT INTO messages (id, kind, title, area_id, active) VALUES (11,'announcement','Fremd','2',1)");
        \Registry::set('currentUser', ['id' => 'u-ma', 'username' => 'max', 'role' => 'employee', 'employee_id' => 'ma-1']);
        $c = new NH($this->db);
        $c->setInput([]);
        $this->assertSame(200, $this->antwort(fn() => $c->markAllRead([]))->status);
        $gelesen = $this->db->query("SELECT message_id FROM message_reads WHERE employee_id='ma-1'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('10', array_map('strval', $gelesen), 'eigene Bereichs-Nachricht als gelesen');
        $this->assertNotContains('11', array_map('strval', $gelesen), 'bereichsfremde Nachricht NICHT als gelesen');
    }

    public function testGetMitarbeiterOhneInaktive(): void
    {
        $this->db->exec("INSERT INTO employees (id,name,weekly_hours,active) VALUES ('m-akt','Aktiv Anna',40,1)");
        $this->db->exec("INSERT INTO employees (id,name,weekly_hours,active) VALUES ('m-anon','Anonymisiert_abc',30,0)");
        $c = new BH($this->db);
        $r = $this->antwort(fn() => $c->getEmployees(['id' => 'b1']));
        $this->assertSame(200, $r->status);
        $namen = array_column($r->nutzdaten(), 'name');
        $this->assertContains('Aktiv Anna', $namen);
        $this->assertNotContains('Anonymisiert_abc', $namen, 'inaktive/anonymisierte MA dürfen nicht erscheinen');
    }

    public function testPoolUpdateFiltertBereichsfremde(): void
    {
        $this->db->exec("INSERT OR IGNORE INTO areas (id,name,color) VALUES ('b1','B1','#3b82f6'), ('b2','B2','#3b82f6')");
        $this->db->exec("INSERT INTO employees (id,name,weekly_hours,active) VALUES ('ma-in','In',40,1)");
        $this->db->exec("INSERT INTO employees (id,name,weekly_hours,active) VALUES ('ma-out','Out',40,1)");
        $this->db->exec("INSERT INTO employee_areas (employee_id, area_id) VALUES ('ma-in', 'b1'), ('ma-out', 'b2')");
        $c = new BH($this->db);
        $c->setInput(['employee_ids' => ['ma-in', 'ma-out']]);
        $this->assertSame(200, $this->antwort(fn() => $c->updatePool(['id' => 'b1', 'kind' => 'weekend']))->status);
        $pool = $this->db->query("SELECT employee_id FROM area_pools WHERE area_id='b1' AND kind='weekend'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('ma-in', $pool);
        $this->assertNotContains('ma-out', $pool, 'bereichsfremde ID muss verworfen werden');
    }
}
