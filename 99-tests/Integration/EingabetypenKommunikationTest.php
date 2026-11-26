<?php
/**
 * Eingabeprüfung für Nachrichten, Display, Portal, Kalender-Abo und
 * Wochenplan-Link: Falsche Typen (Liste statt Text, Text statt Zahl oder
 * Schalter) und Wochen, die es nicht gibt, enden mit 400 invalid_input
 * statt mit einem PHP-Fehler oder einer still angenommenen Woche.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\ControllerAntwort;
use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class EingabetypenKommunikationTest extends TestCase
{
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createAdmin();
        $this->alsBenutzer($this->admin);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        unset($_SERVER['HTTP_X_DISPLAY_SESSION'], $_SERVER['REMOTE_ADDR']);
        parent::tearDown();
    }

    /** Ruft eine Aktion mit Anfragekörper und Query auf */
    private function rufe(string $klasse, string $aktion, array $input = [], array $params = [], array $query = []): ControllerAntwort
    {
        $controller = match ($klasse) {
            'messages' => new class($this->db) extends \MessagesController { use EingabeSetzen; },
            'display' => new class($this->db) extends \DisplayController { use EingabeSetzen; },
            'display_admin' => new class($this->db) extends \DisplayAdminController { use EingabeSetzen; },
            'portal' => new class($this->db) extends \PortalController { use EingabeSetzen; },
            'calendar' => new class($this->db) extends \CalendarController { use EingabeSetzen; },
            'team_link' => new class($this->db) extends \TeamLinkController { use EingabeSetzen; },
        };
        $controller->setInput($input);
        $_GET = $query;
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    private function assertUngueltig(ControllerAntwort $antwort): void
    {
        $this->assertSame(400, $antwort->status, json_encode($antwort->daten));
        $this->assertSame('invalid_input', $antwort->code());
    }

    /** Konto mit Mitarbeiter, angemeldet */
    private function alsMitarbeiter(): array
    {
        $ma = $this->createMitarbeiter();
        $passwort = password_hash('Geheim123!', PASSWORD_DEFAULT);
        $this->db->prepare("INSERT INTO users (id, username, password_hash, role, employee_id) VALUES ('u-ma', 'ma', ?, 'employee', ?)")
            ->execute([$passwort, $ma['id']]);
        $user = ['id' => 'u-ma', 'username' => 'ma', 'role' => 'employee', 'employee_id' => $ma['id']];
        $this->alsBenutzer($user);
        return $user;
    }

    // Nachrichten

    public function testNachrichtMitListeStattTyp(): void
    {
        $this->assertUngueltig($this->rufe('messages', 'create', ['kind' => ['announcement'], 'title' => 'X']));
    }

    public function testNachrichtMitTextStattPrioritaet(): void
    {
        $this->assertUngueltig($this->rufe('messages', 'create', ['kind' => 'announcement', 'title' => 'X', 'priority' => 'hoch']));
    }

    public function testNachrichtMitTextStattSchalter(): void
    {
        $this->assertUngueltig($this->rufe('messages', 'create', ['kind' => 'announcement', 'title' => 'X', 'pinned' => 'vielleicht']));
    }

    public function testNachrichtMitListeStattBereich(): void
    {
        $this->assertUngueltig($this->rufe('messages', 'create', ['kind' => 'announcement', 'title' => 'X', 'area_id' => ['b1']]));
    }

    public function testNachrichtenListeMitListeStattTyp(): void
    {
        $this->assertUngueltig($this->rufe('messages', 'list', query: ['kind' => ['event']]));
    }

    public function testNotizenDerWocheKw54(): void
    {
        $this->assertUngueltig($this->rufe('messages', 'schedule', query: ['year' => '2026', 'week' => '54']));
        $this->assertUngueltig($this->rufe('messages', 'schedule', query: ['year' => '2025', 'week' => '53']));
        $this->assertSame(200, $this->rufe('messages', 'schedule', query: ['year' => '2026', 'week' => '53'])->status);
    }

    public function testRueckmeldungMitListeStattStatus(): void
    {
        $this->alsMitarbeiter();
        $this->assertUngueltig($this->rufe('messages', 'respond', ['status' => ['accepted']], ['id' => '1']));
    }

    // Display

    public function testDisplayAnmeldungMitListeStattPin(): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.168.1.50';
        $antwort = $this->rufe('display', 'authenticate', ['pin' => ['123456']]);
        $this->assertUngueltig($antwort);
        $this->assertSame('pin', $antwort->daten['error']['field'] ?? null);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM display_sessions")->fetchColumn());
    }

    public function testDisplayAnmeldungMitObjektStattToken(): void
    {
        $this->assertUngueltig($this->rufe('display', 'authenticate', ['token' => ['a' => 'b']]));
    }

    /** Sitzung eines Kiosk-Tokens für /display/data */
    private function displaySitzung(): void
    {
        $this->db->exec("INSERT INTO display_tokens (id, token, name) VALUES (1, '" . \Auth::tokenHash('kiosk') . "', 'Kiosk')");
        $this->db->exec("INSERT INTO display_sessions (session_token, expires_at, display_token_id) VALUES ('" . \Auth::tokenHash('sitzung') . "', datetime('now', '+1 hour'), 1)");
        $_SERVER['HTTP_X_DISPLAY_SESSION'] = 'sitzung';
    }

    public function testDisplayDatenKw54(): void
    {
        $this->displaySitzung();
        $this->assertUngueltig($this->rufe('display', 'getData', query: ['year' => '2026', 'week' => '54']));
        $this->assertUngueltig($this->rufe('display', 'getData', query: ['year' => '2026', 'week' => 'zehn']));
        $this->assertSame(200, $this->rufe('display', 'getData', query: ['year' => '2026', 'week' => '53'])->status);
        $this->assertSame(200, $this->rufe('display', 'getData')->status);
    }

    public function testDisplayDatenMitVerschachtelterBereichsliste(): void
    {
        $this->displaySitzung();
        $this->assertUngueltig($this->rufe('display', 'getData', query: ['area_ids' => [['1']]]));
        $this->assertUngueltig($this->rufe('display', 'getData', query: ['area_ids' => '[[1]]']));
        $this->assertSame(200, $this->rufe('display', 'getData', query: ['area_ids' => '1,2'])->status);
    }

    public function testDisplayTokenMitListeStattName(): void
    {
        $this->assertUngueltig($this->rufe('display_admin', 'createToken', ['name' => ['Kiosk']]));
    }

    public function testDisplayTokenMitTextStattGueltigkeit(): void
    {
        $this->assertUngueltig($this->rufe('display_admin', 'createToken', ['name' => 'Kiosk', 'expires_in_days' => 'lange']));
        $this->assertUngueltig($this->rufe('display_admin', 'createToken', ['name' => 'Kiosk', 'expires_in_days' => 4000]));
    }

    public function testDisplayTokenMitTextStattSchalter(): void
    {
        $this->db->exec("INSERT INTO display_tokens (id, token, name) VALUES (1, '" . \Auth::tokenHash('kiosk') . "', 'Kiosk')");
        $this->assertUngueltig($this->rufe('display_admin', 'updateToken', ['active' => 'vielleicht'], ['id' => '1']));
    }

    public function testDisplayEinstellungenMitListeStattPin(): void
    {
        $this->assertUngueltig($this->rufe('display_admin', 'updateSettings', ['pin' => ['123456'], 'allowed_ips' => '192.168.1.0/24']));
    }

    public function testUngueltigePinBeendetKeinePinSitzungen(): void
    {
        $this->db->exec("INSERT INTO display_sessions (session_token, expires_at) VALUES ('pin-sitzung', datetime('now', '+1 day'))");
        $antwort = $this->rufe('display_admin', 'updateSettings', ['pin' => '12ab', 'allowed_ips' => '127.0.0.1']);
        $this->assertSame(400, $antwort->status);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM display_sessions")->fetchColumn());

        // Gültig geändert: die PIN-Sitzungen enden
        $this->assertSame(200, $this->rufe('display_admin', 'updateSettings', ['pin' => '471100', 'allowed_ips' => '127.0.0.1'])->status);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM display_sessions")->fetchColumn());
    }

    // Portal

    public function testEigeneSchichtenKw54(): void
    {
        $this->alsMitarbeiter();
        $this->assertUngueltig($this->rufe('portal', 'getOwnShifts', query: ['year' => '2026', 'week' => '54']));
        $this->assertSame(200, $this->rufe('portal', 'getOwnShifts', query: ['year' => '2026', 'week' => '53'])->status);
    }

    public function testDienstplanImPortalKw54(): void
    {
        $this->alsMitarbeiter();
        $this->assertUngueltig($this->rufe('portal', 'getSchedule', query: ['year' => '2026', 'week' => '54']));
        $this->assertUngueltig($this->rufe('portal', 'getSchedule', query: ['year' => '1999', 'week' => '10']));
    }

    public function testEigeneAdresseMitListe(): void
    {
        $this->alsMitarbeiter();
        $this->assertUngueltig($this->rufe('portal', 'updateOwnProfile', ['email' => ['a@example.test'], 'password' => 'Geheim123!']));
    }

    public function testEigeneAdresseNullLoescht(): void
    {
        $user = $this->alsMitarbeiter();
        $this->assertSame(200, $this->rufe('portal', 'updateOwnProfile', ['email' => null, 'password' => 'Geheim123!'])->status);
        $stmt = $this->db->prepare("SELECT email FROM employees WHERE id = ?");
        $stmt->execute([$user['employee_id']]);
        $this->assertNull($stmt->fetchColumn());
    }

    // Kalender-Abo

    public function testKalenderAboMitTextStattSchalter(): void
    {
        $ma = $this->createMitarbeiter();
        $antwort = $this->rufe('calendar', 'toggleEmployeeAccess', ['allowed' => 'vielleicht'], ['employee_id' => $ma['id']]);
        $this->assertUngueltig($antwort);
        $this->assertSame(200, $this->rufe('calendar', 'toggleEmployeeAccess', ['allowed' => false], ['employee_id' => $ma['id']])->status);
        // Ein ausdrückliches null schaltet nicht um
        $this->assertUngueltig($this->rufe('calendar', 'toggleEmployeeAccess', ['allowed' => null], ['employee_id' => $ma['id']]));
        $this->assertSame(0, (int)$this->db->query("SELECT calendar_feed_allowed FROM employees WHERE id = '{$ma['id']}'")->fetchColumn());
    }

    // Wochenplan-Link

    public function testWochenplanLinkKw54(): void
    {
        $this->setting('general', 'team_link_token', \Auth::tokenHash('geheim'));
        $_SERVER['REMOTE_ADDR'] = '192.168.1.60';
        $this->assertUngueltig($this->rufe('team_link', 'publicWeek', ['token' => 'geheim', 'year' => '2026', 'week' => '54']));
        $this->assertUngueltig($this->rufe('team_link', 'publicWeek', ['token' => 'geheim', 'year' => '2026', 'week' => ['1']]));
        $this->assertUngueltig($this->rufe('team_link', 'publicWeek', ['token' => ['geheim']]));
        $antwort = $this->rufe('team_link', 'publicWeek', ['token' => 'geheim', 'year' => 2026, 'week' => 53]);
        $this->assertSame(200, $antwort->status);
        $this->assertSame(53, $antwort->nutzdaten()['week']);
    }
}
