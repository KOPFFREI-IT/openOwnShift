<?php
/**
 * Planung und Vorlagen: Eingaben falschen Typs enden mit 400 invalid_input
 * statt mit einem PHP-Fehler, Wochen, die es nicht gibt, mit 400 (kein stilles
 * Klemmen auf die letzte Woche). Ausdrücklich gesetztes null bleibt ein Wert.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\ControllerAntwort;
use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class EingabetypenPlanungTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b1', 'Kasse')");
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
            'Schichten' => new class($this->db) extends \ShiftsController { use EingabeSetzen; },
            'Zuweisungen' => new class($this->db) extends \AssignmentsController { use EingabeSetzen; },
            'Freigaben' => new class($this->db) extends \WeekReleasesController { use EingabeSetzen; },
            'Import' => new class($this->db) extends \ImportController { use EingabeSetzen; },
            'Schichtvorlagen' => new class($this->db) extends \ShiftTemplatesController { use EingabeSetzen; },
            'Wochenvorlagen' => new class($this->db) extends \WeekTemplatesController { use EingabeSetzen; },
        };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    private function assertUngueltig(ControllerAntwort $antwort): void
    {
        $this->assertSame(400, $antwort->status, (string)$antwort->fehler());
        $this->assertSame('invalid_input', $antwort->code());
    }

    /** @return array<string, mixed> */
    private function schicht(array $aenderungen = []): array
    {
        return $aenderungen + [
            'year' => 2026, 'week' => 10, 'weekday' => 1, 'area_id' => 'b1', 'name' => 'Früh',
            'start_time' => '06:00', 'end_time' => '14:00', 'required_staff' => 2,
        ];
    }

    public function testSchichtMitFalschenTypen(): void
    {
        $this->assertUngueltig($this->rufe('Schichten', 'create', $this->schicht(['name' => ['Früh']])));
        $this->assertUngueltig($this->rufe('Schichten', 'create', $this->schicht(['weekday' => 'Montag'])));
        $this->assertUngueltig($this->rufe('Schichten', 'create', $this->schicht(['needs_lead' => 'vielleicht'])));
        $this->assertUngueltig($this->rufe('Schichten', 'create', $this->schicht(['color' => ['#ff0000']])));
        $this->assertUngueltig($this->rufe('Schichten', 'create', $this->schicht(['qualification_id' => [1]])));
        $this->assertUngueltig($this->rufe('Schichten', 'createVariant', ['parent_shift_id' => ['1']]));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM shifts")->fetchColumn());
    }

    public function testSchichtWocheDieEsNichtGibt(): void
    {
        $this->assertUngueltig($this->rufe('Schichten', 'create', $this->schicht(['week' => 54])));
        // 2027 hat 52 Wochen
        $this->assertUngueltig($this->rufe('Schichten', 'create', $this->schicht(['year' => 2027, 'week' => 53])));
        $this->assertUngueltig($this->rufe('Schichten', 'listByWeek', params: ['year' => '2026', 'week' => '54']));
        $this->assertSame(200, $this->rufe('Schichten', 'listByWeek', params: ['year' => '2026', 'week' => '53'])->status);
    }

    public function testSchichtAendernSetztFarbeUndGruppennamenMitNullZurueck(): void
    {
        $id = $this->rufe('Schichten', 'create', $this->schicht(['color' => '#ff0000', 'group_name' => 'Gruppe']))->nutzdaten()['id'];

        // Ohne Angabe bleiben Farbe und Gruppenname
        $this->assertSame(200, $this->rufe('Schichten', 'update', $this->schicht(), ['id' => $id])->status);
        $zeile = $this->db->query("SELECT color, group_name FROM shifts WHERE id = " . (int)$id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['color' => '#ff0000', 'group_name' => 'Gruppe'], $zeile);

        // null setzt zurück: Farbe des Bereichs, kein Gruppenname
        $this->assertSame(200, $this->rufe('Schichten', 'update', $this->schicht(['color' => null, 'group_name' => null]), ['id' => $id])->status);
        $zeile = $this->db->query("SELECT color, group_name FROM shifts WHERE id = " . (int)$id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['color' => null, 'group_name' => null], $zeile);
    }

    public function testZuweisungMitFalschenTypen(): void
    {
        $zuweisung = ['year' => 2026, 'week' => 10, 'employee_id' => 'ma-1', 'shift_id' => '1', 'date' => '2026-03-02'];
        $this->assertUngueltig($this->rufe('Zuweisungen', 'add', ['employee_id' => ['ma-1']] + $zuweisung));
        $this->assertUngueltig($this->rufe('Zuweisungen', 'add', ['replaces' => ['ma-2']] + $zuweisung));
        $this->assertUngueltig($this->rufe('Zuweisungen', 'add', ['week' => 'zehn'] + $zuweisung));
        $this->assertUngueltig($this->rufe('Zuweisungen', 'add', ['week' => 54] + $zuweisung));
        $this->assertUngueltig($this->rufe('Zuweisungen', 'list', params: ['year' => '2026', 'week' => '54']));
        // Ohne Woche keine Vorgabe der laufenden Woche
        $this->assertUngueltig($this->rufe('Zuweisungen', 'list', params: ['year' => '2026']));
    }

    public function testFreigabeMitFalschenTypen(): void
    {
        $this->assertUngueltig($this->rufe('Freigaben', 'create', ['year' => 2026, 'week' => 10, 'send_email' => 'vielleicht']));
        $this->assertUngueltig($this->rufe('Freigaben', 'create', ['year' => 2026, 'week' => 10, 'area_ids' => 'b1']));
        $this->assertUngueltig($this->rufe('Freigaben', 'reRelease', ['year' => 2026, 'week' => 10, 'notify_employees' => [['id' => ['ma-1']]]]));
        $this->assertUngueltig($this->rufe('Freigaben', 'list', get: ['year' => ['2026']]));
        $this->assertUngueltig($this->rufe('Freigaben', 'list', get: ['year' => 'abc']));
        $this->assertUngueltig($this->rufe('Freigaben', 'check', params: ['year' => '2026', 'week' => '54']));
        $this->assertUngueltig($this->rufe('Freigaben', 'create', ['year' => 2027, 'week' => 53, 'send_email' => false]));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM week_releases")->fetchColumn());
    }

    public function testImportMitFalschenTypen(): void
    {
        $import = ['source_type' => 'last_week', 'target_week' => 10, 'target_year' => 2026];
        $this->assertUngueltig($this->rufe('Import', 'importShifts', ['options' => ['structure_only']] + $import));
        $this->assertUngueltig($this->rufe('Import', 'importShifts', ['options' => ['delete_existing' => 'ja']] + $import));
        $this->assertUngueltig($this->rufe('Import', 'importShifts', ['source_type' => ['week']] + $import));
        $this->assertUngueltig($this->rufe('Import', 'importShifts', ['target_week' => 54] + $import));
        $this->assertUngueltig($this->rufe('Import', 'importShifts', ['source_type' => 'week', 'source_week' => 54, 'source_year' => 2026] + $import));
        $this->assertUngueltig($this->rufe('Import', 'importShifts', ['source_type' => 'day', 'source_date' => ['2026-03-02']] + $import));
    }

    public function testSchichtvorlageMitFalschenTypen(): void
    {
        $zeitraum = ['from_week' => 10, 'from_year' => 2026, 'to_week' => 12, 'to_year' => 2026];
        $this->assertUngueltig($this->rufe('Schichtvorlagen', 'generate', ['from_week' => 'zehn'] + $zeitraum));
        $this->assertUngueltig($this->rufe('Schichtvorlagen', 'generate', ['template_ids' => '1'] + $zeitraum));
        $this->assertUngueltig($this->rufe('Schichtvorlagen', 'generate', ['from_week' => 54] + $zeitraum));
        $this->assertUngueltig($this->rufe('Schichtvorlagen', 'generateManual', ['name' => ['Früh'], 'area_id' => 'b1'] + $zeitraum));
        $this->assertUngueltig($this->rufe('Schichtvorlagen', 'create', [
            'name' => 'Früh', 'area_id' => 'b1', 'recurrence' => 'weekly', 'weekdays' => '1', 'start_time' => '06:00',
            'end_time' => '14:00', 'valid_from' => '2026-03-02', 'generate' => 'ja',
        ]));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM shift_templates")->fetchColumn());
    }

    public function testWochenvorlageMitFalschenTypen(): void
    {
        $this->assertUngueltig($this->rufe('Wochenvorlagen', 'create', ['name' => ['Woche'], 'source_week' => 10, 'source_year' => 2026]));
        $this->assertUngueltig($this->rufe('Wochenvorlagen', 'create', ['name' => 'Woche', 'description' => ['x'], 'source_week' => 10, 'source_year' => 2026]));
        $this->assertUngueltig($this->rufe('Wochenvorlagen', 'create', ['name' => 'Woche', 'source_week' => 54, 'source_year' => 2026]));
        $this->assertUngueltig($this->rufe('Wochenvorlagen', 'apply', ['target_week' => 54, 'target_year' => 2026], ['id' => '1']));
        $this->assertUngueltig($this->rufe('Wochenvorlagen', 'apply', ['target_week' => 10, 'target_year' => 2026, 'overwrite' => 'ja'], ['id' => '1']));

        $this->db->exec("INSERT INTO week_templates (id, name, source_week, source_year) VALUES (1, 'Woche', 10, 2026)");
        $this->assertUngueltig($this->rufe('Wochenvorlagen', 'update', ['is_favorite' => 'ja'], ['id' => '1']));
        $this->assertUngueltig($this->rufe('Wochenvorlagen', 'update', ['name' => ['Neu']], ['id' => '1']));
    }
}
