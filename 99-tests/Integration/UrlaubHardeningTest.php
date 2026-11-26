<?php
/**
 * Urlaub-Härtung:
 * - update lehnt negatives/überhöhtes jahresanspruch ab
 * - updateSpecialLeaveReason erzwingt days > 0
 * - request lehnt einen nicht selbst beantragbaren Sonderurlaub-Grund ab
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class UrlaubHardeningTest extends TestCase
{
    private function asRole(string $role): void
    {
        $this->alsBenutzer(['id' => 'u1', 'username' => 'u', 'role' => $role, 'employee_id' => 'ma-1']);
    }

    private function rufe(string $klasse, string $aktion, array $input, array $params = []): ControllerAntwort
    {
        $controller = match ($klasse) {
            'Kontingent' => new class($this->db) extends \LeaveAllowancesController { use EingabeSetzen; },
            'AbsenceTypes' => new class($this->db) extends \AbsenceTypesController { use EingabeSetzen; },
            'Urlaub' => new class($this->db) extends \LeaveController { use EingabeSetzen; },
        };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    public function testUpdateKontingentLehntNegativenAnspruchAb(): void
    {
        $this->asRole('admin');
        $this->db->exec("INSERT INTO employees (id,name,weekly_hours,active) VALUES ('ma-1','Max',40,1)");
        $this->db->exec("INSERT INTO leave_allowances (id, employee_id, absence_type_id, year, entitlement) VALUES (1, 'ma-1', 'vacation', 2026, 30)");
        $this->assertSame(400, $this->rufe('Kontingent', 'update', ['entitlement' => -5, 'carry_over' => 0], ['id' => 1])->status);
    }

    public function testUpdateSonderurlaubGrundErzwingtTageGroesserNull(): void
    {
        $this->asRole('admin');
        $this->db->exec("INSERT INTO special_leave_reasons (id,label,days) VALUES (100,'Test-Grund',2)");
        $this->assertSame(400, $this->rufe('AbsenceTypes', 'updateSpecialLeaveReason', ['label' => 'Test-Grund', 'days' => 0], ['id' => 100])->status);
    }

    public function testBeantragenLehntNichtBeantragbarenSonderurlaubGrundAb(): void
    {
        // Typ 'special_leave' + ein Grund, der NICHT selbst beantragbar ist
        $this->db->exec("INSERT OR IGNORE INTO absence_types (id,name,color) VALUES ('special_leave','Sonderurlaub','#888')");
        // Without a fixed id: the seed data (and own adaptations) may use any id
        $this->db->exec("INSERT INTO special_leave_reasons (label,days,requestable_by_employee,active) VALUES ('Intern',3,0,1)");
        $grund = (int)$this->db->lastInsertId();
        $this->db->exec("INSERT OR IGNORE INTO employees (id,name,weekly_hours,active) VALUES ('ma-1','Max',40,1)");
        $this->asRole('employee');

        $antwort = $this->rufe('Urlaub', 'request', [
            'type_id' => 'special_leave', 'start_date' => '2026-05-04', 'end_date' => '2026-05-05',
            'note' => 'test', 'special_leave_reason_id' => $grund,
        ]);
        $this->assertSame(400, $antwort->status, 'Grund ist nicht selbst beantragbar');
    }
}
