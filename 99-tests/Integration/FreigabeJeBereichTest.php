<?php
/**
 * Gestaffelte Freigabe: Eine Woche wird je Bereich freigegeben; Mitarbeiter
 * sehen nur Schichten freigegebener Bereiche. Die Teamleitung gibt nur ihre
 * eigenen Bereiche frei.
 */

declare(strict_types=1);

namespace Tests\Integration;

use WeekReleaseService;
use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class FreigabeJeBereichTest extends TestCase
{
    private const JAHR = 2026;
    private const KW = 20;

    private string $kasse;
    private string $lager;
    private array $paula;

    protected function setUp(): void
    {
        parent::setUp();
        $this->kasse = $this->createBereich('Kasse')['id'];
        $this->lager = $this->createBereich('Lager')['id'];
        $this->paula = $this->createMitarbeiter('Paula');
        foreach ([$this->kasse, $this->lager] as $bereich) {
            $schicht = (string)$this->createSchicht($bereich, ['year' => self::JAHR, 'week' => self::KW, 'name' => 'Früh ' . $bereich])['id'];
            $this->createZuweisung(self::JAHR, self::KW, $this->paula['id'], $schicht, '2026-05-11');
        }
        $this->setting('portal', 'mail_on_release_default', '0');
    }

    private function freigabe(array $user, string $aktion, array $input = [], array $params = []): ControllerAntwort
    {
        $this->alsBenutzer($user);
        $controller = new class($this->db) extends \WeekReleasesController { use EingabeSetzen; };
        $controller->setInput($input + ['send_email' => false]);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    private function eigeneSchichten(): array
    {
        $this->alsBenutzer(['id' => 'u-paula', 'username' => 'paula', 'role' => 'employee', 'employee_id' => $this->paula['id']]);
        $_GET = ['year' => (string)self::JAHR, 'week' => (string)self::KW];
        $controller = new class($this->db) extends \PortalController { use EingabeSetzen; };
        return array_column($this->antwort(fn() => $controller->getOwnShifts())->nutzdaten()['shifts'], 'area_name');
    }

    private function teamleitung(string $bereich): array
    {
        $this->db->prepare("INSERT INTO users (id, username, password_hash, role) VALUES ('u-tl', 'teamleitung', 'x', 'area_manager')")->execute();
        $this->db->prepare("INSERT INTO user_areas (user_id, area_id) VALUES ('u-tl', ?)")->execute([$bereich]);
        return ['id' => 'u-tl', 'username' => 'teamleitung', 'role' => 'area_manager'];
    }

    public function testMitarbeiterSiehtNurFreigegebeneBereiche(): void
    {
        $admin = $this->createAdmin();
        $this->assertSame([], $this->eigeneSchichten());

        $this->freigabe($admin, 'create', ['year' => self::JAHR, 'week' => self::KW, 'area_ids' => [$this->kasse]]);
        $this->assertSame(['Kasse'], $this->eigeneSchichten());

        // Ohne Angabe gibt Admin alle Bereiche frei
        $this->freigabe($admin, 'create', ['year' => self::JAHR, 'week' => self::KW]);
        $this->assertEqualsCanonicalizing(['Kasse', 'Lager'], $this->eigeneSchichten());
    }

    public function testTeamleitungGibtNurEigeneBereicheFrei(): void
    {
        $tl = $this->teamleitung($this->lager);

        $this->assertSame(403, $this->freigabe($tl, 'create', ['year' => self::JAHR, 'week' => self::KW, 'area_ids' => [$this->kasse]])->status);
        $this->assertSame(200, $this->freigabe($tl, 'create', ['year' => self::JAHR, 'week' => self::KW])->status);

        $this->assertSame([$this->lager], array_keys((new WeekReleaseService($this->db))->status(self::JAHR, self::KW)));
        $stand = $this->freigabe($tl, 'check', [], ['year' => self::JAHR, 'week' => self::KW])->nutzdaten();
        $this->assertSame([$this->lager => 'released'], $stand['areas']);
        $this->assertTrue($stand['all_released']);
    }

    public function testAenderungSetztNurIhrenBereichInDenBearbeitungsmodus(): void
    {
        $freigaben = new WeekReleaseService($this->db);
        $freigaben->release(self::JAHR, self::KW, [$this->kasse, $this->lager], 'admin');

        $freigaben->recordChange(self::JAHR, self::KW, $this->kasse, 'assignment_add', 'admin', $this->paula['id']);

        $this->assertSame([$this->kasse => 'draft', $this->lager => 'released'], $freigaben->status(self::JAHR, self::KW));
        $this->assertCount(1, $freigaben->pendingChanges(self::JAHR, self::KW, [$this->kasse]));
        $this->assertSame([], $freigaben->pendingChanges(self::JAHR, self::KW, [$this->lager]));
        // Bearbeitungsmodus bleibt sichtbar
        $this->assertEqualsCanonicalizing(['Kasse', 'Lager'], $this->eigeneSchichten());
    }

    public function testAenderungAnNichtFreigegebenemBereichWirdNichtProtokolliert(): void
    {
        $freigaben = new WeekReleaseService($this->db);
        $freigaben->release(self::JAHR, self::KW, [$this->kasse], 'admin');

        $freigaben->recordChange(self::JAHR, self::KW, $this->lager, 'assignment_add', 'admin');

        $this->assertSame([$this->kasse => 'released'], $freigaben->status(self::JAHR, self::KW));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM schedule_changes")->fetchColumn());
    }

    public function testOhneMailversandBleibenAenderungenOffenUndWerdenGemeldet(): void
    {
        $this->db->prepare("UPDATE employees SET email = 'paula@example.test' WHERE id = ?")->execute([$this->paula['id']]);
        $freigaben = new WeekReleaseService($this->db);
        $freigaben->release(self::JAHR, self::KW, [$this->kasse], 'admin');
        $freigaben->recordChange(self::JAHR, self::KW, $this->kasse, 'assignment_add', 'admin', $this->paula['id']);

        // Der fehlende Mailversand wird protokolliert, nicht ausgegeben
        $log = ini_set('error_log', '/dev/null');
        try {
            $antwort = $this->freigabe(['id' => 'admin', 'username' => 'admin', 'role' => 'admin'], 'reRelease', [
                'year' => self::JAHR, 'week' => self::KW,
                'notify_employees' => [['id' => $this->paula['id'], 'email' => 'fremd@example.test']],
            ]);
        } finally {
            ini_set('error_log', $log === false ? '' : $log);
        }

        $this->assertSame(0, $antwort->nutzdaten()['emails_sent']);
        $this->assertSame(1, $antwort->nutzdaten()['emails_failed']);
        $this->assertCount(1, $freigaben->pendingChanges(self::JAHR, self::KW, [$this->kasse]));
    }

    public function testBearbeitungsmodusMitBereichenAlsArray(): void
    {
        (new WeekReleaseService($this->db))->release(self::JAHR, self::KW, [$this->kasse, $this->lager], 'admin');
        $_GET = ['area_ids' => [$this->kasse]];

        $antwort = $this->freigabe($this->createAdmin(), 'delete', [], ['year' => self::JAHR, 'week' => self::KW]);

        $this->assertSame(200, $antwort->status);
        $this->assertSame([$this->kasse => 'draft', $this->lager => 'released'], (new WeekReleaseService($this->db))->status(self::JAHR, self::KW));
    }

    public function testBereicheAlsTextGebenNichtAlleBereicheFrei(): void
    {
        $antwort = $this->freigabe($this->createAdmin(), 'create', ['year' => self::JAHR, 'week' => self::KW, 'area_ids' => $this->kasse]);

        $this->assertSame(400, $antwort->status);
        $this->assertSame([], (new WeekReleaseService($this->db))->status(self::JAHR, self::KW));
    }

    public function testUngueltigeWocheIst400(): void
    {
        $admin = $this->createAdmin();
        $this->assertSame(400, $this->freigabe($admin, 'create', ['year' => 1, 'week' => 99])->status);
        $this->assertSame(400, $this->freigabe($admin, 'check', [], ['year' => '2026', 'week' => '54'])->status);
        $this->assertSame(400, $this->freigabe($admin, 'reRelease', ['year' => self::JAHR, 'week' => self::KW, 'notify_employees' => 'alle'])->status);
        $this->assertSame([], (new WeekReleaseService($this->db))->status(1, 99));
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }
}
