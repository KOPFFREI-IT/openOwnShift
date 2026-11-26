<?php
/**
 * Integration Tests für den ReportService
 *
 * Testet die gemeinsame Berechnungslogik von Admin-Monatsbericht und
 * Employee-Monatsstatistik:
 * - Abwesenheitsstunden auf Basis Arbeitstage (nicht Kalendertage)
 * - Feiertag in Abwesenheit wird nicht doppelt abgezogen
 * - ISO-Wochen-Aufzählung bricht nicht am Jahreswechsel
 * - Netto-Stunden (Pausenabzug)
 * - Team+Lead-Dedupe
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;
use PDO;

class BerichteServiceTest extends TestCase
{
    private \ReportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new \ReportService($this->db);
    }

    private function createMa(array $overrides = []): string
    {
        $defaults = [
            'id' => 'ma-bs-' . uniqid(),
            'name' => 'Bericht MA',
            'weekly_hours' => 40,
            'work_days' => null,
        ];
        $data = array_merge($defaults, $overrides);
        $stmt = $this->db->prepare("
            INSERT INTO employees (id, name, weekly_hours, work_days, active)
            VALUES (?, ?, ?, ?, 1)
        ");
        $stmt->execute([$data['id'], $data['name'], $data['weekly_hours'], $data['work_days']]);
        return $data['id'];
    }

    // ==========================================
    // Wochenstunden
    // ==========================================

    public function testWochenstundenBehaltenNachkommastellen(): void
    {
        // 27,75 h Teilzeit: die Spalte stunden (INTEGER-Affinität) speichert sie verlustfrei
        $id = $this->createMa(['weekly_hours' => 27.75]);
        $ma = $this->db->query("SELECT * FROM employees WHERE id = '$id'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertEquals(27.75, $this->service->getWeeklyHours($ma));
    }

    // ==========================================
    // Abwesenheitstage = Arbeitstage
    // ==========================================

    public function testUrlaubswocheZaehltArbeitstageStattKalendertage(): void
    {
        $maId = $this->createMa();
        // Mo 2026-08-10 bis So 2026-08-16 (7 Kalendertage, 5 Arbeitstage)
        $abw = [
            'employee_id' => $maId,
            'start_date' => '2026-08-10',
            'end_date' => '2026-08-16',
        ];
        $tage = $this->service->absenceDaysInPeriod($abw, '2026-08-01', '2026-08-31');
        $this->assertEquals(5.0, $tage, 'Mo-So Urlaub = 5 Arbeitstage, nicht 7 Kalendertage');
    }

    public function testMonatsClampRechnetAnteilig(): void
    {
        $maId = $this->createMa();
        // Urlaub Mi 2026-07-29 bis Di 2026-08-04 - im August liegen Sa/So dazwischen
        $abw = [
            'employee_id' => $maId,
            'start_date' => '2026-07-29',
            'end_date' => '2026-08-04',
        ];
        // August-Anteil: 01.08. (Sa) + 02.08. (So) + 03.08. (Mo) + 04.08. (Di) = 2 Arbeitstage
        $tage = $this->service->absenceDaysInPeriod($abw, '2026-08-01', '2026-08-31');
        $this->assertEquals(2.0, $tage);

        // Juli-Anteil: 29.07. (Mi), 30.07. (Do), 31.07. (Fr) = 3 Arbeitstage
        $tage = $this->service->absenceDaysInPeriod($abw, '2026-07-01', '2026-07-31');
        $this->assertEquals(3.0, $tage);
    }

    // ==========================================
    // Kein Feiertags-Doppelabzug
    // ==========================================

    public function testFeiertagInUrlaubswocheZaehltNichtAlsAbwesenheitstag(): void
    {
        $maId = $this->createMa();
        // Feiertag am Mi 2026-08-12
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-08-12', 'Testfeiertag', 1)");

        $abw = [
            'employee_id' => $maId,
            'start_date' => '2026-08-10',
            'end_date' => '2026-08-14',
        ];
        // Mo-Fr = 5 Arbeitstage, minus Feiertag Mi = 4
        // -> der Feiertag wird nur über den Feiertagsabzug berücksichtigt,
        //    nicht zusätzlich als Abwesenheitstag (kein Doppelabzug)
        $tage = $this->service->absenceDaysInPeriod($abw, '2026-08-01', '2026-08-31');
        $this->assertEquals(4.0, $tage);
    }

    public function testFeiertagsListeNurWennSollReduzierenAktiv(): void
    {
        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-08-12', 'Testfeiertag', 1)");

        // Default: holidays_reduce_target = 0 -> keine Feiertage
        $this->assertEquals([], $this->service->getTargetReducingHolidays('2026-08-01', '2026-08-31'));

        // Aktiviert -> Feiertag wird gefunden
        $this->setting('shifts', 'holidays_reduce_target', '1');
        $this->assertEquals(['2026-08-12' => 1.0], $this->service->getTargetReducingHolidays('2026-08-01', '2026-08-31'));
    }

    // ==========================================
    // Feiertage pro MA-Arbeitstag + halbe Feiertage
    // ==========================================

    public function testFeiertageMitGewichtHalberFeiertag(): void
    {
        $this->ohneFeiertage();
        $this->setting('shifts', 'holidays_reduce_target', '1');
        // Ganzer Feiertag Mi 2026-08-12, halber Feiertag Do 2026-12-24 (wiederkehrend)
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-08-12', 'Ganz', 1)");
        $this->db->exec("INSERT INTO public_holidays (date, name, half_day, recurring, active) VALUES ('2024-12-24', 'Heiligabend', 1, 1, 1)");

        $august = $this->service->getTargetReducingHolidays('2026-08-01', '2026-08-31');
        $this->assertEquals(['2026-08-12' => 1.0], $august);

        $dezember = $this->service->getTargetReducingHolidays('2026-12-01', '2026-12-31');
        $this->assertEquals(0.5, $dezember['2026-12-24'] ?? null, 'Halber Feiertag zählt 0.5');
    }

    public function testFeiertagAnSamstagZaehltNurFuerSamstagsArbeiter(): void
    {
        $this->setting('shifts', 'holidays_reduce_target', '1');
        // Sa 2026-08-15 (z.B. Mariä Himmelfahrt) + Mi 2026-08-12
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-08-15', 'Samstag-Feiertag', 1)");
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-08-12', 'Mittwoch-Feiertag', 1)");

        $feiertage = $this->service->getTargetReducingHolidays('2026-08-01', '2026-08-31');

        // Standard-MA (Mo-Fr): nur der Mittwochs-Feiertag zählt
        $standard = ['work_days' => null, 'work_days_strict' => 0];
        $this->assertEquals(1.0, $this->service->countHolidaysForEmployee($feiertage, $standard));

        // MA mit harten Arbeitstagen Do-Sa: nur der Samstags-Feiertag zählt
        $samstagsMa = ['work_days' => '4,5,6', 'work_days_strict' => 1];
        $this->assertEquals(1.0, $this->service->countHolidaysForEmployee($feiertage, $samstagsMa));

        // MA mit harten Arbeitstagen Mo-Mi: nur der Mittwochs-Feiertag zählt
        $moMiMa = ['work_days' => '1,2,3', 'work_days_strict' => 1];
        $this->assertEquals(1.0, $this->service->countHolidaysForEmployee($feiertage, $moMiMa));

        // MA Mo+Di: keiner der Feiertage fällt auf seine Arbeitstage
        $moDiMa = ['work_days' => '1,2', 'work_days_strict' => 1];
        $this->assertEquals(0.0, $this->service->countHolidaysForEmployee($feiertage, $moDiMa));
    }

    // ==========================================
    // ISO-Wochen am Jahreswechsel
    // ==========================================

    public function testIsoWochenDezemberMitKw1DesFolgejahres(): void
    {
        // Dezember 2025: 29.-31.12.2025 liegen in ISO-KW 1/2026
        $wochen = $this->service->getIsoWeeksInPeriod('2025-12-01', '2025-12-31');

        $keys = array_map(fn($w) => $w['year'] . '-' . $w['week'], $wochen);
        $this->assertContains('2025-49', $keys);
        $this->assertContains('2025-52', $keys);
        $this->assertContains('2026-1', $keys, 'KW 1 des Folgejahres muss enthalten sein');
    }

    public function testIsoWochenJanuarMitKwDesVorjahres(): void
    {
        // Januar 2027: 01.01.-03.01.2027 liegen in ISO-KW 53/2026
        $wochen = $this->service->getIsoWeeksInPeriod('2027-01-01', '2027-01-31');

        $keys = array_map(fn($w) => $w['year'] . '-' . $w['week'], $wochen);
        $this->assertContains('2026-53', $keys, 'KW 53 des Vorjahres muss enthalten sein');
        $this->assertContains('2027-1', $keys);
        $this->assertContains('2027-4', $keys);
    }

    public function testWochenschichtenWerdenUeberJahresgrenzeGefunden(): void
    {
        // Schicht in KW 1/2026 (= Ende Dezember 2025)
        $areaId = $this->createBereich()['id'];
        $stmt = $this->db->prepare("
            INSERT INTO shifts (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff)
            VALUES (2026, 1, 3, ?, 'Silvesterschicht', '08:00', '16:00', 8.0, 2)
        ");
        $stmt->execute([$areaId]);

        $wochen = $this->service->getIsoWeeksInPeriod('2025-12-01', '2025-12-31');
        $schichten = $this->service->loadShiftsForWeeks($wochen);

        // Mittwoch KW 1/2026 = 2025-12-31 -> liegt im Dezember 2025
        $gefunden = array_filter($schichten, fn($s) => $s['name'] === 'Silvesterschicht');
        $this->assertCount(1, $gefunden,
            'Schicht am 31.12. (ISO-KW 1 des Folgejahres) muss im Dezember-Bericht auftauchen');
    }

    // ==========================================
    // Netto-Stunden (Pausen)
    // ==========================================

    public function testNettoStundenZiehenPausenAb(): void
    {
        $areaId = $this->createBereich()['id'];
        $stmt = $this->db->prepare("
            INSERT INTO shifts (year, week, weekday, area_id, name, start_time, end_time, hours, required_staff)
            VALUES (2026, 30, 1, ?, 'Pausenschicht', '08:00', '16:30', 8.5, 1)
        ");
        $stmt->execute([$areaId]);
        $wsId = (int)$this->db->lastInsertId();

        // 30 Minuten Pause
        $this->db->prepare("INSERT INTO shift_breaks (shift_id, start_time, end_time) VALUES (?, '12:00', '12:30')")
            ->execute([$wsId]);

        $pausenMap = $this->service->getBreakHoursMap([$wsId]);
        $this->assertEquals(0.5, $pausenMap[$wsId]);
        $this->assertEquals(8.0, $this->service->netHours(8.5, $wsId, $pausenMap));
        // Schicht ohne Pausen bleibt brutto
        $this->assertEquals(8.5, $this->service->netHours(8.5, 99999, $pausenMap));
    }

    // ==========================================
    // Soll im Zeitraum (Monatsbericht, Mitarbeiterportal, Planung)
    // ==========================================

    public function testWochenSollZiehtFeiertagUndAbwesenheitAb(): void
    {
        $this->ohneFeiertage();
        $this->setting('shifts', 'holidays_reduce_target', '1');
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-11-04', 'Testfeiertag', 1)"); // Mittwoch
        $ma = $this->createMa(['weekly_hours' => 40]);
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES (?, 'sick', '2026-11-03', '2026-11-04', 'approved', 1)")
            ->execute([$ma]);

        $soll = $this->service->targetsForAllEmployees('2026-11-02', '2026-11-08')[$ma];

        // Dienstag krank (8 h); der Mittwoch ist Feiertag und zählt nicht doppelt
        $this->assertEqualsWithDelta(
            ['contract_hours' => 40.0, 'working_day_count' => 5, 'hours_per_day' => 8.0, 'absence_hours' => 8.0, 'absence_days' => 1.0,
                'holiday_hours' => 8.0, 'holiday_days' => 1.0, 'target' => 24.0],
            $soll,
            0.001
        );
    }

    public function testWochenSollMitHartenArbeitstagen(): void
    {
        $this->ohneFeiertage();
        $this->setting('shifts', 'holidays_reduce_target', '1');
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-11-06', 'Freitagsfeiertag', 1)");
        $ma = $this->createMa(['weekly_hours' => 24, 'work_days' => '1,2,3']);
        $this->db->prepare("UPDATE employees SET work_days_strict = 1 WHERE id = ?")->execute([$ma]);

        $soll = $this->service->targetsForAllEmployees('2026-11-02', '2026-11-08')[$ma];

        // Der Freitag ist kein Arbeitstag: kein Abzug, volles Soll von 24 h
        $this->assertEqualsWithDelta(24.0, $soll['target'], 0.001);
        $this->assertEqualsWithDelta(0.0, $soll['holiday_hours'], 0.001);
    }

    public function testAbgelehnteAbwesenheitReduziertDasSollNicht(): void
    {
        $ma = $this->createMa(['weekly_hours' => 40]);
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES (?, 'vacation', '2026-11-02', '2026-11-06', 'rejected', 5)")
            ->execute([$ma]);

        $this->assertEqualsWithDelta(40.0, $this->service->targetsForAllEmployees('2026-11-02', '2026-11-08')[$ma]['target'], 0.001);
    }

    public function testVolleFlexibilitaetZiehtFuerEineAbwesenheitswocheDieWochenstundenAb(): void
    {
        // Standard für neue Mitarbeiter: alle sieben Tage als feste Arbeitstage
        $this->ohneFeiertage();
        $ma = $this->createMa(['weekly_hours' => 40, 'work_days' => '1,2,3,4,5,6,7']);
        $this->db->prepare("UPDATE employees SET work_days_strict = 1 WHERE id = ?")->execute([$ma]);
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status) VALUES (?, 'vacation', '2026-11-02', '2026-11-08', 'approved')")
            ->execute([$ma]);

        $soll = $this->service->targetsForAllEmployees('2026-11-02', '2026-11-08')[$ma];

        $this->assertEqualsWithDelta(40.0, $soll['absence_hours'], 0.001);
        $this->assertEqualsWithDelta(0.0, $soll['target'], 0.001);
    }

    public function testVolleFlexibilitaetMitFeiertagAmWochenende(): void
    {
        // Ein Feiertag am Sonntag fällt bei der 5-Tage-Woche nicht auf einen Arbeitstag
        $this->ohneFeiertage();
        $this->setting('shifts', 'holidays_reduce_target', '1');
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2026-11-08', 'Sonntagsfeiertag', 1)");
        $ma = $this->createMa(['weekly_hours' => 40, 'work_days' => '1,2,3,4,5,6,7']);
        $this->db->prepare("UPDATE employees SET work_days_strict = 1 WHERE id = ?")->execute([$ma]);

        $this->assertEqualsWithDelta(40.0, $this->service->targetsForAllEmployees('2026-11-02', '2026-11-08')[$ma]['target'], 0.001);
    }
}
