<?php
/**
 * Stammdaten der Mitarbeiter: Anlegen und Ändern prüfen dieselben Felder,
 * das Protokoll nennt jede Änderung.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class MitarbeiterEingabeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b-kasse', 'Kasse'), ('b-lager', 'Lager')");
    }

    private function rufe(string $aktion, array $input, array $params = []): ControllerAntwort
    {
        $controller = new class($this->db) extends \EmployeesController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    private function gueltig(array $abweichend = []): array
    {
        return $abweichend + [
            'id' => 'ma-neu', 'name' => 'Nina Neu', 'weekly_hours' => 30, 'area_ids' => ['b-kasse'],
            'work_days' => [1, 2], 'skip_user_creation' => true,
        ];
    }

    public static function ungueltig(): array
    {
        return [
            'ohne Namen' => [['name' => '  ']],
            'Name als Liste' => [['name' => ['Nina']]],
            'Stunden negativ' => [['weekly_hours' => -5]],
            'Stunden kein Wert' => [['weekly_hours' => 'viel']],
            'keine Arbeitstage' => [['work_days' => []]],
            'unbekannter Wochentag' => [['work_days' => [1, 'Feiertag']]],
            'unbekannter Bereich' => [['area_ids' => ['b-gibt-es-nicht']]],
            'Bereiche als Text' => [['area_ids' => 'b-kasse']],
            'ungültige E-Mail' => [['email' => 'keine-adresse']],
            'ungültiges Geburtsdatum' => [['birth_date' => '1990-02-30']],
            'Jahresurlaub zu hoch' => [['annual_leave_days' => 400]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ungueltig')]
    public function testAnlegenUndAendernPruefenDieselbenFelder(array $falsch): void
    {
        $this->assertSame(400, $this->rufe('create', $this->gueltig($falsch))->status);
        $this->assertFalse($this->db->query("SELECT 1 FROM employees WHERE id = 'ma-neu'")->fetchColumn());

        $this->assertSame(200, $this->rufe('create', $this->gueltig())->status);
        $this->assertSame(400, $this->rufe('update', $this->gueltig($falsch), ['id' => 'ma-neu'])->status);
    }

    public function testArbeitstageInDerReihenfolgeDerWoche(): void
    {
        $this->rufe('create', $this->gueltig(['work_days' => [5, 1, 1]]));
        $this->assertSame('1,5', $this->db->query("SELECT work_days FROM employees WHERE id = 'ma-neu'")->fetchColumn());
    }

    public function testProtokollNenntAlleGeaendertenFelder(): void
    {
        $this->rufe('create', $this->gueltig(['birth_date' => '1990-05-01']));

        $this->rufe('update', $this->gueltig([
            'area_ids' => ['b-kasse', 'b-lager'], 'work_days' => [1], 'can_lead' => true, 'birth_date' => '1991-05-01',
        ]), ['id' => 'ma-neu']);

        $eintrag = $this->db->query("SELECT old_data, new_data FROM audit_log WHERE action = 'employee_update'")->fetch(\PDO::FETCH_ASSOC);
        $neu = json_decode($eintrag['new_data'], true);
        $alt = json_decode($eintrag['old_data'], true);
        $this->assertSame(['area_ids', 'can_lead', 'work_days', 'birth_date'], array_keys($neu));
        $this->assertSame('1', $neu['work_days']);
        $this->assertSame('1,2', $alt['work_days']);
        $this->assertSame('geändert', $neu['birth_date']);
        $this->assertStringNotContainsString('1990', $eintrag['old_data']);
    }
}
