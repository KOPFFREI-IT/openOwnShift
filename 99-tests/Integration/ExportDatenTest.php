<?php
/**
 * Daten der Druckansichten: Notizen nach der Sichtbarkeit der Kommunikation
 * und den Bereichen des Exports, eigene Seiten nur für aktive oder
 * eingeplante Mitarbeiter, Stunden nach Abzug der Pausen.
 */

declare(strict_types=1);

namespace Tests\Integration;

use ExportData;
use MessageVisibility;
use Tests\TestCase;

class ExportDatenTest extends TestCase
{
    // KW 3/2026: Montag 12.01. bis Sonntag 18.01.
    private const JAHR = 2026;
    private const KW = 3;
    private const MONTAG = '2026-01-12';

    private string $kasse;
    private string $lager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->kasse = $this->createBereich('Kasse')['id'];
        $this->lager = $this->createBereich('Lager')['id'];
        $notiz = $this->db->prepare("INSERT INTO messages (kind, title, date, area_id, show_in_portal) VALUES ('day_note', ?, ?, ?, ?)");
        $notiz->execute(['Intern Kasse', self::MONTAG, $this->kasse, 0]);
        $notiz->execute(['Intern Lager', self::MONTAG, $this->lager, 0]);
        $notiz->execute(['Für alle', self::MONTAG, null, 1]);
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('u-leitung', 'leitung', 'x', 'area_manager')");
        $this->db->prepare("INSERT INTO user_areas (user_id, area_id) VALUES ('u-leitung', ?)")->execute([$this->kasse]);
    }

    private function daten(array $user, bool $planend, ?array $geleitet, bool $vorFreigabe = true): ExportData
    {
        return new ExportData($this->db, self::JAHR, self::KW, $geleitet, $vorFreigabe,
            MessageVisibility::condition($this->db, $user, $planend, $geleitet));
    }

    private function titel(ExportData $daten): array
    {
        $titel = array_column($daten->notes(), 'title');
        sort($titel);
        return $titel;
    }

    public function testBereichsleitungSiehtNurNotizenIhrerBereiche(): void
    {
        $leitung = ['id' => 'u-leitung', 'role' => 'area_manager', 'employee_id' => null];
        $this->assertSame(['Für alle', 'Intern Kasse'], $this->titel($this->daten($leitung, true, [$this->kasse])));
    }

    public function testUrlaubsverwaltungSiehtKeineInternenNotizen(): void
    {
        $verwaltung = ['id' => 'u-urlaub', 'role' => 'leave_manager', 'employee_id' => null];
        $this->assertSame(['Für alle'], $this->titel($this->daten($verwaltung, false, null)));
    }

    public function testPlanungSiehtAlleNotizen(): void
    {
        $planer = ['id' => 'u-planer', 'role' => 'planner', 'employee_id' => null];
        $this->assertSame(['Für alle', 'Intern Kasse', 'Intern Lager'], $this->titel($this->daten($planer, true, null)));
    }

    public function testEigeneSeiteNurFuerAktiveOderEingeplanteMitarbeiter(): void
    {
        $schicht = (string)$this->createSchicht($this->kasse, ['year' => self::JAHR, 'week' => self::KW])['id'];
        $this->createMitarbeiter('Aktiv');
        $ausgeschieden = $this->createMitarbeiter('Ausgeschieden')['id'];
        $eingeplant = $this->createMitarbeiter('Noch eingeplant')['id'];
        $this->db->exec("UPDATE employees SET active = 0 WHERE id IN ('$ausgeschieden', '$eingeplant')");
        $this->createZuweisung(self::JAHR, self::KW, $eingeplant, $schicht, self::MONTAG);

        $namen = array_column($this->daten(['id' => 'u-planer', 'role' => 'planner'], true, null)->employees(['1 = 1', []]), 'name');

        $this->assertSame(['Aktiv', 'Noch eingeplant'], $namen);
    }

    public function testSchichtleitungStehtNichtZusaetzlichImTeamUndPausenMindernDieStunden(): void
    {
        $schicht = (string)$this->createSchicht($this->kasse, ['year' => self::JAHR, 'week' => self::KW, 'start_time' => '06:00', 'end_time' => '14:00', 'hours' => 8])['id'];
        $this->db->prepare("INSERT INTO shift_breaks (shift_id, start_time, end_time) VALUES (?, '10:00', '10:30')")->execute([$schicht]);
        $lea = $this->createMitarbeiter('Lea')['id'];
        $ben = $this->createMitarbeiter('Ben')['id'];
        $this->createZuweisung(self::JAHR, self::KW, $lea, $schicht, self::MONTAG);
        $this->createZuweisung(self::JAHR, self::KW, $ben, $schicht, self::MONTAG);
        $this->db->prepare("INSERT INTO assignments (as_lead, year, week, shift_id, date, employee_id) VALUES (1, ?, ?, ?, ?, ?)")
            ->execute([self::JAHR, self::KW, $schicht, self::MONTAG, $lea]);

        $daten = $this->daten(['id' => 'u-planer', 'role' => 'planner'], true, null);
        $einsaetze = $daten->assignments();

        $this->assertSame('Lea', $einsaetze['lead'][self::MONTAG][$schicht]['name']);
        $this->assertSame(['Ben'], array_column($einsaetze['team'][self::MONTAG][$schicht], 'name'));
        $this->assertSame(7.5, $daten->shifts()[0]['net_hours']);
    }

    public function testOhneFreigabeNurFreigegebeneBereiche(): void
    {
        $this->createSchicht($this->kasse, ['year' => self::JAHR, 'week' => self::KW, 'name' => 'Kasse früh']);
        $this->createSchicht($this->lager, ['year' => self::JAHR, 'week' => self::KW, 'name' => 'Lager früh']);
        $this->db->prepare("INSERT INTO week_releases (year, week, area_id) VALUES (?, ?, ?)")->execute([self::JAHR, self::KW, $this->kasse]);

        $schichten = $this->daten(['id' => 'u-ma', 'role' => 'employee'], false, null, false)->shifts();

        $this->assertSame(['Kasse früh'], array_column($schichten, 'name'));
    }
}
