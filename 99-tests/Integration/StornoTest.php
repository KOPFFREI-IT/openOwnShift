<?php
/**
 * Storno genehmigter Urlaube: Mitarbeiter beantragen ihn nur für eigene
 * Anträge; ein bereits begonnener Urlaub endet gestern, nur die Tage ab heute
 * gehen aufs Urlaubskonto zurück.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class StornoTest extends TestCase
{
    private const MO_SO = '1,2,3,4,5,6,7';

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, work_days) VALUES ('ma-1', 'Max', 40, '" . self::MO_SO . "')");
        // Alle Wochentage zählen, damit die Tage nicht vom heutigen Wochentag abhängen
        $this->setting('leave', 'counted_weekdays', self::MO_SO);
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, employee_id) VALUES ('u-max', 'max', 'x', 'employee', 'ma-1')");
    }

    private function urlaub(string $von, string $bis, float $tage, array $felder = []): int
    {
        $daten = $felder + [
            'employee_id' => 'ma-1', 'type_id' => 'vacation', 'start_date' => $von, 'end_date' => $bis,
            'days' => $tage, 'status' => 'approved', 'requested_by' => 'max', 'requested_at' => '2026-01-01 08:00:00',
        ];
        $this->db->prepare("INSERT INTO absences (" . implode(', ', array_keys($daten)) . ") VALUES ("
            . implode(', ', array_fill(0, count($daten), '?')) . ")")->execute(array_values($daten));
        $id = (int)$this->db->lastInsertId();
        $jahr = (int)substr($von, 0, 4);
        $this->db->prepare("INSERT OR IGNORE INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES ('ma-1', 'vacation', ?, 30)")->execute([$jahr]);
        return $id;
    }

    private function beantrage(int $id): ControllerAntwort
    {
        $this->alsBenutzer(['id' => 'u-max', 'username' => 'max', 'role' => 'employee', 'employee_id' => 'ma-1']);
        $c = new class($this->db) extends \LeaveController { use EingabeSetzen; };
        return $this->antwort(fn() => $c->requestCancellation(['id' => $id]));
    }

    private function genehmige(int $id): ControllerAntwort
    {
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $c = new class($this->db) extends \LeaveAdminController { use EingabeSetzen; };
        return $this->antwort(fn() => $c->approveCancellation(['id' => $id]));
    }

    private function abwesenheit(int $id): array
    {
        return $this->db->query("SELECT status, end_date, days FROM absences WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
    }

    private function geplant(int $jahr): float
    {
        return $this->konto('ma-1', $jahr)['planned'];
    }

    public function testKuenftigerUrlaubWirdGanzStorniert(): void
    {
        $von = date('Y-m-d', strtotime('+10 days'));
        $id = $this->urlaub($von, date('Y-m-d', strtotime('+14 days')), 5);
        $this->assertSame(200, $this->beantrage($id)->status);
        $this->assertSame(200, $this->genehmige($id)->status);

        $this->assertSame('cancelled', $this->abwesenheit($id)['status']);
        $this->assertSame(0.0, $this->geplant((int)substr($von, 0, 4)));
    }

    public function testBegonnenerUrlaubEndetGesternUndBehaeltGenommeneTage(): void
    {
        $von = date('Y-m-d', strtotime('-2 days'));
        $id = $this->urlaub($von, date('Y-m-d', strtotime('+2 days')), 5);
        $this->assertSame(200, $this->beantrage($id)->status);
        $this->assertSame(200, $this->genehmige($id)->status);

        $abwesenheit = $this->abwesenheit($id);
        $this->assertSame('approved', $abwesenheit['status']);
        $this->assertSame(date('Y-m-d', strtotime('-1 day')), $abwesenheit['end_date']);
        $this->assertEquals(2.0, $abwesenheit['days']);
        // Am Jahresanfang liegen die zwei Tage in zwei Jahren
        $genommen = 0.0;
        foreach (array_unique([(int)substr($von, 0, 4), (int)date('Y', strtotime('-1 day'))]) as $jahr) {
            $konto = $this->konto('ma-1', $jahr);
            $this->assertSame(0.0, $konto['requested'] + $konto['planned']);
            $genommen += $konto['taken'];
        }
        $this->assertSame(2.0, $genommen, 'Die 2 Tage bis gestern sind genommen, die 3 ab heute zurück');
    }

    public function testBetriebsferienUndEintraegeDerPlanungKoennenNichtStorniertWerden(): void
    {
        $von = date('Y-m-d', strtotime('+10 days'));
        $vonPlanung = $this->urlaub($von, $von, 1, ['requested_by' => null, 'requested_at' => null]);
        $this->assertSame(400, $this->beantrage($vonPlanung)->status);

        $this->db->exec("INSERT INTO company_holidays (id, label, start_date, end_date) VALUES (7, 'Sommer', '$von', '$von')");
        $betriebsferien = $this->urlaub($von, $von, 1, ['company_holiday_id' => 7]);
        $this->assertSame(400, $this->beantrage($betriebsferien)->status);
    }

    public function testStornoNurWennErlaubtUndInnerhalbDerFrist(): void
    {
        $id = $this->urlaub(date('Y-m-d', strtotime('+5 days')), date('Y-m-d', strtotime('+6 days')), 2);

        $this->setting('leave', 'employee_cancellation', 'none');
        $this->assertSame(400, $this->beantrage($id)->status);

        $this->setting('leave', 'employee_cancellation', 'request');
        $this->setting('leave', 'cancellation_deadline_days', '7');
        $this->assertStringContainsString('7 Tage vor Beginn', (string)$this->beantrage($id)->fehler());

        $this->setting('leave', 'cancellation_deadline_days', '3');
        $this->assertSame(200, $this->beantrage($id)->status);
    }

    public function testStornoNachUrlaubsendeBehaeltAlleTageMitHalbemLetztenTag(): void
    {
        // Der Storno-Antrag kam vor dem Ende, entschieden wird erst danach
        $von = date('Y-m-d', strtotime('-6 days'));
        $bis = date('Y-m-d', strtotime('-2 days'));
        $id = $this->urlaub($von, $bis, 4.5, ['status' => 'cancel_requested', 'half_day_end' => 1]);

        $antwort = $this->genehmige($id);

        $this->assertSame(200, $antwort->status);
        $this->assertStringContainsString('schon vorbei', $antwort->nutzdaten()['message']);
        $zeile = $this->db->query("SELECT status, end_date, days, half_day_end FROM absences WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
        $this->assertEquals(['status' => 'approved', 'end_date' => $bis, 'days' => 4.5, 'half_day_end' => 1], $zeile);
    }

    public function testBegonnenerUrlaubNenntDasNeueEnde(): void
    {
        $id = $this->urlaub(date('Y-m-d', strtotime('-2 days')), date('Y-m-d', strtotime('+2 days')), 5, ['status' => 'cancel_requested']);

        $antwort = $this->genehmige($id);

        $this->assertStringContainsString('endet am ' . date('d.m.Y', strtotime('-1 day')), $antwort->nutzdaten()['message']);
    }

    public function testZweiteEntscheidungUeberDieStornierungErgibt409(): void
    {
        $id = $this->urlaub(date('Y-m-d', strtotime('+10 days')), date('Y-m-d', strtotime('+11 days')), 2, ['status' => 'cancel_requested']);

        $this->assertSame(200, $this->genehmige($id)->status);
        $this->assertSame(409, $this->genehmige($id)->status);
        $c = new class($this->db) extends \LeaveAdminController { use EingabeSetzen; };
        $this->assertSame(409, $this->antwort(fn() => $c->rejectCancellation(['id' => $id]))->status);
        $this->assertSame(404, $this->genehmige(99999)->status);
    }

    public function testOffenenAntragZurueckziehenNurEinmal(): void
    {
        $id = $this->urlaub(date('Y-m-d', strtotime('+10 days')), date('Y-m-d', strtotime('+11 days')), 2, ['status' => 'requested']);
        $ziehZurueck = function () use ($id): ControllerAntwort {
            $this->alsBenutzer(['id' => 'u-max', 'username' => 'max', 'role' => 'employee', 'employee_id' => 'ma-1']);
            $c = new class($this->db) extends \LeaveController { use EingabeSetzen; };
            return $this->antwort(fn() => $c->withdraw(['id' => $id]));
        };

        $this->assertSame(200, $ziehZurueck()->status);
        // Schon zurückgezogen (oder inzwischen entschieden): 409 statt 200 mit success: false
        $this->assertSame(409, $ziehZurueck()->status);
        $this->assertSame('cancelled', $this->abwesenheit($id)['status']);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'request_withdraw' AND entity_id = '$id'")->fetchColumn());
    }

    public function testStornoAntragWirdProtokolliert(): void
    {
        $id = $this->urlaub(date('Y-m-d', strtotime('+10 days')), date('Y-m-d', strtotime('+11 days')), 2);

        $this->assertSame(200, $this->beantrage($id)->status);

        $eintrag = $this->db->query("SELECT user_id, new_data FROM audit_log WHERE action = 'cancellation_request'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('u-max', $eintrag['user_id']);
        $this->assertSame('ma-1', json_decode($eintrag['new_data'], true)['employee_id']);
    }

    public function testTeamkalenderAbschaltbar(): void
    {
        $this->setting('leave', 'employees_see_team_calendar', '0');
        $this->alsBenutzer(['id' => 'u-max', 'username' => 'max', 'role' => 'employee', 'employee_id' => 'ma-1']);
        $c = new class($this->db) extends \LeaveController { use EingabeSetzen; };
        $this->assertSame(403, $this->antwort(fn() => $c->teamCalendar([]))->status);
    }
}
