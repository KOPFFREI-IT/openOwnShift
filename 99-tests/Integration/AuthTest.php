<?php
/**
 * Anmeldung, Sitzungen, Sperre nach Fehlversuchen, Passwortänderung,
 * Passwort-Reset und Berechtigungen (api/core/Auth.php).
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class AuthTest extends TestCase
{
    private const PASSWORT = 'Sicher#2026';

    private \Auth $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->auth = \Registry::get('auth');
    }

    private function benutzer(string $username, array $felder = []): string
    {
        $id = 'u-' . $username;
        $daten = array_merge([
            'id' => $id,
            'username' => $username,
            'password_hash' => password_hash(self::PASSWORT, PASSWORD_DEFAULT),
            'role' => 'planner',
            'active' => 1,
            'must_change_password' => 0,
        ], $felder);
        $spalten = implode(', ', array_keys($daten));
        $platzhalter = implode(', ', array_fill(0, count($daten), '?'));
        $this->db->prepare("INSERT INTO users ({$spalten}) VALUES ({$platzhalter})")->execute(array_values($daten));
        return $id;
    }

    private function feld(string $userId, string $spalte): mixed
    {
        $stmt = $this->db->prepare("SELECT {$spalte} FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        return $stmt->fetchColumn();
    }

    // --- Anmeldung und Sitzung ---

    public function testLoginLiefertGueltigeSitzung(): void
    {
        $this->benutzer('anna');

        $ergebnis = $this->auth->login('anna', self::PASSWORT);

        $this->assertTrue($ergebnis['success']);
        $user = $this->auth->verifySession($ergebnis['token']);
        $this->assertSame('anna', $user['username']);
        $this->assertSame('planner', $user['role']);
    }

    public function testLoginMitEmailStattBenutzername(): void
    {
        $this->benutzer('anna', ['email' => 'anna@example.com']);

        $this->assertTrue($this->auth->login('anna@example.com', self::PASSWORT)['success']);
    }

    public function testFalschesPasswortWirdAbgelehntUndGezaehlt(): void
    {
        $id = $this->benutzer('anna');

        $ergebnis = $this->auth->login('anna', 'falsch');

        $this->assertFalse($ergebnis['success']);
        $this->assertSame(1, (int)$this->feld($id, 'failed_login_attempts'));
    }

    public function testKontoWirdNachMaximalenFehlversuchenGesperrt(): void
    {
        $id = $this->benutzer('anna');
        $max = (int)\Settings::get($this->db, 'general', 'max_login_attempts');

        for ($i = 0; $i < $max; $i++) {
            $this->auth->login('anna', 'falsch');
        }

        $this->assertNotNull($this->feld($id, 'locked_until'));
        $ergebnis = $this->auth->login('anna', self::PASSWORT);
        $this->assertFalse($ergebnis['success'], 'Auch das richtige Passwort muss während der Sperre abgelehnt werden');
        $this->assertSame(t('auth.login_failed_generic'), $ergebnis['error'], 'Gleiche Meldung wie bei falschem Passwort');
    }

    public function testAbgelaufeneSperreErlaubtLoginUndSetztZaehlerZurueck(): void
    {
        $id = $this->benutzer('anna', [
            'failed_login_attempts' => 5,
            'locked_until' => gmdate('Y-m-d H:i:s', time() - 60),
        ]);

        $this->assertTrue($this->auth->login('anna', self::PASSWORT)['success']);
        $this->assertSame(0, (int)$this->feld($id, 'failed_login_attempts'));
        $this->assertNull($this->feld($id, 'locked_until'));
    }

    public function testFehlversuchNachAbgelaufenerSperreSperrtNichtSofortWieder(): void
    {
        $id = $this->benutzer('anna', [
            'failed_login_attempts' => 5,
            'locked_until' => gmdate('Y-m-d H:i:s', time() - 60),
        ]);

        $this->auth->login('anna', 'falsch');

        $this->assertSame(1, (int)$this->feld($id, 'failed_login_attempts'), 'Nach der Sperre beginnt die Zählung neu');
        $this->assertNull($this->feld($id, 'locked_until'));
        $this->assertTrue($this->auth->login('anna', self::PASSWORT)['success'],
            'Ein einzelner Fehlversuch darf das Konto nicht erneut sperren');
    }

    public function testZaehlerJeZweckSindGetrennt(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        for ($i = 0; $i < 20; $i++) {
            $this->auth->recordFailedAttempt('team_link');
        }

        $this->assertTrue($this->auth->isThrottled(counter: 'team_link'));
        $this->assertFalse($this->auth->isThrottled(), 'Ungültige Team-Links dürfen die Anmeldung nicht sperren');
    }

    public function testBenutzernameDarfNichtDieEMailEinesAnderenKontosSein(): void
    {
        $this->benutzer('anna', ['email' => 'anna@example.com']);

        $ergebnis = $this->auth->createUser(['username' => 'Anna@Example.com', 'password' => 'Neu#Konto2026', 'role' => 'employee']);

        $this->assertFalse($ergebnis['success']);
        $this->assertSame('Benutzername bereits vergeben', $ergebnis['error']);
        $this->assertFalse($this->auth->validateNewUser(['username' => 'anna@example.com'])['valid']);

        // Und umgekehrt: keine E-Mail-Adresse, die ein anderes Konto als Benutzername führt
        $this->benutzer('bob@example.com');
        $ergebnis = $this->auth->createUser(['username' => 'carla', 'email' => 'Bob@example.com', 'password' => 'Neu#Konto2026', 'role' => 'employee']);
        $this->assertFalse($ergebnis['success']);
        $this->assertSame('E-Mail bereits vergeben', $ergebnis['error']);
    }

    public function testLoginMit2FASetztFehlversucheErstNachCodePruefungZurueck(): void
    {
        $id = $this->benutzer('anna', ['two_factor_enabled' => 1, 'failed_login_attempts' => 3]);

        $this->assertTrue($this->auth->login('anna', self::PASSWORT)['success']);

        $this->assertSame(3, (int)$this->feld($id, 'failed_login_attempts'),
            'Mit gültigem Passwort allein darf der Zähler nicht zurückgesetzt werden');
    }

    public function testInaktiverBenutzerKannSichNichtAnmelden(): void
    {
        $this->benutzer('anna', ['active' => 0]);

        $this->assertFalse($this->auth->login('anna', self::PASSWORT)['success']);
    }

    public function testBenutzerEinesInaktivenMitarbeitersKannSichNichtAnmelden(): void
    {
        $ma = $this->createMitarbeiter('Anna');
        $this->db->prepare("UPDATE employees SET active = 0 WHERE id = ?")->execute([$ma['id']]);
        $this->benutzer('anna', ['role' => 'employee', 'employee_id' => $ma['id']]);

        $this->assertFalse($this->auth->login('anna', self::PASSWORT)['success']);
    }

    public function testSitzungEndetMitDeaktivierungDesMitarbeiters(): void
    {
        $ma = $this->createMitarbeiter('Anna');
        $this->benutzer('anna', ['role' => 'employee', 'employee_id' => $ma['id']]);
        $token = $this->auth->login('anna', self::PASSWORT)['token'];
        $this->assertNotFalse($this->auth->verifySession($token));

        $this->db->prepare("UPDATE employees SET active = 0 WHERE id = ?")->execute([$ma['id']]);

        $this->assertFalse($this->auth->verifySession($token));
    }

    public function testUnbekannterUndFalschesPasswortGebenDieselbeMeldung(): void
    {
        $this->benutzer('anna');

        $unbekannt = $this->auth->login('niemand', self::PASSWORT);
        $falsch = $this->auth->login('anna', 'falsch');

        $this->assertSame($unbekannt['error'], $falsch['error']);
    }

    public function testLogoutBeendetSitzung(): void
    {
        $this->benutzer('anna');
        $token = $this->auth->login('anna', self::PASSWORT)['token'];

        $this->auth->logout($token);

        $this->assertFalse($this->auth->verifySession($token));
    }

    public function testAbgelaufeneSitzungIstUngueltig(): void
    {
        $this->benutzer('anna');
        $token = $this->auth->login('anna', self::PASSWORT)['token'];
        $this->db->prepare("UPDATE user_sessions SET expires_at = ? WHERE token = ?")
            ->execute([gmdate('Y-m-d H:i:s', time() - 1), \Auth::tokenHash($token)]);

        $this->assertFalse($this->auth->verifySession($token));
    }

    public function testSitzungEinesDeaktiviertenBenutzersIstUngueltig(): void
    {
        $id = $this->benutzer('anna');
        $token = $this->auth->login('anna', self::PASSWORT)['token'];
        $this->db->prepare("UPDATE users SET active = 0 WHERE id = ?")->execute([$id]);

        $this->assertFalse($this->auth->verifySession($token));
    }

    // --- Passwort ändern und zurücksetzen ---

    public function testPasswortAendernVerlangtDasAltePasswort(): void
    {
        $id = $this->benutzer('anna');

        $ergebnis = $this->auth->changePassword($id, 'falsch', 'Neues#Passwort1');

        $this->assertFalse($ergebnis['success']);
        $this->assertTrue($this->auth->login('anna', self::PASSWORT)['success']);
    }

    public function testPasswortAendernBeendetAndereSitzungen(): void
    {
        $id = $this->benutzer('anna');
        $andere = $this->auth->login('anna', self::PASSWORT)['token'];
        $aktuelle = $this->auth->login('anna', self::PASSWORT)['token'];

        $this->assertTrue($this->auth->changePassword($id, self::PASSWORT, 'Neues#Passwort1', $aktuelle)['success']);

        $this->assertFalse($this->auth->verifySession($andere));
        $this->assertNotFalse($this->auth->verifySession($aktuelle), 'Die eigene Sitzung bleibt bestehen');
    }

    public function testPasswortAendernPrueftKomplexitaet(): void
    {
        $id = $this->benutzer('anna');

        $this->assertFalse($this->auth->changePassword($id, self::PASSWORT, 'kurz')['success']);
        $this->assertFalse($this->auth->changePassword($id, self::PASSWORT, 'ohnesonderzeichen1A')['success']);
        $this->assertFalse($this->auth->changePassword($id, self::PASSWORT, 'Anna#2026xyz')['success'],
            'Passwort darf den Benutzernamen nicht enthalten');
    }

    public function testPasswortAendernHebtPasswortzwangAuf(): void
    {
        $id = $this->benutzer('anna', ['must_change_password' => 1]);

        $this->assertTrue($this->auth->changePassword($id, self::PASSWORT, 'Neues#Passwort1')['success']);

        $this->assertSame(0, (int)$this->feld($id, 'must_change_password'));
        $this->assertTrue($this->auth->login('anna', 'Neues#Passwort1')['success']);
        $this->assertFalse($this->auth->login('anna', self::PASSWORT)['success']);
    }

    public function testPasswortResetSetztPasswortEntsperrtUndBeendetSitzungen(): void
    {
        $id = $this->benutzer('anna', ['email' => 'anna@example.com']);
        $alteSitzung = $this->auth->login('anna', self::PASSWORT)['token'];
        $this->db->prepare("UPDATE users SET failed_login_attempts = 5, locked_until = ? WHERE id = ?")
            ->execute([gmdate('Y-m-d H:i:s', time() + 600), $id]);

        // Den Klartext kennt nur der Empfänger der Mail; gespeichert ist der Hash
        $token = 'reset-' . bin2hex(random_bytes(8));
        $this->db->prepare("INSERT INTO password_reset_tokens (id, user_id, token, expires_at) VALUES ('t1', ?, ?, ?)")
            ->execute([$id, \Auth::tokenHash($token), gmdate('Y-m-d H:i:s', time() + 600)]);
        $ergebnis = $this->auth->resetPasswordWithToken($token, 'Neues#Passwort1');

        $this->assertTrue($ergebnis['success']);
        $this->assertFalse($this->auth->verifySession($alteSitzung), 'Bestehende Sitzungen müssen ungültig werden');
        $this->assertTrue($this->auth->login('anna', 'Neues#Passwort1')['success'], 'Sperre muss aufgehoben sein');
        $this->assertFalse($this->auth->validateResetToken($token)['valid'], 'Token darf nur einmal funktionieren');
    }

    public function testResetTokenGiltBeiGleichzeitigenAnfragenNurEinmal(): void
    {
        $id = $this->benutzer('anna');
        $token = 'reset-' . bin2hex(random_bytes(8));
        $this->db->prepare("INSERT INTO password_reset_tokens (id, user_id, token, expires_at) VALUES ('t1', ?, ?, ?)")
            ->execute([$id, \Auth::tokenHash($token), gmdate('Y-m-d H:i:s', time() + 600)]);
        // Eine zweite Anfrage hat das Token zwischen Prüfung und Setzen schon genutzt
        $auth = new class($this->db) extends \Auth {
            public ?\Closure $nachPruefung = null;
            public function validateResetToken($token) {
                $ergebnis = parent::validateResetToken($token);
                ($this->nachPruefung)();
                return $ergebnis;
            }
        };
        $auth->nachPruefung = fn() => $this->db->exec("UPDATE password_reset_tokens SET used_at = datetime('now')");

        $this->assertFalse($auth->resetPasswordWithToken($token, 'Neues#Passwort1')['success']);
        $this->assertFalse($this->auth->login('anna', 'Neues#Passwort1')['success'], 'Das Passwort bleibt unverändert');
    }

    public function testAbgelehntesPasswortLaesstDenResetLinkGueltig(): void
    {
        $id = $this->benutzer('anna');
        $token = 'reset-' . bin2hex(random_bytes(8));
        $this->db->prepare("INSERT INTO password_reset_tokens (id, user_id, token, expires_at) VALUES ('t1', ?, ?, ?)")
            ->execute([$id, \Auth::tokenHash($token), gmdate('Y-m-d H:i:s', time() + 600)]);

        $this->assertFalse($this->auth->resetPasswordWithToken($token, 'kurz')['success']);
        $this->assertTrue($this->auth->validateResetToken($token)['valid']);
        $this->assertTrue($this->auth->resetPasswordWithToken($token, 'Neues#Passwort1')['success']);
    }

    public function testAbgelaufenerResetTokenIstUngueltig(): void
    {
        $id = $this->benutzer('anna');
        $this->db->prepare("INSERT INTO password_reset_tokens (id, user_id, token, expires_at) VALUES ('t1', ?, ?, ?)")
            ->execute([$id, \Auth::tokenHash('abgelaufen'), gmdate('Y-m-d H:i:s', time() - 1)]);

        $this->assertFalse($this->auth->resetPasswordWithToken('abgelaufen', 'Neues#Passwort1')['success']);
    }

    public function testResetAnfrageVerraetNichtObBenutzerExistiert(): void
    {
        $this->benutzer('anna', ['email' => 'anna@example.com']);

        $this->expectErrorLog(); // E-Mail ist im Test nicht konfiguriert
        $vorhanden = $this->auth->requestPasswordReset('anna@example.com');
        $unbekannt = $this->auth->requestPasswordReset('niemand@example.com');

        $this->assertSame($vorhanden, $unbekannt);
    }

    // --- Zwei-Faktor-Verwaltung ---

    public function testFalschesPasswortBeiZweiFaktorVerwaltungIst400UndKeinAbmelden(): void
    {
        $id = $this->benutzer('zweifaktor', ['two_factor_enabled' => 1, 'two_factor_secret' => 'GEHEIM']);
        $this->alsBenutzer(['id' => $id, 'username' => 'zweifaktor', 'role' => 'planner']);
        $controller = new class($this->db) extends \AuthController { use EingabeSetzen; };

        foreach (['disable2FA', 'regenerateBackupCodes'] as $aktion) {
            $controller->setInput(['password' => 'falsch', 'code' => '000000']);
            $antwort = $this->antwort(fn() => $controller->$aktion());
            // 401 würde die Oberfläche als abgelaufene Sitzung behandeln und abmelden
            $this->assertSame(400, $antwort->status, $aktion);
            $this->assertSame('Passwort oder Code ungültig', $antwort->fehler());
            $this->assertSame('invalid_input', $antwort->code());
        }
        $this->assertSame(1, (int)$this->feld($id, 'two_factor_enabled'));
    }

    // --- Basis-URL für E-Mail-Links ---

    public function testBasisUrlStammtAusDerAnmeldungEinesAdmins(): void
    {
        $_SERVER['HTTP_HOST'] = 'dienstplan.example.test';
        $_SERVER['SCRIPT_NAME'] = '/ownshift/public/api.php';
        $_SERVER['HTTPS'] = 'on';
        $planer = $this->benutzer('planerin');
        $admin = $this->benutzer('chefin', ['role' => 'admin']);

        $this->auth->markLoginSuccess($planer);
        $this->assertNull((new \Auth($this->db))->getAppUrl(), 'Nur die Anmeldung eines Admins legt die URL fest');

        $this->auth->markLoginSuccess($admin);
        $this->assertSame('https://dienstplan.example.test/ownshift', (new \Auth($this->db))->getAppUrl());

        // Eine einmal festgelegte URL ändert eine spätere Anfrage mit anderem Host nicht
        $_SERVER['HTTP_HOST'] = 'angreifer.example.test';
        $this->auth->markLoginSuccess($admin);
        $this->assertSame('https://dienstplan.example.test/ownshift', (new \Auth($this->db))->getAppUrl());
    }

    public function testBaseUrlEncodesSpecialCharactersInTheDirectory(): void
    {
        // SCRIPT_NAME arrives decoded; a space would make the address invalid
        // and it would not be stored at all
        $_SERVER['HTTP_HOST'] = 'dienstplan.example.test';
        $_SERVER['SCRIPT_NAME'] = '/Dienst Plan/Übersicht/public/api.php';
        $admin = $this->benutzer('chef', ['role' => 'admin']);

        $this->auth->markLoginSuccess($admin);

        $this->assertSame('http://dienstplan.example.test/Dienst%20Plan/%C3%9Cbersicht', (new \Auth($this->db))->getAppUrl());
    }

    public function testOhneBasisUrlWirdKeinResetLinkVerschickt(): void
    {
        $_SERVER['HTTP_HOST'] = 'angreifer.example.test';
        $this->setting('mail', 'enabled', '1');
        $this->setting('mail', 'host', 'mail.example.test');
        $this->benutzer('paula', ['email' => 'paula@example.test']);
        $log = ini_get('error_log');
        $datei = tempnam(sys_get_temp_dir(), 'log');
        ini_set('error_log', $datei);

        $ergebnis = (new \Auth($this->db))->requestPasswordReset('paula');

        ini_set('error_log', (string)$log);
        $this->assertTrue($ergebnis['success'], 'Antwort verrät nichts');
        $this->assertStringContainsString('base URL unknown', (string)file_get_contents($datei));
        unlink($datei);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HOST'], $_SERVER['SCRIPT_NAME'], $_SERVER['HTTPS']);
        parent::tearDown();
    }
}
