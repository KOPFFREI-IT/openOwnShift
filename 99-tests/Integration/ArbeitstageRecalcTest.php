<?php
/**
 * Neuberechnung laufender und künftiger Abwesenheiten nach einer Änderung der
 * Arbeitstage (POST /mitarbeiter/{id}/recalculate-absences).
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;
use PDO;

class ArbeitstageRecalcTest extends TestCase
{
    private const MO_FR = '1,2,3,4,5';

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('planer-1', 'planner', 'x', 'planner')");
        $this->alsBenutzer(['id' => 'planer-1', 'username' => 'planner', 'role' => 'planner']);
    }

    /**
     * Montag und Freitag einer Woche in der Zukunft.
     *
     * @return array{string, string}
     */
    private function woche(int $inWochen = 4): array
    {
        // Wochen über den Jahreswechsel überspringen: das Urlaubskonto zählt je Jahr
        $montag = strtotime('monday next week');
        for ($i = 0; $i <= $inWochen; $i++) {
            if ($i > 0) {
                $montag = strtotime('+1 week', $montag);
            }
            if (date('Y', $montag) !== date('Y', strtotime('+4 days', $montag))) {
                $montag = strtotime('+1 week', $montag);
            }
        }
        return [date('Y-m-d', $montag), date('Y-m-d', strtotime('+4 days', $montag))];
    }

    private function mitarbeiter(string $work_days): string
    {
        $id = 'ma-' . uniqid();
        $this->db->prepare("INSERT INTO employees (id, name, weekly_hours, work_days) VALUES (?, 'Test', 40, ?)")
            ->execute([$id, $work_days]);
        return $id;
    }

    private function abwesenheit(string $maId, string $typ, array $woche, float $tage, string $status = 'approved', ?int $bfId = null): int
    {
        $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, days, status, company_holiday_id)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ")->execute([$maId, $typ, $woche[0], $woche[1], $tage, $status, $bfId]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * @return array{planned: float, requested: float}
     */
    private function urlaubskonto(string $maId, int $jahr): array
    {
        $konto = $this->konto($maId, $jahr);
        return ['planned' => $konto['planned'], 'requested' => $konto['requested']];
    }

    private function tage(int $abwesenheitId): float
    {
        return (float)$this->db->query("SELECT days FROM absences WHERE id = {$abwesenheitId}")->fetchColumn();
    }

    private function neuberechnen(string $maId, string $neueArbeitstage): array
    {
        $this->db->prepare("UPDATE employees SET work_days = ? WHERE id = ?")->execute([$neueArbeitstage, $maId]);
        $controller = new class($this->db) extends \EmployeesController { use EingabeSetzen; };
        $antwort = $this->antwort(fn() => $controller->recalculateAbsences(['id' => $maId]));
        $this->assertSame(200, $antwort->status);
        return $antwort->nutzdaten()['details'];
    }

    public function testWenigerArbeitstageVerringernUrlaubUndKontingent(): void
    {
        $woche = $this->woche();
        $jahr = (int)substr($woche[0], 0, 4);
        $ma = $this->mitarbeiter(self::MO_FR);
        $abw = $this->abwesenheit($ma, 'vacation', $woche, 5);

        $details = $this->neuberechnen($ma, '1,2,3');

        $this->assertSame([['id' => $abw, 'old' => 5.0, 'new' => 3.0]], $details);
        $this->assertSame(3.0, $this->tage($abw));
        $this->assertSame(3.0, $this->urlaubskonto($ma, $jahr)['planned']);
    }

    public function testMehrArbeitstageErhoehenUrlaubUndKontingent(): void
    {
        $woche = $this->woche();
        $jahr = (int)substr($woche[0], 0, 4);
        $ma = $this->mitarbeiter('1,3');
        $this->abwesenheit($ma, 'vacation', $woche, 2);

        $this->neuberechnen($ma, self::MO_FR);

        $this->assertSame(5.0, $this->urlaubskonto($ma, $jahr)['planned']);
    }

    public function testBeantragterUrlaubKorrigiertDieBeantragtSpalte(): void
    {
        $woche = $this->woche();
        $jahr = (int)substr($woche[0], 0, 4);
        $ma = $this->mitarbeiter(self::MO_FR);
        $this->abwesenheit($ma, 'vacation', $woche, 5, 'requested');

        $this->neuberechnen($ma, '1,3,5');

        $this->assertSame(['planned' => 0.0, 'requested' => 3.0], $this->urlaubskonto($ma, $jahr));
    }

    public function testBetriebsferienMitUrlaubsabzugKorrigierenDasUrlaubskonto(): void
    {
        $woche = $this->woche();
        $jahr = (int)substr($woche[0], 0, 4);
        $ma = $this->mitarbeiter(self::MO_FR);
        $this->db->prepare("INSERT INTO company_holidays (id, start_date, end_date, label, deducts_leave) VALUES (1, ?, ?, 'Ferien', 1)")
            ->execute($woche);
        $this->abwesenheit($ma, 'company_holiday', $woche, 5, 'approved', 1);

        $this->neuberechnen($ma, '1,2,3');

        $this->assertSame(3.0, $this->urlaubskonto($ma, $jahr)['planned']);
    }

    public function testBetriebsferienOhneUrlaubsabzugLassenDasKontoUnveraendert(): void
    {
        $woche = $this->woche();
        $jahr = (int)substr($woche[0], 0, 4);
        $ma = $this->mitarbeiter(self::MO_FR);
        $this->db->prepare("INSERT INTO company_holidays (id, start_date, end_date, label, deducts_leave) VALUES (1, ?, ?, 'Renovierung', 0)")
            ->execute($woche);
        $abw = $this->abwesenheit($ma, 'company_holiday', $woche, 5, 'approved', 1);

        $this->neuberechnen($ma, '1,2,3');

        $this->assertSame(3.0, $this->tage($abw));
        $this->assertSame(0.0, $this->urlaubskonto($ma, $jahr)['planned']);
    }

    public function testAbwesenheitOhneKontingentAendertNurDieTage(): void
    {
        $woche = $this->woche();
        $jahr = (int)substr($woche[0], 0, 4);
        $ma = $this->mitarbeiter(self::MO_FR);
        $abw = $this->abwesenheit($ma, 'sick', $woche, 5);

        $this->neuberechnen($ma, '1,3');

        $this->assertSame(2.0, $this->tage($abw));
        $this->assertSame(0.0, $this->urlaubskonto($ma, $jahr)['planned']);
    }

    public function testMehrereAbwesenheitenWerdenZusammenKorrigiert(): void
    {
        $woche1 = $this->woche(4);
        $woche2 = $this->woche(5);
        // Beide Wochen müssen im selben Jahr liegen, das Konto zählt je Jahr
        if (substr($woche1[0], 0, 4) !== substr($woche2[0], 0, 4)) {
            $woche1 = $this->woche(6);
        }
        $jahr = (int)substr($woche1[0], 0, 4);
        $ma = $this->mitarbeiter(self::MO_FR);
        $this->abwesenheit($ma, 'vacation', $woche1, 5);
        $this->abwesenheit($ma, 'vacation', $woche2, 5);

        $details = $this->neuberechnen($ma, '1,3,5');

        $this->assertCount(2, $details);
        $this->assertSame(6.0, $this->urlaubskonto($ma, $jahr)['planned']);
    }

    public function testUnveraenderteArbeitstageAendernNichts(): void
    {
        $ma = $this->mitarbeiter(self::MO_FR);
        $this->abwesenheit($ma, 'vacation', $this->woche(), 5);

        $this->assertSame([], $this->neuberechnen($ma, self::MO_FR));
    }

    public function testVergangeneAbwesenheitenBleibenUnveraendert(): void
    {
        $montag = strtotime('monday last week -4 weeks');
        $vergangen = [date('Y-m-d', $montag), date('Y-m-d', strtotime('+4 days', $montag))];
        $ma = $this->mitarbeiter(self::MO_FR);
        $abw = $this->abwesenheit($ma, 'vacation', $vergangen, 5);

        $this->assertSame([], $this->neuberechnen($ma, '1,3'));
        $this->assertSame(5.0, $this->tage($abw));
    }

    public function testNurAdminsUndPlanerDuerfenNeuberechnen(): void
    {
        $ma = $this->mitarbeiter(self::MO_FR);
        $this->alsBenutzer(['id' => 'u', 'username' => 'u', 'role' => 'leave_manager']);
        $controller = new class($this->db) extends \EmployeesController { use EingabeSetzen; };

        $this->assertSame(403, $this->antwort(fn() => $controller->recalculateAbsences(['id' => $ma]))->status);
    }

    public function testNeuerFeiertagVerringertUrlaubUndKontingent(): void
    {
        $woche = $this->woche();
        $jahr = (int)substr($woche[0], 0, 4);
        $ma = $this->mitarbeiter(self::MO_FR);
        $abw = $this->abwesenheit($ma, 'vacation', $woche, 5);

        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $controller = new class($this->db) extends \PublicHolidaysController { use EingabeSetzen; };
        $controller->setInput(['date' => date('Y-m-d', strtotime('+2 days', strtotime($woche[0]))), 'name' => 'Betriebsjubiläum']);
        $antwort = $this->antwort(fn() => $controller->create());

        $this->assertSame(1, $antwort->nutzdaten()['recalculated']);
        $this->assertSame(4.0, $this->tage($abw));
        $this->assertSame(4.0, $this->urlaubskonto($ma, $jahr)['planned']);
    }
}
