<?php
/**
 * Der Übertrag aus dem Vorjahr deckt nur Urlaub bis zu seinem Verfallsdatum.
 * Ein Antrag nach dem Verfall darf ihn nicht nutzen, auch wenn er heute (vor
 * dem Verfall) noch im Konto steht; Tage vor dem Verfall dürfen es.
 */

declare(strict_types=1);

namespace Tests\Integration;

use DateTime;
use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class UebertragVerfallTest extends TestCase
{
    private int $year;
    private string $maId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->setting('leave', 'auto_approve', '0');
        // Nächstes Jahr: Verfall am Mittwoch der KW 14, heute liegt er noch in der Zukunft
        $this->year = (int)date('Y') + 1;
        $this->maId = $this->createMitarbeiter('Anna')['id'];
        $this->db->prepare("
            INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement, carry_over, carry_over_expires_on)
            VALUES (?, 'vacation', ?, 2, 3, ?)
        ")->execute([$this->maId, $this->year, $this->tag(14, 3)]);
        $this->alsBenutzer(['id' => 'u-anna', 'username' => 'anna', 'role' => 'employee', 'employee_id' => $this->maId]);
    }

    /** Datum aus ISO-Woche und Wochentag (1 = Montag) im Jahr des Kontingents */
    private function tag(int $kw, int $wochentag): string
    {
        return (new DateTime())->setISODate($this->year, $kw, $wochentag)->format('Y-m-d');
    }

    private function beantrage(string $von, string $bis): ControllerAntwort
    {
        $controller = new class($this->db) extends \LeaveController { use EingabeSetzen; };
        $controller->setInput(['type_id' => 'vacation', 'start_date' => $von, 'end_date' => $bis, 'note' => 'Urlaub']);
        return $this->antwort(fn() => $controller->request([]));
    }

    public function testAntragNachDemVerfallNutztDenUebertragNicht(): void
    {
        $antwort = $this->beantrage($this->tag(23, 1), $this->tag(23, 5));

        $this->assertSame(400, $antwort->status);
        $this->assertSame(2.0, (float)$antwort->daten['error']['available']);
    }

    public function testAntragNachDemVerfallImRahmenDesAnspruchs(): void
    {
        $this->assertSame(200, $this->beantrage($this->tag(23, 1), $this->tag(23, 2))->status);
    }

    public function testTageVorDemVerfallNutzenDenUebertrag(): void
    {
        // Mo-Mi bis zum Verfall aus dem Übertrag, Do und Fr aus dem Anspruch
        $this->assertSame(200, $this->beantrage($this->tag(14, 1), $this->tag(14, 5))->status);
    }

    public function testOffenerAntragVorDemVerfallNutztDenUebertragWieEinGenehmigter(): void
    {
        // Drei Tage vor dem Verfall beantragt und noch offen: Sie zehren den Übertrag auf
        $this->assertSame(200, $this->beantrage($this->tag(14, 1), $this->tag(14, 3))->status);

        // Der Anspruch von zwei Tagen bleibt für den Sommer, statt doppelt belastet zu sein
        $this->assertSame(200, $this->beantrage($this->tag(23, 1), $this->tag(23, 2))->status);
        $this->assertSame(400, $this->beantrage($this->tag(24, 1), $this->tag(24, 1))->status, 'Danach ist das Konto leer');
    }

    public function testUrlaubUeberDenVerfallNutztDenUebertragNurBisDahin(): void
    {
        // Verfallen am 31.03.2026: 10 Tage Übertrag, Urlaub 25.03. bis 15.04.
        // (16 Arbeitstage, davon 5 bis zum Verfall); 5 Tage Übertrag verfallen
        $this->db->prepare("
            INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement, carry_over, carry_over_expires_on)
            VALUES (?, 'vacation', 2026, 30, 10, '2026-03-31')
        ")->execute([$this->maId]);
        $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days)
            VALUES (?, 'vacation', '2026-03-25', '2026-04-15', 'approved', 16)
        ")->execute([$this->maId]);

        $konto = (new \LeaveAllowanceService($this->db))->allowancesOf($this->maId, 2026)['vacation'];

        $this->assertSame(5.0, $konto['expired_days']);
        $this->assertSame(19.0, $konto['available']);
    }

    /**
     * Carry-over into a future year: the part of this year's carry-over that
     * expires within the year must not be carried over again, even though its
     * expiry date still lies ahead today.
     */
    public function testExpiringCarryOverDoesNotCarryIntoTheFollowingYear(): void
    {
        $service = new \LeaveAllowanceService($this->db);
        // 2 days after the expiry use the entitlement; the 3 days of carry-over expire
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES (?, 'vacation', ?, ?, 'approved', 2)")
            ->execute([$this->maId, $this->tag(23, 1), $this->tag(23, 2)]);

        $this->assertEqualsWithDelta(0.0, $service->remainingVacation($this->maId, $this->year), 0.001);
        $next = $service->allowancesOf($this->maId, $this->year + 1)['vacation'] ?? [];
        $this->assertEqualsWithDelta(0.0, (float)($next['carry_over'] ?? 0), 0.001);
    }
}
