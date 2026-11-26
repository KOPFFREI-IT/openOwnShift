<?php
/**
 * Eigene Sitzungen: Übersicht mit Gerät und aktueller Sitzung, Beenden
 * einzelner oder aller anderen (nur eigene), Ablauf nach Leerlauf.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class SitzungenTest extends TestCase
{
    private const PASSWORT = 'Sicher#2026';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['anna', 'bert'] as $name) {
            $this->db->prepare("INSERT INTO users (id, username, password_hash, role, active, must_change_password) VALUES (?, ?, ?, 'planner', 1, 0)")
                ->execute(['u-' . $name, $name, password_hash(self::PASSWORT, PASSWORD_DEFAULT)]);
        }
    }

    private function anmelden(string $name, string $userAgent = 'Mozilla/5.0 (Windows NT 10.0) Gecko/20100101 Firefox/131.0'): string
    {
        $_SERVER['HTTP_USER_AGENT'] = $userAgent;
        $ergebnis = (new \Auth($this->db))->login($name, self::PASSWORT);
        $this->assertTrue($ergebnis['success']);
        return $ergebnis['token'];
    }

    private function controller(string $token): \AuthController
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        $user = (new \Auth($this->db))->verifySession($token);
        $this->alsBenutzer($user);
        return new class($this->db, new \Auth($this->db)) extends \AuthController { use EingabeSetzen; };
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_USER_AGENT']);
        parent::tearDown();
    }

    public function testUebersichtZeigtGeraetUndAktuelleSitzung(): void
    {
        $handy = $this->anmelden('anna', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile Safari/604.1');
        $pc = $this->anmelden('anna');
        $this->anmelden('bert');

        $sitzungen = $this->antwort(fn() => $this->controller($pc)->sessions())->nutzdaten();

        $this->assertCount(2, $sitzungen, 'Nur eigene Sitzungen');
        $geraete = array_column($sitzungen, 'current', 'device');
        ksort($geraete);
        $this->assertSame(['Firefox auf Windows' => true, 'Safari auf iOS' => false], $geraete);
        $this->assertArrayNotHasKey('token', $sitzungen[0]);
        $this->assertNotFalse((new \Auth($this->db))->verifySession($handy));
    }

    public function testAlleAnderenBeendenLaesstDieAktuelleBestehen(): void
    {
        $alt = $this->anmelden('anna');
        $aktuell = $this->anmelden('anna');
        $fremd = $this->anmelden('bert');

        $antwort = $this->antwort(fn() => $this->controller($aktuell)->endSessions());

        $this->assertSame(1, $antwort->nutzdaten()['ended']);
        $auth = new \Auth($this->db);
        $this->assertFalse($auth->verifySession($alt));
        $this->assertNotFalse($auth->verifySession($aktuell));
        $this->assertNotFalse($auth->verifySession($fremd), 'Sitzungen anderer Benutzer bleiben');
    }

    public function testFremdeSitzungLaesstSichNichtBeenden(): void
    {
        $eigene = $this->anmelden('anna');
        $fremd = $this->anmelden('bert');
        $fremdeId = $this->db->query("SELECT id FROM user_sessions WHERE user_id = 'u-bert'")->fetchColumn();

        $antwort = $this->antwort(fn() => $this->controller($eigene)->endSessions(['id' => $fremdeId]));

        $this->assertSame(0, $antwort->nutzdaten()['ended']);
        $this->assertNotFalse((new \Auth($this->db))->verifySession($fremd));
    }

    public function testLeerlaufBeendetSitzung(): void
    {
        $token = $this->anmelden('anna');
        $this->setting('general', 'session_idle_timeout', '900');
        $this->db->exec("UPDATE user_sessions SET last_activity = datetime('now', '-20 minutes')");

        $this->assertFalse((new \Auth($this->db))->verifySession($token));

        $this->setting('general', 'session_idle_timeout', '0');
        $this->assertNotFalse((new \Auth($this->db))->verifySession($token), 'Ohne Leerlauf-Grenze gilt nur die Gültigkeit');
    }
}
