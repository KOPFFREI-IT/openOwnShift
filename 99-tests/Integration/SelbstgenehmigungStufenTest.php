<?php
/**
 * Entscheidungen über den eigenen Urlaub (Einstellung leave.self_approval):
 * - 'admins' (Vorgabe): nur Admins entscheiden eigene Anträge und ändern das
 *   eigene Konto, alle anderen brauchen eine zweite Person
 * - 'nobody': auch Admins nicht
 * - 'all': alle mit der Rolle für die Aktion (bisheriges Verhalten)
 * Gesperrt: Antrag genehmigen/ablehnen, Stornierung genehmigen/ablehnen,
 * Kontingent anlegen/ändern, eigene Abwesenheit jeden Typs direkt
 * eintragen, ändern oder löschen. Antwort 403 mit Code self_approval.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class SelbstgenehmigungStufenTest extends TestCase
{
    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->tag = (date('Y') + 1) . '-06-02';
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, active) VALUES ('ma-ich', 'Ich', 40, 1), ('ma-andere', 'Andere', 40, 1)");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, employee_id) VALUES ('u-ich', 'ich', 'x', 'admin', 'ma-ich')");
        $this->db->exec("INSERT INTO leave_allowances (id, employee_id, absence_type_id, year, entitlement) VALUES
            (1, 'ma-ich', 'vacation', " . (date('Y') + 1) . ", 30), (2, 'ma-andere', 'vacation', " . (date('Y') + 1) . ", 30)");
    }

    private function als(string $rolle): void
    {
        $this->alsBenutzer(['id' => 'u-ich', 'username' => 'ich', 'role' => $rolle, 'employee_id' => 'ma-ich']);
    }

    private function antrag(string $mitarbeiter, string $status = 'requested', string $typ = 'vacation'): int
    {
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days, requested_at)
            VALUES (?, ?, ?, ?, ?, 1, CURRENT_TIMESTAMP)")->execute([$mitarbeiter, $typ, $this->tag, $this->tag, $status]);
        return (int)$this->db->lastInsertId();
    }

    private function rufe(string $klasse, string $aktion, array $params = [], array $input = []): ControllerAntwort
    {
        $controller = match ($klasse) {
            'LeaveAdmin' => new class($this->db) extends \LeaveAdminController { use EingabeSetzen; },
            'Allowances' => new class($this->db) extends \LeaveAllowancesController { use EingabeSetzen; },
            'Absences' => new class($this->db) extends \AbsencesController { use EingabeSetzen; },
            'Employees' => new class($this->db) extends \EmployeesController { use EingabeSetzen; },
            'CompanyHolidays' => new class($this->db) extends \CompanyHolidaysController { use EingabeSetzen; },
            'AbsenceTypes' => new class($this->db) extends \AbsenceTypesController { use EingabeSetzen; },
        };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    /** Status und Fehlercode aller gesperrten Aktionen am eigenen Mitarbeiter */
    private function eigeneAktionen(string $rolle): array
    {
        $ergebnis = [];
        // Absences are entered directly only by the scheduling roles
        if ($rolle !== 'leave_manager') {
            $ergebnis['urlaub_eintragen'] = $this->rufe('Absences', 'create', [], [
                'employee_id' => 'ma-ich', 'type_id' => 'vacation', 'start_date' => (date('Y') + 1) . '-08-04', 'end_date' => (date('Y') + 1) . '-08-04',
            ]);
            $ergebnis['urlaub_loeschen'] = $this->rufe('Absences', 'delete', ['id' => $this->antrag('ma-ich', 'approved')]);
        }
        $ergebnis['genehmigen'] = $this->rufe('LeaveAdmin', 'approve', ['id' => $this->antrag('ma-ich')]);
        $ergebnis['ablehnen'] = $this->rufe('LeaveAdmin', 'reject', ['id' => $this->antrag('ma-ich')]);
        $ergebnis['storno_genehmigen'] = $this->rufe('LeaveAdmin', 'approveCancellation', ['id' => $this->antrag('ma-ich', 'cancel_requested')]);
        $ergebnis['storno_ablehnen'] = $this->rufe('LeaveAdmin', 'rejectCancellation', ['id' => $this->antrag('ma-ich', 'cancel_requested')]);
        $ergebnis['konto_aendern'] = $this->rufe('Allowances', 'update', ['id' => 1], ['entitlement' => 35]);
        $ergebnis['konto_anlegen'] = $this->rufe('Allowances', 'create', [], ['employee_id' => 'ma-ich', 'year' => (int)date('Y') + 2, 'entitlement' => 40]);
        return array_map(fn(ControllerAntwort $a) => [$a->status, $a->code()], $ergebnis);
    }

    /** @return array<string, array{0: ?string, 1: string, 2: bool}> Einstellung, Rolle, erlaubt */
    public static function stufen(): array
    {
        return [
            'Vorgabe: Urlaubsverwaltung nicht' => [null, 'leave_manager', false],
            'Vorgabe: Planung nicht' => [null, 'planner', false],
            'Vorgabe: Admin ja' => [null, 'admin', true],
            'admins: Urlaubsverwaltung nicht' => ['admins', 'leave_manager', false],
            'nobody: auch Admin nicht' => ['nobody', 'admin', false],
            'nobody: Planung nicht' => ['nobody', 'planner', false],
            'all: Urlaubsverwaltung ja' => ['all', 'leave_manager', true],
            'all: Planung ja' => ['all', 'planner', true],
        ];
    }

    /** @dataProvider stufen */
    #[\PHPUnit\Framework\Attributes\DataProvider('stufen')]
    public function testEigeneEntscheidungenJeStufe(?string $stufe, string $rolle, bool $erlaubt): void
    {
        $this->setting('leave', 'self_approval', $stufe);
        $this->als($rolle);

        foreach ($this->eigeneAktionen($rolle) as $aktion => [$status, $code]) {
            if ($erlaubt) {
                $this->assertSame(200, $status, $aktion);
            } else {
                $this->assertSame([403, 'self_approval'], [$status, $code], $aktion);
            }
        }
        if (!$erlaubt) {
            // Nothing changed
            $this->assertSame(30.0, (float)$this->db->query("SELECT entitlement FROM leave_allowances WHERE id = 1")->fetchColumn());
            $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM absences WHERE employee_id = 'ma-ich' AND start_date LIKE '%-08-04'")->fetchColumn());
        }
    }

    public function testFremdeAntraegeUndKontenBleibenMoeglich(): void
    {
        $this->setting('leave', 'self_approval', 'nobody');
        $this->als('leave_manager');

        $this->assertSame(200, $this->rufe('LeaveAdmin', 'approve', ['id' => $this->antrag('ma-andere')])->status);
        $this->assertSame(200, $this->rufe('LeaveAdmin', 'reject', ['id' => $this->antrag('ma-andere')])->status);
        $this->assertSame(200, $this->rufe('Allowances', 'update', ['id' => 2], ['entitlement' => 28])->status);
    }

    public function testOwnAbsencesOfEveryTypeNeedASecondPerson(): void
    {
        $this->setting('leave', 'self_approval', 'nobody');
        $this->als('planner');

        // Not requestable and without allowance (sick): still a second person
        $antwort = $this->rufe('Absences', 'create', [], [
            'employee_id' => 'ma-ich', 'type_id' => 'sick', 'start_date' => $this->tag, 'end_date' => $this->tag,
        ]);
        $this->assertSame([403, 'self_approval'], [$antwort->status, $antwort->code()]);

        // Entered by someone else: the planner can neither change nor delete it
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES ('ma-ich', 'sick', ?, ?, 'approved', 1)")
            ->execute([$this->tag, $this->tag]);
        $id = (int)$this->db->lastInsertId();
        $antwort = $this->rufe('Absences', 'update', ['id' => $id], [
            'employee_id' => 'ma-ich', 'type_id' => 'sick', 'start_date' => $this->tag, 'end_date' => $this->tag, 'note' => 'geändert',
        ]);
        $this->assertSame([403, 'self_approval'], [$antwort->status, $antwort->code()]);
        $this->assertSame([403, 'self_approval'], [$this->rufe('Absences', 'delete', ['id' => $id])->status, $this->rufe('Absences', 'delete', ['id' => $id])->code()]);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM absences WHERE employee_id = 'ma-ich'")->fetchColumn());
    }

    public function testSwitchingTheTypeFlagsDoesNotOpenADirectEntry(): void
    {
        // The detour from the review: switch a requestable type with allowance
        // off, enter one's own absence, switch it back
        $this->setting('leave', 'self_approval', 'admins');
        $this->als('planner');
        $this->db->exec("INSERT INTO absence_types (id, name, color, requestable_by_employee, has_allowance)
            VALUES ('education', 'Bildungsurlaub', '#0ea5e9', 1, 1)");
        $umstellen = fn(int $an) => $this->rufe('AbsenceTypes', 'update', ['id' => 'education'],
            ['requestable_by_employee' => (bool)$an, 'has_allowance' => (bool)$an])->status;
        $this->assertSame(200, $umstellen(0));

        $antwort = $this->rufe('Absences', 'create', [], [
            'employee_id' => 'ma-ich', 'type_id' => 'education', 'start_date' => $this->tag, 'end_date' => $this->tag,
        ]);
        $this->assertSame(200, $umstellen(1));

        $this->assertSame([403, 'self_approval'], [$antwort->status, $antwort->code()]);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM absences WHERE employee_id = 'ma-ich'")->fetchColumn());
        // For other employees nothing changes
        $antwort = $this->rufe('Absences', 'create', [], [
            'employee_id' => 'ma-andere', 'type_id' => 'sick', 'start_date' => $this->tag, 'end_date' => $this->tag,
        ]);
        $this->assertSame(200, $antwort->status);
    }

    public function testListenKennzeichnenEigeneEintraege(): void
    {
        $eigener = $this->antrag('ma-ich');
        $fremder = $this->antrag('ma-andere');
        $this->als('leave_manager');

        $antraege = array_column($this->rufe('LeaveAdmin', 'listRequests')->nutzdaten(), 'can_decide', 'id');
        $this->assertSame([$eigener => false, $fremder => true], $antraege);
        $konten = array_column($this->rufe('Allowances', 'list', [], ['year' => (int)date('Y') + 1])->nutzdaten(), 'can_edit', 'employee_id');
        $this->assertSame(['ma-andere' => true, 'ma-ich' => false], $konten);

        $this->setting('leave', 'self_approval', 'all');
        $antraege = array_column($this->rufe('LeaveAdmin', 'listRequests')->nutzdaten(), 'can_decide', 'id');
        $this->assertSame([$eigener => true, $fremder => true], $antraege);
    }

    public function testEinstellungNimmtNurDieDreiStufen(): void
    {
        $this->assertSame('admins', \Settings::get($this->db, 'leave', 'self_approval'));
        $this->assertSame(['self_approval' => 'nobody'], \Settings::check('leave', ['self_approval' => 'nobody']));
        $this->expectException(\InvalidArgumentException::class);
        \Settings::check('leave', ['self_approval' => 'everyone']);
    }

    public function testEigenerJahresurlaubUeberDieStammdaten(): void
    {
        $this->als('planner');
        $eingabe = ['name' => 'Ich', 'weekly_hours' => 40, 'work_days' => [1, 2, 3, 4, 5], 'annual_leave_days' => 40];
        $antwort = $this->rufe('Employees', 'update', ['id' => 'ma-ich'], $eingabe);
        $this->assertSame([403, 'self_approval'], [$antwort->status, $antwort->code()]);
        $this->assertSame(30.0, (float)$this->db->query("SELECT annual_leave_days FROM employees WHERE id = 'ma-ich'")->fetchColumn());

        $this->setting('leave', 'self_approval', 'all');
        $this->assertSame(200, $this->rufe('Employees', 'update', ['id' => 'ma-ich'], $eingabe)->status);
    }

    public function testBetriebsferienNurFuerSichSelbst(): void
    {
        $this->als('planner');
        $eingabe = ['label' => 'Eigene Ferien', 'start_date' => (date('Y') + 1) . '-09-01', 'end_date' => (date('Y') + 1) . '-09-02',
            'deducts_leave' => 0, 'confirm_overdrawn' => true];
        $antwort = $this->rufe('CompanyHolidays', 'create', [], $eingabe + ['applies_to_all' => 0, 'employee_ids' => ['ma-ich', 'ma-andere']]);
        $this->assertSame([403, 'self_approval'], [$antwort->status, $antwort->code()]);

        // For other employees or for everyone it stays possible
        $this->assertSame(200, $this->rufe('CompanyHolidays', 'create', [], $eingabe + ['applies_to_all' => 0, 'employee_ids' => ['ma-andere']])->status);
        $this->assertSame(200, $this->rufe('CompanyHolidays', 'create', [], $eingabe + ['applies_to_all' => 1])->status);
    }

    public function testZaehlerOhneEigeneAntraege(): void
    {
        $this->antrag('ma-ich');
        $this->antrag('ma-andere');
        $this->als('leave_manager');
        $this->assertSame(1, $this->rufe('LeaveAdmin', 'countPending')->nutzdaten()['count']);
        $this->setting('leave', 'self_approval', 'all');
        $this->assertSame(2, $this->rufe('LeaveAdmin', 'countPending')->nutzdaten()['count']);
    }
}
