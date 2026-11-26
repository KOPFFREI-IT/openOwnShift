<?php
/**
 * Eingaben falschen Typs (Liste statt Text, Text statt Zahl) bei Mitarbeitern,
 * Bereichen, Qualifikationen, Verfügbarkeitsregeln, Konten und Anmeldung enden
 * mit 400 invalid_input statt mit einem PHP-Fehler.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class EingabetypenMitarbeiterTest extends TestCase
{
    private string $mitarbeiterId;
    private string $bereichId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alsBenutzer($this->createAdmin());
        $this->mitarbeiterId = $this->createMitarbeiter('Erika Muster')['id'];
        $this->bereichId = $this->createBereich('Station')['id'];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    /** @param class-string $klasse */
    private function controller(string $klasse, array $eingabe): \BaseController
    {
        $controller = match ($klasse) {
            \EmployeesController::class => new class($this->db) extends \EmployeesController { use EingabeSetzen; },
            \AreasController::class => new class($this->db) extends \AreasController { use EingabeSetzen; },
            \QualificationsController::class => new class($this->db) extends \QualificationsController { use EingabeSetzen; },
            \AvailabilityRulesController::class => new class($this->db) extends \AvailabilityRulesController { use EingabeSetzen; },
            \UserController::class => new class($this->db) extends \UserController { use EingabeSetzen; },
            \AuthController::class => new class($this->db) extends \AuthController { use EingabeSetzen; },
        };
        $controller->setInput($eingabe);
        return $controller;
    }

    private function assertUngueltig(string $klasse, string $aktion, array $params, array $eingabe, array $query = []): void
    {
        $_GET = $query;
        $controller = $this->controller($klasse, $eingabe);
        $antwort = $this->antwort(fn() => $controller->$aktion($params));
        $this->assertSame(400, $antwort->status, json_encode($antwort->daten, JSON_UNESCAPED_UNICODE));
        $this->assertSame('invalid_input', $antwort->code());
    }

    public static function falscheEingaben(): array
    {
        $mitarbeiter = ['id' => 'neu-1', 'name' => 'Neu', 'weekly_hours' => 20];
        return [
            'Mitarbeiter: Name als Liste' => [\EmployeesController::class, 'create', [], ['name' => ['Neu']] + $mitarbeiter],
            'Mitarbeiter: Stunden als Text' => [\EmployeesController::class, 'create', [], ['weekly_hours' => 'viele'] + $mitarbeiter],
            'Mitarbeiter: Jahresurlaub als Liste' => [\EmployeesController::class, 'create', [], $mitarbeiter + ['annual_leave_days' => [30]]],
            'Mitarbeiter: Arbeitstage als Text' => [\EmployeesController::class, 'create', [], $mitarbeiter + ['work_days' => '1,2']],
            'Mitarbeiter: Schalter als Text' => [\EmployeesController::class, 'create', [], $mitarbeiter + ['can_lead' => 'vielleicht']],
            'Mitarbeiter: Benutzername als Liste' => [\EmployeesController::class, 'create', [], $mitarbeiter + ['username' => ['a'], 'password' => 'x']],
            'Mitarbeiter: Qualifikation als Text' => [\EmployeesController::class, 'create', [], $mitarbeiter + ['qualifications' => ['erste-hilfe']]],
            'Mitarbeiter: Qualifikations-ID als Liste' => [\EmployeesController::class, 'create', [], $mitarbeiter + ['qualifications' => [['id' => [1]]]]],
            'Mitarbeiter ändern: Name als Liste' => [\EmployeesController::class, 'update', ['id' => '{ma}'], ['name' => ['Erika'], 'weekly_hours' => 20]],
            'Mitarbeiterliste: Filter als Liste' => [\EmployeesController::class, 'list', [], [], ['active_only' => ['0']]],
            'Konto zum Mitarbeiter: Rolle als Liste' => [\EmployeesController::class, 'createUserAccount', ['id' => '{ma}'], ['username' => 'erika', 'password' => 'x', 'role' => ['admin']]],
            'Bereich: Name als Liste' => [\AreasController::class, 'create', [], ['name' => ['Station 2']]],
            'Bereich: Farbe als Liste' => [\AreasController::class, 'create', [], ['name' => 'Station 2', 'color' => ['#fff']]],
            'Bereich: Zuordnung als Text' => [\AreasController::class, 'bulkEmployees', ['id' => 'b-1'], ['add' => 'ma-1']],
            'Bereich: Pool-Mitglieder als Text' => [\AreasController::class, 'updatePool', ['id' => 'b-1', 'kind' => 'weekend'], ['employee_ids' => 'ma-1']],
            'Bereich: Pool-Filter als Liste' => [\AreasController::class, 'getPool', ['id' => 'b-1', 'kind' => 'weekend'], [], ['eligible' => ['true']]],
            'Qualifikation: Name als Liste' => [\QualificationsController::class, 'create', [], ['name' => ['Erste Hilfe']]],
            'Qualifikation: Pflicht als Text' => [\QualificationsController::class, 'create', [], ['name' => 'Erste Hilfe', 'required' => 'vielleicht']],
            'Verfügbarkeit: Mitarbeiter als Liste' => [\AvailabilityRulesController::class, 'create', [], ['employee_id' => ['{ma}'], 'kind' => 'weekday', 'weekdays' => [1]]],
            'Verfügbarkeit: Art als Liste' => [\AvailabilityRulesController::class, 'create', [], ['employee_id' => '{ma}', 'kind' => ['weekday'], 'weekdays' => [1]]],
            'Verfügbarkeit: Gültigkeit als Liste' => [\AvailabilityRulesController::class, 'create', [], ['employee_id' => '{ma}', 'kind' => 'weekday', 'weekdays' => [1], 'valid_from' => ['2026-01-01']]],
            'Verfügbarkeiten: Filter als Liste' => [\AvailabilityRulesController::class, 'list', [], [], ['employee_id' => ['{ma}']]],
            'Konto: Benutzername als Liste' => [\UserController::class, 'create', [], ['username' => ['neu'], 'password' => 'Geheim-123456', 'role' => 'employee']],
            'Konto: Mitarbeiter als Liste' => [\UserController::class, 'create', [], ['username' => 'neu', 'password' => 'Geheim-123456', 'role' => 'employee', 'employee_id' => ['{ma}']]],
            'Konto: Passwortwechsel als Text' => [\UserController::class, 'create', [], ['username' => 'neu', 'password' => 'Geheim-123456', 'role' => 'employee', 'must_change_password' => 'ja']],
            'Konto ändern: Rolle als Liste' => [\UserController::class, 'update', ['id' => 'admin-x'], ['role' => ['admin']]],
            'Reset-Token als Liste' => [\AuthController::class, 'validateResetToken', [], [], ['token' => ['abc']]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('falscheEingaben')]
    public function testFalscherTypEndetMit400(string $klasse, string $aktion, array $params, array $eingabe, array $query = []): void
    {
        // Platzhalter für IDs, die erst im setUp entstehen
        $ersetze = function (mixed $wert) use (&$ersetze): mixed {
            if (is_array($wert)) {
                return array_map($ersetze, $wert);
            }
            return match ($wert) {
                '{ma}' => $this->mitarbeiterId,
                'b-1' => $this->bereichId,
                'admin-x' => (string)$this->db->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1")->fetchColumn(),
                default => $wert,
            };
        };
        $this->assertUngueltig($klasse, $aktion, $ersetze($params), $ersetze($eingabe), $ersetze($query));
    }

    public function testGueltigeEingabenBleibenGueltig(): void
    {
        $controller = $this->controller(\EmployeesController::class, [
            'id' => 'neu-2', 'name' => 'Neu', 'weekly_hours' => '7.5', 'annual_leave_days' => '', 'work_days' => ['1', 2],
            'can_lead' => true, 'qualifications' => [], 'email' => '',
        ]);
        $this->assertSame(200, $this->antwort(fn() => $controller->create([]))->status);
        $zeile = $this->db->query("SELECT weekly_hours, annual_leave_days, work_days, can_lead, email FROM employees WHERE id = 'neu-2'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertEquals(['weekly_hours' => 7.5, 'annual_leave_days' => null, 'work_days' => '1,2', 'can_lead' => 1, 'email' => null], $zeile);

        // Wochenstunden leer bleiben ein Eingabefehler, ein fehlendes Feld bedeutet 0
        $leer = $this->controller(\EmployeesController::class, ['id' => 'neu-3', 'name' => 'Leer', 'weekly_hours' => '']);
        $this->assertSame(400, $this->antwort(fn() => $leer->create([]))->status);

        $_GET = ['employee_id' => $this->mitarbeiterId];
        $liste = $this->controller(\AvailabilityRulesController::class, []);
        $this->assertSame(200, $this->antwort(fn() => $liste->list([]))->status);
    }

    public function testUngueltigerSchalterBeimAnlegenSchreibtNichts(): void
    {
        foreach (['send_invitation_email' => 'yes', 'must_change_password' => 'ja'] as $feld => $wert) {
            $id = 'halb-' . $feld;
            $controller = $this->controller(\EmployeesController::class, [
                'id' => $id, 'name' => 'Halb ' . $feld, 'weekly_hours' => 20,
                'username' => 'halb_' . $feld, 'password' => 'Halb#Anlegen2026', $feld => $wert,
            ]);
            $antwort = $this->antwort(fn() => $controller->create([]));
            $this->assertSame(400, $antwort->status, $feld);
            $this->assertSame('invalid_input', $antwort->code());
            $this->assertFalse($this->db->query("SELECT 1 FROM employees WHERE id = '$id'")->fetchColumn(), "$feld: kein Mitarbeiter");
            $this->assertFalse($this->db->query("SELECT 1 FROM users WHERE username = 'halb_$feld'")->fetchColumn(), "$feld: kein Konto");
        }
    }
}
