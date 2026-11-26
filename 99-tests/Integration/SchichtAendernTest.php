<?php
/**
 * PUT /shifts/{id} und POST /shifts/variant: Änderungen
 * werden gegen bestehende Zuweisungen geprüft, leere Werte abgelehnt.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class SchichtAendernTest extends TestCase
{
    private string $bereich;
    private string $ma;
    private string $frueh;
    private string $spaet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->alsBenutzer($this->createAdmin());
        $this->bereich = $this->createBereich('B1')['id'];
        $this->ma = $this->createMitarbeiter('Max Mustermann')['id'];
        $this->frueh = (string)$this->createSchicht($this->bereich, ['year' => 2026, 'week' => 20, 'name' => 'Früh', 'start_time' => '06:00', 'end_time' => '10:00'])['id'];
        $this->spaet = (string)$this->createSchicht($this->bereich, ['year' => 2026, 'week' => 20, 'name' => 'Spät', 'start_time' => '12:00', 'end_time' => '16:00'])['id'];
        $this->createZuweisung(2026, 20, $this->ma, $this->frueh, '2026-05-11');
        $this->createZuweisung(2026, 20, $this->ma, $this->spaet, '2026-05-11');
    }

    private function controller(): \ShiftsController
    {
        return new class($this->db) extends \ShiftsController { use EingabeSetzen; };
    }

    private function aendern(string $id, array $werte): ControllerAntwort
    {
        $controller = $this->controller();
        $controller->setInput($werte + [
            'weekday' => 1, 'area_id' => $this->bereich, 'name' => 'Früh',
            'start_time' => '06:00', 'end_time' => '10:00', 'required_staff' => 2,
        ]);
        return $this->antwort(fn() => $controller->update(['id' => $id]));
    }

    private function schicht(string $id): array
    {
        $stmt = $this->db->prepare("SELECT * FROM shifts WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    public function testZeitenMitDoppelbelegungSindGesperrt(): void
    {
        $antwort = $this->aendern($this->frueh, ['end_time' => '14:00']);

        $this->assertSame(409, $antwort->status);
        $this->assertStringContainsString('Max Mustermann (11.05.): Zeitkonflikt', $antwort->fehler());
        $this->assertSame('10:00', $this->schicht($this->frueh)['end_time'], 'Nichts gespeichert');
    }

    public function testZeitenOhneKonfliktWerdenGespeichert(): void
    {
        $antwort = $this->aendern($this->frueh, ['start_time' => '07:00', 'end_time' => '11:00']);

        $this->assertSame(200, $antwort->status, json_encode($antwort->daten));
        $this->assertSame('11:00', $this->schicht($this->frueh)['end_time']);
    }

    public function testZwingendeQualifikationDieFehltIstGesperrt(): void
    {
        $this->db->exec("INSERT INTO qualifications (name, required, active) VALUES ('Stapler', 1, 1)");
        $q = (int)$this->db->lastInsertId();

        $antwort = $this->aendern($this->frueh, ['qualification_id' => $q]);

        $this->assertSame(409, $antwort->status);
        $this->assertStringContainsString('Qualifikation „Stapler“ fehlt', $antwort->fehler());
        $this->assertNull($this->schicht($this->frueh)['qualification_id']);
    }

    public function testHarteRegelNurMitBestaetigungAlsAusnahme(): void
    {
        $this->db->prepare("INSERT INTO availability_rules (employee_id, kind, weekdays, start_time, end_time, strictness, only_available, active)
            VALUES (?, 'time_window', '1', '05:00', '06:30', 'hard', 0, 1)")->execute([$this->ma]);
        // Bisher 06:00-10:00 verletzt die Regel schon: unverändert gespeichert ist keine neue Ausnahme
        $this->assertSame(200, $this->aendern($this->frueh, ['name' => 'Frühdienst'])->status);
        $this->db->exec("UPDATE availability_rules SET start_time = '04:00', end_time = '05:30'");

        $antwort = $this->aendern($this->frueh, ['start_time' => '05:00']);
        $this->assertSame(409, $antwort->status);
        $this->assertSame('exception_possible', $antwort->code());
        $this->assertSame('06:00', $this->schicht($this->frueh)['start_time']);

        $antwort = $this->aendern($this->frueh, ['start_time' => '05:00', 'exception' => true]);
        $this->assertSame(200, $antwort->status);
        $this->assertSame('05:00', $this->schicht($this->frueh)['start_time']);
        $protokoll = $this->db->query("SELECT action FROM audit_log WHERE action = 'assignment_exception'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $protokoll);
    }

    public function testGleicheZeitenUndLeererNameSind400(): void
    {
        $this->assertSame(400, $this->aendern($this->frueh, ['end_time' => '06:00'])->status);
        $this->assertSame(400, $this->aendern($this->frueh, ['name' => '  '])->status);
    }

    public function testUnbekannteSchichtIst404(): void
    {
        $this->assertSame(404, $this->aendern('999', [])->status);
    }

    public function testVarianteMitLeerenWertenIst400(): void
    {
        foreach ([['name' => ''], ['start_time' => ''], ['end_time' => '25:00'], ['start_time' => '10:00']] as $werte) {
            $controller = $this->controller();
            $controller->setInput($werte + ['parent_shift_id' => $this->frueh]);
            $this->assertSame(400, $this->antwort(fn() => $controller->createVariant())->status, json_encode($werte));
        }
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM shifts")->fetchColumn());
    }

    public function testNeueSchichtOhneFarbeNimmtDieDesBereichs(): void
    {
        $controller = $this->controller();
        $controller->setInput([
            'year' => 2026, 'week' => 21, 'weekday' => 1, 'area_id' => $this->bereich,
            'name' => 'Neu', 'start_time' => '08:00', 'end_time' => '12:00', 'required_staff' => 1,
        ]);
        $id = $this->antwort(fn() => $controller->create())->nutzdaten()['id'];

        $this->assertNull($this->schicht((string)$id)['color']);
    }
}
