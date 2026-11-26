<?php
/**
 * Wochen-Vorlagen: Speichern einer Woche mit Pausen und Gruppen, Anwenden auf
 * eine andere Woche, Überschreiben und Namenskonflikte.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;
use PDO;

class WochenTemplatesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    private function rufe(string $aktion, array $input = [], array $params = []): ControllerAntwort
    {
        $controller = new class($this->db) extends \WeekTemplatesController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    /** Legt in KW 20/2026 eine Schicht mit Pause und Gruppe an. */
    private function quellWoche(): string
    {
        $bereich = $this->createBereich('B1');
        $this->db->prepare("
            INSERT INTO shifts (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff, group_id, group_name)
            VALUES (2026, 20, 1, ?, 'Früh', '08:00', '16:00', 8.0, 1, 'grp_a', 'Variante A')
        ")->execute([$bereich['id']]);
        $id = (string)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO shift_breaks (shift_id, start_time, end_time) VALUES (?, '12:00', '12:30')")->execute([$id]);
        return $id;
    }

    private function vorlageAusKw20(string $name = 'Testvorlage'): int
    {
        $antwort = $this->rufe('create', ['name' => $name, 'source_week' => 20, 'source_year' => 2026]);
        $this->assertSame(201, $antwort->status, json_encode($antwort->daten));
        return (int)$antwort->nutzdaten()['id'];
    }

    public function testPausenUndGruppeUeberstehenSpeichernUndAnwenden(): void
    {
        $this->quellWoche();
        $templateId = $this->vorlageAusKw20();

        $antwort = $this->rufe('apply', ['target_week' => 21, 'target_year' => 2026], ['id' => $templateId]);
        $this->assertSame(1, $antwort->nutzdaten()['created_count']);

        $neu = $this->db->query("SELECT * FROM shifts WHERE year = 2026 AND week = 21")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $neu);
        $this->assertSame('Variante A', $neu[0]['group_name']);
        $this->assertNotSame('grp_a', $neu[0]['group_id']);

        $pausen = $this->db->prepare("SELECT start_time, end_time FROM shift_breaks WHERE shift_id = ?");
        $pausen->execute([$neu[0]['id']]);
        $this->assertSame([['start_time' => '12:00', 'end_time' => '12:30']], $pausen->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testUeberschreibenRaeumtZuweisungenDerAltenWocheAuf(): void
    {
        $this->quellWoche();
        $templateId = $this->vorlageAusKw20();
        $this->rufe('apply', ['target_week' => 21, 'target_year' => 2026], ['id' => $templateId]);
        $alteId = $this->db->query("SELECT id FROM shifts WHERE year = 2026 AND week = 21")->fetchColumn();
        $ma = $this->createMitarbeiter();
        $this->db->prepare("INSERT INTO assignments (year, week, employee_id, shift_id, date) VALUES (2026, 21, ?, ?, '2026-05-18')")
            ->execute([$ma['id'], $alteId]);

        $antwort = $this->rufe('apply', ['target_week' => 21, 'target_year' => 2026, 'overwrite' => true], ['id' => $templateId]);

        $this->assertSame(1, $antwort->nutzdaten()['deleted_count']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM assignments WHERE as_lead = 0 AND shift_id = " . (int)$alteId)->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM shifts WHERE year = 2026 AND week = 21")->fetchColumn());
    }

    public function testGetLiefertSchichtenMitBereich(): void
    {
        $this->quellWoche();
        $templateId = $this->vorlageAusKw20();

        $daten = $this->rufe('get', [], ['id' => $templateId])->nutzdaten();

        $this->assertSame('Testvorlage', $daten['name']);
        $this->assertSame('B1', $daten['shifts'][0]['area_name']);
    }

    public function testNamenSindEindeutig(): void
    {
        $this->quellWoche();
        $ersteId = $this->vorlageAusKw20('A');
        $this->vorlageAusKw20('B');

        $doppelt = $this->rufe('create', ['name' => 'A', 'source_week' => 20, 'source_year' => 2026]);
        $this->assertSame(409, $doppelt->status);
        $this->assertSame('name_taken', $doppelt->code());
        $umbenannt = $this->rufe('update', ['name' => 'B'], ['id' => $ersteId]);
        $this->assertSame(409, $umbenannt->status);
        $this->assertSame('name_taken', $umbenannt->code());
        $this->assertSame(200, $this->rufe('update', ['name' => 'A', 'is_favorite' => true], ['id' => $ersteId])->status);
    }

    public function testLoeschenEntferntSchichtenUndPausenDerVorlage(): void
    {
        $this->quellWoche();
        $templateId = $this->vorlageAusKw20();

        $this->assertSame(200, $this->rufe('delete', [], ['id' => $templateId])->status);

        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM week_template_shifts")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM week_template_breaks")->fetchColumn());
        $this->assertSame(404, $this->rufe('delete', [], ['id' => $templateId])->status);
    }

    public function testSchichtOhneEigeneFarbeBleibtOhneFarbe(): void
    {
        $id = $this->quellWoche();
        $this->db->prepare("UPDATE shifts SET color = NULL WHERE id = ?")->execute([$id]);

        $this->rufe('apply', ['target_week' => 21, 'target_year' => 2026], ['id' => $this->vorlageAusKw20()]);

        $this->assertNull($this->db->query("SELECT color FROM week_template_shifts")->fetchColumn());
        $this->assertNull($this->db->query("SELECT color FROM shifts WHERE week = 21")->fetchColumn());
    }

    public function testUngueltigeEingabenSind400(): void
    {
        $this->quellWoche();
        $this->assertSame(400, $this->rufe('create', ['name' => 'X', 'source_week' => 99, 'source_year' => 2026])->status);
        $this->assertSame(400, $this->rufe('create', ['name' => ['X'], 'source_week' => 20, 'source_year' => 2026])->status);
        $this->assertSame(400, $this->rufe('create', ['name' => 'X', 'description' => ['x'], 'source_week' => 20, 'source_year' => 2026])->status);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM week_templates")->fetchColumn());
    }

    public function testLeereWocheKannNichtGespeichertWerden(): void
    {
        $antwort = $this->rufe('create', ['name' => 'Leer', 'source_week' => 30, 'source_year' => 2026]);
        $this->assertSame(400, $antwort->status);
    }
}
