<?php
/**
 * Integration Tests für Kontingent-Integrität
 *
 * Testet:
 * - A1: Der Übertrag folgt aus dem Resturlaub des Vorjahres, auch bei schon angelegten Kontingenten
 * - A2: Status-Guards im LeaveRequestService (Doppelklick, Ablehnen genehmigter Anträge)
 * - A3: Teilzeit-Anteiligkeit basiert auf echten Wochenstunden, individueller annual_leave_days gewinnt
 * - A4: Betriebsferien überspringen MA mit überlappender Abwesenheit; der Übertrag zählt BF-Tage
 * - A5: Löschen einer Abwesenheit gibt das Kontingent frei
 * - A6: Übertrag-Verfall in der Verfügbarkeits-Berechnung
 * - A8: Offene Anträge mindern den Übertrag
 * - A9: Überschneidungsprüfung erkennt storno_beantragt
 * - Verbrauch kommt aus den Abwesenheiten, gelöschte Altdaten aus dem Archiv
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;
use PDO;

class KontingentIntegritaetTest extends TestCase
{
    private \LeaveAllowanceService $service;

    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
        $this->service = new \LeaveAllowanceService($this->db);
    }

    // ==========================================
    // Helpers
    // ==========================================

    private function createMa(array $overrides = []): string
    {
        $defaults = [
            'id' => 'ma-ki-' . uniqid(),
            'name' => 'Test MA',
            'weekly_hours' => 40,
            'annual_leave_days' => null,
            'work_days' => '1,2,3,4,5',
            'active' => 1
        ];
        $data = array_merge($defaults, $overrides);

        $stmt = $this->db->prepare("
            INSERT INTO employees (id, name, weekly_hours, annual_leave_days, work_days, active)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $data['id'], $data['name'], $data['weekly_hours'],
            $data['annual_leave_days'], $data['work_days'], $data['active']
        ]);
        return $data['id'];
    }

    private function create(string $maId, int $jahr, array $overrides = []): int
    {
        $defaults = [
            'entitlement' => 30, 'carry_over' => null, 'carry_over_expires_on' => null,
            'entitlement_manual' => 0
        ];
        $d = array_merge($defaults, $overrides);
        $stmt = $this->db->prepare("
            INSERT INTO leave_allowances
            (employee_id, absence_type_id, year, entitlement, carry_over,
             carry_over_expires_on, entitlement_manual)
            VALUES (?, 'vacation', ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $maId, $jahr, $d['entitlement'], $d['carry_over'], $d['carry_over_expires_on'],
            $d['entitlement_manual']
        ]);
        return (int)$this->db->lastInsertId();
    }

    private function createAbwesenheit(string $maId, string $von, string $bis, string $status, float $tage, string $typ = 'vacation', ?int $bfId = null): int
    {
        $stmt = $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days, company_holiday_id)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$maId, $typ, $von, $bis, $status, $tage, $bfId]);
        return (int)$this->db->lastInsertId();
    }

    private function allowance(string $maId, int $jahr): ?array
    {
        $stmt = $this->db->prepare("
            SELECT * FROM leave_allowances
            WHERE employee_id = ? AND absence_type_id = 'vacation' AND year = ?
        ");
        $stmt->execute([$maId, $jahr]);
        $k = $stmt->fetch(PDO::FETCH_ASSOC);
        return $k ? $this->service->withUsage([$k])[0] : null;
    }

    // ==========================================
    // A3: Jahresanspruch-Berechnung
    // ==========================================

    public function testIndividuellerJahresurlaubGewinnt(): void
    {
        $maId = $this->createMa(['annual_leave_days' => 25, 'weekly_hours' => 20]);
        $stmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $stmt->execute([$maId]);
        $ma = $stmt->fetch(PDO::FETCH_ASSOC);

        // Individueller Wert wird NICHT nochmal anteilig gekürzt
        $this->assertEquals(25.0, $this->service->calculateEntitlement($ma));
    }

    public function testGeaenderterJahresurlaubWieBeimAnlegen(): void
    {
        $maId = $this->createMa(['annual_leave_days' => 25]);
        $jahr = (int)date('Y');
        $anspruch = fn() => (float)$this->db->query("SELECT entitlement FROM leave_allowances WHERE employee_id = '$maId' AND absence_type_id = 'vacation' AND year = $jahr")->fetchColumn();

        $this->service->updateEntitlement($maId, $jahr);
        $this->assertEquals(25.0, $anspruch());

        // 0 heißt wie beim Anlegen: Standard aus den Einstellungen
        $this->db->exec("UPDATE employees SET annual_leave_days = 0 WHERE id = '$maId'");
        $this->service->updateEntitlement($maId, $jahr);
        $this->assertEquals((float)\Settings::get($this->db, 'leave', 'default_annual_days'), $anspruch());

        // Von Hand angepasst bleibt
        $this->db->exec("UPDATE leave_allowances SET entitlement = 12, entitlement_manual = 1 WHERE employee_id = '$maId'");
        $this->db->exec("UPDATE employees SET annual_leave_days = 28 WHERE id = '$maId'");
        $this->service->updateEntitlement($maId, $jahr);
        $this->assertEquals(12.0, $anspruch());
    }

    private function anspruch(array $felder): float
    {
        $maId = $this->createMa(['annual_leave_days' => null] + $felder);
        if (isset($felder['work_days_strict'])) {
            $this->db->prepare("UPDATE employees SET work_days_strict = ? WHERE id = ?")->execute([$felder['work_days_strict'], $maId]);
        }
        $stmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $stmt->execute([$maId]);
        return $this->service->calculateEntitlement($stmt->fetch(PDO::FETCH_ASSOC));
    }

    public function testTeilzeitAnteiligNachFestenArbeitstagen(): void
    {
        // 30 × 3 ÷ 5 = 18 (BUrlG), unabhängig von den Stunden
        $this->assertEquals(18.0, $this->anspruch(['work_days' => '1,3,5', 'work_days_strict' => 1, 'weekly_hours' => 30]));
    }

    public function testFuenfKurzeTageBehaltenDenVollenAnspruch(): void
    {
        // 5 Tage zu je 4 Stunden: Jede Urlaubswoche kostet 5 Tage, also voller Anspruch
        $this->assertEquals(30.0, $this->anspruch(['work_days' => '1,2,3,4,5', 'work_days_strict' => 1, 'weekly_hours' => 20]));
    }

    public function testOhneFesteArbeitstageVollerAnspruch(): void
    {
        // Weiche Arbeitstage: Der Urlaub zählt alle Berechnungstage, also voller Anspruch
        $this->assertEquals(30.0, $this->anspruch(['work_days' => '1,3,5', 'work_days_strict' => 0]));
    }

    public function testArbeitstageAusserhalbDerBerechnungstageZaehlenNicht(): void
    {
        // Mo, Sa, So bei Berechnungstagen Mo-Fr: nur der Montag zählt, 30 × 1 ÷ 5 = 6
        $this->assertEquals(6.0, $this->anspruch(['work_days' => '1,6,7', 'work_days_strict' => 1]));
    }

    public function testEnsureKontingentUeberschreibtNicht(): void
    {
        $maId = $this->createMa();
        $this->create($maId, 2026, ['entitlement' => 22, 'carry_over' => 5]);

        $this->service->ensureAllowance($maId, 'vacation', 2026);

        $k = $this->allowance($maId, 2026);
        $this->assertEquals(22.0, (float)$k['entitlement']);
        $this->assertEquals(5.0, (float)$k['carry_over']);
    }

    // ==========================================
    // A6: Übertrag-Verfall
    // ==========================================

    public function testVerfuegbarkeitOhneVerfall(): void
    {
        $k = [
            'entitlement' => 30, 'carry_over' => 5, 'carry_over_expires_on' => null,
            'taken' => 0, 'planned' => 10, 'requested' => 3
        ];
        $r = $this->service->calculateAvailability($k, '2026-06-01');

        $this->assertEquals(35.0, $r['total']);
        $this->assertFalse($r['carry_over_expired']);
        $this->assertEquals(25.0, $r['available']);
        $this->assertEquals(22.0, $r['available_after_requests']);
    }

    public function testVerfallReduziertVerfuegbarUndBeantragbar(): void
    {
        // Übertrag 5, nichts verbraucht, Verfall am 31.03. -> ab 01.04. sind nur noch 30 da
        $k = [
            'entitlement' => 30, 'carry_over' => 5, 'carry_over_expires_on' => '2026-03-31',
            'taken' => 0, 'planned' => 0, 'requested' => 0
        ];
        $r = $this->service->calculateAvailability($k, '2026-04-15');

        $this->assertTrue($r['carry_over_expired']);
        $this->assertEquals(5.0, $r['expired_days']);
        $this->assertEquals(30.0, $r['available']);
        $this->assertEquals(30.0, $r['available_after_requests'], 'Verfall muss auch das Beantragbare reduzieren');
    }

    public function testVerfallNurUnverbrauchterRest(): void
    {
        // Übertrag 5, davon 3 schon verplant vor dem Verfall -> nur 2 verfallen (kein Doppelabzug)
        $k = [
            'entitlement' => 30, 'carry_over' => 5, 'carry_over_expires_on' => '2026-03-31',
            'taken' => 0, 'planned' => 3, 'requested' => 0
        ];
        $r = $this->service->calculateAvailability($k, '2026-04-15');

        $this->assertEquals(2.0, $r['expired_days']);
        // 35 - 3 (geplant) - 2 (verfallen) = 30
        $this->assertEquals(30.0, $r['available']);
    }

    public function testVerbrauchNachVerfallsdatumRettetUebertragNicht(): void
    {
        // Urlaub NACH dem Verfallsdatum darf den verfallenen Übertrag
        // nicht rückwirkend "retten" - vorher war der Verfall damit wirkungslos
        $maId = $this->createMa();
        $this->create($maId, 2026, [
            'entitlement' => 30, 'carry_over' => 5,
            'carry_over_expires_on' => '2026-03-31', 'planned' => 10
        ]);
        // 10 Tage Urlaub im Juni (nach dem Stichtag 31.03.)
        $this->createAbwesenheit($maId, '2026-06-01', '2026-06-12', 'approved', 10);

        $k = $this->allowance($maId, 2026);
        $r = $this->service->calculateAvailability($k, '2026-07-01');

        $this->assertTrue($r['carry_over_expired']);
        $this->assertEquals(5.0, $r['expired_days'], 'Verbrauch nach dem Stichtag darf den Übertrag nicht retten');
        // 35 - 10 (geplant) - 5 (verfallen) = 20
        $this->assertEquals(20.0, $r['available']);
    }

    public function testVerbrauchVorVerfallsdatumRettetUebertrag(): void
    {
        // Gegenprobe: Urlaub VOR dem Stichtag verbraucht den Übertrag zuerst
        $maId = $this->createMa();
        $this->create($maId, 2026, [
            'entitlement' => 30, 'carry_over' => 5,
            'carry_over_expires_on' => '2026-03-31', 'planned' => 3
        ]);
        // 3 Tage Urlaub im Februar (vor dem Stichtag)
        $this->createAbwesenheit($maId, '2026-02-02', '2026-02-04', 'approved', 3);

        $k = $this->allowance($maId, 2026);
        $r = $this->service->calculateAvailability($k, '2026-07-01');

        $this->assertEquals(2.0, $r['expired_days'], 'Nur der bis zum Stichtag unverbrauchte Rest verfällt');
        // 35 - 3 (geplant) - 2 (verfallen) = 30
        $this->assertEquals(30.0, $r['available']);
    }

    // ==========================================
    // A2: Status-Guards (Regression für Fix 53d770a)
    // ==========================================

    public function testDoppelteGenehmigungWirdAbgewiesen(): void
    {
        $maId = $this->createMa();
        $abwId = $this->createAbwesenheit($maId, '2026-08-03', '2026-08-07', 'requested', 5);

        $antraege = new \LeaveRequestService($this->db);

        $this->assertTrue($antraege->approve($abwId, 'admin'));
        $this->assertFalse($antraege->approve($abwId, 'admin'), 'Zweite Genehmigung muss abgewiesen werden');
        $konto = $this->kontoMitUebertrag($maId, 2026);
        $this->assertEquals(0.0, $konto['requested']);
        $this->assertEquals(5.0, $konto['planned'] + $konto['taken'], 'Die Tage zählen genau einmal');
    }

    public function testAblehnungGenehmigtenAntragsWirdAbgewiesen(): void
    {
        $maId = $this->createMa();
        $abwId = $this->createAbwesenheit($maId, '2026-08-03', '2026-08-07', 'approved', 5);

        $this->assertFalse((new \LeaveRequestService($this->db))->reject($abwId, 'admin', 'test'));
        $this->assertSame('approved', $this->db->query("SELECT status FROM absences WHERE id = $abwId")->fetchColumn());

        $konto = $this->kontoMitUebertrag($maId, 2026);
        $this->assertEquals(5.0, $konto['planned'] + $konto['taken'], 'Das Konto bleibt unverändert');
    }

    // ==========================================
    // A5: Update/Delete-Drift (AbsencesController)
    // ==========================================

    public function testDeleteBeantragterAbwesenheitGibtBeantragtZurueck(): void
    {
        $maId = $this->createMa();
        $this->create($maId, 2026);
        $abwId = $this->createAbwesenheit($maId, '2026-08-03', '2026-08-07', 'requested', 5);

        $this->alsBenutzer($this->createAdmin());
        $controller = new class($this->db) extends \AbsencesController { use \Tests\Support\EingabeSetzen; };
        $this->assertSame(200, $this->antwort(fn() => $controller->delete(['id' => $abwId]))->status);

        $k = $this->allowance($maId, 2026);
        $this->assertEquals(0.0, (float)$k['requested'], 'beantragt muss beim Löschen zurückgegeben werden');
    }

    public function testKontingentTypBetriebsferien(): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO company_holidays (start_date, end_date, label, deducts_leave, applies_to_all, created_by)
            VALUES ('2026-12-24', '2026-12-31', 'Weihnachten', 1, 1, 'test')
        ");
        $stmt->execute();
        $bfId = (int)$this->db->lastInsertId();

        // Betriebsferien mit Urlaubsabzug -> Typ 'vacation'
        $this->assertEquals('vacation', $this->service->allowanceTypeOf([
            'type_id' => 'company_holiday', 'company_holiday_id' => $bfId
        ]));

        // Ohne Urlaubsabzug -> kein Kontingent
        $this->db->exec("UPDATE company_holidays SET deducts_leave = 0 WHERE id = {$bfId}");
        $this->assertNull($this->service->allowanceTypeOf([
            'type_id' => 'company_holiday', 'company_holiday_id' => $bfId
        ]));

        // Krank hat kein Kontingent
        $this->assertNull($this->service->allowanceTypeOf([
            'type_id' => 'sick', 'company_holiday_id' => null
        ]));
    }

    // ==========================================
    // A4: Betriebsferien-Überlappung
    // ==========================================

    public function testBetriebsferienUeberspringenMaMitUrlaub(): void
    {
        $this->ohneFeiertage();
        $maUrlaub = $this->createMa(['name' => 'Hat Urlaub']);
        $maFrei = $this->createMa(['name' => 'Hat frei']);
        $this->create($maUrlaub, 2026);
        $this->create($maFrei, 2026);

        // MA 1 hat bereits genehmigten Urlaub im BF-Zeitraum
        $this->createAbwesenheit($maUrlaub, '2026-12-21', '2026-12-27', 'approved', 5);

        $stmt = $this->db->prepare("
            INSERT INTO company_holidays (start_date, end_date, label, deducts_leave, applies_to_all, created_by)
            VALUES ('2026-12-21', '2026-12-25', 'Betriebsferien', 1, 1, 'test')
        ");
        $stmt->execute();
        $bfId = (int)$this->db->lastInsertId();

        $mitarbeiter = [
            ['id' => $maUrlaub, 'name' => 'Hat Urlaub'],
            ['id' => $maFrei, 'name' => 'Hat frei']
        ];
        $uebersprungen = (new \CompanyHolidayService($this->db))->createAbsences($bfId, '2026-12-21', '2026-12-25', $mitarbeiter);

        // MA mit Urlaub wurde übersprungen
        $this->assertCount(1, $uebersprungen);
        $this->assertEquals($maUrlaub, $uebersprungen[0]['id']);

        // Kein doppelter Kontingent-Abzug beim Urlauber
        $k1 = $this->allowance($maUrlaub, 2026);
        $this->assertEquals(5.0, (float)$k1['planned'], 'Kein Doppelabzug bei bestehendem Urlaub');

        // Der freie MA bekommt den Eintrag + Abzug (21.-25.12. = 5 Arbeitstage Mo-Fr)
        $k2 = $this->allowance($maFrei, 2026);
        $this->assertEquals(5.0, (float)$k2['planned']);

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM absences WHERE company_holiday_id = ?");
        $stmt->execute([$bfId]);
        $this->assertEquals(1, (int)$stmt->fetchColumn(), 'Nur für den freien MA darf ein Eintrag entstehen');
    }

    // ==========================================
    // A1/A4/A8: Übertrag aus dem Vorjahr (abgeleitet)
    // ==========================================

    /** Konto des Jahres mit Übertrag, Verbrauch und Verfügbarkeit */
    private function kontoMitUebertrag(string $maId, int $jahr): array
    {
        return $this->service->allowancesOf($maId, $jahr)['vacation'];
    }

    public function testAutoAngelegtesKontingentBekommtDenUebertrag(): void
    {
        // Folgejahr-Kontingent schon angelegt (z. B. vom Portal), ohne Übertrag
        $maId = $this->createMa(['annual_leave_days' => 28]);
        $this->create($maId, 2026, ['entitlement' => 28]);
        // 20 Tage genommen -> 8 Resturlaub
        $this->createAbwesenheit($maId, '2026-06-01', '2026-06-26', 'approved', 20);
        $this->create($maId, 2027, ['entitlement' => 28]);

        $k = $this->kontoMitUebertrag($maId, 2027);
        $this->assertEquals(8.0, (float)$k['carry_over'], 'Resturlaub darf nicht verloren gehen');
        $this->assertSame(0, $k['carry_over_manual']);
        $this->assertNull($this->allowance($maId, 2027)['carry_over'], 'Gespeichert wird nur ein Wert von Hand');
    }

    public function testVonHandGesetzterAnspruchBekommtDenUebertrag(): void
    {
        $maId = $this->createMa(['annual_leave_days' => 30]);
        $this->create($maId, 2026, ['entitlement' => 30]);
        $this->createAbwesenheit($maId, '2026-06-01', '2026-06-12', 'approved', 10);
        $this->create($maId, 2027, ['entitlement' => 35, 'entitlement_manual' => 1]);

        $k = $this->kontoMitUebertrag($maId, 2027);
        $this->assertEquals(35.0, (float)$k['entitlement'], 'Von Hand gesetzter Anspruch bleibt');
        $this->assertEquals(20.0, (float)$k['carry_over'], 'Der Resturlaub aus 2026 darf nicht verloren gehen');
        $this->assertEquals('2027-03-31', $k['carry_over_expires_on']);
    }

    public function testBetriebsferienMitUrlaubsabzugMindernDenUebertrag(): void
    {
        // BF-Tage mit zieht_urlaub_ab müssen als verbraucht gelten
        $maId = $this->createMa(['annual_leave_days' => 30]);
        $this->create($maId, 2026, ['entitlement' => 30]);

        $stmt = $this->db->prepare("
            INSERT INTO company_holidays (start_date, end_date, label, deducts_leave, applies_to_all, created_by)
            VALUES ('2026-12-28', '2026-12-31', 'Jahresende', 1, 1, 'test')
        ");
        $stmt->execute();
        $bfId = (int)$this->db->lastInsertId();

        // 10 Tage normaler Urlaub + 3 Tage Betriebsferien (typ betriebsferien!)
        $this->createAbwesenheit($maId, '2026-06-01', '2026-06-12', 'approved', 10);
        $this->createAbwesenheit($maId, '2026-12-28', '2026-12-31', 'approved', 3, 'company_holiday', $bfId);

        $this->assertEquals(17.0, $this->service->remainingVacation($maId, 2026), '30 - 13 = 17 Rest');
        $this->assertEquals(17.0, (float)$this->kontoMitUebertrag($maId, 2027)['carry_over']);
    }

    public function testVerfallenerUebertragWandertNichtWeiter(): void
    {
        // Der 2025er-Übertrag ist am 31.03.2026 verfallen (unverbraucht) -
        // im Übertrag nach 2027 darf er nicht als Resturlaub zurückkommen
        $maId = $this->createMa(['annual_leave_days' => 30]);
        $this->create($maId, 2026, [
            'entitlement' => 30, 'carry_over' => 5,
            'carry_over_expires_on' => '2026-03-31'
        ]);

        $this->assertEquals(30.0, (float)$this->kontoMitUebertrag($maId, 2027)['carry_over'], 'Verfallene 5 Tage dürfen nicht erneut übertragen werden (30 statt 35)');
    }

    public function testUebertragVerfaelltZumStichtagAusDenEinstellungen(): void
    {
        $maId = $this->createMa(['annual_leave_days' => 30]);
        $this->create($maId, 2026, ['entitlement' => 30]);
        $this->createAbwesenheit($maId, '2026-06-01', '2026-06-12', 'approved', 10);

        $k = $this->kontoMitUebertrag($maId, 2027);
        $this->assertEquals(20.0, (float)$k['carry_over']);
        $this->assertEquals('2027-03-31', $k['carry_over_expires_on'], 'Übertrag muss einen Verfall-Stichtag bekommen');

        $this->setting('leave', 'carry_over_expiry_months', '6');
        $this->assertEquals('2027-06-30', $this->kontoMitUebertrag($maId, 2027)['carry_over_expires_on']);
    }

    public function testOffeneUndStornoAntraegeMindernDenUebertrag(): void
    {
        $maId = $this->createMa(['annual_leave_days' => 30]);
        $this->create($maId, 2026, ['entitlement' => 30]);

        $this->createAbwesenheit($maId, '2026-06-01', '2026-06-05', 'approved', 5);
        $this->createAbwesenheit($maId, '2026-09-07', '2026-09-11', 'requested', 5);
        $this->createAbwesenheit($maId, '2026-10-05', '2026-10-09', 'cancel_requested', 5);
        // Abgelehnte/stornierte zählen NICHT
        $this->createAbwesenheit($maId, '2026-11-02', '2026-11-06', 'rejected', 5);
        $this->createAbwesenheit($maId, '2026-11-16', '2026-11-20', 'cancelled', 5);

        $this->assertEquals(15.0, $this->service->remainingVacation($maId, 2026));
        $this->assertSame(1, $this->kontoMitUebertrag($maId, 2026)['open_requests']);
    }

    // ==========================================
    // A9: Überschneidung mit storno_beantragt
    // ==========================================

    public function testUeberschneidungErkenntStornoBeantragt(): void
    {
        $maId = $this->createMa();
        $this->createAbwesenheit($maId, '2026-08-03', '2026-08-07', 'cancel_requested', 5);

        $ueberschneidungen = (new \ValidationService($this->db))->overlappingAbsences($maId, '2026-08-05', '2026-08-10');

        $this->assertCount(1, $ueberschneidungen, 'storno_beantragt ist faktisch noch genehmigt und muss als Überschneidung gelten');
    }

    // ==========================================
    // Verbrauch aus den Abwesenheiten
    // ==========================================

    public function testVerbrauchKommtAusDenAbwesenheiten(): void
    {
        $jahr = (int)date('Y');
        $tag = fn(int $tage) => date('Y-m-d', strtotime("$tage days"));
        if (substr($tag(-12), 0, 4) !== (string)$jahr || substr($tag(12), 0, 4) !== (string)$jahr) {
            $this->markTestSkipped('Läuft nicht in den ersten und letzten zwei Wochen des Jahres');
        }
        $maId = $this->createMa();
        $this->createAbwesenheit($maId, $tag(-12), $tag(-10), 'approved', 3);
        $this->createAbwesenheit($maId, $tag(-2), $tag(2), 'approved', 4, 'vacation');
        $this->createAbwesenheit($maId, $tag(5), $tag(6), 'cancel_requested', 2);
        $this->createAbwesenheit($maId, $tag(8), $tag(9), 'requested', 2);
        $this->createAbwesenheit($maId, $tag(10), $tag(11), 'rejected', 2);
        $this->createAbwesenheit($maId, $tag(-9), $tag(-8), 'approved', 2, 'sick');

        $this->assertSame(
            ['requested' => 2.0, 'planned' => 6.0, 'taken' => 3.0],
            $this->konto($maId, $jahr),
            'Vorbei = genommen, laufend oder künftig = geplant, Storno-Antrag wie genehmigt, Krankheit ohne Kontingent'
        );
    }

    public function testGeloeschteAltdatenBleibenAlsArchivGenommen(): void
    {
        $maId = $this->createMa();
        $this->create($maId, 2024);
        $abwId = $this->createAbwesenheit($maId, '2024-06-03', '2024-06-07', 'approved', 5);
        $abw = $this->db->query("SELECT * FROM absences WHERE id = $abwId")->fetch(PDO::FETCH_ASSOC);

        $this->service->archive([$abw]);
        $this->db->exec("DELETE FROM absences WHERE id = $abwId");

        $k = $this->allowance($maId, 2024);
        $this->assertEquals(5.0, (float)$k['taken']);
        $this->assertEquals(5.0, (float)$k['taken_archived']);
    }

    public function testArchivOhneKontingentzeileLegtSieAn(): void
    {
        $maId = $this->createMa();
        $abwId = $this->createAbwesenheit($maId, '2024-06-03', '2024-06-07', 'approved', 5);
        $abw = $this->db->query("SELECT * FROM absences WHERE id = $abwId")->fetch(PDO::FETCH_ASSOC);

        $this->service->archive([$abw]);
        $this->db->exec("DELETE FROM absences WHERE id = $abwId");

        $this->assertEquals(5.0, (float)$this->allowance($maId, 2024)['taken_archived']);
    }

    public function testFehlendesKontingentZeigtDenAnspruchOhneAnzulegen(): void
    {
        $maId = $this->createMa(['annual_leave_days' => 28]);
        $konten = $this->service->allowancesOf($maId, 2031);

        $this->assertEquals(28.0, $konten['vacation']['entitlement']);
        $this->assertNull($konten['vacation']['id']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM leave_allowances WHERE year = 2031")->fetchColumn());
    }
}
