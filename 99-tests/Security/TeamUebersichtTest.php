<?php
/**
 * Team-Übersicht unter einem Antrag (GET /leave/admin/area-absences):
 * Die Bereichsleitung sieht nur Abwesenheiten aus ihren Bereichen, Zeitraum
 * und Rand werden geprüft.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class TeamUebersichtTest extends TestCase
{
    private string $kasse;
    private string $lager;
    private string $antragsteller;
    private string $kollegin;
    private string $fremd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->kasse = $this->createBereich('Kasse')['id'];
        $this->lager = $this->createBereich('Lager')['id'];
        $this->antragsteller = $this->mitarbeiterIn('Anna Antrag', [$this->kasse]);
        $this->kollegin = $this->mitarbeiterIn('Karla Kasse', [$this->kasse]);
        $this->fremd = $this->mitarbeiterIn('Lars Lager', [$this->lager]);
        $this->abwesenheit($this->kollegin, 'vacation');
        $this->abwesenheit($this->fremd, 'sick');

        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('u-leitung', 'leitung', 'x', 'area_manager')");
        $this->db->prepare("INSERT INTO user_areas (user_id, area_id) VALUES ('u-leitung', ?)")->execute([$this->kasse]);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    private function mitarbeiterIn(string $name, array $bereiche): string
    {
        $id = $this->createMitarbeiter($name)['id'];
        \EmployeeAreas::set($this->db, $id, $bereiche);
        return $id;
    }

    private function abwesenheit(string $maId, string $typ): void
    {
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days)
            VALUES (?, ?, '2026-06-02', '2026-06-04', 'approved', 3)")->execute([$maId, $typ]);
    }

    private function uebersicht(array $user, array $get): ControllerAntwort
    {
        $this->alsBenutzer($user);
        $_GET = $get + ['employee_id' => $this->antragsteller, 'start_date' => '2026-06-01', 'end_date' => '2026-06-05'];
        $controller = new class($this->db) extends \LeaveAdminController { use EingabeSetzen; };
        return $this->antwort(fn() => $controller->areaAbsences([]));
    }

    private function alsLeitung(array $get = []): ControllerAntwort
    {
        return $this->uebersicht(['id' => 'u-leitung', 'username' => 'leitung', 'role' => 'area_manager', 'employee_id' => null], $get);
    }

    public function testBereichsleitungSiehtNurIhreBereiche(): void
    {
        $antwort = $this->alsLeitung();

        $this->assertSame(200, $antwort->status);
        $this->assertSame([$this->kollegin], array_column($antwort->nutzdaten()['absences'], 'employee_id'),
            'Die Krankmeldung aus dem Lager gehört nicht in die Übersicht der Kassenleitung');
        $this->assertSame(1, $antwort->nutzdaten()['total_count']);
        $this->assertTrue($antwort->nutzdaten()['absences'][0]['is_colleague']);
    }

    public function testAdminSiehtAlleUndKollegenSindMarkiert(): void
    {
        $antwort = $this->uebersicht(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin'], []);

        $kollege = array_column($antwort->nutzdaten()['absences'], 'is_colleague', 'employee_id');
        $this->assertSame([$this->kollegin => true, $this->fremd => false], $kollege);
        $this->assertSame(1, $antwort->nutzdaten()['colleague_count']);
    }

    public function testRandIstBegrenzt(): void
    {
        $this->assertSame(400, $this->alsLeitung(['offset_days' => '100000000'])->status);
        $this->assertSame(400, $this->alsLeitung(['offset_days' => '-3'])->status);
        $this->assertSame(200, $this->alsLeitung(['offset_days' => '14'])->status);
    }

    public function testZeitraumWirdGeprueft(): void
    {
        $this->assertSame(400, $this->alsLeitung(['start_date' => 'gestern'])->status);
        $this->assertSame(400, $this->alsLeitung(['start_date' => '2026-06-10', 'end_date' => '2026-06-01'])->status);
        $this->assertSame(400, $this->alsLeitung(['start_date' => '2000-01-01', 'end_date' => '2099-12-31'])->status);
        $this->assertSame(400, $this->alsLeitung(['employee_id' => ['x']])->status);
    }
}
