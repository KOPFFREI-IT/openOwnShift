<?php
/**
 * Qualifikationen: pflegen, Mitarbeitern zuordnen (mit Ablaufdatum), an
 * Schichten verlangen. Eine zwingende Qualifikation verhindert die Zuweisung
 * (Team und Leitung) und die Übernahme beim Import; eine nicht zwingende nicht.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class QualifikationenTest extends TestCase
{
    private string $bereich;
    private string $schicht;
    private int $stapler;
    private int $kasse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $this->stapler = $this->anlegen(['name' => 'Staplerschein', 'required' => true])->nutzdaten()['id'];
        $this->kasse = $this->anlegen(['name' => 'Kasse'])->nutzdaten()['id'];
        $this->bereich = $this->createBereich('Lager')['id'];
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, active) VALUES
            ('ma-a', 'Anna', 40, 1), ('ma-b', 'Bert', 40, 1)");
        $this->db->exec("INSERT INTO employee_areas (employee_id, area_id) VALUES ('ma-a', '{$this->bereich}'), ('ma-b', '{$this->bereich}')");
        $this->schicht = $this->schichtAnlegen($this->stapler);
    }

    private function controller(string $klasse): object
    {
        return match ($klasse) {
            'q' => new class($this->db) extends \QualificationsController { use EingabeSetzen; },
            'ma' => new class($this->db) extends \EmployeesController { use EingabeSetzen; },
            'schicht' => new class($this->db) extends \ShiftsController { use EingabeSetzen; },
            'dp' => new class($this->db) extends \AssignmentsController { use EingabeSetzen; },
            'import' => new class($this->db) extends \ImportController { use EingabeSetzen; },
            'template' => new class($this->db) extends \WeekTemplatesController { use EingabeSetzen; },
            'vorlage' => new class($this->db) extends \ShiftTemplatesController { use EingabeSetzen; },
        };
    }

    private function anlegen(array $input): ControllerAntwort
    {
        $c = $this->controller('q');
        $c->setInput($input);
        return $this->antwort(fn() => $c->create());
    }

    private function schichtAnlegen(?int $qualifikation): string
    {
        $c = $this->controller('schicht');
        $c->setInput(['year' => 2026, 'week' => 20, 'weekday' => 1, 'area_id' => $this->bereich, 'name' => 'Lager früh',
            'start_time' => '06:00', 'end_time' => '14:00', 'required_staff' => 2, 'qualification_id' => $qualifikation]);
        $antwort = $this->antwort(fn() => $c->create());
        $this->assertSame(200, $antwort->status, json_encode($antwort->daten, JSON_UNESCAPED_UNICODE));
        return (string)$antwort->nutzdaten()['id'];
    }

    private function qualifizieren(string $maId, array $eintraege): ControllerAntwort
    {
        $ma = $this->db->query("SELECT * FROM employees WHERE id = '$maId'")->fetch(\PDO::FETCH_ASSOC);
        $c = $this->controller('ma');
        $c->setInput(['name' => $ma['name'], 'weekly_hours' => 40, 'area_ids' => [$this->bereich], 'qualifications' => $eintraege]);
        return $this->antwort(fn() => $c->update(['id' => $maId]));
    }

    private function zuweisen(string $maId, string $schicht, string $datum = '2026-05-11'): ControllerAntwort
    {
        $c = $this->controller('dp');
        $c->setInput(['year' => 2026, 'week' => 20, 'employee_id' => $maId, 'shift_id' => $schicht, 'date' => $datum]);
        return $this->antwort(fn() => $c->add());
    }

    public function testNameUndBeschreibungAlsListeSind400(): void
    {
        $this->assertSame(400, $this->anlegen(['name' => ['Stapler']])->status);
        $this->assertSame(400, $this->anlegen(['name' => 'Stapler', 'description' => ['x']])->status);
    }

    public function testNamenSindEindeutigUndLoeschenEntferntZuordnungen(): void
    {
        $antwort = $this->anlegen(['name' => 'staplerschein']);
        $this->assertSame(409, $antwort->status);
        $this->assertSame('name_taken', $antwort->code());
        $this->qualifizieren('ma-a', [['id' => $this->kasse]]);

        $c = $this->controller('q');
        $this->antwort(fn() => $c->delete(['id' => $this->kasse]));

        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM employee_qualifications")->fetchColumn());
    }

    public function testMitarbeiterlisteLiefertQualifikationen(): void
    {
        $this->assertSame(200, $this->qualifizieren('ma-a', [['id' => $this->stapler, 'valid_until' => '2026-12-31']])->status);
        $liste = $this->antwort(fn() => $this->controller('ma')->list())->nutzdaten();
        $anna = array_values(array_filter($liste, fn($m) => $m['id'] === 'ma-a'))[0];

        $this->assertSame([['id' => $this->stapler, 'valid_until' => '2026-12-31']], $anna['qualifications']);
        $this->assertSame(400, $this->qualifizieren('ma-a', [['id' => 999]])->status);
    }

    public function testZwingendeQualifikationVerhindertZuweisung(): void
    {
        $antwort = $this->zuweisen('ma-b', $this->schicht);
        $this->assertSame(409, $antwort->status, json_encode($antwort->daten));
        $this->assertStringContainsString('Staplerschein', $antwort->fehler());

        $this->qualifizieren('ma-a', [['id' => $this->stapler]]);
        $this->assertSame(200, $this->zuweisen('ma-a', $this->schicht)->status);
    }

    public function testAbgelaufeneQualifikationZaehltNicht(): void
    {
        $this->qualifizieren('ma-a', [['id' => $this->stapler, 'valid_until' => '2026-05-10']]);
        $this->assertSame(409, $this->zuweisen('ma-a', $this->schicht)->status);
    }

    public function testDeaktivierteQualifikationWirdNichtMehrVerlangt(): void
    {
        $this->db->prepare("UPDATE qualifications SET active = 0 WHERE id = ?")->execute([$this->stapler]);
        $antwort = $this->zuweisen('ma-b', $this->schicht);
        $this->assertSame(200, $antwort->status, json_encode($antwort->daten));
        // Die Schicht behält die Qualifikation für eine spätere Aktivierung
        $this->assertSame($this->stapler, (int)$this->db->query("SELECT qualification_id FROM shifts WHERE id = {$this->schicht}")->fetchColumn());
    }

    public function testNichtZwingendeQualifikationWarntNur(): void
    {
        $kassenschicht = $this->schichtAnlegen($this->kasse);
        $antwort = $this->zuweisen('ma-b', $kassenschicht);
        $this->assertSame(200, $antwort->status, json_encode($antwort->daten));
    }

    public function testLeitungBrauchtDieQualifikationEbenso(): void
    {
        $c = $this->controller('dp');
        $c->setInput(['year' => 2026, 'week' => 20, 'shift_id' => $this->schicht, 'date' => '2026-05-11', 'employee_id' => 'ma-b']);
        $this->assertSame(409, $this->antwort(fn() => $c->addLead())->status);
    }

    public function testImportUebernimmtQualifikationUndUeberspringtUnqualifizierte(): void
    {
        $this->qualifizieren('ma-a', [['id' => $this->stapler, 'valid_until' => '2026-05-15']]);
        $this->assertSame(200, $this->zuweisen('ma-a', $this->schicht)->status);

        $c = $this->controller('import');
        $c->setInput(['source_type' => 'week', 'source_week' => 20, 'source_year' => 2026, 'target_week' => 21, 'target_year' => 2026,
            'options' => ['with_employees' => true]]);
        $antwort = $this->antwort(fn() => $c->importShifts());

        $ziel = $this->db->query("SELECT qualification_id FROM shifts WHERE week = 21")->fetchColumn();
        $this->assertSame($this->stapler, (int)$ziel);
        $this->assertSame(1, $antwort->nutzdaten()['assignments_skipped'], 'In KW 21 ist der Schein abgelaufen');
    }

    public function testWochenvorlageUebernimmtQualifikation(): void
    {
        $c = $this->controller('template');
        $c->setInput(['name' => 'Lagerwoche', 'source_week' => 20, 'source_year' => 2026]);
        $id = $this->antwort(fn() => $c->create())->nutzdaten()['id'];

        $c = $this->controller('template');
        $c->setInput(['target_week' => 22, 'target_year' => 2026]);
        $this->assertSame(200, $this->antwort(fn() => $c->apply(['id' => $id]))->status);

        $this->assertSame($this->stapler, (int)$this->db->query("SELECT qualification_id FROM shifts WHERE week = 22")->fetchColumn());
    }

    public function testSchichtvorlageErzeugtSchichtenMitQualifikation(): void
    {
        $c = $this->controller('vorlage');
        $c->setInput(['name' => 'Inventur', 'area_id' => $this->bereich, 'start_time' => '08:00', 'end_time' => '12:00',
            'recurrence' => 'weekly', 'weekdays' => '2', 'valid_from' => '2026-05-11',
            'qualification_id' => $this->stapler, 'generate' => true,
            'generate_from_year' => 2026, 'generate_from_week' => 20, 'generate_to_year' => 2026, 'generate_to_week' => 20]);
        $antwort = $this->antwort(fn() => $c->create());
        $this->assertSame(1, $antwort->nutzdaten()['generated_count']);

        $this->assertSame($this->stapler, (int)$this->db->query("SELECT qualification_id FROM shifts WHERE name = 'Inventur'")->fetchColumn());
        $this->assertSame($this->stapler, (int)$this->db->query("SELECT qualification_id FROM shift_templates WHERE name = 'Inventur'")->fetchColumn());
    }

    public function testUnbekannteQualifikationAnSchichtWirdAbgelehnt(): void
    {
        $c = $this->controller('schicht');
        $c->setInput(['year' => 2026, 'week' => 20, 'weekday' => 1, 'area_id' => $this->bereich, 'name' => 'X',
            'start_time' => '06:00', 'end_time' => '14:00', 'required_staff' => 1, 'qualification_id' => 999]);
        $this->assertSame(400, $this->antwort(fn() => $c->create())->status);
    }
}
