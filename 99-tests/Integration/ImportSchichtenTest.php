<?php
/**
 * POST /import/shifts: Kopieren einer Woche, eines Tages oder der Vorwoche
 * mit Pausen, Gruppennamen und auf Wunsch den Zuweisungen.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;
use PDO;

class ImportSchichtenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    private function importiere(array $input): ControllerAntwort
    {
        $controller = new class($this->db) extends \ImportController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->importShifts());
    }

    /**
     * Montag KW 20/2026 (2026-05-11): eine Schicht mit Pause, Gruppe, Team- und Lead-Zuweisung.
     */
    private function quellWoche(int $jahr = 2026, int $kw = 20, string $datum = '2026-05-11'): array
    {
        $bereich = $this->createBereich('Import-B1');
        $ma = $this->createMitarbeiter('Max Mustermann');
        $lead = $this->createMitarbeiter('Lead Lisa');

        $this->db->prepare("
            INSERT INTO shifts
                (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff, needs_lead, group_id, group_name)
            VALUES (?, ?, 1, ?, 'Früh', '08:00', '16:00', 8.0, 1, 1, 'grp_src', 'Variante A')
        ")->execute([$jahr, $kw, $bereich['id']]);
        $schichtId = (string)$this->db->lastInsertId();

        $this->db->prepare("INSERT INTO shift_breaks (shift_id, start_time, end_time) VALUES (?, '12:00', '12:30')")
            ->execute([$schichtId]);
        $this->db->prepare("INSERT INTO assignments (year, week, employee_id, shift_id, date) VALUES (?, ?, ?, ?, ?)")
            ->execute([$jahr, $kw, $ma['id'], $schichtId, $datum]);
        $this->db->prepare("INSERT INTO assignments (as_lead, year, week, shift_id, date, employee_id) VALUES (1, ?, ?, ?, ?, ?)")
            ->execute([$jahr, $kw, $schichtId, $datum, $lead['id']]);

        return ['bereich' => $bereich, 'ma' => $ma, 'lead' => $lead, 'shift_id' => $schichtId];
    }

    private function zielSchicht(int $jahr, int $kw): array
    {
        $stmt = $this->db->prepare("SELECT * FROM shifts WHERE year = ? AND week = ?");
        $stmt->execute([$jahr, $kw]);
        $zeilen = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $zeilen, "Genau eine Schicht in KW $kw/$jahr erwartet");
        return $zeilen[0];
    }

    /** Zeilen einer Schicht: 'team', 'lead' (assignments) oder 'shift_breaks' */
    private function zuweisungen(string $art, string $schichtId): array
    {
        if ($art === 'shift_breaks') {
            $stmt = $this->db->prepare("SELECT * FROM shift_breaks WHERE shift_id = ?");
            $stmt->execute([$schichtId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $stmt = $this->db->prepare("SELECT * FROM assignments WHERE shift_id = ? AND as_lead = ?");
        $stmt->execute([$schichtId, $art === 'lead' ? 1 : 0]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testWocheMitMitarbeiternKopiertPausenGruppeUndZuweisungen(): void
    {
        $quelle = $this->quellWoche();

        $antwort = $this->importiere([
            'source_type' => 'week', 'source_week' => 20, 'source_year' => 2026,
            'target_week' => 21, 'target_year' => 2026,
            'options' => ['with_employees' => true],
        ]);

        $this->assertSame(200, $antwort->status);
        $this->assertSame(1, $antwort->nutzdaten()['created_count']);
        $this->assertSame(2, $antwort->nutzdaten()['assignments_copied']);

        $ziel = $this->zielSchicht(2026, 21);
        $this->assertSame(1, $ziel['weekday']);
        $this->assertSame('Variante A', $ziel['group_name']);
        $this->assertNotSame('grp_src', $ziel['group_id'], 'Kopie bekommt eine eigene Gruppe');

        $pausen = $this->zuweisungen('shift_breaks', (string)$ziel['id']);
        $this->assertSame([['12:00', '12:30']], array_map(fn($p) => [$p['start_time'], $p['end_time']], $pausen));

        $team = $this->zuweisungen('team', (string)$ziel['id']);
        $this->assertSame($quelle['ma']['id'], $team[0]['employee_id']);
        $this->assertSame('2026-05-18', $team[0]['date']);
        $this->assertSame(21, (int)$team[0]['week']);

        $lead = $this->zuweisungen('lead', (string)$ziel['id']);
        $this->assertSame($quelle['lead']['id'], $lead[0]['employee_id']);
        $this->assertSame('2026-05-18', $lead[0]['date']);
    }

    public function testNurStrukturKopiertKeineZuweisungen(): void
    {
        $this->quellWoche();

        $antwort = $this->importiere([
            'source_type' => 'week', 'source_week' => 20, 'source_year' => 2026,
            'target_week' => 22, 'target_year' => 2026,
            'options' => ['structure_only' => true, 'with_employees' => true],
        ]);

        $this->assertSame(0, $antwort->nutzdaten()['assignments_copied']);
        $ziel = $this->zielSchicht(2026, 22);
        $this->assertSame([], $this->zuweisungen('team', (string)$ziel['id']));
    }

    public function testTagWirdAufGleichenWochentagDerZielwocheKopiert(): void
    {
        $this->quellWoche();

        $antwort = $this->importiere([
            'source_type' => 'day', 'source_date' => '2026-05-11',
            'target_week' => 23, 'target_year' => 2026,
            'options' => ['with_employees' => true],
        ]);

        $this->assertSame(200, $antwort->status, json_encode($antwort->daten));
        $this->assertSame(1, $antwort->nutzdaten()['target_weekday']);
        $ziel = $this->zielSchicht(2026, 23);
        $this->assertSame(1, $ziel['weekday']);
        $this->assertSame('2026-06-01', $this->zuweisungen('team', (string)$ziel['id'])[0]['date']);
    }

    public function testTagMitZieldatumWechseltDenWochentag(): void
    {
        $this->quellWoche();

        $this->importiere([
            'source_type' => 'day', 'source_date' => '2026-05-11', 'target_date' => '2026-05-14',
            'target_week' => 20, 'target_year' => 2026,
            'options' => ['with_employees' => true],
        ]);

        $stmt = $this->db->query("SELECT id FROM shifts WHERE year = 2026 AND week = 20 AND weekday = 4");
        $id = $stmt->fetchColumn();
        $this->assertNotFalse($id, 'Kopie am Donnerstag erwartet');
        $this->assertSame('2026-05-14', $this->zuweisungen('team', (string)$id)[0]['date']);
    }

    public function testLetzteWocheUeberJahreswechsel(): void
    {
        // KW 53/2026 ist die Vorwoche von KW 1/2027 (Montag 2026-12-28)
        $this->quellWoche(2026, 53, '2026-12-28');

        $antwort = $this->importiere([
            'source_type' => 'last_week',
            'target_week' => 1, 'target_year' => 2027,
            'options' => ['with_employees' => true],
        ]);

        $this->assertSame(200, $antwort->status, json_encode($antwort->daten));
        $ziel = $this->zielSchicht(2027, 1);
        $this->assertSame('2027-01-04', $this->zuweisungen('team', (string)$ziel['id'])[0]['date']);
    }

    public function testVorhandeneLoeschenRaeumtZuweisungenDerAltenSchichtenAuf(): void
    {
        $quelle = $this->quellWoche();
        $this->importiere([
            'source_type' => 'week', 'source_week' => 20, 'source_year' => 2026,
            'target_week' => 21, 'target_year' => 2026,
            'options' => ['with_employees' => true],
        ]);
        $alteZiel = $this->zielSchicht(2026, 21);

        $antwort = $this->importiere([
            'source_type' => 'week', 'source_week' => 20, 'source_year' => 2026,
            'target_week' => 21, 'target_year' => 2026,
            'options' => ['structure_only' => true, 'delete_existing' => true],
        ]);

        $this->assertSame(1, $antwort->nutzdaten()['deleted_count']);
        $this->assertSame([], $this->zuweisungen('team', (string)$alteZiel['id']));
        $this->assertSame([], $this->zuweisungen('shift_breaks', (string)$alteZiel['id']));
        $this->assertCount(1, $this->zuweisungen('team', $quelle['shift_id']), 'Quelle bleibt unverändert');
    }

    public function testGleicheQuelleUndZielMitVorhandeneLoeschenBehaeltPausenUndZuweisungen(): void
    {
        $quelle = $this->quellWoche();

        $antwort = $this->importiere([
            'source_type' => 'week', 'source_week' => 20, 'source_year' => 2026,
            'target_week' => 20, 'target_year' => 2026,
            'options' => ['with_employees' => true, 'delete_existing' => true],
        ]);

        $this->assertSame(200, $antwort->status, json_encode($antwort->daten));
        $ziel = $this->zielSchicht(2026, 20);
        $this->assertNotSame($quelle['shift_id'], (string)$ziel['id']);
        $this->assertCount(1, $this->zuweisungen('shift_breaks', (string)$ziel['id']));
        $this->assertSame($quelle['ma']['id'], $this->zuweisungen('team', (string)$ziel['id'])[0]['employee_id'] ?? null);
        $this->assertSame($quelle['lead']['id'], $this->zuweisungen('lead', (string)$ziel['id'])[0]['employee_id'] ?? null);
        $this->assertSame(2, $antwort->nutzdaten()['assignments_copied']);
    }

    public function testGleicherTagMitVorhandeneLoeschenBehaeltPausenUndZuweisungen(): void
    {
        $quelle = $this->quellWoche();

        $this->importiere([
            'source_type' => 'day', 'source_date' => '2026-05-11',
            'target_week' => 20, 'target_year' => 2026,
            'options' => ['with_employees' => true, 'delete_existing' => true],
        ]);

        $ziel = $this->zielSchicht(2026, 20);
        $this->assertCount(1, $this->zuweisungen('shift_breaks', (string)$ziel['id']));
        $this->assertSame($quelle['ma']['id'], $this->zuweisungen('team', (string)$ziel['id'])[0]['employee_id'] ?? null);
    }

    public function testUebersprungeneZuweisungenNennenGruende(): void
    {
        $quelle = $this->quellWoche();
        $this->db->prepare("UPDATE employees SET active = 0 WHERE id = ?")->execute([$quelle['ma']['id']]);

        $antwort = $this->importiere([
            'source_type' => 'week', 'source_week' => 20, 'source_year' => 2026,
            'target_week' => 21, 'target_year' => 2026,
            'options' => ['with_employees' => true],
        ]);

        $daten = $antwort->nutzdaten();
        $this->assertSame(1, $daten['assignments_copied']);
        $this->assertSame(1, $daten['assignments_skipped']);
        $this->assertSame([[
            'name' => 'Max Mustermann', 'date' => '2026-05-18', 'reasons' => ['Mitarbeiter ist nicht aktiv'],
        ]], $daten['skipped_assignments']);
    }

    public function testBereichsleitungKopiertKeineZuweisungenFremderMitarbeiter(): void
    {
        $quelle = $this->quellWoche();
        \EmployeeAreas::set($this->db, $quelle['ma']['id'], [$quelle['bereich']['id']]);
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('u-leitung', 'leitung', 'x', 'area_manager')");
        $this->db->prepare("INSERT INTO user_areas (user_id, area_id) VALUES ('u-leitung', ?)")
            ->execute([$quelle['bereich']['id']]);
        $this->alsBenutzer(['id' => 'u-leitung', 'username' => 'leitung', 'role' => 'area_manager', 'employee_id' => null]);

        $antwort = $this->importiere([
            'source_type' => 'week', 'source_week' => 20, 'source_year' => 2026,
            'target_week' => 21, 'target_year' => 2026,
            'options' => ['with_employees' => true],
        ]);

        $ziel = $this->zielSchicht(2026, 21);
        $this->assertCount(1, $this->zuweisungen('team', (string)$ziel['id']), 'Eigener Mitarbeiter wird übernommen');
        $this->assertSame([], $this->zuweisungen('lead', (string)$ziel['id']), 'Lead ohne Bereich der Leitung nicht');
        $this->assertSame(['Gehört keinem Ihrer Bereiche an'], $antwort->nutzdaten()['skipped_assignments'][0]['reasons']);
    }

    public function testOptionenAlsTextIst400(): void
    {
        $this->quellWoche();
        $antwort = $this->importiere(['source_type' => 'last_week', 'target_week' => 21, 'target_year' => 2026, 'options' => 'alles']);
        $this->assertSame(400, $antwort->status);
    }

    public function testLeereQuelleIst404(): void
    {
        $antwort = $this->importiere([
            'source_type' => 'week', 'source_week' => 10, 'source_year' => 2026,
            'target_week' => 11, 'target_year' => 2026,
        ]);
        $this->assertSame(404, $antwort->status);
    }

    public function testMitarbeiterDarfNichtImportieren(): void
    {
        $this->alsBenutzer(['id' => 'ma-1', 'username' => 'ma', 'role' => 'employee']);
        $antwort = $this->importiere(['source_type' => 'last_week', 'target_week' => 21, 'target_year' => 2026]);
        $this->assertSame(403, $antwort->status);
    }
}
