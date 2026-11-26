<?php
/**
 * Security Tests für die Display-Authentifizierung
 *
 * Testet den restriktiven Default:
 * - Bei Erstnutzung (keine Display-Config) ist keine PIN-Anmeldung möglich,
 *   nur Admin/Planer-Login
 * - PIN-Anmeldung erfordert konfigurierte IP-Beschränkung + erlaubte IP + PIN
 * - Eine PIN ohne IP-Beschränkung wird nicht angenommen
 * - Daten-Endpoints verlangen eine gültige Display-Session
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\ControllerAntwort;
use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class DisplayControllerHarness extends \DisplayController {
    use EingabeSetzen;
}

class DisplayAuthTest extends TestCase
{
    private DisplayControllerHarness $controller;

    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));

        $_SERVER['REMOTE_ADDR'] = '192.168.1.50';
        $this->controller = new DisplayControllerHarness($this->db, \Registry::get('auth'));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_DISPLAY_SESSION']);
        parent::tearDown();
    }

    private function setConfig(string $key, string $value): void
    {
        $this->setting('display', $key, $value);
    }

    private function getAuthInfo(): array
    {
        $antwort = $this->antwort(fn() => $this->controller->getAuthInfo());
        $this->assertSame(200, $antwort->status);
        return $antwort->nutzdaten();
    }

    // ==========================================
    // Erstnutzung (keine Config)
    // ==========================================

    public function testErstnutzungErlaubtKeinePinAnmeldung(): void
    {
        // Keine Display-Einstellungen vorhanden -> nur Passwort-Login
        $info = $this->getAuthInfo();

        $this->assertSame('password', $info['auth_method']);
        $this->assertFalse($info['pin_configured']);
        $this->assertFalse($info['ip_restriction_active']);
    }

    public function testPinAuthOhneKonfigurationWirdAbgelehnt(): void
    {
        $this->controller->setInput(['pin' => '123456']);

        $this->assertSame(403, $this->antwort(fn() => $this->controller->authenticate())->status, 'PIN-Auth ohne Konfiguration muss fehlschlagen');

        $count = (int)$this->db->query("SELECT COUNT(*) FROM display_sessions")->fetchColumn();
        $this->assertSame(0, $count, 'Es darf keine Session erstellt werden');
    }

    // ==========================================
    // PIN ohne IP-Beschränkung
    // ==========================================

    public function testDefaultPinOhneIpBeschraenkungWirdAbgelehnt(): void
    {
        $this->setConfig('pin', '123456');

        $info = $this->getAuthInfo();
        $this->assertSame('password', $info['auth_method'], 'Ohne IP-Beschränkung keine PIN-Anmeldung anbieten');

        $this->controller->setInput(['pin' => '123456']);
        $this->assertSame(403, $this->antwort(fn() => $this->controller->authenticate())->status, 'Default-PIN ohne IP-Beschränkung muss abgelehnt werden');
    }

    public function testPinAuthMitKorrekterKonfigurationFunktioniert(): void
    {
        $this->setConfig('allowed_ips', '192.168.1.0/24');
        $this->setConfig('pin', '567890');

        $info = $this->getAuthInfo();
        $this->assertSame('pin', $info['auth_method']);

        $this->controller->setInput(['pin' => '567890']);
        $r = $this->antwort(fn() => $this->controller->authenticate());
        $this->assertSame(200, $r->status);
        $this->assertNotEmpty($r->nutzdaten()['session_token']);
    }

    public function testAuthResponseLeaktKeinePinUndKeineIpAllowlist(): void
    {
        // Die an das Display gelieferte Config darf pin und
        // allowed_ips nicht enthalten — sonst wäre die PIN öffentlich.
        $this->setConfig('allowed_ips', '192.168.1.0/24');
        $this->setConfig('pin', '567890');

        $this->controller->setInput(['pin' => '567890']);
        $r = $this->antwort(fn() => $this->controller->authenticate());
        $this->assertSame(200, $r->status);
        $this->assertArrayHasKey('config', $r->nutzdaten());
        $this->assertArrayNotHasKey('pin', $r->nutzdaten()['config'], 'pin darf nicht ausgeliefert werden');
        $this->assertArrayNotHasKey('allowed_ips', $r->nutzdaten()['config'], 'allowed_ips darf nicht ausgeliefert werden');
    }

    public function testPinAuthVonFremderIpWirdAbgelehnt(): void
    {
        $this->setConfig('allowed_ips', '10.0.0.0/24');
        $this->setConfig('pin', '567890');
        $_SERVER['REMOTE_ADDR'] = '192.168.1.50';

        $this->controller->setInput(['pin' => '567890']);
        $this->assertSame(403, $this->antwort(fn() => $this->controller->authenticate())->status, 'PIN-Auth von fremder IP muss fehlschlagen');
    }

    public function testFalscherPinWirdAbgelehnt(): void
    {
        $this->setConfig('allowed_ips', '192.168.1.0/24');
        $this->setConfig('pin', '567890');

        $this->controller->setInput(['pin' => '000000']);
        $this->assertSame(401, $this->antwort(fn() => $this->controller->authenticate())->status, 'Falscher PIN muss abgelehnt werden');
    }

    public function testFalschePinsHabenEinenEigenenZaehler(): void
    {
        $this->setConfig('allowed_ips', '192.168.1.0/24');
        $this->setConfig('pin', '567890');

        $status = [];
        for ($i = 0; $i < 11; $i++) {
            $this->controller->setInput(['pin' => '000000']);
            $status[] = $this->antwort(fn() => $this->controller->authenticate())->status;
        }
        // Zehn Fehlversuche, dann ist die Adresse gesperrt, auch für den richtigen PIN
        $this->assertSame(array_fill(0, 10, 401), array_slice($status, 0, 10));
        $this->assertSame(429, $status[10]);
        $auth = new \Auth($this->db);
        $this->assertTrue($auth->isThrottled(10, 'display-pin'));
        $this->assertFalse($auth->isThrottled(1), 'Falsche PINs sperren nicht die Anmeldung aller hinter dieser Adresse');
        $this->assertSame(10, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'display_pin_failed'")->fetchColumn());
    }

    public function testPinHatEineTagesgrenze(): void
    {
        $this->setConfig('allowed_ips', '192.168.1.0/24');
        $this->setConfig('pin', '567890');
        // 30 Fehlversuche über den Tag verteilt, keiner in den letzten 15 Minuten
        $einfuegen = $this->db->prepare("INSERT INTO login_attempts (ip, attempted_at) VALUES (?, datetime('now', ?))");
        for ($i = 0; $i < 30; $i++) {
            $einfuegen->execute(['display-pin:' . $_SERVER['REMOTE_ADDR'], '-' . (20 + $i * 30) . ' minutes']);
        }

        $this->controller->setInput(['pin' => '567890']);
        $this->assertSame(429, $this->antwort(fn() => $this->controller->authenticate())->status, '429 erwartet');
    }

    public function testRichtigePinLoeschtNurFrischeFehlversuche(): void
    {
        $this->setConfig('allowed_ips', '192.168.1.0/24');
        $this->setConfig('pin', '567890');
        $schluessel = 'display-pin:' . $_SERVER['REMOTE_ADDR'];
        $einfuegen = $this->db->prepare("INSERT INTO login_attempts (ip, attempted_at) VALUES (?, datetime('now', ?))");
        $einfuegen->execute([$schluessel, '-2 minutes']);
        $einfuegen->execute([$schluessel, '-3 hours']);

        $this->controller->setInput(['pin' => '567890']);
        $this->assertSame(200, $this->antwort(fn() => $this->controller->authenticate())->status, 'angemeldet');

        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM login_attempts WHERE ip = '$schluessel'")->fetchColumn(),
            'Der Tippfehler von eben ist vergessen, der von vor drei Stunden zählt weiter auf die Tagesgrenze');
    }

    public function testPinInDerAdresseUndArraysWerdenNichtAngenommen(): void
    {
        $this->setConfig('allowed_ips', '192.168.1.0/24');
        $this->setConfig('pin', '567890');

        $_GET['pin'] = '567890';
        foreach ([[], ['token' => ['x']], ['username' => ['a'], 'password' => ['b']]] as $eingabe) {
            $this->controller->setInput($eingabe);
            $this->assertContains($this->antwort(fn() => $this->controller->authenticate())->status, [400, 401],
                'Weder Anmeldung noch Serverfehler');
        }
        unset($_GET['pin']);
    }

    // ==========================================
    // Passwort-Login (Sperre, 2FA, Passwortwechsel-Pflicht)
    // ==========================================

    private function createUser(array $overrides = []): array
    {
        $defaults = [
            'id' => 'user-' . uniqid(),
            'username' => 'display-user-' . uniqid(),
            'password' => 'Geheim123!',
            'role' => 'admin',
            'two_factor_enabled' => 0,
            'must_change_password' => 0,
            'locked_until' => null,
        ];
        $user = array_merge($defaults, $overrides);

        $stmt = $this->db->prepare("
            INSERT INTO users (id, username, email, password_hash, role, active,
                               must_change_password, two_factor_enabled, locked_until)
            VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)
        ");
        $stmt->execute([
            $user['id'],
            $user['username'],
            $user['username'] . '@test.local',
            password_hash($user['password'], PASSWORD_DEFAULT),
            $user['role'],
            $user['must_change_password'],
            $user['two_factor_enabled'],
            $user['locked_until'],
        ]);
        return $user;
    }

    private function authenticateWithPassword(array $user): ControllerAntwort
    {
        $this->controller->setInput([
            'username' => $user['username'],
            'password' => $user['passwort_eingabe'] ?? $user['password'],
        ]);
        return $this->antwort(fn() => $this->controller->authenticate());
    }

    public function testPasswortLoginFunktioniertFuerAdmin(): void
    {
        $user = $this->createUser();
        $result = $this->authenticateWithPassword($user);

        $this->assertSame(200, $result->status);
        $this->assertNotEmpty($result->nutzdaten()['session_token']);
    }

    public function testGesperrterAccountWirdAuchMitKorrektemPasswortAbgelehnt(): void
    {
        $user = $this->createUser([
            'locked_until' => gmdate('Y-m-d H:i:s', time() + 900),
        ]);
        $result = $this->authenticateWithPassword($user);

        // Wie bei der Anmeldung: neutrale Ablehnung, die Sperre wird nicht verraten
        $this->assertSame(401, $result->status);

        $count = (int)$this->db->query("SELECT COUNT(*) FROM display_sessions")->fetchColumn();
        $this->assertSame(0, $count, 'Es darf keine Display-Session erstellt werden');
    }

    public function testZweiFaktorUserKannSichNichtPerPasswortAnmelden(): void
    {
        $user = $this->createUser(['two_factor_enabled' => 1]);
        $result = $this->authenticateWithPassword($user);

        $this->assertSame(403, $result->status);
    }

    public function testPasswortZwangBlockiertDisplayLogin(): void
    {
        $user = $this->createUser(['must_change_password' => 1]);
        $result = $this->authenticateWithPassword($user);

        $this->assertSame(403, $result->status);
    }

    public function testFalschesPasswortZaehltAufDenLockoutZaehler(): void
    {
        $user = $this->createUser();
        $user['passwort_eingabe'] = 'falsches-passwort';
        $result = $this->authenticateWithPassword($user);

        $this->assertSame(401, $result->status);

        $stmt = $this->db->prepare("SELECT failed_login_attempts FROM users WHERE id = ?");
        $stmt->execute([$user['id']]);
        $this->assertSame(1, (int)$stmt->fetchColumn(),
            'Fehlversuch muss den Haupt-Login-Zähler erhöhen');
    }

    public function testErfolgreicherLoginSetztLockoutZaehlerZurueck(): void
    {
        $user = $this->createUser();
        $this->db->prepare("UPDATE users SET failed_login_attempts = 3 WHERE id = ?")
            ->execute([$user['id']]);

        $result = $this->authenticateWithPassword($user);
        $this->assertSame(200, $result->status);

        $stmt = $this->db->prepare("SELECT failed_login_attempts FROM users WHERE id = ?");
        $stmt->execute([$user['id']]);
        $this->assertSame(0, (int)$stmt->fetchColumn());
    }

    public function testMitarbeiterRolleHatKeinenDisplayZugang(): void
    {
        $user = $this->createUser(['role' => 'employee']);
        $result = $this->authenticateWithPassword($user);

        $this->assertSame(403, $result->status);
    }

    // ==========================================
    // Daten-Endpoints
    // ==========================================

    public function testGetDataOhneSessionWirdAbgelehnt(): void
    {
        unset($_SERVER['HTTP_X_DISPLAY_SESSION']);
        $this->assertSame(401, $this->antwort(fn() => $this->controller->getData())->status, 'getData ohne Session muss fehlschlagen');
    }

    public function testGetDataMitUngueltigerSessionWirdAbgelehnt(): void
    {
        $_SERVER['HTTP_X_DISPLAY_SESSION'] = 'ungueltiger-token';
        $this->assertSame(401, $this->antwort(fn() => $this->controller->getData())->status, 'getData mit ungültiger Session muss fehlschlagen');
    }

    // ==========================================
    // Sitzungen enden mit ihrem Ursprung
    // ==========================================

    private function sitzungGilt(string $sitzung): bool
    {
        $_SERVER['HTTP_X_DISPLAY_SESSION'] = $sitzung;
        $status = $this->antwort(fn() => $this->controller->getData())->status;
        $this->assertContains($status, [200, 401]);
        return $status === 200;
    }

    private function tokenAnmeldung(string $token): ControllerAntwort
    {
        $this->controller->setInput(['token' => $token]);
        $antwort = $this->antwort(fn() => $this->controller->authenticate());
        $this->assertSame(200, $antwort->status, 'Token-Anmeldung fehlgeschlagen');
        return $antwort;
    }

    public function testTokenSitzungEndetMitDemToken(): void
    {
        $this->db->exec("INSERT INTO display_tokens (token, name) VALUES ('" . \Auth::tokenHash('kiosk-token') . "', 'Kiosk')");
        $sitzung = $this->tokenAnmeldung('kiosk-token')->nutzdaten()['session_token'];
        $this->assertTrue($this->sitzungGilt($sitzung));

        $this->db->exec("UPDATE display_tokens SET active = 0 WHERE name = 'Kiosk'");
        $this->assertFalse($this->sitzungGilt($sitzung));
    }

    public function testTokenAnmeldungLiefertDieDisplayEinstellungen(): void
    {
        $this->setConfig('widget_birthdays', '0');
        $this->db->exec("INSERT INTO display_tokens (token, name, area_ids) VALUES ('" . \Auth::tokenHash('kiosk-token') . "', 'Kiosk', '[\"b-kasse\"]')");
        $config = $this->tokenAnmeldung('kiosk-token')->nutzdaten()['config'];

        $this->assertSame('0', $config['widget_birthdays']);
        $this->assertSame('1', $config['widget_clock']);
        $this->assertSame(['b-kasse'], $config['area_ids']);
        $this->assertArrayNotHasKey('pin', $config);
    }

    public function testPasswortSitzungEndetMitPasswortwechselUndSperre(): void
    {
        $user = $this->createUser();
        $sitzung = $this->authenticateWithPassword($user)->nutzdaten()['session_token'];
        $this->assertTrue($this->sitzungGilt($sitzung));

        $this->db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
            ->execute([password_hash('Neu!Geheim2026', PASSWORD_DEFAULT), $user['id']]);
        $this->assertFalse($this->sitzungGilt($sitzung));

        $zweite = $this->authenticateWithPassword(['passwort_eingabe' => 'Neu!Geheim2026'] + $user)->nutzdaten()['session_token'];
        $this->assertTrue($this->sitzungGilt($zweite));
        $this->db->prepare("UPDATE users SET active = 0 WHERE id = ?")->execute([$user['id']]);
        $this->assertFalse($this->sitzungGilt($zweite));
    }

    public function testNeuePinBeendetPinSitzungen(): void
    {
        $this->setConfig('allowed_ips', '192.168.1.0/24');
        $this->setConfig('pin', '471100');
        $this->controller->setInput(['pin' => '471100']);
        $r = $this->antwort(fn() => $this->controller->authenticate());
        $this->assertSame(200, $r->status, 'PIN-Anmeldung fehlgeschlagen');
        $sitzung = $r->nutzdaten()['session_token'];
        $this->assertTrue($this->sitzungGilt($sitzung));

        $this->alsBenutzer($this->createAdmin());
        $admin = new class($this->db) extends \DisplayAdminController { use EingabeSetzen; };
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $this->antwort(function () use ($admin) {
            (fn() => $this->input = ['pin' => '081500', 'allowed_ips' => '192.168.1.0/24'])->call($admin);
            return $admin->updateSettings();
        });
        $this->assertFalse($this->sitzungGilt($sitzung));
    }

    private function pinSitzung(): string
    {
        $this->setConfig('allowed_ips', '192.168.1.0/24');
        $this->setConfig('pin', '471100');
        $this->controller->setInput(['pin' => '471100']);
        $r = $this->antwort(fn() => $this->controller->authenticate());
        $this->assertSame(200, $r->status, 'PIN-Anmeldung fehlgeschlagen');
        return $r->nutzdaten()['session_token'];
    }

    public function testPinSitzungGiltNurVonErlaubterAdresse(): void
    {
        $sitzung = $this->pinSitzung();
        $this->assertTrue($this->sitzungGilt($sitzung));

        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $this->assertFalse($this->sitzungGilt($sitzung));
    }

    public function testSitzungInDerAdresseGiltNicht(): void
    {
        $_GET['session'] = $this->pinSitzung();
        try {
            $this->assertSame(401, $this->antwort(fn() => $this->controller->getData())->status,
                'Sitzung aus der Adresse darf nicht gelten');
        } finally {
            unset($_GET['session']);
        }
    }

    public function testUnvollstaendigesNetzGibtPinNichtFuerAlleFrei(): void
    {
        $this->setConfig('allowed_ips', '10.0.0.0/');
        $this->setConfig('pin', '471100');
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        $this->assertSame('password', $this->getAuthInfo()['auth_method']);
    }

    public function testUngueltigeIpEintraegeWerdenNichtGespeichert(): void
    {
        $this->alsBenutzer($this->createAdmin());
        $admin = new class($this->db) extends \DisplayAdminController { use EingabeSetzen; };
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        foreach (['10.0.0.0/', '192.168.1.0/40', 'fd00::/200', 'irgendwas'] as $eintrag) {
            $antwort = $this->antwort(function () use ($admin, $eintrag) {
                (fn() => $this->input = ['pin' => '081500', 'allowed_ips' => "192.168.1.5, $eintrag"])->call($admin);
                return $admin->updateSettings();
            });
            $this->assertSame(400, $antwort->status, $eintrag);
            $this->assertStringContainsString($eintrag, $antwort->fehler());
        }
        $this->assertFalse($this->storedSetting('display', 'allowed_ips'));
    }

    public function testDatenLiefernDieAktuellenEinstellungenDerSitzung(): void
    {
        $this->db->exec("INSERT INTO display_tokens (token, name, area_ids, theme) VALUES ('" . \Auth::tokenHash('kiosk-token') . "', 'Kiosk', '[\"b-kasse\"]', 'dark')");
        $_SERVER['HTTP_X_DISPLAY_SESSION'] = $this->tokenAnmeldung('kiosk-token')->nutzdaten()['session_token'];
        $this->setConfig('widget_clock', '0');

        $r = $this->antwort(fn() => $this->controller->getData());
        $this->assertSame(200, $r->status);
        $config = $r->nutzdaten()['config'];

        $this->assertSame('0', $config['widget_clock']);
        $this->assertSame('dark', $config['theme']);
        $this->assertSame(['b-kasse'], $config['area_ids']);
    }
}
