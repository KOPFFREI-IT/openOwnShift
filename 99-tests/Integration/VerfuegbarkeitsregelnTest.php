<?php
/**
 * /verfuegbarkeiten: Eingaben werden geprüft, Änderungen protokolliert, die
 * Warnung nennt nur Schichten, gegen die die Regel tatsächlich verstößt.
 */

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class VerfuegbarkeitsregelnTest extends TestCase
{
    private string $ma;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->alsBenutzer($this->createAdmin());
        $this->ma = $this->createMitarbeiter('Rita Regel')['id'];
    }

    private function rufe(string $aktion, array $input = [], array $params = []): ControllerAntwort
    {
        $controller = new class($this->db) extends \AvailabilityRulesController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    private function regel(array $werte = []): array
    {
        return $werte + ['employee_id' => $this->ma, 'kind' => 'time_window', 'weekdays' => ['1'],
            'start_time' => '18:00', 'end_time' => '22:00', 'only_available' => 0, 'strictness' => 'hard'];
    }

    public static function ungueltig(): iterable
    {
        yield 'ohne Zeiten' => [['start_time' => null, 'end_time' => null]];
        yield 'leere Zeit' => [['start_time' => '']];
        yield 'Zeit ohne Format' => [['end_time' => '25:00']];
        yield 'ohne Wochentage' => [['weekdays' => []]];
        yield 'Wochentag 8' => [['weekdays' => ['8']]];
        yield 'Wochentage als Unsinn' => [['weekdays' => 'Mo']];
        yield 'Regeltyp unbekannt' => [['strictness' => 'mittel']];
        yield 'Gültigkeit kein Datum' => [['valid_from' => '1.1.2026']];
        yield 'Gültigkeit vertauscht' => [['valid_from' => '2026-05-01', 'valid_until' => '2026-04-01']];
        yield 'active als Text' => [['active' => 'ja']];
        yield 'verfügbar als 2' => [['only_available' => 2]];
        yield 'Beschreibung als Liste' => [['description' => ['x']]];
        yield 'Typ unbekannt' => [['kind' => 'monat']];
    }

    #[DataProvider('ungueltig')]
    public function testUngueltigeRegelIst400(array $werte): void
    {
        $this->assertSame(400, $this->rufe('create', $this->regel($werte))->status);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM availability_rules")->fetchColumn());
    }

    public function testGespeichertWirdBereinigt(): void
    {
        $antwort = $this->rufe('create', $this->regel(['kind' => 'weekday', 'weekdays' => '3, 1,1', 'description' => '  ']));

        $this->assertSame(200, $antwort->status, json_encode($antwort->daten));
        $regel = $this->db->query("SELECT * FROM availability_rules")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('1,3', $regel['weekdays']);
        $this->assertNull($regel['start_time'], 'Ganztägige Regeln haben keine Uhrzeiten');
        $this->assertNull($regel['description']);
    }

    public function testUnbekannteRegelIst404(): void
    {
        $this->assertSame(404, $this->rufe('toggle', [], ['id' => 999])->status);
        $this->assertSame(404, $this->rufe('delete', [], ['id' => 999])->status);
        $this->assertSame(404, $this->rufe('update', $this->regel(), ['id' => 999])->status);
    }

    public function testAenderungenWerdenProtokolliert(): void
    {
        $id = $this->rufe('create', $this->regel())->nutzdaten()['id'];
        $this->rufe('update', $this->regel(['end_time' => '23:00']), ['id' => $id]);
        $this->rufe('toggle', [], ['id' => $id]);
        $this->rufe('delete', [], ['id' => $id]);

        $eintraege = $this->db->query("SELECT action, entity_id, new_data FROM audit_log WHERE entity_type = 'availability_rule' ORDER BY id")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame(['availability_rule_create', 'availability_rule_update', 'availability_rule_update', 'availability_rule_delete'],
            array_column($eintraege, 'action'));
        $this->assertSame((string)$id, $eintraege[0]['entity_id']);
        foreach ($eintraege as $eintrag) {
            $this->assertSame($this->ma, json_decode($eintrag['new_data'], true)['employee_id']);
        }
        $this->assertSame('23:00', json_decode($eintraege[1]['new_data'], true)['after']['end_time']);
        $this->assertSame(0, json_decode($eintraege[2]['new_data'], true)['after']['active']);
    }

    public function testWarnungNenntNurSchichtenImZeitfenster(): void
    {
        $bereich = $this->createBereich('B')['id'];
        $jahr = (int)date('o', strtotime('monday next week'));
        $kw = (int)date('W', strtotime('monday next week'));
        $montag = date('Y-m-d', strtotime('monday next week'));
        $frueh = (string)$this->createSchicht($bereich, ['year' => $jahr, 'week' => $kw, 'name' => 'Früh', 'start_time' => '06:00', 'end_time' => '14:00'])['id'];
        $spaet = (string)$this->createSchicht($bereich, ['year' => $jahr, 'week' => $kw, 'name' => 'Spät', 'start_time' => '16:00', 'end_time' => '20:00'])['id'];
        $this->createZuweisung($jahr, $kw, $this->ma, $frueh, $montag);
        $this->db->prepare("INSERT INTO assignments (as_lead, year, week, shift_id, date, employee_id) VALUES (1, ?, ?, ?, ?, ?)")
            ->execute([$jahr, $kw, $spaet, $montag, $this->ma]);

        $warnung = $this->rufe('create', $this->regel())->nutzdaten()['warning'];

        $this->assertSame(1, $warnung['shift_count']);
        $this->assertSame('Spät', array_values($warnung['details'])[0][0]['shift_name']);
    }
}
