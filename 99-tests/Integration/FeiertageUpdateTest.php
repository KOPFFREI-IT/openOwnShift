<?php
/**
 * PublicHolidaysController::create() und update() validieren Format,
 * Pflichtfelder und Duplikate (inkl. NULL-Bundesland und wiederkehrender
 * Feiertage), update() nimmt den eigenen Eintrag von der Duplikatprüfung aus.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class FeiertageHarness extends \PublicHolidaysController {
    use EingabeSetzen;
}

class FeiertageUpdateTest extends TestCase
{
    private FeiertageHarness $controller;
    private int $idA;
    private int $idB;

    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
        \Registry::set('currentUser', ['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");

        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO public_holidays (date, name, state) VALUES ('2026-01-01','Neujahr', NULL)");
        $this->idA = (int)$this->db->lastInsertId();
        $this->db->exec("INSERT INTO public_holidays (date, name, state) VALUES ('2026-12-25','Weihnachten', NULL)");
        $this->idB = (int)$this->db->lastInsertId();

        $this->controller = new FeiertageHarness($this->db);
    }

    protected function tearDown(): void
    {
        \Registry::set('currentUser', null);
        parent::tearDown();
    }

    public function testUpdateAufBestehendesDatumWirdAbgelehnt(): void
    {
        // A auf B's Datum (bundesweit) -> Duplikat
        $this->controller->setInput(['date' => '2026-12-25', 'name' => 'Neujahr']);
        $this->assertSame(409, $this->antwort(fn() => $this->controller->update(['id' => $this->idA]))->status, 'Erwartete 409');
    }

    public function testUpdateMitUngueltigemDatumWirdAbgelehnt(): void
    {
        $this->controller->setInput(['date' => '01.01.2026', 'name' => 'Neujahr']);
        $this->assertSame(400, $this->antwort(fn() => $this->controller->update(['id' => $this->idA]))->status, 'Erwartete 400');
    }

    public function testUpdateDesEigenenEintragsBleibtMoeglich(): void
    {
        // Gleicher Eintrag, nur Name/Datum leicht ändern -> darf NICHT als Duplikat gelten
        $this->controller->setInput(['date' => '2026-01-01', 'name' => 'Neujahrstag']);
        $this->assertSame(200, $this->antwort(fn() => $this->controller->update(['id' => $this->idA]))->status, 'Erwartete success');
        $name = $this->db->query("SELECT name FROM public_holidays WHERE id={$this->idA}")->fetchColumn();
        $this->assertSame('Neujahrstag', $name);
    }

    private function lege(array $input): int
    {
        $this->controller->setInput($input);
        return $this->antwort(fn() => $this->controller->create())->status;
    }

    public function testAnlegenAmTagEinesWiederkehrendenFeiertags(): void
    {
        $this->db->exec("INSERT INTO public_holidays (date, name, recurring) VALUES ('2024-10-03', 'Tag der Deutschen Einheit', 1)");

        $this->assertSame(409, $this->lege(['date' => '2027-10-03', 'name' => 'Einheit']));
        $this->assertSame(409, $this->lege(['date' => '2027-10-03', 'name' => 'Einheit', 'state' => 'BY']));
    }

    public function testAnlegenNebenBundesweitemFeiertag(): void
    {
        // Am Datum eines bundesweiten Feiertags auch nicht für ein Bundesland
        $this->assertSame(409, $this->lege(['date' => '2026-12-25', 'name' => 'Weihnachten', 'state' => 'BY']));
        // Anderes Bundesland, anderer Tag: erlaubt
        $this->db->exec("INSERT INTO public_holidays (date, name, state) VALUES ('2026-11-01', 'Allerheiligen', 'BY')");
        $this->assertSame(200, $this->lege(['date' => '2026-11-01', 'name' => 'Allerheiligen', 'state' => 'BW']));
    }
}
