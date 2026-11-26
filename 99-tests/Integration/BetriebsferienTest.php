<?php
/**
 * Integration Tests für Betriebsferien
 *
 * Testet auf DB-Ebene:
 * - Tageberechnung pro MA (Vollzeit, Teilzeit)
 * - Kontingent-Integration (Abzug, Rückbuchung)
 * - Mitarbeiter-Auswahl (alle vs. ausgewählte)
 * - Abwesenheitseinträge (Erzeugung, Löschung, Verknüpfung)
 * - Tabellen-CRUD und CASCADE
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;
use PDO;

class BetriebsferienTest extends TestCase
{
    private \ValidationService $validationService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->validationService = new \ValidationService($this->db);
    }

    private function createMaWithArbeitstage(string $name, string $work_days, bool $hart = true, bool $active = true): string
    {
        $maId = 'ma-bf-' . uniqid();
        $stmt = $this->db->prepare("
            INSERT INTO employees (id, name, weekly_hours, work_days, work_days_strict, active)
            VALUES (?, ?, 40, ?, ?, ?)
        ");
        $stmt->execute([$maId, $name, $work_days, $hart ? 1 : 0, $active ? 1 : 0]);
        return $maId;
    }

    private function createBetriebsferien(string $von, string $bis, string $bezeichnung, int $ziehtUrlaub = 1, int $giltFuerAlle = 1): int
    {
        $stmt = $this->db->prepare("
            INSERT INTO company_holidays (start_date, end_date, label, deducts_leave, applies_to_all, created_by)
            VALUES (?, ?, ?, ?, ?, 'test')
        ");
        $stmt->execute([$von, $bis, $bezeichnung, $ziehtUrlaub, $giltFuerAlle]);
        return (int)$this->db->lastInsertId();
    }

    private function linkMaToBf(int $bfId, string $maId): void
    {
        $stmt = $this->db->prepare("INSERT INTO company_holiday_employees (company_holiday_id, employee_id) VALUES (?, ?)");
        $stmt->execute([$bfId, $maId]);
    }

    private function insertAbwesenheitForBf(int $bfId, string $maId, string $von, string $bis, string $typId, float $tage): int
    {
        $stmt = $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, note, status, days, company_holiday_id)
            VALUES (?, ?, ?, ?, 'Betriebsferien (automatisch)', 'approved', ?, ?)
        ");
        $stmt->execute([$maId, $typId, $von, $bis, $tage, $bfId]);
        return (int)$this->db->lastInsertId();
    }

    private function getAbwesenheitenForBf(int $bfId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM absences WHERE company_holiday_id = ?");
        $stmt->execute([$bfId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function initKontingent(string $maId, float $jahresanspruch = 30.0): void
    {
        $stmt = $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES (?, 'vacation', 2026, ?)");
        $stmt->execute([$maId, $jahresanspruch]);
    }


    // ==========================================
    // 1. Tageberechnung pro MA
    // ==========================================

    public function testVollzeitMoFr_EineWoche(): void
    {
        $maId = $this->createMaWithArbeitstage('Vollzeit', '1,2,3,4,5');
        $tage = $this->validationService->calculateWorkdays('2026-01-05', '2026-01-11', false, false, $maId);
        $this->assertEquals(5.0, $tage);
    }

    public function testTeilzeitMoMiDo_EineWoche(): void
    {
        $maId = $this->createMaWithArbeitstage('Teilzeit', '1,3,4');
        $tage = $this->validationService->calculateWorkdays('2026-01-05', '2026-01-11', false, false, $maId);
        $this->assertEquals(3.0, $tage);
    }

    public function testWochenendMA_BFMoFr_0Tage(): void
    {
        $maId = $this->createMaWithArbeitstage('WE-MA', '6,7');
        $tage = $this->validationService->calculateWorkdays('2026-01-05', '2026-01-09', false, false, $maId);
        $this->assertEquals(0.0, $tage);
    }

    public function testSiebenTageMA_VolleWoche(): void
    {
        // Globale Berechnungstage auf alle 7 setzen (Gastro-Szenario)
        $this->setting('leave', 'counted_weekdays', '1,2,3,4,5,6,7');

        $maId = $this->createMaWithArbeitstage('7-Tage', '1,2,3,4,5,6,7');
        $tage = $this->validationService->calculateWorkdays('2026-01-05', '2026-01-11', false, false, $maId);
        $this->assertEquals(7.0, $tage);
    }

    public function testEinTagBetriebsferien(): void
    {
        $maId = $this->createMaWithArbeitstage('Ein-Tag', '1,2,3,4,5');
        $tage = $this->validationService->calculateWorkdays('2026-01-05', '2026-01-05', false, false, $maId);
        $this->assertEquals(1.0, $tage);
    }

    public function testBFNurWochenende_0TageFuerMoFrMA(): void
    {
        $maId = $this->createMaWithArbeitstage('MoFr', '1,2,3,4,5');
        $tage = $this->validationService->calculateWorkdays('2026-01-10', '2026-01-11', false, false, $maId);
        $this->assertEquals(0.0, $tage);
    }

    public function testTeilzeitDoFr_BFMoFr_Nur2Tage(): void
    {
        $maId = $this->createMaWithArbeitstage('DoFr', '4,5');
        $tage = $this->validationService->calculateWorkdays('2026-01-05', '2026-01-09', false, false, $maId);
        $this->assertEquals(2.0, $tage);
    }

    public function testZweiWochenVollzeit(): void
    {
        $maId = $this->createMaWithArbeitstage('2W', '1,2,3,4,5');
        $tage = $this->validationService->calculateWorkdays('2026-01-05', '2026-01-18', false, false, $maId);
        $this->assertEquals(10.0, $tage);
    }

    // ==========================================
    // 2. Anlegen, Ändern, Löschen über den Controller
    // ==========================================

    private function controller(): object
    {
        $this->db->exec("INSERT OR IGNORE INTO users (id, username, password_hash, role) VALUES ('planer-1', 'planner', 'x', 'planner')");
        $this->alsBenutzer(['id' => 'planer-1', 'username' => 'planner', 'role' => 'planner']);
        return new class($this->db) extends \CompanyHolidaysController { use \Tests\Support\EingabeSetzen; };
    }

    private function anlegen(array $daten): \Tests\Support\ControllerAntwort
    {
        $controller = $this->controller();
        $controller->setInput($daten);
        return $this->antwort(fn() => $controller->create([]));
    }

    /** Vom Urlaubskonto 2026 abgezogene Tage (geplant oder schon genommen) */
    private function urlaubVerbraucht(string $maId): float
    {
        $konto = $this->konto($maId, 2026);
        return $konto['planned'] + $konto['taken'];
    }

    public function testAnlegenFuerAlleErzeugtAbwesenheitenNachArbeitstagen(): void
    {
        $vollzeit = $this->createMaWithArbeitstage('VZ', '1,2,3,4,5');
        $teilzeit = $this->createMaWithArbeitstage('TZ', '1,3');
        $inaktiv = $this->createMaWithArbeitstage('Inaktiv', '1,2,3,4,5', true, false);
        $this->initKontingent($vollzeit);
        $this->initKontingent($teilzeit);

        $antwort = $this->anlegen(['start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'label' => 'Inventur', 'deducts_leave' => true]);

        $this->assertSame(200, $antwort->status);
        $tage = [];
        foreach ($this->getAbwesenheitenForBf($antwort->nutzdaten()['id']) as $abw) {
            $this->assertSame('company_holiday', $abw['type_id']);
            $this->assertSame('approved', $abw['status']);
            $tage[$abw['employee_id']] = (float)$abw['days'];
        }
        ksort($tage);
        $erwartet = [$vollzeit => 5.0, $teilzeit => 2.0];
        ksort($erwartet);
        $this->assertSame($erwartet, $tage);
        $this->assertArrayNotHasKey($inaktiv, $tage);
        $this->assertSame(5.0, $this->urlaubVerbraucht($vollzeit));
        $this->assertSame(2.0, $this->urlaubVerbraucht($teilzeit));
    }

    public function testOhneUrlaubsabzugBleibtDasKontingentUnveraendert(): void
    {
        $ma = $this->createMaWithArbeitstage('MA', '1,2,3,4,5');
        $this->initKontingent($ma);

        $antwort = $this->anlegen(['start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'label' => 'Renovierung', 'deducts_leave' => false]);

        $this->assertCount(1, $this->getAbwesenheitenForBf($antwort->nutzdaten()['id']));
        $this->assertSame(0.0, $this->urlaubVerbraucht($ma));
    }

    public function testAnlegenNurFuerAusgewaehlteMitarbeiter(): void
    {
        $ausgewaehlt = $this->createMaWithArbeitstage('A', '1,2,3,4,5');
        $andere = $this->createMaWithArbeitstage('B', '1,2,3,4,5');

        $antwort = $this->anlegen([
            'start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'label' => 'Team A',
            'applies_to_all' => false, 'employee_ids' => [$ausgewaehlt],
        ]);

        $betroffen = array_column($this->getAbwesenheitenForBf($antwort->nutzdaten()['id']), 'employee_id');
        $this->assertSame([$ausgewaehlt], $betroffen);
        $this->assertNotContains($andere, $betroffen);
    }

    public function testOffenerAntragHaeltBetriebsferienNichtAuf(): void
    {
        $ma = $this->createMaWithArbeitstage('MA', '1,2,3,4,5');
        $this->initKontingent($ma);
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days)
            VALUES (?, 'vacation', '2026-01-09', '2026-01-12', 'requested', 2)")->execute([$ma]);
        $antragId = (int)$this->db->lastInsertId();

        $antwort = $this->anlegen(['start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'label' => 'Inventur', 'deducts_leave' => true]);

        $this->assertSame([], $antwort->nutzdaten()['skipped']);
        $this->assertSame([$ma], array_column($this->getAbwesenheitenForBf($antwort->nutzdaten()['id']), 'employee_id'));

        // Das Genehmigen des Antrags meldet die Überschneidung mit den Betriebsferien
        $this->db->exec("INSERT OR IGNORE INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $verwaltung = new class($this->db) extends \LeaveAdminController { use \Tests\Support\EingabeSetzen; };
        $genehmigung = $this->antwort(fn() => $verwaltung->approve(['id' => $antragId]));
        $this->assertSame(409, $genehmigung->status);
        $this->assertStringContainsString('Betriebsferien', $genehmigung->fehler());
        $this->assertSame('requested', $this->db->query("SELECT status FROM absences WHERE id = $antragId")->fetchColumn());
    }

    public function testGenehmigteAbwesenheitUeberDenGanzenZeitraumLaesstDenMitarbeiterAus(): void
    {
        $ma = $this->createMaWithArbeitstage('MA', '1,2,3,4,5');
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days)
            VALUES (?, 'vacation', '2026-01-02', '2026-01-12', 'approved', 7)")->execute([$ma]);

        $antwort = $this->anlegen(['start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'label' => 'Inventur', 'deducts_leave' => true]);

        $this->assertSame([$ma], array_column($antwort->nutzdaten()['skipped'], 'id'));
        $this->assertSame([], $this->getAbwesenheitenForBf($antwort->nutzdaten()['id']));
    }

    public function testBetriebsferienSparenVorhandeneAbwesenheitAus(): void
    {
        $ma = $this->createMaWithArbeitstage('MA', '1,2,3,4,5');
        $this->initKontingent($ma);
        // Ein Tag Urlaub am Mittwoch mitten in den Betriebsferien (Mo 05.01. bis Fr 09.01.2026)
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days)
            VALUES (?, 'vacation', '2026-01-07', '2026-01-07', 'approved', 1)")->execute([$ma]);

        $antwort = $this->anlegen(['start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'label' => 'Inventur', 'deducts_leave' => true]);

        $this->assertSame([], $antwort->nutzdaten()['skipped']);
        $eintraege = array_map(
            fn($a) => [$a['start_date'], $a['end_date'], (float)$a['days']],
            $this->getAbwesenheitenForBf($antwort->nutzdaten()['id'])
        );
        $this->assertSame([['2026-01-05', '2026-01-06', 2.0], ['2026-01-08', '2026-01-09', 2.0]], $eintraege);
        $this->assertSame(5.0, $this->urlaubVerbraucht($ma), 'Vier Tage Betriebsferien und der eine Urlaubstag, nichts doppelt');
    }

    public function testUmbenennenLaesstDieEintraegeDerMitarbeiterStehen(): void
    {
        $ma = $this->createMaWithArbeitstage('MA', '1,2,3,4,5');
        $daten = ['start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'label' => 'Inventur', 'deducts_leave' => true];
        $bfId = $this->anlegen($daten)->nutzdaten()['id'];
        // Von Hand gekürzter Eintrag, z. B. weil die Person erst am Mittwoch anfing
        $this->db->exec("UPDATE absences SET start_date = '2026-01-07', days = 3 WHERE company_holiday_id = $bfId");
        $vorher = $this->getAbwesenheitenForBf($bfId);

        $controller = $this->controller();
        $controller->setInput(['label' => 'Inventur und Umbau', 'deducts_leave' => false] + $daten);
        $antwort = $this->antwort(fn() => $controller->update(['id' => $bfId]));

        $this->assertSame(200, $antwort->status);
        $this->assertSame($vorher, $this->getAbwesenheitenForBf($bfId));
        $bf = $this->db->query("SELECT label, deducts_leave FROM company_holidays WHERE id = $bfId")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['label' => 'Inventur und Umbau', 'deducts_leave' => 0], [
            'label' => $bf['label'], 'deducts_leave' => (int)$bf['deducts_leave'],
        ]);

        // Ein geänderter Zeitraum kürzt vergangene Einträge nur, die Änderung von Hand bleibt
        $controller = $this->controller();
        $controller->setInput(['end_date' => '2026-01-08'] + $daten);
        $this->antwort(fn() => $controller->update(['id' => $bfId]));
        $neu = $this->getAbwesenheitenForBf($bfId);
        $this->assertSame([['2026-01-07', '2026-01-08', 2.0]], array_map(fn($a) => [$a['start_date'], $a['end_date'], (float)$a['days']], $neu));
    }

    private static function tag(int $tage): string
    {
        return date('Y-m-d', strtotime("$tage days"));
    }

    /** Day counted from next Monday, so the weekday is the same on every run */
    private static function dayFromMonday(int $days): string
    {
        return date('Y-m-d', strtotime("next monday +$days days"));
    }

    /** @return list<array{0: string, 1: string}> Zeiträume der Einträge der Betriebsferien */
    private function zeitraeume(int $bfId, string $maId): array
    {
        $stmt = $this->db->prepare("SELECT start_date, end_date FROM absences WHERE company_holiday_id = ? AND employee_id = ? ORDER BY start_date");
        $stmt->execute([$bfId, $maId]);
        return array_map(fn($a) => [$a['start_date'], $a['end_date']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testZeitraumAendernLaesstVergangeneEintraegeStehen(): void
    {
        $ma = $this->createMaWithArbeitstage('MA', '1,2,3,4,5,6,7');
        $daten = ['start_date' => self::tag(-10), 'end_date' => self::tag(10), 'label' => 'Umbau'];
        $bfId = $this->anlegen($daten)->nutzdaten()['id'];
        // By hand: the person only joined on day -8
        $this->db->prepare("UPDATE absences SET start_date = ? WHERE company_holiday_id = ?")->execute([self::tag(-8), $bfId]);

        $controller = $this->controller();
        $controller->setInput(['start_date' => self::tag(-12), 'end_date' => self::tag(5)] + $daten);
        $this->assertSame(200, $this->antwort(fn() => $controller->update(['id' => $bfId]))->status);

        // Days -12/-11 are new, -10/-9 stay free (changed by hand), the future is rebuilt up to day 5.
        // Days -12/-11 can both fall on a weekend, which counts as no leave day (weekend staff
        // rule): then there is no entry for them.
        $expected = [[self::tag(-12), self::tag(-11)], [self::tag(-8), self::tag(-1)], [self::tag(0), self::tag(5)]];
        $expected = array_values(array_filter(
            $expected,
            fn($range) => $this->validationService->calculateWorkdays($range[0], $range[1], false, false, $ma) > 0
        ));
        $this->assertSame($expected, $this->zeitraeume($bfId, $ma));
        $this->assertGreaterThanOrEqual(2, count($expected));
        $this->assertEquals($this->validationService->calculateWorkdays(self::tag(-8), self::tag(-1), false, false, $ma), $this->db->query("SELECT days FROM absences WHERE company_holiday_id = $bfId AND start_date = '" . self::tag(-8) . "'")->fetchColumn());
    }

    public function testEntfernterMitarbeiterBehaeltVergangeneTage(): void
    {
        $a = $this->createMaWithArbeitstage('A', '1,2,3,4,5,6,7');
        $b = $this->createMaWithArbeitstage('B', '1,2,3,4,5,6,7');
        $daten = ['start_date' => self::tag(-3), 'end_date' => self::tag(3), 'label' => 'Team', 'applies_to_all' => false];
        $bfId = $this->anlegen($daten + ['employee_ids' => [$a, $b]])->nutzdaten()['id'];

        $controller = $this->controller();
        $controller->setInput($daten + ['employee_ids' => [$a]]);
        $this->antwort(fn() => $controller->update(['id' => $bfId]));

        $this->assertSame([[self::tag(-3), self::tag(-1)], [self::tag(0), self::tag(3)]], $this->zeitraeume($bfId, $a));
        $this->assertSame([[self::tag(-3), self::tag(-1)]], $this->zeitraeume($bfId, $b));
    }

    public function testGeloeschterUrlaubHinterlaesstKeineLuecke(): void
    {
        $ma = $this->createMaWithArbeitstage('MA', '1,2,3,4,5,6,7');
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days)
            VALUES (?, 'vacation', ?, ?, 'approved', 3)")->execute([$ma, self::dayFromMonday(12), self::dayFromMonday(14)]);
        $urlaub = (int)$this->db->lastInsertId();
        $bfId = $this->anlegen(['start_date' => self::dayFromMonday(10), 'end_date' => self::dayFromMonday(20), 'label' => 'Sommer'])->nutzdaten()['id'];
        $this->assertSame([[self::dayFromMonday(10), self::dayFromMonday(11)], [self::dayFromMonday(15), self::dayFromMonday(20)]], $this->zeitraeume($bfId, $ma));

        $controller = new class($this->db) extends \AbsencesController { use \Tests\Support\EingabeSetzen; };
        $this->assertSame(200, $this->antwort(fn() => $controller->delete(['id' => $urlaub]))->status);

        $this->assertSame([[self::dayFromMonday(10), self::dayFromMonday(11)], [self::dayFromMonday(12), self::dayFromMonday(14)], [self::dayFromMonday(15), self::dayFromMonday(20)]], $this->zeitraeume($bfId, $ma));
    }

    public function testStornierterUrlaubHinterlaesstKeineLuecke(): void
    {
        $ma = $this->createMaWithArbeitstage('MA', '1,2,3,4,5,6,7');
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days, requested_by)
            VALUES (?, 'vacation', ?, ?, 'cancel_requested', 3, 'ma')")->execute([$ma, self::dayFromMonday(12), self::dayFromMonday(14)]);
        $urlaub = (int)$this->db->lastInsertId();
        $bfId = $this->anlegen(['start_date' => self::dayFromMonday(10), 'end_date' => self::dayFromMonday(20), 'label' => 'Sommer'])->nutzdaten()['id'];

        $this->db->exec("INSERT OR IGNORE INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $verwaltung = new class($this->db) extends \LeaveAdminController { use \Tests\Support\EingabeSetzen; };
        $this->assertSame(200, $this->antwort(fn() => $verwaltung->approveCancellation(['id' => $urlaub]))->status);

        $this->assertSame([[self::dayFromMonday(10), self::dayFromMonday(11)], [self::dayFromMonday(12), self::dayFromMonday(14)], [self::dayFromMonday(15), self::dayFromMonday(20)]], $this->zeitraeume($bfId, $ma));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function ungueltigeEingaben(): array
    {
        return [
            'ohne Bezeichnung' => [['start_date' => '2026-01-05', 'end_date' => '2026-01-09']],
            'Ende vor Beginn' => [['start_date' => '2026-01-09', 'end_date' => '2026-01-05', 'label' => 'X']],
            'Auswahl ohne Mitarbeiter' => [['start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'label' => 'X', 'applies_to_all' => false]],
            'länger als 366 Tage' => [['start_date' => '2026-01-05', 'end_date' => '2027-01-06', 'label' => 'X']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ungueltigeEingaben')]
    public function testUngueltigeEingabenWerdenAbgelehnt(array $daten): void
    {
        $this->assertSame(400, $this->anlegen($daten)->status);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM company_holidays")->fetchColumn());
    }

    public function testAendernBerechnetAbwesenheitenUndKontingentNeu(): void
    {
        $ma = $this->createMaWithArbeitstage('MA', '1,2,3,4,5');
        $this->initKontingent($ma);
        $id = $this->anlegen(['start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'label' => 'X', 'deducts_leave' => true])->nutzdaten()['id'];

        $controller = $this->controller();
        $controller->setInput(['start_date' => '2026-01-05', 'end_date' => '2026-01-07', 'label' => 'X', 'deducts_leave' => true]);
        $this->assertSame(200, $this->antwort(fn() => $controller->update(['id' => $id]))->status);

        $abwesenheiten = $this->getAbwesenheitenForBf($id);
        $this->assertCount(1, $abwesenheiten);
        $this->assertSame(3.0, (float)$abwesenheiten[0]['days']);
        $this->assertSame(3.0, $this->urlaubVerbraucht($ma), 'Kontingent darf beim Ändern nicht doppelt belastet werden');
    }

    public function testLoeschenEntferntAbwesenheitenUndBuchtKontingentZurueck(): void
    {
        $ma = $this->createMaWithArbeitstage('MA', '1,2,3,4,5');
        $this->initKontingent($ma);
        $id = $this->anlegen(['start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'label' => 'X', 'deducts_leave' => true])->nutzdaten()['id'];

        $controller = $this->controller();
        $this->assertSame(200, $this->antwort(fn() => $controller->delete(['id' => $id]))->status);

        $this->assertSame([], $this->getAbwesenheitenForBf($id));
        $this->assertSame(0.0, $this->urlaubVerbraucht($ma));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM company_holidays")->fetchColumn());
    }

    public function testAnlegenAendernLoeschenWirdProtokolliert(): void
    {
        $this->createMaWithArbeitstage('MA', '1,2,3,4,5');
        $id = $this->anlegen(['start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'label' => 'Inventur'])->nutzdaten()['id'];
        $controller = $this->controller();
        $controller->setInput(['start_date' => '2026-01-05', 'end_date' => '2026-01-07', 'label' => 'Inventur']);
        $this->antwort(fn() => $controller->update(['id' => $id]));
        $this->antwort(fn() => $this->controller()->delete(['id' => $id]));

        $eintraege = $this->db->query("SELECT action, entity_id, entity_name, new_data FROM audit_log WHERE entity_type = 'company_holiday' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(['company_holiday_create', 'company_holiday_update', 'company_holiday_delete'], array_column($eintraege, 'action'));
        $this->assertSame((string)$id, $eintraege[0]['entity_id']);
        $this->assertSame('Inventur', $eintraege[0]['entity_name']);
        $this->assertSame(1, json_decode($eintraege[0]['new_data'], true)['employee_count']);
    }

    public function testUnbekannteBetriebsferienErgeben404(): void
    {
        $controller = $this->controller();
        $controller->setInput(['start_date' => '2026-01-05', 'end_date' => '2026-01-07', 'label' => 'X']);
        $this->assertSame(404, $this->antwort(fn() => $controller->update(['id' => 999]))->status);
        $this->assertSame(404, $this->antwort(fn() => $this->controller()->delete(['id' => 999]))->status);
        $this->assertSame(404, $this->antwort(fn() => $this->controller()->get(['id' => 999]))->status);
    }

    public function testVorschauPrueftDenZeitraum(): void
    {
        $_GET = ['from' => '2026-01-09', 'to' => '2026-01-05'];
        $this->assertSame(400, $this->antwort(fn() => $this->controller()->preview())->status);
        $_GET = ['from' => 'morgen', 'to' => '2026-01-05'];
        $this->assertSame(400, $this->antwort(fn() => $this->controller()->preview())->status);
        // Höchstens 366 Tage
        $_GET = ['from' => '2026-01-05', 'to' => '2036-01-05'];
        $antwort = $this->antwort(fn() => $this->controller()->preview());
        $this->assertSame(400, $antwort->status);
        $this->assertStringContainsString('366 Tage', (string)$antwort->fehler());
        $_GET = ['from' => '2028-01-01', 'to' => '2028-12-31'];
        $this->assertSame(200, $this->antwort(fn() => $this->controller()->preview())->status, 'Ein ganzes Schaltjahr geht');
        $_GET = [];
    }

    public function testNeuerMitarbeiterBekommtLaufendeBetriebsferienFuerAlleAbHeute(): void
    {
        $heute = date('Y-m-d');
        $vergangen = $this->createBetriebsferien('2020-12-21', '2020-12-31', 'Vergangen');
        $laufend = $this->createBetriebsferien(date('Y-m-d', strtotime('-3 days')), date('Y-m-d', strtotime('+10 days')), 'Laufend');
        $kuenftig = $this->createBetriebsferien(date('Y-m-d', strtotime('+30 days')), date('Y-m-d', strtotime('+34 days')), 'Künftig', 1, 1);
        $auswahl = $this->createBetriebsferien(date('Y-m-d', strtotime('+40 days')), date('Y-m-d', strtotime('+44 days')), 'Nur Team A', 1, 0);
        $ma = $this->createMaWithArbeitstage('Neu', '1,2,3,4,5');

        (new \CompanyHolidayService($this->db))->addForEmployee($ma);
        // Ein zweiter Aufruf legt nichts doppelt an
        (new \CompanyHolidayService($this->db))->addForEmployee($ma);

        $eintraege = $this->db->query("SELECT company_holiday_id, start_date, end_date, days FROM absences WHERE employee_id = '$ma' ORDER BY start_date")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([$laufend, $kuenftig], array_map('intval', array_column($eintraege, 'company_holiday_id')));
        $this->assertSame($heute, $eintraege[0]['start_date'], 'Tage vor dem Eintritt zählen nicht');
        $this->assertEquals($this->validationService->calculateWorkdays($heute, date('Y-m-d', strtotime('+10 days')), false, false, $ma), $eintraege[0]['days']);
        $this->assertNotContains($vergangen, array_column($eintraege, 'company_holiday_id'));
        $this->assertNotContains($auswahl, array_column($eintraege, 'company_holiday_id'));
    }

    public function testWiederAktivierterMitarbeiterBekommtBetriebsferienUeberDieStammdaten(): void
    {
        $this->db->exec("INSERT OR IGNORE INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $bf = $this->createBetriebsferien(date('Y-m-d', strtotime('+30 days')), date('Y-m-d', strtotime('+34 days')), 'Sommer');
        $neu = new class($this->db) extends \EmployeesController { use \Tests\Support\EingabeSetzen; };
        $neu->setInput(['id' => 'ma-neu', 'name' => 'Nora Neu', 'weekly_hours' => 40, 'area_ids' => [], 'active' => 0]);
        $this->assertSame(200, $this->antwort(fn() => $neu->create())->status);
        $this->assertSame([], $this->db->query("SELECT id FROM absences WHERE employee_id = 'ma-neu'")->fetchAll());

        $aendern = new class($this->db) extends \EmployeesController { use \Tests\Support\EingabeSetzen; };
        $aendern->setInput(['name' => 'Nora Neu', 'weekly_hours' => 40, 'area_ids' => [], 'active' => 1]);
        $this->assertSame(200, $this->antwort(fn() => $aendern->update(['id' => 'ma-neu']))->status);

        $this->assertSame([$bf], array_map('intval', $this->db->query("SELECT company_holiday_id FROM absences WHERE employee_id = 'ma-neu'")->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function testMitarbeiterDuerfenKeineBetriebsferienAnlegen(): void
    {
        $this->alsBenutzer(['id' => 'u', 'username' => 'u', 'role' => 'employee']);
        $controller = new class($this->db) extends \CompanyHolidaysController { use \Tests\Support\EingabeSetzen; };
        $controller->setInput(['start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'label' => 'X']);

        $this->assertSame(403, $this->antwort(fn() => $controller->create([]))->status);
    }

    // ==========================================
    // 3. Warnung bei Urlaubskonten im Minus
    // ==========================================

    /**
     * Folgejahr 2031 schon gebucht: 50 Tage im ersten Quartal, gedeckt von 30
     * Anspruch und 30 Übertrag aus 2030 (10 Tage Luft)
     */
    private function folgejahrGebucht(string $name = 'Folgejahr'): string
    {
        $ma = $this->createMaWithArbeitstage($name, '1,2,3,4,5');
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES (?, 'vacation', 2030, 30), (?, 'vacation', 2031, 30)")
            ->execute([$ma, $ma]);
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days)
            VALUES (?, 'vacation', '2031-01-06', '2031-03-14', 'approved', 50)")->execute([$ma]);
        return $ma;
    }

    /** Drei Wochen (15 Tage) im Juli 2030 */
    private function dreiWochen(array $mehr = []): array
    {
        return $mehr + ['start_date' => '2030-07-01', 'end_date' => '2030-07-19', 'label' => 'Sommerpause', 'deducts_leave' => true];
    }

    private function anzahlBetriebsferien(): int
    {
        return (int)$this->db->query("SELECT COUNT(*) FROM company_holidays")->fetchColumn()
            + (int)$this->db->query("SELECT COUNT(*) FROM absences WHERE company_holiday_id IS NOT NULL")->fetchColumn();
    }

    public function testAbzugDerDasFolgejahrUeberziehtBrauchtBestaetigung(): void
    {
        $ma = $this->folgejahrGebucht('Fiona Folgejahr');
        $ok = $this->createMaWithArbeitstage('Otto Ohne', '1,2,3,4,5');

        // 15 Tage lassen nur 15 Tage Übertrag: 2031 läge 5 Tage im Minus
        $antwort = $this->anlegen($this->dreiWochen());

        $this->assertSame(409, $antwort->status);
        $this->assertSame('allowance_overdrawn', $antwort->code());
        $this->assertStringContainsString('Fiona Folgejahr: Urlaubskonto 2031 um 5,0 Tag(e) überzogen', $antwort->fehler());
        $this->assertSame([['id' => $ma, 'name' => 'Fiona Folgejahr', 'years' => [['year' => 2031, 'available' => -5.0]]]],
            $antwort->daten['error']['employees']);
        $this->assertSame(0, $this->anzahlBetriebsferien(), 'ohne Bestätigung bleibt nichts gespeichert');

        $bestaetigt = $this->anlegen($this->dreiWochen(['confirm_overdrawn' => true]));
        $this->assertSame(200, $bestaetigt->status);
        $betroffen = array_column($this->getAbwesenheitenForBf($bestaetigt->nutzdaten()['id']), 'employee_id');
        sort($betroffen);
        $erwartet = [$ma, $ok];
        sort($erwartet);
        $this->assertSame($erwartet, $betroffen);
    }

    public function testAbzugImEigenenJahrWirdGemeldet(): void
    {
        $ma = $this->createMaWithArbeitstage('Knapp', '1,2,3,4,5');
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES (?, 'vacation', 2030, 12)")
            ->execute([$ma]);

        $antwort = $this->anlegen($this->dreiWochen());

        $this->assertSame(409, $antwort->status);
        $this->assertSame([['year' => 2030, 'available' => -3.0]], $antwort->daten['error']['employees'][0]['years']);
    }

    public function testOhneAbzugOderMitLuftKeineRueckfrage(): void
    {
        $this->folgejahrGebucht();

        // Ohne Urlaubsabzug ändert sich kein Konto
        $this->assertSame(200, $this->anlegen($this->dreiWochen(['deducts_leave' => false]))->status);
        // Zwei Wochen gehen genau auf
        $this->assertSame(200, $this->anlegen($this->dreiWochen(['end_date' => '2030-07-12', 'label' => 'Kurz']))->status);
    }

    public function testFolgejahrSchonImMinusOhneZutunMeldetNichts(): void
    {
        $this->folgejahrGebucht();
        // Übertrag von Hand gesetzt: die Betriebsferien ändern 2031 nicht, obwohl es im Minus liegt
        $this->db->exec("UPDATE leave_allowances SET carry_over = 0 WHERE year = 2031");

        $this->assertSame(200, $this->anlegen($this->dreiWochen())->status);
    }

    public function testAendernPrueftDenNeuenZeitraumUndDenUrlaubsabzug(): void
    {
        $this->folgejahrGebucht('Fiona Folgejahr');
        $id = $this->anlegen($this->dreiWochen(['end_date' => '2030-07-12']))->nutzdaten()['id'];
        $aendern = function (array $daten) use ($id) {
            $controller = $this->controller();
            $controller->setInput($daten);
            return $this->antwort(fn() => $controller->update(['id' => $id]));
        };

        // Verlängert um eine Woche: 2031 rutscht ins Minus, nichts wird geändert
        $antwort = $aendern($this->dreiWochen());
        $this->assertSame(409, $antwort->status);
        $this->assertSame([['year' => 2031, 'available' => -5.0]], $antwort->daten['error']['employees'][0]['years']);
        $this->assertSame('2030-07-12', $this->db->query("SELECT end_date FROM company_holidays WHERE id = $id")->fetchColumn());
        $this->assertSame(10.0, (float)$this->db->query("SELECT SUM(days) FROM absences WHERE company_holiday_id = $id")->fetchColumn());

        // Nur die Bezeichnung: kein Konto ändert sich
        $this->assertSame(200, $aendern($this->dreiWochen(['end_date' => '2030-07-12', 'label' => 'Neu']))->status);

        // Erst ohne Abzug verlängert, dann den Abzug einschalten: wieder die Rückfrage
        $this->assertSame(200, $aendern($this->dreiWochen(['deducts_leave' => false]))->status);
        $this->assertSame(409, $aendern($this->dreiWochen())->status);
        $this->assertSame(200, $aendern($this->dreiWochen(['confirm_overdrawn' => true]))->status);
        $this->assertSame(1, (int)$this->db->query("SELECT deducts_leave FROM company_holidays WHERE id = $id")->fetchColumn());
    }

    public function testVorschauZeigtUeberzogeneKontenOhneZuSpeichern(): void
    {
        $ma = $this->folgejahrGebucht('Fiona Folgejahr');
        $vorschau = function (array $query) {
            $_GET = $query + ['from' => '2030-07-01', 'to' => '2030-07-19', 'applies_to_all' => '1', 'deducts_leave' => '1'];
            try {
                return $this->antwort(fn() => $this->controller()->preview())->nutzdaten();
            } finally {
                $_GET = [];
            }
        };

        $daten = $vorschau([]);
        $this->assertSame([['id' => $ma, 'name' => 'Fiona Folgejahr', 'years' => [['year' => 2031, 'available' => -5.0]]]],
            $daten['allowance_overdrawn']);
        $this->assertSame(0, $this->anzahlBetriebsferien());
        $this->assertSame([], $vorschau(['deducts_leave' => '0'])['allowance_overdrawn']);
        $this->assertSame([], $vorschau(['to' => '2030-07-12'])['allowance_overdrawn']);

        // Beim Ändern zählt der bisherige Zeitraum nicht doppelt
        $id = $this->anlegen($this->dreiWochen(['end_date' => '2030-07-12']))->nutzdaten()['id'];
        $this->assertSame([], $vorschau(['to' => '2030-07-12', 'id' => (string)$id])['allowance_overdrawn']);
        $this->assertSame(-5.0, $vorschau(['id' => (string)$id])['allowance_overdrawn'][0]['years'][0]['available']);
        $this->assertSame(10.0, (float)$this->db->query("SELECT SUM(days) FROM absences WHERE company_holiday_id = $id")->fetchColumn());
    }
}
