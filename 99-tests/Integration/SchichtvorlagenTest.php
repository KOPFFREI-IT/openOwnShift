<?php
/**
 * Schichtvorlagen: Anlegen mit sofortiger Generierung, Wiederholungsregeln,
 * Gültigkeit, Feiertage, Überschreibungen aus dem Dialog und Pausen.
 */

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;
use PDO;

class SchichtvorlagenTest extends TestCase
{
    private string $areaId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('planer-1', 'planner', 'x', 'planner')");
        $this->alsBenutzer(['id' => 'planer-1', 'username' => 'planner', 'role' => 'planner']);
        $this->areaId = $this->createBereich('Station')['id'];
    }

    private function rufe(string $aktion, array $input = [], array $params = []): ControllerAntwort
    {
        $controller = new class($this->db) extends \ShiftTemplatesController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    /** Gespeicherte Vorlage mit Pausen, wie der Controller sie lädt */
    private function gespeichert($id): array
    {
        $controller = new \ShiftTemplatesController($this->db);
        return (fn() => $this->loadTemplate($id))->call($controller);
    }

    private function vorlage(array $abweichend = []): array
    {
        return $abweichend + [
            'name' => 'Früh',
            'area_id' => $this->areaId,
            'recurrence' => 'weekly',
            'weekdays' => '1,3',
            'start_time' => '06:00',
            'end_time' => '14:00',
            'valid_from' => '2026-01-01',
        ];
    }

    /** @return list<array{week: int, weekday: string}> */
    private function schichten(): array
    {
        return $this->db->query("SELECT week, weekday, start_time, hours FROM shifts ORDER BY week, id")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testUngueltigeZeitenUndPausenWerdenAbgelehnt(): void
    {
        $this->assertSame(400, $this->rufe('create', $this->vorlage(['start_time' => '<b>6</b>']))->status);
        $this->assertSame(400, $this->rufe('create', $this->vorlage(['breaks' => [['start_time' => '10:00', 'end_time' => 'x']]]))->status);
        $this->assertSame(400, $this->rufe('create', $this->vorlage(['weekdays' => '1,9']))->status);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM shift_templates")->fetchColumn());
    }

    public function testAnlegenMitGenerierungErzeugtSchichtenMitPausen(): void
    {
        $antwort = $this->rufe('create', $this->vorlage([
            'generate' => true,
            'generate_from_week' => 10, 'generate_from_year' => 2026,
            'generate_to_week' => 11, 'generate_to_year' => 2026,
            'breaks' => [['start_time' => '10:00', 'end_time' => '10:30'], ['start_time' => '', 'end_time' => '']],
        ]));

        $this->assertSame(201, $antwort->status, json_encode($antwort->daten));
        $this->assertSame(4, $antwort->nutzdaten()['generated_count']);
        $schichten = $this->schichten();
        $this->assertSame([1, 3, 1, 3], array_column($schichten, 'weekday'));
        $this->assertEquals(8.0, $schichten[0]['hours']);
        $this->assertSame(4, (int)$this->db->query("SELECT COUNT(*) FROM shift_breaks WHERE start_time = '10:00'")->fetchColumn());
        $this->assertSame(4, (int)$this->db->query("SELECT COUNT(*) FROM shift_breaks")->fetchColumn(), 'Leere Pause wird übergangen');

        $vorlage = $this->gespeichert($antwort->nutzdaten()['id']);
        $this->assertCount(1, $vorlage['breaks']);
    }

    public function testAlleZweiWochenUndGueltigkeitTagesgenau(): void
    {
        // Gültig ab Mittwoch KW 10 (2026-03-04) bis Montag KW 14 (2026-03-30)
        $this->rufe('create', $this->vorlage([
            'recurrence' => 'every_x_weeks', 'recurrence_interval' => 2,
            'valid_from' => '2026-03-04', 'valid_until' => '2026-03-30',
            'generate' => true,
            'generate_from_week' => 10, 'generate_from_year' => 2026,
            'generate_to_week' => 14, 'generate_to_year' => 2026,
        ]));

        $this->assertSame(
            [[10, 3], [12, 1], [12, 3], [14, 1]],
            array_map(fn($s) => [(int)$s['week'], $s['weekday']], $this->schichten())
        );
    }

    public function testFeiertageWerdenAusgelassenAuchWiederkehrende(): void
    {
        $this->db->exec("INSERT INTO public_holidays (date, name, active, recurring) VALUES ('2020-05-01', 'Tag der Arbeit', 1, 1)");
        // 2026-05-01 ist ein Freitag (KW 18)
        $this->rufe('create', $this->vorlage([
            'weekdays' => '4,5', 'skip_holidays' => true,
            'generate' => true,
            'generate_from_week' => 18, 'generate_from_year' => 2026,
            'generate_to_week' => 18, 'generate_to_year' => 2026,
        ]));

        $this->assertSame([4], array_column($this->schichten(), 'weekday'));
    }

    public function testHalberFeiertagLaesstNurSchichtenAbMittagAus(): void
    {
        // Heiligabend 2026 is a Thursday (week 52), a recurring half holiday
        $this->db->exec("INSERT INTO public_holidays (date, name, active, recurring, half_day) VALUES ('2025-12-24', 'Heiligabend', 1, 1, 1)");
        foreach ([['Früh', '06:00', '12:00'], ['Spät', '12:00', '20:00']] as [$name, $von, $bis]) {
            $this->rufe('create', $this->vorlage([
                'name' => $name, 'start_time' => $von, 'end_time' => $bis,
                'weekdays' => '4', 'skip_holidays' => true,
                'generate' => true,
                'generate_from_week' => 52, 'generate_from_year' => 2026,
                'generate_to_week' => 52, 'generate_to_year' => 2026,
            ]));
        }

        $this->assertSame(['06:00'], array_column($this->schichten(), 'start_time'));
    }

    public function testHalberFeiertagBeginntZurEingestelltenUhrzeit(): void
    {
        $this->db->exec("INSERT INTO public_holidays (date, name, active, recurring, half_day) VALUES ('2025-12-24', 'Heiligabend', 1, 1, 1)");
        \Settings::save($this->db, 'shifts', ['half_holiday_free_from' => '14:00']);
        foreach ([['Mittag', '12:00', '18:00'], ['Spät', '14:00', '20:00']] as [$name, $von, $bis]) {
            $this->rufe('create', $this->vorlage([
                'name' => $name, 'start_time' => $von, 'end_time' => $bis,
                'weekdays' => '4', 'skip_holidays' => true,
                'generate' => true,
                'generate_from_week' => 52, 'generate_from_year' => 2026,
                'generate_to_week' => 52, 'generate_to_year' => 2026,
            ]));
        }

        $this->assertSame(['12:00'], array_column($this->schichten(), 'start_time'));
    }

    public function testGenerierenUebernimmtWerteAusDemDialog(): void
    {
        $id = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];

        $antwort = $this->rufe('generate', [
            'template_ids' => [$id],
            'from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026,
            'override_start_time' => '07:00',
            'override_end_time' => '15:00',
            'override_weekdays' => '5',
        ]);

        $this->assertSame(1, $antwort->nutzdaten()['generated_count']);
        $this->assertSame([['week' => 20, 'weekday' => 5, 'start_time' => '07:00', 'hours' => 8.0]], $this->schichten());
        $this->assertSame('06:00', $this->gespeichert($id)['start_time'], 'Vorlage selbst bleibt unverändert');
    }

    public function testGenerierenAusBestehenderVorlageUebernimmtPausenUndNamen(): void
    {
        $id = $this->rufe('create', $this->vorlage(['breaks' => [['start_time' => '10:00', 'end_time' => '10:30']]]))->nutzdaten()['id'];

        $this->rufe('generate', [
            'template_ids' => [$id], 'override_name' => 'Früh neu',
            'from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026,
        ]);

        $this->assertSame(['Früh neu', 'Früh neu'], $this->db->query("SELECT name FROM shifts")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM shift_breaks WHERE start_time = '10:00'")->fetchColumn());
    }

    public function testGenerierenNachAblaufVerlaengertDieGueltigkeit(): void
    {
        $id = $this->rufe('create', $this->vorlage(['valid_until' => '2026-03-31']))->nutzdaten()['id'];

        $antwort = $this->rufe('generate', [
            'template_ids' => [$id], 'from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026,
        ]);

        $this->assertSame(2, $antwort->nutzdaten()['generated_count']);
        $this->assertSame('2026-05-17', $antwort->nutzdaten()['valid_until_extended_to']);
        $this->assertSame('2026-05-17', $this->gespeichert($id)['valid_until']);
    }

    public function testRhythmusZaehltAbGueltigkeitsbeginn(): void
    {
        // Alle zwei Wochen ab KW 10: KW 12 gehört dazu, KW 11 und 13 nicht, egal ab wann generiert wird
        $id = $this->rufe('create', $this->vorlage([
            'recurrence' => 'every_x_weeks', 'recurrence_interval' => 2, 'weekdays' => '1', 'valid_from' => '2026-03-02',
        ]))->nutzdaten()['id'];

        $this->rufe('generate', ['template_ids' => [$id], 'from_week' => 11, 'from_year' => 2026, 'to_week' => 13, 'to_year' => 2026]);

        $this->assertSame([12], array_map('intval', array_column($this->schichten(), 'week')));
    }

    public function testVorhandeneSchichtenWerdenUebersprungenUndGezaehlt(): void
    {
        $id = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];
        $zeitraum = ['template_ids' => [$id], 'from_week' => 20, 'from_year' => 2026, 'to_week' => 21, 'to_year' => 2026];
        $this->rufe('generate', $zeitraum);

        $antwort = $this->rufe('generate', $zeitraum + ['skip_existing' => true]);

        $this->assertSame(0, $antwort->nutzdaten()['generated_count']);
        $this->assertSame(4, $antwort->nutzdaten()['skipped_count']);
        $this->assertCount(4, $this->schichten());
    }

    public function testZweiVorlagenMitGleichenZeitenErzeugenBeideIhreSchichten(): void
    {
        $empfang = $this->rufe('create', $this->vorlage(['name' => 'Empfang']))->nutzdaten()['id'];
        $labor = $this->rufe('create', $this->vorlage(['name' => 'Labor']))->nutzdaten()['id'];

        $antwort = $this->rufe('generate', ['template_ids' => [$empfang, $labor], 'from_week' => 20, 'from_year' => 2026,
            'to_week' => 20, 'to_year' => 2026, 'skip_existing' => true]);

        $this->assertSame(4, $antwort->nutzdaten()['generated_count']);
        $this->assertSame(0, $antwort->nutzdaten()['skipped_count']);
        $this->assertSame(['Empfang', 'Empfang', 'Labor', 'Labor'],
            $this->db->query("SELECT name FROM shifts ORDER BY name")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testUmbenannteVorlageErzeugtKeineDoppeltenSchichten(): void
    {
        $id = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];
        $zeitraum = ['template_ids' => [$id], 'from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026];
        $this->rufe('generate', $zeitraum);
        $this->db->exec("UPDATE shift_templates SET name = 'Frühdienst' WHERE id = " . (int)$id);

        $antwort = $this->rufe('generate', $zeitraum + ['skip_existing' => true]);

        $this->assertSame(0, $antwort->nutzdaten()['generated_count']);
        $this->assertCount(2, $this->schichten());
    }

    /** @return list<string> Namen der Schichten der KW 20 */
    private function namen(): array
    {
        return $this->db->query("SELECT name FROM shifts WHERE week = 20 ORDER BY name, id")->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testVorlagenMitGleichenZeitenInJederReihenfolge(): void
    {
        $empfang = $this->rufe('create', $this->vorlage(['name' => 'Empfang']))->nutzdaten()['id'];
        $labor = $this->rufe('create', $this->vorlage(['name' => 'Labor']))->nutzdaten()['id'];
        $woche = ['from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026, 'skip_existing' => true];

        // Erst nur Labor, dann beide: Empfang kommt dazu, Labor entsteht nicht doppelt
        $this->rufe('generate', ['template_ids' => [$labor]] + $woche);
        $antwort = $this->rufe('generate', ['template_ids' => [$empfang, $labor]] + $woche);
        $this->assertSame(2, $antwort->nutzdaten()['generated_count']);
        $this->assertSame(2, $antwort->nutzdaten()['skipped_count']);
        $this->assertSame(['Empfang', 'Empfang', 'Labor', 'Labor'], $this->namen());

        // Ein weiterer Lauf jeder Vorlage allein ändert nichts
        foreach ([$empfang, $labor] as $id) {
            $this->assertSame(0, $this->rufe('generate', ['template_ids' => [$id]] + $woche)->nutzdaten()['generated_count']);
        }
        $this->assertCount(4, $this->namen());
    }

    public function testZweiteVorlageEntstehtAuchAllein(): void
    {
        $empfang = $this->rufe('create', $this->vorlage(['name' => 'Empfang']))->nutzdaten()['id'];
        $labor = $this->rufe('create', $this->vorlage(['name' => 'Labor']))->nutzdaten()['id'];
        $woche = ['from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026, 'skip_existing' => true];
        $this->rufe('generate', ['template_ids' => [$empfang]] + $woche);

        $this->assertSame(2, $this->rufe('generate', ['template_ids' => [$labor]] + $woche)->nutzdaten()['generated_count']);
        $this->assertSame(['Empfang', 'Empfang', 'Labor', 'Labor'], $this->namen());
    }

    public function testAeltereSchichtenOhneVerweisWerdenUeberDenNamenZugeordnet(): void
    {
        $empfang = $this->rufe('create', $this->vorlage(['name' => 'Empfang']))->nutzdaten()['id'];
        $labor = $this->rufe('create', $this->vorlage(['name' => 'Labor']))->nutzdaten()['id'];
        $woche = ['from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026, 'skip_existing' => true];
        $this->rufe('generate', ['template_ids' => [$empfang]] + $woche);
        // Schichten ohne Verweis auf ihre Vorlage (kopiert oder von Hand angelegt)
        $this->db->exec("UPDATE shifts SET template_id = NULL");

        $this->rufe('generate', ['template_ids' => [$empfang, $labor]] + $woche);
        $this->assertSame(['Empfang', 'Empfang', 'Labor', 'Labor'], $this->namen());

        // Eine umbenannte ältere Schicht, deren Name zu keiner Vorlage passt, gilt weiter als vorhanden
        $this->db->exec("UPDATE shifts SET template_id = NULL, name = 'Frühdienst' WHERE name = 'Empfang'");
        $this->assertSame(0, $this->rufe('generate', ['template_ids' => [$empfang]] + $woche)->nutzdaten()['generated_count']);
    }

    public function testGeloeschteUndNeuAngelegteVorlageErzeugtKeineDoppelten(): void
    {
        $woche = ['from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026, 'skip_existing' => true];
        $alt = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];
        $this->rufe('generate', ['template_ids' => [$alt]] + $woche);
        $this->rufe('delete', [], ['id' => $alt]);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM shifts WHERE template_id IS NOT NULL")->fetchColumn(),
            'Mit der Vorlage verschwindet der Verweis, die Schichten bleiben');

        $neu = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];
        $antwort = $this->rufe('generate', ['template_ids' => [$neu]] + $woche);

        $this->assertSame(0, $antwort->nutzdaten()['generated_count']);
        $this->assertSame(['Früh', 'Früh'], $this->namen());
    }

    public function testManuellErzeugenNebenSchichtenEinerVorlageUeberspringt(): void
    {
        $id = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];
        $woche = ['from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026, 'skip_existing' => true];
        $this->rufe('generate', ['template_ids' => [$id]] + $woche);

        $antwort = $this->rufe('generateManual', [
            'area_id' => $this->areaId, 'name' => 'Früh', 'start_time' => '06:00', 'end_time' => '14:00', 'weekdays' => '1,3',
        ] + $woche);

        $this->assertSame(0, $antwort->nutzdaten()['generated_count']);
        $this->assertSame(['Früh', 'Früh'], $this->namen());
    }

    public function testAeltereSchichtenZaehlenTrotzInaktiverOderAnAnderenTagenGueltigerNamensvettern(): void
    {
        $woche = ['from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026, 'skip_existing' => true];
        // Bestand ohne Verweis: Schichten „Früh“ am Montag und Mittwoch
        $alt = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];
        $this->rufe('generate', ['template_ids' => [$alt]] + $woche);
        $this->db->exec("UPDATE shifts SET template_id = NULL");

        // Alte Vorlage abgeschaltet, neue heißt anders: Die vorhandenen Schichten zählen
        $this->db->exec("UPDATE shift_templates SET active = 0 WHERE id = " . (int)$alt);
        $neu = $this->rufe('create', $this->vorlage(['name' => 'Frühdienst']))->nutzdaten()['id'];
        $this->assertSame(0, $this->rufe('generate', ['template_ids' => [$neu]] + $woche)->nutzdaten()['generated_count']);

        // Eine gleichnamige Vorlage nur für Samstag ändert daran nichts
        $this->rufe('create', $this->vorlage(['weekdays' => '6']));
        $this->assertSame(0, $this->rufe('generate', ['template_ids' => [$neu]] + $woche)->nutzdaten()['generated_count']);
        $this->assertSame(['Früh', 'Früh'], $this->namen());
    }

    /**
     * Was aus der alten Vorlage wird, nachdem sie ihre Schichten erzeugt hat:
     * In jedem Fall hätte sie an den Tagen selbst keine Schicht mehr.
     *
     * @return array<string, array{string}>
     */
    public static function abgeloesteVorlage(): array
    {
        return [
            'abgeschaltet' => ["active = 0"],
            'auf Samstag verlegt' => ["weekdays = '6'"],
            'Gültigkeit vor dem Zeitraum beendet' => ["valid_until = '2026-03-31'"],
            'auf andere Zeiten geändert' => ["start_time = '07:00', end_time = '15:00'"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('abgeloesteVorlage')]
    public function testNachfolgerEinerAbgeloestenVorlageErzeugtKeineDoppelten(string $aenderung): void
    {
        $woche = ['from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026, 'skip_existing' => true];
        // Die Schichten tragen den Verweis auf die alte Vorlage (so erzeugt der Generator sie)
        $alt = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];
        $this->rufe('generate', ['template_ids' => [$alt]] + $woche);
        $this->db->exec("UPDATE shift_templates SET $aenderung WHERE id = " . (int)$alt);

        $neu = $this->rufe('create', $this->vorlage(['name' => 'Frühdienst']))->nutzdaten()['id'];
        $antwort = $this->rufe('generate', ['template_ids' => [$neu]] + $woche);

        $this->assertSame(0, $antwort->nutzdaten()['generated_count']);
        $this->assertSame(['Früh', 'Früh'], $this->namen());
    }

    public function testVorlageMitFeiertagsausschlussMachtAmFeiertagKeinenPlatzStreitig(): void
    {
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-05-11', 'Testfeiertag', 1)"); // Montag der KW 20
        $woche = ['from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026, 'skip_existing' => true];
        // Ältere Schicht ohne Verweis am Feiertag; die gleichnamige Vorlage schließt Feiertage aus
        $frueh = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];
        $this->rufe('generate', ['template_ids' => [$frueh]] + $woche);
        $this->db->exec("UPDATE shifts SET template_id = NULL");
        $this->db->exec("UPDATE shift_templates SET skip_holidays = 1 WHERE id = " . (int)$frueh);

        $anders = $this->rufe('create', $this->vorlage(['name' => 'Frühdienst', 'weekdays' => '1']))->nutzdaten()['id'];
        $antwort = $this->rufe('generate', ['template_ids' => [$anders]] + $woche);

        $this->assertSame(0, $antwort->nutzdaten()['generated_count'], 'Am Feiertag hätte „Früh“ keine eigene Schicht, die vorhandene zählt');
    }

    public function testManuellOhneNamenNimmtDenNamenAusDerSprachdatei(): void
    {
        $antwort = $this->rufe('generateManual', [
            'area_id' => $this->areaId, 'name' => '  ', 'start_time' => '06:00', 'end_time' => '14:00', 'weekdays' => '1',
            'from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026,
        ]);

        $this->assertSame(1, $antwort->nutzdaten()['generated_count']);
        $this->assertSame([t('shift_templates.manual_name')], $this->namen());
    }

    public function testManuellMitSpeichernLegtVorlageUndHistorieAn(): void
    {
        $antwort = $this->rufe('generateManual', [
            'area_id' => $this->areaId, 'name' => 'Nacht',
            'start_time' => '22:00', 'end_time' => '06:00', 'weekdays' => '6,7',
            'from_week' => 1, 'from_year' => 2027, 'to_week' => 2, 'to_year' => 2027,
            'save_as_template' => true,
        ]);

        $this->assertSame(4, $antwort->nutzdaten()['generated_count']);
        $this->assertTrue($antwort->nutzdaten()['template_created']);
        $vorlage = $this->gespeichert($antwort->nutzdaten()['template_id']);
        $this->assertSame('2027-01-04', $vorlage['valid_from']);
        $this->assertSame('2027-01-17', $vorlage['valid_until']);
        $this->assertSame(4, (int)$this->db->query("SELECT shift_count FROM shift_template_runs")->fetchColumn());
        $this->assertEquals(8.0, $this->schichten()[0]['hours']);
    }

    public function testZeitraumWirdGeprueft(): void
    {
        $zuLang = $this->rufe('generateManual', [
            'area_id' => $this->areaId, 'start_time' => '08:00', 'end_time' => '16:00', 'weekdays' => '1',
            'from_week' => 1, 'from_year' => 2026, 'to_week' => 10, 'to_year' => 2028,
        ]);
        $this->assertSame(400, $zuLang->status);

        $rueckwaerts = $this->rufe('generateManual', [
            'area_id' => $this->areaId, 'start_time' => '08:00', 'end_time' => '16:00', 'weekdays' => '1',
            'from_week' => 10, 'from_year' => 2026, 'to_week' => 5, 'to_year' => 2026,
        ]);
        $this->assertSame(400, $rueckwaerts->status);
        $this->assertSame([], $this->schichten());
    }

    public function testUnbekannteWiederholungWirdAbgelehnt(): void
    {
        $this->assertSame(400, $this->rufe('create', $this->vorlage(['recurrence' => 'monthly']))->status);
    }

    public function testToggleUndLoeschen(): void
    {
        $id = $this->rufe('create', $this->vorlage(['breaks' => [['start_time' => '10:00', 'end_time' => '10:15']]]))->nutzdaten()['id'];

        $this->assertFalse($this->rufe('toggle', [], ['id' => $id])->nutzdaten()['active']);
        $this->assertSame(400, $this->rufe('generate', ['from_week' => 1, 'from_year' => 2026, 'to_week' => 1, 'to_year' => 2026])->status, 'Inaktive Vorlage wird nicht generiert');

        $this->assertSame(200, $this->rufe('delete', [], ['id' => $id])->status);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM shift_template_breaks")->fetchColumn());
    }

    public function testMitarbeiterHatKeinenZugriff(): void
    {
        $this->alsBenutzer(['id' => 'ma-1', 'username' => 'ma', 'role' => 'employee']);
        $this->assertSame(403, $this->rufe('list')->status);
    }

    public function testMonatlichAmTagMitKuerzerenMonaten(): void
    {
        // Am 31.: im Februar am letzten Tag, im März am 31.
        $this->rufe('create', $this->vorlage([
            'recurrence' => 'monthly', 'day_of_month' => 31, 'weekdays' => null, 'valid_from' => '2026-01-01',
            'generate' => true, 'generate_from_week' => 5, 'generate_from_year' => 2026, 'generate_to_week' => 14, 'generate_to_year' => 2026,
        ]));

        $daten = $this->db->query("SELECT year, week, weekday FROM shifts ORDER BY week")->fetchAll(PDO::FETCH_ASSOC);
        // 31.01.2026 Samstag (KW 5), 28.02.2026 Samstag (KW 9), 31.03.2026 Dienstag (KW 14)
        $this->assertSame([[5, 6], [9, 6], [14, 2]], array_map(fn($s) => [(int)$s['week'], $s['weekday']], $daten));
        $this->assertSame('planer-1', $this->db->query("SELECT user_id FROM shift_template_runs")->fetchColumn());
    }

    public static function ungueltigeVorlagen(): iterable
    {
        yield 'leerer Name' => [['name' => '  ']];
        yield 'gleiche Zeiten' => [['end_time' => '06:00']];
        yield 'ohne Wochentage' => [['weekdays' => '']];
        yield 'Gültig ab kein Datum' => [['valid_from' => '2026-13-01']];
        yield 'Gültig bis vor Beginn' => [['valid_until' => '2025-12-31']];
        yield 'active als Text' => [['active' => 'nein']];
        yield 'Lead als Text' => [['needs_lead' => 'ja']];
        yield 'Intervall 0' => [['recurrence' => 'every_x_weeks', 'recurrence_interval' => 0]];
        yield 'unbekannter Bereich' => [['area_id' => 'gibt-es-nicht']];
    }

    #[DataProvider('ungueltigeVorlagen')]
    public function testUngueltigeVorlageWirdWederAngelegtNochGespeichert(array $werte): void
    {
        $this->assertSame(400, $this->rufe('create', $this->vorlage($werte))->status);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM shift_templates")->fetchColumn());

        $id = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];
        $this->assertSame(400, $this->rufe('update', $werte, ['id' => $id])->status);
        $gespeichert = $this->gespeichert($id);
        $this->assertSame(['Früh', '06:00', '14:00', '1,3', 1], [$gespeichert['name'], $gespeichert['start_time'], $gespeichert['end_time'], $gespeichert['weekdays'], (int)$gespeichert['active']]);
    }

    public function testAendernPrueftDieVorlageAlsGanzes(): void
    {
        $id = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];
        // Nur das Ende ändern: gleich dem bisherigen Beginn
        $this->assertSame(400, $this->rufe('update', ['end_time' => '06:00'], ['id' => $id])->status);
        $this->assertSame(200, $this->rufe('update', ['active' => false, 'weekdays' => [2, 4]], ['id' => $id])->status);
        $this->assertSame(['2,4', 0], [$this->gespeichert($id)['weekdays'], (int)$this->gespeichert($id)['active']]);
    }

    public function testGenerierenMitDeaktivierterOderUnbekannterVorlage(): void
    {
        $id = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];
        $this->rufe('toggle', [], ['id' => $id]);
        $zeitraum = ['from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026];

        $antwort = $this->rufe('generate', $zeitraum + ['template_ids' => [$id]]);
        $this->assertSame(400, $antwort->status);
        $this->assertStringContainsString('„Früh“ ist deaktiviert', $antwort->fehler());
        $this->assertSame(404, $this->rufe('generate', $zeitraum + ['template_ids' => [999]])->status);
        $this->assertSame(400, $this->rufe('generate', $zeitraum + ['template_ids' => 'alle'])->status);
    }

    public function testGenerierenMitUngueltigenWertenAusDemDialog(): void
    {
        $id = $this->rufe('create', $this->vorlage())->nutzdaten()['id'];
        $antwort = $this->rufe('generate', [
            'template_ids' => [$id], 'from_week' => 20, 'from_year' => 2026, 'to_week' => 20, 'to_year' => 2026,
            'override_area_id' => 'gibt-es-nicht',
        ]);
        $this->assertSame(400, $antwort->status);
        $this->assertSame([], $this->schichten());
    }

    public function testGenerierteSchichtenHabenDieFarbeDesBereichs(): void
    {
        $this->rufe('create', $this->vorlage([
            'generate' => true, 'generate_from_week' => 10, 'generate_from_year' => 2026, 'generate_to_week' => 10, 'generate_to_year' => 2026,
        ]));

        $this->assertSame([null, null], $this->db->query("SELECT color FROM shifts")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testMonatlichOhneTagWirdAbgelehnt(): void
    {
        $this->assertSame(400, $this->rufe('create', $this->vorlage(['recurrence' => 'monthly']))->status);
    }
}
