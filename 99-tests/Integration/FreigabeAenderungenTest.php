<?php
/**
 * Änderungen an Schichten einer freigegebenen Woche werden je betroffener
 * Person gemerkt (Zeitänderung, Löschen, Leitungswechsel), damit die erneute
 * Freigabe die Betroffenen benachrichtigt; neue Schichten setzen den Bereich
 * in den Bearbeitungsmodus.
 */

declare(strict_types=1);

namespace Tests\Integration;

use WeekReleaseService;
use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class FreigabeAenderungenTest extends TestCase
{
    private const JAHR = 2026;
    private const KW = 20;
    private const MONTAG = '2026-05-11';

    private string $kasse;
    private string $schicht;
    private array $paula;
    private array $lea;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alsBenutzer($this->createAdmin());
        $this->kasse = $this->createBereich('Kasse')['id'];
        $this->paula = $this->createMitarbeiter('Paula');
        $this->lea = $this->createMitarbeiter('Lea');
        $this->schicht = (string)$this->createSchicht($this->kasse, [
            'year' => self::JAHR, 'week' => self::KW, 'name' => 'Früh', 'start_time' => '06:00', 'end_time' => '14:00',
        ])['id'];
        $this->createZuweisung(self::JAHR, self::KW, $this->paula['id'], $this->schicht, self::MONTAG);
        (new WeekReleaseService($this->db))->release(self::JAHR, self::KW, [$this->kasse], 'admin');
    }

    private function rufe(string $controller, string $aktion, array $input = [], array $params = []): ControllerAntwort
    {
        $c = match ($controller) {
            'ShiftsController' => new class($this->db) extends \ShiftsController { use EingabeSetzen; },
            'AssignmentsController' => new class($this->db) extends \AssignmentsController { use EingabeSetzen; },
        };
        $c->setInput($input);
        return $this->antwort(fn() => $c->$aktion($params));
    }

    /** @return list<array{typ: string, person: ?string, schicht: ?string}> */
    private function offen(): array
    {
        return array_map(fn($a) => ['typ' => $a['change_type'], 'person' => $a['employee_id'], 'schicht' => $a['shift_name']],
            (new WeekReleaseService($this->db))->pendingChanges(self::JAHR, self::KW, [$this->kasse]));
    }

    public function testZeitaenderungMeldetDieEingeplanten(): void
    {
        $antwort = $this->rufe('ShiftsController', 'update', [
            'weekday' => 1, 'area_id' => $this->kasse, 'name' => 'Früh',
            'start_time' => '07:00', 'end_time' => '15:00', 'required_staff' => 1,
        ], ['id' => $this->schicht]);

        $this->assertSame(200, $antwort->status);
        $this->assertSame([['typ' => 'assignment_change', 'person' => $this->paula['id'], 'schicht' => 'Früh']], $this->offen());
        $this->assertSame([$this->kasse => 'draft'], (new WeekReleaseService($this->db))->status(self::JAHR, self::KW));
    }

    public function testGeloeschteSchichtMeldetEntfernteZuweisungMitName(): void
    {
        $this->assertSame(200, $this->rufe('ShiftsController', 'delete', [], ['id' => $this->schicht])->status);
        $this->assertSame([['typ' => 'assignment_remove', 'person' => $this->paula['id'], 'schicht' => 'Früh']], $this->offen());
    }

    public function testLeitungswechselMeldetAltenUndNeuenLead(): void
    {
        $lead = ['year' => self::JAHR, 'week' => self::KW, 'shift_id' => $this->schicht, 'date' => self::MONTAG];
        // Paula leitet statt im Team zu arbeiten (beides zugleich geht nicht)
        $this->db->exec("DELETE FROM assignments");
        $this->assertSame(200, $this->rufe('AssignmentsController', 'addLead', $lead + ['employee_id' => $this->paula['id']])->status);
        $this->db->exec("DELETE FROM schedule_changes");

        $this->assertSame(200, $this->rufe('AssignmentsController', 'addLead', $lead + ['employee_id' => $this->lea['id']])->status);
        $typen = array_map(fn($a) => $a['typ'] . ':' . $a['person'], $this->offen());
        sort($typen);
        $this->assertSame(['lead_add:' . $this->lea['id'], 'lead_remove:' . $this->paula['id']], $typen);
    }

    public function testAbwesenderLeadWirdAbgelehntUndAlterBleibt(): void
    {
        $lead = ['year' => self::JAHR, 'week' => self::KW, 'shift_id' => $this->schicht, 'date' => self::MONTAG];
        // Paula leitet statt im Team zu arbeiten (beides zugleich geht nicht)
        $this->db->exec("DELETE FROM assignments");
        $this->assertSame(200, $this->rufe('AssignmentsController', 'addLead', $lead + ['employee_id' => $this->paula['id']])->status);
        $typ = $this->db->query("SELECT id FROM absence_types ORDER BY id LIMIT 1")->fetchColumn();
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status) VALUES (?, ?, ?, ?, 'approved')")
            ->execute([$this->lea['id'], $typ, self::MONTAG, self::MONTAG]);

        $this->assertSame(409, $this->rufe('AssignmentsController', 'addLead', $lead + ['employee_id' => $this->lea['id']])->status);
        $this->assertSame($this->paula['id'], $this->db->query("SELECT employee_id FROM assignments WHERE as_lead = 1")->fetchColumn());
    }

    public function testNeueSchichtSetztBereichInBearbeitung(): void
    {
        $this->assertSame(200, $this->rufe('ShiftsController', 'create', [
            'year' => self::JAHR, 'week' => self::KW, 'weekday' => 2, 'area_id' => $this->kasse,
            'name' => 'Spät', 'start_time' => '14:00', 'end_time' => '22:00', 'required_staff' => 1,
        ])->status);
        $this->assertSame([['typ' => 'shift_add', 'person' => null, 'schicht' => 'Spät']], $this->offen());
    }

    public function testBesetzteSchichtWechseltDenTagNicht(): void
    {
        $antwort = $this->rufe('ShiftsController', 'update', [
            'weekday' => 2, 'area_id' => $this->kasse, 'name' => 'Früh',
            'start_time' => '06:00', 'end_time' => '14:00', 'required_staff' => 1,
        ], ['id' => $this->schicht]);

        $this->assertSame(409, $antwort->status);
        $this->assertSame(1, $this->db->query("SELECT weekday FROM shifts WHERE id = {$this->schicht}")->fetchColumn());
    }

    public function testBereichswechselMeldetBeideBereiche(): void
    {
        $lager = $this->createBereich('Lager')['id'];
        (new WeekReleaseService($this->db))->release(self::JAHR, self::KW, [$lager], 'admin');

        $this->assertSame(200, $this->rufe('ShiftsController', 'update', [
            'weekday' => 1, 'area_id' => $lager, 'name' => 'Früh',
            'start_time' => '06:00', 'end_time' => '14:00', 'required_staff' => 1,
        ], ['id' => $this->schicht])->status);

        $this->assertSame([['typ' => 'assignment_change', 'person' => $this->paula['id'], 'schicht' => 'Früh']], $this->offen());
        $this->assertSame([$this->kasse => 'draft', $lager => 'draft'], (new WeekReleaseService($this->db))->status(self::JAHR, self::KW));
    }
}
