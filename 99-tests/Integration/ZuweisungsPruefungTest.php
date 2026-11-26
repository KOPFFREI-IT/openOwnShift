<?php
/**
 * Regeln einer Zuweisung im Backend (Team und Leitung): gesperrt geht nie,
 * harte Regeln mit Ausnahme nur ausdrücklich (protokolliert), weiche sind
 * Hinweise. AssignmentCheck und AssignmentsController.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class ZuweisungsPruefungTest extends TestCase
{
    // KW 20/2026: Montag 11.05., Dienstag 12.05.
    private const MO = '2026-05-11';
    private const DI = '2026-05-12';
    private string $bereich;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $this->bereich = $this->createBereich('Station')['id'];
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, work_days, work_days_strict, active)
            VALUES ('ma-1', 'Mia', 40, '1,2,3,4,5', 1, 1)");
        $this->db->exec("INSERT INTO employee_areas (employee_id, area_id) VALUES ('ma-1', '{$this->bereich}')");
    }

    private function schicht(int $wochentag, string $von, string $bis, string $name = 'Dienst'): string
    {
        $this->db->prepare("INSERT INTO shifts (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff)
            VALUES (2026, 20, ?, ?, ?, ?, ?, 8, 2)")->execute([$wochentag, $this->bereich, $name, $von, $bis]);
        return (string)$this->db->lastInsertId();
    }

    private function pruefe(string $schicht, string $datum): array
    {
        return (new \AssignmentCheck($this->db))->check('ma-1', $schicht, $datum);
    }

    private function zuweisen(string $schicht, string $datum, bool $alsLead = false, bool $exception = false): ControllerAntwort
    {
        $c = new class($this->db) extends \AssignmentsController { use EingabeSetzen; };
        $c->setInput(['year' => 2026, 'week' => 20, 'shift_id' => $schicht, 'date' => $datum, 'exception' => $exception]
            + ($alsLead ? ['employee_id' => 'ma-1'] : ['employee_id' => 'ma-1']));
        return $this->antwort(fn() => $alsLead ? $c->addLead() : $c->add());
    }

    public function testOhneRegelnErlaubt(): void
    {
        $this->assertSame(['blocked' => [], 'exception' => [], 'soft' => [], 'hard' => []], $this->pruefe($this->schicht(1, '08:00', '16:00'), self::MO));
    }

    public function testVertraglicherArbeitstagHartOderWeich(): void
    {
        $samstag = $this->schicht(6, '08:00', '16:00');
        $this->assertSame(['Arbeitet nicht Samstags'], $this->pruefe($samstag, '2026-05-16')['exception']);

        $this->db->exec("UPDATE employees SET work_days_strict = 0");
        $ergebnis = $this->pruefe($samstag, '2026-05-16');
        $this->assertSame([], $ergebnis['hard']);
        $this->assertSame(['Arbeitet nicht Samstags'], $ergebnis['soft']);
    }

    public function testHarteVerfuegbarkeitsregelSperrtAuchDieLeitung(): void
    {
        $this->db->exec("INSERT INTO availability_rules (employee_id, kind, weekdays, start_time, end_time, strictness, only_available, active)
            VALUES ('ma-1', 'time_window', '1', '14:00', '20:00', 'hard', 0, 1)");
        $schicht = $this->schicht(1, '08:00', '16:00');

        $antwort = $this->zuweisen($schicht, self::MO, alsLead: true);
        $this->assertSame(409, $antwort->status);
        $this->assertStringContainsString('Verfügbarkeitsregel Montag: 14:00 - 20:00 Uhr', $antwort->fehler());
        $this->assertSame(409, $this->zuweisen($schicht, self::MO)->status);
    }

    public function testZeitkonfliktAuchUeberMitternacht(): void
    {
        $nacht = $this->schicht(1, '22:00', '06:00', 'Nacht');
        $frueh = $this->schicht(2, '05:00', '13:00', 'Früh');
        $this->assertSame(200, $this->zuweisen($nacht, self::MO)->status);

        $antwort = $this->zuweisen($frueh, self::DI, alsLead: true);
        $this->assertSame(409, $antwort->status);
        $this->assertStringContainsString('Zeitkonflikt mit „Station - Nacht“ am 11.05.', $antwort->fehler());
    }

    public function testFeiertagUndAbwesenheit(): void
    {
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-05-14', 'Himmelfahrt', 1)");
        $this->db->exec("UPDATE employees SET works_holidays = 0, works_holidays_strict = 1");
        $donnerstag = $this->schicht(4, '08:00', '16:00');
        $this->assertSame(['Arbeitet nicht an Feiertagen (Himmelfahrt)'], $this->pruefe($donnerstag, '2026-05-14')['exception']);

        $this->db->exec("INSERT INTO absences (employee_id, type_id, start_date, end_date, status) VALUES ('ma-1', 'sick', '2026-05-11', '2026-05-11', 'approved')");
        $this->assertSame(409, $this->zuweisen($this->schicht(1, '08:00', '16:00'), self::MO)->status);
    }

    public function testHalberFeiertagGiltNurFuerSchichtenAbMittag(): void
    {
        // 14.05.2026 as a half public holiday (like 24.12.): mornings are ordinary work
        $this->db->exec("INSERT INTO public_holidays (date, name, active, half_day) VALUES ('2026-05-14', 'Halber Tag', 1, 1)");
        $this->db->exec("UPDATE employees SET works_holidays = 0, works_holidays_strict = 1");

        $this->assertSame([], $this->pruefe($this->schicht(4, '08:00', '14:00', 'Früh'), '2026-05-14')['hard']);
        $this->assertSame(['Arbeitet nicht an Feiertagen (Halber Tag)'], $this->pruefe($this->schicht(4, '12:00', '20:00', 'Spät'), '2026-05-14')['exception']);
    }

    public function testHalberFeiertagBeginntZurEingestelltenUhrzeit(): void
    {
        $this->db->exec("INSERT INTO public_holidays (date, name, active, half_day) VALUES ('2026-05-14', 'Halber Tag', 1, 1)");
        $this->db->exec("UPDATE employees SET works_holidays = 0, works_holidays_strict = 1");
        \Settings::save($this->db, 'shifts', ['half_holiday_free_from' => '14:00']);

        $this->assertSame([], $this->pruefe($this->schicht(4, '12:00', '18:00', 'Mittag'), '2026-05-14')['exception']);
        $this->assertSame(['Arbeitet nicht an Feiertagen (Halber Tag)'], $this->pruefe($this->schicht(4, '14:00', '20:00', 'Spät'), '2026-05-14')['exception']);
    }

    public function testInaktiveMitarbeiterNicht(): void
    {
        $this->db->exec("UPDATE employees SET active = 0");
        $this->assertSame(['Mitarbeiter ist nicht aktiv'], $this->pruefe($this->schicht(1, '08:00', '16:00'), self::MO)['blocked']);
    }

    public function testAusnahmeNurAusdruecklichUndProtokolliert(): void
    {
        $samstag = $this->schicht(6, '08:00', '16:00');

        $antwort = $this->zuweisen($samstag, '2026-05-16');
        $this->assertSame(409, $antwort->status);
        $this->assertSame('exception_possible', $antwort->code());

        $this->assertSame(200, $this->zuweisen($samstag, '2026-05-16', exception: true)->status);
        $protokoll = $this->db->query("SELECT new_data FROM audit_log WHERE action = 'assignment_exception'")->fetchColumn();
        $this->assertStringContainsString('Arbeitet nicht Samstags', (string)$protokoll);
    }

    public function testDatumMussDerTagDerSchichtSein(): void
    {
        $montag = $this->schicht(1, '08:00', '16:00');
        $this->assertSame(400, $this->zuweisen($montag, '2026-05-12')->status, 'Dienstag für eine Montagsschicht');
        $this->assertSame(400, $this->zuweisen($montag, '2026-13-45', true)->status);
        $this->assertSame(200, $this->zuweisen($montag, self::MO)->status);
    }

    public function testZeitumstellungVerschiebtDasSchichtendeNicht(): void
    {
        // KW 13/2027: Sa 27.03. Nacht bis So 06:00, So 28.03. (Sommerzeit) ab 06:00
        $this->db->exec("UPDATE employees SET work_days_strict = 0 WHERE id = 'ma-1'");
        $this->db->prepare("INSERT INTO shifts (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff) VALUES (2027, 13, 6, ?, 'Nacht', '22:00', '06:00', 8, 1)")->execute([$this->bereich]);
        $nacht = (string)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO shifts (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff) VALUES (2027, 13, 7, ?, 'Früh', '06:00', '14:00', 8, 1)")->execute([$this->bereich]);
        $frueh = (string)$this->db->lastInsertId();
        $this->createZuweisung(2027, 13, 'ma-1', $nacht, '2027-03-27');

        $this->assertSame([], $this->pruefe($frueh, '2027-03-28')['blocked']);
    }

    public function testGesperrtesLaesstSichNichtAlsAusnahmeUebergehen(): void
    {
        $this->db->exec("INSERT INTO absences (employee_id, type_id, start_date, end_date, status) VALUES ('ma-1', 'sick', '2026-05-11', '2026-05-11', 'approved')");
        $antwort = $this->zuweisen($this->schicht(1, '08:00', '16:00'), self::MO, exception: true);
        $this->assertSame(409, $antwort->status);
        $this->assertSame('conflict', $antwort->code());
    }

    public function testTeamUndLeitungDerselbenSchichtSchliessenSichAus(): void
    {
        $schicht = $this->schicht(1, '08:00', '16:00');
        $this->assertSame(200, $this->zuweisen($schicht, self::MO)->status);

        $alsLeitung = $this->zuweisen($schicht, self::MO, alsLead: true);
        $this->assertSame(409, $alsLeitung->status);
        $this->assertStringContainsString('schon im Team', $alsLeitung->fehler());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM assignments WHERE as_lead = 1")->fetchColumn());

        // Umgekehrt: erst Leitung, dann Team
        $andere = $this->schicht(2, '08:00', '16:00');
        $this->assertSame(200, $this->zuweisen($andere, self::DI, alsLead: true)->status);
        $imTeam = $this->zuweisen($andere, self::DI);
        $this->assertSame(409, $imTeam->status);
        $this->assertStringContainsString('Leitet diese Schicht', $imTeam->fehler());

        // Die erneute Prüfung bestehender Einsätze (ohne Rolle) meldet nichts
        $this->assertSame([], $this->pruefe($andere, self::DI)['blocked']);
    }
}
