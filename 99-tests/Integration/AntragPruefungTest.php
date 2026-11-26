<?php
/**
 * Prüfung und Entscheidung von Abwesenheitsanträgen: keine Anträge über null
 * Tage, Urlaubssperren nur für Urlaub, Warnung bei überzogenem Kontingent in
 * jedem betroffenen Jahr, Entscheidung nur über offene Anträge.
 */

declare(strict_types=1);

namespace Tests\Integration;

use DateTime;
use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class AntragPruefungTest extends TestCase
{
    private int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->year = (int)date('Y') + 1;
        $this->db->exec("UPDATE absence_types SET lead_time_days = 0, half_days_allowed = 1 WHERE id IN ('vacation', 'special_leave')");
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, work_days)
            VALUES ('ma-1', 'Max', 40, '1,2,3,4,5')");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, employee_id) VALUES ('u-max', 'max', 'x', 'employee', 'ma-1')");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->setting('leave', 'auto_approve', '0');
    }

    /** Tag der ISO-Woche (1 = Montag) im nächsten Jahr */
    private function tag(int $kw, int $wochentag): string
    {
        return (new DateTime())->setISODate($this->year, $kw, $wochentag)->format('Y-m-d');
    }

    private function beantrage(array $daten): ControllerAntwort
    {
        $this->alsBenutzer(['id' => 'u-max', 'username' => 'max', 'role' => 'employee', 'employee_id' => 'ma-1']);
        $c = new class($this->db) extends \LeaveController { use EingabeSetzen; };
        $c->setInput($daten + ['type_id' => 'vacation', 'note' => 'Urlaub']);
        return $this->antwort(fn() => $c->request([]));
    }

    private function admin(string $aktion, array $params, array $input = []): ControllerAntwort
    {
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $c = new class($this->db) extends \LeaveAdminController { use EingabeSetzen; };
        $c->setInput($input);
        return $this->antwort(fn() => $c->$aktion($params));
    }

    public function testEinzelnerTagMitBeidenHalbenTagenWirdAbgelehnt(): void
    {
        $antwort = $this->beantrage(['start_date' => $this->tag(20, 2), 'end_date' => $this->tag(20, 2),
            'half_day_start' => 1, 'half_day_end' => 1]);

        $this->assertSame(400, $antwort->status);
        $this->assertStringContainsString('nur einen halben Tag', $antwort->fehler());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM absences")->fetchColumn());
    }

    public function testNurWochenendeIstKeinUrlaubstag(): void
    {
        $antwort = $this->beantrage(['start_date' => $this->tag(20, 6), 'end_date' => $this->tag(20, 7)]);

        $this->assertSame(400, $antwort->status);
        $this->assertStringContainsString('keine Urlaubstage', $antwort->fehler());
    }

    public function testEinHalberTagBleibtMoeglich(): void
    {
        $antwort = $this->beantrage(['start_date' => $this->tag(20, 2), 'end_date' => $this->tag(20, 2), 'half_day_start' => 1]);

        $this->assertSame(200, $antwort->status);
        $this->assertEquals(0.5, $this->db->query("SELECT days FROM absences")->fetchColumn());
    }

    public function testUrlaubssperreGiltNichtFuerSonderurlaub(): void
    {
        $this->db->prepare("INSERT INTO leave_blackouts (start_date, end_date, label, kind) VALUES (?, ?, 'Inventur', 'block')")
            ->execute([$this->tag(20, 1), $this->tag(20, 5)]);
        $this->db->exec("INSERT INTO special_leave_reasons (id, label, days, requestable_by_employee, active) VALUES (909, 'Hochzeit', 1, 1, 1)");

        $urlaub = $this->beantrage(['start_date' => $this->tag(20, 3), 'end_date' => $this->tag(20, 3)]);
        $sonderurlaub = $this->beantrage(['type_id' => 'special_leave', 'special_leave_reason_id' => 909,
            'start_date' => $this->tag(20, 3), 'end_date' => $this->tag(20, 3)]);

        $this->assertSame(400, $urlaub->status);
        $this->assertStringContainsString('Urlaubssperre', $urlaub->fehler());
        $this->assertSame(200, $sonderurlaub->status);
    }

    public function testUngueltigeAngabenErgeben400(): void
    {
        $this->assertSame(400, $this->beantrage(['type_id' => ['vacation'], 'start_date' => $this->tag(20, 2), 'end_date' => $this->tag(20, 2)])->status);
        $this->assertSame(400, $this->beantrage(['start_date' => $this->tag(20, 2), 'end_date' => $this->tag(20, 2), 'note' => ['x']])->status);
        $this->assertSame(400, $this->beantrage(['start_date' => $this->tag(20, 2), 'end_date' => $this->tag(20, 2), 'substitute_id' => ['ma-2']])->status);
    }

    public function testKontingentwarnungNenntTypUndJedesUeberzogeneJahr(): void
    {
        // Antrag über den Jahreswechsel; im Folgejahr ist das Kontingent schon verbraucht
        $folgejahr = $this->year + 1;
        $antrag = ['employee_id' => 'ma-1', 'start_date' => "{$this->year}-12-28", 'end_date' => "$folgejahr-01-06"];
        $antrag['days'] = (new \ValidationService($this->db))->calculateWorkdays($antrag['start_date'], $antrag['end_date'], false, false, 'ma-1');
        $imFolgejahr = (new \LeaveAllowanceService($this->db))->daysPerYear($antrag)[$folgejahr];
        // Im Folgejahr fehlt genau ein Tag (Übertrag von Hand auf 0)
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement, carry_over) VALUES ('ma-1', 'vacation', ?, 30, NULL), ('ma-1', 'vacation', ?, ?, 0)")
            ->execute([$this->year, $folgejahr, $imFolgejahr - 1]);
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days, requested_by)
            VALUES ('ma-1', 'vacation', ?, ?, 'requested', ?, 'ma-1')")->execute([$antrag['start_date'], $antrag['end_date'], $antrag['days']]);
        $id = (int)$this->db->lastInsertId();

        $antwort = $this->admin('approve', ['id' => $id]);

        $this->assertSame(200, $antwort->status);
        $warnung = $antwort->nutzdaten()['allowance_warning'];
        $this->assertSame([$folgejahr], array_keys($warnung['years']));
        $this->assertStringContainsString("Das Kontingent Urlaub $folgejahr ist damit um 1,0 Tag(e) überzogen", $warnung['message']);
    }

    /**
     * Folgejahr schon gebucht: 50 Tage im ersten Quartal, gedeckt von 30 Anspruch
     * und 30 Übertrag aus dem Antragsjahr (10 Tage Luft)
     */
    private function folgejahrGebucht(): int
    {
        $folgejahr = $this->year + 1;
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES ('ma-1', 'vacation', ?, 30), ('ma-1', 'vacation', ?, 30)")
            ->execute([$this->year, $folgejahr]);
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days, requested_by)
            VALUES ('ma-1', 'vacation', ?, ?, 'approved', 50, 'ma-1')")->execute(["$folgejahr-01-04", "$folgejahr-03-12"]);
        return $folgejahr;
    }

    public function testAntragDarfDasGebuchteFolgejahrNichtUeberziehen(): void
    {
        $folgejahr = $this->folgejahrGebucht();

        // Drei Wochen (15 Tage) lassen nur 15 Tage Übertrag: das Folgejahr läge 5 Tage im Minus
        $zuViel = $this->beantrage(['start_date' => $this->tag(20, 1), 'end_date' => $this->tag(22, 5)]);
        $this->assertSame(400, $zuViel->status);
        $this->assertStringContainsString("Übertrag nach $folgejahr, das Urlaubskonto $folgejahr wäre damit um 5,0 Tag(e) überzogen", $zuViel->fehler());

        // Zwei Wochen gehen genau auf
        $this->assertSame(200, $this->beantrage(['start_date' => $this->tag(20, 1), 'end_date' => $this->tag(21, 5)])->status);
    }

    public function testFolgejahrImMinusOhneZutunDesAntragsBlockiertNicht(): void
    {
        $folgejahr = $this->folgejahrGebucht();
        // Folgejahr schon ohne den Antrag überzogen, der Übertrag ist von Hand gesetzt: der Antrag ändert dort nichts
        $this->db->prepare("UPDATE leave_allowances SET carry_over = 0 WHERE year = ?")->execute([$folgejahr]);

        $this->assertSame(200, $this->beantrage(['start_date' => $this->tag(20, 1), 'end_date' => $this->tag(22, 5)])->status);
    }

    public function testGenehmigungWarntVorUeberzogenemFolgejahr(): void
    {
        $folgejahr = $this->folgejahrGebucht();
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days, requested_by)
            VALUES ('ma-1', 'vacation', ?, ?, 'requested', 15, 'ma-1')")->execute([$this->tag(20, 1), $this->tag(22, 5)]);
        $id = (int)$this->db->lastInsertId();

        $antwort = $this->admin('approve', ['id' => $id]);

        $this->assertSame(200, $antwort->status);
        $warnung = $antwort->nutzdaten()['allowance_warning'];
        $this->assertSame([$folgejahr], array_keys($warnung['years']));
        $this->assertStringContainsString("Die Genehmigung verringert den Übertrag nach $folgejahr: Das Urlaubskonto $folgejahr ist damit um 5,0 Tag(e) überzogen", $warnung['message']);
    }

    public function testAntragUeberDenJahreswechselZaehltSeinenErstenTeilImÜbertrag(): void
    {
        // 28.12. bis 05.01.: der Teil im alten Jahr verbraucht genau dessen Rest, das Folgejahr ist schon voll gebucht
        $folgejahr = $this->year + 1;
        $antrag = ['employee_id' => 'ma-1', 'start_date' => "{$this->year}-12-28", 'end_date' => "$folgejahr-01-05"];
        $antrag['days'] = (new \ValidationService($this->db))->calculateWorkdays($antrag['start_date'], $antrag['end_date'], false, false, 'ma-1');
        $teile = (new \LeaveAllowanceService($this->db))->daysPerYear($antrag);
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES ('ma-1', 'vacation', ?, 30), ('ma-1', 'vacation', ?, 30)")
            ->execute([$this->year, $folgejahr]);
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days, requested_by)
            VALUES ('ma-1', 'vacation', ?, ?, 'approved', ?, 'ma-1'), ('ma-1', 'vacation', ?, ?, 'approved', 30, 'ma-1')")
            ->execute(["{$this->year}-06-01", "{$this->year}-07-31", 30 - $teile[$this->year], "$folgejahr-06-01", "$folgejahr-07-12"]);
        $this->setting('leave', 'auto_approve', '1');

        $antwort = $this->beantrage(['start_date' => $antrag['start_date'], 'end_date' => $antrag['end_date']]);

        // Ohne den Teil im alten Jahr sähe das Folgejahr noch dessen Rest als Übertrag
        $this->assertSame(400, $antwort->status);
        $this->assertStringContainsString((string)$folgejahr, $antwort->fehler());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM absences WHERE start_date = '{$antrag['start_date']}'")->fetchColumn());

        // Die Genehmigungswarnung rechnet genauso
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days, requested_by)
            VALUES ('ma-1', 'vacation', ?, ?, 'requested', ?, 'ma-1')")->execute([$antrag['start_date'], $antrag['end_date'], $antrag['days']]);
        $warnung = $this->admin('approve', ['id' => (int)$this->db->lastInsertId()])->nutzdaten()['allowance_warning'];
        $this->assertEquals([$folgejahr => -$teile[$folgejahr]], $warnung['years']);
    }

    public function testEntscheidungNurUeberOffeneAntraege(): void
    {
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days, requested_by)
            VALUES ('ma-1', 'vacation', ?, ?, 'requested', 1, 'ma-1')")->execute([$this->tag(20, 2), $this->tag(20, 2)]);
        $id = (int)$this->db->lastInsertId();

        $this->assertSame(200, $this->admin('approve', ['id' => $id])->status);
        $this->assertSame(409, $this->admin('approve', ['id' => $id])->status);
        $this->assertSame(409, $this->admin('reject', ['id' => $id], ['reason' => 'zu spät'])->status);
        $this->assertSame('approved', $this->db->query("SELECT status FROM absences WHERE id = $id")->fetchColumn());
        $this->assertSame(404, $this->admin('approve', ['id' => 99999])->status);
        $this->assertSame(404, $this->admin('reject', ['id' => 99999])->status);
    }
}
