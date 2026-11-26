<?php
/**
 * Benutzerkonten (UserController, Anmeldung): Status nur 0 oder 1, E-Mail
 * eindeutig ohne Rücksicht auf Groß- und Kleinschreibung, fehlende Felder
 * lassen Werte stehen, Listen statt Text geben 400, Protokoll mit
 * Bereichsrechten, Zwei-Faktor-Status aus der geprüften Benutzerzeile.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class BenutzerkontenTest extends TestCase
{
    private const PASSWORT = 'Sicher#2026';

    protected function setUp(): void
    {
        parent::setUp();
        $this->neuesKonto('u-chef', 'chefin', 'admin', 'chefin@example.test');
        $this->alsBenutzer(['id' => 'u-chef', 'username' => 'chefin', 'role' => 'admin']);
    }

    private function neuesKonto(string $id, string $name, string $rolle, ?string $email = null): void
    {
        $this->db->prepare("INSERT INTO users (id, username, email, password_hash, role, active, must_change_password) VALUES (?, ?, ?, ?, ?, 1, 0)")
            ->execute([$id, $name, $email, password_hash(self::PASSWORT, PASSWORD_DEFAULT), $rolle]);
    }

    private function benutzer(string $aktion, array $input = [], ?string $id = null): ControllerAntwort
    {
        $c = new class($this->db) extends \UserController { use EingabeSetzen; };
        $c->setInput($input);
        return $this->antwort(fn() => $c->$aktion($id !== null ? ['id' => $id] : []));
    }

    private function anmeldung(string $aktion, array $input): ControllerAntwort
    {
        $c = new class($this->db) extends \AuthController { use EingabeSetzen; };
        $c->setInput($input);
        return $this->antwort(fn() => $c->$aktion());
    }

    public function testStatusNurNullOderEins(): void
    {
        // active = 2 umging den Schutz des letzten Admins und sperrte ihn aus
        $this->assertSame(400, $this->benutzer('update', ['role' => 'admin', 'active' => 2], 'u-chef')->status);
        $this->assertSame(400, $this->benutzer('update', ['role' => 'admin', 'active' => 'ja'], 'u-chef')->status);
        $this->assertSame(1, (int)$this->db->query("SELECT active FROM users WHERE id = 'u-chef'")->fetchColumn());
    }

    public function testFehlendeFelderLassenWerteStehen(): void
    {
        $this->neuesKonto('u-p', 'p', 'planner', 'p@example.test');
        $this->db->exec("UPDATE users SET active = 0 WHERE id = 'u-p'");

        $this->assertSame(200, $this->benutzer('update', ['role' => 'planner'], 'u-p')->status);

        $this->assertSame(['email' => 'p@example.test', 'active' => 0],
            $this->db->query("SELECT email, active FROM users WHERE id = 'u-p'")->fetch());
    }

    public function testUnbekanntesKontoLoeschenIst404(): void
    {
        $this->assertSame(404, $this->benutzer('delete', [], 'gibt-es-nicht')->status);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'user_delete'")->fetchColumn());
    }

    public function testProtokollNenntGeaenderteBereichsrechte(): void
    {
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b-kasse', 'Kasse'), ('b-lager', 'Lager')");
        $this->neuesKonto('u-bl', 'bl', 'area_manager');
        $this->db->exec("INSERT INTO user_areas (user_id, area_id) VALUES ('u-bl', 'b-kasse')");

        $this->benutzer('update', ['role' => 'area_manager', 'area_permissions' => ['b-lager']], 'u-bl');

        $neu = json_decode((string)$this->db->query("SELECT new_data FROM audit_log WHERE action = 'user_update'")->fetchColumn(), true);
        $this->assertSame(['old' => ['b-kasse'], 'new' => ['b-lager']], $neu['changes']['area_permissions']);
    }

    public function testEmailEinesKontosOhneMitarbeiterIstEindeutig(): void
    {
        $this->neuesKonto('u-p', 'p', 'planner');

        $antwort = $this->benutzer('update', ['role' => 'planner', 'email' => 'CHEFIN@example.test'], 'u-p');

        $this->assertSame(409, $antwort->status);
        $this->assertNull($this->db->query("SELECT email FROM users WHERE id = 'u-p'")->fetchColumn());
    }

    public function testNeuesKontoMitVorhandenerEmailInAndererSchreibweise(): void
    {
        $antwort = $this->benutzer('create', [
            'username' => 'neu', 'password' => 'Neu#Konto2026', 'role' => 'planner', 'email' => 'Chefin@Example.test',
        ]);

        $this->assertSame(400, $antwort->status);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM users WHERE username = 'neu'")->fetchColumn());
    }

    public function testAnmeldungUndResetMitEmailInAndererSchreibweise(): void
    {
        $auth = new \Auth($this->db);

        $this->assertTrue($auth->login('Chefin@Example.TEST', self::PASSWORT)['success']);

        $this->expectErrorLog(); // E-Mail ist im Test nicht konfiguriert
        $auth->requestPasswordReset('CHEFIN@example.test');
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM password_reset_tokens WHERE user_id = 'u-chef'")->fetchColumn());
    }

    /** An address that leads to more than one account sends no reset mail (same answer) */
    public function testResetWithAmbiguousAddressSendsNothing(): void
    {
        // Older data: an employee of another account has the address of the account "chefin"
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, active, email) VALUES ('ma-max', 'Max', 40, 1, 'chefin@example.test')");
        $this->neuesKonto('u-max', 'max', 'employee', null);
        $this->db->exec("UPDATE users SET employee_id = 'ma-max' WHERE id = 'u-max'");
        $auth = new \Auth($this->db);

        $ergebnis = $auth->requestPasswordReset('chefin@example.test');

        $this->assertSame($auth->requestPasswordReset('niemand@example.test'), $ergebnis);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM password_reset_tokens")->fetchColumn());
    }

    public function testListenStattTextGeben400(): void
    {
        $this->assertSame(400, $this->anmeldung('login', ['username' => ['chefin'], 'password' => self::PASSWORT])->status);
        $this->assertSame(400, $this->anmeldung('forgotPassword', ['username' => ['chefin']])->status);
        $this->assertSame(400, $this->anmeldung('resetPassword', ['token' => ['x'], 'password' => 'Neu#2026abc'])->status);
        $this->assertSame(400, $this->anmeldung('changePassword', ['old_password' => [self::PASSWORT], 'new_password' => 'Neu#2026abc'])->status);
        $this->assertSame(400, $this->benutzer('create', ['username' => ['neu'], 'password' => 'Neu#Konto2026', 'role' => 'planner'])->status);
        $this->assertSame(400, $this->benutzer('update', ['role' => 'admin', 'email' => ['a@example.test']], 'u-chef')->status);
    }

    public function testZweiFaktorStatusKommtAusDerGeprueftenZeile(): void
    {
        $this->db->exec("UPDATE users SET two_factor_enabled = 1 WHERE id = 'u-chef'");

        $ergebnis = (new \Auth($this->db))->login('chefin', self::PASSWORT);

        $this->assertTrue($ergebnis['two_factor_enabled']);
        $antwort = $this->anmeldung('login', ['username' => 'chefin', 'password' => self::PASSWORT]);
        $this->assertSame(['requires_2fa' => true], $antwort->nutzdaten());
    }

    public function testDatenbankfehlerBeiDerZweiFaktorPruefungLaesstNichtDurch(): void
    {
        $dienst = new \TwoFactorService($this->db);
        $this->db->exec('ALTER TABLE users RENAME TO users_weg');

        $this->expectException(\PDOException::class);
        $dienst->is2FAEnabled('u-chef');
    }
}
