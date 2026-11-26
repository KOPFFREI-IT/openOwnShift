<?php
/**
 * Fehlerhafte Eingaben enden mit einer verständlichen 4xx-Antwort statt mit
 * einem Serverfehler (Fremdschlüssel, CHECK-Bedingungen, ungültige Daten).
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class FehlerhafteEingabenTest extends TestCase
{
    private string $maId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b1', 'Kasse')");
        $this->maId = $this->createMitarbeiter('Anna')['id'];
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    private function rufe(string $klasse, string $aktion, array $input = [], array $params = [], array $get = []): ControllerAntwort
    {
        $_GET = $get;
        $controller = match ($klasse) {
            'Abwesenheiten' => new class($this->db) extends \AbsencesController { use EingabeSetzen; },
            'Bereiche' => new class($this->db) extends \AreasController { use EingabeSetzen; },
            'Betriebsferien' => new class($this->db) extends \CompanyHolidaysController { use EingabeSetzen; },
            'Email' => new class($this->db) extends \EmailController { use EingabeSetzen; },
            'Import' => new class($this->db) extends \ImportController { use EingabeSetzen; },
            'Kontingent' => new class($this->db) extends \LeaveAllowancesController { use EingabeSetzen; },
            'Nachrichten' => new class($this->db) extends \MessagesController { use EingabeSetzen; },
            'Portal' => new class($this->db) extends \PortalController { use EingabeSetzen; },
            'Schichten' => new class($this->db) extends \ShiftsController { use EingabeSetzen; },
            'Schichtvorlagen' => new class($this->db) extends \ShiftTemplatesController { use EingabeSetzen; },
            'Urlaub' => new class($this->db) extends \LeaveController { use EingabeSetzen; },
            'Verfuegbarkeiten' => new class($this->db) extends \AvailabilityRulesController { use EingabeSetzen; },
            'WochenTemplates' => new class($this->db) extends \WeekTemplatesController { use EingabeSetzen; },
        };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    private function alsMitarbeiterin(): void
    {
        $this->alsBenutzer(['id' => 'u-anna', 'username' => 'anna', 'role' => 'employee', 'employee_id' => $this->maId]);
    }

    public function testMonatsstatistikMitUngueltigemMonat(): void
    {
        $this->alsMitarbeiterin();
        $this->assertSame(400, $this->rufe('Portal', 'getMonthlyStats', get: ['month' => '13', 'year' => '2026'])->status);
        $this->assertSame(400, $this->rufe('Portal', 'getMonthlyStats', get: ['month' => '0', 'year' => '2026'])->status);
    }

    public function testSonderurlaubEndeMitUngueltigemDatum(): void
    {
        $this->alsMitarbeiterin();
        $this->db->exec("INSERT INTO special_leave_reasons (id, label, days, requestable_by_employee, active) VALUES (100, 'Testgrund', 1, 1, 1)");

        $this->assertSame(400, $this->rufe('Urlaub', 'specialLeaveEnd', get: ['start_date' => '2026-13-45', 'reason_id' => '100'])->status);
    }

    public function testMitarbeiterZuordnenNurMitListeUndVorhandenemBereich(): void
    {
        $this->assertSame(400, $this->rufe('Bereiche', 'bulkEmployees', ['add' => $this->maId], ['id' => 'b1'])->status);
        $this->assertSame(404, $this->rufe('Bereiche', 'bulkEmployees', ['add' => [$this->maId]], ['id' => 'gibt-es-nicht'])->status);
        $this->assertSame(200, $this->rufe('Bereiche', 'bulkEmployees', ['add' => [$this->maId]], ['id' => 'b1'])->status);
    }

    public function testAbwesenheitMitUnbekanntemTypOderMitarbeiter(): void
    {
        $abwesenheit = ['start_date' => '2026-06-01', 'end_date' => '2026-06-02'];

        $this->assertSame(400, $this->rufe('Abwesenheiten', 'create', $abwesenheit + ['employee_id' => $this->maId, 'type_id' => 'gibt-es-nicht'])->status);
        $this->assertSame(404, $this->rufe('Abwesenheiten', 'create', $abwesenheit + ['employee_id' => 'gibt-es-nicht', 'type_id' => 'vacation'])->status);
        $this->assertSame(404, $this->rufe('Kontingent', 'create', ['employee_id' => 'gibt-es-nicht', 'year' => 2026, 'entitlement' => 30])->status);
    }

    public function testNachrichtenMitUngueltigerKategorieOderUnbekanntemBereich(): void
    {
        $nachricht = ['kind' => 'announcement', 'title' => 'Hinweis'];

        $this->assertSame(400, $this->rufe('Nachrichten', 'create', $nachricht + ['category' => 'quatsch'])->status);
        $this->assertSame(400, $this->rufe('Nachrichten', 'create', $nachricht + ['area_id' => 'gibt-es-nicht'])->status);
        $this->assertSame(200, $this->rufe('Nachrichten', 'create', $nachricht + ['area_id' => ''])->status);
        $this->db->exec("INSERT INTO messages (id, kind, title, active) VALUES (5, 'announcement', 'Alt', 1)");
        $this->assertSame(400, $this->rufe('Nachrichten', 'update', $nachricht + ['category' => 'quatsch'], ['id' => 5])->status);
    }

    public function testUnbekannteNachrichtAlsGelesen(): void
    {
        $this->alsMitarbeiterin();
        $this->assertSame(404, $this->rufe('Nachrichten', 'markRead', [], ['id' => 999])->status);
    }

    public function testTestmailBeiAusgeschaltetemVersand(): void
    {
        $antwort = $this->rufe('Email', 'sendTestEmail', ['email' => 'admin@example.test']);

        $this->assertSame(409, $antwort->status);
        $this->assertStringContainsString('ausgeschaltet', $antwort->fehler());
    }

    public function testWochenschichtOhneSollUnbekannterBereichOderKw53(): void
    {
        $schicht = ['year' => 2026, 'week' => 20, 'weekday' => 1, 'name' => 'Früh', 'start_time' => '06:00', 'end_time' => '14:00', 'area_id' => 'b1'];

        $this->assertSame(400, $this->rufe('Schichten', 'create', $schicht)->status);
        $this->assertSame(400, $this->rufe('Schichten', 'create', ['required_staff' => 1, 'area_id' => 'gibt-es-nicht'] + $schicht)->status);
        $this->assertSame(400, $this->rufe('Schichten', 'create', ['required_staff' => 1, 'year' => 2027, 'week' => 53] + $schicht)->status);
        $this->assertSame(200, $this->rufe('Schichten', 'create', ['required_staff' => 1] + $schicht)->status);
    }

    public function testImportMitUngueltigemDatumOderKw53(): void
    {
        $this->createSchicht('b1', ['year' => 2026, 'week' => 20]);

        $this->assertSame(400, $this->rufe('Import', 'importShifts', ['source_type' => 'day', 'source_date' => 'morgen', 'target_week' => 21, 'target_year' => 2026])->status);
        $this->assertSame(400, $this->rufe('Import', 'importShifts', ['source_type' => 'week', 'source_week' => 20, 'source_year' => 2026, 'target_week' => 53, 'target_year' => 2027])->status);
    }

    public function testVorlageAufKw53EinesJahresMit52Wochen(): void
    {
        $this->db->exec("INSERT INTO week_templates (id, name) VALUES (1, 'Standard')");
        $this->db->exec("INSERT INTO week_template_shifts (template_id, weekday, name, start_time, end_time, hours, required_staff, area_id) VALUES (1, 1, 'Früh', '06:00', '14:00', 8, 1, 'b1')");

        $antwort = $this->rufe('WochenTemplates', 'apply', ['target_week' => 53, 'target_year' => 2027], ['id' => 1]);

        $this->assertSame(400, $antwort->status);
        $this->assertSame('Die Kalenderwoche 53 gibt es 2027 nicht', $antwort->fehler());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM shifts")->fetchColumn());
    }

    public function testVerfuegbarkeitOhneTyp(): void
    {
        $this->assertSame(400, $this->rufe('Verfuegbarkeiten', 'create', ['employee_id' => $this->maId, 'weekdays' => [1]])->status);
        $this->assertSame(404, $this->rufe('Verfuegbarkeiten', 'update', ['kind' => 'weekday'], ['id' => 999])->status);
    }

    public function testBetriebsferienMitDoppeltemMitarbeiterUndUnbekannterId(): void
    {
        $bf = ['start_date' => '2026-12-28', 'end_date' => '2026-12-30', 'label' => 'Inventur', 'applies_to_all' => false];

        $antwort = $this->rufe('Betriebsferien', 'create', $bf + ['employee_ids' => [$this->maId, $this->maId]]);

        $this->assertSame(200, $antwort->status);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM company_holiday_employees")->fetchColumn());
        $this->assertSame(400, $this->rufe('Betriebsferien', 'create', $bf + ['employee_ids' => ['gibt-es-nicht']])->status);
        $this->assertSame(404, $this->rufe('Betriebsferien', 'update', $bf + ['employee_ids' => [$this->maId]], ['id' => 999])->status);
    }

    private function schichtvorlage(): int
    {
        $this->db->exec("INSERT INTO shift_templates (name, area_id, recurrence, weekdays, start_time, end_time, required_staff, valid_from, valid_until, active)
            VALUES ('Früh', 'b1', 'weekly', '1', '06:00', '14:00', 1, '2027-03-01', '2027-12-31', 1)");
        return (int)$this->db->lastInsertId();
    }

    public function testSchichtvorlageMonatstagPruefenUndEndeLeeren(): void
    {
        $id = $this->schichtvorlage();

        $this->assertSame(400, $this->rufe('Schichtvorlagen', 'update', ['day_of_month' => 40], ['id' => $id])->status);
        $this->assertSame(200, $this->rufe('Schichtvorlagen', 'update', ['valid_until' => ''], ['id' => $id])->status);
        $this->assertNull($this->db->query("SELECT valid_until FROM shift_templates WHERE id = $id")->fetchColumn());
    }

    public function testGenerierenVorDemGueltigkeitsbeginnMeldetDenGrund(): void
    {
        $id = $this->schichtvorlage();

        $antwort = $this->rufe('Schichtvorlagen', 'generate', ['template_ids' => [$id], 'from_week' => 2, 'from_year' => 2027, 'to_week' => 4, 'to_year' => 2027]);

        $this->assertSame(400, $antwort->status);
        $this->assertStringContainsString('01.03.2027', $antwort->fehler());
    }
}
