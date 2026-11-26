<?php
/**
 * Das Display bekommt nur, was es anzeigt: Kurznamen statt voller Namen, den
 * Abwesenheitsgrund nur auf Wunsch, Geburtstage ohne Datum, und nur Personen
 * der Bereiche, für die es eingerichtet ist.
 */

declare(strict_types=1);

namespace Tests\Integration;

use DisplayDataService;
use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class DisplayDatenschutzTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b-kasse', 'Kasse'), ('b-lager', 'Lager')");
        $ma = $this->db->prepare("INSERT INTO employees (id, name, weekly_hours, birth_date) VALUES (?, ?, 40, ?)");
        // Geburtsjahr ein Schaltjahr, damit auch der 29.02. ein gültiges Datum ist
        $geburtstag = '1996' . date('-m-d');
        $ma->execute(['ma-kira', 'Kira Kasse', $geburtstag]);
        $ma->execute(['ma-lars', 'Lars Lager', $geburtstag]);
        $this->db->exec("INSERT INTO employee_areas (employee_id, area_id) VALUES ('ma-kira', 'b-kasse'), ('ma-lars', 'b-lager')");
        $typ = $this->db->query("SELECT id FROM absence_types ORDER BY id LIMIT 1")->fetchColumn();
        $heute = date('Y-m-d');
        $abw = $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status) VALUES (?, ?, ?, ?, 'approved')");
        $abw->execute(['ma-kira', $typ, $heute, $heute]);
        $abw->execute(['ma-lars', $typ, $heute, $heute]);
    }

    private function service(): DisplayDataService
    {
        return new DisplayDataService($this->db);
    }

    public function testAbwesendeNurKurznameUndNurEigeneBereiche(): void
    {
        $this->assertSame([['short_name' => 'K. Kasse']], $this->service()->getAbsentToday(['b-kasse']));
        $this->assertSame(['K. Kasse', 'L. Lager'], array_column($this->service()->getAbsentToday(), 'short_name'));
    }

    public function testAbwesenheitsgrundNurAufWunsch(): void
    {
        $mitTyp = $this->service()->getAbsentToday(['b-kasse'], true);
        $this->assertSame(['short_name', 'type_name', 'color'], array_keys($mitTyp[0]));
    }

    public function testGeburtstageOhneDatumUndNurEigeneBereiche(): void
    {
        $this->assertSame([['short_name' => 'L. Lager']], $this->service()->getBirthdaysToday(['b-lager']));
    }

    /** Abwesende in /display/data bei der Einstellung "Abwesenheiten" */
    private function abwesendeImDisplay(string $modus): array
    {
        $this->setting('display', 'widget_absences', '1');
        $this->setting('display', 'absences_mode', $modus);
        $this->db->exec("INSERT OR IGNORE INTO display_tokens (id, token, name) VALUES (1, '" . \Auth::tokenHash('kiosk') . "', 'Kiosk')");
        $this->db->exec("INSERT INTO display_sessions (session_token, expires_at, display_token_id) VALUES ('" . \Auth::tokenHash('sitzung') . "', datetime('now', '+1 hour'), 1)");
        $_SERVER['HTTP_X_DISPLAY_SESSION'] = 'sitzung';
        $controller = new class($this->db) extends \DisplayController { use EingabeSetzen; };
        try {
            return $this->antwort(fn() => $controller->getData())->nutzdaten()['absent'];
        } finally {
            unset($_SERVER['HTTP_X_DISPLAY_SESSION']);
        }
    }

    public function testAbwesenheitsModusAusLiefertNiemanden(): void
    {
        $this->assertSame([], $this->abwesendeImDisplay('off'));
    }

    public function testAbwesenheitsgrundNurBeiModusMitTyp(): void
    {
        $this->assertArrayNotHasKey('type_name', $this->abwesendeImDisplay('names_only')[0]);
        $this->db->exec("DELETE FROM display_sessions");
        $this->assertArrayHasKey('type_name', $this->abwesendeImDisplay('with_type')[0]);
    }

    public function testNachtschichtDerVorwocheZaehltMontagFrueh(): void
    {
        // Sonntag 17.05.2026 (KW 20, freigegeben) 22-06 Uhr; KW 21 ist noch nicht freigegeben
        $schicht = (string)$this->createSchicht('b-kasse', ['year' => 2026, 'week' => 20, 'weekday' => 7, 'start_time' => '22:00', 'end_time' => '06:00'])['id'];
        $this->createZuweisung(2026, 20, 'ma-kira', $schicht, '2026-05-17');
        $this->db->exec("INSERT INTO week_releases (year, week, area_id) VALUES (2026, 20, 'b-kasse')");

        $imHaus = $this->service()->getEmployeesInHouse(null, new \DateTimeImmutable('2026-05-18 05:00'));

        $this->assertSame(['K. Kasse'], array_column($imHaus['employees'], 'short_name'));
    }

    public function testAbwesendeStehenNichtImHausUndNichtImTagesplan(): void
    {
        // Kira (heute abwesend) und Paul sind für eine laufende Schicht eingeteilt
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours) VALUES ('ma-paul', 'Paul Kasse', 40)");
        $this->db->exec("INSERT INTO employee_areas (employee_id, area_id) VALUES ('ma-paul', 'b-kasse')");
        $jetzt = new \DateTimeImmutable();
        $jahr = (int)$jetzt->format('o');
        $kw = (int)$jetzt->format('W');
        $schicht = (string)$this->createSchicht('b-kasse', [
            'year' => $jahr, 'week' => $kw, 'weekday' => (int)$jetzt->format('N'),
            'start_time' => '00:00', 'end_time' => '23:59',
        ])['id'];
        foreach (['ma-kira', 'ma-paul'] as $ma) {
            $this->createZuweisung($jahr, $kw, $ma, $schicht, $jetzt->format('Y-m-d'));
        }
        $this->db->exec("INSERT INTO week_releases (year, week, area_id) VALUES ($jahr, $kw, 'b-kasse')");

        $imHaus = $this->service()->getEmployeesInHouse(null, $jetzt->setTime(12, 0));
        $heute = $this->service()->getTodayShifts();

        $this->assertSame(['P. Kasse'], array_column($imHaus['employees'], 'short_name'));
        $this->assertSame(['P. Kasse'], array_column($heute[0]['shifts'][0]['employees'], 'short_name'));
        $this->assertContains('K. Kasse', array_column($this->service()->getAbsentToday(), 'short_name'));
    }

    public function testHalberAbwesenheitstagZaehltAlsAnwesend(): void
    {
        $this->db->exec("UPDATE absences SET half_day_start = 1 WHERE employee_id = 'ma-kira'");

        $this->assertSame(['L. Lager'], array_column($this->service()->getAbsentToday(), 'short_name'));
    }
}
