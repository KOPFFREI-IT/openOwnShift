<?php
/**
 * Urlaub und Abwesenheiten: Eingaben falschen Typs (Liste statt Text, Text
 * statt Zahl) und Wochen, die es nicht gibt, enden mit 400 invalid_input
 * statt mit einem PHP-Fehler oder einem still geklemmten Wert.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\ControllerAntwort;
use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class EingabetypenUrlaubTest extends TestCase
{
    private string $maId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->maId = $this->createMitarbeiter('Anna')['id'];
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    private function rufe(string $klasse, string $aktion, array $input = [], array $params = [], array $get = []): ControllerAntwort
    {
        $_GET = $get;
        $controller = match ($klasse) {
            'Urlaub' => new class($this->db) extends \LeaveController { use EingabeSetzen; },
            'UrlaubAdmin' => new class($this->db) extends \LeaveAdminController { use EingabeSetzen; },
            'Kontingent' => new class($this->db) extends \LeaveAllowancesController { use EingabeSetzen; },
            'Abwesenheiten' => new class($this->db) extends \AbsencesController { use EingabeSetzen; },
            'Typen' => new class($this->db) extends \AbsenceTypesController { use EingabeSetzen; },
            'Feiertage' => new class($this->db) extends \PublicHolidaysController { use EingabeSetzen; },
            'Betriebsferien' => new class($this->db) extends \CompanyHolidaysController { use EingabeSetzen; },
        };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    private function assertUngueltig(ControllerAntwort $antwort): void
    {
        $this->assertSame(400, $antwort->status, json_encode($antwort->daten, JSON_UNESCAPED_UNICODE));
        $this->assertSame('invalid_input', $antwort->code());
    }

    public function testUrlaubsantragDesMitarbeiters(): void
    {
        $this->alsBenutzer(['id' => 'u-anna', 'username' => 'anna', 'role' => 'employee', 'employee_id' => $this->maId]);

        $this->assertUngueltig($this->rufe('Urlaub', 'request', [
            'type_id' => 'vacation', 'start_date' => '2030-03-04', 'end_date' => '2030-03-05', 'note' => ['Urlaub'],
        ]));
        $this->assertUngueltig($this->rufe('Urlaub', 'request', [
            'type_id' => ['vacation'], 'start_date' => '2030-03-04', 'end_date' => '2030-03-05', 'note' => 'Urlaub',
        ]));
        $this->assertUngueltig($this->rufe('Urlaub', 'check', get: [
            'type_id' => 'vacation', 'start_date' => '2030-03-04', 'end_date' => '2030-03-05', 'half_day_start' => 'vielleicht',
        ]));
        $this->assertUngueltig($this->rufe('Urlaub', 'requestCancellation', ['reason' => ['weg']], ['id' => '1']));
        $this->assertUngueltig($this->rufe('Urlaub', 'myRequests', get: ['from' => ['2030-01-01'], 'to' => '2030-12-31']));
        $this->assertUngueltig($this->rufe('Urlaub', 'specialLeaveEnd', get: ['start_date' => '2030-03-04', 'reason_id' => ['1']]));
    }

    public function testJahrWirdNichtMehrGeklemmt(): void
    {
        $this->alsBenutzer(['id' => 'u-anna', 'username' => 'anna', 'role' => 'employee', 'employee_id' => $this->maId]);

        // Bisher wurde 3000 still zu 2100
        $this->assertUngueltig($this->rufe('Urlaub', 'allowance', get: ['year' => '3000']));
        $this->assertUngueltig($this->rufe('Urlaub', 'allowance', get: ['year' => 'abc']));
        $this->assertUngueltig($this->rufe('Urlaub', 'teamCalendar', get: ['year' => '1999']));
        $this->assertUngueltig($this->rufe('Urlaub', 'deadlineStatus', get: ['year' => 'nächstes']));
        $this->assertSame(200, $this->rufe('Urlaub', 'allowance', get: ['year' => '2030'])->status);
    }

    public function testUrlaubsverwaltung(): void
    {
        $this->assertUngueltig($this->rufe('UrlaubAdmin', 'listRequests', get: ['type_id' => ['vacation']]));
        $this->assertUngueltig($this->rufe('UrlaubAdmin', 'listRequests', get: ['page' => 'zwei']));
        // KW 54 gibt es nie, KW 53 nur in langen Jahren (2026 ja, 2025 nein)
        $this->assertUngueltig($this->rufe('UrlaubAdmin', 'listRequests', get: ['year' => '2026', 'week' => '54']));
        $this->assertUngueltig($this->rufe('UrlaubAdmin', 'listRequests', get: ['year' => '2025', 'week' => '53']));
        $this->assertSame(200, $this->rufe('UrlaubAdmin', 'listRequests', get: ['year' => '2026', 'week' => '53'])->status);

        $this->assertUngueltig($this->rufe('UrlaubAdmin', 'createBlackout', [
            'start_date' => '2030-07-01', 'end_date' => '2030-07-31', 'label' => ['Inventur'],
        ]));
        $this->assertUngueltig($this->rufe('UrlaubAdmin', 'areaAbsences', get: [
            'employee_id' => $this->maId, 'start_date' => '2030-07-01', 'end_date' => '2030-07-05', 'exclude_id' => 'x',
        ]));
    }

    public function testKontingente(): void
    {
        $this->assertUngueltig($this->rufe('Kontingent', 'create', ['employee_id' => $this->maId, 'year' => 2030, 'entitlement' => 'viel']));
        $this->assertUngueltig($this->rufe('Kontingent', 'create', ['employee_id' => [$this->maId], 'year' => 2030]));
        $this->assertUngueltig($this->rufe('Kontingent', 'list', get: ['year' => ['2030']]));
    }

    public function testAbwesenheitenDerPlanung(): void
    {
        $this->assertUngueltig($this->rufe('Abwesenheiten', 'listByWeek', params: ['year' => '2026', 'week' => '54']));
        $this->assertUngueltig($this->rufe('Abwesenheiten', 'listByWeek', params: ['year' => '2025', 'week' => '53']));
        $this->assertSame(200, $this->rufe('Abwesenheiten', 'listByWeek', params: ['year' => '2026', 'week' => '53'])->status);

        $this->assertUngueltig($this->rufe('Abwesenheiten', 'create', [
            'employee_id' => [$this->maId], 'type_id' => 'sick', 'start_date' => '2030-03-04', 'end_date' => '2030-03-05',
        ]));
        $this->assertUngueltig($this->rufe('Abwesenheiten', 'check', get: [
            'employee_id' => $this->maId, 'start_date' => '2030-03-04', 'end_date' => '2030-03-05', 'exclude_id' => 'x',
        ]));
    }

    public function testAbwesenheitstypenUndSonderurlaub(): void
    {
        $this->assertUngueltig($this->rufe('Typen', 'create', ['name' => ['Kur']]));
        $this->assertUngueltig($this->rufe('Typen', 'update', ['lead_time_days' => 'drei'], ['id' => 'vacation']));
        $this->assertUngueltig($this->rufe('Typen', 'update', ['has_allowance' => ['ja']], ['id' => 'vacation']));
        $this->assertUngueltig($this->rufe('Typen', 'createSpecialLeaveReason', ['label' => 'Umzug', 'days' => ['1']]));
    }

    public function testFeiertage(): void
    {
        $this->assertUngueltig($this->rufe('Feiertage', 'create', ['date' => '2030-05-01', 'name' => ['Tag der Arbeit']]));
        $this->assertUngueltig($this->rufe('Feiertage', 'create', ['date' => '2030-05-01', 'name' => 'Tag', 'state' => ['BE']]));
        $this->assertUngueltig($this->rufe('Feiertage', 'list', get: ['year' => 'abc']));
        $this->assertUngueltig($this->rufe('Feiertage', 'range', get: ['from' => ['2030-01-01'], 'to' => '2030-12-31']));
        $this->assertUngueltig($this->rufe('Feiertage', 'import', ['year' => 2030, 'dates_only' => '2030-05-01']));
    }

    public function testBetriebsferien(): void
    {
        $this->assertUngueltig($this->rufe('Betriebsferien', 'create', [
            'label' => 'Sommer', 'start_date' => '2030-08-01', 'end_date' => '2030-08-14',
            'applies_to_all' => false, 'employee_ids' => $this->maId,
        ]));
        $this->assertUngueltig($this->rufe('Betriebsferien', 'create', [
            'label' => ['Sommer'], 'start_date' => '2030-08-01', 'end_date' => '2030-08-14',
        ]));
        $this->assertUngueltig($this->rufe('Betriebsferien', 'range', get: ['from' => ['2030-08-01'], 'to' => '2030-08-14']));
    }
}
