<?php
/**
 * Unit Tests für ValidationService
 * 
 * Testet:
 * - Verfügbarkeitsprüfung
 * - Konflikt-Erkennung (Schichten, Abwesenheiten)
 * - Arbeitstage-Berechnung
 * - Wochenend-/Feiertags-Erkennung
 */

declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;
use ValidationService;
use PDO;

// Service laden

class ValidationServiceTest extends TestCase
{
    private ValidationService $validationService;
    
    protected function setUp(): void
    {
        parent::setUp();
        $this->validationService = new ValidationService($this->db);
    }
    
    // ==========================================
    // calculateWorkdays Tests
    // ==========================================
    
    public function testCalculateWorkdaysForFullWeek(): void
    {
        // Mo-Fr = 5 Arbeitstage
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-12');
        $this->assertEquals(5.0, $result);
    }
    
    public function testCalculateWorkdaysExcludesWeekend(): void
    {
        // Mo-So = 5 Arbeitstage (nur Mo-Fr zählen)
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14');
        $this->assertEquals(5.0, $result);
    }
    
    public function testCalculateWorkdaysTwoWeeks(): void
    {
        // 2 Wochen Mo-Fr = 10 Arbeitstage
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-21');
        $this->assertEquals(10.0, $result);
    }
    
    public function testCalculateWorkdaysSingleDay(): void
    {
        // Ein einzelner Werktag
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-08');
        $this->assertEquals(1.0, $result);
    }
    
    public function testCalculateWorkdaysSingleWeekendDay(): void
    {
        // Ein einzelner Wochenend-Tag
        $result = $this->validationService->calculateWorkdays('2024-01-06', '2024-01-06');
        $this->assertEquals(0.0, $result);
    }
    
    public function testCalculateWorkdaysWithHalfDayStart(): void
    {
        // 5 Arbeitstage minus halber Tag am Anfang = 4.5
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-12', true, false);
        $this->assertEquals(4.5, $result);
    }
    
    public function testCalculateWorkdaysWithHalfDayEnd(): void
    {
        // 5 Arbeitstage minus halber Tag am Ende = 4.5
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-12', false, true);
        $this->assertEquals(4.5, $result);
    }
    
    public function testCalculateWorkdaysWithBothHalfDays(): void
    {
        // 5 Arbeitstage minus halber Tag Start und Ende = 4.0
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-12', true, true);
        $this->assertEquals(4.0, $result);
    }
    
    // ==========================================
    // checkAvailability Tests
    // ==========================================
    
    public function testCheckAvailabilityNoConflicts(): void
    {
        $ma = $this->createMitarbeiter('Max Mustermann');
        
        $result = $this->validationService->checkAvailability(
            $ma['id'],
            '2024-01-08',
            '2024-01-12'
        );
        
        $this->assertTrue($result['available']);
        $this->assertEmpty($result['conflicts']);
    }
    
    public function testCheckAvailabilityWithAbwesenheitKonflikt(): void
    {
        $ma = $this->createMitarbeiter('Max Mustermann');
        
        // Genehmigte Abwesenheit eintragen
        $stmt = $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, status)
            VALUES (?, 'vacation', '2024-01-10', '2024-01-15', 'approved')
        ");
        $stmt->execute([$ma['id']]);
        
        // Prüfe Zeitraum der die Abwesenheit überlappt
        $result = $this->validationService->checkAvailability(
            $ma['id'],
            '2024-01-08',
            '2024-01-12'
        );
        
        $this->assertFalse($result['available']);
        $this->assertNotEmpty($result['conflicts']);
        
        // Finde den blockierenden Konflikt
        $blockierendeKonflikte = array_filter($result['conflicts'], fn($k) => $k['blocking']);
        $this->assertNotEmpty($blockierendeKonflikte);
    }
    
    public function testCheckAvailabilityPendingAbwesenheitNoConflict(): void
    {
        $ma = $this->createMitarbeiter('Max Mustermann');
        
        // Nicht-genehmigte Abwesenheit (pending) sollte keinen Konflikt erzeugen
        $stmt = $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, status)
            VALUES (?, 'vacation', '2024-01-10', '2024-01-15', 'requested')
        ");
        $stmt->execute([$ma['id']]);
        
        $result = $this->validationService->checkAvailability(
            $ma['id'],
            '2024-01-08',
            '2024-01-12'
        );
        
        // Pending Abwesenheit sollte nicht blockieren
        $this->assertTrue($result['available']);
    }
    
    // ==========================================
    // calculateWorkdays mit individuellen MA-Arbeitstagen
    // ==========================================
    
    /**
     * Helper: Erstellt einen MA mit bestimmten Arbeitstagen
     */
    private function createMaWithArbeitstage(string $name, string $work_days): string
    {
        $maId = 'ma-workdays-' . uniqid();
        $stmt = $this->db->prepare("
            INSERT INTO employees (id, name, weekly_hours, work_days, work_days_strict)
            VALUES (?, ?, 40, ?, 1)
        ");
        $stmt->execute([$maId, $name, $work_days]);
        return $maId;
    }
    
    public function testCalculateWorkdays_MoMiDo_FullWeek(): void
    {
        // MA arbeitet nur Mo, Mi, Do
        // Woche 08.01.2024 (Mo) - 12.01.2024 (Fr)
        // Nur Mo (08), Mi (10), Do (11) = 3 Tage
        $maId = $this->createMaWithArbeitstage('Teilzeit MoMiDo', '1,3,4');
        
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-12', false, false, $maId);
        $this->assertEquals(3.0, $result, 'MA mit Mo/Mi/Do sollte für volle Woche 3 Tage bekommen');
    }
    
    public function testCalculateWorkdays_MoMiDo_TwoWeeks(): void
    {
        // MA arbeitet nur Mo, Mi, Do
        // 2 Wochen: 08.01 - 21.01.2024 (Mo-So + Mo-So)
        // 2 * 3 = 6 Tage
        $maId = $this->createMaWithArbeitstage('Teilzeit MoMiDo', '1,3,4');
        
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-21', false, false, $maId);
        $this->assertEquals(6.0, $result, 'MA mit Mo/Mi/Do sollte für 2 Wochen 6 Tage bekommen');
    }
    
    public function testCalculateWorkdays_NurMontag(): void
    {
        // MA arbeitet nur Montags
        // Woche 08.01 - 14.01.2024: Nur Mo (08) = 1 Tag
        $maId = $this->createMaWithArbeitstage('1-Tag-MA', '1');
        
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14', false, false, $maId);
        $this->assertEquals(1.0, $result, 'MA der nur Mo arbeitet sollte für volle Woche 1 Tag bekommen');
    }
    
    public function testCalculateWorkdays_AlleTage(): void
    {
        // Globale Berechnungstage auf alle 7 setzen (Gastro-Szenario)
        $this->setting('leave', 'counted_weekdays', '1,2,3,4,5,6,7');

        $maId = $this->createMaWithArbeitstage('7-Tage-MA', '1,2,3,4,5,6,7');
        
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14', false, false, $maId);
        $this->assertEquals(7.0, $result, 'MA der 7 Tage arbeitet sollte für volle Woche 7 Tage bekommen');
    }
    
    public function testCalculateWorkdays_WochenendeMitarbeiter(): void
    {
        // Globale Berechnungstage auf alle 7 setzen (Gastro-Szenario)
        $this->setting('leave', 'counted_weekdays', '1,2,3,4,5,6,7');

        $maId = $this->createMaWithArbeitstage('Wochenend-MA', '6,7');
        
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14', false, false, $maId);
        $this->assertEquals(2.0, $result, 'MA der nur Wochenende arbeitet sollte für volle Woche 2 Tage bekommen');
    }
    
    public function testCalculateWorkdays_NullEmployeeId_FallbackMoFr(): void
    {
        // Ohne MA-ID: Standard Mo-Fr Berechnung
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14', false, false, null);
        $this->assertEquals(5.0, $result, 'Ohne MA-ID sollte Standard Mo-Fr gelten');
    }
    
    public function testCalculateWorkdays_LeereArbeitstage_FallbackMoFr(): void
    {
        // MA mit leeren Arbeitstagen: Fallback auf Mo-Fr
        $maId = 'ma-empty-' . uniqid();
        $stmt = $this->db->prepare("
            INSERT INTO employees (id, name, weekly_hours, work_days)
            VALUES (?, 'Leere AT', 40, '')
        ");
        $stmt->execute([$maId]);
        
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14', false, false, $maId);
        $this->assertEquals(5.0, $result, 'MA mit leeren Arbeitstagen sollte Standard Mo-Fr bekommen');
    }
    
    public function testCalculateWorkdays_NichtExistenterMa_FallbackMoFr(): void
    {
        // Nicht existierender MA: Fallback auf Mo-Fr
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14', false, false, 'nicht-existent');
        $this->assertEquals(5.0, $result, 'Nicht existierender MA sollte Standard Mo-Fr bekommen');
    }
    
    public function testCalculateWorkdays_MoMiDo_MitHalbemTag(): void
    {
        // MA arbeitet Mo, Mi, Do - mit halbem Tag Start
        // Woche 08.01 - 12.01.2024: Mo(08), Mi(10), Do(11) = 3 - 0.5 = 2.5
        $maId = $this->createMaWithArbeitstage('Teilzeit Halb', '1,3,4');
        
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-12', true, false, $maId);
        $this->assertEquals(2.5, $result, 'MA mit Mo/Mi/Do + halber Tag Start = 2.5');
    }
    
    public function testCalculateWorkdays_MoMiDo_MitBeidenHalbenTagen(): void
    {
        // MA arbeitet Mo, Mi, Do. Zeitraum Mo(08)-Fr(12), beide Rand-Tage "halb".
        // Der "letzte Tag halb" liegt auf Fr(12) - kein Arbeitstag dieses MA,
        // also darf dafür KEIN halber Tag abgezogen werden. Nur der halbe Mo zählt:
        // Mo(0.5) + Mi(1) + Do(1) = 2.5.
        $maId = $this->createMaWithArbeitstage('Teilzeit Halb2', '1,3,4');

        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-12', true, true, $maId);
        $this->assertEquals(2.5, $result, 'Halber Tag auf Nicht-Arbeitstag (Fr) zählt nicht');
    }

    // --- Stunden-Basis (nurMaArbeitstage) für Wochenend-Arbeitsverträge ---

    public function testCalculateWorkdays_WochenendArbeiter_TageVsStundenBasis(): void
    {
        // MA arbeitet fest Mo, Di, Samstag. Globale Berechnungstage = Mo-Fr (Default).
        // Woche Mo(08.01) - So(14.01.2024), Samstag = 13.01.
        $maId = $this->createMaWithArbeitstage('WE-Arbeiter', '1,2,6');

        // Urlaubs-TAGE (Standard): Schnittmenge mit Mo-Fr -> nur Mo, Di = 2 Tage
        $tage = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14', false, false, $maId);
        $this->assertEquals(2.0, $tage, 'Urlaubstage: Samstag verbraucht keinen Urlaub (Mo-Fr-Basis)');

        // Abwesenheits-STUNDEN-Basis: tatsächliche Arbeitstage -> Mo, Di, Sa = 3 Tage
        $stundenTage = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14', false, false, $maId, true);
        $this->assertEquals(3.0, $stundenTage, 'Stunden-Basis: fester Samstag zählt als Arbeitstag');
    }

    public function testCalculateWorkdays_WochenendArbeiter_GanzeWocheVolleStunden(): void
    {
        // Prinzip: ganze Woche abwesend => volle Wochenstunden abgezogen.
        // Helper setzt stunden=40; MA Mo,Di,Sa (3 harte Tage) => 40/3 h pro Tag.
        $maId = $this->createMaWithArbeitstage('WE-Voll', '1,2,6');
        $ma = ['weekly_hours' => 40, 'work_days' => '1,2,6', 'work_days_strict' => 1];

        require_once API_PATH . '/services/ReportService.php';
        $berichteService = new \ReportService($this->db);
        $stundenProTag = $berichteService->getHoursPerDay($ma); // 40/3
        $stundenTage = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14', false, false, $maId, true); // 3

        $this->assertEqualsWithDelta(40.0, $stundenTage * $stundenProTag, 0.01,
            'Ganze Woche Abwesenheit = volle 40 Wochenstunden');
    }

    public function testCalculateWorkdays_NormalerMitarbeiter_StundenBasisUnveraendert(): void
    {
        // Normaler Mo-Fr-MA: Stunden-Basis darf nichts ändern (Schnittmenge = harte Tage).
        $maId = $this->createMaWithArbeitstage('Normal MoFr', '1,2,3,4,5');

        $tage = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14', false, false, $maId);
        $stundenTage = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14', false, false, $maId, true);

        $this->assertEquals(5.0, $tage, 'Normale Woche = 5 Urlaubstage');
        $this->assertEquals($tage, $stundenTage, 'Stunden-Basis identisch für Mo-Fr-MA');
    }
    
    public function testCalculateWorkdays_MoMiDo_MitFeiertag(): void
    {
        $maId = $this->createMaWithArbeitstage('Teilzeit Feiertag', '1,3,4');
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2024-01-10', 'Testfeiertag', 1)");
        
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-12', false, false, $maId);
        $this->assertEquals(2.0, $result, 'MA mit Mo/Mi/Do - Feiertag am Mi = 2 Tage');
    }
    
    public function testCalculateWorkdays_Vollzeit_MitFeiertag(): void
    {
        $this->db->exec("INSERT INTO public_holidays (date, name, active) VALUES ('2024-01-10', 'Testfeiertag', 1)");
        
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-12');
        $this->assertEquals(4.0, $result, 'Vollzeit Mo-Fr mit Feiertag am Mi = 4 Tage');
    }
    
    public function testCalculateWorkdays_HalberFeiertag(): void
    {
        // Halber Feiertag am Mittwoch (10.01.) -> nur 0.5 abgezogen statt 1.0
        $this->db->exec("INSERT INTO public_holidays (date, name, active, half_day) VALUES ('2024-01-10', 'Heiligabend-Test', 1, 1)");

        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-12');
        $this->assertEquals(4.5, $result, 'Mo-Fr mit halbem Feiertag am Mi = 4.5 Tage');
    }

    public function testCalculateWorkdays_HalberUndVollerFeiertag(): void
    {
        // Voller Feiertag Mi (10.01), halber Feiertag Do (11.01)
        $this->db->exec("INSERT INTO public_holidays (date, name, active, half_day) VALUES ('2024-01-10', 'Voller FT', 1, 0)");
        $this->db->exec("INSERT INTO public_holidays (date, name, active, half_day) VALUES ('2024-01-11', 'Halber FT', 1, 1)");

        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-12');
        $this->assertEquals(3.5, $result, 'Mo-Fr mit vollem FT am Mi + halbem FT am Do = 3.5');
    }

    public function testCalculateWorkdays_Weihnachten2026(): void
    {
        // 23.12.(Mi)-31.12.(Do) 2026 mit Feiertagen wie in Produktion
        $this->db->exec("INSERT INTO public_holidays (date, name, active, half_day, recurring) VALUES ('2025-12-24', 'Heiligabend', 1, 1, 1)");
        $this->db->exec("INSERT INTO public_holidays (date, name, active, half_day, recurring) VALUES ('2025-12-25', '1. Weihnachtstag', 1, 0, 1)");
        $this->db->exec("INSERT INTO public_holidays (date, name, active, half_day, recurring) VALUES ('2025-12-26', '2. Weihnachtstag', 1, 0, 1)");
        $this->db->exec("INSERT INTO public_holidays (date, name, active, half_day, recurring) VALUES ('2025-12-31', 'Silvester', 1, 1, 1)");

        // Mi(23)=1, Do(24)=0.5, Fr(25)=0, Sa(26)=WE, So(27)=WE, Mo(28)=1, Di(29)=1, Mi(30)=1, Do(31)=0.5 = 5.0
        $result = $this->validationService->calculateWorkdays('2026-12-23', '2026-12-31');
        $this->assertEquals(5.0, $result, 'Weihnachten 2026 mit halben Feiertagen = 5 Tage');
    }

    public function testCalculateWorkdays_DiDo_UrlaubGanzeWoche(): void
    {
        // MA arbeitet Di + Do -> Urlaub ganze Woche = 2 Tage nicht 5
        $maId = $this->createMaWithArbeitstage('DiDo MA', '2,4');
        
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-14', false, false, $maId);
        $this->assertEquals(2.0, $result, 'MA mit Di/Do der ganze Woche Urlaub nimmt = 2 Tage Abzug');
    }
    
    public function testCalculateWorkdays_MoFr_UrlaubMoBisMi(): void
    {
        // Standard Mo-Fr MA, Urlaub Mo-Mi = 3 Tage
        $maId = $this->createMaWithArbeitstage('Vollzeit', '1,2,3,4,5');
        
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-10', false, false, $maId);
        $this->assertEquals(3.0, $result, 'Mo-Fr MA mit Urlaub Mo-Mi = 3 Tage');
    }
    
    public function testCalculateWorkdays_MoMi_UrlaubDiDo(): void
    {
        // MA arbeitet Mo + Mi, nimmt Urlaub Di-Do -> nur Mi zählt = 1 Tag
        $maId = $this->createMaWithArbeitstage('MoMi MA', '1,3');
        
        // Di 09.01 - Do 11.01.2024
        $result = $this->validationService->calculateWorkdays('2024-01-09', '2024-01-11', false, false, $maId);
        $this->assertEquals(1.0, $result, 'MA mit Mo/Mi nimmt Di-Do Urlaub = nur 1 Tag (Mi) wird abgezogen');
    }
    
    public function testCalculateWorkdays_NurEinenTag_DerKeinArbeitstag(): void
    {
        // MA arbeitet Mo+Mi, nimmt Dienstag Urlaub -> 0 Tage
        $maId = $this->createMaWithArbeitstage('MoMi MA2', '1,3');
        
        // Di 09.01.2024
        $result = $this->validationService->calculateWorkdays('2024-01-09', '2024-01-09', false, false, $maId);
        $this->assertEquals(0.0, $result, 'MA mit Mo/Mi nimmt nur Di Urlaub = 0 Tage Abzug');
    }
    
    public function testCalculateWorkdays_EinzelnerArbeitstag(): void
    {
        // MA arbeitet Mo+Mi, nimmt Montag Urlaub -> 1 Tag
        $maId = $this->createMaWithArbeitstage('MoMi MA3', '1,3');
        
        // Mo 08.01.2024
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-08', false, false, $maId);
        $this->assertEquals(1.0, $result, 'MA mit Mo/Mi nimmt Mo Urlaub = 1 Tag');
    }
    
    public function testCalculateWorkdays_HalberTag_NichtArbeitstag(): void
    {
        // MA arbeitet nur Mo, nimmt Mo-Fr mit halbem Tag Start
        // Nur Mo zählt: 1 - 0.5 = 0.5
        $maId = $this->createMaWithArbeitstage('Nur-Mo', '1');
        
        $result = $this->validationService->calculateWorkdays('2024-01-08', '2024-01-12', true, false, $maId);
        $this->assertEquals(0.5, $result);
    }
    
    public function testCalculateWorkdays_HalberTag_GehtNichtUnterNull(): void
    {
        // MA arbeitet nur Sa, nimmt Sa mit halber Start + halber Ende
        // 1 - 0.5 - 0.5 = 0.0 (nicht negativ)
        $maId = $this->createMaWithArbeitstage('Sa-MA', '6');
        
        // Sa 06.01.2024
        $result = $this->validationService->calculateWorkdays('2024-01-06', '2024-01-06', true, true, $maId);
        $this->assertEquals(0.0, $result, 'Darf nicht unter 0 gehen');
    }
    
    // ==========================================
    // ISO-Wochentage (helpers/functions.php)
    // ==========================================

    public function testWochentageAusEingabe(): void
    {
        $this->assertSame([1, 3, 5], weekdays_from_input([5, '1', 3, 3]));
        $this->assertSame([2, 7], weekdays_from_input('7,2'));
        $this->assertSame([], weekdays_from_input([]));
        $this->assertNull(weekdays_from_input([0]));
        $this->assertNull(weekdays_from_input([8]));
        $this->assertNull(weekdays_from_input(['Montag']));
        $this->assertNull(weekdays_from_input([1.5]));
        $this->assertNull(weekdays_from_input([1.0]));
        $this->assertNull(weekdays_from_input([true]));
        $this->assertNull(weekdays_from_input(5));
    }

    public function testGespeicherteWochentageUndNamen(): void
    {
        $this->assertSame([1, 2, 6], weekdays_of('6,1,2,1'));
        $this->assertSame([], weekdays_of(''));
        $this->assertSame([], weekdays_of(null));
        $this->assertSame('Montag', weekday_name(1));
        $this->assertSame('Sonntag', weekday_name(7));
        $this->assertSame(7, iso_weekday('2026-11-22'));
    }
    
    // ==========================================
    // Edge Cases
    // ==========================================
    
    public function testCalculateWorkdaysWithEmptyDateRange(): void
    {
        // End-Datum vor Start-Datum sollte 0 ergeben
        $result = $this->validationService->calculateWorkdays('2024-01-12', '2024-01-08');
        $this->assertEquals(0.0, $result);
    }
    
    public function testCheckAvailabilityWithNonExistentMitarbeiter(): void
    {
        $result = $this->validationService->checkAvailability(
            'non-existent-id',
            '2024-01-08',
            '2024-01-12'
        );
        
        // Sollte keine Exception werfen, sondern leere Konflikte zurückgeben
        $this->assertTrue($result['available']);
        $this->assertEmpty($result['conflicts']);
    }
}
