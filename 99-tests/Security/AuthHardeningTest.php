<?php
/**
 * Auth-Härtung
 *
 * - forgot-password ist auf höchstens eine Mail/90s pro Konto gedrosselt
 *   (verhindert Mail-Bombing + Invalidierung legitimer Reset-Links).
 * - Login liefert für unbekannten Benutzer dieselbe Meldung wie für falsches
 *   Passwort und prüft einen fest hinterlegten Hash mit denselben Kosten
 *   (keine User-Enumeration über Meldung oder Antwortzeit).
 * - getAppUrl bevorzugt die konfigurierte app_url (kein Host-Header-Reset).
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\TestCase;

class AuthHardeningTest extends TestCase
{
    private \Auth $auth;

    protected function setUp(): void
    {
        parent::setUp();
        // E-Mail-Adresse, damit requestPasswordReset einen Token anlegt
        $this->db->exec("INSERT OR IGNORE INTO users (id, username, email, password_hash, role, active)
                         VALUES ('u-reset', 'reset_user', 'reset@example.test', '" . password_hash('geheim', PASSWORD_DEFAULT) . "', 'admin', 1)");
        $this->auth = new \Auth($this->db);
    }

    private function tokenCount(): int
    {
        return (int)$this->db->query("SELECT COUNT(*) FROM password_reset_tokens WHERE user_id='u-reset'")->fetchColumn();
    }

    public function testForgotPasswordIstProKontoGedrosselt(): void
    {
        // Frischen Token simulieren (gerade eben angefordert). Ein weiterer
        // Aufruf innerhalb von 90s muss durch die Drossel abgewiesen werden,
        // bevor der bestehende Token gelöscht/ersetzt wird.
        $this->db->exec("INSERT INTO password_reset_tokens (id, user_id, token, expires_at, created_at)
                         VALUES ('prt-fresh', 'u-reset', 'bestehender-token',
                                 datetime('now','+1 hour'), datetime('now'))");

        $this->auth->requestPasswordReset('reset_user');

        $this->assertSame(1, $this->tokenCount(), 'Drossel darf keinen zweiten Token anlegen');
        $tokenWert = $this->db->query("SELECT token FROM password_reset_tokens WHERE user_id='u-reset'")->fetchColumn();
        $this->assertSame('bestehender-token', $tokenWert, 'Bestehender Reset-Token darf nicht invalidiert werden');
    }

    public function testPasswortVergessenAntwortetVorDemVersand(): void
    {
        // Die Antwort ist für bekannte und unbekannte Namen gleich und geht raus,
        // bevor Token und Mail entstehen (deren Dauer verriete das Konto)
        // Ohne Mailversand meldet sich requestPasswordReset per error_log
        $log = ini_set('error_log', '/dev/null');
        $antworten = [];
        foreach (['reset_user', 'gibt_es_nicht'] as $name) {
            $controller = new class($this->db, $this->auth) extends \AuthController {
                use \Tests\Support\EingabeSetzen;
                public array $vorab = [];
                public ?\Closure $beiAntwort = null;
                protected function respondEarly(array $daten, int $code = 200): void {
                    $this->vorab = [$code, $daten, ($this->beiAntwort)()];
                }
            };
            $controller->beiAntwort = fn() => $this->tokenCount();
            $controller->setInput(['username' => $name]);
            $controller->forgotPassword();
            $antworten[$name] = $controller->vorab;
        }

        ini_set('error_log', $log === false ? '' : $log);

        $this->assertSame([200, ['data' => ['message' => t('auth.reset_requested')]], 0], $antworten['reset_user'],
            'Beim Antworten gibt es noch keinen Token');
        $this->assertSame(array_slice($antworten['reset_user'], 0, 2), array_slice($antworten['gibt_es_nicht'], 0, 2));
        $this->assertSame(1, $this->tokenCount(), 'Nach der Antwort entsteht der Token');
    }

    public function testPasswortVergessenIstJeAdresseBegrenzt(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $anfrage = function (): int {
            $controller = new class($this->db, $this->auth) extends \AuthController {
                use \Tests\Support\EingabeSetzen;
                protected function respondEarly(array $daten, int $code = 200): void {
                }
            };
            $controller->setInput(['username' => 'gibt_es_nicht']);
            return $this->antwort(fn() => $controller->forgotPassword())->status;
        };

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(200, $anfrage());
        }
        $this->assertSame(429, $anfrage(), 'Die sechste Anfrage in 15 Minuten wird abgewiesen');
        $this->assertFalse($this->auth->isThrottled(), 'Die Anmeldung bleibt davon unberührt');
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function testPasswortAendernBremstFalscheEingaben(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $this->alsBenutzer(['id' => 'u-reset', 'username' => 'reset_user', 'role' => 'admin']);
        $aendern = function (string $alt): int {
            $controller = new class($this->db, $this->auth) extends \AuthController { use \Tests\Support\EingabeSetzen; };
            $controller->setInput(['old_password' => $alt, 'new_password' => 'Neu#Passwort2026']);
            return $this->antwort(fn() => $controller->changePassword())->status;
        };

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(400, $aendern('geraten'));
        }
        $this->assertSame(429, $aendern('geheim'), 'Nach fünf falschen Eingaben hilft auch das richtige Passwort vorerst nicht');
        $_SERVER['REMOTE_ADDR'] = '198.51.100.4';
        $this->assertSame(429, $aendern('geheim'), 'Die Bremse gilt je Konto, nicht je Adresse');
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function testSchwachesNeuesPasswortZaehltNichtAlsFalschesPasswort(): void
    {
        $this->alsBenutzer(['id' => 'u-reset', 'username' => 'reset_user', 'role' => 'admin']);
        $aendern = function (string $alt, string $neu): int {
            $controller = new class($this->db, $this->auth) extends \AuthController { use \Tests\Support\EingabeSetzen; };
            $controller->setInput(['old_password' => $alt, 'new_password' => $neu]);
            return $this->antwort(fn() => $controller->changePassword())->status;
        };

        for ($i = 0; $i < 6; $i++) {
            $this->assertSame(400, $aendern('geheim', 'kurz'), 'Regelverstoß des neuen Passworts');
        }
        // Vier falsche alte Passwörter, dann das richtige: Der Zähler beginnt danach neu
        for ($i = 0; $i < 4; $i++) {
            $aendern('geraten', 'Neu#Passwort2026');
        }
        $this->assertSame(200, $aendern('geheim', 'Neu#Passwort2026'));
        for ($i = 0; $i < 4; $i++) {
            $aendern('geraten', 'Noch#Neuer2026');
        }
        $this->assertSame(200, $aendern('Neu#Passwort2026', 'Noch#Neuer2026'), 'Nach dem Erfolg zählten die früheren Fehlversuche nicht weiter');
    }

    public function testLoginMeldungIstFuerUnbekanntenNutzerGenerisch(): void
    {
        $unbekannt = $this->auth->login('gibt_es_nicht', 'x');
        $falschesPw = $this->auth->login('reset_user', 'falsch');

        $this->assertFalse($unbekannt['success']);
        $this->assertFalse($falschesPw['success']);
        $this->assertSame(
            $falschesPw['error'],
            $unbekannt['error'],
            'Unbekannter Nutzer und falsches Passwort müssen dieselbe Fehlermeldung liefern'
        );
    }

    public function testErsatzHashHatDieKostenEchterPasswortHashes(): void
    {
        // Gleiche Kosten = gleiche Rechenzeit für unbekannte und bekannte Benutzer
        $ersatz = (new \ReflectionMethod(\Auth::class, 'dummyHash'))->invoke(null);
        $echt = password_hash('Test123!', PASSWORD_DEFAULT);

        $this->assertSame(password_get_info($echt), password_get_info($ersatz));
    }

    public function testErsatzHashEntstehtNichtInDerAnfrage(): void
    {
        // Jede Anfrage ist ein eigener Prozess. Würde der Hash dort erst erzeugt,
        // dauerte die Anmeldung mit unbekanntem Namen doppelt so lange.
        $code = 'require ' . var_export(realpath(__DIR__ . '/../../api/core/Auth.php'), true) . ';'
            . ' echo (new ReflectionMethod(Auth::class, "dummyHash"))->invoke(null);';
        $hashes = [];
        foreach ([1, 2] as $prozess) {
            $hashes[] = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code));
        }

        $this->assertStringStartsWith('$2y$', (string)$hashes[0]);
        $this->assertSame($hashes[0], $hashes[1]);
    }

    public function testAnmeldungHebtAelterenHashAufDenStandard(): void
    {
        $this->db->exec("UPDATE users SET password_hash = '" . password_hash('Geheim123!', PASSWORD_BCRYPT, ['cost' => 4]) . "' WHERE id = 'u-reset'");

        [$user] = $this->auth->checkCredentials('reset_user', 'Geheim123!');

        $gespeichert = (string)$this->db->query("SELECT password_hash FROM users WHERE id = 'u-reset'")->fetchColumn();
        $this->assertFalse(password_needs_rehash($gespeichert, PASSWORD_DEFAULT));
        $this->assertTrue(password_verify('Geheim123!', $gespeichert));
        $this->assertSame($gespeichert, $user['password_hash'], 'Display-Sitzungen merken sich den neuen Hash');
    }
}
