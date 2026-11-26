<?php
/**
 * Serverseitige Konfliktprüfung in addZuweisung.
 *
 * - Ein (wirksam) abwesender Mitarbeiter kann nicht eingeplant werden (409).
 * - Eine Schicht, die nicht zur angegebenen KW gehört, wird abgelehnt (400).
 * - Eine gültige Zuweisung ohne Konflikt wird angelegt.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class DienstplanControllerConflictHarness extends \AssignmentsController {
    use EingabeSetzen;
}

class DienstplanConflictTest extends TestCase
{
    private DienstplanControllerConflictHarness $controller;
    private string $maId;
    private $schichtId;

    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
        \Registry::set('currentUser', ['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);

        $bereich = $this->createBereich('B1');
        $ma = $this->createMitarbeiter('Max');
        $this->maId = $ma['id'];

        $this->db->prepare("INSERT INTO shifts (year,week,weekday,area_id,name,start_time,end_time,hours,required_staff)
                            VALUES (2024,25,1,?, 'Früh','08:00','16:00',8.0,1)")->execute([$bereich['id']]);
        $this->schichtId = $this->db->lastInsertId();

        $this->controller = new DienstplanControllerConflictHarness($this->db, \Registry::get('auth'));
    }

    protected function tearDown(): void
    {
        \Registry::set('currentUser', null);
        parent::tearDown();
    }

    public function testAbwesenderMitarbeiterWirdAbgelehnt(): void
    {
        // Abwesenheitstyp + genehmigte Abwesenheit über den Zieltag
        $this->db->exec("INSERT OR IGNORE INTO absence_types (id, name) VALUES ('vacation','Urlaub')");
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status)
                            VALUES (?, 'vacation', '2024-06-17', '2024-06-21', 'approved')")->execute([$this->maId]);

        $this->controller->setInput([
            'year' => 2024, 'week' => 25, 'employee_id' => $this->maId,
            'shift_id' => $this->schichtId, 'date' => '2024-06-17'
        ]);
        $this->assertSame(409, $this->antwort(fn() => $this->controller->add())->status);
    }

    public function testSchichtAusFalscherKwWirdAbgelehnt(): void
    {
        $this->controller->setInput([
            'year' => 2024, 'week' => 26, 'employee_id' => $this->maId, // Schicht ist in KW 25
            'shift_id' => $this->schichtId, 'date' => '2024-06-24'
        ]);
        $this->assertSame(400, $this->antwort(fn() => $this->controller->add())->status);
    }

    public function testGueltigeZuweisungWirdAngelegt(): void
    {
        $this->controller->setInput([
            'year' => 2024, 'week' => 25, 'employee_id' => $this->maId,
            'shift_id' => $this->schichtId, 'date' => '2024-06-17'
        ]);
        $this->assertSame(200, $this->antwort(fn() => $this->controller->add())->status);
        $count = (int)$this->db->query("SELECT COUNT(*) FROM assignments WHERE as_lead = 0 AND employee_id='{$this->maId}'")->fetchColumn();
        $this->assertSame(1, $count);
    }
}
