<?php
/**
 * Aktionen auf ganzen Wochen im Protokoll:
 * Löschen der Schichten einer Woche, Freigaben, Exporte und Kalender-Mails an
 * alle. Je Aktion ein Eintrag mit Woche und Anzahlen, ohne Namen oder Adressen.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class WochenProtokollTest extends TestCase
{
    private const JAHR = 2026;
    private const KW = 20;

    private string $bereich;
    private array $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $this->bereich = $this->createBereich('Kasse')['id'];
        $this->anna = $this->createMitarbeiter('Anna Beispiel');
        $this->db->exec("UPDATE employees SET email = 'anna@example.test'");
        foreach ([self::KW, self::KW + 1] as $kw) {
            $schicht = (string)$this->createSchicht($this->bereich, ['year' => self::JAHR, 'week' => $kw, 'name' => "Früh $kw"])['id'];
            $this->createZuweisung(self::JAHR, $kw, $this->anna['id'], $schicht, $kw === self::KW ? '2026-05-11' : '2026-05-18');
        }
        $this->setting('portal', 'mail_on_release_default', '0');
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    /** @return list<array{action: string, entity_type: string, entity_name: string, data: array}> */
    private function eintraege(): array
    {
        $zeilen = $this->db->query("SELECT action, entity_type, entity_name, new_data FROM audit_log ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($zeilen as &$zeile) {
            $zeile['data'] = json_decode((string)$zeile['new_data'], true) ?? [];
            // Keine Personendaten im Eintrag
            $this->assertStringNotContainsString('Anna', (string)$zeile['entity_name'] . $zeile['new_data']);
            $this->assertStringNotContainsString('anna@', (string)$zeile['new_data']);
            unset($zeile['new_data']);
        }
        return $zeilen;
    }

    private function rufe(object $controller, string $aktion, array $input = [], array $params = []): ControllerAntwort
    {
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    public function testLoeschenDerSchichtenEinerWocheBeimKopieren(): void
    {
        $c = new class($this->db) extends \ImportController { use EingabeSetzen; };
        $this->assertSame(200, $this->rufe($c, 'importShifts', [
            'source_type' => 'week', 'source_week' => self::KW, 'source_year' => self::JAHR,
            'target_week' => self::KW + 1, 'target_year' => self::JAHR, 'options' => ['delete_existing' => true],
        ])->status);

        $eintraege = $this->eintraege();
        $this->assertCount(1, $eintraege);
        $this->assertSame('week_shifts_delete', $eintraege[0]['action']);
        $this->assertSame('2026-W21', $eintraege[0]['entity_name']);
        $this->assertSame(1, $eintraege[0]['data']['shifts']);
        $this->assertSame('import', $eintraege[0]['data']['source']);
    }

    public function testLoeschenDerSchichtenEinerWocheBeimUebernehmenEinerWochenvorlage(): void
    {
        $this->db->exec("INSERT INTO week_templates (id, name) VALUES (1, 'Standard')");
        $this->db->prepare("INSERT INTO week_template_shifts (template_id, weekday, name, start_time, end_time, hours, area_id)
            VALUES (1, 2, 'Spät', '14:00', '22:00', 8, ?)")->execute([$this->bereich]);
        $c = new class($this->db) extends \WeekTemplatesController { use EingabeSetzen; };

        $this->rufe($c, 'apply', ['target_week' => self::KW, 'target_year' => self::JAHR], ['id' => 1]);
        $this->assertSame([], $this->eintraege(), 'ohne Überschreiben wird nichts gelöscht');

        $this->assertSame(200, $this->rufe($c, 'apply', ['target_week' => self::KW, 'target_year' => self::JAHR, 'overwrite' => true], ['id' => 1])->status);
        $eintraege = $this->eintraege();
        $this->assertSame(['week_shifts_delete'], array_column($eintraege, 'action'));
        $this->assertSame(2, $eintraege[0]['data']['shifts']);
        $this->assertSame('week_template', $eintraege[0]['data']['source']);
    }

    public function testFreigabeBearbeitungUndErneuteFreigabe(): void
    {
        $c = new class($this->db) extends \WeekReleasesController { use EingabeSetzen; };
        $woche = ['year' => self::JAHR, 'week' => self::KW, 'send_email' => false];
        $this->assertSame(200, $this->rufe($c, 'create', $woche)->status);
        $this->assertSame(200, $this->rufe($c, 'delete', [], ['year' => self::JAHR, 'week' => self::KW])->status);
        $this->assertSame(200, $this->rufe($c, 'reRelease', $woche + ['send_emails' => false])->status);

        $eintraege = $this->eintraege();
        $this->assertSame(['week_release', 'week_release_edit', 'week_re_release'], array_column($eintraege, 'action'));
        $this->assertSame(['2026-W20'], array_values(array_unique(array_column($eintraege, 'entity_name'))));
        $this->assertSame([$this->bereich], $eintraege[0]['data']['area_ids']);
        $this->assertSame(0, $eintraege[2]['data']['emails_sent']);
    }

    public function testExporteDerVerwaltungAberNichtDieEigeneWoche(): void
    {
        $c = new class($this->db) extends \ExportController { use EingabeSetzen; };
        $this->assertSame(200, $this->rufe($c, 'exportAreas', [], ['year' => self::JAHR, 'week' => self::KW])->status);
        $this->assertSame(200, $this->rufe($c, 'exportEmployees', [], ['year' => self::JAHR, 'week' => self::KW])->status);
        $_GET = ['year' => (string)self::JAHR, 'week' => (string)self::KW];
        $this->assertSame(200, $this->rufe($c, 'exportICS', [], ['employee_id' => $this->anna['id']])->status);

        $eintraege = $this->eintraege();
        $this->assertSame(['export_download', 'export_download', 'export_download'], array_column($eintraege, 'action'));
        $this->assertSame(['areas', 'employees', 'ics'], array_column(array_column($eintraege, 'data'), 'kind'));
        $this->assertSame(1, $eintraege[1]['data']['employees']);

        // Die eigene Woche eines Mitarbeiters (nach der Freigabe) steht nicht im Protokoll
        (new \WeekReleaseService($this->db))->release(self::JAHR, self::KW, [$this->bereich], 'admin');
        $this->db->exec("DELETE FROM audit_log");
        $this->alsBenutzer(['id' => 'u-anna', 'username' => 'anna', 'role' => 'employee', 'employee_id' => $this->anna['id']]);
        $this->assertSame(200, $this->rufe($c, 'exportICS', [], ['employee_id' => $this->anna['id']])->status);
        $this->assertSame([], $this->eintraege());
    }

    public function testKalenderMailsAnAlle(): void
    {
        (new \WeekReleaseService($this->db))->release(self::JAHR, self::KW, [$this->bereich], 'admin');
        $c = new class($this->db) extends \EmailController { use EingabeSetzen; };
        $this->expectErrorLog(); // Mailversand ist im Test nicht eingerichtet
        $antwort = $this->rufe($c, 'sendBulk', ['year' => self::JAHR, 'week' => self::KW]);
        $this->assertSame(200, $antwort->status);

        $eintraege = $this->eintraege();
        $this->assertSame(['mail_bulk_send'], array_column($eintraege, 'action'));
        $this->assertSame(1, $eintraege[0]['data']['recipients']);
        $this->assertSame($antwort->nutzdaten()['sent'], $eintraege[0]['data']['sent']);
    }
}
