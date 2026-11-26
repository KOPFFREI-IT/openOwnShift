<?php
/**
 * Dienstplan: Schichtgruppen gelten für Team und Leitung zusammen, ungültige
 * Eingaben enden mit 400 statt mit einem Fehler des Servers.
 */

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class DienstplanEingabenTest extends TestCase
{
    private string $ma;
    private string $variante1;
    private string $variante2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $bereich = $this->createBereich('B1')['id'];
        $this->ma = $this->createMitarbeiter('Lea Leitung')['id'];
        $this->variante1 = (string)$this->createSchicht($bereich, ['year' => 2026, 'week' => 20, 'start_time' => '06:00', 'end_time' => '10:00', 'needs_lead' => 1])['id'];
        $this->variante2 = (string)$this->createSchicht($bereich, ['year' => 2026, 'week' => 20, 'start_time' => '14:00', 'end_time' => '18:00', 'needs_lead' => 1])['id'];
        $this->db->prepare("UPDATE shifts SET group_id = 'grp_test' WHERE id IN (?, ?)")->execute([$this->variante1, $this->variante2]);
    }

    private function rufe(string $aktion, array $input = [], array $params = []): ControllerAntwort
    {
        $controller = new class($this->db) extends \AssignmentsController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    private function eintrag(string $schicht, array $werte = []): array
    {
        return $werte + ['year' => 2026, 'week' => 20, 'shift_id' => $schicht, 'date' => '2026-05-11'];
    }

    public function testLeitungUndTeamInVariantenDerselbenGruppeSchliessenSichAus(): void
    {
        $this->assertSame(200, $this->rufe('addLead', $this->eintrag($this->variante1, ['employee_id' => $this->ma]))->status);

        $team = $this->rufe('add', $this->eintrag($this->variante2, ['employee_id' => $this->ma]));
        $this->assertSame(409, $team->status);
        $this->assertStringContainsString('anderen Variante', $team->fehler());

        $this->rufe('removeLead', $this->eintrag($this->variante1, ['employee_id' => $this->ma]));
        $this->assertSame(200, $this->rufe('add', $this->eintrag($this->variante2, ['employee_id' => $this->ma]))->status);
        $this->assertSame(409, $this->rufe('addLead', $this->eintrag($this->variante1, ['employee_id' => $this->ma]))->status);
    }

    public static function ungueltigeZuweisungen(): iterable
    {
        yield 'Jahr als Text' => [['year' => 'abc']];
        yield 'KW 99' => [['week' => 99]];
        yield 'Mitarbeiter als Liste' => [['employee_id' => ['x']]];
        yield 'Datum ohne Format' => [['date' => '11.05.2026']];
        yield 'ohne Schicht' => [['shift_id' => '']];
    }

    #[DataProvider('ungueltigeZuweisungen')]
    public function testUngueltigeZuweisungIst400(array $werte): void
    {
        $eingabe = $werte + $this->eintrag($this->variante1, ['employee_id' => $this->ma]);
        $this->assertSame(400, $this->rufe('add', $eingabe)->status);
        $this->assertSame(400, $this->rufe('remove', $eingabe)->status);
    }

    public function testUngueltigeWocheIst400(): void
    {
        $this->assertSame(400, $this->rufe('getWeek', [], ['year' => 'abc', 'week' => '1'])->status);
        $this->assertSame(400, $this->rufe('list', [], ['year' => '2026', 'week' => '54'])->status);
        $this->assertSame(400, $this->rufe('listLeads', [], ['year' => '1', 'week' => '1'])->status);
        $this->assertSame(200, $this->rufe('getWeek', [], ['year' => '2026', 'week' => '53'])->status);
    }
}
