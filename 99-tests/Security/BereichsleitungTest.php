<?php
/**
 * Bereichsleitung: Eine Leitung des Bereichs Lager darf im Bereich Kasse
 * weder lesen noch schreiben. Jede Route prüft den Bereich serverseitig.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class BereichsleitungTest extends TestCase
{
    private const JAHR = 2026;
    private const KW = 20;
    private const MONTAG = '2026-05-11';

    private string $lager;
    private string $kasse;
    private string $maLager;
    private string $maKasse;
    private string $schichtLager;
    private string $schichtKasse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->lager = $this->createBereich('Lager')['id'];
        $this->kasse = $this->createBereich('Kasse')['id'];
        $this->maLager = $this->mitarbeiterIn('Lars Lager', $this->lager);
        $this->maKasse = $this->mitarbeiterIn('Karla Kasse', $this->kasse);
        $this->schichtLager = (string)$this->createSchicht($this->lager, ['year' => self::JAHR, 'week' => self::KW, 'name' => 'Früh Lager'])['id'];
        $this->schichtKasse = (string)$this->createSchicht($this->kasse, ['year' => self::JAHR, 'week' => self::KW, 'name' => 'Früh Kasse'])['id'];
        $this->createZuweisung(self::JAHR, self::KW, $this->maLager, $this->schichtLager, self::MONTAG);
        $this->createZuweisung(self::JAHR, self::KW, $this->maKasse, $this->schichtKasse, self::MONTAG);

        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('u-leitung', 'leitung', 'x', 'area_manager')");
        $this->db->prepare("INSERT INTO user_areas (user_id, area_id) VALUES ('u-leitung', ?)")->execute([$this->lager]);
        $this->alsBenutzer(['id' => 'u-leitung', 'username' => 'leitung', 'role' => 'area_manager', 'employee_id' => null]);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    private function mitarbeiterIn(string $name, string $bereich): string
    {
        $id = $this->createMitarbeiter($name)['id'];
        \EmployeeAreas::set($this->db, $id, [$bereich]);
        return $id;
    }

    /** Ruft eine Controller-Aktion als Bereichsleitung auf */
    private function rufe(string $controller, string $aktion, array $input = [], array $params = [], array $get = []): ControllerAntwort
    {
        $_GET = $get;
        $objekt = match ($controller) {
            'AbsencesController' => new class($this->db) extends \AbsencesController { use EingabeSetzen; },
            'AreasController' => new class($this->db) extends \AreasController { use EingabeSetzen; },
            'ReportsController' => new class($this->db) extends \ReportsController { use EingabeSetzen; },
            'AssignmentsController' => new class($this->db) extends \AssignmentsController { use EingabeSetzen; },
            'EmployeesController' => new class($this->db) extends \EmployeesController { use EingabeSetzen; },
            'ShiftsController' => new class($this->db) extends \ShiftsController { use EingabeSetzen; },
            'LeaveAdminController' => new class($this->db) extends \LeaveAdminController { use EingabeSetzen; },
            'AvailabilityRulesController' => new class($this->db) extends \AvailabilityRulesController { use EingabeSetzen; },
            'WeekTemplatesController' => new class($this->db) extends \WeekTemplatesController { use EingabeSetzen; },
        };
        $objekt->setInput($input);
        return $this->antwort(fn() => $objekt->$aktion($params));
    }

    private function zuweisung(string $schicht, string $mitarbeiter, string $datum = self::MONTAG): array
    {
        return ['year' => self::JAHR, 'week' => self::KW, 'employee_id' => $mitarbeiter, 'shift_id' => $schicht, 'date' => $datum];
    }

    public function testListenEnthaltenNurEigeneBereiche(): void
    {
        $this->assertSame(['Lager'], array_column($this->rufe('AreasController', 'list')->nutzdaten(), 'name'));
        $this->assertSame(['Lars Lager'], array_column($this->rufe('EmployeesController', 'list')->nutzdaten(), 'name'));
        $schichten = $this->rufe('ShiftsController', 'listByWeek', [], ['year' => self::JAHR, 'week' => self::KW])->nutzdaten();
        $this->assertSame(['Früh Lager'], array_column($schichten, 'name'));
        $plan = $this->rufe('AssignmentsController', 'list', [], ['year' => self::JAHR, 'week' => self::KW])->nutzdaten();
        $this->assertSame([$this->maLager], array_keys((array)$plan['assignments']));
        $soll = $this->rufe('ReportsController', 'getWeekTargets', [], ['year' => self::JAHR, 'week' => self::KW])->nutzdaten();
        $this->assertSame([$this->maLager], array_keys($soll));
    }

    public function testSchichtenFremderBereicheSindGesperrt(): void
    {
        $neu = ['year' => self::JAHR, 'week' => self::KW, 'weekday' => 2, 'name' => 'Spät', 'start_time' => '14:00',
            'end_time' => '22:00', 'hours' => 8, 'required_staff' => 1, 'needs_lead' => 0, 'color' => '#123456'];

        $this->assertSame(403, $this->rufe('ShiftsController', 'create', $neu + ['area_id' => $this->kasse])->status);
        $this->assertSame(403, $this->rufe('ShiftsController', 'update', $neu + ['area_id' => $this->lager], ['id' => $this->schichtKasse])->status);
        $this->assertSame(403, $this->rufe('ShiftsController', 'delete', [], ['id' => $this->schichtKasse])->status);
        $this->assertSame(200, $this->rufe('ShiftsController', 'create', $neu + ['area_id' => $this->lager])->status);
    }

    public function testZuweisungenNurEigeneSchichtenUndMitarbeiter(): void
    {
        $this->assertSame(403, $this->rufe('AssignmentsController', 'add', $this->zuweisung($this->schichtKasse, $this->maLager))->status);
        $this->assertSame(403, $this->rufe('AssignmentsController', 'add', $this->zuweisung($this->schichtLager, $this->maKasse))->status);
        $dienstag = (string)$this->createSchicht($this->lager, ['year' => self::JAHR, 'week' => self::KW, 'weekday' => 2])['id'];
        $this->assertSame(200, $this->rufe('AssignmentsController', 'add', $this->zuweisung($dienstag, $this->maLager, '2026-05-12'))->status);
        $lead = ['year' => self::JAHR, 'week' => self::KW, 'shift_id' => $this->schichtKasse, 'date' => self::MONTAG, 'employee_id' => $this->maLager];
        $this->assertSame(403, $this->rufe('AssignmentsController', 'addLead', $lead)->status);
    }

    public function testAbwesenheitenUndUrlaubNurEigeneMitarbeiter(): void
    {
        $abwesenheit = ['type_id' => 'vacation', 'start_date' => '2026-06-01', 'end_date' => '2026-06-02'];
        $this->assertSame(403, $this->rufe('AbsencesController', 'create', $abwesenheit + ['employee_id' => $this->maKasse])->status);

        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES (?, 'vacation', '2026-07-01', '2026-07-02', 'requested', 2)")
            ->execute([$this->maKasse]);
        $antragKasse = (string)$this->db->lastInsertId();
        $this->setting('leave', 'mail_on_approval', '0');
        $this->setting('leave', 'mail_on_rejection', '0');

        $this->assertSame(403, $this->rufe('LeaveAdminController', 'approve', [], ['id' => $antragKasse])->status);
        $offen = $this->rufe('LeaveAdminController', 'listRequests', [], [], ['status' => 'requested'])->nutzdaten();
        $this->assertSame([], $offen);
        $this->assertSame(0, $this->rufe('LeaveAdminController', 'countPending')->nutzdaten()['count']);
        $this->assertSame(403, $this->rufe('AvailabilityRulesController', 'create', ['employee_id' => $this->maKasse, 'kind' => 'weekday'])->status);
    }

    public function testMitarbeiterBearbeitenOhneStatusUndFremdeZuordnungen(): void
    {
        $stammdaten = fn(string $id, array $bereiche, array $extra = []) => $extra + [
            'name' => 'Lars Lager', 'weekly_hours' => 30, 'email' => null, 'area_ids' => $bereiche,
            'work_days' => [1, 2], 'active' => 1,
        ];

        $this->assertSame(403, $this->rufe('EmployeesController', 'update', $stammdaten($this->maKasse, [$this->kasse]), ['id' => $this->maKasse])->status);

        // Zusätzliche Zuordnung zu einem fremden Bereich ist nicht erlaubt
        $this->assertSame(403, $this->rufe('EmployeesController', 'update', $stammdaten($this->maLager, [$this->lager, $this->kasse]), ['id' => $this->maLager])->status);

        // Stunden ändern geht, Status und Jahresurlaub bleiben
        $jahresurlaubVorher = $this->db->query("SELECT annual_leave_days FROM employees WHERE id = '{$this->maLager}'")->fetchColumn();
        $antwort = $this->rufe('EmployeesController', 'update', $stammdaten($this->maLager, [$this->lager], ['active' => 0, 'annual_leave_days' => 40]), ['id' => $this->maLager]);
        $this->assertSame(200, $antwort->status);
        $ma = $this->db->query("SELECT weekly_hours, active, annual_leave_days FROM employees WHERE id = '{$this->maLager}'")->fetch();
        $this->assertEquals(30, $ma['weekly_hours']);
        $this->assertSame(1, (int)$ma['active']);
        $this->assertEquals($jahresurlaubVorher, $ma['annual_leave_days']);
    }

    public function testEmailNurSolangeKeinBenutzerkontoBesteht(): void
    {
        $stammdaten = fn(?string $email) => [
            'name' => 'Lars Lager', 'weekly_hours' => 40, 'email' => $email, 'area_ids' => [$this->lager],
            'work_days' => [1, 2], 'active' => 1,
        ];
        $email = fn() => $this->db->query("SELECT email FROM employees WHERE id = '{$this->maLager}'")->fetchColumn();

        // Ohne Konto ist die Adresse eine Kontaktangabe
        $this->assertSame(200, $this->rufe('EmployeesController', 'update', $stammdaten('lars@example.org'), ['id' => $this->maLager])->status);
        $this->assertSame('lars@example.org', $email());

        // Mit Konto, auch einem noch nie genutzten: Die Adresse bekäme Einladung und Reset-Link
        $this->db->prepare("INSERT INTO users (id, username, email, password_hash, role, employee_id) VALUES ('u-lars', 'lars', 'lars@example.org', 'x', 'employee', ?)")
            ->execute([$this->maLager]);
        $antwort = $this->rufe('EmployeesController', 'update', $stammdaten('leitung@example.org'), ['id' => $this->maLager]);
        $this->assertSame(403, $antwort->status);
        $this->assertSame('lars@example.org', $email());

        // Andere Stammdaten bleiben änderbar
        $this->assertSame(200, $this->rufe('EmployeesController', 'update', ['weekly_hours' => 30] + $stammdaten('lars@example.org'), ['id' => $this->maLager])->status);
    }

    public function testKeineRechteAusserhalbDerRolle(): void
    {
        $this->assertSame(403, $this->rufe('EmployeesController', 'delete', [], ['id' => $this->maLager])->status);
        $this->assertSame(403, $this->rufe('AreasController', 'create', ['id' => 'b-neu', 'name' => 'Neu'])->status);
        $this->assertSame(403, $this->rufe('LeaveAdminController', 'updateSettings', ['mail_on_approval' => '1'])->status);
        $this->assertSame(403, $this->rufe('WeekTemplatesController', 'create', ['name' => 'Vorlage', 'week' => self::KW, 'year' => self::JAHR])->status);
    }

    public function testSchichtgruppenFremderBereicheBleibenUnangetastet(): void
    {
        // Gruppe über beide Bereiche (z. B. von der Planung so angelegt)
        $this->db->prepare("UPDATE shifts SET group_id = 'grp_x' WHERE id IN (?, ?)")->execute([$this->schichtLager, $this->schichtKasse]);

        $antwort = $this->rufe('ShiftsController', 'delete', ['delete_group' => true], ['id' => $this->schichtLager]);

        $this->assertSame(200, $antwort->status);
        $uebrig = $this->db->query("SELECT id, group_id FROM shifts")->fetchAll();
        $this->assertSame([['id' => (int)$this->schichtKasse, 'group_id' => null]], $uebrig);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM assignments WHERE as_lead = 0 AND shift_id = {$this->schichtKasse}")->fetchColumn());
    }

    public function testFremdeSchichtgruppeNichtUebernehmbar(): void
    {
        $this->db->prepare("UPDATE shifts SET group_id = 'grp_kasse' WHERE id = ?")->execute([$this->schichtKasse]);
        $neu = ['year' => self::JAHR, 'week' => self::KW, 'weekday' => 1, 'name' => 'Früh', 'start_time' => '08:00',
            'end_time' => '16:00', 'required_staff' => 1, 'area_id' => $this->lager];

        $this->assertSame(403, $this->rufe('ShiftsController', 'create', $neu + ['group_id' => 'grp_kasse'])->status);
        $this->assertSame(403, $this->rufe('ShiftsController', 'update', $neu + ['group_id' => 'grp_kasse'], ['id' => $this->schichtLager])->status);
        $this->assertSame(200, $this->rufe('ShiftsController', 'create', $neu + ['group_id' => 'grp_neu'])->status);
    }

    public function testVorlagenZeigenNurSchichtenEigenerBereiche(): void
    {
        $this->db->exec("INSERT INTO week_templates (id, name) VALUES (1, 'Standardwoche')");
        $schicht = $this->db->prepare("INSERT INTO week_template_shifts (template_id, weekday, name, start_time, end_time, hours, required_staff, area_id, group_id)
            VALUES (1, 1, ?, '08:00', '16:00', 8, 1, ?, ?)");
        $schicht->execute(['Früh Lager', $this->lager, null]);
        $schicht->execute(['Früh Kasse', $this->kasse, 'grp_kasse']);

        $vorlage = $this->rufe('WeekTemplatesController', 'get', [], ['id' => 1])->nutzdaten();
        $this->assertSame(['Früh Lager'], array_column($vorlage['shifts'], 'name'));
        $liste = $this->rufe('WeekTemplatesController', 'list')->nutzdaten();
        $this->assertSame(1, $liste[0]['shift_count']);
    }

    public function testMonatsberichtOhneZugeordneteBereicheZeigtNichts(): void
    {
        $this->db->exec("DELETE FROM user_areas WHERE user_id = 'u-leitung'");

        $bericht = $this->rufe('ReportsController', 'getMonthReport', [], [], ['month' => '5', 'year' => '2026'])->nutzdaten();

        $this->assertSame(0, $bericht['total_shifts']);
        $this->assertSame(0, $bericht['total_actual_hours']);
        $this->assertSame(0, $bericht['target_positions']);
        $this->assertSame([], $bericht['areas']);
    }

    public function testMonatsberichtBereicheAlsArray(): void
    {
        $bericht = $this->rufe('ReportsController', 'getMonthReport', [], [], ['month' => '5', 'year' => '2026', 'area_ids' => [$this->lager]])->nutzdaten();

        $this->assertSame([$this->lager], $bericht['filter_area_ids']);
        $this->assertSame(1, $bericht['total_shifts']);
    }
}
